<?php
/** IDDMask v1.3.0 — esqueleto das páginas autenticadas */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
$section = $section ?? '';
$initials = mb_strtoupper(mb_substr(preg_replace('/\s+/', '', (string) ($me['name'] ?? 'U')), 0, 2));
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
<body data-csrf="<?= V::e($csrf) ?>">
<header class="top">
  <div class="top-l">
    <a class="brand" href="/">
      <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#5ED3C9" stroke-width="2" aria-hidden="true"><path d="M12 3l8 3v6c0 4.5-3.4 8-8 9-4.6-1-8-4.5-8-9V6l8-3z"/><path d="M8.5 12h7"/></svg>
      IDDMask
    </a>
    <nav class="nav" aria-label="Principal">
      <a href="/" class="<?= in_array($view, ['projects', 'project', 'project_settings', 'review', 'chat'], true) ? 'on' : '' ?>">Projetos</a>
      <a href="/rules" class="<?= $view === 'rules' ? 'on' : '' ?>">Regras</a>
      <a href="/account" class="<?= $view === 'account' ? 'on' : '' ?>">Conta e consumo</a>
      <?php if (($me['role'] ?? '') === 'admin'): ?>
      <a href="/admin" class="<?= in_array($view, ['admin', 'updates', 'prices', 'backups'], true) ? 'on' : '' ?>">Administração</a>
      <?php endif; ?>
    </nav>
  </div>
  <div class="top-r">
    <span><?= V::e($me['email'] ?? '') ?></span>
    <span class="avatar" aria-hidden="true"><?= V::e($initials) ?></span>
    <form method="post" action="/logout"><input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="linkbtn" type="submit">Sair</button></form>
  </div>
</header>
<?php if ($flash): ?>
<div class="flashes top-flash" role="status">
  <?php foreach ($flash as [$t, $m]): ?><div class="flash <?= V::e($t) ?>"><?= V::e($m) ?></div><?php endforeach; ?>
</div>
<?php endif; ?>
<?= $content ?>
<script src="/assets/app.js?v=<?= IDDMASK_VERSION ?>"></script>
</body>
</html>
