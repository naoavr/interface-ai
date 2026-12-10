#!/usr/bin/env bash
# =====================================================================
# IDDMask v2.2.0 — teste de ponta a ponta (multi-utilizador, isolamento,
# mascaramento, cache). NÃO correr em produção: usa uma BD de teste.
#
# Requisitos: serviço NLP a correr, tests/e2e/fakes.py a correr
# (falsos Ollama e Anthropic), e um app.ini de teste com:
#   [anthropic] api_url = http://127.0.0.1:9911
#               platform_key = sk-ant-platform-xxxxxxxxxxxxxxxxxxxxxxxxxxxx
#   [db] … uma base de dados VAZIA
#   [app] batch_poll_delay = 0   (para o worker consultar o lote de imediato)
#   v2.3.0 (opcional; sem isto a secção de fornecedores é ignorada):
#   [openai] api_url = http://127.0.0.1:9912/v1     [local] api_url = http://127.0.0.1:9912/v1
#
# Uso: IDDMASK_CONFIG=/caminho/teste.ini FAKE_LOG=/caminho/anthropic.log tests/e2e/run.sh
# =====================================================================
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
export IDDMASK_SQL_DIR="${ROOT}/sql"
C="php ${ROOT}/app/cli/iddmask.php"
: "${IDDMASK_CONFIG:?defina IDDMASK_CONFIG}"
: "${FAKE_LOG:?defina FAKE_LOG (ficheiro de registo do fakes.py)}"
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
PASS=0; FAILS=0
ok()   { echo "  ok   $1"; PASS=$((PASS+1)); }
bad()  { echo "  FALHA $1"; FAILS=$((FAILS+1)); }
expect() { if echo "$2" | grep -q -- "$3"; then ok "$1"; else bad "$1 — obtido: ${2:0:200}"; fi; }

mkdir -p "$TMP/A/Contratos/2026" "$TMP/A/Faturas" "$TMP/B"
cat > "$TMP/A/Contratos/2026/contrato.txt" <<'TXT'
CONTRATO
Entre: Carlos Manuel Ribeiro, NIF 123456789, telemóvel 912 345 678.
O pagamento é feito para o IBAN PT50 0002 0123 1234 5678 9015 4, no prazo de 30 dias.
TXT
printf 'Cliente: Carlos Manuel Ribeiro, NIF 123456789. Email: carlos.ribeiro@exemplo.pt\n' > "$TMP/A/Faturas/fatura.txt"
printf 'Reunião com Joana Ferreira Lopes, telemóvel 936 111 222.\n' > "$TMP/B/notas.txt"

echo "== esquema"
expect "migrate" "$($C migrate 2>&1)" "1.2.0"

echo "== contas e chaves"
IDDMASK_SECRET=PalavraPasse123 $C user:add ana@teste.pt Ana >/dev/null
IDDMASK_SECRET=PalavraPasse123 $C user:add bruno@teste.pt Bruno >/dev/null
expect "chave inválida recusada" "$(IDDMASK_SECRET=sk-ant-invalida-xxxxxxxxxxxxxxxxxxxxxxxx $C user:key ana@teste.pt 2>&1)" "recusou"
expect "chave válida guardada" "$(IDDMASK_SECRET=sk-ant-valid-ana-xxxxxxxxxxxxxxxxxxxxxxxx $C user:key ana@teste.pt 2>&1)" "guardada"

echo "== projetos, pastas, deduplicação"
PA=$($C project:add ana@teste.pt "Projeto A" | grep -o '[0-9]\+')
PB=$($C project:add bruno@teste.pt "Projeto B" --no-review | grep -o '[0-9]\+')
$C doc:add ana@teste.pt "$PA" "$TMP/A/Contratos" >/dev/null
$C doc:add ana@teste.pt "$PA" "$TMP/A/Faturas" >/dev/null
expect "duplicado detetado" "$($C doc:add ana@teste.pt "$PA" "$TMP/A/Faturas/fatura.txt" --folder=Faturas)" "já existia"
$C doc:add bruno@teste.pt "$PB" "$TMP/B/notas.txt" >/dev/null
$C worker --once >/dev/null
DOCS=$($C doc:list ana@teste.pt "$PA")
expect "documentos da Ana em revisão" "$DOCS" "review"
expect "pasta Contratos/2026 criada" "$DOCS" "Contratos/2026"
D1=$(echo "$DOCS" | awk '/contrato/ {print $1}'); D2=$(echo "$DOCS" | awk '/fatura/ {print $1}')
expect "documento do Bruno pronto (sem revisão)" "$($C doc:list bruno@teste.pt "$PB")" "ready"

echo "== isolamento entre utilizadores"
expect "Bruno não vê documento da Ana" "$($C doc:review bruno@teste.pt "$D1" 2>&1)" "não encontrado"
expect "Bruno não lista projeto da Ana" "$($C doc:list bruno@teste.pt "$PA" 2>&1)" "não encontrado"
expect "Bruno não pergunta ao projeto da Ana" "$($C ask bruno@teste.pt "$PA" teste 2>&1)" "não encontrado"
expect "Bruno não confirma revisão da Ana" "$($C doc:confirm bruno@teste.pt "$D1" 2>&1)" "não encontrado"

echo "== revisão e indexação"
expect "revisão mostra NIF" "$($C doc:review ana@teste.pt "$D1")" "NIF"
$C doc:confirm ana@teste.pt "$D1" >/dev/null; $C doc:confirm ana@teste.pt "$D2" >/dev/null
$C worker --once >/dev/null
expect "documentos prontos" "$($C doc:list ana@teste.pt "$PA" | grep -c ready)" "2"

echo "== perguntas, chaves e cache"
R1=$($C ask ana@teste.pt "$PA" "Qual o IBAN do Carlos Manuel Ribeiro?")
expect "pergunta mascarada" "$R1" "\[PESSOA_1\]"
expect "resposta reidentificada" "$R1" "PT50 0002"
expect "usa chave própria" "$R1" "chave own"
expect "segunda vez: cache local" "$($C ask ana@teste.pt "$PA" "Qual o IBAN do Carlos Manuel Ribeiro?")" "CACHE LOCAL"
expect "outra pergunta: prompt cache lida" "$($C ask ana@teste.pt "$PA" "E o NIF?" | tail -1)" "cache lida [1-9]"
expect "Bruno sem chave é recusado" "$($C ask bruno@teste.pt "$PB" "Com quem?" 2>&1)" "Não tem chave"
$C user:platform bruno@teste.pt on >/dev/null
expect "Bruno com chave da plataforma" "$($C ask bruno@teste.pt "$PB" "Com quem?")" "chave platform"

echo "== nada de dados reais enviado à API"
LEAKS=$(python3 - "$FAKE_LOG" <<'PY'
import json, sys
n = 0
for l in open(sys.argv[1]):
    raw = json.dumps(json.loads(l)["body"], ensure_ascii=False)
    n += sum(w in raw for w in ["Ribeiro", "123456789", "PT50 0002", "912 345", "Joana", "936 111", "carlos.ribeiro"])
print(n)
PY
)
expect "zero valores reais nos pedidos" "$LEAKS" "^0$"

echo "== análise em massa (Batch API) e metadados"
expect "lote enviado" "$($C analysis ana@teste.pt "$PA" --all 2>&1)" "enviado"
$C worker --once >/dev/null
META=$($C meta ana@teste.pt "$PA")
expect "metadados importados (1 documento falha de propósito)" "$(echo "$META" | tail -1)" "1 documento"
expect "metadados reidentificados" "$META" "Carlos Manuel Ribeiro"
expect "filtro por prazo" "$($C meta ana@teste.pt "$PA" --de=2027-01-01 --ate=2027-12-31 | tail -1)" "1 documento"
expect "filtro sem resultados" "$($C meta ana@teste.pt "$PA" --de=2030-01-01 | tail -1)" "0 documento"
expect "lote sem dados reais" "$(python3 - "$FAKE_LOG" <<'PY'
import json, sys
n = 0
for l in open(sys.argv[1]):
    r = json.loads(l)
    if r.get("path") == "/v1/messages/batches":
        raw = json.dumps(r["body"], ensure_ascii=False)
        n += 1 if any(w in raw for w in ["Ribeiro", "123456789", "PT50 0002"]) else 0
print(n)
PY
)" "^0$"

echo "== modelo automático e resumo do histórico"
PC=$($C project:add ana@teste.pt "Projeto auto" --no-review --model=auto | grep -o '[0-9]\+')
$C doc:add ana@teste.pt "$PC" "$TMP/A/Contratos" >/dev/null; $C worker --once >/dev/null
R=$($C ask ana@teste.pt "$PC" "Qual o NIF do Carlos Manuel Ribeiro?")
CONV=$(echo "$R" | grep -o 'conversa [0-9]*' | grep -o '[0-9]*')
expect "pergunta direta vai para o modelo rápido" "$(python3 -c "import json;print([json.loads(l)['body'].get('model') for l in open('$FAKE_LOG')][-1])")" "claude-haiku-5-5"
$C ask ana@teste.pt "$PC" "Analisa os riscos deste contrato" --conv="$CONV" >/dev/null
expect "conversa mantém o modelo (cache)" "$(python3 -c "import json;print([json.loads(l)['body'].get('model') for l in open('$FAKE_LOG')][-1])")" "claude-haiku-5-5"
for i in $(seq 1 10); do $C ask ana@teste.pt "$PC" "Pergunta de seguimento número $i sobre o IBAN" --conv="$CONV" >/dev/null; done
expect "mensagens antigas resumidas" "$(grep -c 'Resume a conversa' "$FAKE_LOG")" "1"
expect "resumo enviado no pedido seguinte" "$(python3 -c "import json;b=[json.loads(l)['body'] for l in open('$FAKE_LOG')][-1];print(any('Resumo da parte anterior' in x['text'] for x in b['system']), len(b['messages']))")" "True 13"

echo "== v1.6.0: nomes em maiúsculas e apelidos sozinhos"
PN=$($C project:add ana@teste.pt "Projeto nomes" --no-review | grep -o '[0-9]\+')
printf 'CONTRATO DE ARRENDAMENTO\nSenhorio: RUI MANUEL TAVARES, NIF 123456789.\nO Tavares entrega as chaves. Assinado: TAVARES.\n' > "$TMP/nomes.txt"
$C doc:add ana@teste.pt "$PN" "$TMP/nomes.txt" >/dev/null; $C worker --once >/dev/null
RN=$($C ask ana@teste.pt "$PN" "Quem entrega as chaves, o Tavares?")
expect "apelido sozinho tem o marcador do nome completo" "$RN" "\[PESSOA_1\]"
expect "nenhum Tavares enviado à API" "$(grep -c -i 'tavares' "$FAKE_LOG")" "^0$"

echo "== v1.6.0: formatos antigos (LibreOffice)"
if command -v soffice >/dev/null; then
  printf 'Ata. Presente: Sofia Marques Duarte, telemóvel 934 555 666.\n' > "$TMP/ata.txt"
  soffice "-env:UserInstallation=file://$TMP/lo" --headless --convert-to doc --outdir "$TMP" "$TMP/ata.txt" >/dev/null 2>&1
  $C doc:add ana@teste.pt "$PN" "$TMP/ata.doc" >/dev/null; $C worker --once >/dev/null
  expect ".doc extraído e indexado" "$($C doc:list ana@teste.pt "$PN" | grep 'ata.doc')" "ready"
else
  echo "  (sem LibreOffice: teste de .doc ignorado)"
fi

echo "== v1.6.0: reprocessar projeto"
expect "documentos na fila" "$($C project:reprocess ana@teste.pt "$PA" --no-review)" "2 documento"
$C worker --once >/dev/null
expect "documentos prontos de novo" "$($C doc:list ana@teste.pt "$PA" | grep -c ready)" "2"
expect "marcadores mantêm-se depois de reprocessar" "$($C ask ana@teste.pt "$PA" "O Carlos Manuel Ribeiro tem IBAN?")" "\[PESSOA_1\]"
expect "Bruno não reprocessa projeto da Ana" "$($C project:reprocess bruno@teste.pt "$PA" 2>&1)" "não encontrado"

echo "== v1.7.0: limites de gasto"
DB() { php -r 'require "'"${ROOT}"'/app/lib/bootstrap.php"; $a = IDDMask\App::boot(); echo $a->db->value($argv[1]);' "$1"; }
SPENT=$(DB "SELECT ROUND(SUM(cost_usd),6) FROM api_usage a JOIN users u ON u.id=a.user_id WHERE u.email='ana@teste.pt'")
expect "Ana já tem gasto registado" "$SPENT" "^0*\.[0-9]*[1-9]"
expect "limite abaixo do gasto" "$($C user:limit ana@teste.pt 0.000001)" "Limite mensal"
NCONV=$(DB "SELECT COUNT(*) FROM conversations")
expect "pergunta nova recusada pelo limite" "$($C ask ana@teste.pt "$PA" "Pergunta nova depois do limite?" 2>&1)" "limite de gasto"
expect "sem conversa vazia deixada" "$(DB "SELECT COUNT(*) FROM conversations")" "^${NCONV}$"
expect "cache local continua a responder" "$($C ask ana@teste.pt "$PA" "Qual o IBAN do Carlos Manuel Ribeiro?" 2>&1)" "CACHE LOCAL"
expect "sem limite volta a funcionar" "$($C user:limit ana@teste.pt off)" "Sem limite"
expect "pergunta aceite sem limite" "$($C ask ana@teste.pt "$PA" "Pergunta nova depois do limite?" 2>&1)" "chave own"
php -r 'require "'"${ROOT}"'/app/lib/bootstrap.php"; $a = IDDMask\App::boot(); $a->db->run("UPDATE settings SET v = ? WHERE k = ?", ["0", "platform_monthly_limit_usd"]);'
expect "chave da plataforma no limite recusa o Bruno" "$($C ask bruno@teste.pt "$PB" "Outra pergunta com limite?" 2>&1)" "chave da plataforma atingiu"
expect "a Ana (chave própria) não é afetada" "$($C ask ana@teste.pt "$PA" "E com a plataforma no limite?" 2>&1)" "chave own"
php -r 'require "'"${ROOT}"'/app/lib/bootstrap.php"; $a = IDDMask\App::boot(); $a->db->run("UPDATE settings SET v = ? WHERE k = ?", ["", "platform_monthly_limit_usd"]);'

echo "== v2.0.0: verificação adicional com o modelo local"
if [ "$(curl -s http://127.0.0.1:8090/health | python3 -c 'import json,sys;print(json.load(sys.stdin).get("llm",{}).get("present"))')" = "True" ]; then
  PL=$($C project:add ana@teste.pt "Projeto modelo local" --no-review | grep -o '[0-9]\+')
  php -r 'require "'"${ROOT}"'/app/lib/bootstrap.php"; $a = IDDMask\App::boot(); $a->db->run("UPDATE projects SET llm_check = 1 WHERE id = ?", [(int) $argv[1]]);' "$PL"
  printf 'Ata. Presente o engenheiro joaquim tavares e a Padaria Central. Processo 1234/20.5T8LSB.\n' > "$TMP/ata2.txt"
  $C doc:add ana@teste.pt "$PL" "$TMP/ata2.txt" >/dev/null; $C worker --once >/dev/null
  $C ask ana@teste.pt "$PL" "Quem esteve presente?" >/dev/null
  expect "nome em minúsculas apanhado pelo modelo local" "$(grep -c -i 'joaquim' "$FAKE_LOG")" "^0$"
  expect "empresa sem forma jurídica apanhada pelo modelo local" "$(grep -c 'Padaria Central' "$FAKE_LOG")" "^0$"
  expect "n.º de processo mascarado" "$(grep -c '1234/20.5T8LSB' "$FAKE_LOG")" "^0$"
else
  echo "  (serviço NLP sem LLM_MODEL: teste do modelo local ignorado)"
fi

echo "== v2.2.0: equipas, partilha e papéis"
IDDMASK_SECRET=PalavraPasse123 $C user:add carla@teste.pt Carla >/dev/null
UID_ANA=$(DB "SELECT id FROM users WHERE email='ana@teste.pt'")
expect "Carla não vê o projeto da Ana" "$($C doc:list carla@teste.pt "$PA" 2>&1)" "não encontrado"
expect "partilha avulsa como leitora" "$($C project:share ana@teste.pt "$PA" carla@teste.pt leitor)" "partilhado"
expect "leitora vê os documentos" "$($C doc:list carla@teste.pt "$PA" | grep -c ready)" "2"
printf 'Outro: Joana Ferreira Lopes, NIF 287654321.\n' > "$TMP/outro.txt"
expect "leitora não carrega documentos" "$($C doc:add carla@teste.pt "$PA" "$TMP/outro.txt" 2>&1)" "não permite"
expect "leitora não reprocessa" "$($C project:reprocess carla@teste.pt "$PA" 2>&1)" "não permite"
expect "leitora não partilha" "$($C project:share carla@teste.pt "$PA" bruno@teste.pt leitor 2>&1)" "não permite"
expect "Carla sem chave própria nem da plataforma: quem pergunta paga" "$($C ask carla@teste.pt "$PA" "Pergunta nova da Carla sem chave?" 2>&1)" "chave"
$C user:platform carla@teste.pt on >/dev/null
OUT=$($C ask carla@teste.pt "$PA" "Qual é o telemóvel do Carlos Manuel Ribeiro?" 2>&1)
expect "leitora pergunta com a chave da plataforma" "$OUT" "chave platform"
expect "o consumo fica na conta da Carla" "$(DB "SELECT COUNT(*) FROM api_usage a JOIN users u ON u.id=a.user_id WHERE u.email='carla@teste.pt' AND a.project_id=$PA")" "^[1-9]"
CC=$(DB "SELECT c.id FROM conversations c JOIN users u ON u.id=c.user_id WHERE u.email='carla@teste.pt' ORDER BY c.id DESC LIMIT 1")
CONV() { php -r 'require "'"${ROOT}"'/app/lib/bootstrap.php"; $a = IDDMask\App::boot(); $ws = $a->workspace((int) $a->db->value("SELECT id FROM users WHERE email = ?", [$argv[1]])); try { $c = $ws->conversation((int) $argv[2], $argv[3] === "w"); echo "VISIVEL"; } catch (IDDMask\NotFound $e) { echo "OCULTA"; }' "$1" "$2" "$3"; }
expect "conversa da Carla é privada para a Ana (dona)" "$(CONV ana@teste.pt "$CC" r)" "OCULTA"
php -r 'require "'"${ROOT}"'/app/lib/bootstrap.php"; $a = IDDMask\App::boot(); $a->workspace((int) $a->db->value("SELECT id FROM users WHERE email = ?", ["carla@teste.pt"]))->shareConversation((int) $argv[1], true);' "$CC"
expect "partilhada: a Ana lê" "$(CONV ana@teste.pt "$CC" r)" "VISIVEL"
expect "partilhada: a Ana não a continua" "$(CONV ana@teste.pt "$CC" w)" "OCULTA"
expect "partilhada: o Bruno (sem acesso ao projeto) não a vê" "$(CONV bruno@teste.pt "$CC" r)" "OCULTA"
expect "Ana não continua a conversa da Carla" "$($C ask ana@teste.pt "$PA" "E o NIF?" --conv="$CC" 2>&1)" "não encontrad"

TE=$($C team:add ana@teste.pt "Equipa E2E" | grep -o '[0-9]\+')
expect "Carla gestora da equipa" "$($C team:member ana@teste.pt "$TE" carla@teste.pt gestor)" "guardado"
PT=$($C project:add carla@teste.pt "Projeto da equipa" --team="$TE" --no-review | grep -o '[0-9]\+')
expect "projeto da equipa pertence ao dono da equipa" "$(DB "SELECT user_id FROM projects WHERE id=$PT")" "^${UID_ANA}$"
expect "gestora não nomeia gestores" "$($C team:member carla@teste.pt "$TE" bruno@teste.pt gestor 2>&1)" "Só o dono"
expect "gestora acrescenta o Bruno como leitor" "$($C team:member carla@teste.pt "$TE" bruno@teste.pt leitor)" "guardado"
expect "gestora carrega documentos" "$($C doc:add carla@teste.pt "$PT" "$TMP/outro.txt")" "documento"
$C worker --once >/dev/null
expect "documento da equipa pronto" "$($C doc:list bruno@teste.pt "$PT")" "ready"
expect "ficheiro guardado na área do dono" "$(DB "SELECT storage_path FROM documents WHERE project_id=$PT")" "^u${UID_ANA}/p${PT}/"
expect "Bruno (leitor da equipa) não apaga" "$($C project:reprocess bruno@teste.pt "$PT" 2>&1)" "não permite"
expect "a equipa não dá acesso aos projetos pessoais" "$($C doc:list bruno@teste.pt "$PA" 2>&1)" "não encontrado"
$C team:member ana@teste.pt "$TE" bruno@teste.pt --remove >/dev/null
expect "retirado da equipa perde o acesso" "$($C doc:list bruno@teste.pt "$PT" 2>&1)" "não encontrado"
php -r 'require "'"${ROOT}"'/app/lib/bootstrap.php"; $a = IDDMask\App::boot(); $a->workspace((int) $a->db->value("SELECT id FROM users WHERE email = ?", ["ana@teste.pt"]))->teams()->delete((int) $argv[1]);' "$TE"
expect "equipa apagada: projeto volta a pessoal da dona" "$(DB "SELECT COALESCE(team_id, 0) FROM projects WHERE id=$PT")" "^0$"
expect "equipa apagada: a Carla perde o acesso" "$($C doc:list carla@teste.pt "$PT" 2>&1)" "não encontrado"
expect "retirar a partilha" "$($C project:share ana@teste.pt "$PA" carla@teste.pt --remove)" "retirada"
expect "sem partilha não há acesso" "$($C doc:list carla@teste.pt "$PA" 2>&1)" "não encontrado"
expect "sem acesso ao projeto, a Carla já não abre a própria conversa" "$(CONV carla@teste.pt "$CC" r)" "OCULTA"
expect "a dona continua a ler a conversa partilhada" "$(CONV ana@teste.pt "$CC" r)" "VISIVEL"

echo "== v2.2.2: segredos"
printf 'Servidor: DATABASE_URL=postgres://admin:S3gr3d0Xpto@db.local/app\nChave: sk-ant-api03-ZyXwVu9876543210AbCdEf_qwertyuiop\n' > "$TMP/config.txt"
$C doc:add ana@teste.pt "$PA" "$TMP/config.txt" >/dev/null; $C worker --once >/dev/null
IDC=$($C doc:list ana@teste.pt "$PA" | awk '/config.txt/ {print $1}')
$C doc:confirm ana@teste.pt "$IDC" >/dev/null; $C worker --once >/dev/null
$C ask ana@teste.pt "$PA" "Que credenciais tem o config.txt? E esta: password: Ver@o2026Xyz" >/dev/null 2>&1
expect "palavra-passe do URL não sai" "$(grep -c 'S3gr3d0Xpto' "$FAKE_LOG")" "^0$"
expect "chave de API não sai" "$(grep -c 'sk-ant-api03-ZyXw' "$FAKE_LOG")" "^0$"
expect "palavra-passe na pergunta não sai" "$(grep -c 'Ver@o2026Xyz' "$FAKE_LOG")" "^0$"
expect "segredos substituídos por marcadores" "$(grep -c 'SEGREDO_' "$FAKE_LOG")" "^[1-9]"

echo "== v2.3.0: vários fornecedores"
if grep -q '9912' "$IDDMASK_CONFIG"; then
  SQL() { php -r 'require "'"${ROOT}"'/app/lib/bootstrap.php"; $a = IDDMask\App::boot(); $a->db->run($argv[1]);' "$1"; }
  SQL "INSERT INTO model_prices (model, provider, input_per_mtok, output_per_mtok, cache_write_mult, cache_write_1h_mult, cache_read_mult, batch_mult) VALUES ('gpt-teste', 'openai', 2, 8, 1, 1, 0.25, 1), ('modelo-local', 'local', 0, 0, 1, 1, 1, 1)"
  PO=$($C project:add ana@teste.pt "Projeto OpenAI" --no-review --model=gpt-teste | grep -o '[0-9]\+')
  $C doc:add ana@teste.pt "$PO" "$TMP/A/Contratos/2026/contrato.txt" >/dev/null; $C worker --once >/dev/null
  expect "sem chave da OpenAI: recusado" "$($C ask ana@teste.pt "$PO" "Quem é o Carlos Manuel Ribeiro?" 2>&1)" "chave da API OpenAI"
  expect "chave da OpenAI recusada pela API" "$(IDDMASK_SECRET=sk-oa-wrong-xxxxxxxxxxxxxxxxxxxxxx $C user:key ana@teste.pt --provider=openai 2>&1)" "recusou"
  expect "chave da OpenAI aceite" "$(IDDMASK_SECRET=sk-oa-valid-xxxxxxxxxxxxxxxxxxxxxx $C user:key ana@teste.pt --provider=openai 2>&1)" "guardada"
  : > "$FAKE_LOG"
  OUT=$($C ask ana@teste.pt "$PO" "Quem é o Carlos Manuel Ribeiro e qual o IBAN?" 2>&1)
  expect "pergunta respondida pela OpenAI" "$OUT" "Resposta compatível"
  expect "resposta com valores reais" "$OUT" "Carlos Manuel Ribeiro"
  expect "pedido foi à API compatível" "$(grep -c 'openai:/v1/chat/completions' "$FAKE_LOG")" "^1$"
  expect "nada de valores reais na OpenAI" "$(grep -c -E 'Ribeiro|123456789|PT50 0002' "$FAKE_LOG")" "^0$"
  expect "marcadores enviados à OpenAI" "$(grep -c 'PESSOA_' "$FAKE_LOG")" "^[1-9]"
  expect "sem cache_control da Anthropic" "$(grep -c 'cache_control' "$FAKE_LOG")" "^0$"
  expect "chave própria da Ana usada" "$(grep -o '"key": "[^"]*"' "$FAKE_LOG" | head -1)" "sk-oa-valid"
  expect "uso: 20 de entrada + 100 lidos da cache" "$(DB "SELECT CONCAT(input_tokens, '/', cache_read_tokens) FROM api_usage WHERE model='gpt-teste' ORDER BY id DESC LIMIT 1")" "^20/100$"
  expect "custo calculado pelo preço do modelo" "$(DB "SELECT cost_usd FROM api_usage WHERE model='gpt-teste' ORDER BY id DESC LIMIT 1")" "^0.00033"
  STREAM=$(php -r 'require "'"${ROOT}"'/app/lib/bootstrap.php"; $a = IDDMask\App::boot(); $ws = $a->workspace((int) $a->db->value("SELECT id FROM users WHERE email = ?", ["ana@teste.pt"])); $parts = []; $ws->chat()->ask((int) $argv[1], "Streaming: o Carlos Manuel Ribeiro tem telemóvel?", ["on_text" => function ($t) use (&$parts) { $parts[] = $t; }]); echo count($parts), "|", implode("", $parts);' "$PO")
  expect "streaming em vários pedaços" "$STREAM" "^[2-9][0-9]*|"
  expect "streaming com valores reais e sem marcadores" "$(echo "$STREAM" | grep -c 'Carlos Manuel Ribeiro')$(echo "$STREAM" | grep -c 'PESSOA_')" "^10$"
  expect "análise em massa recusa modelos de outros fornecedores" "$($C analysis ana@teste.pt "$PO" --model=gpt-teste 2>&1)" "só funciona com modelos da Anthropic"
  SQL "UPDATE projects SET default_model = 'modelo-local' WHERE id = $PO"
  $C project:share ana@teste.pt "$PO" carla@teste.pt leitor >/dev/null
  $C user:platform carla@teste.pt off >/dev/null
  $C user:limit carla@teste.pt 0.000001 >/dev/null
  OUT=$($C ask carla@teste.pt "$PO" "Pergunta local: quem é o Carlos Manuel Ribeiro?" 2>&1)
  expect "servidor local: sem chave nem limite" "$OUT" "Resposta compatível"
  expect "servidor local: sem custo, origem local" "$(DB "SELECT CONCAT(key_source, '/', cost_usd) FROM api_usage a JOIN users u ON u.id=a.user_id WHERE u.email='carla@teste.pt' AND a.model='modelo-local' ORDER BY a.id DESC LIMIT 1")" "^local/0.000000$"
  $C user:limit carla@teste.pt off >/dev/null
  expect "chave da OpenAI removida" "$($C user:key ana@teste.pt --provider=openai --remove)" "removida"
  expect "sem a chave, a OpenAI volta a recusar" "$(SQL "UPDATE projects SET default_model = 'gpt-teste' WHERE id = $PO"; $C ask ana@teste.pt "$PO" "Outra pergunta OpenAI?" 2>&1)" "chave da API OpenAI"
else
  echo "  (sem [openai]/[local] no app.ini de teste: secção ignorada)"
fi

echo "== v2.5.0: políticas por tipo"
SQLP() { php -r 'require "'"${ROOT}"'/app/lib/bootstrap.php"; $a = IDDMask\App::boot(); $a->db->run($argv[1]);' "$1"; }
PP=$($C project:add ana@teste.pt "Projeto políticas" --no-review | grep -o '[0-9]\+')
$C doc:add ana@teste.pt "$PP" "$TMP/A/Contratos/2026/contrato.txt" >/dev/null; $C worker --once >/dev/null
SQLP "UPDATE projects SET policies = '{\"NIF\":\"remove\",\"TELEFONE\":\"warn\",\"IBAN\":\"block\"}' WHERE id = $PP"
: > "$FAKE_LOG"
OUT=$($C ask ana@teste.pt "$PP" "Políticas: quem são as partes do contrato?" 2>&1)
expect "pergunta sem dados vigiados passa" "$OUT" "Resposta de teste"
expect "NIF removido do documento enviado" "$(grep -c -E 'NIF_[0-9]' "$FAKE_LOG")$(grep -c 'REMOVIDO' "$FAKE_LOG")" "^0[1-9]"
expect "IBAN (bloqueado) removido do documento enviado" "$(grep -c -E 'IBAN_[0-9]' "$FAKE_LOG")" "^0$"
expect "nome continua mascarado (não removido)" "$(grep -c 'PESSOA_' "$FAKE_LOG")" "^[1-9]"
expect "pergunta com IBAN recusada" "$($C ask ana@teste.pt "$PP" "Paguei para PT50 0002 0123 1234 5678 9015 4?" 2>&1)" "não permite enviar"
NC=$(DB "SELECT COUNT(*) FROM conversations WHERE project_id = $PP")
expect "pergunta com telemóvel pede confirmação" "$($C ask ana@teste.pt "$PP" "Liguei para o 912 345 678, quem é?" 2>&1)" "pede confirmação"
expect "sem conversa criada ao avisar" "$(DB "SELECT COUNT(*) FROM conversations WHERE project_id = $PP")" "^${NC}$"
expect "confirmada, a pergunta segue (mascarada)" "$($C ask ana@teste.pt "$PP" "Liguei para o 912 345 678, quem é?" --confirm 2>&1)" "TELEFONE_"
expect "confirmação na auditoria" "$(DB "SELECT COUNT(*) FROM audit_log WHERE action = 'policy_warn_confirmed' AND project_id = $PP")" "^1$"
expect "valores reais nunca saem" "$(grep -c -E '912 345 678|123456789|PT50 0002' "$FAKE_LOG")" "^0$"

echo "== apagar conta"
expect "conta do Bruno apagada" "$($C user:delete bruno@teste.pt --yes)" "apagada"
expect "projeto da Ana intacto" "$($C doc:list ana@teste.pt "$PA" | grep -c ready)" "3"

echo
echo "Resultado: ${PASS} ok, ${FAILS} falhas"
[ "$FAILS" -eq 0 ]
