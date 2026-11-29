from .. import db
from .embed import embed


def search_knowledge(tenant_id: str, query: str, project_id: str | None = None, k: int = 5) -> list[dict]:
    """Top-k chunks for this brokerage only. Tenant filter is enforced twice: WHERE clause and RLS."""
    qv = db.vec(embed([query])[0])
    sql = ("SELECT c.text, d.title, c.project_id, 1 - (c.embedding <=> %s::vector) AS score "
           "FROM chunks c JOIN documents d ON d.id = c.document_id "
           "WHERE c.tenant_id = %s ")
    args: list = [qv, tenant_id]
    if project_id:
        sql += "AND (c.project_id = %s OR c.project_id IS NULL) "
        args.append(project_id)
    sql += "ORDER BY c.embedding <=> %s::vector LIMIT %s"
    args += [qv, k]
    with db.conn(tenant_id) as c:
        cur = c.cursor()
        cur.execute(sql, args)
        return [{"text": r["text"], "source": r["title"], "score": round(float(r["score"]), 4)} for r in cur.fetchall()]
