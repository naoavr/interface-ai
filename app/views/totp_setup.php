<?php
/** IDDMask v1.5.0 — ativar a verificação em dois passos */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs"><a href="/account/security">Acesso e segurança</a></div><h1>Ativar verificação em dois passos</h1></div>
  </div>
  <div class="grid2">
    <section class="card">
      <div class="card-h"><h2>1. Leia o código QR</h2></div>
      <div class="card-b totp-qr">
        <div class="js-qr qr-box" data-uri="<?= V::e($uri) ?>" role="img" aria-label="Código QR para a aplicação de autenticação"></div>
        <p class="muted small">Use Google Authenticator, Microsoft Authenticator, Aegis, 1Password ou outra aplicação TOTP. Se não conseguir ler o QR, introduza a chave manualmente:</p>
        <div class="masked center"><?= V::e(trim(chunk_split($secret, 4, ' '))) ?></div>
      </div>
    </section>
    <section class="card">
      <div class="card-h"><h2>2. Confirme com um código</h2></div>
      <form class="card-b" method="post" action="/account/2fa">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <div class="field">
          <label for="code">Código de 6 dígitos que a aplicação mostra</label>
          <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus>
        </div>
        <div class="actions"><button class="btn primary" type="submit">Ativar</button><a class="btn" href="/account/security">Cancelar</a></div>
        <p class="muted small mt12">A seguir são mostrados códigos de recuperação, para entrar se perder o telemóvel. Guarde-os num local seguro.</p>
      </form>
    </section>
  </div>
</main>
<script src="/assets/vendor/qrcode-1.4.4.js"></script>
