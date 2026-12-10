<?php
/** IDDMask v1.5.0 — códigos de recuperação (mostrados uma única vez) */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs"><a href="/account/security">Acesso e segurança</a></div><h1>Códigos de recuperação</h1></div>
  </div>
  <section class="card">
    <div class="card-b">
      <?php if ($first): ?><div class="flash ok">Verificação em dois passos ativada.</div><?php endif; ?>
      <p class="mt12">Cada código serve uma vez para entrar sem o telemóvel. <strong>Esta é a única vez que são mostrados</strong>: guarde-os num gestor de palavras-passe ou imprima-os.</p>
      <div class="codes mono"><?php foreach ($codes as $c): ?><span><?= V::e($c) ?></span><?php endforeach; ?></div>
      <div class="actions"><a class="btn primary" href="/account/security">Já os guardei</a></div>
    </div>
  </section>
</main>
