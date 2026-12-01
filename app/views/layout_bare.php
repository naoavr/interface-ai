<?php
/** IDDMask v1.3.0 — esqueleto das páginas sem sessão (login, erros) */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?><!doctype html>
<html lang="pt-PT">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= V::e($title ?? 'IDDMask') ?> · IDDMask</title>
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="/assets/app.css?v=<?= IDDMASK_VERSION ?>">
</head>
<body>
<div class="auth">
  <div class="card">
    <a class="brand" href="/">
      <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#0B6E6E" stroke-width="2" aria-hidden="true"><path d="M12 3l8 3v6c0 4.5-3.4 8-8 9-4.6-1-8-4.5-8-9V6l8-3z"/><path d="M8.5 12h7"/></svg>
      IDDMask
    </a>
    <?php if ($flash): ?>
    <div class="flashes" role="status">
      <?php foreach ($flash as [$t, $m]): ?><div class="flash <?= V::e($t) ?>"><?= V::e($m) ?></div><?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?= $content ?>
  </div>
</div>
</body>
</html>
