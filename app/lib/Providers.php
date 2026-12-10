<?php
/**
 * IDDMask v2.3.0 — fornecedores de IA
 *
 * anthropic  API nativa (Messages, prompt caching, Batch API)
 * openai     API OpenAI (chat completions)
 * gemini     Google Gemini pelo endpoint compatível com OpenAI
 * mistral    Mistral (chat completions, compatível com OpenAI)
 * local      servidor próprio compatível com OpenAI (Ollama, vLLM, LM Studio…), sem custo
 *
 * O fornecedor de cada modelo vem de model_prices.provider (Administração › Preços dos modelos).
 * As chaves da plataforma e os endereços ficam no app.ini, numa secção por fornecedor.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Providers
{
    public const ALL = [
        'anthropic' => ['label' => 'Anthropic', 'url' => 'https://api.anthropic.com', 'key_hint' => 'sk-ant-…', 'console' => 'console.anthropic.com'],
        'openai'    => ['label' => 'OpenAI', 'url' => 'https://api.openai.com/v1', 'key_hint' => 'sk-…', 'console' => 'platform.openai.com'],
        'gemini'    => ['label' => 'Google Gemini', 'url' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'key_hint' => 'AIza…', 'console' => 'aistudio.google.com'],
        'mistral'   => ['label' => 'Mistral', 'url' => 'https://api.mistral.ai/v1', 'key_hint' => 'chave da Mistral', 'console' => 'console.mistral.ai'],
        'local'     => ['label' => 'Servidor local', 'url' => '', 'key_hint' => '', 'console' => ''],
    ];

    /** Fornecedores para os quais cada utilizador pode guardar a sua própria chave. */
    public const KEYED = ['anthropic', 'openai', 'gemini', 'mistral'];

    /** @var array<string, string> */
    private static array $cache = [];

    public static function valid(string $p): bool
    {
        return isset(self::ALL[$p]);
    }

    public static function label(string $p): string
    {
        return self::ALL[$p]['label'] ?? $p;
    }

    /** Fornecedor de um modelo (model_prices); sem registo, "claude-…" é Anthropic. */
    public static function of(Db $db, string $model): string
    {
        if (!array_key_exists($model, self::$cache)) {
            $p = $db->value('SELECT provider FROM model_prices WHERE model = ?', [$model]);
            self::$cache[$model] = is_string($p) && self::valid($p) ? $p : 'anthropic';
        }
        return self::$cache[$model];
    }

    public static function url(Config $c, string $p): string
    {
        return rtrim($c->str($p, 'api_url', self::ALL[$p]['url'] ?? ''), '/');
    }

    public static function platformKey(Config $c, string $p): string
    {
        return $c->str($p, $p === 'local' ? 'api_key' : 'platform_key');
    }

    /** O fornecedor pode ser usado nesta instalação? (local: só com api_url configurado) */
    public static function configured(Config $c, string $p): bool
    {
        return $p !== 'local' || self::url($c, 'local') !== '';
    }

    /** Validação simples do formato da chave (antes de a testar na API). */
    public static function looksLikeKey(string $p, string $key): bool
    {
        return match ($p) {
            'anthropic' => (bool) preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,200}$/', $key),
            'openai'    => (bool) preg_match('/^sk-[A-Za-z0-9_\-]{20,300}$/', $key),
            'gemini'    => (bool) preg_match('/^[A-Za-z0-9_\-]{30,200}$/', $key),
            'mistral'   => (bool) preg_match('/^[A-Za-z0-9_\-]{20,200}$/', $key),
            default     => false,
        };
    }
}
