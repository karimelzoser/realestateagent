import re

import pytest
from fastapi.testclient import TestClient

from app import db


@pytest.fixture()
def client(dburl):
    from app.web.main import app
    return TestClient(app, follow_redirects=True)


AUTH = ("admin", "pw")


def test_requires_login(client):
    assert client.get("/").status_code == 401
    assert client.get("/", auth=("admin", "wrong")).status_code == 401
    assert client.get("/healthz").status_code == 200


def test_cross_site_post_blocked(client):
    r = client.post("/brokerages", data={"name": "X"}, auth=AUTH, headers={"origin": "https://evil.example", "host": "localhost"})
    assert r.status_code == 403


def test_full_admin_flow(client):
    r = client.post("/brokerages", data={"name": "Flow Brokerage", "wa_phone_number_id": "PN-FLOW"}, auth=AUTH)
    assert r.status_code == 200 and "Flow Brokerage" in r.text
    tid = re.search(r"/b/([0-9a-f-]{36})", r.text).group(1)
    assert "Created" in r.text
    base = f"/b/{tid}"
    client.post(f"{base}/developers", data={"name": "Palm Hills"}, auth=AUTH)
    dev_page = client.get(f"{base}/developers", auth=AUTH).text
    did = re.search(r"/developers/([0-9a-f-]{36})/delete", dev_page).group(1)
    client.post(f"{base}/projects", data={"developer_id": did, "name": "Badya", "area": "6 October", "delivery_date": "2030-01-01"}, auth=AUTH)
    pid = re.search(r"/projects/([0-9a-f-]{36})/delete", client.get(f"{base}/projects", auth=AUTH).text).group(1)
    r = client.post(f"{base}/units", data={"project_id": pid, "unit_code": "V1", "bedrooms": "4", "list_price_egp": "12,500,000", "status": "available"}, auth=AUTH)
    assert "Saved" in r.text and "V1" in r.text and "12,500,000" in r.text
    r = client.post(f"{base}/units", data={"project_id": pid, "unit_code": "V2", "list_price_egp": "-1"}, auth=AUTH)
    assert "must be" in r.text or "Check" in r.text
    r = client.post(f"{base}/plans", data={"project_id": pid, "name": "10/8", "down_payment_pct": "10", "years": "8"}, auth=AUTH)
    assert "10/8" in r.text
    r = client.post(f"{base}/plans", data={"project_id": pid, "name": "bad", "down_payment_pct": "150"}, auth=AUTH)
    assert "Down payment must be" in r.text
    files = {"file": ("u.csv", b"developer,project,unit_code,list_price_egp\nPalm Hills,Badya,V9,7000000\n", "text/csv")}
    r = client.post(f"{base}/import/units", files=files, auth=AUTH)
    assert "1 new" in r.text
    files = {"file": ("u.csv", b"developer,project,unit_code,list_price_egp\nPalm Hills,Badya,V9,abc\n", "text/csv")}
    assert "Nothing imported" in client.post(f"{base}/import/units", files=files, auth=AUTH).text
    r = client.post(f"{base}/knowledge", data={"title": "FAQ", "kind": "faq", "text": "Badya has a lagoon and a golf course."}, auth=AUTH)
    assert "Ingested 1 chunks" in r.text
    r = client.post(f"{base}/knowledge/test", data={"q": "golf"}, auth=AUTH)
    assert "golf course" in r.text
    r = client.post(f"{base}/leads", data={"phone": "+20 100 111 2233", "name": "Mona", "consent_basis": "Meta lead form"}, auth=AUTH)
    assert "Lead added" in r.text and "+201001112233" in r.text
    r = client.post(f"{base}/leads", data={"phone": "123", "consent_basis": "x"}, auth=AUTH)
    assert "international format" in r.text
    assert client.get(f"{base}/leads.csv", auth=AUTH).text.startswith("name,phone_e164")
    for tab in ["", "/developers", "/projects", "/units", "/plans", "/import", "/knowledge", "/leads"]:
        assert client.get(base + tab, auth=AUTH).status_code == 200
    assert client.get("/templates/units.csv", auth=AUTH).text.startswith("developer,project,unit_code")


def test_unknown_tenant_404(client):
    assert client.get("/b/not-a-uuid", auth=AUTH).status_code == 404
    assert client.get("/b/00000000-0000-0000-0000-000000000000", auth=AUTH).status_code == 404


def test_api_requires_key_and_runs_flow(client, tenant):
    body = {"phone_number_id": tenant["wa_phone_number_id"], "from_phone": "201001119999", "text": "ايقاف", "message_id": "wamid.api1"}
    assert client.post("/api/inbound", json=body).status_code == 401
    r = client.post("/api/inbound", json=body, headers={"x-api-key": "key"})
    assert r.status_code == 200 and r.json()["status"] == "replied" and r.json()["to"] == "201001119999"
    assert client.post("/api/inbound", json={**body, "phone_number_id": "nope"}, headers={"x-api-key": "key"}).status_code == 404


def test_outbound_first_touch_requires_consent(client, tenant):
    tid = str(tenant["id"])
    with db.conn(tid) as c:
        cur = c.cursor()
        cur.execute("INSERT INTO leads(tenant_id, phone_e164, stage) VALUES (%s,'+201002223333','new') RETURNING id", (tid,)); no_consent = str(cur.fetchone()["id"])
        cur.execute("INSERT INTO leads(tenant_id, phone_e164, stage) VALUES (%s,'+201002224444','new') RETURNING id", (tid,)); with_consent = str(cur.fetchone()["id"])
        cur.execute("INSERT INTO consents(tenant_id, lead_id, channel, basis) VALUES (%s,%s,'whatsapp','form')", (tid, with_consent))
    ids = [l["id"] for l in client.get("/api/outbound/first-touch", headers={"x-api-key": "key"}).json()["leads"]]
    assert with_consent in ids and no_consent not in ids
    r = client.post(f"/api/outbound/{with_consent}/sent", json={"kind": "first_touch", "template_name": "ask_intro"}, headers={"x-api-key": "key"})
    assert r.status_code == 200
    ids = [l["id"] for l in client.get("/api/outbound/first-touch", headers={"x-api-key": "key"}).json()["leads"]]
    assert with_consent not in ids
