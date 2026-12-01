<?php
/**
 * IDDMask v1.2.0 — perguntas à IA sobre os documentos de um projeto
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

    private const HISTORY_MESSAGES = 12;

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
            $conv = $this->ws->conversation((int) $opt['conversation_id']);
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

        // ---------------- histórico ----------------
        $messages = [];
        $history = array_reverse($this->db->all(
            'SELECT role, content_masked FROM messages WHERE conversation_id = ? ORDER BY id DESC LIMIT ' . self::HISTORY_MESSAGES,
            [$convId]
        ));
        if ($history && $history[0]['role'] === 'assistant') {
            array_shift($history); // a API exige começar por "user"
        }
        foreach ($history as $h) {
            $messages[] = ['role' => $h['role'], 'content' => [['type' => 'text', 'text' => $h['content_masked']]]];
        }
        if ($messages) {
            $last = count($messages) - 1;
            $messages[$last]['content'][0]['cache_control'] = $cc;
        }
        $messages[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => $ragContext . $qMasked]]];

        $model = (string) ($opt['model'] ?? $project['default_model']);
        $payload = [
            'model' => $model,
            'max_tokens' => (int) ($opt['max_tokens'] ?? $this->app->config->int('anthropic', 'max_tokens', 4096)),
            'system' => $system,
            'messages' => $messages,
        ];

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
            $fromCache = true;
            $cost = 0.0;
        } else {
            $key = $this->app->users()->resolveApiKey($this->ws->userId);
            $keySource = $key['source'];
            $res = $this->app->anthropic()->messages($key['key'], $payload, $opt['tick'] ?? null);
            sodium_memzero($key['key']);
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
                $this->ws->document($id); // garante que é do utilizador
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
        $p = $this->db->one('SELECT * FROM model_prices WHERE model = ?', [$model]);
        if (!$p) {
            return 0.0;
        }
        $in = (float) $p['input_per_mtok'];
        $out = (float) $p['output_per_mtok'];
        $cc = $u['cache_creation'] ?? null;
        if (is_array($cc) && (isset($cc['ephemeral_5m_input_tokens']) || isset($cc['ephemeral_1h_input_tokens']))) {
            $write = (int) ($cc['ephemeral_5m_input_tokens'] ?? 0) * $in * (float) $p['cache_write_mult']
                   + (int) ($cc['ephemeral_1h_input_tokens'] ?? 0) * $in * (float) $p['cache_write_1h_mult'];
        } else {
            $mult = $ttl === '1h' ? (float) $p['cache_write_1h_mult'] : (float) $p['cache_write_mult'];
            $write = (int) $u['cache_creation_input_tokens'] * $in * $mult;
        }
        $total = (int) $u['input_tokens'] * $in
               + $write
               + (int) $u['cache_read_input_tokens'] * $in * (float) $p['cache_read_mult']
               + (int) $u['output_tokens'] * $out;
        return round($total / 1_000_000, 6);
    }
}
