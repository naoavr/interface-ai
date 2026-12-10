<?php
/**
 * IDDMask v2.2.0 — área de trabalho de um utilizador
 *
 * PONTO ÚNICO DE ISOLAMENTO: todo o acesso a projetos, pastas, documentos,
 * regras e conversas passa por esta classe, criada com o id do utilizador
 * autenticado. Um recurso a que o utilizador não tem acesso dá exatamente o
 * mesmo erro que um recurso inexistente.
 *
 * Acesso a um projeto (v2.2.0): dono, membro direto (project_members) ou
 * membro da equipa do projeto (team_members). Papel efetivo = o mais alto:
 *   leitor  ver documentos e valores reais, perguntar, exportar, descarregar
 *   editor  + carregar, pastas, rever, apagar e reprocessar documentos, regras do projeto
 *   gestor  + definições do projeto e gestão de quem tem acesso
 *   dono    + apagar o projeto e mudá-lo de/para uma equipa
 * Os dados do projeto (chave, ficheiros, regras) ficam ligados ao DONO
 * (projects.user_id); quem age (consumo, conversas, auditoria) é o utilizador.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Workspace
{
    private App $app;
    private Db $db;
    public int $userId;

    public const ROLES = ['leitor' => 1, 'editor' => 2, 'gestor' => 3, 'dono' => 4];
    public const ROLE_LABELS = ['leitor' => 'Leitor', 'editor' => 'Editor', 'gestor' => 'Gestor', 'dono' => 'Dono'];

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
    /** Junções que dão o papel do utilizador em cada projeto (usar com accessParams()). */
    private const ACCESS_JOIN = '
             LEFT JOIN project_members pm ON pm.project_id = p.id AND pm.user_id = ?
             LEFT JOIN teams t ON t.id = p.team_id
             LEFT JOIN team_members tm ON tm.team_id = p.team_id AND tm.user_id = ?';
    private const ACCESS_WHERE = '(p.user_id = ? OR pm.user_id IS NOT NULL OR tm.user_id IS NOT NULL)';

    /** Papel efetivo a partir de uma linha com user_id, direct_role e team_role. */
    private function roleOf(array $row): string
    {
        if ((int) $row['user_id'] === $this->userId) {
            return 'dono';
        }
        $best = 'leitor';
        foreach ([$row['direct_role'] ?? null, $row['team_role'] ?? null] as $r) {
            if ($r !== null && (self::ROLES[$r] ?? 0) > self::ROLES[$best]) {
                $best = $r;
            }
        }
        return $best;
    }

    public static function can(string $role, string $need): bool
    {
        return (self::ROLES[$role] ?? 0) >= (self::ROLES[$need] ?? 99);
    }

    /** Projetos próprios, partilhados comigo e das minhas equipas (com 'role', 'team_name', 'owner_name'). */
    public function projects(bool $includeArchived = false): array
    {
        $rows = $this->db->all(
            'SELECT p.id, p.user_id, p.team_id, p.name, p.description, p.default_model, p.review_required, p.created_at, p.archived_at,
                    pm.role AS direct_role, tm.role AS team_role, t.name AS team_name, u.name AS owner_name,
                    (SELECT COUNT(*) FROM documents d WHERE d.project_id = p.id) AS documents
             FROM projects p JOIN users u ON u.id = p.user_id' . self::ACCESS_JOIN . '
             WHERE ' . self::ACCESS_WHERE . ($includeArchived ? '' : ' AND p.archived_at IS NULL') . '
             ORDER BY p.name',
            [$this->userId, $this->userId, $this->userId]
        );
        foreach ($rows as &$r) {
            $r['role'] = $this->roleOf($r);
        }
        return $rows;
    }

    public function createProject(string $name, array $opts = []): int
    {
        $name = trim($name);
        if ($name === '') {
            throw new UserError('Indique o nome do projeto.');
        }
        // projeto de uma equipa: pertence ao dono da equipa (gestores da equipa podem criá-lo)
        $owner = $this->userId;
        $teamId = !empty($opts['team_id']) ? (int) $opts['team_id'] : null;
        if ($teamId !== null) {
            $team = $this->teams()->team($teamId);
            if (!self::can($team['role'], 'gestor')) {
                throw new UserError('Só o dono e os gestores da equipa podem criar projetos na equipa.');
            }
            $owner = (int) $team['owner_id'];
        }
        [$key, $keyEnc] = $this->app->crypto->newProjectKey($owner);
        sodium_memzero($key);
        $id = $this->db->insert(
            'INSERT INTO projects (user_id, team_id, name, description, instructions, default_model, review_required, cache_ttl, key_enc, key_version)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $owner,
                $teamId,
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
        $this->app->audit($this->userId, $id, 'project_created', $teamId ? ['team_id' => $teamId] : []);
        return $id;
    }

    /**
     * Projeto a que o utilizador tem acesso (com 'role', 'team_name', 'owner_name'), ou NotFound.
     * $need: papel mínimo; abaixo dele dá UserError (o projeto existe para este utilizador).
     */
    public function project(int $projectId, string $need = 'leitor'): array
    {
        $p = $this->db->one(
            'SELECT p.*, pm.role AS direct_role, tm.role AS team_role, t.name AS team_name, u.name AS owner_name
             FROM projects p JOIN users u ON u.id = p.user_id' . self::ACCESS_JOIN . '
             WHERE p.id = ? AND ' . self::ACCESS_WHERE,
            [$this->userId, $this->userId, $projectId, $this->userId]
        );
        if (!$p) {
            throw new NotFound('Projeto');
        }
        $p['role'] = $this->roleOf($p);
        if (!self::can($p['role'], $need)) {
            throw new UserError('O seu papel neste projeto (' . self::ROLE_LABELS[$p['role']] . ') não permite esta ação.');
        }
        return $p;
    }

    public function teams(): Teams
    {
        return new Teams($this);
    }

    public function updateProject(int $projectId, array $fields): void
    {
        $this->project($projectId, 'gestor');
        $allowed = [
            'name' => 's', 'description' => 's', 'instructions' => 's', 'default_model' => 's', 'batch_model' => 's',
            'review_required' => 'b', 'llm_check' => 'b', 'cache_ttl' => 'ttl', 'full_doc_words' => 'i',
            'chunk_words' => 'i', 'chunk_overlap' => 'i', 'min_score' => 'f', 'mask_types' => 'types', 'policies' => 'policies',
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
                case 'policies':
                    $v = Policies::clean((array) $v);
                    break;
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
            $this->db->run('UPDATE projects SET ' . implode(', ', $sets) . ' WHERE id = ?', $vals);
        }
    }

    public function deleteProject(int $projectId): void
    {
        $p = $this->project($projectId, 'dono');
        $owner = (int) $p['user_id'];
        $this->db->tx(function (Db $db) use ($projectId, $owner) {
            $db->run('DELETE FROM jobs WHERE project_id = ?', [$projectId]);
            $db->run('DELETE FROM mask_rules WHERE project_id = ? AND user_id = ?', [$projectId, $owner]);
            $db->run('DELETE FROM projects WHERE id = ? AND user_id = ?', [$projectId, $owner]);
        });
        Storage::removeTree($this->app->storageDir . "/u{$owner}/p{$projectId}");
        unset($this->keys[$projectId]);
        $this->app->audit($this->userId, $projectId, 'project_deleted');
    }

    public function projectKey(int $projectId): ProjectKey
    {
        if (!isset($this->keys[$projectId])) {
            $p = $this->project($projectId);
            $this->keys[$projectId] = $this->app->crypto->openProjectKey($p['key_enc'], (int) $p['user_id']);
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
        $this->project($projectId, 'editor');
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
        $this->project($projectId);
        $f = $this->db->one('SELECT f.* FROM folders f WHERE f.id = ? AND f.project_id = ?', [$folderId, $projectId]);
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
        $owner = (int) $this->project($projectId, 'editor')['user_id'];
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
        $rel = Storage::relPath($owner, $projectId, $docId);
        $abs = $this->app->storageDir . '/' . $rel;
        try {
            Storage::ensureDir(dirname($abs));
            $this->projectKey($projectId)->encryptFile($tmpFile, $abs, "file|{$docId}");
        } catch (\Throwable $e) {
            $this->db->run('DELETE FROM documents WHERE id = ?', [$docId]);
            throw $e;
        }
        $this->db->run('UPDATE documents SET storage_path = ? WHERE id = ?', [$rel, $docId]);
        // o processamento corre como o dono (tem sempre acesso, mesmo que quem carregou deixe o projeto)
        $this->app->jobs()->enqueue('process_document', $owner, $projectId, $docId);
        $this->app->audit($this->userId, $projectId, 'upload', ['document_id' => $docId]);
        return ['id' => $docId, 'duplicate' => false];
    }

    public function document(int $documentId, string $need = 'leitor'): array
    {
        $d = $this->db->one('SELECT d.* FROM documents d WHERE d.id = ?', [$documentId]);
        if (!$d) {
            throw new NotFound('Documento');
        }
        try {
            $p = $this->project((int) $d['project_id']);
        } catch (NotFound $e) {
            throw new NotFound('Documento');
        }
        if (!self::can($p['role'], $need)) {
            $this->project((int) $d['project_id'], $need);   // UserError com a explicação
        }
        $d['owner_id'] = (int) $p['user_id'];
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
        $d = $this->document($documentId, 'editor');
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
        $d = $this->document($documentId, 'editor');
        if (in_array($d['status'], ['pending', 'extracting', 'detecting', 'masking', 'embedding'], true)) {
            throw new UserError('O documento já está a ser processado.');
        }
        $this->db->run("UPDATE documents SET status = 'pending', error_msg = NULL WHERE id = ?", [$documentId]);
        $this->db->run('DELETE FROM document_staging WHERE document_id = ?', [$documentId]);
        $this->app->jobs()->enqueue('process_document', $d['owner_id'], (int) $d['project_id'], $documentId);
    }

    /**
     * Reprocessa todos os documentos do projeto (depois de mudar tipos, regras ou a pontuação mínima).
     * Os marcadores mantêm-se: o mesmo valor dá sempre o mesmo [TIPO_N] no projeto.
     * $skipReview: indexa logo, mesmo que o projeto peça revisão.
     * @return array{queued:int, busy:int}
     */
    public function reprocessProject(int $projectId, bool $skipReview = false): array
    {
        $owner = (int) $this->project($projectId, 'editor')['user_id'];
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
            $this->app->jobs()->enqueue('process_document', $owner, $projectId, $id, $skipReview ? ['skip_review' => true] : null);
            $queued++;
        }
        $this->app->audit($this->userId, $projectId, 'project_reprocess', ['documents' => $queued, 'skip_review' => $skipReview]);
        return ['queued' => $queued, 'busy' => $skipped];
    }

    /** Desencripta o original para um ficheiro temporário (descarga por qualquer membro). */
    public function decryptOriginal(int $documentId, bool $audit = true): string
    {
        $d = $this->document($documentId);
        $tmp = Storage::tempFile();
        $this->projectKey((int) $d['project_id'])->decryptFile(
            $this->app->storageDir . '/' . $d['storage_path'], $tmp, "file|{$documentId}"
        );
        if ($audit) {
            $this->app->audit($this->userId, (int) $d['project_id'], 'download', ['document_id' => $documentId]);
        }
        return $tmp;
    }

    /**
     * v2.9.0: valores reais (e todas as formas vistas) das entidades de um documento, com o
     * marcador de cada um, para a rasura no original. Fica só em memória.
     * @return array<int, array{value:string, label:string, type:string}>
     */
    public function documentSecrets(int $documentId): array
    {
        $d = $this->document($documentId);
        $pid = (int) $d['project_id'];
        $key = $this->projectKey($pid);
        $out = [];
        foreach ($this->db->all(
            'SELECT e.id, e.type, e.token, e.value_enc FROM document_entities de JOIN entities e ON e.id = de.entity_id
             WHERE de.document_id = ? AND e.project_id = ?', [$documentId, $pid]
        ) as $e) {
            $vals = [$key->open($e['value_enc'], "ent|{$pid}")];
            foreach ($this->db->all('SELECT variant_enc FROM entity_variants WHERE entity_id = ?', [(int) $e['id']]) as $v) {
                $vals[] = $key->open($v['variant_enc'], "var|{$e['id']}");
            }
            foreach (array_unique($vals) as $v) {
                $out[] = ['value' => (string) $v, 'label' => (string) $e['token'], 'type' => (string) $e['type']];
            }
        }
        return $out;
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

    /** Dados da revisão (texto real + entidades detetadas). Editor ou acima. */
    public function reviewData(int $documentId): array
    {
        $d = $this->document($documentId, 'editor');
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
        $d = $this->document($documentId, 'editor');
        if ($d['status'] !== 'review') {
            throw new UserError('Este documento não está em revisão.');
        }
        $this->indexer()->saveDecisions($d, $exclude, $add, $saveRules);
        $this->db->run("UPDATE documents SET status = 'masking' WHERE id = ?", [$documentId]);
        $this->app->jobs()->enqueue('reindex_document', $d['owner_id'], (int) $d['project_id'], $documentId);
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
        // regras de um projeto pertencem ao projeto (guardadas com o dono); as gerais são de quem as cria
        $owner = $projectId ? (int) $this->project($projectId, 'editor')['user_id'] : $this->userId;
        if ($entityType !== null && !in_array($entityType, Text::TYPES, true)) {
            $entityType = 'TERMO';
        }
        $c = $this->app->crypto;
        $this->db->run(
            'INSERT INTO mask_rules (user_id, project_id, rule_type, term_enc, term_hash, entity_type)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE entity_type = VALUES(entity_type)',
            [$owner, $projectId, $ruleType, $c->sealRuleTerm($term, $owner),
             $c->ruleHash($term, $owner), $ruleType === 'always' ? ($entityType ?? 'TERMO') : null]
        );
    }

    /**
     * @param int|null $projectId null = as minhas (gerais + dos meus projetos); 0 = só as gerais;
     *                            >0 = as desse projeto (de qualquer membro com acesso)
     */
    public function rules(?int $projectId = null): array
    {
        $owner = $this->userId;
        $sql = 'SELECT id, user_id, project_id, rule_type, term_enc, entity_type, created_at FROM mask_rules WHERE user_id = ?';
        if ($projectId) {
            $owner = (int) $this->project($projectId)['user_id'];
        }
        $params = [$owner];
        if ($projectId !== null) {
            $sql .= ' AND project_id = ?';
            $params[] = $projectId;
        }
        $out = [];
        foreach ($this->db->all($sql . ' ORDER BY id', $params) as $r) {
            $r['term'] = $this->app->crypto->openRuleTerm($r['term_enc'], (int) $r['user_id']);
            unset($r['term_enc']);
            $out[] = $r;
        }
        return $out;
    }

    public function deleteRule(int $ruleId): void
    {
        $r = $this->db->one('SELECT user_id, project_id FROM mask_rules WHERE id = ?', [$ruleId]);
        if (!$r) {
            return;
        }
        if ((int) $r['project_id'] > 0) {
            try {
                $p = $this->project((int) $r['project_id'], 'editor');
            } catch (NotFound $e) {
                return;
            }
            if ((int) $p['user_id'] !== (int) $r['user_id']) {
                return;
            }
        } elseif ((int) $r['user_id'] !== $this->userId) {
            return;
        }
        $this->db->run('DELETE FROM mask_rules WHERE id = ?', [$ruleId]);
    }

    /**
     * Regras efetivas para um projeto: as gerais do DONO + as do projeto. Iguais para todos os
     * membros, para que o mesmo valor seja sempre mascarado da mesma forma.
     */
    public function rulesFor(int $projectId): array
    {
        $owner = (int) $this->project($projectId)['user_id'];
        $always = [];
        $never = [];
        foreach ($this->db->all(
            'SELECT rule_type, term_enc, entity_type FROM mask_rules WHERE user_id = ? AND project_id IN (0, ?)',
            [$owner, $projectId]
        ) as $r) {
            $term = $this->app->crypto->openRuleTerm($r['term_enc'], $owner);
            if ($r['rule_type'] === 'always') {
                $always[] = ['term' => $term, 'type' => $r['entity_type'] ?: 'TERMO'];
            } else {
                $never[] = $term;
            }
        }
        return ['always' => $always, 'never' => $never];
    }

    // ==================================================================
    // Quem tem acesso a um projeto
    // ==================================================================
    /** Dono, membros diretos e membros da equipa, com o papel efetivo de cada um. */
    public function projectMembers(int $projectId): array
    {
        $p = $this->project($projectId);
        $people = [];
        $owner = $this->db->one('SELECT id, name, email FROM users WHERE id = ?', [(int) $p['user_id']]);
        $people[(int) $owner['id']] = $owner + ['role' => 'dono', 'direct_role' => null, 'team_role' => null];
        if ($p['team_id']) {
            foreach ($this->db->all(
                'SELECT u.id, u.name, u.email, tm.role FROM team_members tm JOIN users u ON u.id = tm.user_id WHERE tm.team_id = ?',
                [(int) $p['team_id']]
            ) as $m) {
                $people[(int) $m['id']] ??= ['id' => $m['id'], 'name' => $m['name'], 'email' => $m['email'], 'direct_role' => null];
                $people[(int) $m['id']]['team_role'] = $m['role'];
            }
        }
        foreach ($this->db->all(
            'SELECT u.id, u.name, u.email, pm.role FROM project_members pm JOIN users u ON u.id = pm.user_id WHERE pm.project_id = ?',
            [$projectId]
        ) as $m) {
            $people[(int) $m['id']] ??= ['id' => $m['id'], 'name' => $m['name'], 'email' => $m['email'], 'team_role' => null];
            $people[(int) $m['id']]['direct_role'] = $m['role'];
        }
        foreach ($people as $id => &$x) {
            if (($x['role'] ?? null) !== 'dono') {
                $x['role'] = $this->roleOf(['user_id' => 0, 'direct_role' => $x['direct_role'] ?? null, 'team_role' => $x['team_role'] ?? null]);
            }
        }
        uasort($people, static fn($a, $b) => [self::ROLES[$b['role']], $a['name']] <=> [self::ROLES[$a['role']], $b['name']]);
        return array_values($people);
    }

    /** Partilha avulsa: dá (ou muda) o papel de uma conta neste projeto. Gestor ou acima. */
    public function shareProject(int $projectId, string $email, string $role): void
    {
        $p = $this->project($projectId, 'gestor');
        if (!isset(self::ROLES[$role]) || $role === 'dono') {
            throw new UserError('Papel inválido.');
        }
        $u = $this->db->one('SELECT id, active FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
        if (!$u || !(int) $u['active']) {
            throw new UserError('Não existe nenhuma conta ativa com esse email.');
        }
        if ((int) $u['id'] === (int) $p['user_id']) {
            throw new UserError('Essa conta é a dona do projeto.');
        }
        $this->db->run(
            'INSERT INTO project_members (project_id, user_id, role, added_by) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE role = VALUES(role)',
            [$projectId, (int) $u['id'], $role, $this->userId]
        );
        $this->app->audit($this->userId, $projectId, 'project_shared', ['user_id' => (int) $u['id'], 'role' => $role]);
    }

    /** Retira a partilha avulsa (gestor, ou o próprio membro a sair). O acesso pela equipa mantém-se. */
    public function unshareProject(int $projectId, int $userId): void
    {
        $this->project($projectId, $userId === $this->userId ? 'leitor' : 'gestor');
        $this->db->run('DELETE FROM project_members WHERE project_id = ? AND user_id = ?', [$projectId, $userId]);
        $this->app->audit($this->userId, $projectId, 'project_unshared', ['user_id' => $userId]);
    }

    /** Põe um projeto meu numa equipa de que sou dono, ou tira-o (null). Só o dono. */
    public function setProjectTeam(int $projectId, ?int $teamId): void
    {
        $p = $this->project($projectId, 'dono');
        if ($teamId !== null) {
            $t = $this->db->one('SELECT id FROM teams WHERE id = ? AND owner_id = ?', [$teamId, (int) $p['user_id']]);
            if (!$t) {
                throw new UserError('Só pode pôr o projeto numa equipa de que é dono.');
            }
        }
        $this->db->run('UPDATE projects SET team_id = ? WHERE id = ?', [$teamId, $projectId]);
        $this->app->audit($this->userId, $projectId, 'project_team', ['team_id' => $teamId]);
    }

    // ==================================================================
    // Conversas
    // ==================================================================
    /** As minhas conversas + as que outros membros partilharam com o projeto ('mine', 'author'). */
    public function conversations(int $projectId): array
    {
        $this->project($projectId);
        $rows = $this->db->all(
            'SELECT c.id, c.user_id, c.title, c.scope, c.shared, c.created_at, c.updated_at, u.name AS author
             FROM conversations c JOIN users u ON u.id = c.user_id
             WHERE c.project_id = ? AND (c.user_id = ? OR c.shared = 1) ORDER BY c.updated_at DESC',
            [$projectId, $this->userId]
        );
        foreach ($rows as &$r) {
            $r['mine'] = (int) $r['user_id'] === $this->userId;
        }
        return $rows;
    }

    /**
     * Conversa visível ao utilizador: a sua, ou partilhada num projeto a que tem acesso.
     * $write: só o autor pode continuar, partilhar ou apagar.
     */
    public function conversation(int $conversationId, bool $write = false): array
    {
        $c = $this->db->one(
            'SELECT c.*, u.name AS author FROM conversations c JOIN users u ON u.id = c.user_id WHERE c.id = ?',
            [$conversationId]
        );
        $mine = $c && (int) $c['user_id'] === $this->userId;
        if (!$c || (!$mine && ($write || !(int) $c['shared']))) {
            throw new NotFound('Conversa');
        }
        try {
            $this->project((int) $c['project_id']);
        } catch (NotFound $e) {
            throw new NotFound('Conversa');
        }
        $c['mine'] = $mine;
        return $c;
    }

    public function shareConversation(int $conversationId, bool $shared): void
    {
        $c = $this->conversation($conversationId, true);
        $this->db->run('UPDATE conversations SET shared = ? WHERE id = ?', [(int) $shared, $conversationId]);
        $this->app->audit($this->userId, (int) $c['project_id'], $shared ? 'conversation_shared' : 'conversation_unshared',
            ['conversation_id' => $conversationId]);
    }

    /** Mensagens com os valores reais repostos (para mostrar a quem tem acesso à conversa). */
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
        $this->conversation($conversationId, true);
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
