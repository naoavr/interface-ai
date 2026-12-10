<?php
/**
 * IDDMask v1.7.0 — contas de utilizador e chaves API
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
                    totp_enabled_at, created_at, last_login_at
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
            'SELECT u.id, u.email, u.name, u.role, u.active, (u.anthropic_key_enc IS NOT NULL) AS has_own_key,
                    u.allow_platform_key, (u.totp_secret_enc IS NOT NULL) AS has_2fa, u.created_at, u.last_login_at,
                    u.monthly_limit_usd,
                    (SELECT COALESCE(SUM(a.cost_usd), 0) FROM api_usage a WHERE a.user_id = u.id AND a.created_at >= ?) AS spent_month
             FROM users u ORDER BY u.email',
            [gmdate('Y-m-01 00:00:00')]
        );
    }

    /** Limite de gasto mensal em USD (null = sem limite). */
    public function setMonthlyLimit(int $userId, ?float $usd): void
    {
        $this->get($userId);
        if ($usd !== null && ($usd < 0 || $usd > 1000000)) {
            throw new UserError('Limite inválido.');
        }
        $this->app->db->run('UPDATE users SET monthly_limit_usd = ? WHERE id = ?', [$usd === null ? null : round($usd, 2), $userId]);
        // novo limite: os avisos deste mês podem voltar a ser enviados
        $this->app->db->run("DELETE FROM limit_notices WHERE scope = ? AND period = ?", ["user:{$userId}", gmdate('Y-m')]);
        $this->app->audit($userId, null, 'monthly_limit_set', ['usd' => $usd]);
    }

    public function setPassword(int $userId, string $password): void
    {
        if (mb_strlen($password) < 10) {
            throw new UserError('A palavra-passe tem de ter pelo menos 10 caracteres.');
        }
        // password_changed_at termina as sessões abertas antes desta alteração (Http::user)
        $this->app->db->run(
            'UPDATE users SET password_hash = ?, password_changed_at = UTC_TIMESTAMP() WHERE id = ?',
            [self::hashPassword($password), $userId]
        );
        $this->app->db->run('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL', [$userId]);
        $this->app->audit($userId, null, 'password_changed');
    }

    // ------------------------------------------------------------------
    // Recuperação da palavra-passe por email
    // ------------------------------------------------------------------
    public const RESET_TTL_MINUTES = 60;

    /**
     * Pede a recuperação. Devolve SEMPRE sem erro visível (não revela se o email existe).
     * Limites: 3 pedidos por conta e 10 por IP, por hora.
     * @return bool se foi enviado um email (só para testes/registo; não mostrar ao utilizador)
     */
    public function requestPasswordReset(string $email, string $baseUrl, ?string $ipBin): bool
    {
        $email = mb_strtolower(trim($email));
        $db = $this->app->db;
        if ($ipBin !== null) {
            $byIp = (int) $db->value(
                "SELECT COUNT(*) FROM audit_log WHERE action = 'password_reset_requested' AND ip = ?
                 AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR",
                [$ipBin]
            );
            if ($byIp >= 10) {
                return false;
            }
        }
        $u = filter_var($email, FILTER_VALIDATE_EMAIL)
            ? $db->one('SELECT id, name, email, active FROM users WHERE email = ?', [$email]) : null;
        $this->app->audit($u ? (int) $u['id'] : null, null, 'password_reset_requested');
        if (!$u || !(int) $u['active']) {
            return false;
        }
        $uid = (int) $u['id'];
        $recent = (int) $db->value(
            'SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR', [$uid]
        );
        if ($recent >= 3) {
            return false;
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $db->run('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL', [$uid]);
        $db->run(
            'INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ' . self::RESET_TTL_MINUTES . ' MINUTE)',
            [$uid, hash('sha256', $token, true)]
        );
        $link = rtrim($baseUrl, '/') . '/reset?t=' . $token;
        $body = "Olá {$u['name']},\n\n"
            . "Foi pedida a recuperação da palavra-passe da sua conta IDDMask ({$u['email']}).\n\n"
            . "Para definir uma palavra-passe nova, abra esta ligação (válida durante " . self::RESET_TTL_MINUTES . " minutos e só uma vez):\n\n"
            . "{$link}\n\n"
            . "Se não foi você, ignore esta mensagem: a palavra-passe atual mantém-se.\n"
            . "Se a conta tiver verificação em dois passos, o código continua a ser pedido ao entrar.\n";
        try {
            $this->app->mailer()->send($u['email'], 'IDDMask — recuperação da palavra-passe', $body);
        } catch (\Throwable $e) {
            error_log('IDDMask email: ' . $e->getMessage());
            $this->app->audit($uid, null, 'password_reset_mail_failed');
            return false;
        }
        return true;
    }

    /** Devolve o id do utilizador se o código for válido (sem o gastar). */
    public function resetTokenUser(string $token): ?int
    {
        if ($token === '' || strlen($token) > 100) {
            return null;
        }
        $uid = $this->app->db->value(
            'SELECT r.user_id FROM password_resets r JOIN users u ON u.id = r.user_id
             WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > UTC_TIMESTAMP() AND u.active = 1',
            [hash('sha256', $token, true)]
        );
        return $uid ? (int) $uid : null;
    }

    /** Define a palavra-passe nova com o código do email (uma só vez). */
    public function resetPassword(string $token, string $password): int
    {
        $uid = $this->resetTokenUser($token);
        if ($uid === null) {
            throw new UserError('A ligação de recuperação é inválida ou expirou. Peça uma nova.');
        }
        if (mb_strlen($password) < 10) {
            throw new UserError('A palavra-passe tem de ter pelo menos 10 caracteres.');
        }
        $n = $this->app->db->run(
            'UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE token_hash = ? AND used_at IS NULL',
            [hash('sha256', $token, true)]
        )->rowCount();
        if ($n < 1) {
            throw new UserError('A ligação de recuperação já foi usada.');
        }
        $this->setPassword($uid, $password);
        $this->app->audit($uid, null, 'password_reset_done');
        return $uid;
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
    // Autenticação de dois passos (TOTP)
    // ------------------------------------------------------------------
    public function totpEnabled(int $userId): bool
    {
        return (bool) $this->app->db->value('SELECT totp_secret_enc IS NOT NULL FROM users WHERE id = ?', [$userId]);
    }

    /**
     * Ativa o 2FA depois de o utilizador provar que leu o segredo (código válido).
     * @return string[] códigos de recuperação (mostrados uma única vez)
     */
    public function enableTotp(int $userId, string $secret, string $code): array
    {
        $step = Totp::verify($secret, $code);
        if ($step === null) {
            throw new UserError('Código inválido. Confirme a hora do telemóvel e tente de novo.');
        }
        $this->app->db->run(
            'UPDATE users SET totp_secret_enc = ?, totp_enabled_at = UTC_TIMESTAMP(), totp_last_step = ? WHERE id = ?',
            [$this->app->crypto->wrap($secret, "totp|{$userId}"), $step, $userId]
        );
        $this->app->audit($userId, null, 'totp_enabled');
        return $this->newRecoveryCodes($userId);
    }

    /** @return string[] */
    public function newRecoveryCodes(int $userId): array
    {
        $codes = [];
        $this->app->db->tx(function (Db $db) use ($userId, &$codes) {
            $db->run('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);
            for ($i = 0; $i < 10; $i++) {
                $c = strtolower(substr(Totp::base32Encode(random_bytes(10)), 0, 10));
                $c = substr($c, 0, 5) . '-' . substr($c, 5);
                $codes[] = $c;
                $db->run('INSERT INTO user_recovery_codes (user_id, code_hash) VALUES (?, ?)', [$userId, password_hash($c, PASSWORD_DEFAULT)]);
            }
        });
        $this->app->audit($userId, null, 'recovery_codes_generated');
        return $codes;
    }

    /** Valida um código do autenticador ou um código de recuperação (que fica gasto). */
    public function verifySecondFactor(int $userId, string $code): bool
    {
        $u = $this->app->db->one('SELECT totp_secret_enc, totp_last_step FROM users WHERE id = ?', [$userId]);
        if (!$u || $u['totp_secret_enc'] === null) {
            return false;
        }
        $code = trim($code);
        if (preg_match('/^\d{3}\s?\d{3}$/', $code)) {
            $secret = $this->app->crypto->unwrap($u['totp_secret_enc'], "totp|{$userId}");
            $step = Totp::verify($secret, $code, $u['totp_last_step'] !== null ? (int) $u['totp_last_step'] : null);
            if ($step !== null) {
                $this->app->db->run('UPDATE users SET totp_last_step = ? WHERE id = ?', [$step, $userId]);
                return true;
            }
        } else {
            $norm = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
            $norm = substr($norm, 0, 5) . '-' . substr($norm, 5);
            foreach ($this->app->db->all('SELECT id, code_hash FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$userId]) as $r) {
                if (password_verify($norm, $r['code_hash'])) {
                    $this->app->db->run('UPDATE user_recovery_codes SET used_at = UTC_TIMESTAMP() WHERE id = ?', [$r['id']]);
                    $this->app->audit($userId, null, 'recovery_code_used');
                    return true;
                }
            }
        }
        $this->app->audit($userId, null, 'totp_failed');
        return false;
    }

    public function recoveryCodesLeft(int $userId): int
    {
        return (int) $this->app->db->value('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$userId]);
    }

    public function disableTotp(int $userId, ?int $byAdmin = null): void
    {
        $this->app->db->run('UPDATE users SET totp_secret_enc = NULL, totp_enabled_at = NULL, totp_last_step = NULL WHERE id = ?', [$userId]);
        $this->app->db->run('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);
        $this->app->audit($byAdmin ?? $userId, null, 'totp_disabled', $byAdmin ? ['user_id' => $userId] : []);
    }

    // ------------------------------------------------------------------
    // Chave API própria
    // ------------------------------------------------------------------
    public function setApiKey(int $userId, string $apiKey, bool $verify = true, string $provider = 'anthropic'): void
    {
        if ($provider !== 'anthropic') {
            $this->setProviderKey($userId, $provider, $apiKey, $verify);
            return;
        }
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

    /** v2.3.0: chave própria de OpenAI, Gemini ou Mistral (tabela user_keys). */
    private function setProviderKey(int $userId, string $provider, string $apiKey, bool $verify): void
    {
        if (!in_array($provider, Providers::KEYED, true)) {
            throw new UserError('Fornecedor inválido.');
        }
        $apiKey = trim($apiKey);
        $label = Providers::label($provider);
        if (!Providers::looksLikeKey($provider, $apiKey)) {
            throw new UserError("Formato de chave inválido para {$label}.");
        }
        if ($verify && !$this->app->llm($provider)->verifyKey($apiKey)) {
            throw new UserError("A {$label} recusou esta chave.");
        }
        $this->get($userId);
        $this->app->db->run(
            'INSERT INTO user_keys (user_id, provider, key_enc, key_hint, set_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE key_enc = VALUES(key_enc), key_hint = VALUES(key_hint), set_at = VALUES(set_at)',
            [$userId, $provider, $this->app->crypto->sealProviderKey($apiKey, $provider, $userId), '…' . substr($apiKey, -4)]
        );
        sodium_memzero($apiKey);
        $this->app->audit($userId, null, 'api_key_set', ['provider' => $provider]);
    }

    /** Chaves próprias por fornecedor: [fornecedor => ['hint' => …, 'set_at' => …]] */
    public function keys(int $userId): array
    {
        $out = [];
        $u = $this->app->db->one('SELECT anthropic_key_hint, anthropic_key_set_at FROM users WHERE id = ?', [$userId]);
        if ($u && $u['anthropic_key_hint'] !== null) {
            $out['anthropic'] = ['hint' => $u['anthropic_key_hint'], 'set_at' => $u['anthropic_key_set_at']];
        }
        foreach ($this->app->db->all('SELECT provider, key_hint, set_at FROM user_keys WHERE user_id = ?', [$userId]) as $r) {
            $out[$r['provider']] = ['hint' => $r['key_hint'], 'set_at' => $r['set_at']];
        }
        return $out;
    }

    public function removeApiKey(int $userId, string $provider = 'anthropic'): void
    {
        if ($provider !== 'anthropic') {
            $this->app->db->run('DELETE FROM user_keys WHERE user_id = ? AND provider = ?', [$userId, $provider]);
            $this->app->audit($userId, null, 'api_key_removed', ['provider' => $provider]);
            return;
        }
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
    /**
     * Chave a usar: a própria, senão a da plataforma (se autorizada).
     * $spend = true (pedido pago): recusa se o limite de gasto do mês já foi atingido (Limits).
     * $spend = false: consultas sem custo (estado e resultados de um lote já pago, cancelar).
     */
    public function resolveApiKey(int $userId, bool $spend = true, string $provider = 'anthropic'): array
    {
        $u = $this->app->db->one('SELECT anthropic_key_enc, allow_platform_key, active FROM users WHERE id = ?', [$userId]);
        if (!$u || !(int) $u['active']) {
            throw new NotFound('Utilizador');
        }
        if ($provider !== 'anthropic') {
            return $this->resolveProviderKey($userId, $spend, $provider, (int) $u['allow_platform_key'] === 1);
        }
        if ($u['anthropic_key_enc'] !== null) {
            if ($spend) {
                $this->app->limits()->assertCanSpend($userId, 'own');
            }
            return ['key' => $this->app->crypto->openApiKey($u['anthropic_key_enc'], $userId), 'source' => 'own'];
        }
        $platform = $this->app->config->str('anthropic', 'platform_key');
        if ((int) $u['allow_platform_key'] && $platform !== '') {
            if ($spend) {
                $this->app->limits()->assertCanSpend($userId, 'platform');
            }
            return ['key' => $platform, 'source' => 'platform'];
        }
        throw new UserError('Não tem chave da API Anthropic configurada. Adicione a sua chave em Acesso e segurança.');
    }

    /** v2.3.0: própria (user_keys), senão da plataforma (app.ini) se autorizada; o servidor local não tem custo nem limite. */
    private function resolveProviderKey(int $userId, bool $spend, string $provider, bool $allowPlatform): array
    {
        $c = $this->app->config;
        if (!Providers::valid($provider) || !Providers::configured($c, $provider)) {
            throw new UserError('O fornecedor ' . Providers::label($provider) . ' não está configurado no servidor.');
        }
        if ($provider === 'local') {
            return ['key' => Providers::platformKey($c, 'local'), 'source' => 'local'];
        }
        $blob = $this->app->db->value('SELECT key_enc FROM user_keys WHERE user_id = ? AND provider = ?', [$userId, $provider]);
        if (is_string($blob)) {
            if ($spend) {
                $this->app->limits()->assertCanSpend($userId, 'own');
            }
            return ['key' => $this->app->crypto->openProviderKey($blob, $provider, $userId), 'source' => 'own'];
        }
        $platform = Providers::platformKey($c, $provider);
        if ($allowPlatform && $platform !== '') {
            if ($spend) {
                $this->app->limits()->assertCanSpend($userId, 'platform');
            }
            return ['key' => $platform, 'source' => 'platform'];
        }
        throw new UserError('Não tem chave da API ' . Providers::label($provider) . ' configurada. Adicione a sua chave em Acesso e segurança.');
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
