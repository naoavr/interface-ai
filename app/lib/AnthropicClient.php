<?php
/**
 * IDDMask v1.2.0 — cliente mínimo da API Anthropic (Messages)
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
