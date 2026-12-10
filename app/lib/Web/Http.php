<?php
/**
 * IDDMask v1.6.0 — pedido, resposta, sessão, CSRF e autenticação web
 *
 * Pensado para correr atrás de um túnel Cloudflare: o nginx só escuta
 * localmente, o IP real chega em CF-Connecting-IP (tratado pelo nginx)
 * e o HTTPS termina na Cloudflare (X-Forwarded-Proto: https).
 */
declare(strict_types=1);

namespace IDDMask\Web;

defined('IDDMASK') || exit;

use IDDMask\App;
use IDDMask\NotFound;

final class Http
{
    private const IDLE_SECONDS = 7200;       // sessão expira após 2 h sem atividade
    private const MAX_SECONDS = 43200;       // e no máximo 12 h depois do login

    public static ?array $user = null;

    // ------------------------------------------------------------------
    // Sessão
    // ------------------------------------------------------------------
    public static function isHttps(App $app): bool
    {
        if ($app->config->bool('web', 'force_secure_cookies', false)) {
            return true;
        }
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    public static function startSession(App $app): void
    {
        $dir = $app->config->str('web', 'session_dir', '/var/lib/iddmask/sessions');
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
        $secure = self::isHttps($app);
        session_name($secure ? '__Host-iddmask' : 'iddmask');
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) self::IDLE_SECONDS);
        session_start();

        $now = time();
        if (isset($_SESSION['uid'])) {
            $idle = $now - (int) ($_SESSION['seen'] ?? 0);
            $age = $now - (int) ($_SESSION['login_at'] ?? 0);
            if ($idle > self::IDLE_SECONDS || $age > self::MAX_SECONDS) {
                self::logout();
                session_start();
                self::flash('info', 'A sessão expirou. Entre novamente.');
            }
        }
        $_SESSION['seen'] = $now;
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
    }

    public static function login(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION['uid'] = $userId;
        $_SESSION['login_at'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => '/', 'secure' => $p['secure'],
                'httponly' => true, 'samesite' => 'Lax']);
            session_destroy();
        }
    }

    public static function user(App $app): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        if (empty($_SESSION['uid'])) {
            return null;
        }
        $u = $app->db->one(
            'SELECT id, email, name, role, active, UNIX_TIMESTAMP(password_changed_at) AS pw_changed FROM users WHERE id = ?',
            [(int) $_SESSION['uid']]
        );
        // conta desativada, ou palavra-passe mudada depois deste login (ex.: recuperação por email)
        if (!$u || !(int) $u['active'] || (int) ($_SESSION['login_at'] ?? 0) < (int) $u['pw_changed']) {
            self::logout();
            return null;
        }
        unset($u['pw_changed']);
        $u['id'] = (int) $u['id'];
        return self::$user = $u;
    }

    public static function requireUser(App $app): array
    {
        $u = self::user($app);
        if ($u === null) {
            if (self::wantsJson()) {
                self::json(['error' => 'Sessão terminada. Entre novamente.'], 401);
            }
            self::redirect('/login');
        }
        return $u;
    }

    public static function requireAdmin(App $app): array
    {
        $u = self::requireUser($app);
        if ($u['role'] !== 'admin') {
            throw new NotFound('Página');
        }
        return $u;
    }

    // ------------------------------------------------------------------
    // CSRF
    // ------------------------------------------------------------------
    public static function csrf(): string
    {
        return (string) ($_SESSION['csrf'] ?? '');
    }

    public static function checkCsrf(): void
    {
        $sent = (string) ($_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if ($sent === '' || !hash_equals(self::csrf(), $sent)) {
            if (self::wantsJson()) {
                self::json(['error' => 'O formulário expirou. Recarregue a página.'], 419);
            }
            self::flash('error', 'O formulário expirou. Tente novamente.');
            self::redirect($_SERVER['HTTP_REFERER'] ?? '/');
        }
    }

    // ------------------------------------------------------------------
    // Limite de tentativas de login (por IP e por email)
    // ------------------------------------------------------------------
    public static function loginBlocked(App $app, string $email): bool
    {
        $ip = self::ipBin();
        $byIp = $ip === null ? 0 : (int) $app->db->value(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'login_failed' AND ip = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE",
            [$ip]
        );
        $byEmail = (int) $app->db->value(
            "SELECT COUNT(*) FROM audit_log a JOIN users u ON u.id = a.user_id
             WHERE a.action = 'login_failed' AND u.email = ? AND a.created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE",
            [mb_strtolower(trim($email))]
        );
        return $byIp >= 10 || $byEmail >= 5;
    }

    /** Endereço público da plataforma, para ligações nos emails. Nunca vem do pedido (Host pode ser forjado). */
    public static function baseUrl(App $app): string
    {
        return rtrim($app->config->str('web', 'base_url'), '/');
    }

    public static function ipBin(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        return $ip !== '' ? (@inet_pton($ip) ?: null) : null;
    }

    // ------------------------------------------------------------------
    // Respostas
    // ------------------------------------------------------------------
    public static function wantsJson(): bool
    {
        return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
            || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    }

    /** v2.6.0: só para o fornecedor de identidade da entrada única (endereço vindo do issuer configurado). */
    public static function redirectExternal(string $url): void
    {
        if (!preg_match('#^https?://[^\s]+$#', $url)) {
            self::redirect('/login');
        }
        header('Location: ' . $url, true, 303);
        exit;
    }

    public static function redirect(string $to): void
    {
        // só caminhos locais (evita redirecionamentos abertos)
        $path = parse_url($to, PHP_URL_PATH) ?: '/';
        $query = parse_url($to, PHP_URL_QUERY);
        if ($path[0] !== '/' || str_starts_with($path, '//')) {
            $path = '/';
        }
        header('Location: ' . $path . ($query ? '?' . $query : ''), true, 303);
        exit;
    }

    public static function json(array $data, int $status = 200): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function flash(string $type, string $msg): void
    {
        $_SESSION['flash'][] = [$type, $msg];
    }

    public static function takeFlash(): array
    {
        $f = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $f;
    }

    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; "
            . "connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'");
        header('Cache-Control: no-store');
    }

    public static function render(App $app, string $view, array $vars = [], int $status = 200): void
    {
        http_response_code($status);
        $vars['app'] = $app;
        $vars['me'] = self::user($app);
        $vars['flash'] = self::takeFlash();
        $vars['csrf'] = self::csrf();
        View::page($view, $vars);
        exit;
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = $_POST[$key] ?? $_GET[$key] ?? null;
        return is_numeric($v) ? (int) $v : $default;
    }

    public static function str(string $key, string $default = ''): string
    {
        $v = $_POST[$key] ?? $_GET[$key] ?? null;
        return is_string($v) ? trim($v) : $default;
    }
}
