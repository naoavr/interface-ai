<?php
/**
 * IDDMask v1.5.0 — custo estimado de um pedido a partir de model_prices
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Pricing
{
    /** @var array<string, array|null> */
    private static array $cache = [];

    /**
     * @param array $u usage da API (input_tokens, output_tokens, cache_creation_input_tokens,
     *                 cache_read_input_tokens e, se existir, cache_creation {ephemeral_5m_input_tokens, ephemeral_1h_input_tokens})
     */
    public static function cost(Db $db, string $model, array $u, string $ttl = '5m', bool $batch = false): float
    {
        if (!array_key_exists($model, self::$cache)) {
            self::$cache[$model] = $db->one('SELECT * FROM model_prices WHERE model = ?', [$model]);
        }
        $p = self::$cache[$model];
        if (!$p) {
            return 0.0;
        }
        $in = (float) $p['input_per_mtok'];
        $out = (float) $p['output_per_mtok'];
        $inputTok = (int) ($u['input_tokens'] ?? 0);
        $readTok = (int) ($u['cache_read_input_tokens'] ?? 0);
        $writeTok = (int) ($u['cache_creation_input_tokens'] ?? 0);

        // Haiku 5.5: pedidos com mais de 100 000 tokens de entrada custam 5× mais
        if (str_starts_with($model, 'claude-haiku-5-5') && $inputTok + $readTok + $writeTok > 100000) {
            $in *= 5;
            $out *= 5;
        }

        $cc = $u['cache_creation'] ?? null;
        if (is_array($cc) && (isset($cc['ephemeral_5m_input_tokens']) || isset($cc['ephemeral_1h_input_tokens']))) {
            $write = (int) ($cc['ephemeral_5m_input_tokens'] ?? 0) * $in * (float) $p['cache_write_mult']
                   + (int) ($cc['ephemeral_1h_input_tokens'] ?? 0) * $in * (float) $p['cache_write_1h_mult'];
        } else {
            $mult = $ttl === '1h' ? (float) $p['cache_write_1h_mult'] : (float) $p['cache_write_mult'];
            $write = $writeTok * $in * $mult;
        }
        $total = $inputTok * $in + $write + $readTok * $in * (float) $p['cache_read_mult'] + (int) ($u['output_tokens'] ?? 0) * $out;
        if ($batch) {
            $total *= (float) $p['batch_mult'];
        }
        return round($total / 1_000_000, 6);
    }
}
