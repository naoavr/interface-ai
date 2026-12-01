"""
IDDMask NLP Service v1.1.0
Embeddings locais via Ollama (por omissão bge-m3, 1024 dimensões). Nada sai do servidor.
"""
from __future__ import annotations

import httpx

from . import config


class EmbedError(Exception):
    pass


def embed(texts: list[str], model: str | None = None) -> dict:
    model = model or config.EMBED_MODEL
    vectors: list[list[float]] = []
    with httpx.Client(timeout=config.EMBED_TIMEOUT) as client:
        for i in range(0, len(texts), max(1, config.EMBED_BATCH)):
            batch = [t if t.strip() else " " for t in texts[i:i + config.EMBED_BATCH]]
            try:
                r = client.post(f"{config.OLLAMA_URL}/api/embed",
                                json={"model": model, "input": batch, "truncate": True})
            except httpx.HTTPError as e:
                raise EmbedError(f"Ollama inacessível em {config.OLLAMA_URL}: {e}") from e
            if r.status_code != 200:
                raise EmbedError(f"Ollama devolveu HTTP {r.status_code}: {r.text[:300]}")
            data = r.json()
            emb = data.get("embeddings") or []
            if len(emb) != len(batch):
                raise EmbedError("Número de embeddings devolvidos não corresponde ao pedido.")
            vectors.extend(emb)

    dims = len(vectors[0]) if vectors else config.EMBED_DIMS
    if vectors and dims != config.EMBED_DIMS:
        raise EmbedError(
            f"O modelo '{model}' devolve {dims} dimensões mas EMBED_DIMS={config.EMBED_DIMS} "
            f"(tem de coincidir com a coluna VECTOR da base de dados)."
        )
    return {"model": model, "dims": dims, "embeddings": vectors}


def ollama_status() -> dict:
    try:
        with httpx.Client(timeout=5) as client:
            r = client.get(f"{config.OLLAMA_URL}/api/tags")
            r.raise_for_status()
            names = [m.get("name", "") for m in r.json().get("models", [])]
        present = any(n == config.EMBED_MODEL or n.startswith(config.EMBED_MODEL + ":") for n in names)
        return {"reachable": True, "model": config.EMBED_MODEL, "model_present": present}
    except Exception as e:
        return {"reachable": False, "model": config.EMBED_MODEL, "model_present": False, "error": str(e)[:200]}
