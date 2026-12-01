#!/usr/bin/env bash
# =====================================================================
# IDDMask v1.6.0 — cópias de segurança (corre como root, via systemd)
#
#   backup.sh run                  faz uma cópia completa agora
#   backup.sh list                 lista as cópias existentes
#   backup.sh restore <pasta>      repõe base de dados e ficheiros (pede confirmação)
#   backup.sh process-request      executa o pedido feito na Administração
#
# Cada cópia é uma pasta iddmask-AAAAMMDD-HHMMSS/ com:
#   db.sql.gz          base de dados (mariadb-dump --single-transaction)
#   storage.tar.gz     ficheiros originais (já cifrados)
#   config.tar.gz      /etc/iddmask SEM a chave-mestra e sem a chave de deploy
#   manifest.json      versão, tamanhos e SHA-256
#
# A chave-mestra (/etc/iddmask/app.ini) NÃO entra nas cópias por omissão:
# uma cópia com a chave decifra tudo. Guarde o app.ini à parte, noutro sítio.
# (INCLUDE_MASTER_KEY=1 em /etc/iddmask/backup.conf para a incluir.)
# =====================================================================
set -eEuo pipefail
umask 077

ETC="${IDDM_ETC:-/etc/iddmask}"
[ -f "${ETC}/backup.conf" ] && . "${ETC}/backup.conf"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/iddmask}"
KEEP_DAILY="${KEEP_DAILY:-7}"
KEEP_WEEKLY="${KEEP_WEEKLY:-4}"
INCLUDE_MASTER_KEY="${INCLUDE_MASTER_KEY:-0}"
DATA_DIR="${IDDM_DATA:-/var/lib/iddmask}"
STATE="${IDDM_BSTATE:-/var/lib/iddmask-backup}"
REQ="${IDDM_BREQ:-${DATA_DIR}/backup-request}"
VERSION_FILE="${IDDM_VERSION_FILE:-/opt/iddmask/VERSION}"
GROUP="${IDDM_GROUP:-iddmask}"
LOCK="${IDDM_BLOCK:-/run/iddmask-backup.lock}"
LOG="${STATE}/backup.log"

mkdir -p "$STATE"
chmod 0750 "$STATE"; chgrp "$GROUP" "$STATE" 2>/dev/null || true
touch "$LOG"; chmod 0640 "$LOG"; chgrp "$GROUP" "$LOG" 2>/dev/null || true

svc() { [ "${IDDM_NO_SYSTEMCTL:-0}" = "1" ] || systemctl "$@"; }

log() { printf '[%s] %s\n' "$(date -u '+%Y-%m-%d %H:%M:%S')" "$*" >> "$LOG"; }

write_status() {
  python3 - "${STATE}/status.json" "$1" "$2" "$BACKUP_DIR" "$KEEP_DAILY" "$KEEP_WEEKLY" "$INCLUDE_MASTER_KEY" <<'PY'
import json, os, sys, tempfile, datetime
path, state, msg, bdir, kd, kw, mk = sys.argv[1:]
d = {"at": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"), "state": state, "message": msg,
     "dir": bdir, "keep_daily": kd, "keep_weekly": kw, "master_key_included": mk == "1"}
fd, tmp = tempfile.mkstemp(dir=os.path.dirname(path))
with os.fdopen(fd, "w") as f: json.dump(d, f, ensure_ascii=False)
os.chmod(tmp, 0o640); os.replace(tmp, path)
PY
  chgrp "$GROUP" "${STATE}/status.json" 2>/dev/null || true
  log "$1: $2"
}

write_list() {
  python3 - "$BACKUP_DIR" "${STATE}/list.json" <<'PY'
import json, os, sys, tempfile, re
bdir, out = sys.argv[1:]
items = []
if os.path.isdir(bdir):
    for n in sorted(os.listdir(bdir), reverse=True):
        p = os.path.join(bdir, n)
        if not re.fullmatch(r"iddmask-\d{8}-\d{6}", n) or not os.path.isdir(p):
            continue
        size = sum(os.path.getsize(os.path.join(p, f)) for f in os.listdir(p) if os.path.isfile(os.path.join(p, f)))
        man = {}
        try:
            man = json.load(open(os.path.join(p, "manifest.json")))
        except Exception:
            pass
        items.append({"name": n, "size": size, "version": man.get("version", ""), "created": man.get("created", "")})
fd, tmp = tempfile.mkstemp(dir=os.path.dirname(out))
with os.fdopen(fd, "w") as f: json.dump(items, f)
os.chmod(tmp, 0o640); os.replace(tmp, out)
PY
  chgrp "$GROUP" "${STATE}/list.json" 2>/dev/null || true
}

db_name() {
  grep -E '^DB_NAME=' "${ETC}/db.env" 2>/dev/null | cut -d= -f2- || true
}

run_backup() {
  local ts dest tmp db
  ts=$(date -u +%Y%m%d-%H%M%S)
  mkdir -p "$BACKUP_DIR"; chmod 0700 "$BACKUP_DIR"
  dest="${BACKUP_DIR}/iddmask-${ts}"
  tmp="${dest}.partial"
  rm -rf "$tmp"; mkdir -p "$tmp"
  write_status running "Cópia em curso…"

  db="$(db_name)"
  if [ -n "$db" ]; then
    mariadb-dump --single-transaction --quick --routines --events "$db" | gzip -6 > "${tmp}/db.sql.gz"
  else
    log "sem /etc/iddmask/db.env (BD externa?): a base de dados não foi copiada"
  fi
  if [ -d "${DATA_DIR}/storage" ]; then
    tar -C "$DATA_DIR" -czf "${tmp}/storage.tar.gz" storage
  fi
  local excl=(--exclude=deploy_key)
  if [ "$INCLUDE_MASTER_KEY" != "1" ]; then
    excl+=(--exclude=app.ini --exclude='app.ini.*' --exclude='.app.ini.*')   # incl. cópias da rotação (rotate-key.sh)
  fi
  tar -C "$(dirname "$ETC")" "${excl[@]}" -czf "${tmp}/config.tar.gz" "$(basename "$ETC")"

  python3 - "$tmp" "$(cat "$VERSION_FILE" 2>/dev/null || echo '?')" "$db" "$INCLUDE_MASTER_KEY" <<'PY'
import hashlib, json, os, sys, datetime
d, version, db, mk = sys.argv[1:]
files = {}
for n in sorted(os.listdir(d)):
    h = hashlib.sha256()
    with open(os.path.join(d, n), "rb") as f:
        for b in iter(lambda: f.read(1 << 20), b""):
            h.update(b)
    files[n] = {"size": os.path.getsize(os.path.join(d, n)), "sha256": h.hexdigest()}
json.dump({"created": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
           "version": version, "database": db, "master_key_included": mk == "1", "files": files},
          open(os.path.join(d, "manifest.json"), "w"), indent=1)
PY
  mv "$tmp" "$dest"
  prune
  write_list
  write_status ok "Cópia ${dest##*/} concluída ($(du -sh "$dest" | cut -f1))."
}

# guarda as KEEP_DAILY mais recentes + a mais recente de cada uma das KEEP_WEEKLY semanas anteriores
prune() {
  local n=0 weekly=0 weeks=() keep name week
  while IFS= read -r name; do
    n=$((n + 1))
    keep=0
    week=$(date -d "${name:8:8}" +%G-%V 2>/dev/null || echo "?")
    if [ "$n" -le "$KEEP_DAILY" ]; then
      keep=1
      [[ " ${weeks[*]} " == *" ${week} "* ]] || weeks+=("$week")
    else
      if [[ ! " ${weeks[*]} " == *" ${week} "* ]] && [ "$weekly" -lt "$KEEP_WEEKLY" ]; then
        weekly=$((weekly + 1))
        weeks+=("$week"); keep=1
      fi
    fi
    if [ "$keep" -eq 0 ]; then
      rm -rf "${BACKUP_DIR:?}/${name}"
      log "cópia antiga removida: ${name}"
    fi
  done < <(find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -name 'iddmask-*' ! -name '*.partial' -printf '%f\n' | sort -r)
  find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -name '*.partial' -mmin +360 -exec rm -rf {} + 2>/dev/null || true
}

restore() {
  local src="$1" db yes="${2:-}"
  [ -f "${src}/manifest.json" ] || { echo "Não é uma cópia do IDDMask: ${src}" >&2; exit 1; }
  ( cd "$src" && python3 - <<'PY'
import hashlib, json, sys
m = json.load(open("manifest.json"))
if "files" not in m:
    sys.exit("Manifesto inválido.")
for n, info in m["files"].items():
    h = hashlib.sha256(open(n, "rb").read()).hexdigest()
    if h != info["sha256"]:
        sys.exit(f"Ficheiro corrompido: {n}")
print("Integridade verificada.")
PY
  )
  if [ "$yes" != "--yes" ]; then
    echo "ATENÇÃO: isto substitui a base de dados e os ficheiros atuais pelos de ${src##*/}."
    read -r -p "Escreva RESTAURAR para continuar: " ans
    [ "$ans" = "RESTAURAR" ] || { echo "Cancelado."; exit 1; }
  fi
  svc stop iddmask-worker 2>/dev/null || true
  db="$(db_name)"
  if [ -f "${src}/db.sql.gz" ] && [ -n "$db" ]; then
    gunzip -c "${src}/db.sql.gz" | mariadb "$db"
    echo "Base de dados reposta."
  fi
  if [ -f "${src}/storage.tar.gz" ]; then
    local moved=""
    if [ -d "${DATA_DIR}/storage" ]; then
      moved="${DATA_DIR}/storage.antes-restauro-$(date -u +%Y%m%d-%H%M%S)"
      mv "${DATA_DIR}/storage" "$moved"
    fi
    tar -C "$DATA_DIR" -xzf "${src}/storage.tar.gz"
    chown -R iddmask:iddmask "${DATA_DIR}/storage" 2>/dev/null || true
    echo "Ficheiros repostos.${moved:+ Os anteriores ficaram em ${moved}.}"
  fi
  svc start iddmask-worker 2>/dev/null || true
  log "restauro a partir de ${src##*/}"
  echo "Configuração (config.tar.gz) não é reposta automaticamente; extraia à mão se precisar."
}

with_lock() {
  exec 9>"$LOCK"
  flock -n 9 || { log "já há uma cópia em curso"; return 0; }
  "$@"
}

process_request() {
  local f="${REQ}/request"
  [ -f "$f" ] && [ ! -L "$f" ] || { rm -f "$f" 2>/dev/null || true; return 0; }
  local req
  req=$(head -c 16 "$f" | tr -d '\r\n')
  rm -f "$f"
  if [ "$req" = "run" ]; then
    run_backup
  else
    log "pedido inválido ignorado"
  fi
}

fail_trap() { write_status error "A cópia falhou (ver registo)."; }

case "${1:-}" in
  run)             trap fail_trap ERR; with_lock run_backup ;;
  list)            write_list; cat "${STATE}/list.json"; echo ;;
  restore)         [ -n "${2:-}" ] || { echo "uso: backup.sh restore <pasta-da-cópia> [--yes]" >&2; exit 2; }; with_lock restore "$2" "${3:-}" ;;
  process-request) trap fail_trap ERR; with_lock process_request ;;
  *) sed -n '2,19p' "$0"; exit 2 ;;
esac
