<?php
/**
 * IDDMask v1.2.0 — utilitários de texto e marcadores
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Text
{
    /** [PESSOA_1], [CODIGO_POSTAL_12]… */
    public const TOKEN_RE = '/\[([A-Z]+(?:_[A-Z]+)*)_(\d+)\]/';

    /** Referências a documentos enviadas à IA: DOC_14 */
    public const DOC_RE = '/\bDOC_(\d+)\b/';

    public const TYPES = [
        'PESSOA', 'ORGANIZACAO', 'LOCAL', 'MORADA', 'CODIGO_POSTAL', 'NIF', 'NISS', 'CC',
        'IBAN', 'CARTAO_PAGAMENTO', 'TELEFONE', 'EMAIL', 'MATRICULA', 'IP', 'TERMO',
        'EMPRESA', 'IDENTIFICADOR', 'DATA_NASCIMENTO', 'PROCESSO', 'SEGREDO',
    ];

    public static function normalizeTerm(string $s): string
    {
        $s = class_exists(\Normalizer::class) ? (\Normalizer::normalize($s, \Normalizer::FORM_C) ?: $s) : $s;
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s) ?? $s));
    }

    public static function words(string $s): int
    {
        return count(preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /** Caminho de pasta limpo: "Contratos/2026" (sem barras nas pontas, sem "..") */
    public static function cleanPath(string $path): string
    {
        $parts = [];
        foreach (preg_split('#[/\\\\]+#', $path) ?: [] as $p) {
            $p = trim($p);
            if ($p === '' || $p === '.' || $p === '..') {
                continue;
            }
            $parts[] = mb_substr($p, 0, 255);
        }
        return implode('/', $parts);
    }

    /** Posições de ocorrências de $term em $text (palavra inteira, sem distinguir maiúsculas). Offsets em caracteres. */
    public static function findAll(string $text, string $term): array
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return [];
        }
        $re = '/(?<![\p{L}\p{N}_])' . preg_quote($term, '/') . '(?![\p{L}\p{N}_])/iu';
        if (!preg_match_all($re, $text, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $out = [];
        foreach ($m[0] as [$match, $byteOff]) {
            $start = mb_strlen(substr($text, 0, $byteOff));
            $out[] = [$start, $start + mb_strlen($match), $match];
        }
        return $out;
    }
}
