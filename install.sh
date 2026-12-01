#!/usr/bin/env bash
# =====================================================================
# IDDMask v1.1.0 — instalação nativa (sem Docker)
#
# Suportado: Debian 12 / 13, Ubuntu 22.04 / 24.04 (x86_64), numa VM dedicada.
# Pode ser executado várias vezes: atualiza o código e as dependências e
# não toca na configuração nem nas passwords já existentes.
#
# Uso:
#   sudo ./install.sh                  instala tudo (serviço NLP + Ollama + MariaDB 11.8)
#   sudo ./install.sh --no-mariadb     sem MariaDB (usar uma BD 11.7+ noutra máquina)
#   sudo ./install.sh --bind 10.0.0.5  serviço NLP a escutar nesse IP (PHP noutra máquina)
#   sudo ./install.sh --skip-tests     não corre os testes finais
# =====================================================================
set -euo pipefail

IDD_VERSION="1.1.0"
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

APP_USER="iddmask"
APP_ROOT="/opt/iddmask"
APP_DIR="${APP_ROOT}/nlp-service"
VENV="${APP_ROOT}/venv"
CONF_DIR="/etc/iddmask"
NLP_ENV="${CONF_DIR}/nlp.env"
DB_ENV="${CONF_DIR}/db.env"
UNIT="/etc/systemd/system/iddmask-nlp.service"

DB_NAME="iddmask"
DB_USER="iddmask"
MARIADB_SERIES="11.8"
MARIADB_MIN="11.7"

WITH_MARIADB=1
BIND=""
RUN_TESTS=1

# ---------------------------------------------------------------------
c_ok()   { printf '\033[1;32m[ok]\033[0m %s\n' "$*"; }
c_info() { printf '\033[1;34m[..]\033[0m %s\n' "$*"; }
c_warn() { printf '\033[1;33m[!!]\033[0m %s\n' "$*"; }
die()    { printf '\033[1;31m[erro]\033[0m %s\n' "$*" >&2; exit 1; }

ver_ge() { [ "$(printf '%s\n%s\n' "$2" "$1" | sort -V | head -n1)" = "$2" ]; }   # $1 >= $2
env_get() { grep -E "^$2=" "$1" 2>/dev/null | tail -n1 | cut -d= -f2- || true; }

while [ $# -gt 0 ]; do
  case "$1" in
    --no-mariadb) WITH_MARIADB=0 ;;
    --bind) shift; BIND="${1:-}"; [ -n "$BIND" ] || die "--bind precisa de um IP" ;;
    --bind=*) BIND="${1#--bind=}" ;;
    --skip-tests) RUN_TESTS=0 ;;
    -h|--help) sed -n '2,16p' "$0"; exit 0 ;;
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
  tesseract-ocr tesseract-ocr-por tesseract-ocr-eng >/dev/null
c_ok "Pacotes do sistema"

PYV=$(python3 -c 'import sys; print(f"{sys.version_info[0]}.{sys.version_info[1]}")')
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
  mariadb "$DB_NAME" < "${SRC_DIR}/sql/schema.sql"
  c_ok "Base de dados '${DB_NAME}' e esquema (credenciais em ${DB_ENV})"
else
  c_warn "MariaDB não instalado (--no-mariadb). Importar sql/schema.sql numa BD MariaDB ${MARIADB_MIN}+."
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
# 8. Testes finais
# ---------------------------------------------------------------------
if [ "$RUN_TESTS" -eq 1 ]; then
  TOKEN=$(env_get "$NLP_ENV" SERVICE_TOKEN)
  FAIL=0

  HEALTH=$(curl -fs "${URL}/health")
  echo "$HEALTH" | grep -q '"por"' && c_ok "OCR em português" || { c_warn "Tesseract sem 'por'"; FAIL=1; }
  echo "$HEALTH" | grep -q '"model_present":true' && c_ok "Embeddings disponíveis" || { c_warn "Modelo de embeddings não encontrado"; FAIL=1; }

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
  [ "$FAIL" -eq 0 ] || c_warn "Alguns testes falharam — rever as mensagens acima."
fi

# ---------------------------------------------------------------------
echo
c_ok "IDDMask v${IDD_VERSION} instalado."
cat <<EOF

  Serviço NLP:      ${URL}   (systemctl status iddmask-nlp)
  Configuração:     ${NLP_ENV}   (SERVICE_TOKEN para o PHP)
  Base de dados:    $( [ "$WITH_MARIADB" -eq 1 ] && echo "${DB_ENV}" || echo "externa (--no-mariadb)" )
  Logs:             journalctl -u iddmask-nlp -f
  Atualizar:        descompactar a nova versão e voltar a correr ./install.sh

EOF
