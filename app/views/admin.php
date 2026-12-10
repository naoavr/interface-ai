<?php
/** IDDMask v1.7.0 — administração de contas (sem acesso ao conteúdo dos utilizadores) */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs">Gestão de contas — sem acesso a projetos ou documentos</div><h1>Administração</h1></div>
    <div class="actions"><a class="btn" href="/admin/prices">Preços dos modelos</a><a class="btn" href="/admin/backups">Cópias de segurança</a><a class="btn" href="/admin/updates">Atualizações</a></div>
  </div>

  <div class="grid2">
    <section class="card">
      <div class="card-h"><h2>Nova conta</h2></div>
      <form class="card-b" method="post" action="/admin/users">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <div class="field"><label for="email">Email</label><input type="email" id="email" name="email" required></div>
        <div class="field"><label for="name">Nome</label><input type="text" id="name" name="name" required></div>
        <div class="field"><label for="password">Palavra-passe inicial (mínimo 10)</label><input type="password" id="password" name="password" minlength="10" autocomplete="new-password" required></div>
        <div class="field"><label for="role">Papel</label>
          <select id="role" name="role"><option value="user">Utilizador</option><option value="admin">Administrador</option></select></div>
        <label class="check"><input type="checkbox" name="allow_platform_key" value="1" <?= $platformAvailable ? '' : 'disabled' ?>> Pode usar a chave da plataforma<?= $platformAvailable ? '' : ' (não configurada no app.ini)' ?></label>
        <div class="actions form-end"><button class="btn primary" type="submit">Criar conta</button></div>
      </form>
    </section>
    <section class="card">
      <div class="card-h"><h2>Limites de gasto</h2></div>
      <form class="card-b" method="post" action="/admin/limits">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <p class="muted small">Os limites por conta definem-se na tabela abaixo. Ao atingir o limite, os pedidos à IA ficam suspensos até ao fim do mês (as respostas em cache continuam a funcionar). O último pedido antes do limite pode ultrapassá-lo ligeiramente.</p>
        <div class="field"><label for="platform_limit">Chave da plataforma (USD por mês, vazio = sem limite)</label>
          <input type="text" inputmode="decimal" id="platform_limit" name="platform_limit" value="<?= $platformLimit === null ? '' : V::e(number_format($platformLimit, 2, '.', '')) ?>" placeholder="sem limite"></div>
        <p class="muted small">Gasto este mês com a chave da plataforma: US$ <?= V::num($platformSpent, 2) ?></p>
        <div class="field"><label for="warn_pct">Avisar por email aos (%)</label>
          <input type="number" id="warn_pct" name="warn_pct" min="1" max="99" value="<?= (int) $warnPct ?>"></div>
        <div class="actions form-end"><button class="btn" type="submit">Guardar limites</button></div>
      </form>
    </section>
  </div>

  <section class="card pad">
    <h2>Isolamento</h2>
    <p class="muted small mt12">Cada conta tem a sua área de trabalho. Nenhum utilizador vê projetos, documentos, regras ou conversas de outro, e o administrador também não. Daqui só se gerem contas. Apagar uma conta apaga todos os projetos, ficheiros e conversas dessa conta, sem recuperação.</p>
  </section>

  <section class="card tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Conta</th><th>Papel</th><th>Estado</th><th>Chave</th><th>Gasto do mês / limite</th><th>Último acesso</th><th class="act">Ações</th></tr></thead>
      <tbody>
      <?php foreach ($users as $u): $id = (int) $u['id']; ?>
        <tr>
          <td class="name"><?= V::e($u['name']) ?><div class="muted small"><?= V::e($u['email']) ?></div></td>
          <td><?= $u['role'] === 'admin' ? 'Administrador' : 'Utilizador' ?></td>
          <td><?= (int) $u['active'] ? '<span class="pill ok">Ativa</span>' : '<span class="pill grey">Desativada</span>' ?><?= (int) ($u['has_2fa'] ?? 0) ? ' <span class="pill info">2FA</span>' : '' ?></td>
          <td><?= (int) $u['has_own_key'] ? 'própria' : ((int) $u['allow_platform_key'] ? 'plataforma' : '<span class="muted">nenhuma</span>') ?></td>
          <td>
            US$ <?= V::num((float) $u['spent_month'], 2) ?>
            <form class="inline-fields mt4" method="post" action="/admin/users/<?= $id ?>/limit">
              <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
              <input class="limit-input" type="text" inputmode="decimal" name="limit" value="<?= $u['monthly_limit_usd'] === null ? '' : V::e(number_format((float) $u['monthly_limit_usd'], 2, '.', '')) ?>" placeholder="sem limite" aria-label="Limite mensal em USD de <?= V::e($u['email']) ?>">
              <button class="btn sm" type="submit">Definir</button>
            </form>
          </td>
          <td class="muted"><?= V::date($u['last_login_at']) ?></td>
          <td class="act">
            <form class="inline" method="post" action="/admin/users/<?= $id ?>/toggle"><input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="btn sm" type="submit"><?= (int) $u['active'] ? 'Desativar' : 'Ativar' ?></button></form>
            <?php if ($platformAvailable): ?>
            <form class="inline" method="post" action="/admin/users/<?= $id ?>/platform"><input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="btn sm" type="submit"><?= (int) $u['allow_platform_key'] ? 'Retirar chave plataforma' : 'Autorizar chave plataforma' ?></button></form>
            <?php endif; ?>
            <details class="inline-details">
              <summary class="btn sm">Mais</summary>
              <form class="inline-fields" method="post" action="/admin/users/<?= $id ?>/password">
                <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
                <input type="password" name="password" minlength="10" placeholder="Nova palavra-passe" aria-label="Nova palavra-passe" autocomplete="new-password" required>
                <button class="btn sm" type="submit">Redefinir</button>
              </form>
              <?php if ((int) ($u['has_2fa'] ?? 0)): ?>
              <form class="inline-fields js-confirm" data-confirm="Desligar a verificação em dois passos desta conta (ex.: perdeu o telemóvel e os códigos)?" method="post" action="/admin/users/<?= $id ?>/totp">
                <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="btn sm" type="submit">Desligar 2FA</button>
              </form>
              <?php endif; ?>
              <form class="inline-fields js-confirm" data-confirm="Apagar a conta e TODOS os dados dela? Irreversível." method="post" action="/admin/users/<?= $id ?>/delete">
                <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
                <input type="text" name="confirm" placeholder="Escreva o email para apagar" aria-label="Confirmar email" autocomplete="off">
                <button class="btn sm danger" type="submit">Apagar conta</button>
              </form>
            </details>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
</main>
