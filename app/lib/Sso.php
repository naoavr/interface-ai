<?php
/**
 * IDDMask v2.6.0 — entrada única (SSO) por OpenID Connect
 *
 * Fornecedores no app.ini, uma secção por cada um (só aparecem se tiverem issuer e client_id):
 *   [sso_microsoft]  issuer = https://login.microsoftonline.com/<id do tenant>/v2.0
 *   [sso_google]     issuer = https://accounts.google.com
 *   [sso_oidc]       qualquer outro fornecedor OpenID Connect (Keycloak, Authentik, Okta…)
 * Em cada um: client_id, client_secret, label (texto do botão), allowed_domains (ex.: empresa.pt,
 * vazio = qualquer), auto_create (1 = cria a conta na primeira entrada), skip_2fa (1 = a verificação
 * em dois passos fica a cargo do fornecedor; por omissão 1).
 * Endereço de retorno a registar no fornecedor: <base_url>/login/sso/<nome>/callback
 *
 * Fluxo: código de autorização com PKCE (S256), state e nonce na sessão. O id_token vem
 * diretamente do token endpoint por TLS, autenticado com o client_secret, por isso valida-se
 * iss, aud, exp e nonce (OpenID Connect Core 3.1.3.7).
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Sso
{
    public const NAMES = ['microsoft' => 'Microsoft', 'google' => 'Google', 'oidc' => 'SSO'];

    public function __construct(private App $app)
    {
    }

    /** @return array<string, array{label:string}> fornecedores configurados */
    public function providers(): array
    {
        $out = [];
        foreach (self::NAMES as $name => $label) {
            $c = $this->app->config;
            if ($c->str('sso_' . $name, 'issuer') !== '' && $c->str('sso_' . $name, 'client_id') !== '') {
                $out[$name] = ['label' => $c->str('sso_' . $name, 'label', 'Entrar com ' . $label)];
            }
        }
        return $out;
    }

    private function cfg(string $name, string $key, string $default = ''): string
    {
        return $this->app->config->str('sso_' . $name, $key, $default);
    }

    private function redirectUri(string $name): string
    {
        $base = rtrim($this->app->config->str('web', 'base_url'), '/');
        if ($base === '') {
            throw new UserError('Falta o endereço público ([web] base_url) para a entrada única.');
        }
        return "{$base}/login/sso/{$name}/callback";
    }

    private function discovery(string $name): array
    {
        $issuer = rtrim($this->cfg($name, 'issuer'), '/');
        $d = $this->http('GET', $issuer . '/.well-known/openid-configuration');
        if (!isset($d['authorization_endpoint'], $d['token_endpoint'])) {
            throw new \RuntimeException('Configuração OpenID inválida em ' . $issuer);
        }
        return $d;
    }

    /** Endereço para onde enviar o browser (guarda state, nonce e verificador PKCE na sessão). */
    public function start(string $name): string
    {
        if (!isset($this->providers()[$name])) {
            throw new NotFound('Fornecedor');
        }
        $d = $this->discovery($name);
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $_SESSION['sso'] = ['name' => $name, 'state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'at' => time()];
        $q = http_build_query([
            'response_type' => 'code', 'client_id' => $this->cfg($name, 'client_id'),
            'redirect_uri' => $this->redirectUri($name), 'scope' => 'openid email profile',
            'state' => $state, 'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
        return $d['authorization_endpoint'] . (str_contains($d['authorization_endpoint'], '?') ? '&' : '?') . $q;
    }

    /**
     * Regresso do fornecedor: troca o código, valida o id_token e devolve a conta.
     * @return array{user_id:int, skip_2fa:bool}
     */
    public function callback(string $name, array $get): array
    {
        $s = $_SESSION['sso'] ?? null;
        unset($_SESSION['sso']);
        if (!is_array($s) || $s['name'] !== $name || time() - (int) $s['at'] > 600
            || !hash_equals((string) $s['state'], (string) ($get['state'] ?? ''))) {
            throw new UserError('A entrada única expirou ou não é válida. Tente de novo.');
        }
        if (!empty($get['error'])) {
            throw new UserError('O fornecedor recusou a entrada: ' . mb_substr((string) ($get['error_description'] ?? $get['error']), 0, 200));
        }
        $d = $this->discovery($name);
        $tok = $this->http('POST', $d['token_endpoint'], [
            'grant_type' => 'authorization_code', 'code' => (string) ($get['code'] ?? ''),
            'redirect_uri' => $this->redirectUri($name), 'client_id' => $this->cfg($name, 'client_id'),
            'client_secret' => $this->cfg($name, 'client_secret'), 'code_verifier' => $s['verifier'],
        ]);
        $claims = self::claims((string) ($tok['id_token'] ?? ''));
        $issuer = rtrim($this->cfg($name, 'issuer'), '/');
        $aud = (array) ($claims['aud'] ?? []);
        if (rtrim((string) ($claims['iss'] ?? ''), '/') !== $issuer || !in_array($this->cfg($name, 'client_id'), $aud, true)
            || (int) ($claims['exp'] ?? 0) < time() - 60 || !hash_equals((string) $s['nonce'], (string) ($claims['nonce'] ?? ''))) {
            throw new UserError('A resposta do fornecedor de identidade não é válida.');
        }
        $email = mb_strtolower(trim((string) ($claims['email'] ?? $claims['preferred_username'] ?? $claims['upn'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || (isset($claims['email_verified']) && !$claims['email_verified'])) {
            throw new UserError('O fornecedor não indicou um email verificado.');
        }
        $domains = array_filter(array_map(static fn($x) => mb_strtolower(trim($x)), explode(',', $this->cfg($name, 'allowed_domains'))));
        if ($domains && !in_array(substr(strrchr($email, '@'), 1), $domains, true)) {
            throw new UserError('Este domínio de email não pode entrar no IDDMask.');
        }
        $db = $this->app->db;
        $u = $db->one('SELECT id, active, sso_provider, sso_subject FROM users WHERE email = ?', [$email]);
        $sub = (string) ($claims['sub'] ?? '');
        if (!$u) {
            if (!$this->app->config->bool('sso_' . $name, 'auto_create', false)) {
                throw new UserError("Não existe conta para {$email}. Peça ao administrador para a criar.");
            }
            $display = trim((string) ($claims['name'] ?? '')) ?: strstr($email, '@', true);
            $uid = $this->app->users()->create($email, mb_substr($display, 0, 120), bin2hex(random_bytes(24)));
            $this->app->audit($uid, null, 'user_created_sso', ['provider' => $name]);
            $u = ['id' => $uid, 'active' => 1, 'sso_subject' => null];
        }
        if (!(int) $u['active']) {
            throw new UserError('Esta conta está desativada.');
        }
        // a conta fica ligada ao primeiro "sub" com que entrou: outro sub com o mesmo email é recusado
        if (!empty($u['sso_subject']) && $sub !== '' && ($u['sso_provider'] ?? '') === $name && !hash_equals((string) $u['sso_subject'], $sub)) {
            throw new UserError('Esta conta está ligada a outra identidade neste fornecedor.');
        }
        $db->run('UPDATE users SET sso_provider = ?, sso_subject = COALESCE(sso_subject, ?), last_login_at = UTC_TIMESTAMP() WHERE id = ?',
            [$name, $sub !== '' ? $sub : null, (int) $u['id']]);
        $this->app->audit((int) $u['id'], null, 'login_sso', ['provider' => $name]);
        return ['user_id' => (int) $u['id'], 'skip_2fa' => $this->app->config->bool('sso_' . $name, 'skip_2fa', true)];
    }

    /** Conteúdo (payload) do id_token. */
    public static function claims(string $jwt): array
    {
        $p = explode('.', $jwt);
        if (count($p) !== 3) {
            throw new UserError('O fornecedor não devolveu um id_token.');
        }
        $json = base64_decode(strtr($p[1], '-_', '+/') . str_repeat('=', (4 - strlen($p[1]) % 4) % 4), true);
        $c = $json !== false ? json_decode($json, true) : null;
        if (!is_array($c)) {
            throw new UserError('id_token ilegível.');
        }
        return $c;
    }

    private function http(string $method, string $url, ?array $form = null): array
    {
        if (!preg_match('#^https?://#', $url)) {
            throw new \RuntimeException('Endereço inválido: ' . $url);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query((array) $form));
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = is_string($body) ? json_decode($body, true) : null;
        if ($status !== 200 || !is_array($j)) {
            $err = is_array($j) ? (string) ($j['error_description'] ?? $j['error'] ?? '') : '';
            throw new UserError("Falha a contactar o fornecedor de identidade (HTTP {$status}) {$err}");
        }
        return $j;
    }
}
