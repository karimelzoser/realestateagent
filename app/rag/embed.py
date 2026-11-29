"""Embeddings. Uses OpenAI when OPENAI_API_KEY is set, else a deterministic hash embedder
(good enough for tests and local demos, NOT for production quality search)."""
import hashlib
import math
import re

from .. import config


def _hash_embed(text: str) -> list[float]:
    v = [0.0] * config.EMBED_DIM
    for tok in re.findall(r"\w+", text.lower()):
        h = int(hashlib.sha256(tok.encode()).hexdigest(), 16)
        v[h % config.EMBED_DIM] += 1.0 if (h >> 20) & 1 else -1.0
    n = math.sqrt(sum(x * x for x in v)) or 1.0
    return [x / n for x in v]


def embed(texts: list[str]) -> list[list[float]]:
    if not texts:
        return []
    if not config.OPENAI_API_KEY:
        return [_hash_embed(t) for t in texts]
    from openai import OpenAI
    client = OpenAI(api_key=config.OPENAI_API_KEY)
    out = []
    for i in range(0, len(texts), 64):
        r = client.embeddings.create(model=config.OPENAI_EMBED_MODEL, input=texts[i:i + 64])
        out.extend(d.embedding for d in r.data)
    return out
