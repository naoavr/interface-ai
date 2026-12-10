<?php
/**
 * IDDMask v2.4.0 — modo API compatível com OpenAI
 *
 *   GET  /v1/models              modelos disponíveis (os de Modelos e preços, mais "auto")
 *   POST /v1/chat/completions    pedido OpenAI normal (messages, model, stream, max_tokens)
 *
 * Autenticação: "Authorization: Bearer idm_…" (chave criada em Acesso e segurança, ligada a
 * um projeto). Cada mensagem é mascarada com os marcadores e as regras desse projeto antes de
 * sair do servidor; a resposta volta com os valores reais (também em streaming). Os documentos
 * do projeto NÃO entram no pedido: é só a camada de mascaramento à frente do modelo.
 * Quem paga é o dono da chave de acesso (a sua chave do fornecedor ou a da plataforma, se
 * autorizada), com o seu limite de gasto, como na interface.
 */
declare(strict_types=1);

namespace IDDMask\Web;

use IDDMask\ApiTokens;
use IDDMask\App;
use IDDMask\NotFound;
use IDDMask\Policies;
use IDDMask\Pricing;
use IDDMask\Providers;
use IDDMask\StreamUnmasker;
use IDDMask\UserError;

defined('IDDMASK') || exit;

final class Api
{
    private const MAX_BODY = 4 * 1048576;

    public function __construct(private App $app)
    {
    }

    public function handle(string $method, string $path): void
    {
        header('Cache-Control: no-store');
        try {
            if ($method === 'OPTIONS') {
                http_response_code(204);
                return;
            }
            $auth = $this->auth();
            if ($path === '/v1/models' && $method === 'GET') {
                $this->models();
                return;
            }
            if ($path === '/v1/chat/completions' && $method === 'POST') {
                $this->chat($auth);
                return;
            }
            if ($path === '/v1/iddmask/mask' && $method === 'POST') {
                $this->mask($auth);
                return;
            }
            if ($path === '/v1/iddmask/unmask' && $method === 'POST') {
                $this->unmask($auth);
                return;
            }
            $this->error(404, 'Endpoint desconhecido. Disponíveis: GET /v1/models, POST /v1/chat/completions, POST /v1/iddmask/mask, POST /v1/iddmask/unmask.', 'not_found');
        } catch (UserError $e) {
            $this->error(400, $e->getMessage(), 'invalid_request_error');
        } catch (NotFound $e) {
            $this->error(403, 'A chave de acesso já não tem acesso a este projeto.', 'permission_denied');
        } catch (\Throwable $e) {
            error_log('IDDMask API: ' . get_class($e) . ': ' . $e->getMessage());
            $this->error(500, 'Erro interno ao contactar a IA.', 'server_error');
        }
    }

    /** @return array{user_id:int, project_id:int, id:int} */
    private function auth(): array
    {
        $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        $token = preg_match('/^Bearer\s+(\S+)$/i', $h, $m) ? $m[1] : '';
        $r = $token !== '' ? (new ApiTokens($this->app))->resolve($token) : null;
        if ($r === null) {
            $this->error(401, 'Chave de acesso inválida. Crie uma em Acesso e segurança (formato idm_…).', 'invalid_api_key');
            exit;
        }
        return $r;
    }

    private function models(): void
    {
        $data = [['id' => 'auto', 'object' => 'model', 'owned_by' => 'iddmask']];
        foreach ($this->app->db->all('SELECT model, provider FROM model_prices WHERE active = 1 ORDER BY provider, model') as $m) {
            if (Providers::configured($this->app->config, (string) $m['provider'])) {
                $data[] = ['id' => $m['model'], 'object' => 'model', 'owned_by' => $m['provider']];
            }
        }
        $this->json(200, ['object' => 'list', 'data' => $data]);
    }

    private function chat(array $auth): void
    {
        $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($raw) > self::MAX_BODY) {
            $this->error(413, 'Pedido demasiado grande.', 'invalid_request_error');
            return;
        }
        $req = json_decode($raw, true);
        if (!is_array($req) || !is_array($req['messages'] ?? null) || !$req['messages']) {
            throw new UserError('Corpo inválido: é preciso um JSON com "messages".');
        }
        $uid = $auth['user_id'];
        $pid = $auth['project_id'];
        $ws = $this->app->workspace($uid);
        $project = $ws->project($pid);
        $masker = $ws->masker($pid);

        // ---------------- modelo
        $model = trim((string) ($req['model'] ?? ''));
        if ($model === '' || $model === 'auto') {
            $model = (string) $project['default_model'];
        }
        if ($model === 'auto') {
            $model = $this->app->config->str('models', 'balanced', 'claude-sonnet-5-5');
        }
        if (!$this->app->db->value('SELECT 1 FROM model_prices WHERE model = ? AND active = 1', [$model])) {
            $this->error(404, "Modelo desconhecido: {$model}. Veja GET /v1/models.", 'model_not_found');
            return;
        }
        $provider = Providers::of($this->app->db, $model);

        // ---------------- mascarar
        $system = [];
        $messages = [];
        $chars = 0;
        foreach ($req['messages'] as $m) {
            if (!is_array($m)) {
                continue;
            }
            $text = self::text($m['content'] ?? '');
            $chars += mb_strlen($text);
            $masked = $masker->maskText($text);
            $role = (string) ($m['role'] ?? 'user');
            if ($role === 'system' || $role === 'developer') {
                $system[] = ['type' => 'text', 'text' => $masked];
            } else {
                $messages[] = ['role' => $role === 'assistant' ? 'assistant' : 'user', 'content' => [['type' => 'text', 'text' => $masked]]];
            }
        }
        if (!$messages) {
            throw new UserError('É preciso pelo menos uma mensagem do utilizador.');
        }
        while ($messages && $messages[0]['role'] !== 'user') {
            array_shift($messages);      // a API da Anthropic exige começar pelo utilizador
        }
        // políticas por tipo (v2.5.0): "bloquear" recusa; "avisar" não pode pedir confirmação na API, fica na auditoria
        $policies = Policies::of($project);
        $all = implode("\n", array_map(static fn($b) => $b['text'], array_merge($system, array_map(static fn($m) => $m['content'][0], $messages))));
        $hit = Policies::check($all, $policies);
        if ($hit['block']) {
            $this->app->audit($uid, $pid, 'policy_blocked', ['types' => $hit['block'], 'via' => 'api']);
            $this->error(400, 'Este projeto não permite enviar à IA: ' . Policies::labels($hit['block']) . '.', 'policy_blocked');
            return;
        }
        if ($hit['warn']) {
            $this->app->audit($uid, $pid, 'policy_warn_api', ['types' => $hit['warn']]);
        }
        $max = (int) ($req['max_completion_tokens'] ?? $req['max_tokens'] ?? $this->app->config->int('anthropic', 'max_tokens', 4096));
        $payload = ['model' => $model, 'max_tokens' => max(1, min($max, 64000)), 'messages' => $messages];
        if ($system) {
            $payload['system'] = $system;
        }
        $payload = Policies::applyPayload($payload, $policies);

        $key = $this->app->users()->resolveApiKey($uid, true, $provider);
        $client = $this->app->llm($provider);
        $id = 'chatcmpl-' . bin2hex(random_bytes(12));
        $created = time();
        $stream = !empty($req['stream']);

        if ($stream) {
            session_write_close();
            set_time_limit(900);
            ignore_user_abort(true);
            header('Content-Type: text/event-stream; charset=utf-8');
            header('X-Accel-Buffering: no');
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            $send = static function (array $chunk): void {
                echo 'data: ' . json_encode($chunk, JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
            };
            $base = ['id' => $id, 'object' => 'chat.completion.chunk', 'created' => $created, 'model' => $model];
            $send($base + ['choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => ''], 'finish_reason' => null]]]);
            $su = new StreamUnmasker($masker);
            $emit = static function (string $t) use ($send, $base) {
                if ($t !== '') {
                    $send($base + ['choices' => [['index' => 0, 'delta' => ['content' => $t], 'finish_reason' => null]]]);
                }
            };
            try {
                $res = $client->messagesStream($key['key'], $payload, static function (string $t) use ($su, $emit) {
                    $emit($su->push($t));
                });
            } catch (UserError $e) {
                $send(['error' => ['message' => $e->getMessage(), 'type' => 'invalid_request_error']]);
                echo "data: [DONE]\n\n";
                return;
            } finally {
                sodium_memzero($key['key']);
            }
            $emit($su->flush());
            $usage = $this->record($uid, $pid, $model, $key['source'], $res, $chars);
            $send($base + ['choices' => [['index' => 0, 'delta' => (object) [], 'finish_reason' => self::finish($res['stop_reason'] ?? null)]]]);
            if (!empty($req['stream_options']['include_usage'])) {
                $send($base + ['choices' => [], 'usage' => $usage]);
            }
            echo "data: [DONE]\n\n";
            flush();
            return;
        }

        try {
            $res = $client->messages($key['key'], $payload);
        } finally {
            sodium_memzero($key['key']);
        }
        $answer = '';
        foreach ($res['content'] ?? [] as $b) {
            if (($b['type'] ?? '') === 'text') {
                $answer .= $b['text'];
            }
        }
        $usage = $this->record($uid, $pid, $model, $key['source'], $res, $chars);
        $this->json(200, [
            'id' => $id, 'object' => 'chat.completion', 'created' => $created, 'model' => $model,
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $masker->unmask($answer, false)],
                           'finish_reason' => self::finish($res['stop_reason'] ?? null)]],
            'usage' => $usage,
        ]);
    }

    /**
     * v2.7.0 (extensão do browser): mascara um texto com os marcadores e as políticas do projeto,
     * sem o enviar a nenhuma IA. "remover" e "bloquear" saem como [REMOVIDO]; "bloquear" responde 400;
     * "avisar" devolve os tipos em "warn" para a extensão pedir confirmação.
     */
    private function mask(array $auth): void
    {
        $req = json_decode((string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1), true);
        $text = is_array($req) && is_string($req['text'] ?? null) ? $req['text'] : null;
        if ($text === null || mb_strlen($text) > 200000) {
            throw new UserError('Corpo inválido: é preciso {"text": "…"} (máx. 200 000 caracteres).');
        }
        $ws = $this->app->workspace($auth['user_id']);
        $project = $ws->project($auth['project_id']);
        $masked = $ws->masker($auth['project_id'])->maskText($text);
        $policies = Policies::of($project);
        $hit = Policies::check($masked, $policies);
        if ($hit['block']) {
            $this->app->audit($auth['user_id'], $auth['project_id'], 'policy_blocked', ['types' => $hit['block'], 'via' => 'extension']);
            $this->error(400, 'Este projeto não permite enviar à IA: ' . Policies::labels($hit['block']) . '.', 'policy_blocked');
            return;
        }
        $this->app->audit($auth['user_id'], $auth['project_id'], 'api_mask', ['chars' => mb_strlen($text), 'types' => Policies::typesIn($masked)]);
        $this->json(200, [
            'masked' => Policies::apply($masked, $policies),
            'types' => Policies::typesIn($masked),
            'warn' => $hit['warn'],
            'warn_message' => $hit['warn'] ? 'O texto contém ' . Policies::labels($hit['warn']) . '. Vai sair mascarado, mas este projeto pede confirmação.' : null,
        ]);
    }

    /** v2.7.0: repõe os valores reais dos marcadores do projeto num texto (só para quem tem acesso ao projeto). */
    private function unmask(array $auth): void
    {
        $req = json_decode((string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1), true);
        $text = is_array($req) && is_string($req['text'] ?? null) ? $req['text'] : null;
        if ($text === null || mb_strlen($text) > 200000) {
            throw new UserError('Corpo inválido: é preciso {"text": "…"} (máx. 200 000 caracteres).');
        }
        $ws = $this->app->workspace($auth['user_id']);
        $ws->project($auth['project_id']);
        $this->app->audit($auth['user_id'], $auth['project_id'], 'api_unmask', ['tokens' => count(Policies::typesIn($text))]);
        $this->json(200, ['text' => $ws->masker($auth['project_id'])->unmask($text, false)]);
    }

    /** Regista consumo, limites e auditoria; devolve o uso no formato OpenAI. */
    private function record(int $uid, int $pid, string $model, string $source, array $res, int $chars): array
    {
        $u = array_merge(['input_tokens' => 0, 'output_tokens' => 0, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
            array_intersect_key((array) ($res['usage'] ?? []), array_flip(['input_tokens', 'output_tokens', 'cache_creation_input_tokens', 'cache_read_input_tokens'])));
        $cost = $source === 'local' ? 0.0 : Pricing::cost($this->app->db, $model, $u);
        $this->app->db->run(
            "INSERT INTO api_usage (project_id, user_id, kind, key_source, model, input_tokens, output_tokens,
                                    cache_creation_tokens, cache_read_tokens, from_local_cache, cost_usd)
             VALUES (?, ?, 'api', ?, ?, ?, ?, ?, ?, 0, ?)",
            [$pid, $uid, $source, $model, (int) $u['input_tokens'], (int) $u['output_tokens'],
             (int) $u['cache_creation_input_tokens'], (int) $u['cache_read_input_tokens'], $cost]
        );
        if ($source !== 'local') {
            $this->app->limits()->afterSpend($uid, $source);
        }
        $this->app->audit($uid, $pid, 'api_request', ['model' => $model, 'key_source' => $source, 'chars' => $chars]);
        $prompt = (int) $u['input_tokens'] + (int) $u['cache_read_input_tokens'] + (int) $u['cache_creation_input_tokens'];
        return [
            'prompt_tokens' => $prompt, 'completion_tokens' => (int) $u['output_tokens'],
            'total_tokens' => $prompt + (int) $u['output_tokens'],
            'prompt_tokens_details' => ['cached_tokens' => (int) $u['cache_read_input_tokens']],
        ];
    }

    private static function text(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        $parts = [];
        foreach ((array) $content as $p) {
            if (is_array($p) && ($p['type'] ?? '') === 'text') {
                $parts[] = (string) ($p['text'] ?? '');
            } elseif (is_array($p)) {
                throw new UserError('Só é aceite texto nas mensagens (imagens e ficheiros não passam pelo mascaramento).');
            }
        }
        return implode("\n", $parts);
    }

    private static function finish(?string $stop): string
    {
        return match ($stop) {
            'max_tokens', 'length' => 'length',
            default => 'stop',
        };
    }

    private function json(int $status, array $data): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    private function error(int $status, string $msg, string $code): void
    {
        $this->json($status, ['error' => ['message' => $msg, 'type' => $status >= 500 ? 'server_error' : 'invalid_request_error', 'code' => $code]]);
    }
}
