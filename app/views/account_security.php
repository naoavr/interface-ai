<?php
/** IDDMask v2.2.0 — acesso e segurança: chave da API, verificação em dois passos e palavra-passe */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs"><?= V::e($user['email']) ?></div><h1>Acesso e segurança</h1></div>
    <a class="btn" href="/account">Conta e consumo</a>
  </div>

  <section class="card">
    <div class="setrow">
      <div>
        <h2>Chave da API Anthropic
          <?php if ($user['has_own_key']): ?><span class="pill ok">Chave própria ativa</span>
          <?php elseif ((int) $user['allow_platform_key'] && $platformAvailable): ?><span class="pill info">A usar a chave da plataforma</span>
          <?php else: ?><span class="pill warn">Sem chave</span><?php endif; ?></h2>
        <p class="setrow-d">A chave fica cifrada no servidor e só é usada nos seus pedidos, também nos projetos partilhados consigo. Os custos são faturados pela Anthropic na conta dessa chave. Crie uma chave em console.anthropic.com.</p>
      </div>
      <div>
        <?php if ($user['has_own_key']): ?>
          <p class="small">Chave terminada em <span class="mono"><?= V::e($user['anthropic_key_hint']) ?></span>, guardada em <?= V::date($user['anthropic_key_set_at']) ?>.</p>
        <?php endif; ?>
        <form class="inline-fields" method="post" action="/account/key">
          <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
          <label class="sr" for="api_key"><?= $user['has_own_key'] ? 'Substituir por outra chave' : 'A sua chave' ?></label>
          <input type="password" id="api_key" name="api_key" placeholder="<?= $user['has_own_key'] ? 'Nova chave sk-ant-…' : 'sk-ant-…' ?>" autocomplete="off" required>
          <button class="btn primary" type="submit">Validar e guardar</button>
        </form>
        <?php if ($user['has_own_key']): ?>
          <form class="js-confirm mt12" data-confirm="Remover a chave? Os pedidos à IA deixam de funcionar até adicionar outra." method="post" action="/account/key">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="remove" value="1">
            <button class="btn danger sm" type="submit">Remover chave</button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <div class="setrow">
      <div>
        <h2>Verificação em dois passos <?= $user['totp_enabled_at'] ? '<span class="pill ok">Ativa</span>' : '<span class="pill warn">Desligada</span>' ?></h2>
        <p class="setrow-d">Além da palavra-passe, pede um código da aplicação de autenticação do telemóvel. Recomendado: os documentos são confidenciais.</p>
      </div>
      <div>
        <?php if (!$user['totp_enabled_at']): ?>
          <a class="btn primary" href="/account/2fa">Ativar</a>
        <?php else: ?>
          <p class="small">Ativa desde <?= V::date($user['totp_enabled_at']) ?> · <?= (int) $codesLeft ?> código(s) de recuperação por usar.</p>
          <form class="inline-fields mt12" method="post" action="/account/2fa/codes">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
            <input type="text" name="code" inputmode="numeric" placeholder="Código atual" aria-label="Código atual" autocomplete="one-time-code" required>
            <button class="btn sm" type="submit">Gerar novos códigos de recuperação</button>
          </form>
          <form class="inline-fields mt12 js-confirm" data-confirm="Desligar a verificação em dois passos?" method="post" action="/account/2fa/disable">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
            <input type="password" name="password" placeholder="Palavra-passe" aria-label="Palavra-passe" autocomplete="current-password" required>
            <input type="text" name="code" inputmode="numeric" placeholder="Código" aria-label="Código" autocomplete="one-time-code" required>
            <button class="btn sm danger" type="submit">Desligar</button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <div class="setrow">
      <div>
        <h2>Palavra-passe</h2>
        <p class="setrow-d">Mínimo 10 caracteres. Ao alterar, as outras sessões abertas terminam.</p>
      </div>
      <form method="post" action="/account/password">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <div class="fields3">
          <div class="field"><label for="current">Atual</label><input type="password" id="current" name="current" autocomplete="current-password" required></div>
          <div class="field"><label for="new">Nova</label><input type="password" id="new" name="new" minlength="10" autocomplete="new-password" required></div>
          <div class="field"><label for="confirmpw">Repetir</label><input type="password" id="confirmpw" name="confirm" minlength="10" autocomplete="new-password" required></div>
        </div>
        <div class="actions mt12"><button class="btn" type="submit">Alterar palavra-passe</button></div>
      </form>
    </div>
  </section>
</main>
