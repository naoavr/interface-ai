<?php
/** IDDMask v1.5.0 — cópias de segurança */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
$st = $b['status'];
$busy = ($st['state'] ?? '') === 'running' || $b['pending'];
$pill = ['ok' => ['Concluída', 'ok'], 'running' => ['Em curso', 'info'], 'error' => ['Falhou', 'err']][$st['state'] ?? ''] ?? null;
$total = array_sum(array_column($b['list'], 'size'));
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs"><a href="/admin">Administração</a></div><h1>Cópias de segurança</h1></div>
    <form class="inline" method="post" action="/admin/backups">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
      <button class="btn primary" type="submit" <?= $busy ? 'disabled' : '' ?>>Fazer cópia agora</button>
    </form>
  </div>

  <?php if (!$b['configured']): ?>
    <div class="flash error">As cópias de segurança ainda não estão configuradas neste servidor. Corra <code>sudo ./install.sh</code> da versão 1.5.0 ou superior.</div>
  <?php endif; ?>

  <div class="stats js-bk" data-busy="<?= $busy ? '1' : '0' ?>">
    <div class="stat"><span>Última operação</span><b class="h18"><?= $pill ? '<span class="pill ' . $pill[1] . '">' . $pill[0] . '</span>' : '—' ?></b>
      <span><?= V::e($st['message'] ?? ($b['pending'] ? 'Pedido em fila…' : 'Ainda sem cópias.')) ?></span></div>
    <div class="stat"><span>Cópias guardadas</span><b><?= V::num(count($b['list'])) ?></b><span><?= V::bytes((int) $total) ?> no total</span></div>
    <div class="stat"><span>Retenção</span><b class="h18"><?= V::e(($st['keep_daily'] ?? '7') . ' diárias + ' . ($st['keep_weekly'] ?? '4') . ' semanais') ?></b><span>diariamente às 01h30</span></div>
    <div class="stat"><span>Destino</span><b class="h18 mono"><?= V::e($st['dir'] ?? '/var/backups/iddmask') ?></b><span>/etc/iddmask/backup.conf</span></div>
  </div>

  <?php if (!empty($st['master_key_included'])): ?>
    <div class="flash error">As cópias incluem a chave-mestra: quem tiver acesso a uma cópia consegue decifrar tudo. Guarde-as num local muito protegido, ou mude INCLUDE_MASTER_KEY para 0.</div>
  <?php else: ?>
    <div class="flash info">As cópias têm a base de dados, os ficheiros (já cifrados) e a configuração, mas <strong>não a chave-mestra</strong>. Para conseguir restaurar, guarde também <code>/etc/iddmask/app.ini</code> num local seguro, separado das cópias.</div>
  <?php endif; ?>

  <div class="grid2">
    <section class="card tbl-wrap">
      <div class="card-h"><h2>Cópias</h2></div>
      <?php if (!$b['list']): ?><div class="empty">Sem cópias.</div><?php else: ?>
      <table class="tbl">
        <thead><tr><th>Cópia</th><th>Versão</th><th class="num">Tamanho</th></tr></thead>
        <tbody>
        <?php foreach ($b['list'] as $c): ?>
          <tr><td class="mono small"><?= V::e($c['name']) ?></td><td><?= V::e($c['version'] ? 'v' . $c['version'] : '—') ?></td><td class="num"><?= V::bytes((int) $c['size']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </section>
    <section class="card">
      <div class="card-h"><h2>Restaurar</h2></div>
      <div class="card-b">
        <p class="small">O restauro substitui a base de dados e os ficheiros atuais, por isso é feito no servidor e não pela interface:</p>
        <div class="masked">sudo /opt/iddmask/backup.sh restore <?= V::e(($st['dir'] ?? '/var/backups/iddmask') . '/' . ($b['list'][0]['name'] ?? 'iddmask-AAAAMMDD-HHMMSS')) ?></div>
        <p class="muted small mt12">Verifica a integridade (SHA-256), pede confirmação, para o worker, repõe e volta a arrancar. Os ficheiros atuais ficam guardados à parte.</p>
      </div>
    </section>
  </div>

  <section class="card">
    <div class="card-h"><h2>Registo</h2></div>
    <div class="card-b"><div class="masked log"><?= $b['log'] !== '' ? V::e($b['log']) : 'Sem registos.' ?></div></div>
  </section>
</main>
