#!/usr/bin/env bash
# =====================================================================
# IDDMask v2.5.0 — atualizações a partir do GitHub (só versões marcadas vX.Y.Z)
#
# Corre como root, chamado pelo systemd:
#   iddmask-update.path   -> quando a Administração pede algo (verificar / atualizar)
#   iddmask-update.timer  -> verificação periódica e atualização automática (se ligada)
#
#   update.sh check               lê as tags do GitHub e grava o que há de novo
#   update.sh apply vX.Y.Z        atualiza para essa versão (cópia da BD + reversão se falhar)
#   update.sh auto                verifica e, se o automático estiver ligado e for a hora, atualiza
#   update.sh process-request     executa o pedido deixado pela Administração
#
# O pedido da interface web é um ficheiro de texto numa pasta do utilizador
# iddmask; este script só aceita "check" ou "apply vX.Y.Z" com uma tag que
# exista no repositório. O estado é escrito numa pasta de root, só legível.
# =====================================================================
set -euo pipefail
umask 027

ETC="${IDDM_ETC:-/etc/iddmask}"
[ -f "${ETC}/update.conf" ] && . "${ETC}/update.conf"
REPO="${REPO:-git@github.com:naoavr/interface-ai.git}"
AUTO_HOURS="${AUTO_HOURS:-2 3 4 5}"
SRC="${IDDM_SRC:-/opt/iddmask/src}"
STATE="${IDDM_STATE:-/var/lib/iddmask-update}"
REQ="${IDDM_REQ:-/var/lib/iddmask/update-request}"
VERSION_FILE="${IDDM_VERSION_FILE:-/opt/iddmask/VERSION}"
BACKUPS="${IDDM_BACKUPS:-${STATE}/backups}"
LOCK="${IDDM_LOCK:-/run/iddmask-update.lock}"
GROUP="${IDDM_GROUP:-iddmask}"
INSTALL_CMD="${IDDM_INSTALL_CMD:-./install.sh}"
KEY="${ETC}/deploy_key"
KNOWN="${ETC}/github_known_hosts"
TAG_RE='^v[0-9]+\.[0-9]+\.[0-9]+$'
LOG="${STATE}/update.log"

mkdir -p "$STATE"
touch "$LOG"
chgrp "$GROUP" "$STATE" "$LOG" 2>/dev/null || true
chmod 0750 "$STATE"
chmod 0640 "$LOG"

if [[ "$REPO" == git@* || "$REPO" == ssh://* ]]; then
  export GIT_SSH_COMMAND="ssh -i ${KEY} -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=${KNOWN}"
fi
export GIT_TERMINAL_PROMPT=0

log() { printf '[%s] %s\n' "$(date -u '+%Y-%m-%d %H:%M:%S')" "$*" >> "$LOG"; }

# v2.5.0: corrido à mão num terminal, mostra o progresso (o registo continua a ir para update.log)
if [ -t 1 ] && [ -z "${IDDM_QUIET:-}" ]; then
  tail -n 0 -F "$LOG" 2>/dev/null &
  TAIL_PID=$!
  trap 'sleep 0.5; kill "$TAIL_PID" 2>/dev/null || true' EXIT
fi

# grava um ficheiro JSON de estado de forma atómica (root:iddmask 0640)
write_json() {
  local file="$1"; shift
  python3 - "$file" "$@" <<'PY'
import json, os, sys, tempfile, datetime
path, *kv = sys.argv[1:]
data = {"at": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")}
for item in kv:
    k, _, v = item.partition("=")
    data[k] = v
fd, tmp = tempfile.mkstemp(dir=os.path.dirname(path))
with os.fdopen(fd, "w") as f:
    json.dump(data, f, ensure_ascii=False)
os.chmod(tmp, 0o640)
os.replace(tmp, path)
PY
  chgrp "$GROUP" "$file" 2>/dev/null || true
}

status() { write_json "${STATE}/status.json" "state=$1" "message=$2" "target=${3:-}" "from=${4:-}"; log "$1: $2"; }

current_version() { tr -d ' \n' < "$VERSION_FILE" 2>/dev/null || echo "0.0.0"; }

ver_gt() { [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | tail -n1)" = "$1" ]; }

auto_enabled() {
  [ -f "${REQ}/auto" ] && [ ! -L "${REQ}/auto" ] && [ "$(head -c1 "${REQ}/auto")" = "1" ]
}

ensure_src() {
  if [ ! -d "${SRC}/.git" ]; then
    rm -rf "$SRC"
    git clone --quiet --no-checkout "$REPO" "$SRC"
  fi
  git -C "$SRC" remote set-url origin "$REPO"
  git -C "$SRC" fetch --quiet --force --prune --prune-tags --tags origin
}

tags() { git -C "$SRC" tag -l 'v*' | grep -E "$TAG_RE" | sort -V || true; }

check() {
  local cur
  cur="$(current_version)"
  if ! ensure_src >> "$LOG" 2>&1; then
    write_json "${STATE}/available.json" "current=${cur}" "error=Não foi possível ler o repositório. Confirme que a chave de deploy está autorizada no GitHub." \
      "auto=$(auto_enabled && echo 1 || echo 0)"
    log "verificação falhou (repositório inacessível)"
    return 1
  fi
  python3 - "$SRC" "$cur" "${STATE}/available.json" "$(auto_enabled && echo 1 || echo 0)" <<'PY'
import json, os, re, subprocess, sys, tempfile, datetime
src, cur, out, auto = sys.argv[1:]
def key(v): return tuple(int(x) for x in v.lstrip("v").split("."))
tags = [t for t in subprocess.run(["git", "-C", src, "tag", "-l", "v*"], capture_output=True, text=True).stdout.split()
        if re.fullmatch(r"v\d+\.\d+\.\d+", t)]
tags.sort(key=key)
newer = []
for t in tags:
    if key(t) > key(cur):
        notes = subprocess.run(["git", "-C", src, "for-each-ref", f"refs/tags/{t}", "--format=%(contents)"],
                               capture_output=True, text=True).stdout.strip()
        if not notes:
            notes = subprocess.run(["git", "-C", src, "log", "-1", "--format=%B", t], capture_output=True, text=True).stdout.strip()
        date = subprocess.run(["git", "-C", src, "log", "-1", "--format=%cI", t], capture_output=True, text=True).stdout.strip()
        newer.append({"tag": t, "date": date, "notes": notes[:4000]})
data = {"at": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "current": cur, "latest": tags[-1] if tags else "", "tags": tags[-20:], "newer": newer, "auto": auto}
fd, tmp = tempfile.mkstemp(dir=os.path.dirname(out))
with os.fdopen(fd, "w") as f:
    json.dump(data, f, ensure_ascii=False)
os.chmod(tmp, 0o640)
os.replace(tmp, out)
PY
  chgrp "$GROUP" "${STATE}/available.json" 2>/dev/null || true
  log "verificação: atual ${cur}, mais recente $(tags | tail -n1)"
}

db_conf() {
  DB_NAME=""
  if [ -f "${ETC}/db.env" ]; then
    DB_NAME=$(grep -E '^DB_NAME=' "${ETC}/db.env" | cut -d= -f2-)
  fi
}

schema_version() {
  [ -n "$DB_NAME" ] || { echo ""; return; }
  mariadb -N "$DB_NAME" -e "SELECT v FROM settings WHERE k = 'schema_version'" 2>/dev/null || echo ""
}

run_install() {
  local args=""
  [ -f "${ETC}/install.conf" ] && args=$(grep -E '^INSTALL_ARGS=' "${ETC}/install.conf" | cut -d= -f2- | tr -d '"')
  # shellcheck disable=SC2086
  (cd "$SRC" && $INSTALL_CMD $args --strict) >> "$LOG" 2>&1
}

apply() {
  local tag="$1" cur prev backup="" schema_before schema_after
  [[ "$tag" =~ $TAG_RE ]] || { status error "Versão inválida: ${tag}"; return 1; }
  ensure_src >> "$LOG" 2>&1 || { status error "Repositório inacessível (chave de deploy?)." "$tag"; return 1; }
  git -C "$SRC" rev-parse -q --verify "refs/tags/${tag}" >/dev/null || { status error "A versão ${tag} não existe no repositório." "$tag"; return 1; }
  cur="$(current_version)"
  if [ "v${cur}" = "$tag" ]; then
    status ok "Já está na versão ${tag}." "$tag" "v${cur}"
    return 0
  fi
  prev="v${cur}"

  db_conf
  schema_before="$(schema_version)"
  if [ -n "$DB_NAME" ] && command -v mariadb-dump >/dev/null 2>&1; then
    mkdir -p "$BACKUPS"; chmod 0700 "$BACKUPS"
    backup="${BACKUPS}/db-$(date -u +%Y%m%d-%H%M%S)-${prev}.sql.gz"
    status running "Cópia de segurança da base de dados…" "$tag" "$prev"
    if ! mariadb-dump --single-transaction --quick --routines "$DB_NAME" | gzip > "$backup"; then
      rm -f "$backup"
      status error "Falhou a cópia de segurança da base de dados; atualização cancelada." "$tag" "$prev"
      return 1
    fi
    chmod 0600 "$backup"
    # guarda só as 5 cópias mais recentes
    find "$BACKUPS" -maxdepth 1 -name 'db-*.sql.gz' -printf '%T@ %p\n' | sort -rn | tail -n +6 | cut -d' ' -f2- | xargs -r rm -f
  fi

  status running "A instalar ${tag}…" "$tag" "$prev"
  git -C "$SRC" checkout --quiet --force "refs/tags/${tag}"
  if run_install && [ "v$(current_version)" = "$tag" ]; then
    status ok "Atualizado de ${prev} para ${tag}." "$tag" "$prev"
    return 0
  fi

  # ---------------- reversão ----------------
  log "instalação de ${tag} falhou; a reverter para ${prev}"
  status rolling_back "A instalação de ${tag} falhou. A repor ${prev}…" "$tag" "$prev"
  schema_after="$(schema_version)"
  if [ -n "$backup" ] && [ "$schema_after" != "$schema_before" ]; then
    log "esquema mudou (${schema_before} -> ${schema_after}); a repor a base de dados"
    gunzip -c "$backup" | mariadb "$DB_NAME" >> "$LOG" 2>&1 || log "ERRO ao repor a base de dados a partir de ${backup}"
  fi
  if git -C "$SRC" rev-parse -q --verify "refs/tags/${prev}" >/dev/null; then
    git -C "$SRC" checkout --quiet --force "refs/tags/${prev}"
    echo "$tag" >> "${STATE}/failed_tags"
    if run_install; then
      status failed "A atualização para ${tag} falhou e foi revertida para ${prev}. Ver o registo." "$tag" "$prev"
    else
      status failed "A atualização para ${tag} falhou e a reversão para ${prev} também. Intervenção manual necessária (ver registo)." "$tag" "$prev"
    fi
  else
    status failed "A atualização para ${tag} falhou e não existe a tag ${prev} para reverter. Intervenção manual necessária." "$tag" "$prev"
  fi
  return 1
}

with_lock() {
  exec 9>"$LOCK"
  if ! flock -n 9; then
    log "outra operação de atualização está em curso; pedido ignorado"
    return 0
  fi
  "$@"
}

auto() {
  check || return 0
  auto_enabled || return 0
  local hour latest cur
  hour=$(date +%-H)
  [[ " ${AUTO_HOURS} " == *" ${hour} "* ]] || return 0
  latest=$(tags | tail -n1)
  cur="$(current_version)"
  if [ -n "$latest" ] && ver_gt "${latest#v}" "$cur"; then
    if grep -qx "$latest" "${STATE}/failed_tags" 2>/dev/null; then
      log "automático: ${latest} já falhou antes; não volta a tentar (use o botão na Administração)"
      return 0
    fi
    log "atualização automática para ${latest}"
    apply "$latest"
  fi
}

process_request() {
  local f="${REQ}/request" req
  [ -f "$f" ] && [ ! -L "$f" ] || { rm -f "$f" 2>/dev/null || true; return 0; }
  req=$(head -c 64 "$f" | tr -d '\r\n')
  rm -f "$f"
  case "$req" in
    check) check ;;
    apply\ v*) apply "${req#apply }" ;;
    *) log "pedido inválido ignorado" ;;
  esac
}

case "${1:-}" in
  check)           with_lock check ;;
  apply)           [ -n "${2:-}" ] || { echo "uso: update.sh apply vX.Y.Z" >&2; exit 2; }; with_lock apply "$2" ;;
  auto)            with_lock auto ;;
  process-request) with_lock process_request ;;
  *) sed -n '2,17p' "$0"; exit 2 ;;
esac
