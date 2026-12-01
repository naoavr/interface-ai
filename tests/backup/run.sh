#!/usr/bin/env bash
# =====================================================================
# IDDMask v1.5.0 — teste das cópias de segurança (backup.sh), sem tocar
# no sistema: ficheiros, configuração sem chave-mestra, manifesto,
# retenção (diárias + semanais), integridade e restauro dos ficheiros.
# A base de dados não entra neste teste (sem db.env).
# Uso: tests/backup/run.sh
# =====================================================================
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
PASS=0; FAILS=0
ok()  { echo "  ok    $1"; PASS=$((PASS+1)); }
bad() { echo "  FALHA $1"; FAILS=$((FAILS+1)); }
expect() { if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 — obtido: $2"; fi; }

mkdir -p "$T/etc/iddmask" "$T/data/storage/u1/p1"
echo "master_key_1 = segredo" > "$T/etc/iddmask/app.ini"
echo "master_key_1 = segredo" > "$T/etc/iddmask/app.ini.antes-rotacao-20261201-000000"
echo "chave" > "$T/etc/iddmask/deploy_key"
echo "BACKUP_DIR=$T/backups" > "$T/etc/iddmask/backup.conf"
head -c 20000 /dev/urandom > "$T/data/storage/u1/p1/1.bin"
echo "1.5.0" > "$T/VERSION"
GRP="$(id -gn)"
export IDDM_ETC="$T/etc/iddmask" IDDM_DATA="$T/data" IDDM_BSTATE="$T/state" IDDM_VERSION_FILE="$T/VERSION" \
       IDDM_BLOCK="$T/lock" IDDM_BREQ="$T/req" IDDM_GROUP="$GRP" IDDM_NO_SYSTEMCTL=1
B="${ROOT}/backup.sh"

for d in $(seq 1 40); do
  n="iddmask-$(date -u -d "-${d} day" +%Y%m%d)-013000"
  mkdir -p "$T/backups/$n" && echo '{}' > "$T/backups/$n/manifest.json"
done
"$B" run
NEW=$(find "$T/backups" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort -r | head -n1)
expect "estado ok" "$(python3 -c "import json;print(json.load(open('$T/state/status.json'))['state'])")" "ok"
expect "ficheiros na cópia" "$(ls "$T/backups/$NEW" | tr '\n' ' ')" "config.tar.gz manifest.json storage.tar.gz "
expect "chave-mestra fora da cópia" "$(tar tzf "$T/backups/$NEW/config.tar.gz" | grep -c -E 'app.ini|deploy_key')" "0"
expect "retenção: 7 diárias + 4 semanais" "$(find "$T/backups" -mindepth 1 -maxdepth 1 -type d | wc -l)" "11"
expect "manifesto com versão" "$(python3 -c "import json;print(json.load(open('$T/backups/$NEW/manifest.json'))['version'])")" "1.5.0"

mkdir -p "$T/req"; ln -s /etc/passwd "$T/req/request"; "$B" process-request
expect "pedido em symlink ignorado" "$( [ -e "$T/req/request" ] || [ -L "$T/req/request" ] && echo existe || echo removido)" "removido"

rm -rf "$T/data/storage"
"$B" restore "$T/backups/$NEW" --yes >/dev/null 2>&1
expect "ficheiros repostos" "$(cmp -s "$T/data/storage/u1/p1/1.bin" <(tar -xzOf "$T/backups/$NEW/storage.tar.gz" storage/u1/p1/1.bin) && echo igual)" "igual"
echo "x" >> "$T/backups/$NEW/storage.tar.gz"
expect "cópia adulterada recusada" "$("$B" restore "$T/backups/$NEW" --yes 2>&1 | grep -c 'corrompido')" "1"

echo; echo "Resultado: ${PASS} ok, ${FAILS} falhas"
[ "$FAILS" -eq 0 ]
