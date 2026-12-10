<?php
/**
 * IDDMask v2.4.0 — chaves de acesso ao modo API (compatível com OpenAI)
 *
 * Cada chave pertence a uma pessoa e a um projeto: os pedidos feitos com ela são
 * mascarados com os marcadores e as regras desse projeto e pagos pela pessoa (a sua
 * chave do fornecedor, ou a da plataforma se autorizada), como na interface.
 * Só a impressão digital (SHA-256) fica guardada; a chave é mostrada uma única vez.
 * O acesso ao projeto volta a ser verificado em cada pedido.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class ApiTokens
{
    public const PREFIX = 'idm_';

    public function __construct(private App $app)
    {
    }

    /** Cria uma chave para um projeto a que a pessoa tem acesso. Devolve a chave em claro (única vez). */
    public function create(Workspace $ws, int $projectId, string $name): string
    {
        $ws->project($projectId);
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 120) : 'Chave sem nome';
        $token = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(30)), '+/', 'Az'), '=');
        $this->app->db->run(
            'INSERT INTO api_tokens (user_id, project_id, name, token_hash, prefix) VALUES (?, ?, ?, ?, ?)',
            [$ws->userId, $projectId, $name, hash('sha256', $token, true), substr($token, 0, 12)]
        );
        $this->app->audit($ws->userId, $projectId, 'api_token_created', ['name' => $name]);
        return $token;
    }

    public function list(int $userId): array
    {
        return $this->app->db->all(
            'SELECT t.id, t.name, t.prefix, t.project_id, p.name AS project_name, t.created_at, t.last_used_at
             FROM api_tokens t JOIN projects p ON p.id = t.project_id WHERE t.user_id = ? ORDER BY t.created_at DESC',
            [$userId]
        );
    }

    public function revoke(int $userId, int $id): void
    {
        $pid = $this->app->db->value('SELECT project_id FROM api_tokens WHERE id = ? AND user_id = ?', [$id, $userId]);
        $this->app->db->run('DELETE FROM api_tokens WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($pid !== null) {
            $this->app->audit($userId, (int) $pid, 'api_token_revoked', ['token_id' => $id]);
        }
    }

    /** @return array{user_id:int, project_id:int, id:int}|null */
    public function resolve(string $token): ?array
    {
        if (!str_starts_with($token, self::PREFIX) || strlen($token) < 20 || strlen($token) > 80) {
            return null;
        }
        $r = $this->app->db->one(
            'SELECT t.id, t.user_id, t.project_id FROM api_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND u.active = 1',
            [hash('sha256', $token, true)]
        );
        if (!$r) {
            return null;
        }
        $this->app->db->run('UPDATE api_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = ?', [(int) $r['id']]);
        return ['id' => (int) $r['id'], 'user_id' => (int) $r['user_id'], 'project_id' => (int) $r['project_id']];
    }
}
