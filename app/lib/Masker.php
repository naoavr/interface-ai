<?php
/**
 * IDDMask v1.2.0 — mascaramento e reidentificação de um projeto
 *
 * O mesmo valor (normalizado) recebe sempre o mesmo marcador dentro do
 * projeto: HMAC(tipo|valor) com a chave do projeto -> entities.value_hash.
 * Isto mantém os prefixos estáveis (prompt caching) e deixa a IA perceber
 * que [PESSOA_1] é a mesma pessoa em todos os documentos.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Masker
{
    private Workspace $ws;
    private Db $db;
    private array $project;
    private int $projectId;
    private ProjectKey $key;

    /** @var array<string, array{0:int,1:string}> hash -> [id, token] */
    private array $byHash = [];
    /** @var array<string, string>|null token -> valor real */
    private ?array $byToken = null;
    /** @var array<int, array{0:string,1:int,2:string}>|null variantes conhecidas [texto, id, token] */
    private ?array $variants = null;

    public function __construct(Workspace $ws, array $project, ProjectKey $key)
    {
        $this->ws = $ws;
        $this->db = $ws->app()->db;
        $this->project = $project;
        $this->projectId = (int) $project['id'];
        $this->key = $key;
    }

    public function activeTypes(): ?array
    {
        $t = $this->project['mask_types'] ? json_decode((string) $this->project['mask_types'], true) : null;
        return is_array($t) && $t ? $t : null;
    }

    public function minScore(): float
    {
        return (float) $this->project['min_score'];
    }

    // ------------------------------------------------------------------
    // Marcadores
    // ------------------------------------------------------------------
    /** @return array{0:int,1:string} [entity_id, token] */
    public function tokenFor(string $type, string $normalized, string $exact, string $source = 'auto'): array
    {
        if (!in_array($type, Text::TYPES, true)) {
            $type = 'TERMO';
        }
        if ($normalized === '') {
            $normalized = Text::normalizeTerm($exact);
        }
        $hash = $this->key->hmac($type . '|' . $normalized);
        if (!isset($this->byHash[$hash])) {
            $row = $this->db->one('SELECT id, token FROM entities WHERE project_id = ? AND value_hash = ?', [$this->projectId, $hash]);
            if (!$row) {
                $row = $this->db->tx(function (Db $db) use ($type, $hash, $exact, $source) {
                    // bloqueia o projeto para numerar sem colisões entre processos
                    $db->one('SELECT id FROM projects WHERE id = ? FOR UPDATE', [$this->projectId]);
                    $again = $db->one('SELECT id, token FROM entities WHERE project_id = ? AND value_hash = ?', [$this->projectId, $hash]);
                    if ($again) {
                        return $again;
                    }
                    $seq = (int) $db->value(
                        'SELECT COALESCE(MAX(seq), 0) + 1 FROM entities WHERE project_id = ? AND type = ?',
                        [$this->projectId, $type]
                    );
                    $token = "[{$type}_{$seq}]";
                    $id = $db->insert(
                        'INSERT INTO entities (project_id, type, seq, token, value_hash, value_enc, source) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [$this->projectId, $type, $seq, $token, $hash,
                         $this->key->seal($exact, "ent|{$this->projectId}"),
                         in_array($source, ['auto', 'manual', 'always'], true) ? $source : 'auto']
                    );
                    return ['id' => $id, 'token' => $token];
                });
                if ($this->byToken !== null) {
                    $this->byToken[$row['token']] = $exact;
                }
            }
            $this->byHash[$hash] = [(int) $row['id'], (string) $row['token']];
        }
        [$id, $token] = $this->byHash[$hash];
        $this->addVariant($id, $token, $exact);
        return [$id, $token];
    }

    /** @var array<string, bool> */
    private array $seenVariants = [];

    private function addVariant(int $entityId, string $token, string $exact): void
    {
        $vh = $this->key->hmac('v|' . $exact);
        if (isset($this->seenVariants[$vh])) {
            return;
        }
        $this->seenVariants[$vh] = true;
        $st = $this->db->run(
            'INSERT IGNORE INTO entity_variants (entity_id, variant_hash, variant_enc) VALUES (?, ?, ?)',
            [$entityId, $vh, $this->key->seal($exact, "var|{$entityId}")]
        );
        if ($st->rowCount() > 0 && $this->variants !== null) {
            $this->variants[] = [$exact, $entityId, $token];
        }
    }

    // ------------------------------------------------------------------
    // Mascarar
    // ------------------------------------------------------------------
    /**
     * Substitui as entidades indicadas (offsets em caracteres) pelos marcadores.
     * @param array<int, array{start:int,end:int,text:string,type:string,normalized?:string,source?:string}> $entities
     * @return array{0:string, 1:array<int,int>} [texto mascarado, contagem por entity_id]
     */
    public function maskWith(string $text, array $entities): array
    {
        $entities = self::dropOverlaps($entities);
        usort($entities, static fn($a, $b) => $a['start'] <=> $b['start']);
        $out = '';
        $pos = 0;
        $counts = [];
        foreach ($entities as $e) {
            $s = (int) $e['start'];
            $len = (int) $e['end'] - $s;
            if ($s < $pos || $len <= 0) {
                continue;
            }
            $exact = mb_substr($text, $s, $len);
            [$id, $token] = $this->tokenFor((string) $e['type'], (string) ($e['normalized'] ?? ''), $exact, (string) ($e['source'] ?? 'auto'));
            $out .= mb_substr($text, $pos, $s - $pos) . $token;
            $pos = $s + $len;
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }
        $out .= mb_substr($text, $pos);
        return [$out, $counts];
    }

    /** Mais longas primeiro; descarta as que se sobrepõem a uma já escolhida. */
    public static function dropOverlaps(array $entities): array
    {
        usort($entities, static function ($a, $b) {
            $pa = (int) ($a['priority'] ?? 0);
            $pb = (int) ($b['priority'] ?? 0);
            if ($pa !== $pb) {
                return $pb <=> $pa;
            }
            return ($b['end'] - $b['start']) <=> ($a['end'] - $a['start']) ?: $a['start'] <=> $b['start'];
        });
        $taken = [];
        $keep = [];
        foreach ($entities as $e) {
            foreach ($taken as [$ts, $te]) {
                if ($e['start'] < $te && $ts < $e['end']) {
                    continue 2;
                }
            }
            $taken[] = [$e['start'], $e['end']];
            $keep[] = $e;
        }
        return $keep;
    }

    /**
     * Mascara texto livre (perguntas do utilizador): valores já conhecidos no
     * projeto + deteção automática + regras.
     */
    public function maskText(string $text): string
    {
        if (trim($text) === '') {
            return $text;
        }
        $rules = $this->ws->rulesFor($this->projectId);
        $detected = $this->ws->app()->nlp()->detect([$text], $this->activeTypes(), $rules['always'], $rules['never'], $this->minScore())[0] ?? [];
        $cands = [];
        foreach ($detected as $e) {
            $e['priority'] = 1;
            $cands[] = $e;
        }
        foreach ($this->knownVariants() as [$variant, $id, $token]) {
            foreach (Text::findAll($text, $variant) as [$s, $e]) {
                $cands[] = ['start' => $s, 'end' => $e, 'type' => self::typeOf($token), 'known' => $token, 'priority' => 2];
            }
        }
        $cands = self::dropOverlaps($cands);
        usort($cands, static fn($a, $b) => $a['start'] <=> $b['start']);
        $out = '';
        $pos = 0;
        foreach ($cands as $c) {
            $exact = mb_substr($text, $c['start'], $c['end'] - $c['start']);
            $token = $c['known'] ?? $this->tokenFor($c['type'], (string) ($c['normalized'] ?? ''), $exact, (string) ($c['source'] ?? 'auto'))[1];
            $out .= mb_substr($text, $pos, $c['start'] - $pos) . $token;
            $pos = $c['end'];
        }
        return $out . mb_substr($text, $pos);
    }

    private static function typeOf(string $token): string
    {
        return preg_match(Text::TOKEN_RE, $token, $m) ? $m[1] : 'TERMO';
    }

    /** @return array<int, array{0:string,1:int,2:string}> */
    private function knownVariants(): array
    {
        if ($this->variants === null) {
            $this->variants = [];
            foreach ($this->db->all(
                'SELECT v.entity_id, v.variant_enc, e.token FROM entity_variants v
                 JOIN entities e ON e.id = v.entity_id WHERE e.project_id = ?',
                [$this->projectId]
            ) as $r) {
                $this->variants[] = [$this->key->open($r['variant_enc'], "var|{$r['entity_id']}"), (int) $r['entity_id'], $r['token']];
            }
            // variantes mais longas primeiro ("Carlos Manuel Ribeiro" antes de "Ribeiro")
            usort($this->variants, static fn($a, $b) => mb_strlen($b[0]) <=> mb_strlen($a[0]));
        }
        return $this->variants;
    }

    // ------------------------------------------------------------------
    // Reidentificar
    // ------------------------------------------------------------------
    public function unmask(string $text, bool $docNames = true): string
    {
        if ($this->byToken === null) {
            $this->byToken = [];
            foreach ($this->db->all('SELECT token, value_enc FROM entities WHERE project_id = ?', [$this->projectId]) as $r) {
                $this->byToken[$r['token']] = $this->key->open($r['value_enc'], "ent|{$this->projectId}");
            }
        }
        $text = (string) preg_replace_callback(Text::TOKEN_RE, fn($m) => $this->byToken[$m[0]] ?? $m[0], $text);
        if ($docNames && preg_match_all(Text::DOC_RE, $text, $mm)) {
            $ids = array_values(array_unique(array_map('intval', $mm[1])));
            $names = [];
            foreach ($this->db->all(
                'SELECT id, original_name FROM documents WHERE project_id = ? AND id IN (' . Db::in($ids) . ')',
                array_merge([$this->projectId], $ids)
            ) as $r) {
                $names[(int) $r['id']] = $r['original_name'];
            }
            $text = (string) preg_replace_callback(Text::DOC_RE, static fn($m) => $names[(int) $m[1]] ?? $m[0], $text);
        }
        return $text;
    }
}
