#!/usr/bin/env bash
# =====================================================================
# IDDMask v1.6.0 — teste da rotação da chave-mestra (rotate-key.sh)
# Corre sobre a BD de teste deixada pelo tests/e2e/run.sh (com a conta
# ana@teste.pt e a chave própria dela). Usa uma CÓPIA do app.ini: o original
# não é alterado. Não toca no systemd.
#
# Uso: IDDMASK_CONFIG=/caminho/teste.ini FAKE_LOG=/caminho/anthropic.log tests/rotate/run.sh
# =====================================================================
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
: "${IDDMASK_CONFIG:?defina IDDMASK_CONFIG}"
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
PASS=0; FAILS=0
ok()   { echo "  ok   $1"; PASS=$((PASS+1)); }
bad()  { echo "  FALHA $1"; FAILS=$((FAILS+1)); }
expect() { if echo "$2" | grep -q -- "$3"; then ok "$1"; else bad "$1 — obtido: ${2:0:300}"; fi; }

cp "$IDDMASK_CONFIG" "$TMP/app.ini"
export IDDMASK_CONFIG="$TMP/app.ini" IDDMASK_SQL_DIR="${ROOT}/sql"
C="php ${ROOT}/app/cli/iddmask.php"

# uma regra antes da rotação (as regras não guardam a versão da chave)
php -r '
require "'"${ROOT}"'/app/lib/bootstrap.php";
$app = IDDMask\App::boot();
$uid = (int) $app->db->value("SELECT id FROM users WHERE email = ?", ["ana@teste.pt"]);
$app->workspace($uid)->addRule("always", "Operação Atlântida", "TERMO");
' || bad "criar regra"
PA=$($C project:list ana@teste.pt | awk '/Projeto A/ {print $1}')

expect "antes: tudo na versão 1" "$($C key:check)" "projetos    v1"

R=$(IDDM_ETC="$TMP" IDDM_CLI="$C" IDDM_NO_SYSTEMCTL=1 IDDM_ALLOW_NONROOT=1 \
    "${ROOT}/rotate-key.sh" --yes --no-backup 2>&1)
expect "rotação concluída" "$R" "Rotação concluída"
expect "app.ini tem a chave nova" "$(grep -c '^master_key_2 = ' "$TMP/app.ini")" "^1$"
expect "chave antiga mantida" "$(grep -c '^master_key_1 = ' "$TMP/app.ini")" "^1$"
expect "current_version = 2" "$(grep '^current_version' "$TMP/app.ini")" "= 2"
BAKS=("$TMP"/app.ini.antes-rotacao-*)
expect "cópia do app.ini anterior" "${#BAKS[@]}" "^1$"
CHK=$($C key:check)
expect "depois: projetos na versão 2" "$CHK" "projetos    v2: [0-9]"
expect "depois: chaves API na versão 2" "$CHK" "chaves API  v2: 1"
expect "depois: regras na versão 2" "$CHK" "regras      v2: 1"
expect "tudo decifra" "$CHK" "Tudo decifra"
expect "pergunta com a chave própria recifrada" "$($C ask ana@teste.pt "$PA" "Qual o NIF do Carlos Manuel Ribeiro?")" "chave own"
expect "regra continua a mascarar" "$($C ask ana@teste.pt "$PA" "A Operação Atlântida inclui o contrato?")" "\[TERMO_"

# sem a chave nova, nada abre (prova que mudou mesmo)
sed '/^master_key_2 = /d; s/^current_version = 2/current_version = 1/' "$TMP/app.ini" > "$TMP/so1.ini"
expect "só com a chave antiga já não decifra" "$(IDDMASK_CONFIG="$TMP/so1.ini" $C key:check 2>&1)" "não decifram"

# segunda rotação: 2 -> 3
R=$(IDDM_ETC="$TMP" IDDM_CLI="$C" IDDM_NO_SYSTEMCTL=1 IDDM_ALLOW_NONROOT=1 \
    "${ROOT}/rotate-key.sh" --yes --no-backup 2>&1)
expect "segunda rotação (versão 3)" "$($C key:check)" "projetos    v3: [0-9]"
expect "pergunta depois da segunda rotação" "$($C ask ana@teste.pt "$PA" "E o IBAN?" 2>&1)" "chave own"

echo
echo "Resultado: ${PASS} ok, ${FAILS} falhas"
[ "$FAILS" -eq 0 ]
