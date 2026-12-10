<?php
/** IDDMask v1.8.0 — conta: chave API, palavra-passe, consumo e limite de gasto */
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
  </div>

  <h2 class="sec-title">Consumo deste mês</h2>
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
          <td><?= ['own' => 'própria', 'platform' => 'plataforma', 'none' => 'cache local'][$r['key_source']] ?? V::e($r['key_source']) ?></td>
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

  <h2 class="sec-title">Acesso e segurança</h2>
  <div class="grid3">
    <section class="card">
      <div class="card-h"><h2>Chave da API Anthropic</h2>
        <?php if ($user['has_own_key']): ?><span class="pill ok">Chave própria ativa</span>
        <?php elseif ((int) $user['allow_platform_key'] && $platformAvailable): ?><span class="pill info">A usar a chave da plataforma</span>
        <?php else: ?><span class="pill warn">Sem chave</span><?php endif; ?>
      </div>
      <div class="card-b">
        <?php if ($user['has_own_key']): ?>
          <p>Chave terminada em <span class="mono"><?= V::e($user['anthropic_key_hint']) ?></span>, guardada em <?= V::date($user['anthropic_key_set_at']) ?>.</p>
        <?php endif; ?>
        <p class="muted small">A chave fica cifrada no servidor e só é usada nos seus pedidos. Os custos são faturados pela Anthropic na conta dessa chave. Crie uma chave em console.anthropic.com.</p>
        <form method="post" action="/account/key">
          <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
          <div class="field">
            <label for="api_key"><?= $user['has_own_key'] ? 'Substituir por outra chave' : 'A sua chave' ?></label>
            <input type="password" id="api_key" name="api_key" placeholder="sk-ant-…" autocomplete="off" required>
          </div>
          <div class="actions"><button class="btn primary" type="submit">Validar e guardar</button></div>
        </form>
        <?php if ($user['has_own_key']): ?>
          <form class="js-confirm mt12" data-confirm="Remover a chave? Os pedidos à IA deixam de funcionar até adicionar outra." method="post" action="/account/key">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="remove" value="1">
            <button class="btn danger sm" type="submit">Remover chave</button>
          </form>
        <?php endif; ?>
      </div>
    </section>

    <section class="card">
      <div class="card-h"><h2>Verificação em dois passos</h2>
        <?= $user['totp_enabled_at'] ? '<span class="pill ok">Ativa</span>' : '<span class="pill warn">Desligada</span>' ?></div>
      <div class="card-b">
        <?php if (!$user['totp_enabled_at']): ?>
          <p class="muted small">Além da palavra-passe, pede um código da aplicação de autenticação do telemóvel. Recomendado: os documentos são confidenciais.</p>
          <a class="btn primary" href="/account/2fa">Ativar</a>
        <?php else: ?>
          <p class="small">Ativa desde <?= V::date($user['totp_enabled_at']) ?> · <?= (int) $codesLeft ?> código(s) de recuperação por usar.</p>
          <form class="inline-fields mt12" method="post" action="/account/2fa/codes">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
            <input type="text" name="code" inputmode="numeric" placeholder="Código atual" aria-label="Código atual" autocomplete="one-time-code" required>
            <button class="btn sm" type="submit">Gerar novos códigos de recuperação</button>
          </form>
          <form class="inline-fields mt12 js-confirm" data-confirm="Desligar a verificação em dois passos?" method="post" action="/account/2fa/disable">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
            <input type="password" name="password" placeholder="Palavra-passe" aria-label="Palavra-passe" autocomplete="current-password" required>
            <input type="text" name="code" inputmode="numeric" placeholder="Código" aria-label="Código" autocomplete="one-time-code" required>
            <button class="btn sm danger" type="submit">Desligar</button>
          </form>
        <?php endif; ?>
      </div>
    </section>

    <section class="card">
      <div class="card-h"><h2>Palavra-passe</h2></div>
      <form class="card-b" method="post" action="/account/password">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <div class="field"><label for="current">Atual</label><input type="password" id="current" name="current" autocomplete="current-password" required></div>
        <div class="field"><label for="new">Nova (mínimo 10 caracteres)</label><input type="password" id="new" name="new" minlength="10" autocomplete="new-password" required></div>
        <div class="field"><label for="confirmpw">Repetir</label><input type="password" id="confirmpw" name="confirm" minlength="10" autocomplete="new-password" required></div>
        <div class="actions"><button class="btn" type="submit">Alterar palavra-passe</button></div>
      </form>
    </section>
  </div>
</main>
