<?php
/** IDDMask v1.8.0 — esqueleto das páginas sem sessão (entrar, 2FA, recuperar palavra-passe) */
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
<link rel="preload" href="/assets/fonts/public-sans-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/assets/app.css?v=<?= IDDMASK_VERSION ?>">
</head>
<body class="authpage">
<aside class="auth-side">
  <a class="brand" href="/">
    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 3l8 3v6c0 4.5-3.4 8-8 9-4.6-1-8-4.5-8-9V6l8-3z"/><path d="M8.5 12h7"/></svg>
    IDDMask
  </a>
  <div>
    <h1>Documentos confidenciais, perguntas à IA sem expor dados.</h1>
    <p class="auth-sample">Contrato entre <span class="tok">[PESSOA_1]</span>, NIF <span class="tok">[NIF_1]</span>, residente em <span class="tok">[MORADA_1]</span>, com pagamento para o IBAN <span class="tok">[IBAN_1]</span>.</p>
  </div>
  <small>Os nomes, números e moradas são substituídos por marcadores antes de qualquer envio. Só a sua conta vê os valores reais.</small>
</aside>
<main class="auth">
  <div class="card">
    <h2><?= V::e($title ?? 'Entrar') ?></h2>
    <?php if ($flash): ?>
    <div class="flashes mb6" role="status">
      <?php foreach ($flash as [$t, $m]): ?><div class="flash <?= V::e($t) ?>"><?= V::e($m) ?></div><?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?= $content ?>
  </div>
</main>
</body>
</html>
