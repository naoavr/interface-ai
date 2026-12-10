<?php
/**
 * IDDMask v1.7.0 — cliente mínimo da API Anthropic (Messages)
 * A chave é passada em cada chamada: cada utilizador usa a sua.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class AnthropicClient
{
    private string $baseUrl;
    private string $version;
    private int $timeout;

    public function __construct(Config $c)
    {
        $this->baseUrl = rtrim($c->str('anthropic', 'api_url', 'https://api.anthropic.com'), '/');
        $this->version = $c->str('anthropic', 'api_version', '2023-06-01');
        $this->timeout = $c->int('anthropic', 'timeout', 300);
    }

    /** Formato da chave: "sk-ant-…" */
    public static function looksLikeKey(string $key): bool
    {
        return (bool) preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,200}$/', $key);
    }

    /** Valida a chave sem gastar tokens (lista de modelos). */
    public function verifyKey(string $apiKey): bool
    {
        [$status] = $this->request('GET', '/v1/models?limit=1', $apiKey, null, 20);
        if ($status === 200) {
            return true;
        }
        if ($status === 401 || $status === 403) {
            return false;
        }
        throw new UserError("Não foi possível validar a chave agora (HTTP {$status}). Tente novamente.");
    }

    /** @param callable|null $tick chamado periodicamente enquanto se espera (keepalive) */
    public function messages(string $apiKey, array $payload, ?callable $tick = null): array
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            [$status, $body] = $this->request('POST', '/v1/messages', $apiKey, $payload, $this->timeout, $tick);
            if ($status === 200) {
                $json = json_decode($body, true);
                if (!is_array($json)) {
                    throw new \RuntimeException('Resposta inválida da API.');
                }
                return $json;
            }
            // sobrecarga / limite: tentar de novo com espera crescente
            if (in_array($status, [429, 500, 502, 503, 529], true) && $attempt < 3) {
                usleep(1000000 * 2 ** $attempt);
                continue;
            }
            $err = json_decode($body, true)['error']['message'] ?? substr($body, 0, 300);
            switch ($status) {
                case 401:
                case 403:
                    throw new UserError('A chave da API Anthropic foi recusada. Verifique a chave nas definições da conta.');
                case 429:
                    throw new UserError('Limite de pedidos da API atingido. Aguarde um pouco e tente novamente.');
                case 400:
                    throw new UserError('Pedido recusado pela API: ' . $err);
                default:
                    throw new \RuntimeException("API Anthropic: HTTP {$status}: {$err}");
            }
        }
    }

    /**
     * Como messages(), mas com a resposta em streaming (SSE da API): $onText recebe cada
     * pedaço de texto à medida que chega. Devolve a mensagem final no mesmo formato de
     * messages() (content, usage, stop_reason, model), para o resto do código não mudar.
     * Só repete o pedido (429/5xx) se ainda não tiver chegado texto nenhum.
     */
    public function messagesStream(string $apiKey, array $payload, callable $onText, ?callable $tick = null): array
    {
        $payload['stream'] = true;
        $attempt = 0;
        while (true) {
            $attempt++;
            $st = ['status' => 0, 'buf' => '', 'raw' => '', 'text' => '', 'usage' => [], 'stop' => null,
                   'model' => $payload['model'] ?? '', 'error' => null, 'emitted' => false];
            $ch = curl_init($this->baseUrl . '/v1/messages');
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_HTTPHEADER => [
                    'x-api-key: ' . $apiKey,
                    'anthropic-version: ' . $this->version,
                    'content-type: application/json',
                    'accept: text/event-stream',
                ],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $h) use (&$st) {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                        $st['status'] = (int) $m[1];
                    }
                    return strlen($h);
                },
                CURLOPT_WRITEFUNCTION => function ($ch, string $data) use (&$st, $onText, $tick) {
                    if ($st['status'] !== 200) {
                        $st['raw'] .= $data;            // erro: o corpo é JSON normal
                        return strlen($data);
                    }
                    $st['buf'] .= str_replace("\r\n", "\n", $data);
                    while (($p = strpos($st['buf'], "\n\n")) !== false) {
                        $this->streamEvent(substr($st['buf'], 0, $p), $st, $onText);
                        $st['buf'] = (string) substr($st['buf'], $p + 2);
                    }
                    if ($tick !== null) {
                        $tick();
                    }
                    return strlen($data);
                },
            ]);
            if ($tick !== null) {
                curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                curl_setopt($ch, CURLOPT_XFERINFOFUNCTION, static function () use ($tick) {
                    $tick();
                    return 0;
                });
            }
            $ok = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($ok === false && $st['status'] === 0) {
                throw new \RuntimeException('Sem ligação à API Anthropic: ' . $err);
            }
            if ($st['status'] === 200) {
                if (trim($st['buf']) !== '') {
                    $this->streamEvent($st['buf'], $st, $onText);
                }
                if ($st['error'] !== null) {
                    if (!$st['emitted'] && in_array($st['error']['type'] ?? '', ['overloaded_error', 'api_error'], true) && $attempt < 3) {
                        usleep(1000000 * 2 ** $attempt);
                        continue;
                    }
                    throw new \RuntimeException('API Anthropic (stream): ' . ($st['error']['message'] ?? 'erro'));
                }
                if ($ok === false) {
                    throw new \RuntimeException('Ligação à API Anthropic interrompida: ' . $err);
                }
                return [
                    'type' => 'message',
                    'model' => $st['model'],
                    'content' => [['type' => 'text', 'text' => $st['text']]],
                    'stop_reason' => $st['stop'],
                    'usage' => $st['usage'],
                ];
            }
            $status = $st['status'];
            if (in_array($status, [429, 500, 502, 503, 529], true) && $attempt < 3) {
                usleep(1000000 * 2 ** $attempt);
                continue;
            }
            $msg = json_decode($st['raw'], true)['error']['message'] ?? substr($st['raw'], 0, 300);
            switch ($status) {
                case 401:
                case 403:
                    throw new UserError('A chave da API Anthropic foi recusada. Verifique a chave nas definições da conta.');
                case 429:
                    throw new UserError('Limite de pedidos da API atingido. Aguarde um pouco e tente novamente.');
                case 400:
                    throw new UserError('Pedido recusado pela API: ' . $msg);
                default:
                    throw new \RuntimeException("API Anthropic: HTTP {$status}: {$msg}");
            }
        }
    }

    /** Um evento SSE da API (event: …\ndata: {...}). */
    private function streamEvent(string $block, array &$st, callable $onText): void
    {
        $data = '';
        foreach (explode("\n", $block) as $line) {
            if (str_starts_with($line, 'data:')) {
                $data .= ltrim(substr($line, 5));
            }
        }
        if ($data === '') {
            return;
        }
        $ev = json_decode($data, true);
        if (!is_array($ev)) {
            return;
        }
        switch ($ev['type'] ?? '') {
            case 'message_start':
                $st['usage'] = $ev['message']['usage'] ?? [];
                $st['model'] = $ev['message']['model'] ?? $st['model'];
                break;
            case 'content_block_delta':
                if (($ev['delta']['type'] ?? '') === 'text_delta' && ($t = (string) ($ev['delta']['text'] ?? '')) !== '') {
                    $st['text'] .= $t;
                    $st['emitted'] = true;
                    $onText($t);
                }
                break;
            case 'message_delta':
                $st['stop'] = $ev['delta']['stop_reason'] ?? $st['stop'];
                foreach ($ev['usage'] ?? [] as $k => $v) {
                    $st['usage'][$k] = $v;      // output_tokens é o total acumulado
                }
                break;
            case 'error':
                $st['error'] = $ev['error'] ?? ['message' => 'erro'];
                break;
        }
    }

    // ------------------------------------------------------------------
    // Batch API (50% do preço; resultados até 24 h)
    // ------------------------------------------------------------------
    public function createBatch(string $apiKey, array $requests): array
    {
        return $this->json('POST', '/v1/messages/batches', $apiKey, ['requests' => $requests]);
    }

    public function getBatch(string $apiKey, string $batchId): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/', $batchId)) {
            throw new \RuntimeException('Identificador de lote inválido.');
        }
        return $this->json('GET', '/v1/messages/batches/' . $batchId, $apiKey, null);
    }

    public function cancelBatch(string $apiKey, string $batchId): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/', $batchId)) {
            throw new \RuntimeException('Identificador de lote inválido.');
        }
        return $this->json('POST', '/v1/messages/batches/' . $batchId . '/cancel', $apiKey, null);
    }

    /** Resultados (JSONL). Só aceita URLs do próprio endpoint da API, para nunca enviar a chave para outro lado. */
    public function batchResults(string $apiKey, string $resultsUrl): string
    {
        if (strncmp($resultsUrl, $this->baseUrl . '/', strlen($this->baseUrl) + 1) !== 0) {
            throw new \RuntimeException('URL de resultados fora da API Anthropic: recusado.');
        }
        [$status, $body] = $this->request('GET', substr($resultsUrl, strlen($this->baseUrl)), $apiKey, null, $this->timeout);
        if ($status !== 200) {
            throw new \RuntimeException("API Anthropic (resultados do lote): HTTP {$status}");
        }
        return $body;
    }

    private function json(string $method, string $path, string $apiKey, ?array $payload): array
    {
        [$status, $body] = $this->request($method, $path, $apiKey, $payload, 120);
        $data = json_decode($body, true);
        if ($status === 200 && is_array($data)) {
            return $data;
        }
        $err = is_array($data) ? ($data['error']['message'] ?? '') : substr($body, 0, 300);
        if ($status === 401 || $status === 403) {
            throw new UserError('A chave da API Anthropic foi recusada. Verifique a chave nas definições da conta.');
        }
        if ($status === 400 || $status === 413) {
            throw new UserError('Pedido recusado pela API: ' . $err);
        }
        throw new \RuntimeException("API Anthropic {$path}: HTTP {$status} {$err}");
    }

    /** @return array{0:int,1:string} */
    private function request(string $method, string $path, string $apiKey, ?array $payload, int $timeout, ?callable $tick = null): array
    {
        $ch = curl_init($this->baseUrl . $path);
        $headers = [
            'x-api-key: ' . $apiKey,
            'anthropic-version: ' . $this->version,
            'content-type: application/json',
        ];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);
        if ($tick !== null) {
            curl_setopt($ch, CURLOPT_NOPROGRESS, false);
            curl_setopt($ch, CURLOPT_XFERINFOFUNCTION, static function () use ($tick) {
                $tick();
                return 0;
            });
        }
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException('Sem ligação à API Anthropic: ' . $err);
        }
        return [$status, (string) $body];
    }
}
