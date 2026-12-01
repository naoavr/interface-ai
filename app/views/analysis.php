<?php
/** IDDMask v1.5.0 — análise em massa (Batch API) e consulta de metadados sem tokens */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
$pid = (int) $project['id'];
$running = array_filter($batches, static fn($b) => in_array($b['status'], ['submitted', 'in_progress', 'ended'], true));
$stLabel = ['submitted' => ['Enviado', 'info'], 'in_progress' => ['A processar', 'info'], 'ended' => ['A importar', 'info'],
            'imported' => ['Concluído', 'ok'], 'error' => ['Erro', 'err'], 'canceled' => ['Cancelado', 'grey'], 'draft' => ['Rascunho', 'grey']];
$folderNames = array_column($folders, 'path', 'id');
$scopeLabel = static function (?string $json) use ($folderNames): string {
    $s = $json ? json_decode($json, true) : null;
    if (!$s || ($s['folder_id'] ?? null) === null) {
        return 'Projeto todo';
    }
    return (int) $s['folder_id'] === 0 ? 'Raiz' : ($folderNames[(int) $s['folder_id']] ?? 'Pasta');
};
$fmt = static fn($d) => $d ? date('d/m/Y', strtotime($d)) : '';
?>
<main class="main">
  <div class="page-head">
    <div>
      <div class="crumbs"><a href="/">Projetos</a> / <a href="/p/<?= $pid ?>"><?= V::e($project['name']) ?></a></div>
      <h1>Análise e metadados</h1>
    </div>
    <div class="actions"><a class="btn" href="/p/<?= $pid ?>">Voltar ao projeto</a><a class="btn primary" href="/p/<?= $pid ?>/chat">Perguntar ao projeto</a></div>
  </div>

  <div class="grid2">
    <section class="card">
      <div class="card-h"><h2>Nova análise em massa</h2><span class="pill ok">−50% (Batch API)</span></div>
      <form class="card-b js-confirm" data-confirm="Enviar todos os documentos prontos do âmbito para análise? O custo é cobrado na chave Anthropic da sua conta, com 50% de desconto." method="post" action="/p/<?= $pid ?>/analysis">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <p class="muted small">A IA lê cada documento (só o texto mascarado) e extrai tipo, resumo, partes, datas, prazos e valores. Depois pode filtrar e pesquisar aqui sem gastar tokens. O resultado chega normalmente em menos de 1 hora (máximo 24 h).</p>
        <div class="row">
          <div class="field">
            <label for="folder_id">Âmbito</label>
            <select id="folder_id" name="folder_id">
              <option value="">Projeto todo (<?= V::num($ready) ?> documentos prontos)</option>
              <option value="0">Raiz do projeto</option>
              <?php foreach ($folders as $fo): ?><option value="<?= (int) $fo['id'] ?>" <?= $f['folder_id'] === (int) $fo['id'] ? 'selected' : '' ?>>Pasta <?= V::e($fo['path']) ?> (e subpastas)</option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label for="model">Modelo</label>
            <input type="text" id="model" name="model" value="<?= V::e($project['batch_model']) ?>" list="bmodels">
            <datalist id="bmodels"><?php foreach ($prices as $p): ?><option value="<?= V::e($p['model']) ?>"><?php endforeach; ?></datalist>
          </div>
        </div>
        <label class="check"><input type="checkbox" name="only_missing" value="1" checked> Só documentos ainda sem metadados</label>
        <div class="actions form-end"><button class="btn primary" type="submit" <?= $running ? 'disabled' : '' ?>>Enviar análise</button></div>
        <?php if ($running): ?><p class="muted small">Há uma análise em curso; aguarde que termine.</p><?php endif; ?>
      </form>
    </section>

    <section class="card tbl-wrap">
      <div class="card-h"><h2>Análises</h2></div>
      <?php if (!$batches): ?><div class="empty">Ainda não foi feita nenhuma análise.</div><?php else: ?>
      <table class="tbl">
        <thead><tr><th>#</th><th>Âmbito</th><th>Modelo</th><th class="num">Documentos</th><th>Estado</th><th class="num">US$</th><th class="act"></th></tr></thead>
        <tbody>
        <?php foreach ($batches as $b): [$l, $c] = $stLabel[$b['status']] ?? [$b['status'], 'grey']; ?>
          <tr>
            <td><?= (int) $b['id'] ?><div class="muted small"><?= V::date($b['created_at']) ?></div></td>
            <td><?= V::e($scopeLabel($b['scope'])) ?></td>
            <td class="mono small"><?= V::e($b['model']) ?></td>
            <td class="num"><?= V::num($b['request_count']) ?><?php if ($b['status'] === 'imported'): ?><div class="muted small"><?= V::num($b['succeeded']) ?> ok<?= (int) $b['failed'] ? ' · ' . V::num($b['failed']) . ' falharam' : '' ?></div><?php endif; ?></td>
            <td><span class="pill <?= $c ?>"><?= $l ?></span><?php if ($b['error_msg']): ?><div class="muted small"><?= V::e($b['error_msg']) ?></div><?php endif; ?></td>
            <td class="num"><?= (float) $b['cost_usd'] > 0 ? V::num($b['cost_usd'], 4) : '—' ?></td>
            <td class="act">
              <?php if (in_array($b['status'], ['submitted', 'in_progress'], true)): ?>
                <form class="inline js-confirm" data-confirm="Cancelar esta análise?" method="post" action="/b/<?= (int) $b['id'] ?>/cancel">
                  <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="btn sm" type="submit">Cancelar</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </section>
  </div>

  <section class="card">
    <div class="card-h"><h2>Metadados (consulta local, 0 tokens)</h2><span class="muted small"><?= V::num(count($rows)) ?> documento(s)</span></div>
    <form class="card-b filters" method="get" action="/p/<?= $pid ?>/analysis">
      <div class="field"><label for="ff">Pasta</label>
        <select id="ff" name="f"><option value="">Todas</option><?php foreach ($folders as $fo): ?><option value="<?= (int) $fo['id'] ?>" <?= $f['folder_id'] === (int) $fo['id'] ? 'selected' : '' ?>><?= V::e($fo['path']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="tipo">Tipo</label>
        <select id="tipo" name="tipo"><option value="">Todos</option><?php foreach ($types as $t): ?><option value="<?= V::e($t) ?>" <?= $f['tipo'] === $t ? 'selected' : '' ?>><?= V::e($t) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="de">Datas/prazos de</label><input type="date" id="de" name="de" value="<?= V::e($f['data_de']) ?>"></div>
      <div class="field"><label for="ate">até</label><input type="date" id="ate" name="ate" value="<?= V::e($f['data_ate']) ?>"></div>
      <div class="field"><label for="vmin">Valor mínimo</label><input type="text" inputmode="decimal" id="vmin" name="vmin" value="<?= V::e($f['valor_min']) ?>"></div>
      <div class="field grow2"><label for="q">Contém</label><input type="text" id="q" name="q" value="<?= V::e($f['texto']) ?>" placeholder="nome, entidade, palavra…"></div>
      <div class="field grow0"><span class="lbl">&nbsp;</span><button class="btn" type="submit">Filtrar</button></div>
    </form>
    <div class="tbl-wrap">
      <?php if (!$rows): ?><div class="empty">Sem metadados<?= $batches ? ' para estes filtros' : ' — faça uma análise em massa primeiro' ?>.</div><?php else: ?>
      <table class="tbl meta">
        <thead><tr><th>Documento</th><th>Tipo e resumo</th><th>Partes</th><th>Datas e prazos</th><th>Valores</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td class="name"><?= V::e($r['name']) ?><div class="muted small"><?= V::e($r['folder'] ?? '—') ?></div></td>
            <td><b><?= V::e($r['tipo']) ?></b><div class="small"><?= V::e($r['resumo']) ?></div></td>
            <td class="small"><?= V::e(implode(' · ', $r['partes'])) ?></td>
            <td class="small">
              <?php foreach ($r['prazos'] as [$d, $desc]): ?><div><span class="pill warn"><?= $fmt($d) ?></span> <?= V::e($desc) ?></div><?php endforeach; ?>
              <?php foreach ($r['datas'] as [$d, $desc]): ?><div><span class="pill grey"><?= $fmt($d) ?></span> <?= V::e($desc) ?></div><?php endforeach; ?>
            </td>
            <td class="small"><?php foreach ($r['valores'] as [$v, $desc]): ?><div><b><?= V::num($v, 2) ?></b> <?= V::e($desc) ?></div><?php endforeach; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
  </section>
</main>
