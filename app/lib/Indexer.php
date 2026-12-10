<?php
/**
 * IDDMask v1.2.0 — processamento de documentos
 *
 *   process():  ficheiro cifrado -> /extract -> /detect -> staging cifrado
 *               -> (revisão, se o projeto a exigir) -> finalize()
 *   finalize(): aplica as decisões da revisão -> mascara -> document_pages
 *               -> /chunk -> /embed -> chunks (VECTOR)
 *
 * Nada de texto real fica na BD: só no staging (cifrado, apagado no fim).
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Indexer
{
    private Workspace $ws;
    private App $app;
    private Db $db;

    private const DETECT_BATCH_CHARS = 400000;
    private const EMBED_BATCH = 32;

    public function __construct(Workspace $ws)
    {
        $this->ws = $ws;
        $this->app = $ws->app();
        $this->db = $this->app->db;
    }

    private function status(int $docId, string $status, ?string $error = null): void
    {
        $this->db->run('UPDATE documents SET status = ?, error_msg = ? WHERE id = ?', [$status, $error, $docId]);
    }

    // ------------------------------------------------------------------
    // Staging cifrado
    // ------------------------------------------------------------------
    public function loadStaging(array $doc): array
    {
        $blob = $this->db->value('SELECT data_enc FROM document_staging WHERE document_id = ?', [$doc['id']]);
        if ($blob === null) {
            throw new UserError('Não há dados de revisão para este documento.');
        }
        $json = $this->ws->projectKey((int) $doc['project_id'])->open((string) $blob, "stg|{$doc['id']}");
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function saveStaging(array $doc, array $data): void
    {
        $blob = $this->ws->projectKey((int) $doc['project_id'])
            ->seal(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "stg|{$doc['id']}");
        $this->db->run(
            'INSERT INTO document_staging (document_id, data_enc) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE data_enc = VALUES(data_enc), created_at = UTC_TIMESTAMP()',
            [$doc['id'], $blob]
        );
    }

    public function saveDecisions(array $doc, array $exclude, array $add, bool $saveRules): void
    {
        $data = $this->loadStaging($doc);
        $data['exclude'] = array_values(array_map('intval', $exclude));
        $data['add'] = [];
        foreach ($add as $a) {
            $term = trim((string) ($a['term'] ?? ''));
            if (mb_strlen($term) >= 2) {
                $type = in_array($a['type'] ?? '', Text::TYPES, true) ? $a['type'] : 'TERMO';
                $data['add'][] = ['term' => $term, 'type' => $type];
            }
        }
        $data['save_rules'] = $saveRules;
        $data['decided'] = true;
        $this->saveStaging($doc, $data);
    }

    // ------------------------------------------------------------------
    // Extração e deteção
    // ------------------------------------------------------------------
    public function process(int $documentId, bool $skipReview = false): void
    {
        $doc = $this->ws->document($documentId);
        $projectId = (int) $doc['project_id'];
        $project = $this->ws->project($projectId);
        $this->status($documentId, 'extracting');

        $tmp = Storage::tempFile();
        try {
            $this->ws->projectKey($projectId)->decryptFile(
                $this->app->storageDir . '/' . $doc['storage_path'], $tmp, "file|{$documentId}"
            );
            $ex = $this->app->nlp()->extract($tmp, $doc['original_name']);
        } finally {
            @unlink($tmp);
        }

        $this->db->run(
            'UPDATE documents SET page_count = ?, chars = ?, ocr_used = ?, mime = ? WHERE id = ?',
            [(int) $ex['page_count'], (int) $ex['chars'], $ex['ocr_used'] ? 1 : 0, (string) $ex['mime'], $documentId]
        );
        $pages = array_map(static fn($p) => ['page' => (int) $p['page'], 'text' => (string) $p['text'], 'ocr' => (bool) $p['ocr']], $ex['pages']);
        if (trim(implode('', array_column($pages, 'text'))) === '') {
            throw new UserError('Não foi possível extrair texto deste documento.');
        }

        $this->status($documentId, 'detecting');
        $masker = $this->ws->masker($projectId);
        $rules = $this->ws->rulesFor($projectId);
        $llm = (bool) (int) ($this->ws->project($projectId)['llm_check'] ?? 0);
        $entities = [];
        $n = 0;
        foreach ($this->batches($pages) as $batch) {
            $res = $this->app->nlp()->detect(
                array_column($batch, 'text'), $masker->activeTypes(), $rules['always'], $rules['never'], $masker->minScore(), $llm
            );
            foreach ($batch as $i => $p) {
                foreach ($res[$i] ?? [] as $e) {
                    $entities[] = [
                        'id' => ++$n, 'page' => $p['page'], 'start' => (int) $e['start'], 'end' => (int) $e['end'],
                        'text' => $e['text'], 'type' => $e['type'], 'score' => $e['score'],
                        'source' => $e['source'], 'normalized' => $e['normalized'],
                    ];
                }
            }
        }

        $this->saveStaging($doc, [
            'pages' => $pages, 'entities' => $entities,
            'exclude' => [], 'add' => [], 'save_rules' => false, 'decided' => false,
        ]);

        if ((int) $project['review_required'] && !$skipReview) {
            $this->status($documentId, 'review');
            return;
        }
        $this->finalize($documentId);
    }

    /** Agrupa páginas para não exceder o limite de caracteres por pedido de deteção. */
    private function batches(array $pages): array
    {
        $out = [];
        $cur = [];
        $size = 0;
        foreach ($pages as $p) {
            $len = mb_strlen($p['text']);
            if ($cur && $size + $len > self::DETECT_BATCH_CHARS) {
                $out[] = $cur;
                $cur = [];
                $size = 0;
            }
            $cur[] = $p;
            $size += $len;
        }
        if ($cur) {
            $out[] = $cur;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Mascaramento e indexação
    // ------------------------------------------------------------------
    public function finalize(int $documentId): void
    {
        $doc = $this->ws->document($documentId);
        $projectId = (int) $doc['project_id'];
        $project = $this->ws->project($projectId);
        $data = $this->loadStaging($doc);
        $this->status($documentId, 'masking');

        $exclude = array_flip($data['exclude'] ?? []);
        $byPage = [];
        $excludedTexts = [];
        foreach ($data['entities'] as $e) {
            if (isset($exclude[$e['id']])) {
                $excludedTexts[$e['text']] = true;
                continue;
            }
            $e['priority'] = $e['source'] === 'always' ? 4 : 1;
            $byPage[$e['page']][] = $e;
        }
        foreach ($data['add'] ?? [] as $a) {
            foreach ($data['pages'] as $p) {
                foreach (Text::findAll($p['text'], $a['term']) as [$s, $en, $match]) {
                    $byPage[$p['page']][] = [
                        'start' => $s, 'end' => $en, 'text' => $match, 'type' => $a['type'],
                        'normalized' => Text::normalizeTerm($a['term']), 'source' => 'manual', 'priority' => 5,
                    ];
                }
            }
        }

        if (!empty($data['save_rules'])) {
            foreach (array_keys($excludedTexts) as $t) {
                $this->ws->addRule('never', (string) $t, null, $projectId);
            }
            foreach ($data['add'] ?? [] as $a) {
                $this->ws->addRule('always', $a['term'], $a['type'], $projectId);
            }
        }

        $masker = $this->ws->masker($projectId);
        $masked = [];
        $counts = [];
        foreach ($data['pages'] as $p) {
            [$txt, $c] = $masker->maskWith($p['text'], $byPage[$p['page']] ?? []);
            $masked[] = ['page' => $p['page'], 'text' => $txt, 'ocr' => $p['ocr']];
            foreach ($c as $id => $k) {
                $counts[$id] = ($counts[$id] ?? 0) + $k;
            }
        }

        $this->status($documentId, 'embedding');
        $chunks = $this->app->nlp()->chunk(
            array_map(static fn($p) => ['page' => $p['page'], 'text' => $p['text']], $masked),
            (int) $project['chunk_words'], (int) $project['chunk_overlap']
        );
        $vectors = [];
        $model = null;
        foreach (array_chunk($chunks, self::EMBED_BATCH) as $group) {
            $r = $this->app->nlp()->embed(array_column($group, 'text'));
            $model = $r['model'];
            foreach ($r['embeddings'] as $v) {
                $vectors[] = $v;
            }
        }

        $this->db->tx(function (Db $db) use ($doc, $documentId, $projectId, $masked, $counts, $chunks, $vectors, $model) {
            $db->run('DELETE FROM document_pages WHERE document_id = ?', [$documentId]);
            $db->run('DELETE FROM document_entities WHERE document_id = ?', [$documentId]);
            $db->run('DELETE FROM chunks WHERE document_id = ?', [$documentId]);
            foreach ($masked as $p) {
                $db->run(
                    'INSERT INTO document_pages (document_id, page_no, ocr, text_masked) VALUES (?, ?, ?, ?)',
                    [$documentId, $p['page'], $p['ocr'] ? 1 : 0, $p['text']]
                );
            }
            foreach ($counts as $entityId => $n) {
                $db->run('INSERT INTO document_entities (document_id, entity_id, occurrences) VALUES (?, ?, ?)', [$documentId, $entityId, $n]);
            }
            foreach ($chunks as $i => $c) {
                $db->run(
                    'INSERT INTO chunks (project_id, folder_id, document_id, chunk_no, page_from, page_to, words, text_masked, embedding, emb_model)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, VEC_FromText(?), ?)',
                    [$projectId, (int) $doc['folder_id'], $documentId, (int) $c['chunk_no'], $c['page_from'], $c['page_to'],
                     min(65535, (int) $c['words']), $c['text'], json_encode($vectors[$i]), (string) $model]
                );
            }
            $db->run('DELETE FROM document_staging WHERE document_id = ?', [$documentId]);
            $db->run(
                "UPDATE documents SET status = 'ready', error_msg = NULL, emb_model = ?, processed_at = UTC_TIMESTAMP() WHERE id = ?",
                [$model, $documentId]
            );
        });
        $this->app->audit($this->ws->userId, $projectId, 'document_indexed', ['document_id' => $documentId, 'chunks' => count($chunks)]);
    }

    public function fail(int $documentId, \Throwable $e): void
    {
        $msg = $e instanceof UserError ? $e->getMessage() : 'Erro interno ao processar o documento.';
        $this->status($documentId, 'error', mb_substr($msg, 0, 1000));
    }
}
