#!/usr/bin/env bash
# =====================================================================
# IDDMask v2.0.0 — teste de ponta a ponta (multi-utilizador, isolamento,
# mascaramento, cache). NÃO correr em produção: usa uma BD de teste.
#
# Requisitos: serviço NLP a correr, tests/e2e/fakes.py a correr
# (falsos Ollama e Anthropic), e um app.ini de teste com:
#   [anthropic] api_url = http://127.0.0.1:9911
#               platform_key = sk-ant-platform-xxxxxxxxxxxxxxxxxxxxxxxxxxxx
#   [db] … uma base de dados VAZIA
#   [app] batch_poll_delay = 0   (para o worker consultar o lote de imediato)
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

echo "== apagar conta"
expect "conta do Bruno apagada" "$($C user:delete bruno@teste.pt --yes)" "apagada"
expect "projeto da Ana intacto" "$($C doc:list ana@teste.pt "$PA" | grep -c ready)" "2"

echo
echo "Resultado: ${PASS} ok, ${FAILS} falhas"
[ "$FAILS" -eq 0 ]
