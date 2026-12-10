<?php
/**
 * IDDMask v1.6.0 — rotação da chave-mestra
 *
 * Recifra, numa só transação, tudo o que está cifrado diretamente com a
 * chave-mestra:
 *   projects.key_enc          (AD pkey|<user_id>)
 *   users.anthropic_key_enc   (AD akey|<user_id>)
 *   user_keys.key_enc         (AD akey|<fornecedor>|<user_id>, v2.3.0)
 *   users.totp_secret_enc     (AD totp|<user_id>)
 *   mask_rules.term_enc/hash  (chave derivada por utilizador)
 * Os documentos, entidades, ficheiros e blocos estão cifrados com as chaves de
 * projeto, que não mudam: não há nada a recifrar no disco.
 *
 * Uso normal: /opt/iddmask/rotate-key.sh (corre como root, acrescenta a chave nova
 * ao app.ini, para os serviços, chama isto e muda current_version).
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class KeyRotation
{
    public function __construct(private App $app)
    {
    }

    /**
     * Recifra tudo para a versão $to (tem de existir no app.ini).
     * @return array{projects:int, api_keys:int, totp:int, rules:int}
     */
    public function rotate(int $to): array
    {
        $old = $this->app->crypto;
        $new = $old->withCurrentVersion($to);
        $n = ['projects' => 0, 'api_keys' => 0, 'totp' => 0, 'rules' => 0];
        $this->app->db->tx(function (Db $db) use ($old, $new, $to, &$n) {
            foreach ($db->all('SELECT id, user_id, key_enc FROM projects FOR UPDATE') as $p) {
                if (Crypto::blobVersion($p['key_enc']) === $to) {
                    continue;
                }
                $ad = 'pkey|' . (int) $p['user_id'];
                $db->run('UPDATE projects SET key_enc = ?, key_version = ? WHERE id = ?',
                    [$new->wrap($old->unwrap($p['key_enc'], $ad), $ad), $to, (int) $p['id']]);
                $n['projects']++;
            }
            foreach ($db->all('SELECT id, anthropic_key_enc, totp_secret_enc FROM users FOR UPDATE') as $u) {
                $uid = (int) $u['id'];
                if ($u['anthropic_key_enc'] !== null && Crypto::blobVersion($u['anthropic_key_enc']) !== $to) {
                    $db->run('UPDATE users SET anthropic_key_enc = ? WHERE id = ?',
                        [$new->wrap($old->unwrap($u['anthropic_key_enc'], "akey|{$uid}"), "akey|{$uid}"), $uid]);
                    $n['api_keys']++;
                }
                if ($u['totp_secret_enc'] !== null && Crypto::blobVersion($u['totp_secret_enc']) !== $to) {
                    $db->run('UPDATE users SET totp_secret_enc = ? WHERE id = ?',
                        [$new->wrap($old->unwrap($u['totp_secret_enc'], "totp|{$uid}"), "totp|{$uid}"), $uid]);
                    $n['totp']++;
                }
            }
            foreach ($db->all('SELECT user_id, provider, key_enc FROM user_keys FOR UPDATE') as $k) {
                if (Crypto::blobVersion($k['key_enc']) === $to) {
                    continue;
                }
                $ad = "akey|{$k['provider']}|{$k['user_id']}";
                $db->run('UPDATE user_keys SET key_enc = ? WHERE user_id = ? AND provider = ?',
                    [$new->wrap($old->unwrap($k['key_enc'], $ad), $ad), (int) $k['user_id'], $k['provider']]);
                $n['api_keys']++;
            }
            // regras: sem byte de versão, recifram-se sempre (openRuleTerm tenta todas as versões)
            foreach ($db->all('SELECT id, user_id, term_enc FROM mask_rules FOR UPDATE') as $r) {
                $uid = (int) $r['user_id'];
                $term = $old->openRuleTerm($r['term_enc'], $uid);
                $db->run('UPDATE mask_rules SET term_enc = ?, term_hash = ? WHERE id = ?',
                    [$new->sealRuleTerm($term, $uid), $new->ruleHash($term, $uid), (int) $r['id']]);
                $n['rules']++;
            }
        });
        $this->app->audit(null, null, 'master_key_rotated', ['to' => $to] + $n);
        return $n;
    }

    /**
     * Verifica que tudo decifra e conta os blobs por versão.
     * @return array{versions: array<string, array<int,int>>, errors: string[]}  (versão 0 = regra noutra versão)
     */
    public function check(): array
    {
        $c = $this->app->crypto;
        $db = $this->app->db;
        $versions = ['projetos' => [], 'chaves API' => [], '2FA' => []];
        $errors = [];
        $count = static function (array &$bucket, string $blob): void {
            $v = Crypto::blobVersion($blob);
            $bucket[$v] = ($bucket[$v] ?? 0) + 1;
        };
        foreach ($db->all('SELECT id, user_id, key_enc FROM projects') as $p) {
            $count($versions['projetos'], $p['key_enc']);
            try {
                $c->unwrap($p['key_enc'], 'pkey|' . (int) $p['user_id']);
            } catch (\Throwable $e) {
                $errors[] = "projeto {$p['id']}: {$e->getMessage()}";
            }
        }
        foreach ($db->all('SELECT id, anthropic_key_enc, totp_secret_enc FROM users') as $u) {
            foreach (['anthropic_key_enc' => ['chaves API', 'akey'], 'totp_secret_enc' => ['2FA', 'totp']] as $col => [$label, $prefix]) {
                if ($u[$col] === null) {
                    continue;
                }
                $count($versions[$label], $u[$col]);
                try {
                    $c->unwrap($u[$col], "{$prefix}|{$u['id']}");
                } catch (\Throwable $e) {
                    $errors[] = "utilizador {$u['id']} ({$label}): {$e->getMessage()}";
                }
            }
        }
        foreach ($db->all('SELECT user_id, provider, key_enc FROM user_keys') as $k) {
            $count($versions['chaves API'], $k['key_enc']);
            try {
                $c->unwrap($k['key_enc'], "akey|{$k['provider']}|{$k['user_id']}");
            } catch (\Throwable $e) {
                $errors[] = "utilizador {$k['user_id']} (chave {$k['provider']}): {$e->getMessage()}";
            }
        }
        $versions['regras'] = [];
        foreach ($db->all('SELECT id, user_id, term_enc, term_hash FROM mask_rules') as $r) {
            try {
                $term = $c->openRuleTerm($r['term_enc'], (int) $r['user_id']);
                // a impressão digital só bate certo se a regra já estiver na versão atual
                $v = hash_equals($c->ruleHash($term, (int) $r['user_id']), $r['term_hash']) ? $c->currentVersion() : 0;
                $versions['regras'][$v] = ($versions['regras'][$v] ?? 0) + 1;
            } catch (\Throwable $e) {
                $errors[] = "regra {$r['id']}: {$e->getMessage()}";
            }
        }
        return ['versions' => $versions, 'errors' => $errors];
    }
}
