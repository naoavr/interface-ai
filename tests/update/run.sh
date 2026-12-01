#!/usr/bin/env bash
# =====================================================================
# IDDMask v1.4.0 — teste do atualizador (update.sh), sem tocar no sistema.
# Cria um repositório falso com 3 versões (v1.0.0, v1.1.0 boa, v1.2.0 que
# falha) e um instalador falso, e verifica: verificação, pedidos da web,
# pedidos maliciosos, atualização, falha com reversão e automático.
# Uso: tests/update/run.sh
# =====================================================================
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
PASS=0; FAILS=0
ok()  { echo "  ok    $1"; PASS=$((PASS+1)); }
bad() { echo "  FALHA $1"; FAILS=$((FAILS+1)); }
expect() { if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 — obtido: $2"; fi; }
g() { git -c user.name=t -c user.email=t@t -c init.defaultBranch=main "$@"; }

mkdir -p "$T/work" "$T/etc" "$T/state" "$T/req" "$T/bin"
cd "$T/work" && g init -q
for v in 1.0.0 1.1.0 1.2.0; do
  echo "IDD_VERSION=\"${v}\"" > install.sh
  [ "$v" = "1.2.0" ] && touch BROKEN
  g add -A && g commit -qm "v${v}" && g tag -a "v${v}" -m "Versão ${v}"
done
g clone -q --bare "$T/work" "$T/origin.git"
cat > "$T/bin/fake-install" <<EOF
#!/usr/bin/env bash
V=\$(grep -oE '[0-9]+\.[0-9]+\.[0-9]+' install.sh)
[ -f BROKEN ] && { echo "erro simulado"; exit 1; }
echo "\$V" > "$T/VERSION"
EOF
chmod +x "$T/bin/fake-install"
printf 'REPO=%s\nAUTO_HOURS="%s"\n' "$T/origin.git" "$(seq -s ' ' 0 23)" > "$T/etc/update.conf"
echo "1.0.0" > "$T/VERSION"

GRP="$(id -gn)"
export IDDM_ETC="$T/etc" IDDM_SRC="$T/src" IDDM_STATE="$T/state" IDDM_REQ="$T/req" IDDM_VERSION_FILE="$T/VERSION" \
       IDDM_LOCK="$T/lock" IDDM_INSTALL_CMD="$T/bin/fake-install" IDDM_GROUP="$GRP"
U="${ROOT}/update.sh"
state() { python3 -c "import json,sys;print(json.load(open('$T/state/status.json'))['state'])"; }

"$U" check
expect "verificação encontra v1.1.0 e v1.2.0" \
  "$(python3 -c "import json;print(','.join(n['tag'] for n in json.load(open('$T/state/available.json'))['newer']))")" "v1.1.0,v1.2.0"

ln -s /etc/passwd "$T/req/request"; "$U" process-request
expect "pedido em symlink ignorado e removido" "$( [ -e "$T/req/request" ] || [ -L "$T/req/request" ] && echo existe || echo removido)" "removido"

echo 'apply v1.1.0; touch /tmp/pwned' > "$T/req/request"; "$U" process-request
expect "pedido com injeção recusado" "$(state)" "error"
expect "versão inalterada" "$(cat "$T/VERSION")" "1.0.0"

echo 'apply v1.1.0' > "$T/req/request"; "$U" process-request
expect "atualização pedida pela web" "$(cat "$T/VERSION")" "1.1.0"
expect "estado ok" "$(state)" "ok"

"$U" apply v1.2.0
expect "versão que falha é revertida" "$(cat "$T/VERSION")" "1.1.0"
expect "estado failed" "$(state)" "failed"
expect "código reposto na tag anterior" "$(git -C "$T/src" describe --tags)" "v1.1.0"

"$U" auto
expect "automático desligado não instala" "$(cat "$T/VERSION")" "1.1.0"
echo 1 > "$T/req/auto"; "$U" auto
expect "automático não repete versão que já falhou" "$(tail -n1 "$T/state/update.log" | grep -c 'já falhou')" "1"

echo; echo "Resultado: ${PASS} ok, ${FAILS} falhas"
[ "$FAILS" -eq 0 ]
