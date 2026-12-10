<?php
/**
 * IDDMask v1.7.0 — análise em massa pela Batch API (50% do preço)
 *
 * Para cada documento pronto no âmbito (projeto ou pasta), pede à IA os
 * metadados (tipo, resumo, partes, datas, valores, prazos) a partir do texto
 * MASCARADO. Os resultados ficam em document_metadata (também mascarados)
 * e passam a responder a perguntas por SQL, sem gastar tokens.
 *
 * Tudo corre dentro da Workspace do dono do projeto.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Batch
{
    private Workspace $ws;
    private App $app;
    private Db $db;

    /** limite de texto por documento (~80 000 tokens) */
    private const MAX_CHARS = 300000;

    public const PROMPT = <<<'TXT'
Vais extrair metadados de um documento de um projeto. Os dados pessoais foram substituídos por marcadores entre parênteses retos (ex.: [PESSOA_3], [NIF_1]). Mantém os marcadores exatamente como aparecem; nunca tentes adivinhar o valor real.

Responde APENAS com um objeto JSON válido, sem texto antes ou depois, com esta estrutura:
{
  "tipo": "tipo de documento em poucas palavras (ex.: contrato de prestação de serviços, fatura, carta, petição)",
  "resumo": "resumo objetivo em 1 a 3 frases",
  "partes": ["pessoas ou entidades envolvidas, com o marcador ou o nome tal como aparecem"],
  "datas": [{"descricao": "o que acontece nessa data", "data": "AAAA-MM-DD"}],
  "prazos": [{"descricao": "obrigação ou prazo", "data": "AAAA-MM-DD"}],
  "valores": [{"descricao": "a que se refere", "valor": 1234.56, "moeda": "EUR"}]
}

Regras: usa listas vazias quando não houver dados; datas sempre em AAAA-MM-DD (omite a entrada se a data não for determinável); valores como número com ponto decimal; escreve em português europeu.
TXT;

    public function __construct(Workspace $ws)
    {
        $this->ws = $ws;
        $this->app = $ws->app();
        $this->db = $this->app->db;
    }

    /** Lotes do projeto (mais recentes primeiro). */
    public function list(int $projectId): array
    {
        $this->ws->project($projectId);
        return $this->db->all(
            'SELECT id, task, model, key_source, scope, status, request_count, succeeded, failed, error_msg, cost_usd,
                    created_at, submitted_at, ended_at, imported_at
             FROM batches WHERE project_id = ? ORDER BY id DESC LIMIT 50',
            [$projectId]
        );
    }

    private function batch(int $batchId): array
    {
        $b = $this->db->one('SELECT b.* FROM batches b WHERE b.id = ?', [$batchId]);
        if (!$b) {
            throw new NotFound('Lote');
        }
        try {
            $b['role'] = $this->ws->project((int) $b['project_id'])['role'];
        } catch (NotFound $e) {
            throw new NotFound('Lote');
        }
        return $b;
    }

    /** Envia um lote com todos os documentos prontos do âmbito. */
    public function start(int $projectId, ?int $folderId, bool $recursive, ?string $model = null, bool $onlyMissing = false): int
    {
        $project = $this->ws->project($projectId, 'editor');
        $model = $model ?: (string) $project['batch_model'];
        if (!preg_match('/^[a-z0-9._-]{3,64}$/', $model)) {
            throw new UserError('Modelo inválido.');
        }
        if (Providers::of($this->db, $model) !== 'anthropic') {
            throw new UserError('A análise em massa só funciona com modelos da Anthropic (Batch API).');
        }
        if ($this->db->value(
            "SELECT COUNT(*) FROM batches WHERE project_id = ? AND status IN ('submitted','in_progress')", [$projectId]
        )) {
            throw new UserError('Já há uma análise em curso neste projeto. Aguarde que termine.');
        }

        $sql = "SELECT d.id FROM documents d WHERE d.project_id = ? AND d.status = 'ready'";
        $params = [$projectId];
        if ($folderId !== null) {
            $ids = $this->ws->folderSubtree($projectId, $folderId, $recursive);
            $sql .= ' AND d.folder_id IN (' . Db::in($ids) . ')';
            $params = array_merge($params, $ids);
        }
        if ($onlyMissing) {
            $sql .= ' AND NOT EXISTS (SELECT 1 FROM document_metadata m WHERE m.document_id = d.id)';
        }
        $docIds = array_map('intval', array_column($this->db->all($sql . ' ORDER BY d.id', $params), 'id'));
        if (!$docIds) {
            throw new UserError($onlyMissing ? 'Todos os documentos deste âmbito já foram analisados.' : 'Não há documentos prontos neste âmbito.');
        }
        if (count($docIds) > 10000) {
            throw new UserError('Demasiados documentos para um só lote (máximo 10 000). Analise por pastas.');
        }

        $cc = ['type' => 'ephemeral', 'ttl' => '1h']; // a mesma instrução em todos os pedidos -> cache partilhada
        $requests = [];
        foreach ($docIds as $id) {
            $text = Policies::apply($this->documentText($id), Policies::of($project));
            $requests[] = [
                'custom_id' => 'd' . $id,
                'params' => [
                    'model' => $model,
                    'max_tokens' => 2048,
                    'system' => [['type' => 'text', 'text' => self::PROMPT, 'cache_control' => $cc]],
                    'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => $text]]]],
                ],
            ];
        }

        $key = $this->app->users()->resolveApiKey($this->ws->userId);
        $res = $this->app->anthropic()->createBatch($key['key'], $requests);
        sodium_memzero($key['key']);
        $providerId = (string) ($res['id'] ?? '');
        if ($providerId === '') {
            throw new \RuntimeException('A API não devolveu o identificador do lote.');
        }

        $batchId = $this->db->tx(function (Db $db) use ($projectId, $providerId, $model, $key, $folderId, $recursive, $docIds) {
            $id = $db->insert(
                "INSERT INTO batches (project_id, provider_batch_id, task, model, key_source, scope, status, request_count, created_by, submitted_at)
                 VALUES (?, ?, 'metadata', ?, ?, ?, 'submitted', ?, ?, UTC_TIMESTAMP())",
                [$projectId, $providerId, $model, $key['source'] === 'platform' ? 'platform' : 'own',
                 json_encode(['folder_id' => $folderId, 'recursive' => $recursive]), count($docIds), $this->ws->userId]
            );
            foreach ($docIds as $d) {
                $db->run('INSERT INTO batch_items (batch_id, custom_id, document_id) VALUES (?, ?, ?)', [$id, 'd' . $d, $d]);
            }
            return $id;
        });
        $this->app->jobs()->enqueue('batch_poll', $this->ws->userId, $projectId, null, ['batch_id' => $batchId],
            $this->app->config->int('app', 'batch_poll_delay', 120));
        $this->app->audit($this->ws->userId, $projectId, 'batch_submitted', ['batch_id' => $batchId, 'documents' => count($docIds), 'model' => $model]);
        return $batchId;
    }

    private function documentText(int $docId): string
    {
        $out = "<documento id=\"DOC_{$docId}\">\n";
        $len = 0;
        foreach ($this->db->all('SELECT page_no, text_masked FROM document_pages WHERE document_id = ? ORDER BY page_no', [$docId]) as $p) {
            $chunk = "[p. {$p['page_no']}]\n{$p['text_masked']}\n";
            if ($len + mb_strlen($chunk) > self::MAX_CHARS) {
                $out .= "[… documento truncado por ser muito longo]\n";
                break;
            }
            $out .= $chunk;
            $len += mb_strlen($chunk);
        }
        return $out . '</documento>';
    }

    /**
     * Consulta o lote; quando termina, importa os resultados.
     * @return bool true se ainda está a correr (voltar a consultar mais tarde)
     */
    public function poll(int $batchId): bool
    {
        $b = $this->batch($batchId);
        if (!in_array($b['status'], ['submitted', 'in_progress', 'ended'], true)) {
            return false;
        }
        $key = $this->app->users()->resolveApiKey($this->ws->userId, false);   // já pago: consultar não gasta
        try {
            $info = $this->app->anthropic()->getBatch($key['key'], (string) $b['provider_batch_id']);
            $status = (string) ($info['processing_status'] ?? '');
            if ($status !== 'ended') {
                $this->db->run("UPDATE batches SET status = 'in_progress' WHERE id = ?", [$batchId]);
                return true;
            }
            $this->db->run("UPDATE batches SET status = 'ended', ended_at = UTC_TIMESTAMP() WHERE id = ?", [$batchId]);
            $url = (string) ($info['results_url'] ?? '');
            if ($url === '') {
                return true;
            }
            $jsonl = $this->app->anthropic()->batchResults($key['key'], $url);
        } finally {
            sodium_memzero($key['key']);
        }
        $this->import($b, $jsonl);
        return false;
    }

    public function cancel(int $batchId): void
    {
        $b = $this->batch($batchId);
        if ((int) $b['created_by'] !== $this->ws->userId && !Workspace::can($b['role'], 'gestor')) {
            throw new UserError('Só quem enviou o lote (ou um gestor do projeto) o pode cancelar.');
        }
        if (!in_array($b['status'], ['submitted', 'in_progress'], true)) {
            throw new UserError('Este lote já não está em curso.');
        }
        $key = $this->app->users()->resolveApiKey($this->ws->userId, false);
        $this->app->anthropic()->cancelBatch($key['key'], (string) $b['provider_batch_id']);
        sodium_memzero($key['key']);
        $this->app->audit($this->ws->userId, (int) $b['project_id'], 'batch_canceled', ['batch_id' => $batchId]);
    }

    private function import(array $b, string $jsonl): void
    {
        $batchId = (int) $b['id'];
        $items = [];
        foreach ($this->db->all('SELECT custom_id, document_id FROM batch_items WHERE batch_id = ?', [$batchId]) as $r) {
            $items[$r['custom_id']] = (int) $r['document_id'];
        }
        $usage = ['input_tokens' => 0, 'output_tokens' => 0, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0];
        $ok = 0;
        $fail = 0;
        $cost = 0.0;

        foreach (preg_split('/\r?\n/', $jsonl) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = json_decode($line, true);
            $cid = (string) ($row['custom_id'] ?? '');
            if (!is_array($row) || !isset($items[$cid])) {
                continue;
            }
            $docId = $items[$cid];
            $type = (string) ($row['result']['type'] ?? 'errored');
            if ($type !== 'succeeded') {
                $fail++;
                $msg = (string) ($row['result']['error']['error']['message'] ?? $row['result']['error']['message'] ?? $type);
                $this->db->run('UPDATE batch_items SET status = ?, error_msg = ? WHERE batch_id = ? AND custom_id = ?',
                    [in_array($type, ['errored', 'canceled', 'expired'], true) ? $type : 'errored', mb_substr($msg, 0, 1000), $batchId, $cid]);
                continue;
            }
            $msg = $row['result']['message'] ?? [];
            $u = $msg['usage'] ?? [];
            foreach ($usage as $k => $v) {
                $usage[$k] += (int) ($u[$k] ?? 0);
            }
            $cost += Pricing::cost($this->db, (string) $b['model'], $u, '1h', true);
            $text = '';
            foreach ($msg['content'] ?? [] as $blk) {
                if (($blk['type'] ?? '') === 'text') {
                    $text .= $blk['text'];
                }
            }
            $data = self::parseJson($text);
            if ($data === null) {
                $fail++;
                $this->db->run("UPDATE batch_items SET status = 'errored', error_msg = 'Resposta sem JSON válido' WHERE batch_id = ? AND custom_id = ?", [$batchId, $cid]);
                continue;
            }
            $this->storeMetadata($docId, $batchId, (string) $b['model'], $data);
            $this->db->run("UPDATE batch_items SET status = 'succeeded' WHERE batch_id = ? AND custom_id = ?", [$batchId, $cid]);
            $ok++;
        }

        $this->db->tx(function (Db $db) use ($b, $batchId, $ok, $fail, $cost, $usage) {
            $db->run(
                "UPDATE batches SET status = 'imported', succeeded = ?, failed = ?, cost_usd = ?, imported_at = UTC_TIMESTAMP() WHERE id = ?",
                [$ok, $fail, $cost, $batchId]
            );
            $db->run(
                "INSERT INTO api_usage (project_id, user_id, kind, key_source, model, input_tokens, output_tokens,
                                        cache_creation_tokens, cache_read_tokens, cost_usd)
                 VALUES (?, ?, 'batch', ?, ?, ?, ?, ?, ?, ?)",
                [(int) $b['project_id'], $this->ws->userId, $b['key_source'], $b['model'], $usage['input_tokens'], $usage['output_tokens'],
                 $usage['cache_creation_input_tokens'], $usage['cache_read_input_tokens'], $cost]
            );
        });
        $this->app->limits()->afterSpend($this->ws->userId, (string) $b['key_source']);
        $this->app->audit($this->ws->userId, (int) $b['project_id'], 'batch_imported', ['batch_id' => $batchId, 'ok' => $ok, 'failed' => $fail]);
    }

    /** Extrai o primeiro objeto JSON da resposta (tolera ```json … ```). */
    public static function parseJson(string $text): ?array
    {
        $text = trim($text);
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $data = json_decode(substr($text, $start, $end - $start + 1), true);
        return is_array($data) ? $data : null;
    }

    private static function date(?string $d): ?string
    {
        if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($d), $m)) {
            return null;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? trim($d) : null;
    }

    private function storeMetadata(int $docId, int $batchId, string $model, array $d): void
    {
        $rows = [];
        $str = static fn($v, int $max = 2000) => mb_substr(trim((string) (is_scalar($v) ? $v : '')), 0, $max);
        if ($str($d['tipo'] ?? '') !== '') {
            $rows[] = ['tipo', $str($d['tipo'], 200), null, null];
        }
        if ($str($d['resumo'] ?? '') !== '') {
            $rows[] = ['resumo', $str($d['resumo']), null, null];
        }
        foreach (array_slice((array) ($d['partes'] ?? []), 0, 50) as $p) {
            if ($str($p) !== '') {
                $rows[] = ['parte', $str($p, 300), null, null];
            }
        }
        foreach (['datas' => 'data', 'prazos' => 'prazo'] as $src => $key) {
            foreach (array_slice((array) ($d[$src] ?? []), 0, 100) as $x) {
                if (is_array($x) && ($dt = self::date($x['data'] ?? null))) {
                    $rows[] = [$key, $str($x['descricao'] ?? '', 500) ?: '—', $dt, null];
                }
            }
        }
        foreach (array_slice((array) ($d['valores'] ?? []), 0, 100) as $x) {
            if (is_array($x) && is_numeric($x['valor'] ?? null)) {
                $moeda = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) ($x['moeda'] ?? 'EUR')), 0, 3)) ?: 'EUR';
                $rows[] = ['valor', ($str($x['descricao'] ?? '', 480) ?: '—') . " ({$moeda})", null, round((float) $x['valor'], 4)];
            }
        }
        $this->db->tx(function (Db $db) use ($docId, $batchId, $model, $rows) {
            $db->run('DELETE FROM document_metadata WHERE document_id = ?', [$docId]);
            foreach ($rows as [$k, $v, $dt, $n]) {
                $db->run(
                    'INSERT INTO document_metadata (document_id, batch_id, meta_key, meta_value, value_date, value_num, model) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$docId, $batchId, $k, $v, $dt, $n, $model]
                );
            }
        });
    }

    /**
     * Metadados do projeto com filtros, já com os valores reais repostos (só para o dono).
     * @param array{folder_id?:?int, tipo?:string, data_de?:string, data_ate?:string, valor_min?:string, texto?:string} $f
     */
    public function metadata(int $projectId, array $f = []): array
    {
        $this->ws->project($projectId);
        $sql = 'SELECT d.id, d.original_name, fo.path AS folder_path FROM documents d
                LEFT JOIN folders fo ON fo.id = d.folder_id
                WHERE d.project_id = ? AND EXISTS (SELECT 1 FROM document_metadata m WHERE m.document_id = d.id)';
        $params = [$projectId];
        if (isset($f['folder_id']) && $f['folder_id'] !== null) {
            $ids = $this->ws->folderSubtree($projectId, (int) $f['folder_id'], true);
            $sql .= ' AND d.folder_id IN (' . Db::in($ids) . ')';
            $params = array_merge($params, $ids);
        }
        if (!empty($f['tipo'])) {
            $sql .= " AND EXISTS (SELECT 1 FROM document_metadata m WHERE m.document_id = d.id AND m.meta_key = 'tipo' AND m.meta_value = ?)";
            $params[] = $f['tipo'];
        }
        $from = self::date($f['data_de'] ?? null);
        $to = self::date($f['data_ate'] ?? null);
        if ($from || $to) {
            $sql .= " AND EXISTS (SELECT 1 FROM document_metadata m WHERE m.document_id = d.id AND m.meta_key IN ('prazo','data')"
                  . ($from ? ' AND m.value_date >= ?' : '') . ($to ? ' AND m.value_date <= ?' : '') . ')';
            if ($from) {
                $params[] = $from;
            }
            if ($to) {
                $params[] = $to;
            }
        }
        if (isset($f['valor_min']) && is_numeric(str_replace(',', '.', (string) $f['valor_min']))) {
            $sql .= " AND EXISTS (SELECT 1 FROM document_metadata m WHERE m.document_id = d.id AND m.meta_key = 'valor' AND m.value_num >= ?)";
            $params[] = (float) str_replace(',', '.', (string) $f['valor_min']);
        }
        $docs = $this->db->all($sql . ' ORDER BY fo.path, d.original_name LIMIT 2000', $params);
        if (!$docs) {
            return [];
        }
        $byDoc = [];
        $ids = array_map('intval', array_column($docs, 'id'));
        foreach ($this->db->all(
            'SELECT document_id, meta_key, meta_value, value_date, value_num FROM document_metadata
             WHERE document_id IN (' . Db::in($ids) . ') ORDER BY value_date, id', $ids
        ) as $m) {
            $byDoc[(int) $m['document_id']][] = $m;
        }
        $masker = $this->ws->masker($projectId);
        $needle = mb_strtolower(trim((string) ($f['texto'] ?? '')));
        $out = [];
        foreach ($docs as $doc) {
            $row = ['id' => (int) $doc['id'], 'name' => $doc['original_name'], 'folder' => $doc['folder_path'],
                    'tipo' => '', 'resumo' => '', 'partes' => [], 'datas' => [], 'prazos' => [], 'valores' => []];
            foreach ($byDoc[(int) $doc['id']] ?? [] as $m) {
                $v = $masker->unmask((string) $m['meta_value'], false);
                switch ($m['meta_key']) {
                    case 'tipo': $row['tipo'] = $v; break;
                    case 'resumo': $row['resumo'] = $v; break;
                    case 'parte': $row['partes'][] = $v; break;
                    case 'data': $row['datas'][] = [$m['value_date'], $v]; break;
                    case 'prazo': $row['prazos'][] = [$m['value_date'], $v]; break;
                    case 'valor': $row['valores'][] = [(float) $m['value_num'], $v]; break;
                }
            }
            if ($needle !== '' && !str_contains(mb_strtolower(json_encode($row, JSON_UNESCAPED_UNICODE)), $needle)) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    public function types(int $projectId): array
    {
        $this->ws->project($projectId);
        return array_column($this->db->all(
            "SELECT DISTINCT m.meta_value FROM document_metadata m JOIN documents d ON d.id = m.document_id
             WHERE d.project_id = ? AND m.meta_key = 'tipo' ORDER BY m.meta_value", [$projectId]
        ), 'meta_value');
    }
}
