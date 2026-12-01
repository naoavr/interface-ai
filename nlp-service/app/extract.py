"""
IDDMask NLP Service v1.6.0
Extração de texto por página. OCR (Tesseract) para PDFs digitalizados e imagens.
Formatos antigos/abertos (.doc, .xls, .ppt, .odt, .ods, .odp, .rtf) são convertidos pelo LibreOffice.
Remove cabeçalhos/rodapés repetidos (poupa tokens).
"""
from __future__ import annotations

import os
import re
import secrets
import shutil
import subprocess
import tempfile
import unicodedata
from collections import Counter

from . import config

SUPPORTED = {
    ".pdf": "application/pdf",
    ".docx": "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
    ".xlsx": "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    ".pptx": "application/vnd.openxmlformats-officedocument.presentationml.presentation",
    ".txt": "text/plain", ".md": "text/markdown", ".csv": "text/csv",
    ".html": "text/html", ".htm": "text/html",
    ".doc": "application/msword", ".rtf": "application/rtf",
    ".odt": "application/vnd.oasis.opendocument.text",
    ".xls": "application/vnd.ms-excel", ".ods": "application/vnd.oasis.opendocument.spreadsheet",
    ".ppt": "application/vnd.ms-powerpoint", ".odp": "application/vnd.oasis.opendocument.presentation",
    ".png": "image/png", ".jpg": "image/jpeg", ".jpeg": "image/jpeg",
    ".tif": "image/tiff", ".tiff": "image/tiff", ".webp": "image/webp", ".bmp": "image/bmp",
}


# formato antigo -> formato que já sabemos ler
CONVERT = {
    ".doc": "docx", ".odt": "docx", ".rtf": "docx",
    ".xls": "xlsx", ".ods": "xlsx",
    ".ppt": "pptx", ".odp": "pptx",
}


class ExtractError(Exception):
    pass


def soffice_path() -> str | None:
    return shutil.which(config.SOFFICE) if config.SOFFICE else None


def convert_legacy(path: str, ext: str) -> str:
    """Converte com o LibreOffice (sem interface) e devolve o caminho do ficheiro novo.

    Cada conversão usa um perfil próprio numa pasta temporária: permite várias em paralelo
    e não precisa de HOME com escrita. O chamador apaga a pasta (dirname do resultado).
    """
    exe = soffice_path()
    if not exe:
        raise ExtractError(f"Formato {ext} requer o LibreOffice, que não está instalado no servidor.")
    target = CONVERT[ext]
    work = tempfile.mkdtemp(prefix="iddmask_lo_")
    src = os.path.join(work, "entrada" + ext)
    shutil.copyfile(path, src)
    profile = os.path.join(work, "perfil_" + secrets.token_hex(4))
    cmd = [exe, f"-env:UserInstallation=file://{profile}", "--headless", "--norestore", "--nolockcheck",
           "--convert-to", target, "--outdir", work, src]
    env = dict(os.environ, HOME=work, TMPDIR=work)
    try:
        r = subprocess.run(cmd, cwd=work, env=env, capture_output=True, timeout=config.CONVERT_TIMEOUT)
    except subprocess.TimeoutExpired:
        shutil.rmtree(work, ignore_errors=True)
        raise ExtractError(f"A conversão de {ext} excedeu {config.CONVERT_TIMEOUT} s.")
    out = os.path.join(work, "entrada." + target)
    if r.returncode != 0 or not os.path.isfile(out) or os.path.getsize(out) == 0:
        shutil.rmtree(work, ignore_errors=True)
        msg = (r.stderr or r.stdout or b"").decode("utf-8", "replace").strip().splitlines()
        raise ExtractError(f"Não foi possível converter o ficheiro {ext}" + (f": {msg[-1][:200]}" if msg else "."))
    return out


# --------------------------------------------------------------------------- #
# Limpeza
# --------------------------------------------------------------------------- #
def clean_text(text: str) -> str:
    text = unicodedata.normalize("NFC", text)
    text = text.replace("\r\n", "\n").replace("\r", "\n").replace("\u00a0", " ").replace("\u00ad", "")
    text = re.sub(r"[\x00-\x08\x0b\x0c\x0e-\x1f]", "", text)
    text = re.sub(r"(\w)-\n([a-zà-ÿ])", r"\1\2", text)          # hifenização de fim de linha
    text = re.sub(r"[ \t]+\n", "\n", text)
    text = re.sub(r"[ \t]{2,}", " ", text)
    text = re.sub(r"\n{3,}", "\n\n", text)
    return text.strip()


def strip_repeated_lines(pages: list[dict]) -> int:
    """Remove linhas que se repetem no topo/fundo de >=60% das páginas (cabeçalhos, rodapés, nº de página)."""
    if len(pages) < 4:
        return 0

    def key(line: str) -> str:
        return re.sub(r"\d+", "#", line.strip().casefold())

    def edge_count(n: int) -> int:
        # nunca considera "margem" mais de metade das linhas: o conteúdo do meio fica sempre
        return min(3, max(0, (n - 1) // 2))

    counter: Counter = Counter()
    for p in pages:
        lines = [l for l in p["text"].split("\n") if l.strip()]
        k = edge_count(len(lines))
        if k == 0:
            continue
        edge = set(key(l) for l in lines[:k] + lines[-k:])
        counter.update(edge)

    threshold = max(3, int(len(pages) * 0.6))
    repeated = {k for k, n in counter.items() if n >= threshold and k}
    if not repeated:
        return 0

    removed = 0
    for p in pages:
        lines = p["text"].split("\n")
        non_empty = [i for i, l in enumerate(lines) if l.strip()]
        k = edge_count(len(non_empty))
        edge_idx = set(non_empty[:k] + non_empty[-k:]) if k else set()
        kept = []
        for i, l in enumerate(lines):
            if i in edge_idx and key(l) in repeated:
                removed += 1
                continue
            kept.append(l)
        p["text"] = clean_text("\n".join(kept))
    return removed


# --------------------------------------------------------------------------- #
# OCR
# --------------------------------------------------------------------------- #
def ocr_image(img) -> str:
    import pytesseract
    if img.mode not in ("RGB", "L"):
        img = img.convert("RGB")
    return pytesseract.image_to_string(img, lang=config.OCR_LANG)


# --------------------------------------------------------------------------- #
# Formatos
# --------------------------------------------------------------------------- #
def _pdf(path: str, ocr_mode: str) -> list[dict]:
    import fitz
    from PIL import Image

    pages = []
    with fitz.open(path) as doc:
        if doc.needs_pass:
            raise ExtractError("PDF protegido por palavra-passe.")
        if doc.page_count > config.MAX_PAGES:
            raise ExtractError(f"PDF com {doc.page_count} páginas excede o limite de {config.MAX_PAGES}.")
        for i, page in enumerate(doc, start=1):
            text = page.get_text("text") or ""
            used_ocr = False
            need = ocr_mode == "force" or (
                ocr_mode == "auto" and len(text.strip()) < config.OCR_MIN_CHARS and page.get_images(full=False)
            )
            if need:
                pix = page.get_pixmap(dpi=config.OCR_DPI)
                img = Image.frombytes("RGB", (pix.width, pix.height), pix.samples)
                ocr_text = ocr_image(img)
                if len(ocr_text.strip()) > len(text.strip()):
                    text = ocr_text
                    used_ocr = True
            pages.append({"page": i, "text": clean_text(text), "ocr": used_ocr})
    return pages


def _docx(path: str) -> list[dict]:
    import docx
    from docx.table import Table
    from docx.text.paragraph import Paragraph

    d = docx.Document(path)
    parts: list[str] = []

    seen_hf = set()
    for section in d.sections:
        for hf in (section.header, section.footer):
            try:
                t = "\n".join(p.text for p in hf.paragraphs if p.text.strip())
            except Exception:
                t = ""
            if t and t not in seen_hf:
                seen_hf.add(t)
                parts.append(t)

    body = d.element.body
    for child in body.iterchildren():
        tag = child.tag.rsplit("}", 1)[-1]
        if tag == "p":
            t = Paragraph(child, d).text
            if t.strip():
                parts.append(t)
        elif tag == "tbl":
            table = Table(child, d)
            for row in table.rows:
                cells = []
                prev = None
                for c in row.cells:
                    if c._tc is prev:          # células fundidas
                        continue
                    prev = c._tc
                    cells.append(c.text.strip())
                if any(cells):
                    parts.append(" | ".join(cells))
    return [{"page": 1, "text": clean_text("\n\n".join(parts)), "ocr": False}]


def _xlsx(path: str) -> list[dict]:
    import openpyxl
    wb = openpyxl.load_workbook(path, read_only=True, data_only=True)
    pages = []
    try:
        for i, ws in enumerate(wb.worksheets, start=1):
            lines = [f"[Folha: {ws.title}]"]
            for row in ws.iter_rows(values_only=True):
                vals = ["" if v is None else str(v).strip() for v in row]
                while vals and not vals[-1]:
                    vals.pop()
                if any(vals):
                    lines.append(" | ".join(vals))
            pages.append({"page": i, "text": clean_text("\n".join(lines)), "ocr": False})
    finally:
        wb.close()
    return pages


def _pptx(path: str) -> list[dict]:
    from pptx import Presentation
    prs = Presentation(path)
    pages = []
    for i, slide in enumerate(prs.slides, start=1):
        parts = []
        for shape in slide.shapes:
            if getattr(shape, "has_text_frame", False) and shape.text_frame.text.strip():
                parts.append(shape.text_frame.text)
            if getattr(shape, "has_table", False):
                for row in shape.table.rows:
                    cells = [c.text.strip() for c in row.cells]
                    if any(cells):
                        parts.append(" | ".join(cells))
        if slide.has_notes_slide:
            notes = slide.notes_slide.notes_text_frame.text if slide.notes_slide.notes_text_frame else ""
            if notes.strip():
                parts.append("[Notas] " + notes)
        pages.append({"page": i, "text": clean_text("\n".join(parts)), "ocr": False})
    return pages


def _read_text_file(path: str) -> str:
    raw = open(path, "rb").read()
    for enc in ("utf-8-sig", "cp1252", "latin-1"):
        try:
            return raw.decode(enc)
        except UnicodeDecodeError:
            continue
    return raw.decode("utf-8", errors="replace")


def _html(path: str) -> list[dict]:
    from bs4 import BeautifulSoup
    soup = BeautifulSoup(_read_text_file(path), "html.parser")
    for tag in soup(["script", "style", "noscript"]):
        tag.decompose()
    return [{"page": 1, "text": clean_text(soup.get_text("\n")), "ocr": False}]


def _image(path: str) -> list[dict]:
    from PIL import Image, ImageSequence
    pages = []
    with Image.open(path) as im:
        for i, frame in enumerate(ImageSequence.Iterator(im), start=1):
            if i > config.MAX_PAGES:
                break
            pages.append({"page": i, "text": clean_text(ocr_image(frame.copy())), "ocr": True})
    return pages


# --------------------------------------------------------------------------- #
# Entrada
# --------------------------------------------------------------------------- #
def detect_ext(filename: str, head: bytes) -> str:
    ext = os.path.splitext(filename or "")[1].lower()
    if head.startswith(b"%PDF"):
        return ".pdf"
    return ext


def extract(path: str, filename: str, ocr_mode: str = "auto", strip_repeated: bool = True) -> dict:
    with open(path, "rb") as f:
        head = f.read(8)
    ext = detect_ext(filename, head)
    if ext not in SUPPORTED:
        raise ExtractError(f"Formato não suportado: '{ext or '?'}'. Suportados: {', '.join(sorted(SUPPORTED))}")

    if ext in CONVERT:
        conv = convert_legacy(path, ext)
        try:
            inner = extract(conv, "x." + CONVERT[ext], ocr_mode, strip_repeated)
        finally:
            shutil.rmtree(os.path.dirname(conv), ignore_errors=True)
        inner.update({"mime": SUPPORTED[ext], "ext": ext, "converted_from": ext})
        return inner

    if ext == ".pdf":
        pages = _pdf(path, ocr_mode)
    elif ext == ".docx":
        pages = _docx(path)
    elif ext == ".xlsx":
        pages = _xlsx(path)
    elif ext == ".pptx":
        pages = _pptx(path)
    elif ext in (".html", ".htm"):
        pages = _html(path)
    elif ext in (".txt", ".md", ".csv"):
        pages = [{"page": 1, "text": clean_text(_read_text_file(path)), "ocr": False}]
    else:
        if ocr_mode == "off":
            raise ExtractError("Imagem sem OCR (ocr=off) não produz texto.")
        pages = _image(path)

    removed = strip_repeated_lines(pages) if strip_repeated else 0
    return {
        "mime": SUPPORTED[ext],
        "ext": ext,
        "page_count": len(pages),
        "ocr_used": any(p["ocr"] for p in pages),
        "removed_repeated_lines": removed,
        "chars": sum(len(p["text"]) for p in pages),
        "pages": pages,
    }
