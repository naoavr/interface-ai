<?php
/** IDDMask v2.2.0 — novo projeto (pessoal ou numa equipa onde é dono ou gestor) */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs"><a href="/">Projetos</a></div><h1>Novo projeto</h1></div>
  </div>

  <section class="card">
    <form class="card-b form-wide" method="post" action="/projects">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
      <div class="field">
        <label for="name">Nome</label>
        <input type="text" id="name" name="name" maxlength="190" required autofocus>
      </div>
      <div class="field">
        <label for="team_id">Onde</label>
        <select id="team_id" name="team_id">
          <option value="0">Pessoal (só eu, até partilhar)</option>
          <?php foreach ($teams as $t): ?><option value="<?= (int) $t['id'] ?>" <?= (int) $t['id'] === (int) $teamId ? 'selected' : '' ?>>Equipa <?= V::e($t['name']) ?></option><?php endforeach; ?>
        </select>
        <span class="hint"><?= $teams ? 'Num projeto da equipa, todos os membros têm acesso com o papel que têm na equipa.' : 'Projetos de equipa: crie uma equipa em Equipas, ou peça para ser gestor de uma.' ?></span>
      </div>
      <div class="field full">
        <label for="description">Descrição <span class="muted">(opcional)</span></label>
        <input type="text" id="description" name="description">
      </div>
      <div class="field full">
        <label for="instructions">Instruções para a IA <span class="muted">(opcional)</span></label>
        <textarea id="instructions" name="instructions" placeholder="Ex.: És um analista jurídico. Indica sempre a fonte."></textarea>
        <span class="hint">Ficam fixas no início de cada pedido e entram na cache da Anthropic. Não escreva aqui dados pessoais: este texto não é mascarado.</span>
      </div>
      <label class="check full"><input type="checkbox" name="review_required" value="1" checked> Rever as entidades detetadas antes de indexar cada documento</label>
      <div class="actions full form-end"><a class="btn" href="/">Cancelar</a><button class="btn primary" type="submit">Criar projeto</button></div>
    </form>
  </section>
</main>
