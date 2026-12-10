"""
IDDMask NLP Service v1.1.0
API interna (só rede privada) usada pelo backend PHP.

  GET  /health   estado do serviço, spaCy, Tesseract e Ollama
  GET  /types    tipos de entidade suportados e ativos por omissão
  POST /extract  ficheiro -> texto por página (OCR quando necessário)
  POST /detect   textos -> entidades sensíveis (com posição e valor normalizado)
  POST /chunk    páginas MASCARADAS -> blocos com página inicial/final
  POST /embed    textos MASCARADOS -> vetores (Ollama local)

Autenticação: cabeçalho  X-Service-Token: <SERVICE_TOKEN>
"""
from __future__ import annotations

import hashlib
import hmac
import json
import os
import shutil
import tempfile
from contextlib import asynccontextmanager

from fastapi.responses import Response
from fastapi import Depends, FastAPI, File, Form, Header, HTTPException, UploadFile
from pydantic import BaseModel, Field

from . import config
from .chunker import chunk as do_chunk
from .detect import ALL_TYPES, detect as do_detect, get_nlp
from .embed import EmbedError, embed as do_embed, ollama_status
from .extract import ExtractError, extract as do_extract, soffice_path
from .llmcheck import available as llm_available


@asynccontextmanager
async def lifespan(_app):
    get_nlp()          # carrega o modelo spaCy no arranque
    yield


app = FastAPI(title="IDDMask NLP Service", version=config.VERSION, docs_url=None, redoc_url=None,
              lifespan=lifespan)


def require_token(x_service_token: str = Header(default="")):
    if not config.SERVICE_TOKEN:
        raise HTTPException(503, "SERVICE_TOKEN não configurado.")
    if not hmac.compare_digest(x_service_token, config.SERVICE_TOKEN):
        raise HTTPException(401, "Token inválido.")


# --------------------------------------------------------------------------- #
# Modelos
# --------------------------------------------------------------------------- #
class AlwaysTerm(BaseModel):
    term: str
    type: str | None = None


class DetectIn(BaseModel):
    text: str | None = None
    texts: list[str] | None = None
    types: list[str] | None = None
    always: list[AlwaysTerm] = Field(default_factory=list)
    never: list[str] = Field(default_factory=list)
    min_score: float = 0.0
    llm: bool = False   # verificação adicional com o modelo local (se LLM_MODEL estiver configurado)


class RenderIn(BaseModel):
    title: str = Field(default="Documento", max_length=300)
    pages: list[dict]
    format: str = "pdf"      # pdf | docx | txt
    mode: str = "tokens"     # tokens | redact


class PageIn(BaseModel):
    page: int = 1
    text: str


class ChunkIn(BaseModel):
    pages: list[PageIn]
    target_words: int = config.CHUNK_TARGET_WORDS
    overlap_words: int = config.CHUNK_OVERLAP_WORDS


class EmbedIn(BaseModel):
    texts: list[str]
    model: str | None = None


# --------------------------------------------------------------------------- #
# Rotas
# --------------------------------------------------------------------------- #
@app.get("/health")
def health():
    import pytesseract
    try:
        tess = str(pytesseract.get_tesseract_version())
        langs = pytesseract.get_languages(config="")
    except Exception as e:
        tess, langs = f"erro: {e}", []
    nlp = get_nlp()
    return {
        "service": "iddmask-nlp",
        "version": config.VERSION,
        "spacy_model": config.SPACY_MODEL,
        "spacy_pipes": nlp.pipe_names,
        "tesseract": tess,
        "ocr_lang": config.OCR_LANG,
        "ocr_langs_installed": langs,
        "ollama": ollama_status(),
        "embed_dims": config.EMBED_DIMS,
        "token_configured": bool(config.SERVICE_TOKEN),
        "libreoffice": soffice_path() is not None,
        "llm": llm_available(),
    }


@app.get("/types", dependencies=[Depends(require_token)])
def types():
    return {"all": ALL_TYPES, "default": config.DEFAULT_TYPES}


@app.post("/extract", dependencies=[Depends(require_token)])
def extract(file: UploadFile = File(...), ocr: str = Form("auto"), strip_repeated: bool = Form(True)):
    if ocr not in ("auto", "force", "off"):
        raise HTTPException(422, "ocr deve ser auto, force ou off.")
    limit = config.MAX_UPLOAD_MB * 1024 * 1024
    sha = hashlib.sha256()
    size = 0
    fd, tmp = tempfile.mkstemp(prefix="iddmask_")
    try:
        with os.fdopen(fd, "wb") as out:
            while True:
                block = file.file.read(1024 * 1024)
                if not block:
                    break
                size += len(block)
                if size > limit:
                    raise HTTPException(413, f"Ficheiro excede {config.MAX_UPLOAD_MB} MB.")
                sha.update(block)
                out.write(block)
        try:
            result = do_extract(tmp, file.filename or "", ocr_mode=ocr, strip_repeated=strip_repeated)
        except ExtractError as e:
            raise HTTPException(415, str(e))
        except HTTPException:
            raise
        except Exception as e:
            raise HTTPException(422, f"Falha ao ler o ficheiro: {e}")
        result.update({"filename": file.filename, "size_bytes": size, "sha256": sha.hexdigest()})
        return result
    finally:
        try:
            os.unlink(tmp)
        except OSError:
            pass


@app.post("/detect", dependencies=[Depends(require_token)])
def detect(body: DetectIn):
    texts = body.texts if body.texts is not None else ([body.text] if body.text is not None else None)
    if texts is None:
        raise HTTPException(422, "Indicar 'text' ou 'texts'.")
    if sum(len(t) for t in texts) > config.MAX_DETECT_CHARS:
        raise HTTPException(413, f"Texto excede {config.MAX_DETECT_CHARS} caracteres; dividir em vários pedidos.")
    bad = [t for t in (body.types or []) if t.upper() not in ALL_TYPES]
    if bad:
        raise HTTPException(422, f"Tipos desconhecidos: {', '.join(bad)}")
    results = do_detect(
        texts,
        types=body.types,
        always=[a.model_dump() for a in body.always],
        never=body.never,
        min_score=body.min_score,
        llm=body.llm,
    )
    if body.texts is None:
        return {"entities": results[0]}
    return {"results": results}


@app.post("/render", dependencies=[Depends(require_token)])
def render(body: RenderIn):
    """Exporta texto JÁ MASCARADO em PDF, Word ou texto (marcadores visíveis ou rasurados)."""
    from . import render as rnd
    if body.format not in ("pdf", "docx", "txt") or body.mode not in ("tokens", "redact"):
        raise HTTPException(422, "Formato ou modo inválido.")
    if sum(len(str(p.get("text", ""))) for p in body.pages) > config.MAX_DETECT_CHARS * 4:
        raise HTTPException(413, "Documento demasiado grande para exportar.")
    fn = {"pdf": rnd.pdf, "docx": rnd.docx, "txt": rnd.text}[body.format]
    media = {"pdf": "application/pdf",
             "docx": "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
             "txt": "text/plain; charset=utf-8"}[body.format]
    return Response(content=fn(body.title, body.pages, body.mode), media_type=media)


@app.post("/redact", dependencies=[Depends(require_token)])
def redact_original(file: UploadFile = File(...), items: str = Form(...), mode: str = Form("redact")):
    """v2.9.0: PDF com o aspeto do original e barras pretas por cima dos valores indicados."""
    from . import redact as rd
    if mode not in ("redact", "tokens"):
        raise HTTPException(422, "mode deve ser redact ou tokens.")
    try:
        lst = json.loads(items)
        assert isinstance(lst, list) and all(isinstance(i, dict) and "value" in i for i in lst)
    except Exception:
        raise HTTPException(422, "items inválido.")
    limit = config.MAX_UPLOAD_MB * 1024 * 1024
    fd, tmp = tempfile.mkstemp(prefix="iddmask_rd_")
    work = None
    try:
        with os.fdopen(fd, "wb") as out:
            size = 0
            while True:
                block = file.file.read(1024 * 1024)
                if not block:
                    break
                size += len(block)
                if size > limit:
                    raise HTTPException(413, f"Ficheiro excede {config.MAX_UPLOAD_MB} MB.")
                out.write(block)
        try:
            pdf, work = rd.to_pdf(tmp, file.filename or "documento.pdf")
            data, found, missing = rd.redact(pdf, lst, mode)
        except rd.ExtractError as e:
            raise HTTPException(422, str(e))
        return Response(content=data, media_type="application/pdf",
                        headers={"X-Redact-Found": str(found), "X-Redact-Missing": str(missing)})
    finally:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        if work:
            shutil.rmtree(work, ignore_errors=True)


@app.post("/chunk", dependencies=[Depends(require_token)])
def chunk(body: ChunkIn):
    chunks = do_chunk([p.model_dump() for p in body.pages], body.target_words, body.overlap_words)
    return {"count": len(chunks), "chunks": chunks}


@app.post("/embed", dependencies=[Depends(require_token)])
def embed(body: EmbedIn):
    if not body.texts:
        return {"model": body.model or config.EMBED_MODEL, "dims": config.EMBED_DIMS, "embeddings": []}
    try:
        return do_embed(body.texts, body.model)
    except EmbedError as e:
        raise HTTPException(502, str(e))
