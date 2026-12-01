<?php
/** IDDMask v1.6.0 — pedir a recuperação da palavra-passe */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<form method="post" action="/forgot" class="login-form">
  <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
  <p class="muted small">Indique o email da sua conta. Se existir, enviamos uma ligação para definir uma palavra-passe nova, válida durante 1 hora.</p>
  <div class="field">
    <label for="email">Email</label>
    <input type="email" id="email" name="email" autocomplete="username" required autofocus>
  </div>
  <button class="btn primary wide" type="submit">Enviar ligação</button>
  <p class="muted small center"><a href="/login">Voltar</a></p>
</form>
