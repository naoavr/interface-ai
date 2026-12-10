<?php
/** IDDMask v1.8.0 — lista de projetos do utilizador */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<main class="main">
  <div class="page-head">
    <div>
      <h1>Projetos</h1>
      <p class="lead">Cada projeto junta documentos, pastas e conversas. Os documentos são mascarados no servidor antes de qualquer pergunta à IA.</p>
    </div>
  </div>

  <div class="grid2 grid-wide">
    <section class="card">
      <div class="card-h"><h2>Os seus projetos</h2><span class="muted small"><?= V::num(count($projects)) ?> projeto(s)</span></div>
      <?php if (!$projects): ?>
        <div class="empty">Ainda não tem projetos. Crie o primeiro no painel ao lado.</div>
      <?php else: ?>
        <div class="projects">
          <?php foreach ($projects as $p): ?>
            <a class="proj" href="/p/<?= (int) $p['id'] ?>">
              <b><?= V::e($p['name']) ?></b>
              <span class="proj-d"><?= $p['description'] ? V::e($p['description']) : 'Criado em ' . V::date($p['created_at']) ?></span>
              <span class="proj-n"><b><?= V::num($p['documents']) ?></b>documentos</span>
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
