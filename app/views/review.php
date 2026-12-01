<?php
/** IDDMask v1.3.0 — revisão das entidades antes de mascarar e indexar */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
$byPage = [];
foreach ($data['entities'] as $e) {
    $byPage[$e['page']][] = $e;
}
$excluded = array_flip($data['exclude'] ?? []);
$low = count(array_filter($data['entities'], static fn($e) => $e['score'] < 0.6));
$pid = (int) $project['id'];
?>
<form method="post" action="/d/<?= (int) $doc['id'] ?>/review" class="js-review">
<input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
<div class="bar">
  <div>
    <div class="crumbs small muted"><a href="/p/<?= $pid ?>"><?= V::e($project['name']) ?></a><?= $folder ? ' / ' . V::e($folder['path']) : '' ?></div>
    <h1><?= V::e($doc['original_name']) ?></h1>
    <div class="muted small"><?= count($data['pages']) ?> página(s) · <?= count($data['entities']) ?> entidades detetadas<?= $low ? " · {$low} com confiança baixa" : '' ?></div>
  </div>
  <div class="actions">
    <a class="btn" href="/p/<?= $pid ?>">Voltar</a>
    <button class="btn primary" type="submit">Confirmar e indexar</button>
  </div>
</div>

<div class="shell padded">
  <section class="card doc-card">
    <div class="legend">
      <span><i class="lg-on"></i>Será mascarado</span>
      <span><i class="lg-low"></i>Confiança baixa — confirme</span>
      <span><i class="lg-off"></i>Não será mascarado</span>
      <span>Clique num destaque para o ligar ou desligar.</span>
    </div>
    <div class="doc-text">
      <?php foreach ($data['pages'] as $p): ?>
        <div class="page-sep">Página <?= (int) $p['page'] ?><?= !empty($p['ocr']) ? ' · OCR' : '' ?></div>
        <div class="pg"><?= V::highlight($p['text'], $byPage[$p['page']] ?? [], $excluded) ?></div>
      <?php endforeach; ?>
    </div>
  </section>

  <aside class="card ent-card">
    <div class="card-h">
      <h2>Entidades detetadas</h2>
      <span class="actions"><button class="btn sm js-all" type="button" data-on="1">Todas</button><button class="btn sm js-all" type="button" data-on="0">Nenhuma</button></span>
    </div>
    <div class="ents">
      <?php if (!$data['entities']): ?><div class="empty">Nada detetado. Pode acrescentar termos abaixo.</div><?php endif; ?>
      <?php foreach ($data['entities'] as $e): ?>
        <label class="ent <?= $e['score'] < 0.6 ? 'low' : '' ?>" data-ent="<?= (int) $e['id'] ?>">
          <input type="checkbox" name="keep[]" value="<?= (int) $e['id'] ?>" <?= isset($excluded[$e['id']]) ? '' : 'checked' ?>>
          <span class="t"><b><?= V::e($e['text']) ?></b>
            <small><?= V::e(V::TYPES[$e['type']] ?? $e['type']) ?> · <?= V::e(V::SOURCES[$e['source']] ?? $e['source']) ?> · p. <?= (int) $e['page'] ?></small></span>
        </label>
      <?php endforeach; ?>
    </div>
    <div class="card-b ent-foot">
      <div class="label">Mascarar também</div>
      <div class="add-terms js-terms">
        <div class="row">
          <input type="text" name="add_term[]" placeholder="Texto a mascarar (ex.: nome de código)" aria-label="Termo a mascarar">
          <select name="add_type[]" aria-label="Tipo">
            <?php foreach (V::TYPES as $k => $lbl): ?><option value="<?= $k ?>" <?= $k === 'TERMO' ? 'selected' : '' ?>><?= V::e($lbl) ?></option><?php endforeach; ?>
          </select>
        </div>
      </div>
      <button class="btn sm js-addterm" type="button">+ Outro termo</button>
      <label class="check"><input type="checkbox" name="save_rules" value="1"> Guardar estas escolhas como regras do projeto</label>
      <p class="muted small">Os valores desmarcados não são mascarados e seguem para a IA tal como estão.</p>
    </div>
  </aside>
</div>
</form>
