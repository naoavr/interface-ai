"""
IDDMask NLP Service v2.9.0
Rasura no documento ORIGINAL: devolve um PDF com o aspeto original e barras pretas por cima
dos dados mascarados (com o marcador escrito na barra, se pedido).

  - PDF: procura cada valor na camada de texto de cada página;
  - páginas digitalizadas (sem texto): OCR com caixas por palavra (Tesseract) e rasura dos píxeis;
  - imagens: convertidas em PDF e tratadas como digitalizadas;
  - Word, Excel, PowerPoint, OpenDocument, RTF: convertidos em PDF pelo LibreOffice primeiro.
A rasura é real (apply_redactions): o texto e os píxeis por baixo são apagados, não só tapados.
Depois limpa metadados, anexos, ligações, JavaScript e texto escondido, e confirma que nenhum valor
ficou no texto do PDF. Os valores não encontrados contam como "em falta" e, se houver algum, é
acrescentada uma página final de aviso (sem os valores).

Os valores reais chegam do PHP só para esta operação; não são guardados.
"""
from __future__ import annotations

import os
import re
import secrets
import shutil
import subprocess
import tempfile
import unicodedata

import fitz  # PyMuPDF

from . import config
from .extract import ExtractError, soffice_path

OFFICE = {".doc", ".docx", ".odt", ".rtf", ".xls", ".xlsx", ".ods", ".ppt", ".pptx", ".odp", ".txt", ".csv", ".html", ".htm"}
IMAGES = {".png", ".jpg", ".jpeg", ".tif", ".tiff", ".webp", ".bmp"}


def _norm(s: str) -> str:
    s = unicodedata.normalize("NFKC", s).casefold()
    return re.sub(r"[^\w@.+-]", "", s)


def to_pdf(path: str, filename: str) -> tuple[str, str | None]:
    """Devolve (caminho do PDF, pasta temporária a apagar ou None)."""
    ext = os.path.splitext(filename.lower())[1]
    if ext == ".pdf":
        return path, None
    work = tempfile.mkdtemp(prefix="iddmask_rd_")
    if ext in IMAGES:
        with fitz.open(path) as img:
            data = img.convert_to_pdf()
        out = os.path.join(work, "img.pdf")
        with open(out, "wb") as f:
            f.write(data)
        return out, work
    if ext in OFFICE:
        exe = soffice_path()
        if not exe:
            shutil.rmtree(work, ignore_errors=True)
            raise ExtractError("A rasura deste formato precisa do LibreOffice, que não está instalado no servidor.")
        src = os.path.join(work, "entrada" + ext)
        shutil.copyfile(path, src)
        profile = os.path.join(work, "perfil_" + secrets.token_hex(4))
        cmd = [exe, f"-env:UserInstallation=file://{profile}", "--headless", "--norestore", "--nolockcheck",
               "--convert-to", "pdf", "--outdir", work, src]
        try:
            subprocess.run(cmd, cwd=work, env=dict(os.environ, HOME=work, TMPDIR=work), capture_output=True,
                           timeout=config.CONVERT_TIMEOUT)
        except subprocess.TimeoutExpired:
            shutil.rmtree(work, ignore_errors=True)
            raise ExtractError(f"A conversão para PDF excedeu {config.CONVERT_TIMEOUT} s.")
        out = os.path.join(work, "entrada.pdf")
        if not os.path.isfile(out) or os.path.getsize(out) == 0:
            shutil.rmtree(work, ignore_errors=True)
            raise ExtractError("Não foi possível converter o documento em PDF.")
        return out, work
    shutil.rmtree(work, ignore_errors=True)
    raise ExtractError(f"Formato {ext or '(sem extensão)'} não suportado para rasura no original.")


def _ocr_words(page: "fitz.Page") -> list[tuple[str, fitz.Rect]]:
    """Palavras e caixas (em pontos PDF) de uma página digitalizada."""
    import pytesseract
    from PIL import Image
    dpi = config.OCR_DPI
    pix = page.get_pixmap(dpi=dpi)
    img = Image.frombytes("RGB", (pix.width, pix.height), pix.samples)
    d = pytesseract.image_to_data(img, lang=config.OCR_LANG, output_type=pytesseract.Output.DICT)
    k = 72.0 / dpi
    words = []
    for i, w in enumerate(d["text"]):
        if w and w.strip():
            x, y, ww, hh = d["left"][i], d["top"][i], d["width"][i], d["height"][i]
            words.append((w, fitz.Rect(x * k, y * k, (x + ww) * k, (y + hh) * k)))
    return words


def _ocr_key(s: str) -> str:
    """Para comparar com o OCR: sem espaços nem pontuação (o OCR cola pontos e vírgulas às palavras)."""
    return re.sub(r"[^\w@]", "", unicodedata.normalize("NFKC", s).casefold())


def _ocr_find(words: list[tuple[str, fitz.Rect]], value: str) -> list[fitz.Rect]:
    """Sequências de palavras OCR cujo texto junto (sem espaços nem pontuação) é o valor."""
    target = _ocr_key(value)
    if len(target) < 2:
        return []
    normed = [_ocr_key(w) for w, _ in words]
    out = []
    for i in range(len(words)):
        acc = ""
        for j in range(i, min(len(words), i + 12)):
            acc += normed[j]
            if acc == target:
                r = fitz.Rect(words[i][1])
                for _, b in words[i + 1:j + 1]:
                    r |= b
                out.append(r)
                break
            if not target.startswith(acc):
                break
    return out


def redact(pdf_path: str, items: list[dict], mode: str) -> tuple[bytes, int, int]:
    """items: [{"value": "Marta Sousa Pinto", "label": "[PESSOA_1]"}]. Devolve (pdf, encontrados, em falta)."""
    items = [i for i in items if len(str(i.get("value", "")).strip()) >= 2]
    # valores mais longos primeiro ("Marta Sousa Pinto" antes de "Pinto")
    items.sort(key=lambda i: -len(str(i["value"])))
    found_values: set[str] = set()
    doc = fitz.open(pdf_path)
    if doc.needs_pass:
        raise ExtractError("PDF protegido por palavra-passe.")
    for page in doc:
        has_text = len((page.get_text("text") or "").strip()) >= config.OCR_MIN_CHARS
        words = None if has_text else _ocr_words(page)
        for it in items:
            v = str(it["value"]).strip()
            if has_text:
                rects = page.search_for(v)
                if not rects and re.search(r"\s", v):
                    rects = page.search_for(re.sub(r"\s+", " ", v))
            else:
                rects = _ocr_find(words, v)
            for r in rects:
                found_values.add(v)
                label = it.get("label") if mode == "tokens" else None
                fs = max(4.0, min(9.0, r.height * 0.75))
                page.add_redact_annot(r, text=label, fontname="helv", fontsize=fs, fill=(0, 0, 0),
                                      text_color=(1, 1, 1), cross_out=False)
        # apaga mesmo o texto e os píxeis por baixo (as imagens ficam, sem a zona rasurada)
        page.apply_redactions(images=fitz.PDF_REDACT_IMAGE_PIXELS)
    doc.scrub(redactions=False)        # metadados, anexos, ligações, JavaScript, texto escondido…
    doc.set_metadata({"producer": "IDDMask", "creator": "IDDMask"})
    # confirmar: nenhum valor pode ter ficado na camada de texto
    remaining = " ".join(_norm(p.get_text("text") or "") for p in doc)
    leaked = {str(i["value"]).strip() for i in items if len(_norm(str(i["value"]))) >= 4 and _norm(str(i["value"])) in remaining}
    missing = [str(i["value"]).strip() for i in items if str(i["value"]).strip() not in found_values] + list(leaked)
    n_missing = len(set(missing))
    if n_missing:
        w = doc.new_page(width=595, height=842)
        w.insert_textbox(fitz.Rect(56, 56, 539, 786),
                         "Aviso do IDDMask\n\n"
                         f"{n_missing} dado(s) não foram encontrados neste PDF e podem continuar visíveis "
                         "(por exemplo, dentro de imagens, com outra formatação ou partidos entre linhas).\n\n"
                         "Verifique o documento antes de o partilhar.",
                         fontsize=11, fontname="helv", color=(0.1, 0.1, 0.1))
    data = doc.tobytes(garbage=4, deflate=True, clean=True)
    doc.close()
    return data, len(found_values), n_missing
