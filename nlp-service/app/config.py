"""
IDDMask NLP Service v2.0.0
Configuração lida de variáveis de ambiente.
"""
import os


def _int(name: str, default: int) -> int:
    try:
        return int(os.environ.get(name, default))
    except ValueError:
        return default


VERSION = "2.2.2"

SERVICE_TOKEN = os.environ.get("SERVICE_TOKEN", "").strip()

SPACY_MODEL = os.environ.get("SPACY_MODEL", "pt_core_news_lg")

OCR_LANG = os.environ.get("OCR_LANG", "por+eng")
OCR_DPI = _int("OCR_DPI", 300)
OCR_MIN_CHARS = _int("OCR_MIN_CHARS", 25)   # página PDF com menos texto do que isto é tratada como digitalizada

# LibreOffice para .doc/.xls/.ppt/.odt/.ods/.odp/.rtf (vazio = desligado)
SOFFICE = os.environ.get("SOFFICE", "soffice").strip()
CONVERT_TIMEOUT = _int("CONVERT_TIMEOUT", 180)

MAX_UPLOAD_MB = _int("MAX_UPLOAD_MB", 100)
MAX_PAGES = _int("MAX_PAGES", 3000)
MAX_DETECT_CHARS = _int("MAX_DETECT_CHARS", 2_000_000)

OLLAMA_URL = os.environ.get("OLLAMA_URL", "http://127.0.0.1:11434").rstrip("/")
EMBED_MODEL = os.environ.get("EMBED_MODEL", "bge-m3")
# Verificação adicional com modelo local (vazio = desligada). Ex.: qwen2.5:7b
LLM_MODEL = os.environ.get("LLM_MODEL", "").strip()
LLM_TIMEOUT = _int("LLM_TIMEOUT", 300)
LLM_CHUNK_CHARS = _int("LLM_CHUNK_CHARS", 3500)
EMBED_DIMS = _int("EMBED_DIMS", 1024)
EMBED_BATCH = _int("EMBED_BATCH", 16)
EMBED_TIMEOUT = _int("EMBED_TIMEOUT", 300)

CHUNK_TARGET_WORDS = _int("CHUNK_TARGET_WORDS", 500)
CHUNK_OVERLAP_WORDS = _int("CHUNK_OVERLAP_WORDS", 50)

# Tipos ativos por omissão quando o pedido não indica "types"
DEFAULT_TYPES = [
    t.strip() for t in os.environ.get(
        "DEFAULT_TYPES",
        "PESSOA,MORADA,CODIGO_POSTAL,NIF,NISS,CC,IBAN,CARTAO_PAGAMENTO,TELEFONE,EMAIL,MATRICULA,IP,EMPRESA,IDENTIFICADOR,DATA_NASCIMENTO,PROCESSO,SEGREDO",
    ).split(",") if t.strip()
]
