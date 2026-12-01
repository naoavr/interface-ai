<?php
/** IDDMask v1.5.0 — segundo passo do login */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<form method="post" action="/login/2fa" class="login-form">
  <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
  <p class="muted small">Introduza o código de 6 dígitos da aplicação de autenticação, ou um código de recuperação.</p>
  <div class="field">
    <label for="code">Código</label>
    <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="16" required autofocus>
  </div>
  <button class="btn primary wide" type="submit">Confirmar</button>
  <p class="muted small center"><a href="/login">Voltar</a></p>
</form>
