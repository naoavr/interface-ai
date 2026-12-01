<?php
/** IDDMask v1.3.0 — erro */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<div class="<?= isset($me) && $me ? 'main' : '' ?>">
  <div class="card pad">
    <h1><?= V::e($title ?? 'Erro') ?></h1>
    <p class="muted"><?= V::e($message ?? '') ?></p>
    <a class="btn" href="/">Voltar ao início</a>
  </div>
</div>
