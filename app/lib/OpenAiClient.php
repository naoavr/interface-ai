<?php
/**
 * IDDMask v2.3.0 — cliente para APIs compatíveis com OpenAI (chat completions)
 *
 * Usado para OpenAI, Google Gemini (endpoint compatível), Mistral e servidores locais
 * (Ollama, vLLM, LM Studio). Recebe o pedido no formato interno (o da Anthropic:
 * system em blocos, mensagens com blocos de texto, cache_control) e devolve a resposta
 * também nesse formato (content + usage), para o resto do código não mudar.
 *
 * Uso de tokens: prompt_tokens inclui os lidos da cache (prompt_tokens_details.cached_tokens);
 * passam a input_tokens (os não lidos da cache) e cache_read_input_tokens.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class OpenAiClient
{
    private string $provider;
    private string $baseUrl;
    private int $timeout;

    public function __construct(Config $c, string $provider)
    {
        $this->provider = $provider;
        $this->baseUrl = Providers::url($c, $provider);
        $this->timeout = $c->int($provider, 'timeout', $provider === 'local' ? 900 : 300);
        if ($this->baseUrl === '') {
            throw new UserError('O fornecedor ' . Providers::label($provider) . ' não está configurado no servidor.');
        }
    }

    /** Valida a chave sem gastar tokens (lista de modelos). */
    public function verifyKey(string $apiKey): bool
    {
        [$status] = $this->request('GET', '/models', $apiKey, null, 20);
        if ($status === 200) {
            return true;
        }
        if (in_array($status, [400, 401, 403], true)) {
            return false;
        }
        throw new UserError("Não foi possível validar a chave agora (HTTP {$status}). Tente novamente.");
    }

    /** Converte o pedido interno (formato Anthropic) em chat completions. */
    public function toChat(array $payload, bool $stream): array
    {
        $msgs = [];
        $sys = [];
        foreach ((array) ($payload['system'] ?? []) as $b) {
            $sys[] = is_array($b) ? (string) ($b['text'] ?? '') : (string) $b;
        }
        if ($sys) {
            $msgs[] = ['role' => 'system', 'content' => implode("\n\n", array_filter($sys, 'strlen'))];
        }
        foreach ((array) ($payload['messages'] ?? []) as $m) {
            $content = $m['content'] ?? '';
            if (is_array($content)) {
                $parts = [];
                foreach ($content as $b) {
                    if (($b['type'] ?? 'text') === 'text') {
                        $parts[] = (string) ($b['text'] ?? '');
                    }
                }
                $content = implode("\n\n", $parts);
            }
            $msgs[] = ['role' => $m['role'] === 'assistant' ? 'assistant' : 'user', 'content' => (string) $content];
        }
        $out = ['model' => (string) $payload['model'], 'messages' => $msgs];
        $max = (int) ($payload['max_tokens'] ?? 4096);
        // a OpenAI usa max_completion_tokens nos modelos recentes; os outros aceitam max_tokens
        $out[$this->provider === 'openai' ? 'max_completion_tokens' : 'max_tokens'] = $max;
        if ($stream) {
            $out['stream'] = true;
            $out['stream_options'] = ['include_usage' => true];
        }
        return $out;
    }

    /** Uso de tokens no formato interno. */
    public static function usage(array $u): array
    {
        $prompt = (int) ($u['prompt_tokens'] ?? 0);
        $cached = (int) ($u['prompt_tokens_details']['cached_tokens'] ?? 0);
        return [
            'input_tokens' => max(0, $prompt - $cached),
            'output_tokens' => (int) ($u['completion_tokens'] ?? 0),
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens' => $cached,
        ];
    }

    public function messages(string $apiKey, array $payload, ?callable $tick = null): array
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            [$status, $body] = $this->request('POST', '/chat/completions', $apiKey, $this->toChat($payload, false), $this->timeout, $tick);
            if ($status === 200) {
                $json = json_decode($body, true);
                if (!is_array($json)) {
                    throw new \RuntimeException('Resposta inválida da API ' . Providers::label($this->provider) . '.');
                }
                return [
                    'type' => 'message',
                    'model' => (string) ($json['model'] ?? $payload['model']),
                    'content' => [['type' => 'text', 'text' => (string) ($json['choices'][0]['message']['content'] ?? '')]],
                    'stop_reason' => $json['choices'][0]['finish_reason'] ?? null,
                    'usage' => self::usage((array) ($json['usage'] ?? [])),
                ];
            }
            if (in_array($status, [429, 500, 502, 503], true) && $attempt < 3) {
                usleep(1000000 * 2 ** $attempt);
                continue;
            }
            $this->fail($status, $body);
        }
    }

    /** Streaming (SSE "data: {...}"); $onText recebe cada pedaço. Só repete se ainda não chegou texto. */
    public function messagesStream(string $apiKey, array $payload, callable $onText, ?callable $tick = null): array
    {
        $req = $this->toChat($payload, true);
        $attempt = 0;
        while (true) {
            $attempt++;
            $st = ['status' => 0, 'buf' => '', 'raw' => '', 'text' => '', 'usage' => [], 'stop' => null, 'emitted' => false, 'model' => $req['model']];
            $ch = curl_init($this->baseUrl . '/chat/completions');
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_HTTPHEADER => $this->headers($apiKey, true),
                CURLOPT_POSTFIELDS => json_encode($req, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $h) use (&$st) {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                        $st['status'] = (int) $m[1];
                    }
                    return strlen($h);
                },
                CURLOPT_WRITEFUNCTION => function ($ch, string $data) use (&$st, $onText, $tick) {
                    if ($st['status'] !== 200) {
                        $st['raw'] .= $data;
                        return strlen($data);
                    }
                    $st['buf'] .= str_replace("\r\n", "\n", $data);
                    while (($p = strpos($st['buf'], "\n")) !== false) {
                        $this->streamLine(substr($st['buf'], 0, $p), $st, $onText);
                        $st['buf'] = (string) substr($st['buf'], $p + 1);
                    }
                    if ($tick !== null) {
                        $tick();
                    }
                    return strlen($data);
                },
            ]);
            if ($tick !== null) {
                curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                curl_setopt($ch, CURLOPT_XFERINFOFUNCTION, static function () use ($tick) {
                    $tick();
                    return 0;
                });
            }
            $ok = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($ok === false && $st['status'] === 0) {
                throw new \RuntimeException('Sem ligação à API ' . Providers::label($this->provider) . ': ' . $err);
            }
            if ($st['status'] === 200) {
                if (trim($st['buf']) !== '') {
                    $this->streamLine($st['buf'], $st, $onText);
                }
                if ($ok === false) {
                    throw new \RuntimeException('Ligação à API ' . Providers::label($this->provider) . ' interrompida: ' . $err);
                }
                return [
                    'type' => 'message', 'model' => $st['model'],
                    'content' => [['type' => 'text', 'text' => $st['text']]],
                    'stop_reason' => $st['stop'],
                    'usage' => self::usage($st['usage']),
                ];
            }
            if (in_array($st['status'], [429, 500, 502, 503], true) && $attempt < 3) {
                usleep(1000000 * 2 ** $attempt);
                continue;
            }
            $this->fail($st['status'], $st['raw']);
        }
    }

    private function streamLine(string $line, array &$st, callable $onText): void
    {
        $line = trim($line);
        if (!str_starts_with($line, 'data:')) {
            return;
        }
        $data = trim(substr($line, 5));
        if ($data === '' || $data === '[DONE]') {
            return;
        }
        $ev = json_decode($data, true);
        if (!is_array($ev)) {
            return;
        }
        if (isset($ev['error'])) {
            throw new \RuntimeException('API ' . Providers::label($this->provider) . ' (stream): ' . ($ev['error']['message'] ?? 'erro'));
        }
        $st['model'] = (string) ($ev['model'] ?? $st['model']);
        if (!empty($ev['usage']) && is_array($ev['usage'])) {
            $st['usage'] = $ev['usage'];
        }
        $choice = $ev['choices'][0] ?? null;
        if (is_array($choice)) {
            $t = (string) ($choice['delta']['content'] ?? '');
            if ($t !== '') {
                $st['text'] .= $t;
                $st['emitted'] = true;
                $onText($t);
            }
            if (!empty($choice['finish_reason'])) {
                $st['stop'] = $choice['finish_reason'];
            }
        }
    }

    private function fail(int $status, string $body): never
    {
        $j = json_decode($body, true);
        $err = is_array($j) ? (string) ($j['error']['message'] ?? (is_array($j[0] ?? null) ? ($j[0]['error']['message'] ?? '') : ($j['message'] ?? ''))) : '';
        $err = $err !== '' ? $err : substr($body, 0, 300);
        $label = Providers::label($this->provider);
        switch ($status) {
            case 401:
            case 403:
                throw new UserError("A chave da API {$label} foi recusada. Verifique a chave em Acesso e segurança.");
            case 404:
                throw new UserError("O modelo não existe em {$label}: {$err}");
            case 429:
                throw new UserError("Limite de pedidos da API {$label} atingido. Aguarde um pouco e tente novamente.");
            case 400:
                throw new UserError("Pedido recusado pela API {$label}: {$err}");
            default:
                throw new \RuntimeException("API {$label}: HTTP {$status}: {$err}");
        }
    }

    private function headers(string $apiKey, bool $sse = false): array
    {
        $h = ['content-type: application/json'];
        if ($apiKey !== '') {
            $h[] = 'authorization: Bearer ' . $apiKey;
        }
        if ($sse) {
            $h[] = 'accept: text/event-stream';
        }
        return $h;
    }

    /** @return array{0:int,1:string} */
    private function request(string $method, string $path, string $apiKey, ?array $payload, int $timeout, ?callable $tick = null): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $this->headers($apiKey),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);
        if ($tick !== null) {
            curl_setopt($ch, CURLOPT_NOPROGRESS, false);
            curl_setopt($ch, CURLOPT_XFERINFOFUNCTION, static function () use ($tick) {
                $tick();
                return 0;
            });
        }
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException('Sem ligação à API ' . Providers::label($this->provider) . ': ' . $err);
        }
        return [$status, (string) $body];
    }
}
