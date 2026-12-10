<?php
/** IDDMask v2.0.0 — definições do projeto */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
use IDDMask\Text;
$pid = (int) $project['id'];
// predefinição = todos os tipos menos os que retiram contexto (igual ao DEFAULT_TYPES do serviço NLP)
$defaultTypes = array_values(array_diff(Text::TYPES, ['ORGANIZACAO', 'LOCAL', 'TERMO']));
$active = $types ?: $defaultTypes;
?>
<main class="main">
  <div class="page-head">
    <div>
      <div class="crumbs"><a href="/">Projetos</a> / <a href="/p/<?= $pid ?>"><?= V::e($project['name']) ?></a></div>
      <h1>Definições do projeto</h1>
    </div>
    <div class="actions"><a class="btn" href="/p/<?= $pid ?>">Voltar ao projeto</a></div>
  </div>

  <form method="post" action="/p/<?= $pid ?>/settings" class="grid2">
    <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
    <section class="card">
      <div class="card-h"><h2>Geral</h2></div>
      <div class="card-b">
        <div class="field"><label for="name">Nome</label><input type="text" id="name" name="name" value="<?= V::e($project['name']) ?>" required></div>
        <div class="field"><label for="description">Descrição</label><input type="text" id="description" name="description" value="<?= V::e($project['description']) ?>"></div>
        <div class="field">
          <label for="instructions">Instruções para a IA</label>
          <textarea id="instructions" name="instructions" rows="6"><?= V::e($project['instructions']) ?></textarea>
          <span class="hint">Não são mascaradas: não escreva aqui dados pessoais.</span>
        </div>
        <label class="check"><input type="checkbox" name="review_required" value="1" <?= (int) $project['review_required'] ? 'checked' : '' ?>> Rever as entidades de cada documento antes de indexar</label>
        <?php $llmOk = !empty($llm['model']) && !empty($llm['present']); ?>
        <label class="check"><input type="checkbox" name="llm_check" value="1" <?= (int) ($project['llm_check'] ?? 0) ? 'checked' : '' ?> <?= $llmOk || (int) ($project['llm_check'] ?? 0) ? '' : 'disabled' ?>>
          Verificação adicional com o modelo local<?= $llmOk ? ' (' . V::e($llm['model']) . ')' : '' ?></label>
        <p class="hint small muted"><?= $llmOk
            ? 'Um modelo de linguagem no próprio servidor relê cada página e aponta nomes, empresas e referências que as regras falharam (aparecem na revisão como «modelo local»). Nada sai do servidor. Torna o processamento bastante mais lento.'
            : 'Indisponível: o servidor não tem um modelo local instalado. O administrador pode instalá-lo com install.sh --llm-model qwen2.5:7b.' ?></p>
      </div>
    </section>

    <section class="card">
      <div class="card-h"><h2>IA e custos</h2></div>
      <div class="card-b">
        <div class="field">
          <label for="default_model">Modelo das conversas</label>
          <?php $byProv = [];
          foreach ($models as $mm) { $byProv[$mm['provider']][] = $mm['model']; }
          $known = array_merge(['auto'], array_column($models, 'model')); ?>
          <select id="default_model" name="default_model">
            <option value="auto" <?= $project['default_model'] === 'auto' ? 'selected' : '' ?>>auto (Anthropic: escolhe por pergunta)</option>
            <?php foreach ($byProv as $pv => $list): ?>
              <optgroup label="<?= V::e(\IDDMask\Providers::label($pv)) ?>">
                <?php foreach ($list as $mid): ?><option value="<?= V::e($mid) ?>" <?= $project['default_model'] === $mid ? 'selected' : '' ?>><?= V::e($mid) ?></option><?php endforeach; ?>
              </optgroup>
            <?php endforeach; ?>
            <?php if (!in_array($project['default_model'], $known, true)): ?><option value="<?= V::e($project['default_model']) ?>" selected><?= V::e($project['default_model']) ?> (atual)</option><?php endif; ?>
          </select>
          <span class="hint">«auto»: escolhe por pergunta (Haiku para perguntas diretas, Sonnet no geral, Opus para análise exigente) e mantém o mesmo modelo até ao fim de cada conversa, para não perder a cache. Cada pessoa usa a sua chave do fornecedor do modelo escolhido. A lista de modelos é gerida pelo administrador (Modelos e preços).</span>
        </div>
        <div class="field">
          <label for="batch_model">Modelo da análise em massa</label>
          <select id="batch_model" name="batch_model">
            <?php $bm = $byProv['anthropic'] ?? []; if (!in_array($project['batch_model'], $bm, true)) { array_unshift($bm, $project['batch_model']); } ?>
            <?php foreach ($bm as $mid): ?><option value="<?= V::e($mid) ?>" <?= $project['batch_model'] === $mid ? 'selected' : '' ?>><?= V::e($mid) ?></option><?php endforeach; ?>
          </select>
          <span class="hint">Só modelos da Anthropic (Batch API, metade do preço). Extrair metadados é uma tarefa simples: o Haiku chega e é o mais barato.</span>
        </div>
        <div class="field">
          <label for="cache_ttl">Duração da cache da Anthropic</label>
          <select id="cache_ttl" name="cache_ttl">
            <option value="5m" <?= $project['cache_ttl'] === '5m' ? 'selected' : '' ?>>5 minutos (escrita a 1,25×)</option>
            <option value="1h" <?= $project['cache_ttl'] === '1h' ? 'selected' : '' ?>>1 hora (escrita a 2×) — para sessões longas com pausas</option>
          </select>
        </div>
        <div class="field">
          <label for="full_doc_words">Enviar documentos inteiros até (palavras)</label>
          <input type="number" id="full_doc_words" name="full_doc_words" min="0" step="1000" value="<?= (int) $project['full_doc_words'] ?>">
          <span class="hint">Abaixo deste total, a IA recebe os documentos do âmbito completos e em cache (respostas mais completas, perguntas seguintes baratas). Acima, recebe só os excertos mais relevantes.</span>
        </div>
      </div>
    </section>

    <section class="card span2">
      <div class="card-h"><h2>O que mascarar e o que pode sair</h2></div>
      <?php $pol = \IDDMask\Policies::of($project); ?>
      <div class="tbl-wrap">
        <table class="tbl typestbl">
          <thead><tr><th>Tipo de dado</th><th>Detetar</th><th>Ao enviar à IA</th><th>Tipo de dado</th><th>Detetar</th><th>Ao enviar à IA</th></tr></thead>
          <tbody>
          <?php $list = array_values(array_filter(Text::TYPES, static fn($t) => $t !== 'TERMO')); $half = (int) ceil(count($list) / 2);
          for ($i = 0; $i < $half; $i++): ?>
            <tr>
            <?php foreach ([$list[$i], $list[$i + $half] ?? null] as $t): if ($t === null) { echo '<td></td><td></td><td></td>'; continue; } ?>
              <td class="name"><?= V::e(V::TYPES[$t]) ?></td>
              <td><label class="check"><input type="checkbox" name="types[]" value="<?= $t ?>" <?= in_array($t, $active, true) ? 'checked' : '' ?> aria-label="Detetar <?= V::e(V::TYPES[$t]) ?>"></label></td>
              <td><select name="pol[<?= $t ?>]" aria-label="Política para <?= V::e(V::TYPES[$t]) ?>">
                <?php foreach (\IDDMask\Policies::ACTIONS as $a => $lbl): ?><option value="<?= $a ?>" <?= ($pol[$t] ?? 'mask') === $a ? 'selected' : '' ?>><?= V::e($lbl) ?></option><?php endforeach; ?>
              </select></td>
            <?php endforeach; ?>
            </tr>
          <?php endfor; ?>
          </tbody>
        </table>
      </div>
      <div class="card-b">
        <dl class="polhelp">
          <dt>Mascarar</dt><dd>sai como marcador reversível (<span class="tok">[NIF_1]</span>); a resposta volta com o valor real.</dd>
          <dt>Remover</dt><dd>sai como [REMOVIDO]: a IA não sabe o valor nem se dois são o mesmo. Para dados que a IA não precisa de distinguir (segredos, cartões).</dd>
          <dt>Avisar</dt><dd>se aparecer na pergunta, pede confirmação antes de enviar (sai mascarado).</dd>
          <dt>Bloquear</dt><dd>uma pergunta com este dado é recusada; nos documentos sai como [REMOVIDO].</dd>
        </dl>
        <p class="muted small">Organizações e locais estão desligados por omissão porque retiram contexto útil (ex.: «Autoridade Tributária», «Aveiro»). A deteção aplica-se aos documentos enviados a partir de agora (para os que já existem, use «Reprocessar documentos» abaixo); as políticas aplicam-se logo a tudo o que sair. Termos específicos: use as <a href="/rules">regras</a>.</p>
        <div class="actions form-end"><button class="btn primary" type="submit">Guardar definições</button></div>
      </div>
    </section>
  </form>

  <section class="card">
    <div class="card-h"><h2>Reprocessar documentos</h2></div>
    <form class="card-b js-confirm" data-confirm="Reprocessar todos os documentos do projeto? Ficam indisponíveis nas conversas até terminar." method="post" action="/p/<?= $pid ?>/reprocess">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
      <p class="muted small">Volta a extrair, detetar e indexar todos os documentos com os tipos, as regras e a pontuação atuais. Os marcadores mantêm-se (o mesmo valor continua a ser o mesmo <span class="tok">[TIPO_N]</span>), por isso as conversas anteriores continuam válidas. Não gasta tokens da Anthropic: tudo corre no servidor.</p>
      <?php if ((int) $project['review_required']): ?>
        <label class="check"><input type="checkbox" name="skip_review" value="1"> Indexar sem nova revisão (as exclusões feitas antes na revisão perdem-se, exceto as gravadas como regras)</label>
      <?php endif; ?>
      <div class="actions form-end"><button class="btn" type="submit">Reprocessar documentos</button></div>
    </form>
  </section>

  <?php if ($project['role'] === 'dono'): ?>
  <section class="card danger-zone">
    <div class="card-h"><h2>Apagar projeto</h2></div>
    <form class="card-b js-confirm" data-confirm="Apagar o projeto e TODOS os documentos, conversas e dados? Não há forma de recuperar." method="post" action="/p/<?= $pid ?>/delete">
      <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
      <p class="muted small">Apaga documentos, ficheiros cifrados, entidades, conversas e cache deste projeto. Irreversível.</p>
      <div class="row">
        <div class="field"><label for="confirm">Escreva o nome do projeto para confirmar</label><input type="text" id="confirm" name="confirm" autocomplete="off"></div>
        <div class="field grow0"><button class="btn danger" type="submit">Apagar projeto</button></div>
      </div>
    </form>
  </section>
  <?php endif; ?>
</main>
