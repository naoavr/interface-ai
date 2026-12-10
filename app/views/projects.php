<?php
/** IDDMask v2.2.0 — lista de projetos (próprios, das equipas e partilhados comigo), largura toda */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
use IDDMask\Workspace as W;
?>
<main class="main">
  <div class="page-head">
    <div>
      <h1>Projetos</h1>
      <p class="lead">Cada projeto junta documentos, pastas e conversas. Os documentos são mascarados no servidor antes de qualquer pergunta à IA.</p>
    </div>
    <a class="btn primary" href="/projects/new">Novo projeto</a>
  </div>

  <section class="card list-card">
    <div class="tbl-wrap">
    <?php if (!$projects): ?>
      <div class="empty">Ainda não tem projetos. <a href="/projects/new">Crie o primeiro.</a></div>
    <?php else: ?>
      <table class="tbl">
        <thead><tr><th>Projeto</th><th>Onde</th><th>O seu papel</th><th class="num">Documentos</th><th>Criado</th></tr></thead>
        <tbody>
        <?php foreach ($projects as $p): ?>
          <tr>
            <td class="name"><a href="/p/<?= (int) $p['id'] ?>"><?= V::e($p['name']) ?></a>
              <?php if ($p['description']): ?><div class="doc-sub"><?= V::e($p['description']) ?></div><?php endif; ?></td>
            <td><?php if ($p['team_id']): ?>Equipa <a href="/t/<?= (int) $p['team_id'] ?>"><?= V::e($p['team_name']) ?></a>
                <?php elseif ($p['role'] === 'dono'): ?>Pessoal
                <?php else: ?>Partilhado por <?= V::e($p['owner_name']) ?><?php endif; ?></td>
            <td><span class="role <?= V::e($p['role']) ?>"><?= V::e(W::ROLE_LABELS[$p['role']]) ?></span></td>
            <td class="num"><?= V::num($p['documents']) ?></td>
            <td><?= V::date($p['created_at']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    </div>
  </section>
</main>
