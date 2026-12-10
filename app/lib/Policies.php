<?php
/**
 * IDDMask v2.5.0 — políticas por tipo de dado (por projeto)
 *
 *   mask    (por omissão) sai como marcador reversível [TIPO_N]
 *   remove  sai como [REMOVIDO]: a IA nem sabe que valor era, nem se dois eram o mesmo
 *   warn    na pergunta, pede confirmação antes de enviar (o valor sai mascarado)
 *   block   uma pergunta (ou pedido à API) com este tipo é recusada; nos documentos sai como [REMOVIDO]
 *
 * Aplica-se ao que sai do servidor (perguntas, documentos, excertos, histórico, resumos,
 * análise em massa e modo API). O que fica guardado localmente não muda.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Policies
{
    public const ACTIONS = ['mask' => 'Mascarar', 'remove' => 'Remover', 'warn' => 'Avisar', 'block' => 'Bloquear'];
    public const REMOVED = '[REMOVIDO]';

    /** @return array<string, string> tipo => remove|warn|block (só os que não são "mask") */
    public static function of(array $project): array
    {
        $p = json_decode((string) ($project['policies'] ?? ''), true);
        $out = [];
        foreach (is_array($p) ? $p : [] as $type => $act) {
            if (in_array($type, Text::TYPES, true) && in_array($act, ['remove', 'warn', 'block'], true)) {
                $out[$type] = $act;
            }
        }
        return $out;
    }

    /** Normaliza o que vem do formulário para guardar (null = tudo mascarado). */
    public static function clean(array $in): ?string
    {
        $out = [];
        foreach ($in as $type => $act) {
            if (in_array($type, Text::TYPES, true) && in_array($act, ['remove', 'warn', 'block'], true)) {
                $out[$type] = $act;
            }
        }
        return $out ? json_encode($out) : null;
    }

    /** Tipos de marcador presentes num texto mascarado. */
    public static function typesIn(string $masked): array
    {
        preg_match_all(Text::TOKEN_RE, $masked, $m);
        return array_values(array_unique($m[1] ?? []));
    }

    /** @return array{block: string[], warn: string[]} */
    public static function check(string $masked, array $policies): array
    {
        $r = ['block' => [], 'warn' => []];
        foreach (self::typesIn($masked) as $t) {
            if (($policies[$t] ?? '') === 'block') {
                $r['block'][] = $t;
            } elseif (($policies[$t] ?? '') === 'warn') {
                $r['warn'][] = $t;
            }
        }
        return $r;
    }

    public static function labels(array $types): string
    {
        return implode(', ', array_map(static fn($t) => mb_strtolower(Web\View::TYPES[$t] ?? $t), $types));
    }

    /** Troca os marcadores dos tipos "remove" e "block" por [REMOVIDO]. */
    public static function apply(string $masked, array $policies): string
    {
        $gone = array_keys(array_filter($policies, static fn($a) => $a === 'remove' || $a === 'block'));
        if (!$gone) {
            return $masked;
        }
        return (string) preg_replace_callback(Text::TOKEN_RE, static fn($m) => in_array($m[1], $gone, true) ? self::REMOVED : $m[0], $masked);
    }

    /** Aplica a todo o texto de um pedido no formato interno (system + messages). */
    public static function applyPayload(array $payload, array $policies): array
    {
        if (!array_filter($policies, static fn($a) => $a === 'remove' || $a === 'block')) {
            return $payload;
        }
        foreach ((array) ($payload['system'] ?? []) as $i => $b) {
            if (is_array($b) && isset($b['text'])) {
                $payload['system'][$i]['text'] = self::apply((string) $b['text'], $policies);
            }
        }
        foreach ((array) ($payload['messages'] ?? []) as $i => $m) {
            if (is_string($m['content'] ?? null)) {
                $payload['messages'][$i]['content'] = self::apply($m['content'], $policies);
                continue;
            }
            foreach ((array) ($m['content'] ?? []) as $j => $b) {
                if (is_array($b) && isset($b['text'])) {
                    $payload['messages'][$i]['content'][$j]['text'] = self::apply((string) $b['text'], $policies);
                }
            }
        }
        return $payload;
    }
}
