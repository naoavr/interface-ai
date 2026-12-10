<?php
/**
 * IDDMask v1.6.0 — cifra (libsodium)
 *
 * Hierarquia de chaves:
 *   chave-mestra (app.ini, fora da BD; versões master_key_1, master_key_2…)
 *     ├─ chave de cada projeto   (projects.key_enc,       AD = "pkey|<user_id>")
 *     │    ├─ subchave "enc"     cifra valores, variantes, staging e ficheiros
 *     │    └─ subchave "mac"     HMAC dos valores normalizados (mesmo valor -> mesmo marcador)
 *     ├─ chave API de cada utilizador (users.anthropic_key_enc, AD = "akey|<user_id>";
 *     │    v2.3.0: outros fornecedores em user_keys.key_enc, AD = "akey|<fornecedor>|<user_id>")
 *     └─ subchaves por utilizador para as regras de mascaramento (KDF com o user_id)
 *
 * O AD (dados associados) liga cada blob à sua linha: copiar um valor cifrado
 * para outra conta ou outro projeto faz a decifra falhar.
 *
 * Rotação (KeyRotation / rotate-key.sh): acrescenta-se master_key_N e recifram-se
 * só os blobs acima (chaves de projeto, chaves API, segredos 2FA e regras). Os dados
 * dos projetos não mudam, porque estão cifrados com as chaves de projeto.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Crypto
{
    private const NONCE = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    /** @var array<int, string> */
    private array $masterKeys = [];
    private int $currentVersion;

    public function __construct(Config $c)
    {
        foreach ($c->section('crypto') as $k => $v) {
            if (preg_match('/^master_key_(\d+)$/', $k, $m)) {
                $raw = base64_decode($v, true);
                if ($raw === false || strlen($raw) !== 32) {
                    throw new \RuntimeException("{$k} inválida: tem de ser 32 bytes em base64.");
                }
                $this->masterKeys[(int) $m[1]] = $raw;
            }
        }
        if (!$this->masterKeys) {
            throw new \RuntimeException('Nenhuma chave-mestra configurada ([crypto] master_key_1).');
        }
        $this->currentVersion = $c->int('crypto', 'current_version', max(array_keys($this->masterKeys)));
        if (!isset($this->masterKeys[$this->currentVersion])) {
            throw new \RuntimeException("current_version={$this->currentVersion} sem master_key correspondente.");
        }
    }

    public function currentVersion(): int
    {
        return $this->currentVersion;
    }

    /** @return int[] versões configuradas, por ordem */
    public function versions(): array
    {
        $v = array_keys($this->masterKeys);
        sort($v);
        return $v;
    }

    /** Cópia que cifra com outra versão da chave-mestra (lê todas). */
    public function withCurrentVersion(int $version): Crypto
    {
        if (!isset($this->masterKeys[$version])) {
            throw new \RuntimeException("master_key_{$version} não configurada.");
        }
        $c = clone $this;
        $c->currentVersion = $version;
        return $c;
    }

    /** Versão da chave-mestra de um blob criado por wrap(). */
    public static function blobVersion(string $blob): int
    {
        return ord($blob[0] ?? "\0");
    }

    // ------------------------------------------------------------------
    // AEAD genérico
    // ------------------------------------------------------------------
    public static function seal(string $key, string $plain, string $ad): string
    {
        $nonce = random_bytes(self::NONCE);
        return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $ad, $nonce, $key);
    }

    public static function open(string $key, string $blob, string $ad): string
    {
        if (strlen($blob) <= self::NONCE) {
            throw new \RuntimeException('Dados cifrados inválidos.');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($blob, self::NONCE), $ad, substr($blob, 0, self::NONCE), $key
        );
        if ($plain === false) {
            throw new \RuntimeException('Falha ao decifrar (chave errada ou dados adulterados).');
        }
        return $plain;
    }

    // ------------------------------------------------------------------
    // Blobs cifrados com a chave-mestra (1.º byte = versão da chave)
    // ------------------------------------------------------------------
    public function wrap(string $plain, string $ad): string
    {
        return chr($this->currentVersion) . self::seal($this->masterKeys[$this->currentVersion], $plain, $ad);
    }

    public function unwrap(string $blob, string $ad): string
    {
        $v = ord($blob[0] ?? "\0");
        if (!isset($this->masterKeys[$v])) {
            throw new \RuntimeException("Chave-mestra versão {$v} não configurada.");
        }
        return self::open($this->masterKeys[$v], substr($blob, 1), $ad);
    }

    // ------------------------------------------------------------------
    // Chaves de projeto
    // ------------------------------------------------------------------
    public function newProjectKey(int $userId): array
    {
        $key = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        return [$key, $this->wrap($key, "pkey|{$userId}")];
    }

    public function openProjectKey(string $keyEnc, int $userId): ProjectKey
    {
        return new ProjectKey($this->unwrap($keyEnc, "pkey|{$userId}"));
    }

    // ------------------------------------------------------------------
    // Chave API do utilizador
    // ------------------------------------------------------------------
    public function sealApiKey(string $apiKey, int $userId): string
    {
        return $this->wrap($apiKey, "akey|{$userId}");
    }

    public function openApiKey(string $blob, int $userId): string
    {
        return $this->unwrap($blob, "akey|{$userId}");
    }

    /** v2.3.0: chave própria de outro fornecedor (user_keys). */
    public function sealProviderKey(string $apiKey, string $provider, int $userId): string
    {
        return $this->wrap($apiKey, "akey|{$provider}|{$userId}");
    }

    public function openProviderKey(string $blob, string $provider, int $userId): string
    {
        return $this->unwrap($blob, "akey|{$provider}|{$userId}");
    }

    // ------------------------------------------------------------------
    // Regras do utilizador (termos sempre/nunca)
    // ------------------------------------------------------------------
    private function userRuleKey(int $userId, ?int $version = null): string
    {
        return sodium_crypto_kdf_derive_from_key(32, $userId, 'IDDMrule', $this->masterKeys[$version ?? $this->currentVersion]);
    }

    public function sealRuleTerm(string $term, int $userId): string
    {
        return self::seal($this->userRuleKey($userId), $term, "rule|{$userId}");
    }

    public function openRuleTerm(string $blob, int $userId): string
    {
        // os termos não guardam a versão: tenta a atual e depois as outras (ex.: rotação interrompida)
        $order = array_unique(array_merge([$this->currentVersion], array_reverse($this->versions())));
        foreach ($order as $v) {
            try {
                return self::open($this->userRuleKey($userId, $v), $blob, "rule|{$userId}");
            } catch (\RuntimeException) {
            }
        }
        throw new \RuntimeException('Falha ao decifrar a regra (chave errada ou dados adulterados).');
    }

    public function ruleHash(string $term, int $userId): string
    {
        return hash_hmac('sha256', Text::normalizeTerm($term), $this->userRuleKey($userId), true);
    }
}
