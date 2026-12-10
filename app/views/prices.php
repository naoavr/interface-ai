<?php
/** IDDMask v2.3.0 — modelos disponíveis e preços (fornecedor de cada modelo e custo de cada pedido) */
defined('IDDMASK') || exit;
use IDDMask\Providers as P;
use IDDMask\Web\View as V;
$f = static fn($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
?>
<main class="main">
  <div class="page-head">
    <div>
      <div class="crumbs"><a href="/admin">Administração</a></div>
      <h1>Modelos e preços</h1>
      <p class="lead">Os modelos desta lista são os que aparecem nas definições dos projetos. Valores em USD por milhão de tokens, usados para estimar o custo de cada pedido e aplicar os limites de gasto. Os multiplicadores aplicam-se ao preço de entrada. Cada fornecedor fatura pelos seus próprios valores: confirme-os na página de preços de cada um.</p>
    </div>
  </div>

  <section class="card list-card">
    <div class="card-h"><h2>Fornecedores neste servidor</h2></div>
    <div class="tbl-wrap">
      <table class="tbl">
        <thead><tr><th>Fornecedor</th><th>Endereço</th><th>Chave da plataforma</th><th class="num">Modelos</th></tr></thead>
        <tbody>
        <?php foreach ($providers as $id => $pv): ?>
          <tr>
            <td class="name"><?= V::e(P::label($id)) ?></td>
            <td class="mono small"><?= $pv['url'] !== '' ? V::e($pv['url']) : '<span class="muted">não configurado (app.ini › [local] api_url)</span>' ?></td>
            <td><?php if ($id === 'local'): ?><span class="muted">não precisa</span>
                <?php else: ?><?= $pv['platform'] ? '<span class="pill ok">configurada</span>' : '<span class="pill grey">não</span>' ?><?php endif; ?></td>
            <td class="num"><?= V::num($pv['models']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="muted small formbar-note">As chaves da plataforma e os endereços ficam no app.ini, numa secção por fornecedor ([openai], [gemini], [mistral], [local]). Sem chave da plataforma, cada pessoa usa a sua em Acesso e segurança. O servidor local não tem custo nem conta para os limites.</p>
  </section>

  <form method="post" action="/admin/prices" class="card tbl-wrap">
    <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
    <table class="tbl prices">
      <thead><tr>
        <th>Modelo</th><th>Fornecedor</th><th class="num">Entrada</th><th class="num">Saída</th><th class="num">Cache 5 min</th><th class="num">Cache 1 h</th>
        <th class="num">Leitura cache</th><th class="num">Batch</th><th class="act">Apagar</th>
      </tr></thead>
      <tbody>
      <?php foreach ($prices as $p): $m = V::e($p['model']); ?>
        <tr>
          <td class="name mono"><?= $m ?></td>
          <td><select name="p[<?= $m ?>][provider]" aria-label="Fornecedor de <?= $m ?>">
            <?php foreach (P::ALL as $id => $x): ?><option value="<?= $id ?>" <?= $p['provider'] === $id ? 'selected' : '' ?>><?= V::e($x['label']) ?></option><?php endforeach; ?>
          </select></td>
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
          <td><select name="new_provider" aria-label="Fornecedor do novo modelo">
            <?php foreach (P::ALL as $id => $x): ?><option value="<?= $id ?>"><?= V::e($x['label']) ?></option><?php endforeach; ?>
          </select></td>
          <td class="num"><input type="text" inputmode="decimal" name="new_in" placeholder="0" aria-label="Entrada do novo modelo"></td>
          <td class="num"><input type="text" inputmode="decimal" name="new_out" placeholder="0" aria-label="Saída do novo modelo"></td>
          <td colspan="5" class="muted small">Anthropic: multiplicadores 1,25 · 2 · 0,1 · 0,5. Outros: 1 · 1 · 1 · 1 (sem desconto até os editar). Servidor local: custo 0.</td>
        </tr>
      </tbody>
    </table>
    <div class="card-b actions form-end"><button class="btn primary" type="submit">Guardar preços</button></div>
  </form>
  <p class="muted small">O ID do modelo é exatamente o que a API do fornecedor espera (ex.: no servidor local, o nome que aparece em «ollama list»). Só os modelos da Anthropic servem para a análise em massa (Batch API). O Haiku 5.5 custa mais em pedidos com mais de 100 000 tokens; esta tabela usa o preço normal.</p>
</main>
