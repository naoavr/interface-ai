<?php
/**
 * IDDMask v1.4.0 — atualizações a partir do GitHub (lado da interface)
 *
 * A aplicação web NÃO executa nada como root: só lê o estado escrito pelo
 * update.sh (pasta de root, só leitura) e deixa um pedido de texto numa
 * pasta sua ("check" ou "apply vX.Y.Z"), que o systemd entrega ao update.sh.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Updates
{
    private App $app;
    private string $stateDir;
    private string $reqDir;

    public function __construct(App $app)
    {
        $this->app = $app;
        $this->stateDir = rtrim($app->config->str('update', 'state_dir', '/var/lib/iddmask-update'), '/');
        $this->reqDir = rtrim($app->config->str('update', 'request_dir', '/var/lib/iddmask/update-request'), '/');
    }

    private function readJson(string $file): ?array
    {
        $p = $this->stateDir . '/' . $file;
        if (!is_readable($p)) {
            return null;
        }
        $d = json_decode((string) file_get_contents($p), true);
        return is_array($d) ? $d : null;
    }

    public function installedVersion(): string
    {
        $f = $this->app->config->str('update', 'version_file', '/opt/iddmask/VERSION');
        $v = is_readable($f) ? trim((string) file_get_contents($f)) : '';
        return $v !== '' ? $v : IDDMASK_VERSION;
    }

    public function state(): array
    {
        $available = $this->readJson('available.json');
        $status = $this->readJson('status.json');
        $pub = is_readable($this->stateDir . '/deploy_key.pub') ? trim((string) file_get_contents($this->stateDir . '/deploy_key.pub')) : '';
        $log = '';
        if (is_readable($this->stateDir . '/update.log')) {
            $lines = file($this->stateDir . '/update.log', FILE_IGNORE_NEW_LINES) ?: [];
            $log = implode("\n", array_slice($lines, -40));
        }
        return [
            'configured' => is_dir($this->stateDir),
            'installed' => $this->installedVersion(),
            'available' => $available,
            'status' => $status,
            'deploy_key' => $pub,
            'auto' => $this->autoEnabled(),
            'pending' => is_file($this->reqDir . '/request'),
            'log' => $log,
        ];
    }

    public function autoEnabled(): bool
    {
        $f = $this->reqDir . '/auto';
        return is_file($f) && !is_link($f) && trim((string) file_get_contents($f)) === '1';
    }

    private function write(string $name, string $content): void
    {
        if (!is_dir($this->reqDir) || !is_writable($this->reqDir)) {
            throw new UserError('As atualizações não estão configuradas neste servidor (corra o install.sh v1.4.0 ou superior).');
        }
        $tmp = $this->reqDir . '/.' . $name . '.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $content . "\n");
        chmod($tmp, 0640);
        rename($tmp, $this->reqDir . '/' . $name);
    }

    public function requestCheck(int $adminId): void
    {
        $this->write('request', 'check');
        $this->app->audit($adminId, null, 'update_check_requested');
    }

    public function requestApply(int $adminId, string $tag): void
    {
        if (!preg_match('/^v\d+\.\d+\.\d+$/', $tag)) {
            throw new UserError('Versão inválida.');
        }
        $available = $this->readJson('available.json');
        if (!$available || !in_array($tag, (array) ($available['tags'] ?? []), true)) {
            throw new UserError('Versão desconhecida. Verifique as atualizações primeiro.');
        }
        $st = $this->readJson('status.json');
        if ($st && in_array($st['state'] ?? '', ['running', 'rolling_back'], true)) {
            throw new UserError('Já há uma atualização em curso.');
        }
        $this->write('request', 'apply ' . $tag);
        $this->app->audit($adminId, null, 'update_requested', ['tag' => $tag]);
    }

    public function setAuto(int $adminId, bool $on): void
    {
        $this->write('auto', $on ? '1' : '0');
        $this->app->audit($adminId, null, $on ? 'update_auto_on' : 'update_auto_off');
    }
}
