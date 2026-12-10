<?php
/**
 * IDDMask v1.2.0 — área de trabalho de um utilizador
 *
 * PONTO ÚNICO DE ISOLAMENTO: todo o acesso a projetos, pastas, documentos,
 * regras e conversas passa por esta classe, criada com o id do utilizador
 * autenticado. Cada consulta filtra pelo dono; um recurso de outro
 * utilizador dá exatamente o mesmo erro que um recurso inexistente.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Workspace
{
    private App $app;
    private Db $db;
    public int $userId;

    /** @var array<int, ProjectKey> */
    private array $keys = [];

    public function __construct(App $app, int $userId)
    {
        $this->app = $app;
        $this->db = $app->db;
        $this->userId = $userId;
        $active = $this->db->value('SELECT active FROM users WHERE id = ?', [$userId]);
        if ($active === null || !(int) $active) {
            throw new NotFound('Utilizador');
        }
    }

    public function app(): App
    {
        return $this->app;
    }

    // ==================================================================
    // Projetos
    // ==================================================================
    public function projects(bool $includeArchived = false): array
    {
        return $this->db->all(
            'SELECT p.id, p.name, p.description, p.default_model, p.review_required, p.created_at, p.archived_at,
                    (SELECT COUNT(*) FROM documents d WHERE d.project_id = p.id) AS documents
             FROM projects p
             WHERE p.user_id = ?' . ($includeArchived ? '' : ' AND p.archived_at IS NULL') . '
             ORDER BY p.name',
            [$this->userId]
        );
    }

    public function createProject(string $name, array $opts = []): int
    {
        $name = trim($name);
        if ($name === '') {
            throw new UserError('Indique o nome do projeto.');
        }
        [$key, $keyEnc] = $this->app->crypto->newProjectKey($this->userId);
        sodium_memzero($key);
        $id = $this->db->insert(
            'INSERT INTO projects (user_id, name, description, instructions, default_model, review_required, cache_ttl, key_enc, key_version)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $this->userId,
                mb_substr($name, 0, 190),
                $opts['description'] ?? null,
                $opts['instructions'] ?? null,
                ($opts['default_model'] ?? null) ?: $this->app->config->str('anthropic', 'default_model', 'claude-sonnet-5-5'),
                isset($opts['review_required']) ? (int) (bool) $opts['review_required'] : 1,
                ($opts['cache_ttl'] ?? '5m') === '1h' ? '1h' : '5m',
                $keyEnc,
                $this->app->crypto->currentVersion(),
            ]
        );
        $this->app->audit($this->userId, $id, 'project_created');
        return $id;
    }

    /** Projeto do utilizador, ou NotFound. */
    public function project(int $projectId): array
    {
        $p = $this->db->one('SELECT * FROM projects WHERE id = ? AND user_id = ?', [$projectId, $this->userId]);
        if (!$p) {
            throw new NotFound('Projeto');
        }
        return $p;
    }

    public function updateProject(int $projectId, array $fields): void
    {
        $this->project($projectId);
        $allowed = [
            'name' => 's', 'description' => 's', 'instructions' => 's', 'default_model' => 's', 'batch_model' => 's',
            'review_required' => 'b', 'llm_check' => 'b', 'cache_ttl' => 'ttl', 'full_doc_words' => 'i',
            'chunk_words' => 'i', 'chunk_overlap' => 'i', 'min_score' => 'f', 'mask_types' => 'types',
        ];
        $sets = [];
        $vals = [];
        foreach ($fields as $k => $v) {
            if (!isset($allowed[$k])) {
                continue;
            }
            switch ($allowed[$k]) {
                case 'b': $v = (int) (bool) $v; break;
                case 'i': $v = max(0, (int) $v); break;
                case 'f': $v = max(0.0, min(1.0, (float) $v)); break;
                case 'ttl': $v = $v === '1h' ? '1h' : '5m'; break;
                case 'types':
                    $v = $v === null ? null : json_encode(array_values(array_intersect(Text::TYPES, (array) $v)));
                    break;
                default: $v = $v === null ? null : (string) $v;
            }
            $sets[] = "`{$k}` = ?";
            $vals[] = $v;
        }
        if ($sets) {
            $vals[] = $projectId;
            $vals[] = $this->userId;
            $this->db->run('UPDATE projects SET ' . implode(', ', $sets) . ' WHERE id = ? AND user_id = ?', $vals);
        }
    }

    public function deleteProject(int $projectId): void
    {
        $this->project($projectId);
        $this->db->tx(function (Db $db) use ($projectId) {
            $db->run('DELETE FROM jobs WHERE project_id = ? AND user_id = ?', [$projectId, $this->userId]);
            $db->run('DELETE FROM mask_rules WHERE project_id = ? AND user_id = ?', [$projectId, $this->userId]);
            $db->run('DELETE FROM projects WHERE id = ? AND user_id = ?', [$projectId, $this->userId]);
        });
        Storage::removeTree($this->app->storageDir . "/u{$this->userId}/p{$projectId}");
        unset($this->keys[$projectId]);
        $this->app->audit($this->userId, $projectId, 'project_deleted');
    }

    public function projectKey(int $projectId): ProjectKey
    {
        if (!isset($this->keys[$projectId])) {
            $p = $this->project($projectId);
            $this->keys[$projectId] = $this->app->crypto->openProjectKey($p['key_enc'], $this->userId);
        }
        return $this->keys[$projectId];
    }

    public function masker(int $projectId): Masker
    {
        return new Masker($this, $this->project($projectId), $this->projectKey($projectId));
    }

    public function indexer(): Indexer
    {
        return new Indexer($this);
    }

    public function chat(): Chat
    {
        return new Chat($this);
    }

    public function batch(): Batch
    {
        return new Batch($this);
    }

    // ==================================================================
    // Pastas
    // ==================================================================
    public function folders(int $projectId): array
    {
        $this->project($projectId);
        return $this->db->all(
            'SELECT f.id, f.parent_id, f.name, f.path,
                    (SELECT COUNT(*) FROM documents d WHERE d.folder_id = f.id) AS documents
             FROM folders f WHERE f.project_id = ? ORDER BY f.path',
            [$projectId]
        );
    }

    /** Cria (se preciso) toda a cadeia "A/B/C" e devolve o id da última. "" = raiz (0). */
    public function ensureFolder(int $projectId, string $path): int
    {
        $this->project($projectId);
        $path = Text::cleanPath($path);
        if ($path === '') {
            return 0;
        }
        $parent = 0;
        $acc = [];
        foreach (explode('/', $path) as $name) {
            $acc[] = $name;
            $full = implode('/', $acc);
            $id = $this->db->value(
                'SELECT id FROM folders WHERE project_id = ? AND parent_id = ? AND name = ?',
                [$projectId, $parent, $name]
            );
            if (!$id) {
                $this->db->run(
                    'INSERT IGNORE INTO folders (project_id, parent_id, name, path) VALUES (?, ?, ?, ?)',
                    [$projectId, $parent, $name, $full]
                );
                $id = $this->db->value(
                    'SELECT id FROM folders WHERE project_id = ? AND parent_id = ? AND name = ?',
                    [$projectId, $parent, $name]
                );
            }
            $parent = (int) $id;
        }
        return $parent;
    }

    public function folder(int $projectId, int $folderId): array
    {
        $f = $this->db->one(
            'SELECT f.* FROM folders f JOIN projects p ON p.id = f.project_id
             WHERE f.id = ? AND f.project_id = ? AND p.user_id = ?',
            [$folderId, $projectId, $this->userId]
        );
        if (!$f) {
            throw new NotFound('Pasta');
        }
        return $f;
    }

    /** Ids da pasta e de todas as subpastas (0 = raiz). */
    public function folderSubtree(int $projectId, int $folderId, bool $recursive = true): array
    {
        if ($folderId === 0) {
            if (!$recursive) {
                return [0];
            }
            $this->project($projectId);
            return array_merge([0], array_map('intval', array_column(
                $this->db->all('SELECT id FROM folders WHERE project_id = ?', [$projectId]), 'id'
            )));
        }
        $f = $this->folder($projectId, $folderId);
        if (!$recursive) {
            return [$folderId];
        }
        $like = addcslashes($f['path'], '%_\\') . '/%';
        $ids = array_map('intval', array_column(
            $this->db->all('SELECT id FROM folders WHERE project_id = ? AND path LIKE ?', [$projectId, $like]), 'id'
        ));
        return array_merge([$folderId], $ids);
    }

    // ==================================================================
    // Documentos
    // ==================================================================
    /**
     * Adiciona um ficheiro. Guarda-o cifrado e põe-no na fila de processamento.
     * @return array{id:int, duplicate:bool}
     */
    public function addDocument(int $projectId, string $tmpFile, string $originalName, string $folderPath = ''): array
    {
        $this->project($projectId);
        if (!is_file($tmpFile)) {
            throw new UserError('Ficheiro não encontrado.');
        }
        $maxMb = $this->app->config->int('app', 'max_upload_mb', 100);
        $size = filesize($tmpFile);
        if ($size === false || $size === 0) {
            throw new UserError('Ficheiro vazio.');
        }
        if ($size > $maxMb * 1048576) {
            throw new UserError("Ficheiro excede {$maxMb} MB.");
        }
        $sha = hash_file('sha256', $tmpFile, true);
        $existing = $this->db->value('SELECT id FROM documents WHERE project_id = ? AND file_sha256 = ?', [$projectId, $sha]);
        if ($existing) {
            return ['id' => (int) $existing, 'duplicate' => true];
        }
        $folderId = $this->ensureFolder($projectId, $folderPath);
        $name = mb_substr(basename(str_replace('\\', '/', $originalName)), 0, 512) ?: 'documento';
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpFile) ?: 'application/octet-stream';

        $docId = $this->db->insert(
            'INSERT INTO documents (project_id, folder_id, original_name, storage_path, file_sha256, mime, size_bytes, status, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$projectId, $folderId, $name, '', $sha, $mime, $size, 'pending', $this->userId]
        );
        $rel = Storage::relPath($this->userId, $projectId, $docId);
        $abs = $this->app->storageDir . '/' . $rel;
        try {
            Storage::ensureDir(dirname($abs));
            $this->projectKey($projectId)->encryptFile($tmpFile, $abs, "file|{$docId}");
        } catch (\Throwable $e) {
            $this->db->run('DELETE FROM documents WHERE id = ?', [$docId]);
            throw $e;
        }
        $this->db->run('UPDATE documents SET storage_path = ? WHERE id = ?', [$rel, $docId]);
        $this->app->jobs()->enqueue('process_document', $this->userId, $projectId, $docId);
        $this->app->audit($this->userId, $projectId, 'upload', ['document_id' => $docId]);
        return ['id' => $docId, 'duplicate' => false];
    }

    public function document(int $documentId): array
    {
        $d = $this->db->one(
            'SELECT d.* FROM documents d JOIN projects p ON p.id = d.project_id WHERE d.id = ? AND p.user_id = ?',
            [$documentId, $this->userId]
        );
        if (!$d) {
            throw new NotFound('Documento');
        }
        return $d;
    }

    /** @param int|null $folderId null = todos; com $recursive inclui subpastas */
    public function documents(int $projectId, ?int $folderId = null, bool $recursive = true): array
    {
        $this->project($projectId);
        $sql = 'SELECT d.id, d.folder_id, f.path AS folder_path, d.original_name, d.mime, d.size_bytes, d.page_count,
                       d.status, d.error_msg, d.ocr_used, d.created_at, d.processed_at,
                       (SELECT COUNT(*) FROM document_entities de WHERE de.document_id = d.id) AS entities
                FROM documents d LEFT JOIN folders f ON f.id = d.folder_id
                WHERE d.project_id = ?';
        $params = [$projectId];
        if ($folderId !== null) {
            $ids = $this->folderSubtree($projectId, $folderId, $recursive);
            $sql .= ' AND d.folder_id IN (' . Db::in($ids) . ')';
            $params = array_merge($params, $ids);
        }
        return $this->db->all($sql . ' ORDER BY f.path, d.original_name', $params);
    }

    public function deleteDocument(int $documentId): void
    {
        $d = $this->document($documentId);
        $this->db->run('DELETE FROM jobs WHERE document_id = ?', [$documentId]);
        $this->db->run('DELETE FROM documents WHERE id = ?', [$documentId]);
        if ($d['storage_path'] !== '') {
            @unlink($this->app->storageDir . '/' . $d['storage_path']);
        }
        $this->app->audit($this->userId, (int) $d['project_id'], 'document_deleted', ['document_id' => $documentId]);
    }

    /** Volta a processar um documento (ex.: depois de um erro). */
    public function reprocessDocument(int $documentId): void
    {
        $d = $this->document($documentId);
        if (in_array($d['status'], ['pending', 'extracting', 'detecting', 'masking', 'embedding'], true)) {
            throw new UserError('O documento já está a ser processado.');
        }
        $this->db->run("UPDATE documents SET status = 'pending', error_msg = NULL WHERE id = ?", [$documentId]);
        $this->db->run('DELETE FROM document_staging WHERE document_id = ?', [$documentId]);
        $this->app->jobs()->enqueue('process_document', $this->userId, (int) $d['project_id'], $documentId);
    }

    /**
     * Reprocessa todos os documentos do projeto (depois de mudar tipos, regras ou a pontuação mínima).
     * Os marcadores mantêm-se: o mesmo valor dá sempre o mesmo [TIPO_N] no projeto.
     * $skipReview: indexa logo, mesmo que o projeto peça revisão.
     * @return array{queued:int, busy:int}
     */
    public function reprocessProject(int $projectId, bool $skipReview = false): array
    {
        $this->project($projectId);
        $busy = ['pending', 'extracting', 'detecting', 'masking', 'embedding'];
        $queued = 0;
        $skipped = 0;
        foreach ($this->db->all('SELECT id, status FROM documents WHERE project_id = ?', [$projectId]) as $d) {
            if (in_array($d['status'], $busy, true)) {
                $skipped++;
                continue;
            }
            $id = (int) $d['id'];
            $this->db->run("UPDATE documents SET status = 'pending', error_msg = NULL WHERE id = ?", [$id]);
            $this->db->run('DELETE FROM document_staging WHERE document_id = ?', [$id]);
            $this->app->jobs()->enqueue('process_document', $this->userId, $projectId, $id, $skipReview ? ['skip_review' => true] : null);
            $queued++;
        }
        $this->app->audit($this->userId, $projectId, 'project_reprocess', ['documents' => $queued, 'skip_review' => $skipReview]);
        return ['queued' => $queued, 'busy' => $skipped];
    }

    /** Desencripta o original para um ficheiro temporário (descarga pelo dono). */
    public function decryptOriginal(int $documentId): string
    {
        $d = $this->document($documentId);
        $tmp = Storage::tempFile();
        $this->projectKey((int) $d['project_id'])->decryptFile(
            $this->app->storageDir . '/' . $d['storage_path'], $tmp, "file|{$documentId}"
        );
        $this->app->audit($this->userId, (int) $d['project_id'], 'download', ['document_id' => $documentId]);
        return $tmp;
    }

    /** Números do projeto para o painel. */
    public function projectStats(int $projectId): array
    {
        $this->project($projectId);
        $docs = $this->db->one(
            "SELECT COUNT(*) AS total, SUM(status = 'review') AS review, SUM(status = 'ready') AS ready,
                    SUM(status = 'error') AS errors,
                    SUM(status IN ('pending','extracting','detecting','masking','embedding')) AS processing
             FROM documents WHERE project_id = ?",
            [$projectId]
        );
        $types = $this->db->all(
            'SELECT type, COUNT(*) AS n FROM entities WHERE project_id = ? GROUP BY type ORDER BY n DESC',
            [$projectId]
        );
        $chunks = (int) $this->db->value('SELECT COUNT(*) FROM chunks WHERE project_id = ?', [$projectId]);
        $usage = $this->db->one(
            "SELECT COUNT(*) AS requests, COALESCE(SUM(cost_usd), 0) AS cost,
                    COALESCE(SUM(input_tokens), 0) AS input_tokens, COALESCE(SUM(cache_read_tokens), 0) AS cache_read,
                    COALESCE(SUM(cache_creation_tokens), 0) AS cache_write, COALESCE(SUM(from_local_cache), 0) AS local_hits
             FROM api_usage WHERE project_id = ? AND user_id = ? AND created_at >= ?",
            [$projectId, $this->userId, gmdate('Y-m-01')]
        );
        return ['documents' => $docs, 'entity_types' => $types, 'chunks' => $chunks, 'usage' => $usage];
    }

    /** Dados da revisão (texto real + entidades detetadas). Só para o dono. */
    public function reviewData(int $documentId): array
    {
        $d = $this->document($documentId);
        $data = $this->indexer()->loadStaging($d);
        $this->app->audit($this->userId, (int) $d['project_id'], 'review_opened', ['document_id' => $documentId]);
        return $data;
    }

    /**
     * Confirma a revisão: $exclude = ids de entidades a NÃO mascarar;
     * $add = termos manuais [['term'=>…, 'type'=>…]]; $saveRules grava as escolhas como regras do projeto.
     */
    public function confirmReview(int $documentId, array $exclude = [], array $add = [], bool $saveRules = false): void
    {
        $d = $this->document($documentId);
        if ($d['status'] !== 'review') {
            throw new UserError('Este documento não está em revisão.');
        }
        $this->indexer()->saveDecisions($d, $exclude, $add, $saveRules);
        $this->db->run("UPDATE documents SET status = 'masking' WHERE id = ?", [$documentId]);
        $this->app->jobs()->enqueue('reindex_document', $this->userId, (int) $d['project_id'], $documentId);
    }

    // ==================================================================
    // Regras de mascaramento (sempre / nunca)
    // ==================================================================
    public function addRule(string $ruleType, string $term, ?string $entityType = null, int $projectId = 0): void
    {
        if (!in_array($ruleType, ['always', 'never'], true)) {
            throw new UserError('Tipo de regra inválido.');
        }
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            throw new UserError('Termo demasiado curto.');
        }
        if ($projectId) {
            $this->project($projectId);
        }
        if ($entityType !== null && !in_array($entityType, Text::TYPES, true)) {
            $entityType = 'TERMO';
        }
        $c = $this->app->crypto;
        $this->db->run(
            'INSERT INTO mask_rules (user_id, project_id, rule_type, term_enc, term_hash, entity_type)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE entity_type = VALUES(entity_type)',
            [$this->userId, $projectId, $ruleType, $c->sealRuleTerm($term, $this->userId),
             $c->ruleHash($term, $this->userId), $ruleType === 'always' ? ($entityType ?? 'TERMO') : null]
        );
    }

    /** @param int|null $projectId null = todas; 0 = só as gerais */
    public function rules(?int $projectId = null): array
    {
        $sql = 'SELECT id, project_id, rule_type, term_enc, entity_type, created_at FROM mask_rules WHERE user_id = ?';
        $params = [$this->userId];
        if ($projectId !== null) {
            $sql .= ' AND project_id = ?';
            $params[] = $projectId;
        }
        $out = [];
        foreach ($this->db->all($sql . ' ORDER BY id', $params) as $r) {
            $r['term'] = $this->app->crypto->openRuleTerm($r['term_enc'], $this->userId);
            unset($r['term_enc']);
            $out[] = $r;
        }
        return $out;
    }

    public function deleteRule(int $ruleId): void
    {
        $this->db->run('DELETE FROM mask_rules WHERE id = ? AND user_id = ?', [$ruleId, $this->userId]);
    }

    /** Regras efetivas para um projeto: as gerais do utilizador + as do projeto. */
    public function rulesFor(int $projectId): array
    {
        $this->project($projectId);
        $always = [];
        $never = [];
        foreach ($this->db->all(
            'SELECT rule_type, term_enc, entity_type FROM mask_rules WHERE user_id = ? AND project_id IN (0, ?)',
            [$this->userId, $projectId]
        ) as $r) {
            $term = $this->app->crypto->openRuleTerm($r['term_enc'], $this->userId);
            if ($r['rule_type'] === 'always') {
                $always[] = ['term' => $term, 'type' => $r['entity_type'] ?: 'TERMO'];
            } else {
                $never[] = $term;
            }
        }
        return ['always' => $always, 'never' => $never];
    }

    // ==================================================================
    // Conversas
    // ==================================================================
    public function conversations(int $projectId): array
    {
        $this->project($projectId);
        return $this->db->all(
            'SELECT id, title, scope, created_at, updated_at FROM conversations
             WHERE project_id = ? AND user_id = ? ORDER BY updated_at DESC',
            [$projectId, $this->userId]
        );
    }

    public function conversation(int $conversationId): array
    {
        $c = $this->db->one(
            'SELECT c.* FROM conversations c JOIN projects p ON p.id = c.project_id
             WHERE c.id = ? AND c.user_id = ? AND p.user_id = ?',
            [$conversationId, $this->userId, $this->userId]
        );
        if (!$c) {
            throw new NotFound('Conversa');
        }
        return $c;
    }

    /** Mensagens com os valores reais repostos (para mostrar ao dono). */
    public function messages(int $conversationId): array
    {
        $c = $this->conversation($conversationId);
        $masker = $this->masker((int) $c['project_id']);
        $out = [];
        foreach ($this->db->all(
            'SELECT id, role, content_masked, source_chunks, model, from_cache, created_at
             FROM messages WHERE conversation_id = ? ORDER BY id', [$conversationId]
        ) as $m) {
            $m['content'] = $masker->unmask($m['content_masked']);
            $out[] = $m;
        }
        return $out;
    }

    public function deleteConversation(int $conversationId): void
    {
        $this->conversation($conversationId);
        $this->db->run('DELETE FROM conversations WHERE id = ? AND user_id = ?', [$conversationId, $this->userId]);
    }

    /** Consumo do próprio utilizador. */
    public function usage(?string $from = null, ?string $to = null): array
    {
        return $this->db->all(
            "SELECT DATE(u.created_at) AS day, u.project_id, u.model, u.key_source,
                    SUM(u.input_tokens) AS input_tokens, SUM(u.output_tokens) AS output_tokens,
                    SUM(u.cache_creation_tokens) AS cache_creation_tokens, SUM(u.cache_read_tokens) AS cache_read_tokens,
                    SUM(u.from_local_cache) AS local_cache_hits, COUNT(*) AS requests, SUM(u.cost_usd) AS cost_usd
             FROM api_usage u
             WHERE u.user_id = ? AND u.created_at >= ? AND u.created_at < ?
             GROUP BY day, u.project_id, u.model, u.key_source ORDER BY day",
            [$this->userId, $from ?? gmdate('Y-m-01'), $to ?? gmdate('Y-m-d', strtotime('+1 day'))]
        );
    }
}
