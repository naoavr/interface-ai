<?php
/**
 * IDDMask v1.7.0 — reidentificação da resposta da IA enquanto chega (streaming)
 *
 * A IA escreve marcadores ([PESSOA_1], DOC_12) que podem chegar partidos entre
 * pedaços ("[PES" + "SOA_1]"). Este buffer só liberta texto que já não pode fazer
 * parte de um marcador incompleto, e liberta-o já com os valores reais.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class StreamUnmasker
{
    private const MAX_HOLD = 64;   // um marcador nunca é maior do que isto

    private string $buf = '';

    public function __construct(private Masker $masker)
    {
    }

    /** Recebe um pedaço (mascarado) e devolve o texto seguro já reidentificado (pode ser ''). */
    public function push(string $chunk): string
    {
        $this->buf .= $chunk;
        $cut = $this->safeLength($this->buf);
        if ($cut === 0) {
            return '';
        }
        $out = substr($this->buf, 0, $cut);
        $this->buf = (string) substr($this->buf, $cut);
        return $this->masker->unmask($out);
    }

    /** No fim: liberta o que restar. */
    public function flush(): string
    {
        $out = $this->buf;
        $this->buf = '';
        return $out === '' ? '' : $this->masker->unmask($out);
    }

    /** Quantos bytes do início podem sair sem cortar um marcador a meio. */
    private function safeLength(string $s): int
    {
        $len = strlen($s);
        $hold = $len;
        // "[" sem "]" depois: pode ser o início de [TIPO_N]
        $open = strrpos($s, '[');
        if ($open !== false && strpos($s, ']', $open) === false && $len - $open <= self::MAX_HOLD
            && preg_match('/^\[[A-Z_]*\d*$/', substr($s, $open))) {
            $hold = $open;
        }
        // fim em "D", "DO", "DOC", "DOC_" ou "DOC_12" (o número pode continuar)
        if (preg_match('/(?<![A-Za-z0-9_])D(?:O(?:C(?:_\d*)?)?)?$/', substr($s, 0, $hold), $m, PREG_OFFSET_CAPTURE)) {
            $hold = min($hold, (int) $m[0][1]);
        }
        // nunca cortar um carácter UTF-8 a meio
        while ($hold > 0 && $hold < $len && (ord($s[$hold]) & 0xC0) === 0x80) {
            $hold--;
        }
        return $hold;
    }
}
