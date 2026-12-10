<?php
/** IDDMask v2.2.0 — equipas de que sou dono ou membro */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
use IDDMask\Workspace as W;
?>
<main class="main">
  <div class="page-head">
    <div>
      <h1>Equipas</h1>
      <p class="lead">Uma equipa junta pessoas e projetos. Cada membro tem um papel (leitor, editor ou gestor) que vale em todos os projetos da equipa.</p>
    </div>
  </div>

  <section class="card">
    <div class="card-h"><h2>Nova equipa</h2></div>
    <form class="formbar c1" method="post" action="/teams">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
      <div class="field"><label for="tname">Nome</label><input type="text" id="tname" name="name" maxlength="190" required placeholder="Ex.: Departamento jurídico"></div>
      <div class="actions"><button class="btn primary" type="submit">Criar equipa</button></div>
    </form>
  </section>

  <section class="card list-card">
    <div class="tbl-wrap">
    <?php if (!$teams): ?>
      <div class="empty">Ainda não pertence a nenhuma equipa.</div>
    <?php else: ?>
      <table class="tbl">
        <thead><tr><th>Equipa</th><th>Dono</th><th>O seu papel</th><th class="num">Membros</th><th class="num">Projetos</th><th>Criada</th></tr></thead>
        <tbody>
        <?php foreach ($teams as $t): ?>
          <tr>
            <td class="name"><a href="/t/<?= (int) $t['id'] ?>"><?= V::e($t['name']) ?></a></td>
            <td><?= V::e($t['owner_name']) ?></td>
            <td><span class="role <?= V::e($t['role']) ?>"><?= V::e(W::ROLE_LABELS[$t['role']]) ?></span></td>
            <td class="num"><?= V::num($t['members']) ?></td>
            <td class="num"><?= V::num($t['projects']) ?></td>
            <td><?= V::date($t['created_at']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    </div>
  </section>
</main>
