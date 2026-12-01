<?php
/** IDDMask v1.4.0 — atualizações a partir do GitHub */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
$av = $u['available'];
$st = $u['status'];
$newer = $av['newer'] ?? [];
$state = $st['state'] ?? '';
$busy = in_array($state, ['running', 'rolling_back'], true) || $u['pending'];
$pill = ['ok' => ['Concluída', 'ok'], 'running' => ['Em curso', 'info'], 'rolling_back' => ['A reverter', 'warn'],
         'failed' => ['Falhou', 'err'], 'error' => ['Erro', 'err']][$state] ?? null;
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs"><a href="/admin">Administração</a></div><h1>Atualizações</h1></div>
    <div class="actions">
      <form class="inline" method="post" action="/admin/updates/check">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <button class="btn" type="submit" <?= $busy ? 'disabled' : '' ?>>Verificar agora</button>
      </form>
    </div>
  </div>

  <?php if (!$u['configured']): ?>
    <div class="flash error">As atualizações ainda não estão configuradas neste servidor. Corra uma vez <code>sudo ./install.sh</code> com a versão 1.4.0 ou superior.</div>
  <?php endif; ?>

  <div class="stats js-upd" data-busy="<?= $busy ? '1' : '0' ?>">
    <div class="stat"><span>Versão instalada</span><b>v<?= V::e($u['installed']) ?></b><span>&nbsp;</span></div>
    <div class="stat"><span>Mais recente no GitHub</span><b><?= V::e($av['latest'] ?? '—') ?: '—' ?></b>
      <span><?= isset($av['at']) ? 'verificado em ' . V::date(str_replace(['T', 'Z'], [' ', ''], (string) $av['at'])) : 'ainda não verificado' ?></span></div>
    <div class="stat"><span>Última operação</span><b class="h18"><?= $pill ? '<span class="pill ' . $pill[1] . '">' . $pill[0] . '</span>' : '—' ?></b>
      <span><?= V::e($st['message'] ?? ($u['pending'] ? 'Pedido em fila…' : '')) ?></span></div>
    <div class="stat"><span>Atualização automática</span><b class="h18"><?= $u['auto'] ? '<span class="pill ok">Ligada</span>' : '<span class="pill grey">Desligada</span>' ?></b>
      <span>de madrugada, só versões marcadas</span></div>
  </div>

  <?php if (!empty($av['error'])): ?><div class="flash error"><?= V::e($av['error']) ?></div><?php endif; ?>

  <div class="grid2">
    <section class="card">
      <div class="card-h"><h2>Versões novas</h2></div>
      <div class="card-b">
        <?php if (!$av): ?>
          <p class="muted">Clique em «Verificar agora» para consultar o GitHub.</p>
        <?php elseif (!$newer): ?>
          <p class="muted">A plataforma está na versão mais recente.</p>
        <?php else: ?>
          <?php foreach (array_reverse($newer) as $i => $n): ?>
            <div class="release">
              <div class="release-h">
                <b><?= V::e($n['tag']) ?></b>
                <span class="muted small"><?= V::e(substr((string) $n['date'], 0, 10)) ?></span>
                <?php if ($i === 0): ?>
                  <form class="inline js-confirm" data-confirm="Atualizar para <?= V::e($n['tag']) ?>? É feita uma cópia da base de dados e, se a instalação falhar, a versão atual é reposta. A plataforma pode ficar indisponível alguns minutos." method="post" action="/admin/updates/apply">
                    <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="tag" value="<?= V::e($n['tag']) ?>">
                    <button class="btn sm primary" type="submit" <?= $busy ? 'disabled' : '' ?>>Atualizar para <?= V::e($n['tag']) ?></button>
                  </form>
                <?php endif; ?>
              </div>
              <div class="masked release-notes"><?= V::e($n['notes']) ?></div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <section class="card">
      <div class="card-h"><h2>Configuração</h2></div>
      <div class="card-b">
        <form method="post" action="/admin/updates/auto">
          <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
          <label class="check"><input type="checkbox" name="auto" value="1" <?= $u['auto'] ? 'checked' : '' ?>> Instalar automaticamente novas versões (entre as 2h e as 6h)</label>
          <p class="muted small">Antes de cada atualização é feita uma cópia da base de dados. Se a instalação ou os testes finais falharem, a versão anterior é reposta automaticamente.</p>
          <div class="actions"><button class="btn sm" type="submit">Guardar</button></div>
        </form>
        <div class="sec mt12">
          <div class="label">Chave de deploy (só leitura)</div>
          <?php if ($u['deploy_key']): ?>
            <div class="masked"><?= V::e($u['deploy_key']) ?></div>
            <p class="muted small">Adicione-a em GitHub › naoavr/interface-ai › Settings › Deploy keys, <strong>sem</strong> «Allow write access». Só é preciso uma vez.</p>
          <?php else: ?>
            <p class="muted small">Ainda não foi criada (corra o install.sh).</p>
          <?php endif; ?>
        </div>
      </div>
    </section>
  </div>

  <section class="card">
    <div class="card-h"><h2>Registo</h2></div>
    <div class="card-b"><div class="masked log"><?= $u['log'] !== '' ? V::e($u['log']) : 'Sem registos.' ?></div></div>
  </section>
</main>
