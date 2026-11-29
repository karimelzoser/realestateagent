"""Database access. Every connection sets the tenant for row-level security."""
from contextlib import contextmanager
from pathlib import Path

import psycopg2
import psycopg2.extras

from . import config


@contextmanager
def conn(tenant_id: str | None = None, bypass: bool = False):
    """Open a transaction. Pass tenant_id for tenant scope, or bypass=True for the admin console."""
    c = psycopg2.connect(config.DATABASE_URL, cursor_factory=psycopg2.extras.RealDictCursor)
    try:
        with c.cursor() as cur:
            cur.execute("SELECT set_config('app.bypass', %s, true), set_config('app.tenant_id', %s, true)",
                        ("on" if bypass else "off", tenant_id or ""))
        yield c
        c.commit()
    except Exception:
        c.rollback()
        raise
    finally:
        c.close()


def vec(v: list[float]) -> str:
    return "[" + ",".join(f"{x:.6f}" for x in v) + "]"


def migrate(database_url: str | None = None) -> list[str]:
    """Apply db/migrations/*.sql in order, once each. Returns the names applied."""
    url = database_url or config.MIGRATE_DATABASE_URL
    c = psycopg2.connect(url)
    applied = []
    try:
        c.autocommit = True
        cur = c.cursor()
        cur.execute("CREATE TABLE IF NOT EXISTS schema_migrations (name text PRIMARY KEY, applied_at timestamptz DEFAULT now())")
        cur.execute("SELECT name FROM schema_migrations")
        done = {r[0] for r in cur.fetchall()}
        for f in sorted((Path(__file__).resolve().parent.parent / "db" / "migrations").glob("*.sql")):
            if f.name in done:
                continue
            cur.execute(f.read_text())
            cur.execute("INSERT INTO schema_migrations(name) VALUES (%s)", (f.name,))
            applied.append(f.name)
    finally:
        c.close()
    return applied


if __name__ == "__main__":
    print("applied:", migrate() or "nothing new")
