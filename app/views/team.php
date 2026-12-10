<?php
/** IDDMask v2.2.0 — uma equipa: membros, papéis e projetos */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
use IDDMask\Workspace as W;
$tid = (int) $team['id'];
$manage = W::can($team['role'], 'gestor');
$isOwner = $team['role'] === 'dono';
$roleHelp = ['leitor' => 'vê os documentos e os valores reais, pergunta e exporta',
             'editor' => '+ carrega, revê e apaga documentos e gere as regras do projeto',
             'gestor' => '+ cria projetos da equipa, muda definições e gere membros'];
?>
<main class="main">
  <div class="page-head">
    <div>
      <div class="crumbs"><a href="/teams">Equipas</a></div>
      <h1><?= V::e($team['name']) ?></h1>
      <p class="lead">Dono: <?= V::e($team['owner_name']) ?> · O seu papel: <span class="role <?= V::e($team['role']) ?>"><?= V::e(W::ROLE_LABELS[$team['role']]) ?></span></p>
    </div>
    <div class="actions">
      <?php if ($manage): ?><a class="btn primary" href="/projects/new?team=<?= $tid ?>">Novo projeto da equipa</a><?php endif; ?>
      <?php if (!$isOwner): ?>
        <form class="inline js-confirm" data-confirm="Sair da equipa «<?= V::e($team['name']) ?>»? Deixa de ter acesso aos projetos dela." method="post" action="/t/<?= $tid ?>">
          <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="remove"><input type="hidden" name="user_id" value="<?= (int) $me['id'] ?>">
          <button class="btn danger" type="submit">Sair da equipa</button>
        </form>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($manage): ?>
  <section class="card">
    <div class="card-h"><h2>Acrescentar membro</h2></div>
    <form class="formbar c2" method="post" action="/t/<?= $tid ?>">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="member">
      <div class="field"><label for="memail">Email da conta</label><input type="email" id="memail" name="email" required placeholder="nome@empresa.pt"></div>
      <div class="field">
        <label for="mrole">Papel</label>
        <select id="mrole" name="role">
          <?php foreach ($roleHelp as $r => $h): if ($r === 'gestor' && !$isOwner) { continue; } ?>
            <option value="<?= $r ?>" <?= $r === 'editor' ? 'selected' : '' ?>><?= V::e(W::ROLE_LABELS[$r]) ?> — <?= V::e($h) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="actions"><button class="btn primary" type="submit">Acrescentar</button></div>
    </form>
    <p class="muted small formbar-note">A pessoa tem de ter conta nesta plataforma. Todos os membros veem os valores reais dos documentos dos projetos da equipa. Cada um paga as suas próprias perguntas à IA.</p>
  </section>
  <?php endif; ?>

  <section class="card list-card">
    <div class="card-h"><h2>Membros</h2><span class="muted small"><?= V::num(count($members)) ?> pessoa(s)</span></div>
    <div class="tbl-wrap">
      <table class="tbl">
        <thead><tr><th>Nome</th><th>Email</th><th>Papel</th><th class="act">Ações</th></tr></thead>
        <tbody>
        <?php foreach ($members as $m): $canEdit = $manage && $m['role'] !== 'dono' && ($isOwner || $m['role'] !== 'gestor'); ?>
          <tr>
            <td class="name"><?= V::e($m['name']) ?><?= (int) $m['id'] === (int) $me['id'] ? ' <span class="muted small">(você)</span>' : '' ?></td>
            <td><?= V::e($m['email']) ?></td>
            <td>
              <?php if ($canEdit): ?>
                <form class="inline-fields" method="post" action="/t/<?= $tid ?>">
                  <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="member"><input type="hidden" name="email" value="<?= V::e($m['email']) ?>">
                  <select name="role" aria-label="Papel de <?= V::e($m['name']) ?>">
                    <?php foreach (['leitor', 'editor', 'gestor'] as $r): if ($r === 'gestor' && !$isOwner) { continue; } ?>
                      <option value="<?= $r ?>" <?= $m['role'] === $r ? 'selected' : '' ?>><?= V::e(W::ROLE_LABELS[$r]) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button class="btn sm" type="submit">Mudar</button>
                </form>
              <?php else: ?>
                <span class="role <?= V::e($m['role']) ?>"><?= V::e(W::ROLE_LABELS[$m['role']]) ?></span>
              <?php endif; ?>
            </td>
            <td class="act">
              <?php if ($canEdit): ?>
                <form class="inline js-confirm" data-confirm="Retirar <?= V::e($m['name']) ?> da equipa?" method="post" action="/t/<?= $tid ?>">
                  <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="remove"><input type="hidden" name="user_id" value="<?= (int) $m['id'] ?>">
                  <button class="btn sm danger" type="submit">Retirar</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="card list-card">
    <div class="card-h"><h2>Projetos da equipa</h2><span class="muted small"><?= V::num(count($projects)) ?> projeto(s)</span></div>
    <div class="tbl-wrap">
    <?php if (!$projects): ?>
      <div class="empty">Ainda sem projetos.<?= $manage ? ' Crie um com «Novo projeto da equipa», ou o dono pode mover um projeto pessoal para a equipa (Acesso, dentro do projeto).' : '' ?></div>
    <?php else: ?>
      <table class="tbl">
        <thead><tr><th>Projeto</th><th>O seu papel</th><th class="num">Documentos</th><th>Criado</th></tr></thead>
        <tbody>
        <?php foreach ($projects as $p): ?>
          <tr>
            <td class="name"><a href="/p/<?= (int) $p['id'] ?>"><?= V::e($p['name']) ?></a><?php if ($p['description']): ?><div class="doc-sub"><?= V::e($p['description']) ?></div><?php endif; ?></td>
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

  <?php if ($manage): ?>
  <section class="card">
    <div class="card-h"><h2>Equipa</h2></div>
    <form class="formbar c1" method="post" action="/t/<?= $tid ?>">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="rename">
      <div class="field"><label for="trename">Nome da equipa</label><input type="text" id="trename" name="name" maxlength="190" value="<?= V::e($team['name']) ?>" required></div>
      <div class="actions"><button class="btn" type="submit">Guardar nome</button></div>
    </form>
    <?php if ($isOwner): ?>
    <form class="formbar c1 js-confirm" data-confirm="Apagar a equipa? Os projetos dela passam a ser projetos pessoais seus e os membros perdem o acesso." method="post" action="/t/<?= $tid ?>">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="a" value="delete">
      <div class="field"><label for="tdel">Apagar a equipa: escreva «<?= V::e($team['name']) ?>»</label><input type="text" id="tdel" name="confirm" required autocomplete="off"></div>
      <div class="actions"><button class="btn danger" type="submit">Apagar equipa</button></div>
    </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</main>
