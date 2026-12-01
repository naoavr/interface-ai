<?php
/**
 * IDDMask v1.2.0 — chave decifrada de um projeto (só em memória)
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class ProjectKey
{
    private string $enc;
    private string $mac;
    private string $file;

    public function __construct(string $key)
    {
        $this->enc = sodium_crypto_kdf_derive_from_key(32, 1, 'IDDMproj', $key);
        $this->mac = sodium_crypto_kdf_derive_from_key(32, 2, 'IDDMproj', $key);
        $this->file = sodium_crypto_kdf_derive_from_key(32, 3, 'IDDMproj', $key);
        sodium_memzero($key);
    }

    public function __destruct()
    {
        sodium_memzero($this->enc);
        sodium_memzero($this->mac);
        sodium_memzero($this->file);
    }

    public function seal(string $plain, string $ad): string
    {
        return Crypto::seal($this->enc, $plain, $ad);
    }

    public function open(string $blob, string $ad): string
    {
        return Crypto::open($this->enc, $blob, $ad);
    }

    public function hmac(string $data): string
    {
        return hash_hmac('sha256', $data, $this->mac, true);
    }

    /** Cifra um ficheiro em blocos de 1 MB (secretstream). */
    public function encryptFile(string $src, string $dst, string $ad): void
    {
        $in = fopen($src, 'rb');
        $tmp = $dst . '.part';
        $out = fopen($tmp, 'wb');
        if (!$in || !$out) {
            throw new \RuntimeException('Não foi possível abrir ficheiros para cifrar.');
        }
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->file);
        fwrite($out, $header);
        $first = true;
        while (true) {
            $chunk = fread($in, 1048576);
            $eof = feof($in);
            $tag = $eof ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                        : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $c = sodium_crypto_secretstream_xchacha20poly1305_push($state, (string) $chunk, $first ? $ad : '', $tag);
            fwrite($out, pack('N', strlen($c)) . $c);
            $first = false;
            if ($eof) {
                break;
            }
        }
        fclose($in);
        fclose($out);
        if (!rename($tmp, $dst)) {
            throw new \RuntimeException('Não foi possível gravar o ficheiro cifrado.');
        }
    }

    public function decryptFile(string $src, string $dst, string $ad): void
    {
        $in = fopen($src, 'rb');
        $out = fopen($dst, 'wb');
        if (!$in || !$out) {
            throw new \RuntimeException('Não foi possível abrir ficheiros para decifrar.');
        }
        $header = fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull((string) $header, $this->file);
        $first = true;
        $final = false;
        while (!$final) {
            $lenRaw = fread($in, 4);
            if ($lenRaw === false || strlen($lenRaw) !== 4) {
                break;
            }
            $len = unpack('N', $lenRaw)[1];
            $c = $len > 0 ? fread($in, $len) : '';
            $r = sodium_crypto_secretstream_xchacha20poly1305_pull($state, (string) $c, $first ? $ad : '');
            if ($r === false) {
                fclose($in);
                fclose($out);
                @unlink($dst);
                throw new \RuntimeException('Ficheiro cifrado corrompido ou chave errada.');
            }
            [$plain, $tag] = $r;
            fwrite($out, $plain);
            $first = false;
            $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
        }
        fclose($in);
        fclose($out);
        if (!$final) {
            @unlink($dst);
            throw new \RuntimeException('Ficheiro cifrado truncado.');
        }
    }
}
