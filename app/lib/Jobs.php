<?php
/**
 * IDDMask v1.2.0 — fila de trabalho (processada pelo worker systemd)
 * Cada trabalho corre dentro da Workspace do seu dono (jobs.user_id).
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Jobs
{
    private App $app;
    private Db $db;

    public function __construct(App $app)
    {
        $this->app = $app;
        $this->db = $app->db;
    }

    public function enqueue(string $type, ?int $userId, ?int $projectId = null, ?int $documentId = null, ?array $payload = null, int $delaySeconds = 0): int
    {
        return $this->db->insert(
            'INSERT INTO jobs (type, user_id, project_id, document_id, payload, run_after)
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ? SECOND)',
            [$type, $userId, $projectId, $documentId, $payload ? json_encode($payload) : null, $delaySeconds]
        );
    }

    public function claim(string $workerId): ?array
    {
        return $this->db->tx(function (Db $db) use ($workerId) {
            $job = $db->one(
                "SELECT * FROM jobs WHERE status = 'queued' AND run_after <= UTC_TIMESTAMP()
                 ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED"
            );
            if (!$job) {
                return null;
            }
            $db->run(
                "UPDATE jobs SET status = 'running', attempts = attempts + 1, locked_at = UTC_TIMESTAMP(), locked_by = ? WHERE id = ?",
                [$workerId, $job['id']]
            );
            $job['attempts'] = (int) $job['attempts'] + 1;
            return $job;
        });
    }

    /** Volta a pôr na fila trabalhos presos (worker morto a meio). */
    public function requeueStale(int $minutes = 60): int
    {
        return $this->db->run(
            "UPDATE jobs SET status = 'queued', locked_at = NULL, locked_by = NULL
             WHERE status = 'running' AND locked_at < UTC_TIMESTAMP() - INTERVAL ? MINUTE",
            [$minutes]
        )->rowCount();
    }

    public function run(array $job): void
    {
        $id = (int) $job['id'];
        $docId = $job['document_id'] !== null ? (int) $job['document_id'] : null;
        try {
            switch ($job['type']) {
                case 'process_document':
                    $payload = json_decode((string) $job['payload'], true) ?: [];
                    $this->app->workspace((int) $job['user_id'])->indexer()->process((int) $docId, !empty($payload['skip_review']));
                    break;
                case 'reindex_document':
                    $ws = $this->app->workspace((int) $job['user_id']);
                    $hasStaging = (bool) $this->db->value('SELECT 1 FROM document_staging WHERE document_id = ?', [$docId]);
                    $hasStaging ? $ws->indexer()->finalize((int) $docId) : $ws->indexer()->process((int) $docId, true);
                    break;
                case 'batch_poll':
                    $payload = json_decode((string) $job['payload'], true) ?: [];
                    $bid = (int) ($payload['batch_id'] ?? 0);
                    $ws = $this->app->workspace((int) $job['user_id']);
                    if ($ws->batch()->poll($bid)) {
                        $age = (int) $this->db->value('SELECT TIMESTAMPDIFF(HOUR, submitted_at, UTC_TIMESTAMP()) FROM batches WHERE id = ?', [$bid]);
                        if ($age > 30) {
                            $this->db->run("UPDATE batches SET status = 'error', error_msg = 'Sem resultados após 30 horas.' WHERE id = ?", [$bid]);
                        } else {
                            $this->enqueue('batch_poll', (int) $job['user_id'], (int) $job['project_id'], null, ['batch_id' => $bid],
                                $this->app->config->int('app', 'batch_repoll_delay', 300));
                        }
                    }
                    break;
                case 'cleanup':
                    $this->cleanup();
                    break;
                default:
                    throw new \RuntimeException("Tipo de trabalho não suportado: {$job['type']}");
            }
            $this->db->run("UPDATE jobs SET status = 'done', finished_at = UTC_TIMESTAMP(), last_error = NULL WHERE id = ?", [$id]);
        } catch (\Throwable $e) {
            $retry = !($e instanceof UserError) && !($e instanceof NotFound) && $job['attempts'] < (int) $job['max_attempts'];
            $this->db->run(
                'UPDATE jobs SET status = ?, last_error = ?, run_after = UTC_TIMESTAMP() + INTERVAL ? SECOND,
                        finished_at = IF(? = 1, NULL, UTC_TIMESTAMP()), locked_at = NULL, locked_by = NULL
                 WHERE id = ?',
                [$retry ? 'queued' : 'error', mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 1000),
                 60 * 2 ** (int) $job['attempts'], $retry ? 1 : 0, $id]
            );
            if (!$retry && $docId !== null && !($e instanceof NotFound)) {
                try {
                    $this->app->workspace((int) $job['user_id'])->indexer()->fail($docId, $e);
                } catch (\Throwable $ignored) {
                }
            }
            if (!$retry) {
                throw $e;
            }
        }
    }

    public function cleanup(): void
    {
        $this->db->run('DELETE FROM response_cache WHERE expires_at IS NOT NULL AND expires_at < UTC_TIMESTAMP()');
        $this->db->run("DELETE FROM jobs WHERE status = 'done' AND finished_at < UTC_TIMESTAMP() - INTERVAL 7 DAY");
        // revisões abandonadas há mais de 30 dias: apaga o staging (texto real) e marca o documento
        $this->db->run(
            "UPDATE documents d JOIN document_staging s ON s.document_id = d.id
             SET d.status = 'error', d.error_msg = 'Revisão expirada (30 dias). Volte a processar o documento.'
             WHERE s.created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY AND d.status = 'review'"
        );
        $this->db->run('DELETE FROM document_staging WHERE created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY');
    }
}
