#!/usr/bin/env bash
# =====================================================================
# IDDMask v1.6.0 — rotação da chave-mestra (corre como root)
#
#   sudo /opt/iddmask/rotate-key.sh            pede confirmação
#   sudo /opt/iddmask/rotate-key.sh --yes      sem perguntas
#   opções: --no-backup (não faz a cópia de segurança antes)
#
# O que faz:
#   1. cópia de segurança (backup.sh run) e cópia do app.ini atual
#   2. gera master_key_N nova e acrescenta-a a [crypto] no app.ini
#   3. para o worker e o PHP-FPM
#   4. recifra chaves de projeto, chaves API, segredos 2FA e regras (uma transação)
#   5. muda current_version para N e volta a arrancar os serviços
#   6. verifica que tudo decifra (key:check)
#
# As chaves antigas FICAM no app.ini: são precisas para restaurar cópias de
# segurança anteriores à rotação. Os documentos não são recifrados (estão
# cifrados com as chaves de projeto, que só mudam de "embrulho").
# =====================================================================
set -eEuo pipefail
umask 027

ETC="${IDDM_ETC:-/etc/iddmask}"
INI="${ETC}/app.ini"
APP_USER="${IDDM_USER:-iddmask}"
CLI="${IDDM_CLI:-runuser -u ${APP_USER} -- env IDDMASK_CONFIG=${INI} php /var/www/iddmask/cli/iddmask.php}"
BACKUP="${IDDM_BACKUP:-/opt/iddmask/backup.sh}"

YES=0; DO_BACKUP=1
for a in "$@"; do
  case "$a" in
    --yes|-y) YES=1 ;;
    --no-backup) DO_BACKUP=0 ;;
    -h|--help) sed -n '2,20p' "$0"; exit 0 ;;
    *) echo "Opção desconhecida: $a" >&2; exit 2 ;;
  esac
done

say()  { printf '\033[1;36m[..]\033[0m %s\n' "$*"; }
ok()   { printf '\033[1;32m[ok]\033[0m %s\n' "$*"; }
die()  { printf '\033[1;31m[erro]\033[0m %s\n' "$*" >&2; exit 1; }
svc()  { [ "${IDDM_NO_SYSTEMCTL:-0}" = "1" ] || systemctl "$@"; }

[ "${IDDM_ALLOW_NONROOT:-0}" = "1" ] || [ "$(id -u)" -eq 0 ] || die "Correr como root (sudo)."
[ -f "$INI" ] || die "Configuração não encontrada: ${INI}"
command -v python3 >/dev/null || die "python3 em falta."

# --- lê [crypto]: versão atual e maior versão existente
read -r CUR MAX < <(python3 - "$INI" <<'PY'
import re, sys
sec = None; cur = None; vers = []
for line in open(sys.argv[1], encoding="utf-8"):
    s = line.strip()
    m = re.match(r"^\[(.+)\]$", s)
    if m:
        sec = m.group(1).strip(); continue
    if sec != "crypto": continue
    m = re.match(r"^master_key_(\d+)\s*=", s)
    if m: vers.append(int(m.group(1)))
    m = re.match(r"^current_version\s*=\s*\"?(\d+)", s)
    if m: cur = int(m.group(1))
if not vers: sys.exit("sem master_key em [crypto]")
print(cur if cur is not None else max(vers), max(vers))
PY
) || die "Não foi possível ler [crypto] em ${INI}."
NEW=$((MAX + 1))

echo "Chave-mestra atual: versão ${CUR}. Vai ser criada a versão ${NEW}."
echo "A plataforma fica parada durante a recifra (normalmente segundos)."
if [ "$YES" -ne 1 ]; then
  read -r -p "Continuar? (escreva SIM) " ans
  [ "$ans" = "SIM" ] || die "Cancelado."
fi

# --- 1. cópias de segurança
if [ "$DO_BACKUP" -eq 1 ]; then
  if [ -x "$BACKUP" ]; then
    say "A fazer cópia de segurança antes da rotação..."
    "$BACKUP" run || die "A cópia de segurança falhou: rotação cancelada (use --no-backup para ignorar)."
    ok "Cópia de segurança feita"
  else
    say "backup.sh não encontrado (${BACKUP}): sem cópia de segurança."
  fi
fi
STAMP=$(date -u +%Y%m%d-%H%M%S)
cp -p "$INI" "${INI}.antes-rotacao-${STAMP}"
ok "Cópia do app.ini: ${INI}.antes-rotacao-${STAMP}"

# --- 2. chave nova no app.ini (escrita atómica, mantém dono e permissões)
KEY=$(python3 -c 'import os,base64;print(base64.b64encode(os.urandom(32)).decode())')
ini_edit() {  # ini_edit add-key N KEY | ini_edit set-current N
  python3 - "$INI" "$@" <<'PY'
import os, re, sys, tempfile, shutil
path, op = sys.argv[1], sys.argv[2]
lines = open(path, encoding="utf-8").read().split("\n")
sec = None; start = end = None; last_key = None; cur_line = None
for i, line in enumerate(lines):
    s = line.strip()
    m = re.match(r"^\[(.+)\]$", s)
    if m:
        if sec == "crypto" and end is None: end = i
        sec = m.group(1).strip()
        if sec == "crypto": start = i
        continue
    if sec == "crypto":
        if re.match(r"^master_key_\d+\s*=", s): last_key = i
        if re.match(r"^current_version\s*=", s): cur_line = i
if start is None: sys.exit("secção [crypto] não encontrada")
if op == "add-key":
    n, key = sys.argv[3], sys.argv[4]
    lines.insert((last_key if last_key is not None else start) + 1, f'master_key_{n} = "{key}"')
elif op == "set-current":
    n = sys.argv[3]
    if cur_line is not None: lines[cur_line] = f"current_version = {n}"
    else: lines.insert((last_key if last_key is not None else start) + 1, f"current_version = {n}")
st = os.stat(path)
fd, tmp = tempfile.mkstemp(dir=os.path.dirname(path), prefix=".app.ini.")
with os.fdopen(fd, "w", encoding="utf-8") as f: f.write("\n".join(lines))
os.chmod(tmp, st.st_mode & 0o777)
try: os.chown(tmp, st.st_uid, st.st_gid)
except PermissionError: pass
os.replace(tmp, path)
PY
}
ini_edit add-key "$NEW" "$KEY"
unset KEY
ok "master_key_${NEW} acrescentada (current_version continua ${CUR})"

# --- 3. parar serviços (e garantir que voltam a arrancar, aconteça o que acontecer)
FPM=""
if [ "${IDDM_NO_SYSTEMCTL:-0}" != "1" ]; then
  FPM=$(systemctl list-units --type=service --all --no-legend 'php*-fpm.service' 2>/dev/null | awk '{print $1}' | grep -m1 'fpm' || true)
fi
restart_services() {
  svc start iddmask-worker >/dev/null 2>&1 || true
  if [ -n "$FPM" ]; then svc start "$FPM" >/dev/null 2>&1 || true; fi
}
trap restart_services EXIT
say "A parar o worker${FPM:+ e o ${FPM}}..."
svc stop iddmask-worker >/dev/null 2>&1 || true
if [ -n "$FPM" ]; then svc stop "$FPM" >/dev/null 2>&1 || true; fi

# --- 4. recifrar
say "A recifrar para a versão ${NEW}..."
if ! $CLI key:rotate --to="$NEW"; then
  die "A recifra falhou e foi desfeita (transação). A plataforma continua na versão ${CUR}; a chave ${NEW} ficou no app.ini sem uso."
fi

# --- 5. ativar a versão nova
ini_edit set-current "$NEW"
ok "current_version = ${NEW}"
restart_services
trap - EXIT

# --- 6. verificar
$CLI key:check || die "A verificação encontrou valores que não decifram (ver acima). Reponha ${INI}.antes-rotacao-${STAMP} se necessário."

cat <<TXT

Rotação concluída: a chave-mestra ativa é agora a versão ${NEW}.
  • Guarde já uma cópia do ${INI} novo FORA deste servidor.
  • NÃO apague as chaves antigas do app.ini: são precisas para restaurar
    cópias de segurança feitas antes desta rotação.
  • ${INI}.antes-rotacao-${STAMP} pode ser apagado depois de guardar o novo.
TXT
