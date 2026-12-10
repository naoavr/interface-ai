<?php
/** IDDMask v2.2.0 — regras de mascaramento: formulário numa linha e lista na largura toda */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<main class="main">
  <div class="page-head">
    <div>
      <h1>Regras de mascaramento</h1>
      <p class="lead">Termos a mascarar sempre ou a nunca mascarar. As regras gerais aplicam-se aos seus projetos; as de um projeto aplicam-se a todos os membros desse projeto.</p>
    </div>
  </div>

  <section class="card">
    <div class="card-h"><h2>Nova regra</h2></div>
    <form class="formbar" method="post" action="/rules">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
      <div class="field"><label for="term">Termo</label><input type="text" id="term" name="term" required placeholder="Ex.: Projeto Atlântida"></div>
      <div class="field">
        <label for="rule_type">Regra</label>
        <select id="rule_type" name="rule_type">
          <option value="always">Mascarar sempre</option>
          <option value="never">Nunca mascarar</option>
        </select>
      </div>
      <div class="field">
        <label for="entity_type">Mascarar como</label>
        <select id="entity_type" name="entity_type">
          <?php foreach (V::TYPES as $k => $lbl): ?><option value="<?= $k ?>" <?= $k === 'TERMO' ? 'selected' : '' ?>><?= V::e($lbl) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="project_id">Aplica-se a</label>
        <select id="project_id" name="project_id">
          <option value="0">Todos os meus projetos</option>
          <?php foreach ($editableNames as $id => $n): ?><option value="<?= (int) $id ?>"><?= V::e($n) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="actions"><button class="btn primary" type="submit">Guardar regra</button></div>
    </form>
    <p class="muted small formbar-note">«Mascarar como» só conta para «Mascarar sempre». Os termos ficam cifrados e aplicam-se aos documentos processados a partir de agora e às perguntas.</p>
  </section>

  <section class="card list-card">
    <div class="card-h"><h2>Regras</h2><span class="muted small"><?= V::num(count($rules)) ?> regra(s)</span></div>
    <div class="tbl-wrap">
    <?php if (!$rules): ?><div class="empty">Ainda sem regras.</div><?php else: ?>
      <table class="tbl">
        <thead><tr><th>Termo</th><th>Regra</th><th>Aplica-se a</th><th>Criada</th><th class="act">Ações</th></tr></thead>
        <tbody>
        <?php foreach ($rules as $r): ?>
          <tr>
            <td class="name"><?= V::e($r['term']) ?></td>
            <td><?= $r['rule_type'] === 'always' ? '<span class="pill ok">sempre · ' . V::e(V::TYPES[$r['entity_type']] ?? 'Termo') . '</span>' : '<span class="pill grey">nunca</span>' ?></td>
            <td><?= (int) $r['project_id'] ? 'Projeto ' . V::e($projectNames[$r['project_id']] ?? '—') : 'Todos os meus projetos' ?></td>
            <td><?= V::date($r['created_at']) ?></td>
            <td class="act"><?php if (!(int) $r['project_id'] || isset($editableNames[$r['project_id']])): ?><form class="inline" method="post" action="/rules/<?= (int) $r['id'] ?>/delete"><input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="btn sm danger" type="submit">Apagar</button></form><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    </div>
  </section>
</main>
