<?php
/** IDDMask v1.3.0 — lista de projetos do utilizador */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<main class="main">
  <div class="page-head">
    <div>
      <div class="crumbs">A sua área de trabalho</div>
      <h1>Projetos</h1>
    </div>
  </div>

  <div class="grid2 grid-wide">
    <section>
      <?php if (!$projects): ?>
        <div class="card empty">Ainda não tem projetos. Crie o primeiro ao lado.</div>
      <?php else: ?>
        <div class="projects">
          <?php foreach ($projects as $p): ?>
            <a class="card proj" href="/p/<?= (int) $p['id'] ?>">
              <b><?= V::e($p['name']) ?></b>
              <?php if ($p['description']): ?><span class="muted small"><?= V::e($p['description']) ?></span><?php endif; ?>
              <span class="muted small"><?= V::num($p['documents']) ?> documentos · criado em <?= V::date($p['created_at']) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="card">
      <div class="card-h"><h2>Novo projeto</h2></div>
      <form class="card-b" method="post" action="/projects">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <div class="field">
          <label for="name">Nome</label>
          <input type="text" id="name" name="name" maxlength="190" required>
        </div>
        <div class="field">
          <label for="description">Descrição <span class="muted">(opcional)</span></label>
          <input type="text" id="description" name="description">
        </div>
        <div class="field">
          <label for="instructions">Instruções para a IA <span class="muted">(opcional)</span></label>
          <textarea id="instructions" name="instructions" placeholder="Ex.: És um analista jurídico. Indica sempre a fonte."></textarea>
          <span class="hint">Ficam fixas no início de cada pedido e entram na cache da Anthropic. Não escreva aqui dados pessoais: este texto não é mascarado.</span>
        </div>
        <label class="check"><input type="checkbox" name="review_required" value="1" checked> Rever as entidades detetadas antes de indexar cada documento</label>
        <div class="actions form-end"><button class="btn primary" type="submit">Criar projeto</button></div>
      </form>
    </section>
  </div>
</main>
