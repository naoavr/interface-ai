<?php
/**
 * IDDMask v1.7.0 — perguntas à IA sobre os documentos de um projeto
 *
 * Poupança de tokens:
 *  1. Cache local (response_cache): pedido idêntico -> resposta guardada, 0 tokens.
 *  2. Prompt caching da Anthropic (cache_control):
 *       - instruções (fixas)                      -> 1.º ponto de cache
 *       - documentos inteiros, quando o âmbito é pequeno (≤ full_doc_words)
 *         e por isso sempre igual de pergunta para pergunta -> 2.º ponto
 *       - histórico da conversa                   -> 3.º ponto
 *     Âmbito grande: só os blocos mais relevantes (pesquisa vetorial local).
 *  3. Histórico limitado às últimas mensagens.
 *
 * Tudo o que sai para a API está mascarado. A resposta é reidentificada
 * localmente, só para o dono do projeto.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Chat
{
    private Workspace $ws;
    private App $app;
    private Db $db;

    /** mensagens recentes enviadas tal como estão */
    private const HISTORY_KEEP = 12;
    /** acima disto, as mais antigas são resumidas (em blocos, para a cache se manter estável) */
    private const HISTORY_MAX = 20;

    public const SUMMARY_PROMPT = <<<'TXT'
Resume a conversa seguinte entre um utilizador e um assistente sobre documentos de um projeto. Os dados pessoais estão substituídos por marcadores como [PESSOA_1]: mantém-nos exatamente como aparecem.
Inclui os factos apurados, as respostas dadas (com as fontes DOC_n quando existirem), decisões e perguntas que ficaram em aberto. Sê conciso (máximo 250 palavras), em português europeu, sem introdução.
TXT;

    public const BASE_PROMPT = <<<'TXT'
És um assistente que analisa os documentos de um projeto.

Por confidencialidade, os dados pessoais e sensíveis foram substituídos por marcadores entre parênteses retos, por exemplo [PESSOA_<n>], [NIF_<n>] ou [IBAN_<n>], em que <n> é um número. Cada marcador representa sempre o mesmo valor real em todos os documentos e conversas deste projeto.

Regras:
- Quando precisares de te referir a esses dados, usa os marcadores exatamente como aparecem. Serão substituídos pelos valores reais antes de a resposta chegar ao utilizador.
- Nunca tentes adivinhar, reconstruir ou descrever o valor real de um marcador.
- Não inventes marcadores que não aparecem no contexto.
- Os documentos são identificados como DOC_<número>. Indica as fontes no formato (DOC_<número>, p. <página>).
- Responde apenas com base nos documentos fornecidos. Se a informação não estiver lá, diz que não a encontraste.
- Responde em português europeu, salvo se o utilizador escrever noutra língua.
TXT;

    public function __construct(Workspace $ws)
    {
        $this->ws = $ws;
        $this->app = $ws->app();
        $this->db = $this->app->db;
    }

    /**
     * @param array{conversation_id?:int, folder_id?:int, recursive?:bool, document_ids?:int[], model?:string, max_tokens?:int, no_cache?:bool, tick?:callable} $opt
     */
    public function ask(int $projectId, string $question, array $opt = []): array
    {
        $project = $this->ws->project($projectId);
        $question = trim($question);
        if ($question === '') {
            throw new UserError('Escreva uma pergunta.');
        }
        $masker = $this->ws->masker($projectId);

        // ---------------- conversa e âmbito ----------------
        if (!empty($opt['conversation_id'])) {
            $conv = $this->ws->conversation((int) $opt['conversation_id'], true);   // só o autor continua
            if ((int) $conv['project_id'] !== $projectId) {
                throw new NotFound('Conversa');
            }
            $scope = $conv['scope'] ? json_decode((string) $conv['scope'], true) : [];
        } else {
            $scope = [
                'folder_id' => isset($opt['folder_id']) ? (int) $opt['folder_id'] : null,
                'recursive' => $opt['recursive'] ?? true,
                'document_ids' => array_values(array_map('intval', $opt['document_ids'] ?? [])),
            ];
            $conv = null;
        }
        $docIds = $this->scopeDocuments($projectId, $scope);

        // ---------------- mascarar a pergunta ----------------
        $qMasked = $masker->maskText($question);

        // ---------------- políticas por tipo (v2.5.0) ----------------
        $policies = Policies::of($project);
        $hit = Policies::check($qMasked, $policies);
        if ($hit['block']) {
            $this->app->audit($this->ws->userId, $projectId, 'policy_blocked', ['types' => $hit['block']]);
            throw new UserError('Este projeto não permite enviar à IA: ' . Policies::labels($hit['block']) . '. Retire esses dados da pergunta.');
        }
        if ($hit['warn'] && empty($opt['confirm'])) {
            throw new PolicyWarning('A pergunta contém ' . Policies::labels($hit['warn']) . '. Vai sair mascarado, mas este projeto pede confirmação antes de enviar.');
        }
        if ($hit['warn']) {
            $this->app->audit($this->ws->userId, $projectId, 'policy_warn_confirmed', ['types' => $hit['warn']]);
        }

        if ($conv === null) {
            $convId = $this->db->insert(
                'INSERT INTO conversations (project_id, user_id, title, scope) VALUES (?, ?, ?, ?)',
                [$projectId, $this->ws->userId, mb_substr($qMasked, 0, 120), json_encode($scope)]
            );
        } else {
            $convId = (int) $conv['id'];
        }

        // ---------------- contexto ----------------
        $ttl = $project['cache_ttl'] === '1h' ? '1h' : '5m';
        $cc = $ttl === '1h' ? ['type' => 'ephemeral', 'ttl' => '1h'] : ['type' => 'ephemeral'];

        $system = [[
            'type' => 'text',
            'text' => self::BASE_PROMPT . (trim((string) $project['instructions']) !== ''
                ? "\n\nInstruções deste projeto:\n" . trim((string) $project['instructions']) : ''),
            'cache_control' => $cc,
        ]];

        $mode = 'none';
        $sourceChunks = [];
        $ragContext = '';
        if ($docIds) {
            $chars = (int) $this->db->value(
                'SELECT COALESCE(SUM(CHAR_LENGTH(text_masked)), 0) FROM document_pages WHERE document_id IN (' . Db::in($docIds) . ')',
                $docIds
            );
            if ($chars / 6 <= (int) $project['full_doc_words']) {
                $mode = 'full';
                $system[] = ['type' => 'text', 'text' => $this->fullDocuments($docIds), 'cache_control' => $cc];
                $sourceChunks = ['documents' => $docIds];
            } else {
                $mode = 'search';
                $k = $this->app->config->int('app', 'search_top_k', 8);
                $hits = $this->search($projectId, $docIds, $qMasked, $k);
                $sourceChunks = ['chunks' => array_map(static fn($h) => (int) $h['id'], $hits)];
                $parts = [];
                foreach ($hits as $h) {
                    $pg = $h['page_from'] === $h['page_to'] ? $h['page_from'] : "{$h['page_from']}-{$h['page_to']}";
                    $parts[] = "<excerto doc=\"DOC_{$h['document_id']}\" paginas=\"{$pg}\">\n{$h['text_masked']}\n</excerto>";
                }
                $ragContext = "Excertos relevantes dos documentos:\n\n" . implode("\n\n", $parts) . "\n\n";
            }
        }

        // ---------------- modelo ----------------
        $model = $this->chooseModel((string) ($opt['model'] ?? $project['default_model']), $question, $convId);

        // ---------------- histórico (com resumo das mensagens antigas) ----------------
        $convRow = $this->db->one('SELECT summary_masked, summary_upto FROM conversations WHERE id = ?', [$convId]);
        $upto = (int) ($convRow['summary_upto'] ?? 0);
        $summary = (string) ($convRow['summary_masked'] ?? '');
        $history = $this->db->all(
            'SELECT id, role, content_masked FROM messages WHERE conversation_id = ? AND id > ? ORDER BY id', [$convId, $upto]
        );
        if (count($history) > self::HISTORY_MAX) {
            $old = array_slice($history, 0, count($history) - self::HISTORY_KEEP);
            $new = $this->summarize($projectId, $convId, $summary, $old, $model);
            if ($new !== null) {
                $summary = $new;
                $history = array_slice($history, -self::HISTORY_KEEP);
            } else {
                $history = array_slice($history, -self::HISTORY_KEEP); // sem resumo: fica só a janela recente
            }
        }
        while ($history && $history[0]['role'] === 'assistant') {
            array_shift($history); // a API exige começar por "user"
        }
        if ($summary !== '') {
            $system[] = ['type' => 'text', 'text' => "Resumo da parte anterior desta conversa:\n" . $summary, 'cache_control' => $cc];
        }
        $messages = [];
        foreach ($history as $h) {
            $messages[] = ['role' => $h['role'], 'content' => [['type' => 'text', 'text' => $h['content_masked']]]];
        }
        if ($messages) {
            $last = count($messages) - 1;
            $messages[$last]['content'][0]['cache_control'] = $cc;
        }
        $messages[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => $ragContext . $qMasked]]];

        $payload = [
            'model' => $model,
            'max_tokens' => (int) ($opt['max_tokens'] ?? $this->app->config->int('anthropic', 'max_tokens', 4096)),
            'system' => $system,
            'messages' => $messages,
        ];

        $payload = Policies::applyPayload($payload, $policies);

        // ---------------- cache local ----------------
        $cacheKey = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE), true);
        $cached = empty($opt['no_cache']) ? $this->db->one(
            'SELECT id, response_masked FROM response_cache
             WHERE project_id = ? AND cache_key = ? AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())',
            [$projectId, $cacheKey]
        ) : null;

        $usage = ['input_tokens' => 0, 'output_tokens' => 0, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0];
        $keySource = 'none';
        if ($cached) {
            $answerMasked = (string) $cached['response_masked'];
            $this->db->run('UPDATE response_cache SET hits = hits + 1, last_hit_at = UTC_TIMESTAMP() WHERE id = ?', [$cached['id']]);
            if (isset($opt['on_text']) && is_callable($opt['on_text'])) {
                ($opt['on_text'])($masker->unmask($answerMasked));
            }
            $fromCache = true;
            $cost = 0.0;
        } else {
            try {
                $provider = Providers::of($this->db, $model);
                $key = $this->app->users()->resolveApiKey($this->ws->userId, true, $provider);
                $keySource = $key['source'];
                $client = $this->app->llm($provider);
                if (isset($opt['on_text']) && is_callable($opt['on_text'])) {
                    // streaming: cada pedaço sai já reidentificado, sem cortar marcadores a meio
                    $su = new StreamUnmasker($masker);
                    $onText = $opt['on_text'];
                    try {
                        $res = $client->messagesStream($key['key'], $payload, static function (string $t) use ($su, $onText) {
                            $out = $su->push($t);
                            if ($out !== '') {
                                $onText($out);
                            }
                        }, $opt['tick'] ?? null);
                    } finally {
                        sodium_memzero($key['key']);
                    }
                    $rest = $su->flush();
                    if ($rest !== '') {
                        $onText($rest);
                    }
                } else {
                    $res = $client->messages($key['key'], $payload, $opt['tick'] ?? null);
                    sodium_memzero($key['key']);
                }
            } catch (\Throwable $e) {
                if ($conv === null) {
                    // conversa nova sem resposta (limite atingido, chave recusada, falha): não deixar uma conversa vazia
                    $this->db->run('DELETE FROM conversations WHERE id = ?', [$convId]);
                }
                throw $e;
            }
            $answerMasked = '';
            foreach ($res['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $answerMasked .= $block['text'];
                }
            }
            $usage = array_merge($usage, array_intersect_key($res['usage'] ?? [], $usage));
            $usage['cache_creation'] = $res['usage']['cache_creation'] ?? null;
            $fromCache = false;
            $cost = $this->cost($model, $usage, $ttl);
            $days = (int) $this->app->setting('response_cache_ttl_days', '30');
            $this->db->run(
                'INSERT INTO response_cache (project_id, cache_key, model, response_masked, input_tokens, output_tokens, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, IF(? > 0, UTC_TIMESTAMP() + INTERVAL ? DAY, NULL))
                 ON DUPLICATE KEY UPDATE response_masked = VALUES(response_masked), expires_at = VALUES(expires_at)',
                [$projectId, $cacheKey, $model, $answerMasked, (int) $usage['input_tokens'], (int) $usage['output_tokens'], $days, $days]
            );
        }

        // ---------------- gravar ----------------
        $this->db->tx(function (Db $db) use ($convId, $qMasked, $answerMasked, $sourceChunks, $model, $fromCache, $projectId, $usage, $keySource, $cost) {
            $db->run('INSERT INTO messages (conversation_id, role, content_masked) VALUES (?, ?, ?)', [$convId, 'user', $qMasked]);
            $db->run(
                'INSERT INTO messages (conversation_id, role, content_masked, source_chunks, model, from_cache) VALUES (?, ?, ?, ?, ?, ?)',
                [$convId, 'assistant', $answerMasked, json_encode($sourceChunks), $model, $fromCache ? 1 : 0]
            );
            $db->run('UPDATE conversations SET updated_at = UTC_TIMESTAMP() WHERE id = ?', [$convId]);
            $db->run(
                'INSERT INTO api_usage (project_id, user_id, conversation_id, kind, key_source, model, input_tokens, output_tokens,
                                        cache_creation_tokens, cache_read_tokens, from_local_cache, cost_usd)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$projectId, $this->ws->userId, $convId, 'chat', $keySource, $model, (int) $usage['input_tokens'], (int) $usage['output_tokens'],
                 (int) $usage['cache_creation_input_tokens'], (int) $usage['cache_read_input_tokens'], $fromCache ? 1 : 0, $cost]
            );
        });
        if (!$fromCache && $keySource !== 'local') {
            $this->app->limits()->afterSpend($this->ws->userId, $keySource);
        }
        $this->app->audit($this->ws->userId, $projectId, 'send_to_ai', [
            'conversation_id' => $convId, 'mode' => $mode, 'local_cache' => $fromCache, 'key_source' => $keySource,
        ]);

        return [
            'conversation_id' => $convId,
            'answer' => $masker->unmask($answerMasked),
            'answer_masked' => $answerMasked,
            'question_masked' => $qMasked,
            'mode' => $mode,
            'sources' => $this->sources($projectId, $sourceChunks),
            'from_local_cache' => $fromCache,
            'key_source' => $keySource,
            'usage' => $usage,
            'cost_usd' => $cost,
        ];
    }

    /**
     * Modelo a usar. "auto": numa conversa já iniciada mantém o modelo dela (a cache
     * da Anthropic é por modelo); numa nova escolhe pela pergunta.
     */
    private function chooseModel(string $requested, string $question, int $convId): string
    {
        if ($requested !== 'auto') {
            return $requested;
        }
        $prev = $this->db->value(
            "SELECT model FROM messages WHERE conversation_id = ? AND role = 'assistant' AND model IS NOT NULL ORDER BY id DESC LIMIT 1",
            [$convId]
        );
        if ($prev) {
            return (string) $prev;
        }
        return $this->app->config->str('models', self::route($question), [
            'fast' => 'claude-haiku-5-5', 'balanced' => 'claude-sonnet-5-5', 'strong' => 'claude-opus-5-5',
        ][self::route($question)]);
    }

    /** fast | balanced | strong, a partir do texto da pergunta. */
    public static function route(string $q): string
    {
        $t = mb_strtolower(trim($q));
        $words = Text::words($t);
        if (preg_match('/\b(analis|compar|avali|risco|parecer|fundament|argument|estrat[ée]g|implica[çc]|interpret|contradi|inconsist|redig|elabor|minuta|recurso|contesta)/u', $t)
            || $words > 80) {
            return 'strong';
        }
        if ($words <= 20 && preg_match('/^(qual|quais|quando|quanto|quantos|quantas|quem|onde|que |o que|existe|existem|há |tem |a que|em que|de que)/u', $t)) {
            return 'fast';
        }
        return 'balanced';
    }

    /** Resume mensagens antigas com o modelo rápido; devolve o resumo novo ou null se falhar. */
    private function summarize(int $projectId, int $convId, string $previous, array $old, string $chatModel = ''): ?string
    {
        $project = $this->ws->project($projectId);
        $text = ($previous !== '' ? "Resumo anterior:\n{$previous}\n\n" : '') . "Mensagens a resumir:\n";
        foreach ($old as $m) {
            $text .= ($m['role'] === 'user' ? 'Utilizador: ' : 'Assistente: ') . $m['content_masked'] . "\n\n";
        }
        $text = Policies::apply($text, Policies::of($project));
        // v2.3.0: resume com o modelo rápido da Anthropic se a conversa for na Anthropic; senão com o próprio modelo
        $provider = $chatModel !== '' ? Providers::of($this->db, $chatModel) : 'anthropic';
        $model = $provider === 'anthropic' ? $this->app->config->str('models', 'fast', 'claude-haiku-5-5') : $chatModel;
        try {
            $key = $this->app->users()->resolveApiKey($this->ws->userId, true, $provider);
            $res = $this->app->llm($provider)->messages($key['key'], [
                'model' => $model, 'max_tokens' => 800,
                'system' => [['type' => 'text', 'text' => self::SUMMARY_PROMPT]],
                'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => $text]]]],
            ]);
            sodium_memzero($key['key']);
        } catch (\Throwable $e) {
            error_log('IDDMask resumo: ' . $e->getMessage());
            return null;
        }
        $summary = '';
        foreach ($res['content'] ?? [] as $b) {
            if (($b['type'] ?? '') === 'text') {
                $summary .= $b['text'];
            }
        }
        $summary = trim($summary);
        if ($summary === '') {
            return null;
        }
        $u = array_merge(['input_tokens' => 0, 'output_tokens' => 0, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0], $res['usage'] ?? []);
        $lastId = (int) end($old)['id'];
        $this->db->run('UPDATE conversations SET summary_masked = ?, summary_upto = ? WHERE id = ?', [$summary, $lastId, $convId]);
        $this->db->run(
            "INSERT INTO api_usage (project_id, user_id, conversation_id, kind, key_source, model, input_tokens, output_tokens, cost_usd)
             VALUES (?, ?, ?, 'summary', ?, ?, ?, ?, ?)",
            [$projectId, $this->ws->userId, $convId, $key['source'] ?? 'own', $model, (int) $u['input_tokens'], (int) $u['output_tokens'],
             Pricing::cost($this->db, $model, $u)]
        );
        if (($key['source'] ?? '') !== 'local') {
            $this->app->limits()->afterSpend($this->ws->userId, (string) ($key['source'] ?? 'own'));
        }
        return $summary;
    }

    /** Documentos prontos dentro do âmbito (pasta/subpastas e/ou lista). */
    private function scopeDocuments(int $projectId, array $scope): array
    {
        $sql = "SELECT id FROM documents WHERE project_id = ? AND status = 'ready'";
        $params = [$projectId];
        if (($scope['folder_id'] ?? null) !== null) {
            $folders = $this->ws->folderSubtree($projectId, (int) $scope['folder_id'], (bool) ($scope['recursive'] ?? true));
            $sql .= ' AND folder_id IN (' . Db::in($folders) . ')';
            $params = array_merge($params, $folders);
        }
        if (!empty($scope['document_ids'])) {
            $ids = array_map('intval', $scope['document_ids']);
            foreach ($ids as $id) {
                $this->ws->document($id); // garante que o utilizador tem acesso
            }
            $sql .= ' AND id IN (' . Db::in($ids) . ')';
            $params = array_merge($params, $ids);
        }
        return array_map('intval', array_column($this->db->all($sql . ' ORDER BY id', $params), 'id'));
    }

    /** Documentos inteiros, em ordem fixa (prefixo estável = prompt cache). */
    private function fullDocuments(array $docIds): string
    {
        $out = "Documentos do projeto:\n\n";
        $current = null;
        foreach ($this->db->all(
            'SELECT document_id, page_no, text_masked FROM document_pages
             WHERE document_id IN (' . Db::in($docIds) . ') ORDER BY document_id, page_no',
            $docIds
        ) as $p) {
            if ($current !== $p['document_id']) {
                if ($current !== null) {
                    $out .= "</documento>\n\n";
                }
                $current = $p['document_id'];
                $out .= "<documento id=\"DOC_{$current}\">\n";
            }
            $out .= "[p. {$p['page_no']}]\n{$p['text_masked']}\n";
        }
        return $current !== null ? $out . "</documento>\n" : $out;
    }

    /** Pesquisa vetorial exata, só nos documentos do âmbito. */
    public function search(int $projectId, array $docIds, string $maskedQuery, int $k = 8): array
    {
        $this->ws->project($projectId);
        if (!$docIds) {
            return [];
        }
        $vec = $this->app->nlp()->embed([$maskedQuery])['embeddings'][0];
        return $this->db->all(
            'SELECT id, document_id, page_from, page_to, text_masked,
                    VEC_DISTANCE_COSINE(embedding, VEC_FromText(?)) AS dist
             FROM chunks
             WHERE project_id = ? AND document_id IN (' . Db::in($docIds) . ')
             ORDER BY dist LIMIT ' . max(1, min(50, $k)),
            array_merge([json_encode($vec), $projectId], $docIds)
        );
    }

    public function sources(int $projectId, array $src): array
    {
        $out = [];
        if (!empty($src['chunks'])) {
            foreach ($this->db->all(
                'SELECT c.document_id, d.original_name, c.page_from, c.page_to FROM chunks c
                 JOIN documents d ON d.id = c.document_id
                 WHERE c.project_id = ? AND c.id IN (' . Db::in($src['chunks']) . ')',
                array_merge([$projectId], $src['chunks'])
            ) as $r) {
                $out[] = ['document_id' => (int) $r['document_id'], 'name' => $r['original_name'],
                          'pages' => $r['page_from'] === $r['page_to'] ? (string) $r['page_from'] : "{$r['page_from']}-{$r['page_to']}"];
            }
        } elseif (!empty($src['documents'])) {
            foreach ($this->db->all(
                'SELECT id, original_name FROM documents WHERE project_id = ? AND id IN (' . Db::in($src['documents']) . ')',
                array_merge([$projectId], $src['documents'])
            ) as $r) {
                $out[] = ['document_id' => (int) $r['id'], 'name' => $r['original_name'], 'pages' => null];
            }
        }
        return $out;
    }

    /** Custo em USD com base em model_prices (se o modelo lá estiver). */
    private function cost(string $model, array $u, string $ttl): float
    {
        return Pricing::cost($this->db, $model, $u, $ttl);
    }
}
