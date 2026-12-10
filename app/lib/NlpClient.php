<?php
/**
 * IDDMask v2.1.0 — cliente do serviço NLP interno (Python)
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class NlpClient
{
    private string $url;
    private string $token;

    public function __construct(Config $c)
    {
        $this->url = rtrim($c->str('nlp', 'url', 'http://127.0.0.1:8090'), '/');
        $this->token = $c->str('nlp', 'token');
        if ($this->token === '') {
            throw new \RuntimeException('[nlp] token não configurado.');
        }
    }

    public function extract(string $file, string $filename, string $ocr = 'auto'): array
    {
        return $this->call('/extract', [
            'file' => new \CURLFile($file, 'application/octet-stream', $filename),
            'ocr' => $ocr,
            'strip_repeated' => 'true',
        ], false, 900);
    }

    /**
     * @param string[] $texts
     * @param array<int, array{term:string,type:?string}> $always
     * @param string[] $never
     */
    /** Estado do serviço (sem token). [] se não responder. */
    public function health(): array
    {
        $ch = curl_init($this->url . '/health');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 3]);
        $res = curl_exec($ch);
        curl_close($ch);
        $data = is_string($res) ? json_decode($res, true) : null;
        return is_array($data) ? $data : [];
    }

    /** $llm: verificação adicional com o modelo local (mais lenta; só se o serviço tiver LLM_MODEL). */
    public function detect(array $texts, ?array $types, array $always, array $never, float $minScore = 0.0, bool $llm = false): array
    {
        $body = ['texts' => array_values($texts), 'always' => $always, 'never' => $never, 'min_score' => $minScore, 'llm' => $llm];
        if ($types) {
            $body['types'] = array_values($types);
        }
        return $this->call('/detect', $body, true, $llm ? 3600 : 600)['results'];
    }

    public function chunk(array $pages, int $words, int $overlap): array
    {
        return $this->call('/chunk', ['pages' => $pages, 'target_words' => $words, 'overlap_words' => $overlap], true)['chunks'];
    }

    /** @return array{model:string,dims:int,embeddings:array} */
    public function embed(array $texts): array
    {
        return $this->call('/embed', ['texts' => array_values($texts)], true, 900);
    }

    /**
     * Gera PDF, Word ou texto a partir de páginas JÁ MASCARADAS. Devolve os bytes do ficheiro.
     * @param array<int, array{page:int,text:string}> $pages
     */
    public function render(string $title, array $pages, string $format, string $mode): string
    {
        $ch = curl_init($this->url . '/render');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['title' => $title, 'pages' => array_values($pages), 'format' => $format, 'mode' => $mode],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['X-Service-Token: ' . $this->token, 'Content-Type: application/json'],
            CURLOPT_TIMEOUT => 300,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) {
            throw new \RuntimeException("Serviço NLP inacessível ({$this->url}): {$err}");
        }
        if ($status !== 200) {
            $data = json_decode((string) $res, true);
            $detail = is_array($data) && is_string($data['detail'] ?? null) ? $data['detail'] : substr((string) $res, 0, 300);
            if ($status === 413 || $status === 422) {
                throw new UserError($detail);
            }
            throw new \RuntimeException("Serviço NLP /render: HTTP {$status} {$detail}");
        }
        return (string) $res;
    }

    /**
     * v2.9.0: PDF com o aspeto do original e barras pretas por cima dos valores.
     * @param array<int, array{value:string, label:string}> $items
     * @return array{pdf:string, found:int, missing:int}
     */
    public function redactOriginal(string $file, string $filename, array $items, string $mode): array
    {
        $ch = curl_init($this->url . '/redact');
        $hdr = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'file' => new \CURLFile($file, 'application/octet-stream', $filename),
                'items' => json_encode(array_values($items), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'mode' => $mode,
            ],
            CURLOPT_HTTPHEADER => ['X-Service-Token: ' . $this->token],
            CURLOPT_TIMEOUT => 900,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $h) use (&$hdr) {
                if (preg_match('/^(X-Redact-\w+):\s*(\d+)/i', $h, $m)) {
                    $hdr[strtolower($m[1])] = (int) $m[2];
                }
                return strlen($h);
            },
        ]);
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) {
            throw new \RuntimeException("Serviço NLP inacessível ({$this->url}): {$err}");
        }
        if ($status !== 200) {
            $data = json_decode((string) $res, true);
            $detail = is_array($data) && is_string($data['detail'] ?? null) ? $data['detail'] : substr((string) $res, 0, 300);
            if (in_array($status, [413, 422], true)) {
                throw new UserError($detail);
            }
            throw new \RuntimeException("Serviço NLP /redact: HTTP {$status} {$detail}");
        }
        return ['pdf' => (string) $res, 'found' => $hdr['x-redact-found'] ?? 0, 'missing' => $hdr['x-redact-missing'] ?? 0];
    }

    private function call(string $path, array $body, bool $json, int $timeout = 120): array
    {
        $ch = curl_init($this->url . $path);
        $headers = ['X-Service-Token: ' . $this->token];
        if ($json) {
            $headers[] = 'Content-Type: application/json';
            $post = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } else {
            $post = $body;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $post,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) {
            throw new \RuntimeException("Serviço NLP inacessível ({$this->url}): {$err}");
        }
        $data = json_decode((string) $res, true);
        if ($status !== 200 || !is_array($data)) {
            $detail = is_array($data) ? ($data['detail'] ?? '') : substr((string) $res, 0, 300);
            if (is_array($detail)) {
                $detail = json_encode($detail, JSON_UNESCAPED_UNICODE);
            }
            if ($status === 415 || $status === 413 || $status === 422) {
                throw new UserError((string) $detail);
            }
            throw new \RuntimeException("Serviço NLP {$path}: HTTP {$status} {$detail}");
        }
        return $data;
    }
}
