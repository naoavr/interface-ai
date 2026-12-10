<?php
/** IDDMask v2.6.0 — auditoria (filtros, CSV) e alertas (limites por hora, destinatários) */
defined('IDDMASK') || exit;
use IDDMask\Alerts;
use IDDMask\Web\View as V;
$qs = http_build_query(array_filter($f, static fn($v) => $v !== '' && $v !== 0));
$pages = max(1, (int) ceil($total / 100));
?>
<main class="main">
  <div class="page-head">
    <div>
      <div class="crumbs"><a href="/admin">Administração</a></div>
      <h1>Auditoria e alertas</h1>
      <p class="lead">Registo de tudo o que acontece na plataforma: entradas, envios à IA, descargas, exportações, partilhas e alterações. Mostra só metadados: nunca o conteúdo dos documentos nem os valores mascarados.</p>
    </div>
    <a class="btn" href="/admin/audit.csv<?= $qs !== '' ? '?' . V::e($qs) : '' ?>">Exportar CSV</a>
  </div>

  <section class="card">
    <form class="formbar auditfilter" method="get" action="/admin/audit">
      <div class="field"><label for="fu">Pessoa</label>
        <select id="fu" name="u"><option value="0">Todas</option>
          <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= (int) $f['u'] === (int) $u['id'] ? 'selected' : '' ?>><?= V::e($u['email']) ?></option><?php endforeach; ?>
        </select></div>
      <div class="field"><label for="fp">Projeto</label>
        <select id="fp" name="p"><option value="0">Todos</option>
          <?php foreach ($projects as $p): ?><option value="<?= (int) $p['id'] ?>" <?= (int) $f['p'] === (int) $p['id'] ? 'selected' : '' ?>><?= V::e($p['name']) ?></option><?php endforeach; ?>
        </select></div>
      <div class="field"><label for="fa">Ação</label>
        <select id="fa" name="a"><option value="">Todas</option>
          <?php foreach ($actions as $a): ?><option value="<?= V::e($a) ?>" <?= $f['a'] === $a ? 'selected' : '' ?>><?= V::e($a) ?></option><?php endforeach; ?>
        </select></div>
      <div class="field"><label for="fde">De</label><input type="date" id="fde" name="de" value="<?= V::e($f['de']) ?>"></div>
      <div class="field"><label for="fate">Até</label><input type="date" id="fate" name="ate" value="<?= V::e($f['ate']) ?>"></div>
      <div class="actions"><button class="btn primary" type="submit">Filtrar</button><a class="btn" href="/admin/audit">Limpar</a></div>
    </form>
  </section>

  <section class="card list-card">
    <div class="card-h"><h2>Registo</h2><span class="muted small"><?= V::num($total) ?> registo(s)<?= $pages > 1 ? ' · página ' . $page . ' de ' . $pages : '' ?></span></div>
    <div class="tbl-wrap">
    <?php if (!$rows): ?><div class="empty">Sem registos com estes filtros.</div><?php else: ?>
      <table class="tbl audittbl">
        <thead><tr><th>Data (UTC)</th><th>Ação</th><th>Pessoa</th><th>Projeto</th><th>IP</th><th>Detalhe</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $rule = Alerts::ruleFor($r['action']); ?>
          <tr>
            <td class="mono small nowrap"><?= V::e($r['created_at']) ?></td>
            <td><span class="pill <?= $rule ? 'warn' : 'grey' ?>"><?= V::e($r['action']) ?></span></td>
            <td><?= $r['email'] ? V::e($r['email']) : '<span class="muted">—</span>' ?></td>
            <td><?= $r['project_id'] ? V::e($r['project_name'] ?? ('#' . $r['project_id'] . ' (apagado)')) : '<span class="muted">—</span>' ?></td>
            <td class="mono small"><?= $r['ip'] !== null ? V::e((string) @inet_ntop($r['ip'])) : '' ?></td>
            <td class="mono small detail"><?= $r['detail'] ? V::e(mb_strimwidth((string) $r['detail'], 0, 160, '…')) : '' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    </div>
    <?php if ($pages > 1): ?>
      <div class="card-b actions pager">
        <?php if ($page > 1): ?><a class="btn sm" href="?<?= V::e(http_build_query(array_merge(array_filter($f), ['pg' => $page - 1]))) ?>">Anterior</a><?php endif; ?>
        <?php if ($page < $pages): ?><a class="btn sm" href="?<?= V::e(http_build_query(array_merge(array_filter($f), ['pg' => $page + 1]))) ?>">Seguinte</a><?php endif; ?>
      </div>
    <?php endif; ?>
  </section>

  <section class="card" id="alertas">
    <div class="card-h"><h2>Alertas</h2><?= $mailOk ? '' : '<span class="pill warn">email por configurar ([mail] no app.ini): os alertas ficam só aqui</span>' ?></div>
    <form class="card-b" method="post" action="/admin/alerts">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
      <p class="muted small">Um alerta dispara quando a mesma pessoa chega ao limite numa hora (0 = desligado). No máximo um alerta por tipo e pessoa por hora. Nunca impede a ação.</p>
      <div class="alertgrid">
        <?php foreach (Alerts::RULES as $r => $x): ?>
          <div class="field"><label for="t_<?= $r ?>"><?= V::e($x['label']) ?> por hora</label>
            <input type="number" id="t_<?= $r ?>" name="t_<?= $r ?>" min="0" step="1" value="<?= (int) $thresholds[$r] ?>"></div>
        <?php endforeach; ?>
      </div>
      <div class="field"><label for="aemails">Enviar para (separados por vírgulas)</label>
        <input type="text" id="aemails" name="emails" value="<?= V::e($alertEmails) ?>" placeholder="vazio = todos os administradores">
        <span class="hint">Agora: <?= V::e(implode(', ', $recipients) ?: '—') ?></span></div>
      <div class="actions form-end"><button class="btn primary" type="submit">Guardar alertas</button></div>
    </form>
    <div class="tbl-wrap">
    <?php if (!$alertsList): ?><div class="empty">Sem alertas nos últimos 30 dias.</div><?php else: ?>
      <table class="tbl">
        <thead><tr><th>Data (UTC)</th><th>Tipo</th><th>Pessoa</th><th>Projeto</th><th class="num">Na hora</th><th class="num">Limite</th><th>Email</th></tr></thead>
        <tbody>
        <?php foreach ($alertsList as $a): ?>
          <tr>
            <td class="mono small"><?= V::e($a['created_at']) ?></td>
            <td><?= V::e(Alerts::RULES[$a['rule']]['label'] ?? $a['rule']) ?></td>
            <td><?= $a['email'] ? V::e($a['email']) : '<span class="muted">sem conta</span>' ?></td>
            <td><?= $a['project_name'] ? V::e($a['project_name']) : '<span class="muted">—</span>' ?></td>
            <td class="num"><?= V::num($a['count']) ?></td>
            <td class="num"><?= V::num($a['threshold']) ?></td>
            <td><?= (int) $a['emailed'] ? '<span class="pill ok">enviado</span>' : '<span class="pill grey">não</span>' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    </div>
  </section>
</main>
