<?php
/** IDDMask v1.6.0 — definir a palavra-passe nova (ligação do email) */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<?php if (!$valid): ?>
<div class="login-form">
  <p>A ligação de recuperação é inválida, já foi usada ou expirou.</p>
  <p class="small center"><a href="/forgot">Pedir uma ligação nova</a> · <a href="/login">Entrar</a></p>
</div>
<?php else: ?>
<form method="post" action="/reset" class="login-form">
  <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
  <input type="hidden" name="t" value="<?= V::e($token) ?>">
  <div class="field">
    <label for="new">Palavra-passe nova</label>
    <input type="password" id="new" name="new" autocomplete="new-password" minlength="10" required autofocus>
  </div>
  <div class="field">
    <label for="confirm">Repetir</label>
    <input type="password" id="confirm" name="confirm" autocomplete="new-password" minlength="10" required>
  </div>
  <p class="muted small">Mínimo de 10 caracteres. As sessões abertas desta conta são terminadas. Se tiver verificação em dois passos, o código continua a ser pedido ao entrar.</p>
  <button class="btn primary wide" type="submit">Definir palavra-passe</button>
</form>
<?php endif; ?>
