"""
IDDMask NLP Service v1.1.0
Divide páginas (já mascaradas) em blocos de ~N palavras com sobreposição.
Corta por parágrafo, depois por frase, e só em último caso por palavra.
Os marcadores [TIPO_N] não têm espaços, por isso nunca são partidos.
"""
from __future__ import annotations

import re

RE_PARA = re.compile(r"\n\s*\n")
RE_SENT = re.compile(r"(?<=[.!?;:])\s+")


def _words(s: str) -> int:
    return len(s.split())


def _units(pages: list[dict], target: int) -> list[tuple[int, str]]:
    units: list[tuple[int, str]] = []
    for p in pages:
        page_no = int(p.get("page", 1))
        for para in RE_PARA.split(p.get("text") or ""):
            para = para.strip()
            if not para:
                continue
            if _words(para) <= target:
                units.append((page_no, para))
                continue
            buf: list[str] = []
            for sent in RE_SENT.split(para):
                if _words(sent) > target:
                    if buf:
                        units.append((page_no, " ".join(buf)))
                        buf = []
                    w = sent.split()
                    for i in range(0, len(w), target):
                        units.append((page_no, " ".join(w[i:i + target])))
                    continue
                if buf and _words(" ".join(buf + [sent])) > target:
                    units.append((page_no, " ".join(buf)))
                    buf = []
                buf.append(sent)
            if buf:
                units.append((page_no, " ".join(buf)))
    return units


def chunk(pages: list[dict], target_words: int = 500, overlap_words: int = 50) -> list[dict]:
    target = max(50, int(target_words))
    overlap = max(0, min(int(overlap_words), target // 2))
    units = _units(pages, target)

    chunks: list[dict] = []
    cur: list[tuple[int, str]] = []
    cur_words = 0

    def emit():
        text = "\n\n".join(u[1] for u in cur)
        chunks.append({
            "chunk_no": len(chunks) + 1,
            "page_from": min(u[0] for u in cur),
            "page_to": max(u[0] for u in cur),
            "words": _words(text),
            "text": text,
        })

    i = 0
    while i < len(units):
        u = units[i]
        uw = _words(u[1])
        if cur and cur_words + uw > target:
            emit()
            # sobreposição: reaproveita as últimas unidades até "overlap" palavras
            carry: list[tuple[int, str]] = []
            cw = 0
            for prev in reversed(cur):
                pw = _words(prev[1])
                if cw + pw > overlap:
                    break
                carry.insert(0, prev)
                cw += pw
            # evita ciclo infinito se a sobreposição sozinha já impede avançar
            if carry and cw + uw > target:
                carry, cw = [], 0
            cur, cur_words = carry, cw
            continue
        cur.append(u)
        cur_words += uw
        i += 1
    if cur:
        emit()
    return chunks
