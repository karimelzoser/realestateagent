from app import csvio, db
from app.rag import ingest
from app.rag.search import search_knowledge


def test_parse_reports_all_errors():
    data = b"developer,project,unit_code,bedrooms,list_price_egp,status\nD,P,A1,x,-5,gone\nD,P,A1,2,100,available\n"
    rows, errs = csvio.parse("units", data)
    text = " ".join(errs)
    assert "bedrooms" in text and "list_price_egp" in text and "status" in text and "duplicate" in text


def test_missing_column():
    _, errs = csvio.parse("projects", b"name\nX\n")
    assert errs and "missing column" in errs[0]


def test_import_all_four_kinds_and_upsert(tenant):
    tid = str(tenant["id"])
    assert csvio.load(tid, "developers", b"name,description\nEmaar,big\n")["inserted"] == 1
    r = csvio.load(tid, "projects", b"developer,name,area,delivery_date\nEmaar,Uptown,New Cairo,2029-06-01\n")
    assert r["inserted"] == 1 and not r["errors"]
    csv_units = b"developer,project,unit_code,type,bedrooms,bua_m2,list_price_egp\nEmaar,Uptown,A1,apartment,3,185,9500000\nEmaar,Uptown,A2,apartment,2,120,6000000\n"
    assert csvio.load(tid, "units", csv_units)["inserted"] == 2
    again = csvio.load(tid, "units", csv_units.replace(b"9500000", b"9900000"))
    assert again["updated"] == 2 and again["inserted"] == 0
    pl = csvio.load(tid, "payment_plans", b"developer,project,name,down_payment_pct,years\nEmaar,Uptown,10/8,10,8\n")
    assert pl["inserted"] == 1
    with db.conn(tid) as c:
        cur = c.cursor(); cur.execute("SELECT list_price_egp FROM units WHERE unit_code='A1'")
        assert int(cur.fetchone()["list_price_egp"]) == 9900000


def test_unknown_project_rolls_back(tenant):
    tid = str(tenant["id"])
    r = csvio.load(tid, "units", b"developer,project,unit_code\nNope,Nope,A1\n")
    assert r["errors"] and "does not exist" in r["errors"][0]


def test_chunking():
    text = "\n\n".join(f"Paragraph {i} " + "word " * 80 for i in range(10))
    ch = ingest.chunk_text(text, 900)
    assert len(ch) > 3 and all(len(c) <= 1000 for c in ch)


def test_ingest_dedupe_and_search_isolated(tenant, dburl):
    tid = str(tenant["id"])
    with db.conn(bypass=True) as c:
        cur = c.cursor(); cur.execute("INSERT INTO tenants(name) VALUES ('Rival') ON CONFLICT DO NOTHING") 
        cur.execute("SELECT id FROM tenants WHERE name='Rival'"); rival = str(cur.fetchone()["id"])
    a = ingest.ingest_text(tid, "Amenities", "The compound has a clubhouse, a swimming pool and a kids area.")
    assert a["chunks"] == 1 and not a["duplicate"]
    assert ingest.ingest_text(tid, "Amenities", "The compound has a clubhouse, a swimming pool and a kids area.")["duplicate"]
    ingest.ingest_text(rival, "Secret", "Rival secret commission policy is twelve percent.")
    hits = search_knowledge(tid, "swimming pool clubhouse")
    assert hits and "clubhouse" in hits[0]["text"]
    assert all("Rival" not in h["text"] for h in hits)
    assert all("commission" not in h["text"] for h in search_knowledge(tid, "commission policy"))
