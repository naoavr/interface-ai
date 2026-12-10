<?php
/**
 * IDDMask v1.3.0 — renderização das páginas (PHP simples, sem motor de templates)
 */
declare(strict_types=1);

namespace IDDMask\Web;

defined('IDDMASK') || exit;

final class View
{
    public static function page(string $view, array $vars): void
    {
        $file = IDDMASK_ROOT . '/views/' . $view . '.php';
        if (!preg_match('/^[a-z0-9_]+$/', $view) || !is_file($file)) {
            throw new \RuntimeException("Vista inexistente: {$view}");
        }
        $vars['view'] = $view;
        extract($vars, EXTR_SKIP);
        ob_start();
        require $file;
        $content = (string) ob_get_clean();
        $layout = $vars['layout'] ?? 'layout';
        require IDDMASK_ROOT . '/views/' . $layout . '.php';
    }

    public static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function bytes(int $n): string
    {
        $u = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $f = (float) $n;
        while ($f >= 1024 && $i < 3) {
            $f /= 1024;
            $i++;
        }
        return ($i ? number_format($f, 1, ',', ' ') : (string) $n) . ' ' . $u[$i];
    }

    public static function num(int|float|string|null $n, int $dec = 0): string
    {
        return number_format((float) $n, $dec, ',', ' ');
    }

    public static function date(?string $utc): string
    {
        if (!$utc) {
            return '—';
        }
        $d = new \DateTime($utc, new \DateTimeZone('UTC'));
        $d->setTimezone(new \DateTimeZone('Europe/Lisbon'));
        return $d->format('d/m/Y H:i');
    }

    public const STATUS = [
        'pending' => ['Na fila', 'info'],
        'extracting' => ['A extrair', 'info'],
        'detecting' => ['A detetar', 'info'],
        'review' => ['Em revisão', 'warn'],
        'masking' => ['A mascarar', 'info'],
        'embedding' => ['A indexar', 'info'],
        'ready' => ['Pronto', 'ok'],
        'error' => ['Erro', 'err'],
    ];

    public const TYPES = [
        'PESSOA' => 'Pessoa', 'ORGANIZACAO' => 'Organização', 'LOCAL' => 'Local', 'MORADA' => 'Morada',
        'CODIGO_POSTAL' => 'Código postal', 'NIF' => 'NIF', 'NISS' => 'NISS', 'CC' => 'Cartão de Cidadão',
        'IBAN' => 'IBAN', 'CARTAO_PAGAMENTO' => 'Cartão de pagamento', 'TELEFONE' => 'Telefone',
        'EMAIL' => 'Email', 'MATRICULA' => 'Matrícula', 'IP' => 'Endereço IP', 'TERMO' => 'Termo',
        'EMPRESA' => 'Empresa', 'IDENTIFICADOR' => 'N.º de cliente/conta', 'DATA_NASCIMENTO' => 'Data de nascimento',
        'PROCESSO' => 'N.º de processo', 'SEGREDO' => 'Segredo (chave, token, palavra-passe)',
    ];

    public const SOURCES = ['ner' => 'NER', 'pattern' => 'padrão', 'always' => 'regra', 'propagated' => 'repetição', 'llm' => 'modelo local'];

    /** Página do documento com as entidades destacadas (para a revisão). */
    public static function highlight(string $text, array $entities, array $excluded): string
    {
        usort($entities, static fn($a, $b) => $a['start'] <=> $b['start']);
        $out = '';
        $pos = 0;
        foreach ($entities as $e) {
            if ($e['start'] < $pos) {
                continue;
            }
            $out .= self::e(mb_substr($text, $pos, $e['start'] - $pos));
            $cls = isset($excluded[$e['id']]) ? 'hl hl-off' : ($e['score'] < 0.6 ? 'hl hl-low' : 'hl');
            $out .= '<mark class="' . $cls . '" data-ent="' . (int) $e['id'] . '" title="' . self::e(self::TYPES[$e['type']] ?? $e['type']) . '">'
                  . self::e(mb_substr($text, $e['start'], $e['end'] - $e['start'])) . '</mark>';
            $pos = $e['end'];
        }
        return $out . self::e(mb_substr($text, $pos));
    }

    /** Marcadores [TIPO_N] e DOC_n destacados no texto mascarado. */
    public static function tokens(string $masked): string
    {
        $s = self::e($masked);
        return (string) preg_replace('/\[[A-Z]+(?:_[A-Z]+)*_\d+\]|\bDOC_\d+\b/', '<span class="tok">$0</span>', $s);
    }

    /** Markdown mínimo e seguro (negrito, listas, parágrafos) para as respostas. */
    public static function answer(string $text): string
    {
        $s = self::e($text);
        $s = (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $s);
        $s = (string) preg_replace('/`([^`\n]+)`/', '<code>$1</code>', $s);
        $html = '';
        $inList = false;
        foreach (preg_split('/\n/', $s) ?: [] as $line) {
            if (preg_match('/^\s*[-*•]\s+(.*)$/', $line, $m) || preg_match('/^\s*\d+[.)]\s+(.*)$/', $line, $m)) {
                if (!$inList) {
                    $html .= '<ul>';
                    $inList = true;
                }
                $html .= '<li>' . $m[1] . '</li>';
                continue;
            }
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
            if (preg_match('/^#{1,4}\s+(.*)$/', $line, $m)) {
                $html .= '<p><strong>' . $m[1] . '</strong></p>';
            } elseif (trim($line) !== '') {
                $html .= '<p>' . $line . '</p>';
            }
        }
        return $html . ($inList ? '</ul>' : '');
    }
}
