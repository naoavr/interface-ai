"""
IDDMask NLP Service v2.0.0
Verificação adicional com um modelo de linguagem LOCAL (Ollama, ex.: qwen2.5:7b).

Lê cada página e devolve os dados pessoais/confidenciais que as regras e o NER
falharam (nomes em minúsculas, alcunhas, referências indiretas). O texto nunca sai
do servidor. É mais lento: só corre quando o projeto o pede (opção "llm").
"""
from __future__ import annotations

import json
import logging

import httpx

from . import config

log = logging.getLogger("iddmask.llm")

# tipos que o modelo pode devolver (os numéricos com validação ficam com as regras)
LLM_TYPES = ["PESSOA", "EMPRESA", "ORGANIZACAO", "MORADA", "LOCAL", "IDENTIFICADOR", "DATA_NASCIMENTO", "PROCESSO", "TERMO"]

_PROMPT = (
    "És um verificador de confidencialidade. Lê o texto e lista TODOS os dados que identificam pessoas, "
    "empresas ou casos concretos e que ainda aparecem em claro: nomes de pessoas (também em minúsculas ou só o "
    "apelido), empresas, moradas, números de cliente/contrato/processo, datas de nascimento. "
    "Ignora o que já está entre parênteses retos, como [PESSOA_1]. Ignora cargos, profissões, entidades públicas "
    "genéricas, países, meses e palavras comuns. Copia cada valor EXATAMENTE como aparece no texto. "
    "Tipos permitidos: {types}. Responde só com JSON."
)
_SCHEMA = {
    "type": "object",
    "properties": {
        "entities": {
            "type": "array",
            "items": {
                "type": "object",
                "properties": {"type": {"type": "string"}, "text": {"type": "string"}},
                "required": ["type", "text"],
            },
        }
    },
    "required": ["entities"],
}


def available() -> dict:
    """Estado para o /health: modelo configurado e presente no Ollama."""
    if not config.LLM_MODEL:
        return {"model": None, "present": False}
    try:
        r = httpx.get(f"{config.OLLAMA_URL}/api/tags", timeout=5)
        names = [m.get("name", "") for m in r.json().get("models", [])]
        present = any(n == config.LLM_MODEL or n.startswith(config.LLM_MODEL + ":") or config.LLM_MODEL == n.split(":")[0] for n in names)
    except Exception:  # noqa: BLE001
        present = False
    return {"model": config.LLM_MODEL, "present": present}


def _chunks(text: str, size: int) -> list[str]:
    out, cur = [], ""
    for para in text.split("\n"):
        if len(cur) + len(para) + 1 > size and cur:
            out.append(cur)
            cur = ""
        cur += para + "\n"
    if cur.strip():
        out.append(cur)
    return out


def entities(text: str, types: set[str]) -> list[tuple[str, str]]:
    """[(TIPO, valor)] encontrados pelo modelo. Em caso de erro devolve [] (as outras deteções continuam)."""
    allowed = [t for t in LLM_TYPES if t in types]
    if not config.LLM_MODEL or not allowed or not text.strip():
        return []
    found: list[tuple[str, str]] = []
    try:
        with httpx.Client(timeout=config.LLM_TIMEOUT) as client:
            for part in _chunks(text, config.LLM_CHUNK_CHARS):
                r = client.post(f"{config.OLLAMA_URL}/api/chat", json={
                    "model": config.LLM_MODEL,
                    "stream": False,
                    "format": _SCHEMA,
                    "options": {"temperature": 0, "num_ctx": 8192},
                    "messages": [
                        {"role": "system", "content": _PROMPT.format(types=", ".join(allowed))},
                        {"role": "user", "content": part},
                    ],
                })
                if r.status_code != 200:
                    log.warning("Ollama (LLM) HTTP %s: %s", r.status_code, r.text[:200])
                    continue
                content = r.json().get("message", {}).get("content", "")
                try:
                    data = json.loads(content)
                except json.JSONDecodeError:
                    continue
                for item in data.get("entities", []) if isinstance(data, dict) else []:
                    if not isinstance(item, dict):
                        continue
                    t = str(item.get("type", "")).upper().strip()
                    v = str(item.get("text", "")).strip()
                    if t in allowed and 3 <= len(v) <= 120 and not v.startswith("["):
                        found.append((t, v))
    except httpx.HTTPError as e:
        log.warning("Ollama (LLM) inacessível: %s", e)
    return found
