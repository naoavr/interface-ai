#!/usr/bin/env bash
# =====================================================================
# IDDMask v1.5.0 — instalação nativa (sem Docker)
#
# Suportado: Debian 12 / 13, Ubuntu 22.04 / 24.04 (x86_64), numa VM dedicada.
# Pode ser executado várias vezes: atualiza o código e as dependências e
# não toca na configuração nem nas passwords já existentes.
#
# Uso:
#   sudo ./install.sh                  instala tudo (NLP + Ollama + MariaDB 11.8 + app PHP + worker + nginx)
#   sudo ./install.sh --no-mariadb     sem MariaDB (usar uma BD 11.7+ noutra máquina)
#   sudo ./install.sh --bind 10.0.0.5  serviço NLP a escutar nesse IP (PHP noutra máquina)
#   sudo ./install.sh --skip-tests     não corre os testes finais
#   sudo ./install.sh --web-listen 127.0.0.1:8080   onde o nginx escuta (omissão: 127.0.0.1:8080)
#   sudo ./install.sh --trust-proxy 10.0.0.9        IP do cloudflared, se correr noutra máquina
#                                                   (o nginx passa a escutar em todos os IPs e só aceita esse IP)
#   sudo ./install.sh --web-allow 10.0.1.0/24       acesso direto extra (IP ou rede), além do túnel
#   sudo ./install.sh --llm-model qwen2.5:7b        modelo local para a verificação adicional (≈5 GB; mais lento)
#   sudo ./install.sh --cloudflare-token <token>    instala o cloudflared com o token do túnel
#   sudo ./install.sh --strict          termina com erro se algum teste final falhar (usado nas atualizações)
#
# As opções usadas (exceto o token) ficam em /etc/iddmask/install.conf e são
# reaplicadas nas atualizações automáticas a partir do GitHub (update.sh).
# =====================================================================
set -euo pipefail

IDD_VERSION="2.8.0"
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

APP_USER="iddmask"
APP_ROOT="/opt/iddmask"
APP_DIR="${APP_ROOT}/nlp-service"
VENV="${APP_ROOT}/venv"
CONF_DIR="/etc/iddmask"
NLP_ENV="${CONF_DIR}/nlp.env"
DB_ENV="${CONF_DIR}/db.env"
UNIT="/etc/systemd/system/iddmask-nlp.service"
WORKER_UNIT="/etc/systemd/system/iddmask-worker.service"
APP_WEB="/var/www/iddmask"
SQL_DIR="${APP_ROOT}/sql"
DATA_DIR="/var/lib/iddmask"
STORAGE_DIR="${DATA_DIR}/storage"
APP_INI="${CONF_DIR}/app.ini"

DB_NAME="iddmask"
DB_USER="iddmask"
MARIADB_SERIES="11.8"
MARIADB_MIN="11.7"

WITH_MARIADB=1
BIND=""
RUN_TESTS=1
WEB_LISTEN="127.0.0.1:8080"
TRUST_PROXY=()
WEB_ALLOW=()
LLM_MODEL_ARG=""
CF_TOKEN=""
STRICT=0
SAVE_ARGS=""

# ---------------------------------------------------------------------
c_ok()   { printf '\033[1;32m[ok]\033[0m %s\n' "$*"; }
c_info() { printf '\033[1;34m[..]\033[0m %s\n' "$*"; }
c_warn() { printf '\033[1;33m[!!]\033[0m %s\n' "$*"; }
die()    { printf '\033[1;31m[erro]\033[0m %s\n' "$*" >&2; exit 1; }

ver_ge() { [ "$(printf '%s\n%s\n' "$2" "$1" | sort -V | head -n1)" = "$2" ]; }   # $1 >= $2
env_get() { grep -E "^$2=" "$1" 2>/dev/null | tail -n1 | cut -d= -f2- || true; }

while [ $# -gt 0 ]; do
  case "$1" in
    --no-mariadb) WITH_MARIADB=0; SAVE_ARGS="${SAVE_ARGS} --no-mariadb" ;;
    --bind) shift; BIND="${1:-}"; [ -n "$BIND" ] || die "--bind precisa de um IP"; SAVE_ARGS="${SAVE_ARGS} --bind=${BIND}" ;;
    --bind=*) BIND="${1#--bind=}"; SAVE_ARGS="${SAVE_ARGS} --bind=${BIND}" ;;
    --strict) STRICT=1 ;;
    --skip-tests) RUN_TESTS=0 ;;
    --web-listen) shift; WEB_LISTEN="${1:-}"; [ -n "$WEB_LISTEN" ] || die "--web-listen precisa de ip:porta"; SAVE_ARGS="${SAVE_ARGS} --web-listen=${WEB_LISTEN}" ;;
    --web-listen=*) WEB_LISTEN="${1#--web-listen=}"; SAVE_ARGS="${SAVE_ARGS} --web-listen=${WEB_LISTEN}" ;;
    --trust-proxy) shift; [ -n "${1:-}" ] || die "--trust-proxy precisa de um IP"; TRUST_PROXY+=("$1"); SAVE_ARGS="${SAVE_ARGS} --trust-proxy=$1" ;;
    --trust-proxy=*) TRUST_PROXY+=("${1#--trust-proxy=}"); SAVE_ARGS="${SAVE_ARGS} --trust-proxy=${1#--trust-proxy=}" ;;
    --web-allow) shift; [ -n "${1:-}" ] || die "--web-allow precisa de um IP ou rede"; WEB_ALLOW+=("$1"); SAVE_ARGS="${SAVE_ARGS} --web-allow=$1" ;;
    --web-allow=*) WEB_ALLOW+=("${1#--web-allow=}"); SAVE_ARGS="${SAVE_ARGS} --web-allow=${1#--web-allow=}" ;;
    --llm-model) shift; LLM_MODEL_ARG="${1:-}"; [ -n "$LLM_MODEL_ARG" ] || die "--llm-model precisa do nome do modelo"; SAVE_ARGS="${SAVE_ARGS} --llm-model=${LLM_MODEL_ARG}" ;;
    --llm-model=*) LLM_MODEL_ARG="${1#--llm-model=}"; SAVE_ARGS="${SAVE_ARGS} --llm-model=${LLM_MODEL_ARG}" ;;
    --cloudflare-token) shift; CF_TOKEN="${1:-}"; [ -n "$CF_TOKEN" ] || die "--cloudflare-token precisa do token" ;;
    --cloudflare-token=*) CF_TOKEN="${1#--cloudflare-token=}" ;;
    -h|--help) sed -n '2,24p' "$0"; exit 0 ;;
    *) die "Opção desconhecida: $1" ;;
  esac
  shift
done

# ---------------------------------------------------------------------
# 0. Verificações
# ---------------------------------------------------------------------
[ "$(id -u)" -eq 0 ] || die "Executar como root (sudo ./install.sh)."
[ -f "${SRC_DIR}/nlp-service/requirements.txt" ] || die "Executar a partir da pasta descompactada do IDDMask."
[ "$(uname -m)" = "x86_64" ] || die "Só x86_64 é suportado."

. /etc/os-release
case "${ID}:${VERSION_ID}" in
  debian:12|debian:13|ubuntu:22.04|ubuntu:24.04) c_ok "Sistema: ${PRETTY_NAME}" ;;
  *) die "Sistema não suportado: ${PRETTY_NAME}. Suportados: Debian 12/13, Ubuntu 22.04/24.04." ;;
esac

MEM_MB=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)
if [ "$MEM_MB" -lt 5500 ]; then
  c_warn "RAM: ${MEM_MB} MB. Recomendados 6–8 GB (spaCy lg ~1 GB por worker + Ollama/bge-m3 ~2 GB)."
fi

echo
c_info "IDDMask v${IDD_VERSION} — instalação nativa"
echo

# ---------------------------------------------------------------------
# 1. Pacotes do sistema
# ---------------------------------------------------------------------
c_info "A instalar pacotes do sistema..."
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq --no-install-recommends \
  python3 python3-venv python3-pip curl ca-certificates gnupg openssl zstd rsync \
  tesseract-ocr tesseract-ocr-por tesseract-ocr-eng \
  php-cli php-fpm php-mysql php-curl php-mbstring php-intl nginx git openssh-client >/dev/null
c_ok "Pacotes do sistema"

# LibreOffice sem interface: converte .doc/.xls/.ppt/.odt/.ods/.odp/.rtf antes da extração
c_info "A instalar o LibreOffice (sem interface) para formatos antigos..."
if apt-get install -y -qq --no-install-recommends \
     libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-impress-nogui >/dev/null 2>&1 \
   || apt-get install -y -qq --no-install-recommends \
     libreoffice-writer libreoffice-calc libreoffice-impress >/dev/null 2>&1; then
  c_ok "LibreOffice"
else
  c_warn "LibreOffice não instalado: os formatos antigos (.doc, .xls, .ppt, .odt, .ods, .odp, .rtf) ficam indisponíveis."
fi

PYV=$(python3 -c 'import sys; print(f"{sys.version_info[0]}.{sys.version_info[1]}")')
PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
ver_ge "$PHPV" "8.1" || die "PHP ${PHPV} não suportado (8.1+)."
for ext in pdo_mysql sodium curl mbstring; do
  php -m | grep -qi "^${ext}$" || die "Extensão PHP em falta: ${ext}"
done
c_ok "PHP ${PHPV}"

case "$PYV" in
  3.10|3.11|3.12|3.13) c_ok "Python ${PYV}" ;;
  *) die "Python ${PYV} não suportado (3.10 a 3.13)." ;;
esac

# ---------------------------------------------------------------------
# 2. Utilizador e código
# ---------------------------------------------------------------------
if ! id "$APP_USER" >/dev/null 2>&1; then
  useradd --system --home-dir "$APP_ROOT" --shell /usr/sbin/nologin "$APP_USER"
  c_ok "Utilizador de sistema '${APP_USER}' criado"
fi

install -d -m 0750 -o root -g "$APP_USER" "$APP_ROOT" "$APP_DIR"
rsync -a --delete --exclude '__pycache__' --exclude '.pytest_cache' "${SRC_DIR}/nlp-service/" "${APP_DIR}/"
chown -R root:"$APP_USER" "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0750 {} +
find "$APP_DIR" -type f -exec chmod 0640 {} +
c_ok "Código em ${APP_DIR}"

# ---------------------------------------------------------------------
# 3. Ambiente Python
# ---------------------------------------------------------------------
if [ -x "${VENV}/bin/python" ]; then
  VENV_PYV=$("${VENV}/bin/python" -c 'import sys; print(f"{sys.version_info[0]}.{sys.version_info[1]}")' 2>/dev/null || echo "?")
  if [ "$VENV_PYV" != "$PYV" ]; then
    c_warn "venv criado com Python ${VENV_PYV}; a recriar para ${PYV}"
    rm -rf "$VENV"
  fi
fi
if [ ! -x "${VENV}/bin/python" ]; then
  python3 -m venv "$VENV"
fi

c_info "A instalar dependências Python (pode demorar alguns minutos)..."
"${VENV}/bin/pip" install -q --upgrade pip
"${VENV}/bin/pip" install -q -r "${APP_DIR}/requirements.txt"
c_ok "Dependências Python"

# ---------------------------------------------------------------------
# 4. Configuração
# ---------------------------------------------------------------------
install -d -m 0750 -o root -g "$APP_USER" "$CONF_DIR"
if [ ! -f "$NLP_ENV" ]; then
  cp "${SRC_DIR}/config/nlp.env.example" "$NLP_ENV"
  TOKEN=$(openssl rand -hex 32)
  sed -i "s/^SERVICE_TOKEN=.*/SERVICE_TOKEN=${TOKEN}/" "$NLP_ENV"
  c_ok "Configuração criada em ${NLP_ENV} (token gerado)"
else
  c_ok "Configuração existente mantida (${NLP_ENV})"
  # tipos novos (v1.9.0, v2.0.0 e v2.2.2), só se a lista ainda for uma das predefinições antigas
  OLD_TYPES="PESSOA,MORADA,CODIGO_POSTAL,NIF,NISS,CC,IBAN,CARTAO_PAGAMENTO,TELEFONE,EMAIL,MATRICULA,IP"
  NEW_TYPES="${OLD_TYPES},EMPRESA,IDENTIFICADOR,DATA_NASCIMENTO,PROCESSO,SEGREDO"
  if grep -qx "DEFAULT_TYPES=${OLD_TYPES}" "$NLP_ENV" || grep -qx "DEFAULT_TYPES=${OLD_TYPES},EMPRESA,IDENTIFICADOR" "$NLP_ENV" \
     || grep -qx "DEFAULT_TYPES=${OLD_TYPES},EMPRESA,IDENTIFICADOR,DATA_NASCIMENTO,PROCESSO" "$NLP_ENV"; then
    sed -i "s/^DEFAULT_TYPES=.*/DEFAULT_TYPES=${NEW_TYPES}/" "$NLP_ENV"
    c_ok "Tipos ativos por omissão atualizados (empresa, n.º de cliente, data de nascimento, n.º de processo, segredos)"
  fi
  grep -q '^LLM_MODEL=' "$NLP_ENV" || printf '\n# Verificação adicional com modelo local (vazio = desligada)\nLLM_MODEL=\nLLM_TIMEOUT=300\n' >> "$NLP_ENV"
fi
if [ -n "$BIND" ]; then
  sed -i "s/^BIND_HOST=.*/BIND_HOST=${BIND}/" "$NLP_ENV"
  c_ok "BIND_HOST=${BIND}"
fi
chown root:"$APP_USER" "$NLP_ENV"
chmod 0640 "$NLP_ENV"

SPACY_MODEL=$(env_get "$NLP_ENV" SPACY_MODEL); SPACY_MODEL=${SPACY_MODEL:-pt_core_news_lg}
EMBED_MODEL=$(env_get "$NLP_ENV" EMBED_MODEL); EMBED_MODEL=${EMBED_MODEL:-bge-m3}
OLLAMA_URL=$(env_get "$NLP_ENV" OLLAMA_URL); OLLAMA_URL=${OLLAMA_URL:-http://127.0.0.1:11434}

if ! "${VENV}/bin/python" -c "import ${SPACY_MODEL}" >/dev/null 2>&1; then
  c_info "A descarregar o modelo spaCy ${SPACY_MODEL}..."
  "${VENV}/bin/python" -m spacy download "$SPACY_MODEL" >/dev/null
fi
c_ok "Modelo spaCy ${SPACY_MODEL}"

# ---------------------------------------------------------------------
# 5. Ollama (embeddings locais)
# ---------------------------------------------------------------------
if ! command -v ollama >/dev/null 2>&1; then
  c_info "A instalar o Ollama..."
  curl -fsSL https://ollama.com/install.sh | sh >/dev/null
fi
systemctl enable --now ollama >/dev/null 2>&1 || true

for _ in $(seq 1 30); do
  curl -fs "${OLLAMA_URL}/api/tags" >/dev/null 2>&1 && break
  sleep 2
done
curl -fs "${OLLAMA_URL}/api/tags" >/dev/null 2>&1 || die "Ollama não responde em ${OLLAMA_URL} (journalctl -u ollama)."

if ! curl -fs "${OLLAMA_URL}/api/tags" | grep -q "\"${EMBED_MODEL}[\":]"; then
  c_info "A descarregar o modelo de embeddings ${EMBED_MODEL}..."
  OLLAMA_HOST="${OLLAMA_URL#http://}" ollama pull "$EMBED_MODEL" >/dev/null
fi
c_ok "Ollama + ${EMBED_MODEL}"

# modelo local para a verificação adicional (opcional)
if [ -n "$LLM_MODEL_ARG" ]; then
  if ! curl -fs "${OLLAMA_URL}/api/tags" | grep -q "\"${LLM_MODEL_ARG}[\":]"; then
    c_info "A descarregar o modelo local ${LLM_MODEL_ARG} (pode demorar vários minutos)..."
    OLLAMA_HOST="${OLLAMA_URL#http://}" ollama pull "$LLM_MODEL_ARG" >/dev/null || die "Não foi possível descarregar ${LLM_MODEL_ARG}."
  fi
  sed -i "s/^LLM_MODEL=.*/LLM_MODEL=${LLM_MODEL_ARG}/" "$NLP_ENV"
  c_ok "Modelo local ${LLM_MODEL_ARG} (verificação adicional, a ativar por projeto)"
fi

# ---------------------------------------------------------------------
# 6. MariaDB 11.8
# ---------------------------------------------------------------------
if [ "$WITH_MARIADB" -eq 1 ]; then
  if command -v mysqld >/dev/null 2>&1 && ! command -v mariadbd >/dev/null 2>&1 \
     && mysqld --version 2>/dev/null | grep -qi mysql; then
    die "MySQL detetado nesta máquina. O IDDMask precisa de MariaDB ${MARIADB_MIN}+ (ou usar --no-mariadb)."
  fi

  if ! command -v mariadbd >/dev/null 2>&1 && ! command -v mysqld >/dev/null 2>&1; then
    CAND=$(apt-cache policy mariadb-server 2>/dev/null | awk '/Candidate:/ {print $2}')
    CAND_V=$(echo "$CAND" | sed -E 's/^[0-9]+://; s/^([0-9]+\.[0-9]+).*/\1/')
    if [ -n "$CAND_V" ] && [ "$CAND" != "(none)" ] && ver_ge "$CAND_V" "$MARIADB_MIN"; then
      c_info "A instalar MariaDB ${CAND_V} da distribuição..."
    else
      c_info "A configurar o repositório oficial MariaDB ${MARIADB_SERIES}..."
      curl -fsSL https://r.mariadb.com/downloads/mariadb_repo_setup \
        | bash -s -- --mariadb-server-version="mariadb-${MARIADB_SERIES}" --skip-maxscale >/dev/null
      apt-get update -qq
    fi
    apt-get install -y -qq mariadb-server mariadb-client >/dev/null
  fi
  systemctl enable --now mariadb >/dev/null 2>&1 || true

  DBV=$(mariadb -N -e 'SELECT VERSION()' 2>/dev/null | sed -E 's/^([0-9]+\.[0-9]+).*/\1/') \
    || die "Não foi possível ligar ao MariaDB como root (socket)."
  ver_ge "$DBV" "$MARIADB_MIN" || die "MariaDB ${DBV} instalado; é preciso ${MARIADB_MIN}+ (tipo VECTOR). Atualizar manualmente ou usar --no-mariadb."
  c_ok "MariaDB ${DBV}"

  if [ ! -f "$DB_ENV" ]; then
    DB_PASS=$(openssl rand -base64 32 | tr -dc 'A-Za-z0-9' | head -c 32)
    umask 077
    cat > "$DB_ENV" <<EOF
# IDDMask v${IDD_VERSION} — credenciais da base de dados (usadas pelo PHP)
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=${DB_NAME}
DB_USER=${DB_USER}
DB_PASS=${DB_PASS}
EOF
    umask 022
    chmod 0600 "$DB_ENV"
  fi
  DB_PASS=$(env_get "$DB_ENV" DB_PASS)

  mariadb <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES
  ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost', '${DB_USER}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
  c_ok "Base de dados '${DB_NAME}' (credenciais em ${DB_ENV})"
else
  c_warn "MariaDB não instalado (--no-mariadb). Preencher [db] em ${APP_INI} com uma BD MariaDB ${MARIADB_MIN}+."
fi

# ---------------------------------------------------------------------
# 7. Serviço systemd
# ---------------------------------------------------------------------
install -m 0644 "${SRC_DIR}/systemd/iddmask-nlp.service" "$UNIT"
systemctl daemon-reload
systemctl enable iddmask-nlp >/dev/null 2>&1
systemctl restart iddmask-nlp
c_info "A arrancar o serviço NLP (o modelo spaCy demora a carregar)..."

BIND_HOST=$(env_get "$NLP_ENV" BIND_HOST); BIND_HOST=${BIND_HOST:-127.0.0.1}
BIND_PORT=$(env_get "$NLP_ENV" BIND_PORT); BIND_PORT=${BIND_PORT:-8090}
URL="http://${BIND_HOST}:${BIND_PORT}"
[ "$BIND_HOST" = "0.0.0.0" ] && URL="http://127.0.0.1:${BIND_PORT}"

UP=0
for _ in $(seq 1 90); do
  if curl -fs "${URL}/health" >/dev/null 2>&1; then UP=1; break; fi
  systemctl is-failed --quiet iddmask-nlp && break
  sleep 2
done
[ "$UP" -eq 1 ] || die "O serviço não arrancou. Ver: journalctl -u iddmask-nlp -n 50"
c_ok "Serviço iddmask-nlp ativo em ${URL}"

# ---------------------------------------------------------------------
# 8. Aplicação PHP, configuração, esquema e worker
# ---------------------------------------------------------------------
install -d -m 0750 -o root -g "$APP_USER" "$APP_WEB" "$SQL_DIR"
rsync -a --delete "${SRC_DIR}/app/" "${APP_WEB}/"
rsync -a --delete "${SRC_DIR}/sql/" "${SQL_DIR}/"
# v2.7.0: extensão do browser, para descarregar em Acesso e segurança
if [ -d "${SRC_DIR}/extension" ]; then
  (cd "${SRC_DIR}/extension" && python3 -c 'import os, sys, zipfile
z = zipfile.ZipFile(sys.argv[1], "w", zipfile.ZIP_DEFLATED)
for root, _, files in os.walk("."):
    for f in sorted(files):
        z.write(os.path.join(root, f), os.path.relpath(os.path.join(root, f), "."))
z.close()' "${APP_WEB}/assets/iddmask-extension.zip")
fi
chown -R root:"$APP_USER" "$APP_WEB" "$SQL_DIR"
find "$APP_WEB" "$SQL_DIR" -type d -exec chmod 0750 {} +
find "$APP_WEB" "$SQL_DIR" -type f -exec chmod 0640 {} +
# o nginx (www-data) só precisa de ler /assets: atravessa a raiz (0751, sem listar) e lê os estáticos.
# lib/, views/, cli/ e index.php continuam só para root e iddmask.
chmod 0751 "$APP_WEB"
find "${APP_WEB}/assets" -type d -exec chmod 0755 {} +
find "${APP_WEB}/assets" -type f -exec chmod 0644 {} +
install -d -m 0700 -o "$APP_USER" -g "$APP_USER" "$DATA_DIR" "$STORAGE_DIR"
c_ok "Aplicação em ${APP_WEB}"

NEW_MASTER=0
if [ ! -f "$APP_INI" ]; then
  MASTER=$(openssl rand -base64 32)
  NLP_TOKEN=$(env_get "$NLP_ENV" SERVICE_TOKEN)
  if [ "$WITH_MARIADB" -eq 1 ]; then
    DBH=$(env_get "$DB_ENV" DB_HOST); DBP=$(env_get "$DB_ENV" DB_PORT)
    DBN=$(env_get "$DB_ENV" DB_NAME); DBU=$(env_get "$DB_ENV" DB_USER); DBW=$(env_get "$DB_ENV" DB_PASS)
  else
    DBH="127.0.0.1"; DBP="3306"; DBN="iddmask"; DBU="iddmask"; DBW=""
  fi
  umask 027
  cat > "$APP_INI" <<INI
; IDDMask v${IDD_VERSION} — configuração da aplicação PHP
; ATENÇÃO: master_key_1 cifra TODOS os dados. Sem ela os dados ficam
; irrecuperáveis. Guarde uma cópia num local seguro, fora deste servidor.

[db]
host = ${DBH}
port = ${DBP}
name = ${DBN}
user = ${DBU}
pass = "${DBW}"

[crypto]
master_key_1 = "${MASTER}"
current_version = 1

[nlp]
url = ${URL}
token = ${NLP_TOKEN}

[anthropic]
api_url = https://api.anthropic.com
api_version = 2023-06-01
; Chave da plataforma (opcional): usada só por utilizadores sem chave própria
; a quem o administrador a autorizou (user:platform <email> on).
platform_key =
default_model = claude-sonnet-5-5
max_tokens = 4096
timeout = 300

; Outros fornecedores (v2.3.0). Os modelos de cada um são acrescentados em
; Administração › Modelos e preços. Sem platform_key, cada pessoa usa a sua chave.
[openai]
api_url = https://api.openai.com/v1
platform_key =

[gemini]
api_url = https://generativelanguage.googleapis.com/v1beta/openai
platform_key =

[mistral]
api_url = https://api.mistral.ai/v1
platform_key =

[local]
; servidor próprio compatível com OpenAI, sem custo (ex.: Ollama http://127.0.0.1:11434/v1)
; vazio = desligado
api_url =
api_key =

[models]
; modelos usados quando um projeto tem o modelo «auto» (e para resumir conversas longas)
fast = claude-haiku-5-5
balanced = claude-sonnet-5-5
strong = claude-opus-5-5

[storage]
dir = ${STORAGE_DIR}

[app]
max_upload_mb = 100
search_top_k = 8

[web]
; endereço público (o do túnel Cloudflare): usado nas ligações dos emails
base_url =

[mail]
; SMTP para a recuperação da palavra-passe por email (vazio = desligado)
host =
port = 587
encryption = starttls
user =
pass = ""
from =
from_name = IDDMask
INI
  umask 022
  c_ok "Configuração criada em ${APP_INI} (chave-mestra gerada)"
  NEW_MASTER=1
else
  c_ok "Configuração existente mantida (${APP_INI})"
fi
# v1.6.0: secções novas em configurações antigas (só acrescenta o que falta)
if ! grep -q '^\[mail\]' "$APP_INI"; then
  { echo; echo "[mail]"
    echo "; SMTP para a recuperação da palavra-passe por email (vazio = desligado)"
    echo "host ="; echo "port = 587"; echo "encryption = starttls"; echo "user ="; echo 'pass = ""'
    echo "from ="; echo "from_name = IDDMask"; } >> "$APP_INI"
  c_ok "Secção [mail] acrescentada a ${APP_INI} (por configurar)"
fi
if ! grep -q '^\[web\]' "$APP_INI"; then
  { echo; echo "[web]"; echo "; endereço público (o do túnel Cloudflare): usado nas ligações dos emails"; echo "base_url ="; } >> "$APP_INI"
fi
# v2.6.0: entrada única por OpenID Connect (desligada até haver issuer e client_id)
for SEC in microsoft google oidc; do
  if ! grep -q "^\[sso_${SEC}\]" "$APP_INI"; then
    case "$SEC" in
      microsoft) HINT="https://login.microsoftonline.com/<id do tenant>/v2.0" ;;
      google)    HINT="https://accounts.google.com" ;;
      oidc)      HINT="https://<fornecedor OpenID Connect>" ;;
    esac
    { echo; echo "[sso_${SEC}]"; echo "; entrada única: issuer = ${HINT}"
      echo "; endereço de retorno a registar no fornecedor: <base_url>/login/sso/${SEC}/callback"
      echo "issuer ="; echo "client_id ="; echo 'client_secret = ""'; echo "allowed_domains ="
      echo "auto_create = 0"; echo "skip_2fa = 1"; } >> "$APP_INI"
    c_ok "Secção [sso_${SEC}] acrescentada a ${APP_INI} (por configurar)"
  fi
done
# v2.3.0: outros fornecedores de IA (desligados até haver chave ou endereço)
for SEC in openai gemini mistral local; do
  if ! grep -q "^\[${SEC}\]" "$APP_INI"; then
    case "$SEC" in
      openai)  URLV="https://api.openai.com/v1" ;;
      gemini)  URLV="https://generativelanguage.googleapis.com/v1beta/openai" ;;
      mistral) URLV="https://api.mistral.ai/v1" ;;
      local)   URLV="" ;;
    esac
    if [ "$SEC" = "local" ]; then
      { echo; echo "[local]"; echo "; servidor próprio compatível com OpenAI, sem custo (ex.: Ollama http://127.0.0.1:11434/v1); vazio = desligado"
        echo "api_url ="; echo "api_key ="; } >> "$APP_INI"
    else
      { echo; echo "[${SEC}]"; echo "api_url = ${URLV}"; echo "platform_key ="; } >> "$APP_INI"
    fi
    c_ok "Secção [${SEC}] acrescentada a ${APP_INI} (por configurar)"
  fi
done
chown root:"$APP_USER" "$APP_INI"
chmod 0640 "$APP_INI"

PHPCLI="runuser -u ${APP_USER} -- env IDDMASK_CONFIG=${APP_INI} IDDMASK_SQL_DIR=${SQL_DIR} php ${APP_WEB}/cli/iddmask.php"
install -m 0644 "${SRC_DIR}/systemd/iddmask-worker.service" "$WORKER_UNIT"
systemctl daemon-reload
DB_SET=$(env_get "$APP_INI" pass | tr -d '"')
if [ "$WITH_MARIADB" -eq 1 ] || [ -n "$DB_SET" ]; then
  $PHPCLI migrate || die "Falha ao criar/atualizar o esquema da base de dados."
  systemctl enable iddmask-worker >/dev/null 2>&1
  systemctl restart iddmask-worker
  c_ok "Worker iddmask-worker ativo"
else
  c_warn "Base de dados por configurar: preencher [db] em ${APP_INI}, depois:"
  c_warn "  ${PHPCLI} migrate && systemctl enable --now iddmask-worker"
fi

# ---------------------------------------------------------------------
# 9. Interface web: PHP-FPM (pool dedicado) + nginx (só local) + túnel
# ---------------------------------------------------------------------
install -d -m 0700 -o "$APP_USER" -g "$APP_USER" "${DATA_DIR}/sessions" "${DATA_DIR}/tmp"
install -d -m 0750 -o "$APP_USER" -g "$APP_USER" /var/log/iddmask

MAX_MB=$(env_get "$APP_INI" max_upload_mb); MAX_MB=${MAX_MB:-100}
FPM_POOL_DIR="/etc/php/${PHPV}/fpm/pool.d"
[ -d "$FPM_POOL_DIR" ] || die "PHP-FPM ${PHPV} não encontrado (${FPM_POOL_DIR})."
sed -e "s/__UPLOAD_MB__/${MAX_MB}/" -e "s/__POST_MB__/$((MAX_MB + 10))/" \
  "${SRC_DIR}/config/php-fpm-iddmask.conf" > "${FPM_POOL_DIR}/iddmask.conf"
systemctl enable "php${PHPV}-fpm" >/dev/null 2>&1 || true
systemctl restart "php${PHPV}-fpm"
c_ok "PHP-FPM ${PHPV} (pool iddmask)"

# v1.7.0: com o cloudflared noutra máquina, o nginx escuta em todos os IPs (0.0.0.0) em vez de um IP
# fixo: se o IP do contentor/VM mudar (DHCP), o nginx continua a arrancar. Quem pode entrar é decidido
# pelo IP de origem (geo abaixo): o próprio servidor, o cloudflared (--trust-proxy) e --web-allow.
WEB_PORT="${WEB_LISTEN##*:}"
WEB_HOST="${WEB_LISTEN%:*}"
if [ "${#TRUST_PROXY[@]}" -gt 0 ] || [ "${#WEB_ALLOW[@]}" -gt 0 ]; then
  case "$WEB_HOST" in
    127.0.0.1|localhost|0.0.0.0) ;;
    *) c_info "nginx: ${WEB_LISTEN} -> 0.0.0.0:${WEB_PORT} (não depende do IP; só aceita o túnel e --web-allow)"
       WEB_LISTEN="0.0.0.0:${WEB_PORT}" ;;
  esac
fi
REAL_IPS=""
ALLOW_FROM=""
for ip in "${TRUST_PROXY[@]}"; do
  REAL_IPS="${REAL_IPS}    set_real_ip_from ${ip};\n"
  ALLOW_FROM="${ALLOW_FROM}    ${ip} 1;\n"
done
for ip in "${WEB_ALLOW[@]}"; do
  ALLOW_FROM="${ALLOW_FROM}    ${ip} 1;\n"
done
sed -e "s|__LISTEN__|${WEB_LISTEN}|" -e "s|__BODY_MB__|$((MAX_MB + 10))|" -e "s|__REAL_IP_FROM__|${REAL_IPS}|" \
    -e "s|__ALLOW_FROM__|${ALLOW_FROM}|" \
  "${SRC_DIR}/config/nginx-iddmask.conf" > /etc/nginx/sites-available/iddmask
ln -sf /etc/nginx/sites-available/iddmask /etc/nginx/sites-enabled/iddmask
nginx -t >/dev/null 2>&1 || { nginx -t; die "Configuração nginx inválida."; }
systemctl enable nginx >/dev/null 2>&1 || true
systemctl reload nginx 2>/dev/null || systemctl restart nginx
WEB_URL="http://${WEB_LISTEN}"
TUNNEL_URL="$WEB_URL"
if [ "${WEB_LISTEN%%:*}" = "0.0.0.0" ]; then
  WEB_URL="http://127.0.0.1:${WEB_LISTEN##*:}"
  TUNNEL_URL="http://$(hostname -I 2>/dev/null | awk '{print $1}'):${WEB_LISTEN##*:}"
fi
c_ok "nginx a servir a interface em ${TUNNEL_URL}"

if [ -n "$CF_TOKEN" ]; then
  if ! command -v cloudflared >/dev/null 2>&1; then
    c_info "A instalar o cloudflared..."
    install -d -m 0755 /usr/share/keyrings
    curl -fsSL https://pkg.cloudflare.com/cloudflare-main.gpg -o /usr/share/keyrings/cloudflare-main.gpg
    echo "deb [signed-by=/usr/share/keyrings/cloudflare-main.gpg] https://pkg.cloudflare.com/cloudflared any main" \
      > /etc/apt/sources.list.d/cloudflared.list
    apt-get update -qq
    apt-get install -y -qq cloudflared >/dev/null
  fi
  if systemctl list-unit-files cloudflared.service >/dev/null 2>&1 && systemctl is-enabled --quiet cloudflared 2>/dev/null; then
    c_ok "cloudflared já instalado como serviço (token não alterado)"
  else
    cloudflared service install "$CF_TOKEN" >/dev/null 2>&1 || die "Falha ao instalar o serviço cloudflared (token inválido?)."
    c_ok "Túnel Cloudflare instalado como serviço"
  fi
fi

# ---------------------------------------------------------------------
# 10. Atualizações a partir do GitHub (tags vX.Y.Z)
# ---------------------------------------------------------------------
UPD_STATE="/var/lib/iddmask-update"
UPD_REQ="${DATA_DIR}/update-request"
install -d -m 0750 -o root -g "$APP_USER" "$UPD_STATE"
install -d -m 0700 -o root -g root "${UPD_STATE}/backups"
install -d -m 0750 -o "$APP_USER" -g "$APP_USER" "$UPD_REQ"
install -m 0750 -o root -g root "${SRC_DIR}/update.sh" "${APP_ROOT}/update.sh"

if [ ! -f "${CONF_DIR}/update.conf" ]; then
  cat > "${CONF_DIR}/update.conf" <<UPC
# IDDMask — origem das atualizações (só tags vX.Y.Z)
REPO=git@github.com:naoavr/interface-ai.git
# horas (hora local) em que a atualização automática pode correr, se estiver ligada
AUTO_HOURS="2 3 4 5"
UPC
  chmod 0640 "${CONF_DIR}/update.conf"
fi
if [ ! -f "${CONF_DIR}/deploy_key" ]; then
  ssh-keygen -q -t ed25519 -N "" -C "iddmask-deploy@$(hostname)" -f "${CONF_DIR}/deploy_key"
  chmod 0600 "${CONF_DIR}/deploy_key"
  NEW_DEPLOY_KEY=1
else
  NEW_DEPLOY_KEY=0
fi
# chave publicada pelo GitHub (docs: GitHub's SSH key fingerprints)
echo "github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl" > "${CONF_DIR}/github_known_hosts"
install -m 0640 -o root -g "$APP_USER" "${CONF_DIR}/deploy_key.pub" "${UPD_STATE}/deploy_key.pub"
echo "INSTALL_ARGS=\"${SAVE_ARGS# }\"" > "${CONF_DIR}/install.conf"
chmod 0600 "${CONF_DIR}/install.conf"

for u in iddmask-update.service iddmask-update.path iddmask-update-check.service iddmask-update-check.timer; do
  install -m 0644 "${SRC_DIR}/systemd/${u}" "/etc/systemd/system/${u}"
done
systemctl daemon-reload
systemctl enable --now iddmask-update.path >/dev/null 2>&1
systemctl enable --now iddmask-update-check.timer >/dev/null 2>&1
c_ok "Atualizações pelo GitHub configuradas (Administração > Atualizações)"

# ---------------------------------------------------------------------
# 10b. Cópias de segurança diárias
# ---------------------------------------------------------------------
install -d -m 0750 -o root -g "$APP_USER" /var/lib/iddmask-backup
install -d -m 0750 -o "$APP_USER" -g "$APP_USER" "${DATA_DIR}/backup-request"
install -m 0750 -o root -g root "${SRC_DIR}/backup.sh" "${APP_ROOT}/backup.sh"
install -m 0750 -o root -g root "${SRC_DIR}/rotate-key.sh" "${APP_ROOT}/rotate-key.sh"
if [ ! -f "${CONF_DIR}/backup.conf" ]; then
  cat > "${CONF_DIR}/backup.conf" <<BKC
# IDDMask — cópias de segurança (backup.sh)
# Pasta de destino: pode ser um disco ou partilha montada (NFS/SMB, ex.: o QNAP).
BACKUP_DIR=/var/backups/iddmask
# Quantas cópias diárias e semanais guardar
KEEP_DAILY=7
KEEP_WEEKLY=4
# 1 = incluir a chave-mestra (app.ini) nas cópias. NÃO recomendado: quem tiver
# a cópia decifra tudo. Guarde o app.ini à parte, noutro local.
INCLUDE_MASTER_KEY=0
BKC
  chmod 0640 "${CONF_DIR}/backup.conf"
fi
for u in iddmask-backup.service iddmask-backup.timer iddmask-backup-request.service iddmask-backup-request.path; do
  install -m 0644 "${SRC_DIR}/systemd/${u}" "/etc/systemd/system/${u}"
done
systemctl daemon-reload
systemctl enable --now iddmask-backup.timer >/dev/null 2>&1
systemctl enable --now iddmask-backup-request.path >/dev/null 2>&1
c_ok "Cópias de segurança diárias (01h30) configuradas (Administração > Cópias de segurança)"

# ---------------------------------------------------------------------
# 11. Testes finais
# ---------------------------------------------------------------------
if [ "$RUN_TESTS" -eq 1 ]; then
  TOKEN=$(env_get "$NLP_ENV" SERVICE_TOKEN)
  FAIL=0

  HEALTH=$(curl -fs "${URL}/health")
  echo "$HEALTH" | grep -q '"por"' && c_ok "OCR em português" || { c_warn "Tesseract sem 'por'"; FAIL=1; }
  echo "$HEALTH" | grep -q '"model_present":true' && c_ok "Embeddings disponíveis" || { c_warn "Modelo de embeddings não encontrado"; FAIL=1; }
  if echo "$HEALTH" | grep -q '"libreoffice":true'; then c_ok "LibreOffice (formatos antigos)"
  else c_warn "LibreOffice não encontrado: .doc/.xls/.ppt/.odt/.ods/.odp/.rtf ficam indisponíveis"; fi

  DET=$(curl -fs -H "X-Service-Token: ${TOKEN}" -H 'Content-Type: application/json' \
        -d '{"text":"O cliente João Pereira, NIF 123456789, telemóvel 912 345 678."}' "${URL}/detect" || true)
  echo "$DET" | grep -q '"NIF"' && echo "$DET" | grep -q '"TELEFONE"' \
    && c_ok "Deteção (NIF, telefone)" || { c_warn "Deteção falhou: ${DET:0:200}"; FAIL=1; }

  EMB=$(curl -fs -H "X-Service-Token: ${TOKEN}" -H 'Content-Type: application/json' \
        -d '{"texts":["teste de embeddings"]}' "${URL}/embed" || true)
  echo "$EMB" | grep -q '"dims":1024' && c_ok "Embeddings (1024 dimensões)" || { c_warn "Embeddings falharam: ${EMB:0:200}"; FAIL=1; }

  if [ "$WITH_MARIADB" -eq 1 ]; then
    if mariadb -N "$DB_NAME" -e "SELECT VEC_DISTANCE_COSINE(VEC_FromText('[1,0]'), VEC_FromText('[0,1]'))" >/dev/null 2>&1; then
      c_ok "MariaDB com VECTOR"
    else
      c_warn "Funções vetoriais indisponíveis no MariaDB"; FAIL=1
    fi
  fi
  if systemctl is-enabled --quiet iddmask-worker 2>/dev/null; then
    sleep 2
    if systemctl is-active --quiet iddmask-worker; then c_ok "Worker em execução"
    else c_warn "Worker parado (journalctl -u iddmask-worker)"; FAIL=1; fi
  fi
  CODE=$(curl -s -o /dev/null -w '%{http_code}' "${WEB_URL}/login" || true)
  [ "$CODE" = "200" ] && c_ok "Interface web responde" || { c_warn "Interface web: HTTP ${CODE} (ver /var/log/iddmask/php-error.log)"; FAIL=1; }
  CODE=$(curl -s -o /dev/null -w '%{http_code}' "${WEB_URL}/assets/app.css" || true)
  [ "$CODE" = "200" ] && c_ok "Estilos e scripts servidos (/assets)" || { c_warn "/assets/app.css: HTTP ${CODE} (permissões de ${APP_WEB}/assets?)"; FAIL=1; }
  CODE=$(curl -s -o /dev/null -w '%{http_code}' "${WEB_URL}/lib/Config.php" || true)
  [ "$CODE" = "404" ] && c_ok "Código interno não exposto" || { c_warn "/lib/ acessível (HTTP ${CODE})"; FAIL=1; }
  if [ "$FAIL" -ne 0 ]; then
    c_warn "Alguns testes falharam — rever as mensagens acima."
    [ "$STRICT" -eq 1 ] && die "Testes finais falharam (--strict)."
  fi
fi

# versão instalada (lida pelas atualizações)
echo "$IDD_VERSION" > "${APP_ROOT}/VERSION"
chmod 0644 "${APP_ROOT}/VERSION"

# ---------------------------------------------------------------------
echo
c_ok "IDDMask v${IDD_VERSION} instalado."
cat <<EOF

  Serviço NLP:      ${URL}   (systemctl status iddmask-nlp)
  Aplicação:        ${APP_WEB}
  Interface web:    ${TUNNEL_URL}   (aceder pelo túnel Cloudflare)
  Worker:           systemctl status iddmask-worker
  Configuração:     ${APP_INI}   (BD, chave-mestra, chave da plataforma)
                    ${NLP_ENV}
  Ficheiros:        ${STORAGE_DIR}   (sempre cifrados)
  Logs:             journalctl -u iddmask-nlp -u iddmask-worker -f
  Comandos:         ${PHPCLI} help
  Primeiro admin:   ${PHPCLI} user:add <email> "<nome>" --admin
  Logs web:         /var/log/nginx/iddmask.error.log, /var/log/iddmask/php-error.log
  Cópias:           Administração > Cópias de segurança · /etc/iddmask/backup.conf
                    restaurar: sudo ${APP_ROOT}/backup.sh restore <pasta>
  Chave-mestra:     rodar: sudo ${APP_ROOT}/rotate-key.sh
  Email (recuperar palavra-passe): [mail] e [web] base_url em ${APP_INI}
  Atualizações:     Administração > Atualizações (tags vX.Y.Z do GitHub)
                    ou: sudo ${APP_ROOT}/update.sh apply vX.Y.Z

EOF

if [ -z "$CF_TOKEN" ] && ! command -v cloudflared >/dev/null 2>&1; then
  c_info "Túnel Cloudflare: crie um túnel em Zero Trust > Networks > Tunnels e volte a correr"
  c_info "  sudo ./install.sh --cloudflare-token <token>"
  c_info "  Public hostname do túnel -> Service: ${TUNNEL_URL}"
fi

if [ "${NEW_DEPLOY_KEY:-0}" -eq 1 ]; then
  c_info "Chave de deploy criada. Para a plataforma receber atualizações, adicione-a em"
  c_info "GitHub > naoavr/interface-ai > Settings > Deploy keys (só leitura, sem «Allow write access»):"
  echo
  cat "${CONF_DIR}/deploy_key.pub"
  echo
fi

if [ "$NEW_MASTER" -eq 1 ]; then
  c_warn "Foi gerada uma chave-mestra nova em ${APP_INI}."
  c_warn "Faça JÁ uma cópia de segurança desse ficheiro fora do servidor: sem ela os dados não se recuperam."
fi
