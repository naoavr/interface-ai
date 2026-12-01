<?php
/**
 * IDDMask v1.5.0 — cópias de segurança (lado da interface)
 * Só lê o estado escrito pelo backup.sh (root) e deixa o pedido "run".
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Backups
{
    private App $app;
    private string $stateDir;
    private string $reqDir;

    public function __construct(App $app)
    {
        $this->app = $app;
        $this->stateDir = rtrim($app->config->str('backup', 'state_dir', '/var/lib/iddmask-backup'), '/');
        $this->reqDir = rtrim($app->config->str('backup', 'request_dir', '/var/lib/iddmask/backup-request'), '/');
    }

    private function json(string $f): ?array
    {
        $p = $this->stateDir . '/' . $f;
        $d = is_readable($p) ? json_decode((string) file_get_contents($p), true) : null;
        return is_array($d) ? $d : null;
    }

    public function state(): array
    {
        $log = '';
        if (is_readable($this->stateDir . '/backup.log')) {
            $lines = file($this->stateDir . '/backup.log', FILE_IGNORE_NEW_LINES) ?: [];
            $log = implode("\n", array_slice($lines, -30));
        }
        return [
            'configured' => is_dir($this->stateDir),
            'status' => $this->json('status.json'),
            'list' => $this->json('list.json') ?? [],
            'pending' => is_file($this->reqDir . '/request'),
            'log' => $log,
        ];
    }

    public function requestRun(int $adminId): void
    {
        if (!is_dir($this->reqDir) || !is_writable($this->reqDir)) {
            throw new UserError('As cópias de segurança não estão configuradas neste servidor (corra o install.sh v1.5.0 ou superior).');
        }
        $st = $this->json('status.json');
        if ($st && ($st['state'] ?? '') === 'running') {
            throw new UserError('Já há uma cópia em curso.');
        }
        $tmp = $this->reqDir . '/.request.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, "run\n");
        chmod($tmp, 0640);
        rename($tmp, $this->reqDir . '/request');
        $this->app->audit($adminId, null, 'backup_requested');
    }
}
