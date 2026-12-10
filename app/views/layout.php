<?php
/** IDDMask v2.2.0 — esqueleto das páginas autenticadas: barra lateral (trabalho) + barra de topo
 *  com o menu da conta no canto direito (definições: conta e consumo, acesso e segurança, regras).
 *  Dentro de um projeto (v2.2.1), a barra mostra só esse projeto e «Todos os projetos» para voltar.
 *  A administração (/admin) é uma área à parte: não aparece na área de trabalho de ninguém,
 *  nem dos administradores; entra-se escrevendo /admin. */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
$initials = mb_strtoupper(mb_substr(preg_replace('/\s+/', '', (string) ($me['name'] ?? 'U')), 0, 2));
$isAdmin = ($me['role'] ?? '') === 'admin';
// projeto em contexto (páginas de um projeto e revisão de documentos)
$ctx = isset($project['id']) && in_array($view, ['project', 'project_settings', 'project_members', 'review', 'chat', 'analysis'], true) ? $project : null;
$ctxRole = $ctx['role'] ?? 'dono';
$settingsViews = ['account', 'account_security', 'totp_setup', 'totp_codes', 'rules'];
$ctxId = $ctx ? (int) $ctx['id'] : 0;
$adminViews = ['admin', 'updates', 'prices', 'backups', 'audit'];
$inAdmin = $isAdmin && in_array($view, $adminViews, true);
$rail = false;   // v2.4.1: a barra lateral fica sempre aberta, também nas conversas

/** Ícones (traço 1.75, 20 px). */
$icon = static function (string $name): string {
    $p = [
        'projects' => '<path d="M3 7.5A1.5 1.5 0 0 1 4.5 6H9l2 2h8.5A1.5 1.5 0 0 1 21 9.5v8A1.5 1.5 0 0 1 19.5 19h-15A1.5 1.5 0 0 1 3 17.5z"/>',
        'rules'    => '<path d="M12 3l7 3v5c0 4.4-3 7.9-7 9-4-1.1-7-4.6-7-9V6z"/><path d="M9 12h6"/>',
        'account'  => '<circle cx="12" cy="8.5" r="3.5"/><path d="M5 19.5c1.3-3.2 4-4.7 7-4.7s5.7 1.5 7 4.7"/>',
        'admin'    => '<rect x="3.5" y="4.5" width="17" height="6" rx="1.5"/><rect x="3.5" y="13.5" width="17" height="6" rx="1.5"/><path d="M7 7.5h.01M7 16.5h.01"/>',
        'docs'     => '<path d="M7 3.5h7l4 4V20a.5.5 0 0 1-.5.5h-10A1.5 1.5 0 0 1 6 19V5a1.5 1.5 0 0 1 1-1.5z"/><path d="M14 3.5V8h4M9 12.5h6M9 16h6"/>',
        'chat'     => '<path d="M4.5 5.5h15v10h-8l-4.5 3.5v-3.5h-2.5z"/>',
        'analysis' => '<path d="M4 20V10M10 20V4M16 20v-7M21 20H3"/>',
        'settings' => '<path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/>',
        'logout'   => '<path d="M14 4.5h4.5v15H14M10 8l-4 4 4 4M6 12h9"/>',
        'prices'   => '<path d="M12 3v18M16.5 7.5c0-1.7-2-3-4.5-3s-4.5 1.3-4.5 3 2 2.6 4.5 3 4.5 1.3 4.5 3-2 3-4.5 3-4.5-1.3-4.5-3"/>',
        'backups'  => '<ellipse cx="12" cy="6" rx="7.5" ry="2.5"/><path d="M4.5 6v12c0 1.4 3.4 2.5 7.5 2.5s7.5-1.1 7.5-2.5V6M4.5 12c0 1.4 3.4 2.5 7.5 2.5s7.5-1.1 7.5-2.5"/>',
        'updates'  => '<path d="M20 12a8 8 0 1 1-2.3-5.7M20 4.5v4h-4"/>',
        'back'     => '<path d="M10 6l-6 6 6 6M4 12h16"/>',
        'audit'    => '<path d="M5 4.5h14v15H5z"/><path d="M8.5 9h7M8.5 12.5h7M8.5 16h4"/>',
        'teams'    => '<circle cx="9" cy="8.5" r="3"/><path d="M3.5 19c.9-2.9 3-4.3 5.5-4.3s4.6 1.4 5.5 4.3"/><circle cx="16.5" cy="9.5" r="2.5"/><path d="M15.5 14.8c2.3-.3 4.2.9 5 3.7"/>',
        'members'  => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c1.2-3.4 3.9-5 7-5s5.8 1.6 7 5"/><path d="M19 4v4M17 6h4"/>',
        'lock'     => '<rect x="5" y="10.5" width="14" height="10" rx="1.5"/><path d="M8 10.5V8a4 4 0 0 1 8 0v2.5"/>',
    ][$name] ?? '';
    return '<svg class="ico" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
};
$link = static function (string $href, string $label, string $ico, bool $on, string $extra = '') use ($icon): string {
    return '<a href="' . V::e($href) . '" class="' . ($on ? 'on' : '') . '" title="' . V::e($label) . '"' . ($on ? ' aria-current="page"' : '') . '>'
        . $icon($ico) . '<span class="lbl">' . V::e($label) . '</span>' . $extra . '</a>';
};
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
<body data-csrf="<?= V::e($csrf) ?>" class="app<?= $rail ? ' rail' : '' ?><?= $inAdmin ? ' admin-area' : '' ?>">
<aside class="appnav" aria-label="Navegação">
  <a class="brand" href="/" title="IDDMask">
    <svg class="brand-mark" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 3l8 3v6c0 4.5-3.4 8-8 9-4.6-1-8-4.5-8-9V6l8-3z"/><path d="M8.5 12h7"/></svg>
    <span class="lbl">IDDMask</span>
  </a>

  <?php if ($inAdmin): ?>
  <div class="navarea">Administração</div>
  <nav class="navgroup" aria-label="Administração">
    <?= $link('/admin', 'Contas e limites', 'account', $view === 'admin') ?>
    <?= $link('/admin/prices', 'Modelos e preços', 'prices', $view === 'prices') ?>
    <?= $link('/admin/audit', 'Auditoria e alertas', 'audit', $view === 'audit') ?>
    <?= $link('/admin/backups', 'Cópias de segurança', 'backups', $view === 'backups') ?>
    <?= $link('/admin/updates', 'Atualizações', 'updates', $view === 'updates') ?>
  </nav>
  <nav class="navgroup navback" aria-label="Sair da administração">
    <?= $link('/', 'Área de trabalho', 'back', false) ?>
  </nav>
  <?php elseif ($ctx): ?>
  <nav class="navgroup navback top" aria-label="Voltar">
    <?= $link('/', 'Todos os projetos', 'back', false) ?>
  </nav>
  <?php else: ?>
  <nav class="navgroup" aria-label="Área de trabalho">
    <?= $link('/', 'Projetos', 'projects', in_array($view, ['projects', 'project_new'], true)) ?>
    <?= $link('/teams', 'Equipas', 'teams', in_array($view, ['teams', 'team'], true)) ?>
  </nav>
  <?php endif; ?>

  <?php if ($ctx): ?>
  <div class="navproject">
    <div class="navproject-h">
      <span class="lbl-sm">Projeto</span>
      <a class="navproject-name" href="/p/<?= $ctxId ?>" title="<?= V::e($ctx['name']) ?>"><?= V::e($ctx['name']) ?></a>
      <?php if ($ctxRole !== 'dono' || !empty($ctx['team_name'])): ?>
        <span class="navproject-sub"><?= !empty($ctx['team_name']) ? 'Equipa ' . V::e($ctx['team_name']) . ' · ' : '' ?><?= V::e(\IDDMask\Workspace::ROLE_LABELS[$ctxRole] ?? '') ?></span>
      <?php endif; ?>
    </div>
    <nav class="navgroup" aria-label="Projeto">
      <?= $link('/p/' . $ctxId, 'Documentos', 'docs', in_array($view, ['project', 'review'], true)) ?>
      <?= $link('/p/' . $ctxId . '/chat', 'Conversas', 'chat', $view === 'chat') ?>
      <?= $link('/p/' . $ctxId . '/analysis', 'Análise e metadados', 'analysis', $view === 'analysis') ?>
      <?= $link('/p/' . $ctxId . '/members', 'Acesso', 'members', $view === 'project_members') ?>
      <?php if (\IDDMask\Workspace::can($ctxRole, 'gestor')): ?>
      <?= $link('/p/' . $ctxId . '/settings', 'Definições', 'settings', $view === 'project_settings') ?>
      <?php endif; ?>
    </nav>
  </div>
  <?php endif; ?>

</aside>

<div class="appmain">
<header class="topbar">
  <details class="dd usermenu">
    <summary class="usermenu-btn<?= in_array($view, $settingsViews, true) ? ' on' : '' ?>" aria-label="Conta e definições">
      <span class="avatar" aria-hidden="true"><?= V::e($initials) ?></span>
      <span class="usermenu-t"><b><?= V::e($me['name'] ?? '') ?></b><small><?= V::e($me['email'] ?? '') ?></small></span>
    </summary>
    <div class="dd-menu" role="menu">
      <a role="menuitem" href="/account"<?= $view === 'account' ? ' aria-current="page"' : '' ?>><?= $icon('account') ?>Conta e consumo</a>
      <a role="menuitem" href="/account/security"<?= in_array($view, ['account_security', 'totp_setup', 'totp_codes'], true) ? ' aria-current="page"' : '' ?>><?= $icon('lock') ?>Acesso e segurança</a>
      <a role="menuitem" href="/rules"<?= $view === 'rules' ? ' aria-current="page"' : '' ?>><?= $icon('rules') ?>Regras de mascaramento</a>
      <form method="post" action="/logout" class="dd-sep">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <button type="submit" role="menuitem"><?= $icon('logout') ?>Sair</button>
      </form>
    </div>
  </details>
</header>
<?php if ($flash): ?>
<div class="flashes top-flash" role="status">
  <?php foreach ($flash as [$t, $m]): ?><div class="flash <?= V::e($t) ?>"><?= V::e($m) ?></div><?php endforeach; ?>
</div>
<?php endif; ?>
<?= $content ?>
</div>
<script src="/assets/app.js?v=<?= IDDMASK_VERSION ?>"></script>
</body>
</html>
