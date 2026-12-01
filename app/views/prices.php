<?php
/** IDDMask v1.5.0 — preços dos modelos (para calcular o custo de cada pedido) */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
$f = static fn($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs"><a href="/admin">Administração</a></div><h1>Preços dos modelos</h1></div>
  </div>

  <p class="muted small">Valores em USD por milhão de tokens, usados para estimar o custo de cada pedido em «Conta e consumo». Os multiplicadores aplicam-se ao preço de entrada. Vêm pré-preenchidos com a tabela oficial de dezembro de 2026; confirme em platform.claude.com › Pricing quando houver alterações. A Anthropic fatura sempre pelos seus próprios valores.</p>

  <form method="post" action="/admin/prices" class="card tbl-wrap">
    <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
    <table class="tbl prices">
      <thead><tr>
        <th>Modelo</th><th class="num">Entrada</th><th class="num">Saída</th><th class="num">Cache 5 min</th><th class="num">Cache 1 h</th>
        <th class="num">Leitura cache</th><th class="num">Batch</th><th class="act">Apagar</th>
      </tr></thead>
      <tbody>
      <?php foreach ($prices as $p): $m = V::e($p['model']); ?>
        <tr>
          <td class="name mono"><?= $m ?></td>
          <td class="num"><input type="text" inputmode="decimal" name="p[<?= $m ?>][in]" value="<?= $f($p['input_per_mtok']) ?>" aria-label="Entrada"></td>
          <td class="num"><input type="text" inputmode="decimal" name="p[<?= $m ?>][out]" value="<?= $f($p['output_per_mtok']) ?>" aria-label="Saída"></td>
          <td class="num"><input type="text" inputmode="decimal" name="p[<?= $m ?>][cw]" value="<?= $f($p['cache_write_mult']) ?>" aria-label="Escrita cache 5 min (×)"></td>
          <td class="num"><input type="text" inputmode="decimal" name="p[<?= $m ?>][cw1h]" value="<?= $f($p['cache_write_1h_mult']) ?>" aria-label="Escrita cache 1 h (×)"></td>
          <td class="num"><input type="text" inputmode="decimal" name="p[<?= $m ?>][cr]" value="<?= $f($p['cache_read_mult']) ?>" aria-label="Leitura cache (×)"></td>
          <td class="num"><input type="text" inputmode="decimal" name="p[<?= $m ?>][batch]" value="<?= $f($p['batch_mult']) ?>" aria-label="Batch (×)"></td>
          <td class="act"><label class="check"><input type="checkbox" name="p[<?= $m ?>][delete]" value="1" aria-label="Apagar <?= $m ?>"></label></td>
        </tr>
      <?php endforeach; ?>
        <tr>
          <td><input type="text" name="new_model" placeholder="Novo modelo (ID da API)" aria-label="Novo modelo"></td>
          <td class="num"><input type="text" inputmode="decimal" name="new_in" placeholder="0" aria-label="Entrada do novo modelo"></td>
          <td class="num"><input type="text" inputmode="decimal" name="new_out" placeholder="0" aria-label="Saída do novo modelo"></td>
          <td colspan="5" class="muted small">Multiplicadores por omissão: 1,25 · 2 · 0,1 · 0,5 (editáveis depois)</td>
        </tr>
      </tbody>
    </table>
    <div class="card-b actions form-end"><button class="btn primary" type="submit">Guardar preços</button></div>
  </form>
  <p class="muted small">Nota: o Haiku 5.5 custa mais em pedidos com mais de 100 000 tokens. Esta tabela usa o preço normal, por isso o custo desses pedidos fica subestimado.</p>
</main>
