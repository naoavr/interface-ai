<?php
/** IDDMask v2.2.0 — conta e consumo (a chave, a palavra-passe e a verificação em dois passos estão em Acesso e segurança) */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
$tot = ['requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'cache_read_tokens' => 0, 'cache_creation_tokens' => 0, 'local_cache_hits' => 0, 'cost_usd' => 0.0];
foreach ($usage as $r) {
    foreach ($tot as $k => $v) {
        $tot[$k] += (float) $r[$k];
    }
}
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs"><?= V::e($user['email']) ?></div><h1>Conta e consumo</h1></div>
    <a class="btn" href="/account/security">Acesso e segurança</a>
  </div>
  <div class="stats">
    <div class="stat"><span>Pedidos este mês</span><b><?= V::num($tot['requests']) ?></b><span><?= V::num($tot['local_cache_hits']) ?> respondidos pela cache local</span></div>
    <div class="stat"><span>Tokens de entrada</span><b><?= V::num($tot['input_tokens']) ?></b><span>+ <?= V::num($tot['cache_creation_tokens']) ?> escritos na cache</span></div>
    <div class="stat"><span>Lidos da cache</span><b><?= V::num($tot['cache_read_tokens']) ?></b><span>cobrados a cerca de 10%</span></div>
    <div class="stat"><span>Custo estimado este mês</span><b>US$ <?= V::num($limits['spent'], 2) ?></b>
      <?php if ($limits['limit'] !== null): ?>
        <meter class="limitbar" min="0" max="<?= V::e((string) max(0.01, $limits['limit'])) ?>" low="<?= V::e((string) ($limits['limit'] * $limits['warn_pct'] / 100)) ?>" high="<?= V::e((string) ($limits['limit'] * 0.999)) ?>" optimum="0" value="<?= V::e((string) $limits['spent']) ?>"></meter>
        <span><?= $limits['blocked'] ? 'Limite atingido — ' : '' ?><?= V::num((int) $limits['pct']) ?>% do limite de US$ <?= V::num($limits['limit'], 2) ?></span>
      <?php else: ?>
        <span>sem limite mensal definido</span>
      <?php endif; ?>
    </div>
  </div>

  <section class="card tbl-wrap">
    <div class="card-h"><h2>Consumo por dia este mês</h2></div>
    <?php if (!$usage): ?><div class="empty">Ainda sem pedidos este mês.</div><?php else: ?>
    <table class="tbl">
      <thead><tr><th>Dia</th><th>Projeto</th><th>Modelo</th><th>Chave</th><th class="num">Pedidos</th><th class="num">Entrada</th><th class="num">Cache lida</th><th class="num">Cache escrita</th><th class="num">Saída</th><th class="num">US$</th></tr></thead>
      <tbody>
      <?php foreach ($usage as $r): ?>
        <tr>
          <td><?= V::e(date('d/m', strtotime((string) $r['day']))) ?></td>
          <td><?= V::e($projectNames[$r['project_id']] ?? '(apagado)') ?></td>
          <td class="mono"><?= V::e($r['model']) ?></td>
          <td><?= ['own' => 'própria', 'platform' => 'plataforma', 'none' => 'cache local', 'local' => 'servidor local'][$r['key_source']] ?? V::e($r['key_source']) ?></td>
          <td class="num"><?= V::num($r['requests']) ?></td>
          <td class="num"><?= V::num($r['input_tokens']) ?></td>
          <td class="num"><?= V::num($r['cache_read_tokens']) ?></td>
          <td class="num"><?= V::num($r['cache_creation_tokens']) ?></td>
          <td class="num"><?= V::num($r['output_tokens']) ?></td>
          <td class="num"><?= V::num($r['cost_usd'], 4) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </section>

</main>
