<?php
/**
 * IDDMask v1.2.0 — contas de utilizador e chaves API
 *
 * Os utilizadores são independentes: cada um só vê a sua área de trabalho.
 * O papel "admin" gere contas (criar, desativar, apagar, autorizar a chave
 * da plataforma) e NÃO tem acesso aos projetos ou documentos de ninguém.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Users
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        return password_hash($password, $algo);
    }

    public function create(string $email, string $name, string $password, string $role = 'user', bool $allowPlatformKey = false): int
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new UserError('Email inválido.');
        }
        if (mb_strlen($password) < 10) {
            throw new UserError('A palavra-passe tem de ter pelo menos 10 caracteres.');
        }
        if (!in_array($role, ['admin', 'user'], true)) {
            throw new UserError('Papel inválido.');
        }
        if ($this->app->db->value('SELECT id FROM users WHERE email = ?', [$email])) {
            throw new UserError('Já existe uma conta com esse email.');
        }
        $id = $this->app->db->insert(
            'INSERT INTO users (email, name, password_hash, role, allow_platform_key) VALUES (?, ?, ?, ?, ?)',
            [$email, trim($name) ?: $email, self::hashPassword($password), $role, $allowPlatformKey ? 1 : 0]
        );
        $this->app->audit($id, null, 'user_created', ['role' => $role]);
        return $id;
    }

    /** Devolve o id do utilizador ou null. Tempo semelhante quer o email exista ou não. */
    public function authenticate(string $email, string $password): ?int
    {
        $row = $this->app->db->one('SELECT id, password_hash, active FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
        static $dummy = null;
        $dummy ??= self::hashPassword(random_bytes(16));
        $hash = $row['password_hash'] ?? $dummy;
        $ok = password_verify($password, $hash);
        if (!$row || !$ok || !(int) $row['active']) {
            $this->app->audit($row ? (int) $row['id'] : null, null, 'login_failed');
            return null;
        }
        $id = (int) $row['id'];
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        if (password_needs_rehash($hash, $algo)) {
            $this->app->db->run('UPDATE users SET password_hash = ? WHERE id = ?', [self::hashPassword($password), $id]);
        }
        $this->app->db->run('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
        $this->app->audit($id, null, 'login');
        return $id;
    }

    public function get(int $userId): array
    {
        $u = $this->app->db->one(
            'SELECT id, email, name, role, active, anthropic_key_hint, anthropic_key_set_at, allow_platform_key,
                    created_at, last_login_at
             FROM users WHERE id = ?',
            [$userId]
        );
        if (!$u) {
            throw new NotFound('Utilizador');
        }
        $u['has_own_key'] = $u['anthropic_key_hint'] !== null;
        return $u;
    }

    /** Lista para o administrador: só dados de conta, nada do conteúdo. */
    public function list(): array
    {
        return $this->app->db->all(
            'SELECT id, email, name, role, active, (anthropic_key_enc IS NOT NULL) AS has_own_key,
                    allow_platform_key, created_at, last_login_at
             FROM users ORDER BY email'
        );
    }

    public function setPassword(int $userId, string $password): void
    {
        if (mb_strlen($password) < 10) {
            throw new UserError('A palavra-passe tem de ter pelo menos 10 caracteres.');
        }
        $this->app->db->run('UPDATE users SET password_hash = ? WHERE id = ?', [self::hashPassword($password), $userId]);
        $this->app->audit($userId, null, 'password_changed');
    }

    public function setActive(int $userId, bool $active): void
    {
        $this->app->db->run('UPDATE users SET active = ? WHERE id = ?', [$active ? 1 : 0, $userId]);
        $this->app->audit($userId, null, $active ? 'user_enabled' : 'user_disabled');
    }

    public function setAllowPlatformKey(int $userId, bool $allow): void
    {
        $this->app->db->run('UPDATE users SET allow_platform_key = ? WHERE id = ?', [$allow ? 1 : 0, $userId]);
        $this->app->audit($userId, null, 'platform_key_' . ($allow ? 'allowed' : 'revoked'));
    }

    // ------------------------------------------------------------------
    // Chave API própria
    // ------------------------------------------------------------------
    public function setApiKey(int $userId, string $apiKey, bool $verify = true): void
    {
        $apiKey = trim($apiKey);
        if (!AnthropicClient::looksLikeKey($apiKey)) {
            throw new UserError('Formato de chave inválido (deve começar por "sk-ant-").');
        }
        if ($verify && !$this->app->anthropic()->verifyKey($apiKey)) {
            throw new UserError('A Anthropic recusou esta chave.');
        }
        $this->get($userId);
        $this->app->db->run(
            'UPDATE users SET anthropic_key_enc = ?, anthropic_key_hint = ?, anthropic_key_set_at = UTC_TIMESTAMP() WHERE id = ?',
            [$this->app->crypto->sealApiKey($apiKey, $userId), '…' . substr($apiKey, -4), $userId]
        );
        sodium_memzero($apiKey);
        $this->app->audit($userId, null, 'api_key_set');
    }

    public function removeApiKey(int $userId): void
    {
        $this->app->db->run(
            'UPDATE users SET anthropic_key_enc = NULL, anthropic_key_hint = NULL, anthropic_key_set_at = NULL WHERE id = ?',
            [$userId]
        );
        $this->app->audit($userId, null, 'api_key_removed');
    }

    /**
     * Chave a usar num pedido: a própria do utilizador; senão a da plataforma,
     * se o administrador o autorizou e ela existir no app.ini.
     * @return array{key:string, source:string}
     */
    public function resolveApiKey(int $userId): array
    {
        $u = $this->app->db->one('SELECT anthropic_key_enc, allow_platform_key, active FROM users WHERE id = ?', [$userId]);
        if (!$u || !(int) $u['active']) {
            throw new NotFound('Utilizador');
        }
        if ($u['anthropic_key_enc'] !== null) {
            return ['key' => $this->app->crypto->openApiKey($u['anthropic_key_enc'], $userId), 'source' => 'own'];
        }
        $platform = $this->app->config->str('anthropic', 'platform_key');
        if ((int) $u['allow_platform_key'] && $platform !== '') {
            return ['key' => $platform, 'source' => 'platform'];
        }
        throw new UserError('Não tem chave da API Anthropic configurada. Adicione a sua chave nas definições da conta.');
    }

    /** Apaga a conta e TUDO o que lhe pertence (projetos, documentos, ficheiros). Irreversível. */
    public function delete(int $userId): void
    {
        $this->get($userId);
        $db = $this->app->db;
        $db->tx(function (Db $db) use ($userId) {
            $db->run('DELETE FROM jobs WHERE user_id = ?', [$userId]);
            $db->run('DELETE FROM projects WHERE user_id = ?', [$userId]);
            $db->run('DELETE FROM users WHERE id = ?', [$userId]);
        });
        Storage::removeTree($this->app->storageDir . '/u' . $userId);
        $this->app->audit(null, null, 'user_deleted', ['user_id' => $userId]);
    }
}
