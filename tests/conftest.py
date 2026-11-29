import os
import tempfile

import pytest

pgserver = pytest.importorskip("pgserver")


@pytest.fixture(scope="session")
def dburl():
    """A throwaway Postgres 16 with pgvector. Migrations run as the superuser; the app connects
    as a non-superuser role so row-level security is really enforced."""
    d = tempfile.mkdtemp(prefix="ask_pg_")
    srv = pgserver.get_server(d, cleanup_mode="stop")
    admin = srv.get_uri()
    import psycopg2

    from app import db
    c = psycopg2.connect(admin); c.autocommit = True
    cur = c.cursor()
    cur.execute("CREATE ROLE ask_app LOGIN PASSWORD 'x' NOSUPERUSER NOBYPASSRLS")
    cur.execute("CREATE DATABASE askdb OWNER postgres")
    c.close()
    base = admin.replace("/postgres?", "/askdb?")
    db.migrate(base)
    c = psycopg2.connect(base); c.autocommit = True
    cur = c.cursor()
    cur.execute("GRANT USAGE ON SCHEMA public TO ask_app")
    cur.execute("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ask_app")
    cur.execute("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO ask_app")
    c.close()
    host = d
    app_url = f"postgresql://ask_app:x@/askdb?host={host}"
    os.environ["DATABASE_URL"] = app_url
    from app import config
    config.DATABASE_URL = app_url
    config.ADMIN_PASSWORD = "pw"
    config.AGENT_API_KEY = "key"
    config.OPENAI_API_KEY = ""
    yield {"admin": base, "app": app_url}


@pytest.fixture()
def tenant(dburl):
    import uuid

    from app import db
    with db.conn(bypass=True) as c:
        cur = c.cursor()
        cur.execute("INSERT INTO tenants(name, wa_phone_number_id) VALUES (%s,%s) RETURNING *",
                    (f"B-{uuid.uuid4().hex[:6]}", uuid.uuid4().hex[:12]))
        return cur.fetchone()
