"""Ingest descriptive text (brochures, FAQs, policies) for one brokerage into pgvector."""
import hashlib
import re

from .. import db
from .embed import embed


def chunk_text(text: str, max_chars: int = 900, overlap: int = 120) -> list[str]:
    text = re.sub(r"[ \t]+", " ", text.replace("\r", "")).strip()
    paras = [p.strip() for p in re.split(r"\n\s*\n", text) if p.strip()]
    chunks, cur = [], ""
    for p in paras:
        if len(cur) + len(p) + 2 <= max_chars:
            cur = f"{cur}\n\n{p}" if cur else p
            continue
        if cur:
            chunks.append(cur)
        while len(p) > max_chars:
            chunks.append(p[:max_chars])
            p = p[max_chars - overlap:]
        cur = p
    if cur:
        chunks.append(cur)
    return chunks


def ingest_text(tenant_id: str, title: str, text: str, kind: str = "faq", project_id: str | None = None) -> dict:
    """Returns {document_id, chunks, duplicate}. Same text twice for one brokerage is skipped."""
    sha = hashlib.sha256(text.encode()).hexdigest()
    pieces = chunk_text(text)
    if not pieces:
        raise ValueError("No text to ingest")
    with db.conn(tenant_id) as c:
        cur = c.cursor()
        cur.execute("SELECT id FROM documents WHERE tenant_id=%s AND sha256=%s", (tenant_id, sha))
        row = cur.fetchone()
        if row:
            return {"document_id": str(row["id"]), "chunks": 0, "duplicate": True}
        vectors = embed(pieces)
        cur.execute("INSERT INTO documents(tenant_id, project_id, kind, title, sha256) VALUES (%s,%s,%s,%s,%s) RETURNING id",
                    (tenant_id, project_id, kind, title, sha))
        doc_id = cur.fetchone()["id"]
        for i, (p, v) in enumerate(zip(pieces, vectors, strict=True)):
            cur.execute("INSERT INTO chunks(tenant_id, document_id, project_id, ord, text, embedding) VALUES (%s,%s,%s,%s,%s,%s::vector)",
                        (tenant_id, doc_id, project_id, i, p, db.vec(v)))
    return {"document_id": str(doc_id), "chunks": len(pieces), "duplicate": False}


def extract_text(filename: str, data: bytes) -> str:
    name = filename.lower()
    if name.endswith((".txt", ".md", ".csv")):
        return data.decode("utf-8", errors="replace")
    raise ValueError("Upload .txt or .md, or paste the text. PDF parsing is not included in this version.")
