<?php
/** IDDMask v1.8.0 — entrar */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<form method="post" action="/login" class="login-form">
  <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
  <div class="field">
    <label for="email">Email</label>
    <input type="email" id="email" name="email" autocomplete="username" required autofocus>
  </div>
  <div class="field">
    <label for="password">Palavra-passe</label>
    <input type="password" id="password" name="password" autocomplete="current-password" required>
  </div>
  <button class="btn primary wide" type="submit">Entrar</button>
<?php if (!empty($canReset)): ?>
  <p class="small center"><a href="/forgot">Esqueci-me da palavra-passe</a></p>
<?php endif; ?>
</form>
