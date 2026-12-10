<?php
/**
 * IDDMask v2.6.0 — alertas de acontecimentos fora do normal
 *
 * A cada registo de auditoria, se a ação pertence a uma regra, conta quantas vezes a mesma
 * pessoa (ou o mesmo IP, nas entradas falhadas sem conta) a fez na última hora. Ao chegar ao
 * limite (Administração › Auditoria e alertas; 0 = desligado), cria um alerta e envia email aos
 * destinatários (ou a todos os administradores). No máximo um alerta por regra e pessoa por hora.
 * Nunca impede a ação que o originou.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Alerts
{
    public const RULES = [
        'downloads'    => ['label' => 'Descargas de originais', 'actions' => ['download']],
        'exports'      => ['label' => 'Exportações de documentos', 'actions' => ['export_masked']],
        'api'          => ['label' => 'Pedidos pela API e pela extensão', 'actions' => ['api_request', 'api_mask', 'api_unmask', 'mcp_call']],
        'login_failed' => ['label' => 'Entradas falhadas', 'actions' => ['login_failed', 'totp_failed']],
        'policy'       => ['label' => 'Dados vigiados pelas políticas', 'actions' => ['policy_blocked', 'policy_warn_confirmed', 'policy_warn_api']],
    ];

    public function __construct(private App $app)
    {
    }

    public static function ruleFor(string $action): ?string
    {
        foreach (self::RULES as $rule => $r) {
            if (in_array($action, $r['actions'], true)) {
                return $rule;
            }
        }
        return null;
    }

    public function threshold(string $rule): int
    {
        return max(0, (int) $this->app->setting('alert_' . $rule, '0'));
    }

    public function onAudit(?int $userId, ?int $projectId, string $action, ?string $ip): void
    {
        $rule = self::ruleFor($action);
        if ($rule === null || ($limit = $this->threshold($rule)) === 0) {
            return;
        }
        $db = $this->app->db;
        $in = Db::in(self::RULES[$rule]['actions']);
        if ($userId !== null) {
            $n = (int) $db->value(
                "SELECT COUNT(*) FROM audit_log WHERE user_id = ? AND action IN ({$in}) AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR",
                array_merge([$userId], self::RULES[$rule]['actions'])
            );
        } elseif ($ip !== null) {
            $n = (int) $db->value(
                "SELECT COUNT(*) FROM audit_log WHERE user_id IS NULL AND ip = ? AND action IN ({$in}) AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR",
                array_merge([$ip], self::RULES[$rule]['actions'])
            );
        } else {
            return;
        }
        if ($n < $limit) {
            return;
        }
        $recent = $db->value(
            'SELECT id FROM alerts WHERE rule = ? AND user_id <=> ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR LIMIT 1',
            [$rule, $userId]
        );
        if ($recent) {
            return;
        }
        $id = $db->insert('INSERT INTO alerts (rule, user_id, project_id, count, threshold) VALUES (?, ?, ?, ?, ?)',
            [$rule, $userId, $projectId, $n, $limit]);
        if ($this->mail($rule, $userId, $projectId, $n, $limit, $ip)) {
            $db->run('UPDATE alerts SET emailed = 1 WHERE id = ?', [$id]);
        }
    }

    /** Destinatários: os configurados, senão todos os administradores ativos. */
    public function recipients(): array
    {
        $list = array_filter(array_map('trim', explode(',', $this->app->setting('alert_emails', ''))),
            static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
        if (!$list) {
            $list = array_column($this->app->db->all("SELECT email FROM users WHERE role = 'admin' AND active = 1"), 'email');
        }
        return array_values(array_unique($list));
    }

    private function mail(string $rule, ?int $userId, ?int $projectId, int $n, int $limit, ?string $ip): bool
    {
        $mailer = $this->app->mailer();
        if (!$mailer->configured()) {
            return false;
        }
        $who = $userId !== null ? (string) $this->app->db->value('SELECT email FROM users WHERE id = ?', [$userId]) : 'sem conta (IP ' . ($ip ? (string) @inet_ntop($ip) : '?') . ')';
        $proj = $projectId !== null ? (string) $this->app->db->value('SELECT name FROM projects WHERE id = ?', [$projectId]) : '';
        $base = rtrim($this->app->config->str('web', 'base_url'), '/');
        $body = "Alerta do IDDMask: " . self::RULES[$rule]['label'] . "\n\n"
              . "Quem: {$who}\n" . ($proj !== '' ? "Projeto: {$proj}\n" : '')
              . "{$n} na última hora (limite: {$limit}).\n\n"
              . 'Veja o registo em ' . ($base !== '' ? $base : '<endereço do IDDMask>') . "/admin/audit\n";
        $ok = false;
        foreach ($this->recipients() as $to) {
            try {
                $mailer->send($to, 'IDDMask: alerta — ' . self::RULES[$rule]['label'], $body);
                $ok = true;
            } catch (\Throwable $e) {
                error_log('IDDMask alerta: ' . $e->getMessage());
            }
        }
        return $ok;
    }
}
