import psycopg2
import pytest

from app import db


def seed(tid, dev="D", proj="P", code="U1", price=1000000):
    with db.conn(str(tid)) as c:
        cur = c.cursor()
        cur.execute("INSERT INTO developers(tenant_id,name) VALUES (%s,%s) RETURNING id", (tid, dev))
        d = cur.fetchone()["id"]
        cur.execute("INSERT INTO projects(tenant_id,developer_id,name,area) VALUES (%s,%s,%s,'New Cairo') RETURNING id", (tid, d, proj))
        p = cur.fetchone()["id"]
        cur.execute("INSERT INTO units(tenant_id,project_id,unit_code,bedrooms,list_price_egp) VALUES (%s,%s,%s,3,%s)", (tid, p, code, price))
        return p


def test_migrations_idempotent(dburl):
    assert db.migrate(dburl["admin"]) == []


def test_rls_isolates_tenants(tenant, dburl):
    from tests.conftest import tenant as _  # noqa
    other = None
    with db.conn(bypass=True) as c:
        cur = c.cursor()
        cur.execute("INSERT INTO tenants(name) VALUES ('Other brokerage') ON CONFLICT DO NOTHING")
        cur.execute("SELECT id FROM tenants WHERE name='Other brokerage'")
        other = cur.fetchone()["id"]
    seed(tenant["id"], code="A1")
    seed(other, dev="D2", code="B1")
    with db.conn(str(tenant["id"])) as c:
        cur = c.cursor()
        cur.execute("SELECT unit_code FROM units")
        assert [r["unit_code"] for r in cur.fetchall()] == ["A1"]
    with db.conn(None) as c:  # no tenant set: sees nothing
        cur = c.cursor()
        cur.execute("SELECT count(*) AS n FROM units")
        assert cur.fetchone()["n"] == 0


def test_rls_blocks_cross_tenant_write(tenant):
    with db.conn(bypass=True) as c:
        cur = c.cursor()
        cur.execute("INSERT INTO tenants(name) VALUES ('Victim') ON CONFLICT DO NOTHING RETURNING id")
        r = cur.fetchone()
        if r is None:
            cur.execute("SELECT id FROM tenants WHERE name='Victim'"); r = cur.fetchone()
    with pytest.raises(psycopg2.errors.InsufficientPrivilege):
        with db.conn(str(tenant["id"])) as c:
            c.cursor().execute("INSERT INTO developers(tenant_id,name) VALUES (%s,'x')", (r["id"],))


def test_price_must_be_positive(tenant):
    p = seed(tenant["id"], code="Z1")
    with pytest.raises(psycopg2.errors.CheckViolation):
        with db.conn(str(tenant["id"])) as c:
            c.cursor().execute("INSERT INTO units(tenant_id,project_id,unit_code,list_price_egp) VALUES (%s,%s,'Z2',-5)", (tenant["id"], p))
