"""
IDDMask NLP Service v2.1.0
Exportação do texto MASCARADO de um documento em PDF ou Word.

Recebe só texto já mascarado (o PHP nunca envia valores reais para aqui).
Dois modos:
  tokens   os marcadores ficam visíveis ([PESSOA_1]) como fita escura: útil para enviar
           a terceiros e continuar a falar das mesmas pessoas sem as identificar;
  redact   cada marcador vira uma barra preta sem texto, com comprimento fixo (não revela
           o tamanho do valor original).
"""
from __future__ import annotations

import html
import io
import re

import fitz  # PyMuPDF
from docx import Document
from docx.enum.text import WD_COLOR_INDEX
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Pt, RGBColor

TOKEN_RE = re.compile(r"\[[A-Z]+(?:_[A-Z]+)*_\d+\]|\bDOC_\d+\b")
REDACT = "█" * 8   # ████████


def _parts(text: str):
    """[(é_marcador, texto)]"""
    pos = 0
    for m in TOKEN_RE.finditer(text):
        if m.start() > pos:
            yield False, text[pos:m.start()]
        yield True, m.group()
        pos = m.end()
    if pos < len(text):
        yield False, text[pos:]


def _footer(mode: str) -> str:
    return ("Documento mascarado pelo IDDMask. Os dados pessoais foram substituídos por marcadores."
            if mode == "tokens" else
            "Documento rasurado pelo IDDMask. Os dados pessoais foram removidos.")


def pdf(title: str, pages: list[dict], mode: str) -> bytes:
    css = (
        "body { font-family: sans-serif; font-size: 10.5pt; line-height: 1.5; color: #17212D; }"
        "h1 { font-size: 15pt; margin: 0 0 4pt 0; }"
        ".meta { font-size: 8.5pt; color: #5C6878; margin: 0 0 14pt 0; }"
        ".pg { font-size: 8pt; color: #8893A2; margin: 12pt 0 4pt 0; }"
        "p { margin: 0 0 6pt 0; }"
        ".tok { color: #0B5A4D; font-family: monospace; font-size: 9pt; font-weight: bold; }"
        ".red { background-color: #000000; color: #000000; }"
    )
    body = [f"<h1>{html.escape(title)}</h1><p class='meta'>{html.escape(_footer(mode))}</p>"]
    for pg in pages:
        body.append(f"<p class='pg'>Página {int(pg.get('page', 1))}</p>")
        for line in str(pg.get("text", "")).split("\n"):
            if not line.strip():
                continue
            chunks = []
            for is_tok, t in _parts(line):
                if is_tok:
                    chunks.append(f"<span class='tok'>{html.escape(t)}</span>" if mode == "tokens"
                                  else f"<span class='red'>{REDACT}</span>")
                else:
                    chunks.append(html.escape(t))
            body.append("<p>" + "".join(chunks) + "</p>")
    story = fitz.Story(html="<body>" + "".join(body) + "</body>", user_css=css)
    buf = io.BytesIO()
    writer = fitz.DocumentWriter(buf)
    media = fitz.paper_rect("a4")
    where = media + (56, 56, -56, -64)
    more = 1
    while more:
        dev = writer.begin_page(media)
        more, _ = story.place(where)
        story.draw(dev)
        writer.end_page()
    writer.close()
    doc = fitz.open("pdf", buf.getvalue())
    toks = set()
    if mode == "tokens":
        for pg in pages:
            toks.update(TOKEN_RE.findall(str(pg.get("text", ""))))
    for i, page in enumerate(doc, 1):
        # fundo claro por trás de cada marcador (o motor HTML do MuPDF ignora background em spans)
        for t in toks:
            for r in page.search_for(t):
                page.draw_rect(r + (-1.5, -0.5, 1.5, 0.5), color=None, fill=(0.85, 0.93, 0.91), overlay=False)
        # numeração das páginas
        page.insert_text((56, media.height - 34), f"{title} - {i}/{doc.page_count}", fontsize=7.5, color=(0.53, 0.58, 0.64))
    doc.set_metadata({"title": title, "producer": "IDDMask", "creator": "IDDMask"})
    return doc.tobytes(garbage=3, deflate=True)


def _shade(run, hex_fill: str) -> None:
    rpr = run._r.get_or_add_rPr()
    shd = OxmlElement("w:shd")
    shd.set(qn("w:val"), "clear")
    shd.set(qn("w:color"), "auto")
    shd.set(qn("w:fill"), hex_fill)
    rpr.append(shd)


def docx(title: str, pages: list[dict], mode: str) -> bytes:
    d = Document()
    st = d.styles["Normal"]
    st.font.name = "Calibri"
    st.font.size = Pt(11)
    d.core_properties.title = title
    d.core_properties.author = "IDDMask"
    d.add_heading(title, level=1)
    note = d.add_paragraph(_footer(mode))
    note.runs[0].font.size = Pt(9)
    note.runs[0].font.color.rgb = RGBColor(0x5C, 0x68, 0x78)
    for pg in pages:
        h = d.add_paragraph(f"Página {int(pg.get('page', 1))}")
        h.runs[0].font.size = Pt(8)
        h.runs[0].font.color.rgb = RGBColor(0x88, 0x93, 0xA2)
        for line in str(pg.get("text", "")).split("\n"):
            if not line.strip():
                continue
            p = d.add_paragraph()
            for is_tok, t in _parts(line):
                if not is_tok:
                    p.add_run(t)
                elif mode == "tokens":
                    r = p.add_run(t)
                    r.font.name = "Consolas"
                    r.font.size = Pt(9.5)
                    r.font.color.rgb = RGBColor(0xFF, 0xFF, 0xFF)
                    _shade(r, "13202F")
                else:
                    r = p.add_run(REDACT)
                    r.font.highlight_color = WD_COLOR_INDEX.BLACK
                    r.font.color.rgb = RGBColor(0, 0, 0)
    buf = io.BytesIO()
    d.save(buf)
    return buf.getvalue()


def text(title: str, pages: list[dict], mode: str) -> bytes:
    out = [title, _footer(mode), ""]
    for pg in pages:
        out.append(f"--- Página {int(pg.get('page', 1))} ---")
        t = str(pg.get("text", ""))
        out.append(t if mode == "tokens" else TOKEN_RE.sub(REDACT, t))
        out.append("")
    return "\n".join(out).encode("utf-8")
