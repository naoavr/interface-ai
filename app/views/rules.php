<?php
/** IDDMask v1.3.0 — regras de mascaramento do utilizador */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs">Só se aplicam aos seus projetos</div><h1>Regras de mascaramento</h1></div>
  </div>

  <div class="grid2">
    <section class="card">
      <div class="card-h"><h2>Nova regra</h2></div>
      <form class="card-b" method="post" action="/rules">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <div class="field">
          <label for="rule_type">Tipo</label>
          <select id="rule_type" name="rule_type">
            <option value="always">Mascarar sempre</option>
            <option value="never">Nunca mascarar</option>
          </select>
        </div>
        <div class="field"><label for="term">Termo</label><input type="text" id="term" name="term" required placeholder="Ex.: Projeto Atlântida, Autoridade Tributária"></div>
        <div class="field">
          <label for="entity_type">Mascarar como</label>
          <select id="entity_type" name="entity_type">
            <?php foreach (V::TYPES as $k => $lbl): ?><option value="<?= $k ?>" <?= $k === 'TERMO' ? 'selected' : '' ?>><?= V::e($lbl) ?></option><?php endforeach; ?>
          </select>
          <span class="hint">Só conta para «Mascarar sempre».</span>
        </div>
        <div class="field">
          <label for="project_id">Aplica-se a</label>
          <select id="project_id" name="project_id">
            <option value="0">Todos os meus projetos</option>
            <?php foreach ($projectNames as $id => $n): ?><option value="<?= (int) $id ?>"><?= V::e($n) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="actions"><button class="btn primary" type="submit">Guardar regra</button></div>
        <p class="muted small mt12">Os termos ficam cifrados. Aplicam-se aos documentos processados a partir de agora e às perguntas.</p>
      </form>
    </section>

    <section class="card tbl-wrap">
      <div class="card-h"><h2>As suas regras</h2></div>
      <?php if (!$rules): ?><div class="empty">Ainda sem regras.</div><?php else: ?>
      <table class="tbl">
        <thead><tr><th>Termo</th><th>Regra</th><th>Projeto</th><th class="act"></th></tr></thead>
        <tbody>
        <?php foreach ($rules as $r): ?>
          <tr>
            <td class="name"><?= V::e($r['term']) ?></td>
            <td><?= $r['rule_type'] === 'always' ? '<span class="pill ok">sempre · ' . V::e(V::TYPES[$r['entity_type']] ?? 'Termo') . '</span>' : '<span class="pill grey">nunca</span>' ?></td>
            <td><?= (int) $r['project_id'] ? V::e($projectNames[$r['project_id']] ?? '—') : 'Todos' ?></td>
            <td class="act"><form class="inline" method="post" action="/rules/<?= (int) $r['id'] ?>/delete"><input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="btn sm danger" type="submit">Apagar</button></form></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </section>
  </div>
</main>
