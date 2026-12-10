<?php
/** IDDMask v2.2.0 — quem tem acesso ao projeto (dono, equipa, partilha avulsa) */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
use IDDMask\Workspace as W;
$pid = (int) $project['id'];
$manage = W::can($project['role'], 'gestor');
$isOwner = $project['role'] === 'dono';
$roleHelp = ['leitor' => 'vê os documentos e os valores reais, pergunta e exporta',
             'editor' => '+ carrega, revê e apaga documentos e gere as regras do projeto',
             'gestor' => '+ muda as definições e gere quem tem acesso'];
$meDirect = null;
foreach ($members as $m) {
    if ((int) $m['id'] === (int) $me['id']) { $meDirect = $m['direct_role'] ?? null; }
}
?>
<main class="main">
  <div class="page-head">
    <div>
      <div class="crumbs"><a href="/">Projetos</a> / <a href="/p/<?= $pid ?>"><?= V::e($project['name']) ?></a></div>
      <h1>Acesso</h1>
      <p class="lead"><?= $project['team_id'] ? 'Projeto da equipa <a href="/t/' . (int) $project['team_id'] . '">' . V::e($project['team_name']) . '</a>. ' : '' ?>Todos os que têm acesso veem os valores reais dos documentos. Cada um paga as suas próprias perguntas à IA e as conversas são privadas, salvo se o autor as partilhar.</p>
    </div>
    <?php if (!$isOwner && $meDirect): ?>
      <form class="inline js-confirm" data-confirm="Deixar de ter acesso direto a este projeto?" method="post" action="/p/<?= $pid ?>/members">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="remove"><input type="hidden" name="user_id" value="<?= (int) $me['id'] ?>">
        <button class="btn danger" type="submit">Sair do projeto</button>
      </form>
    <?php endif; ?>
  </div>

  <?php if ($manage): ?>
  <section class="card">
    <div class="card-h"><h2>Partilhar com uma pessoa</h2></div>
    <form class="formbar c2" method="post" action="/p/<?= $pid ?>/members">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="share">
      <div class="field"><label for="semail">Email da conta</label><input type="email" id="semail" name="email" required placeholder="nome@empresa.pt"></div>
      <div class="field">
        <label for="srole">Papel</label>
        <select id="srole" name="role">
          <?php foreach ($roleHelp as $r => $h): ?><option value="<?= $r ?>"><?= V::e(W::ROLE_LABELS[$r]) ?> — <?= V::e($h) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="actions"><button class="btn primary" type="submit">Partilhar</button></div>
    </form>
    <p class="muted small formbar-note">A pessoa tem de ter conta nesta plataforma. Se já tiver acesso pela equipa, fica com o papel mais alto dos dois.</p>
  </section>
  <?php endif; ?>

  <section class="card list-card">
    <div class="card-h"><h2>Quem tem acesso</h2><span class="muted small"><?= V::num(count($members)) ?> pessoa(s)</span></div>
    <div class="tbl-wrap">
      <table class="tbl">
        <thead><tr><th>Nome</th><th>Email</th><th>Papel efetivo</th><th>Origem</th><th class="act">Ações</th></tr></thead>
        <tbody>
        <?php foreach ($members as $m): ?>
          <tr>
            <td class="name"><?= V::e($m['name']) ?><?= (int) $m['id'] === (int) $me['id'] ? ' <span class="muted small">(você)</span>' : '' ?></td>
            <td><?= V::e($m['email']) ?></td>
            <td><span class="role <?= V::e($m['role']) ?>"><?= V::e(W::ROLE_LABELS[$m['role']]) ?></span></td>
            <td class="small">
              <?php if ($m['role'] === 'dono'): ?><?= $project['team_id'] ? 'Dono da equipa' : 'Dono do projeto' ?>
              <?php else: ?>
                <?= implode(' · ', array_filter([
                    !empty($m['team_role']) ? 'Equipa: ' . V::e(W::ROLE_LABELS[$m['team_role']]) : null,
                    !empty($m['direct_role']) ? 'Partilha: ' . V::e(W::ROLE_LABELS[$m['direct_role']]) : null,
                ])) ?>
              <?php endif; ?>
            </td>
            <td class="act">
              <?php if ($manage && !empty($m['direct_role'])): ?>
                <form class="inline-fields" method="post" action="/p/<?= $pid ?>/members">
                  <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="share"><input type="hidden" name="email" value="<?= V::e($m['email']) ?>">
                  <select name="role" aria-label="Papel de <?= V::e($m['name']) ?>">
                    <?php foreach (['leitor', 'editor', 'gestor'] as $r): ?><option value="<?= $r ?>" <?= $m['direct_role'] === $r ? 'selected' : '' ?>><?= V::e(W::ROLE_LABELS[$r]) ?></option><?php endforeach; ?>
                  </select>
                  <button class="btn sm" type="submit">Mudar</button>
                </form>
                <form class="inline js-confirm" data-confirm="Retirar a partilha com <?= V::e($m['name']) ?>?" method="post" action="/p/<?= $pid ?>/members">
                  <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="remove"><input type="hidden" name="user_id" value="<?= (int) $m['id'] ?>">
                  <button class="btn sm danger" type="submit">Retirar</button>
                </form>
              <?php elseif (!empty($m['team_role']) && $manage): ?>
                <a class="btn sm" href="/t/<?= (int) $project['team_id'] ?>">Gerir na equipa</a>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <?php if ($isOwner): ?>
  <section class="card">
    <div class="card-h"><h2>Equipa do projeto</h2></div>
    <form class="formbar c1" method="post" action="/p/<?= $pid ?>/members">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="team">
      <div class="field">
        <label for="pteam">Pertence a</label>
        <select id="pteam" name="team_id">
          <option value="0">Nenhuma equipa (projeto pessoal)</option>
          <?php foreach ($myTeams as $t): ?><option value="<?= (int) $t['id'] ?>" <?= (int) $project['team_id'] === (int) $t['id'] ? 'selected' : '' ?>><?= V::e($t['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="actions"><button class="btn" type="submit">Guardar</button></div>
    </form>
    <p class="muted small formbar-note">Só pode pôr o projeto numa equipa de que é dono. Na equipa, todos os membros ganham acesso com o papel que lá têm.</p>
  </section>
  <?php endif; ?>
</main>
