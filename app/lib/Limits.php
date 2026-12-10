<?php
/**
 * IDDMask v1.7.0 — limites de gasto mensal (em USD, mês civil UTC)
 *
 *  - por utilizador: users.monthly_limit_usd (NULL = sem limite); conta todo o gasto
 *    dele, com chave própria ou da plataforma;
 *  - chave da plataforma: settings.platform_monthly_limit_usd (vazio = sem limite);
 *    conta o gasto de todos os utilizadores com essa chave.
 *
 * Antes de cada pedido pago (Users::resolveApiKey) verifica-se se o limite já foi
 * atingido. O pedido que atravessa o limite ainda é feito (o custo só se sabe no fim),
 * por isso o gasto pode passar ligeiramente do limite. Respostas da cache local são
 * gratuitas e continuam a funcionar.
 *
 * Avisos por email (se [mail] estiver configurado), uma vez por mês e por nível:
 * ao atingir limit_warn_pct (80% por omissão) e 100%. O da plataforma vai para os
 * administradores.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Limits
{
    public function __construct(private App $app)
    {
    }

    private static function monthStart(): string
    {
        return gmdate('Y-m-01 00:00:00');
    }

    public function userSpent(int $userId): float
    {
        return (float) $this->app->db->value(
            'SELECT COALESCE(SUM(cost_usd), 0) FROM api_usage WHERE user_id = ? AND created_at >= ?',
            [$userId, self::monthStart()]
        );
    }

    public function platformSpent(): float
    {
        return (float) $this->app->db->value(
            "SELECT COALESCE(SUM(cost_usd), 0) FROM api_usage WHERE key_source = 'platform' AND created_at >= ?",
            [self::monthStart()]
        );
    }

    public function userLimit(int $userId): ?float
    {
        $v = $this->app->db->value('SELECT monthly_limit_usd FROM users WHERE id = ?', [$userId]);
        return $v === null ? null : (float) $v;
    }

    public function platformLimit(): ?float
    {
        $v = trim($this->app->setting('platform_monthly_limit_usd', ''));
        return $v === '' ? null : (float) $v;
    }

    public function warnPct(): int
    {
        return max(1, min(99, (int) $this->app->setting('limit_warn_pct', '80')));
    }

    /** Estado para mostrar na interface. */
    public function status(int $userId): array
    {
        $spent = $this->userSpent($userId);
        $limit = $this->userLimit($userId);
        $pLimit = $this->platformLimit();
        $pSpent = $pLimit !== null ? $this->platformSpent() : 0.0;
        $pct = $limit !== null && $limit > 0 ? (int) floor($spent / $limit * 100) : ($limit !== null ? 100 : null);
        $pPct = $pLimit !== null && $pLimit > 0 ? (int) floor($pSpent / $pLimit * 100) : ($pLimit !== null ? 100 : null);
        return [
            'spent' => $spent, 'limit' => $limit, 'pct' => $pct,
            'platform_spent' => $pSpent, 'platform_limit' => $pLimit, 'platform_pct' => $pPct,
            'warn_pct' => $this->warnPct(),
            'blocked' => $limit !== null && $spent >= $limit,
            'platform_blocked' => $pLimit !== null && $pSpent >= $pLimit,
        ];
    }

    /** Recusa o pedido se o limite do utilizador (ou o da chave da plataforma) já foi atingido. */
    public function assertCanSpend(int $userId, string $source): void
    {
        $limit = $this->userLimit($userId);
        if ($limit !== null && $this->userSpent($userId) >= $limit) {
            throw new UserError(sprintf(
                'Atingiu o limite de gasto deste mês (%s USD). As respostas já guardadas em cache continuam disponíveis; para mais pedidos, fale com o administrador.',
                number_format($limit, 2, ',', ' ')
            ));
        }
        if ($source === 'platform') {
            $p = $this->platformLimit();
            if ($p !== null && $this->platformSpent() >= $p) {
                throw new UserError('A chave da plataforma atingiu o limite de gasto deste mês. Pode usar a sua própria chave da Anthropic (Acesso e segurança) ou falar com o administrador.');
            }
        }
    }

    /** Depois de registar um gasto: envia os avisos de 80% / 100% que ainda não foram enviados este mês. */
    public function afterSpend(int $userId, string $source): void
    {
        try {
            $warn = $this->warnPct();
            $limit = $this->userLimit($userId);
            if ($limit !== null && $limit > 0) {
                $pct = $this->userSpent($userId) / $limit * 100;
                foreach ([100, $warn] as $level) {
                    if ($pct >= $level) {
                        $this->notice("user:{$userId}", $level, function () use ($userId, $limit, $level) {
                            $u = $this->app->db->one('SELECT email, name FROM users WHERE id = ?', [$userId]);
                            if ($u) {
                                $this->mail([$u['email']], $level, $limit, $this->userSpent($userId), false, (string) $u['name']);
                            }
                        });
                        break;   // só o nível mais alto atingido
                    }
                }
            }
            if ($source === 'platform') {
                $p = $this->platformLimit();
                if ($p !== null && $p > 0) {
                    $pct = $this->platformSpent() / $p * 100;
                    foreach ([100, $warn] as $level) {
                        if ($pct >= $level) {
                            $this->notice('platform', $level, function () use ($p, $level) {
                                $admins = array_column($this->app->db->all(
                                    "SELECT email FROM users WHERE role = 'admin' AND active = 1"
                                ), 'email');
                                $this->mail($admins, $level, $p, $this->platformSpent(), true, 'Administrador');
                            });
                            break;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('IDDMask limites: ' . $e->getMessage());   // nunca impede a resposta
        }
    }

    /** Executa $send só na primeira vez que (âmbito, mês, nível) acontece. */
    private function notice(string $scope, int $level, callable $send): void
    {
        $n = $this->app->db->run(
            'INSERT IGNORE INTO limit_notices (scope, period, level) VALUES (?, ?, ?)',
            [$scope, gmdate('Y-m'), $level]
        )->rowCount();
        if ($n > 0) {
            $this->app->audit($scope === 'platform' ? null : (int) substr($scope, 5), null, 'limit_notice', ['scope' => $scope, 'level' => $level]);
            $send();
        }
    }

    private function mail(array $to, int $level, float $limit, float $spent, bool $platform, string $name): void
    {
        $mailer = $this->app->mailer();
        if (!$mailer->configured() || !$to) {
            return;
        }
        $fmt = static fn(float $v) => number_format($v, 2, ',', ' ');
        $what = $platform ? 'A chave da plataforma' : 'A sua conta';
        $subject = $level >= 100
            ? "IDDMask — limite de gasto mensal atingido"
            : "IDDMask — {$level}% do limite de gasto mensal";
        $body = "Olá {$name},\n\n"
            . "{$what} já gastou {$fmt($spent)} USD este mês, de um limite de {$fmt($limit)} USD ({$level}%).\n\n"
            . ($level >= 100
                ? ($platform
                    ? "Os pedidos com a chave da plataforma estão suspensos até ao início do próximo mês ou até o limite ser aumentado em Administração.\n"
                    : "Os pedidos à IA estão suspensos até ao início do próximo mês ou até o administrador aumentar o limite. As respostas em cache continuam disponíveis.\n")
                : "Quando chegar a 100%, os pedidos à IA ficam suspensos até ao início do próximo mês.\n")
            . "\nO consumo detalhado está em Conta e consumo.\n";
        foreach ($to as $email) {
            try {
                $mailer->send($email, $subject, $body);
            } catch (\Throwable $e) {
                error_log('IDDMask aviso de limite: ' . $e->getMessage());
            }
        }
    }
}
