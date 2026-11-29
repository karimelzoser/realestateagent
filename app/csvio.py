"""CSV import for developers, projects, units and payment plans. All rows are validated first;
if any row is bad nothing is written. Header names are English, lower case."""
import csv
import io
from datetime import date, datetime

from . import db

FORMATS = {
    "developers": ["name", "description", "website"],
    "projects": ["developer", "name", "area", "city", "delivery_date", "description"],
    "units": ["developer", "project", "unit_code", "type", "bedrooms", "bua_m2", "floor", "finishing",
              "list_price_egp", "status", "price_as_of"],
    "payment_plans": ["developer", "project", "name", "down_payment_pct", "years", "installment_freq",
                      "maintenance_pct", "valid_from", "valid_to", "notes"],
}
STATUSES = {"available", "reserved", "sold"}
FREQS = {"monthly", "quarterly", "semiannual", "yearly"}


def template(kind: str) -> str:
    return ",".join(FORMATS[kind]) + "\n"


def _num(v, field, errs, line, integer=False, lo=None, hi=None):
    v = (v or "").strip().replace(",", "")
    if v == "":
        return None
    try:
        n = float(v)
    except ValueError:
        errs.append(f"line {line}: {field} '{v}' is not a number")
        return None
    if lo is not None and n < lo or hi is not None and n > hi:
        errs.append(f"line {line}: {field} {v} is out of range")
        return None
    return int(n) if integer else n


def _date(v, field, errs, line):
    v = (v or "").strip()
    if not v:
        return None
    try:
        return date.fromisoformat(v)
    except ValueError:
        errs.append(f"line {line}: {field} '{v}' must be YYYY-MM-DD")
        return None


def parse(kind: str, data: bytes) -> tuple[list[dict], list[str]]:
    if kind not in FORMATS:
        raise ValueError(f"unknown kind {kind}")
    text = data.decode("utf-8-sig", errors="replace")
    reader = csv.DictReader(io.StringIO(text))
    cols = [c.strip().lower() for c in (reader.fieldnames or [])]
    errs: list[str] = []
    required = {"developers": ["name"], "projects": ["developer", "name"],
                "units": ["developer", "project", "unit_code"], "payment_plans": ["developer", "project", "name"]}[kind]
    missing = [c for c in required if c not in cols]
    if missing:
        return [], [f"missing column(s): {', '.join(missing)}. Expected: {', '.join(FORMATS[kind])}"]
    rows = []
    seen = set()
    for i, raw in enumerate(reader, start=2):
        r = {k.strip().lower(): (v or "").strip() for k, v in raw.items() if k}
        if not any(r.values()):
            continue
        for f in required:
            if not r.get(f):
                errs.append(f"line {i}: {f} is required")
        if kind == "units":
            key = (r.get("developer"), r.get("project"), r.get("unit_code"))
            if key in seen:
                errs.append(f"line {i}: duplicate unit_code {r.get('unit_code')} in this file")
            seen.add(key)
            r["bedrooms"] = _num(r.get("bedrooms"), "bedrooms", errs, i, True, 0, 20)
            r["bua_m2"] = _num(r.get("bua_m2"), "bua_m2", errs, i, False, 1, 100000)
            r["floor"] = _num(r.get("floor"), "floor", errs, i, True, -5, 200)
            r["list_price_egp"] = _num(r.get("list_price_egp"), "list_price_egp", errs, i, True, 1, 10**12)
            st = (r.get("status") or "available").lower()
            if st not in STATUSES:
                errs.append(f"line {i}: status '{st}' must be one of {sorted(STATUSES)}")
            r["status"] = st
            ts = r.get("price_as_of")
            if ts:
                try:
                    r["price_as_of"] = datetime.fromisoformat(ts)
                except ValueError:
                    errs.append(f"line {i}: price_as_of '{ts}' must be YYYY-MM-DD or ISO datetime")
            else:
                r["price_as_of"] = None
        elif kind == "projects":
            r["delivery_date"] = _date(r.get("delivery_date"), "delivery_date", errs, i)
        elif kind == "payment_plans":
            r["down_payment_pct"] = _num(r.get("down_payment_pct"), "down_payment_pct", errs, i, False, 0, 100)
            r["years"] = _num(r.get("years"), "years", errs, i, True, 0, 20)
            r["maintenance_pct"] = _num(r.get("maintenance_pct"), "maintenance_pct", errs, i, False, 0, 100)
            fr = (r.get("installment_freq") or "quarterly").lower()
            if fr not in FREQS:
                errs.append(f"line {i}: installment_freq '{fr}' must be one of {sorted(FREQS)}")
            r["installment_freq"] = fr
            r["valid_from"] = _date(r.get("valid_from"), "valid_from", errs, i)
            r["valid_to"] = _date(r.get("valid_to"), "valid_to", errs, i)
        rows.append(r)
    if not rows and not errs:
        errs.append("file has no data rows")
    return rows, errs


def _developer_id(cur, tenant_id, name, create=False):
    cur.execute("SELECT id FROM developers WHERE tenant_id=%s AND lower(name)=lower(%s)", (tenant_id, name))
    r = cur.fetchone()
    if r:
        return r["id"]
    if not create:
        return None
    cur.execute("INSERT INTO developers(tenant_id,name) VALUES (%s,%s) RETURNING id", (tenant_id, name))
    return cur.fetchone()["id"]


def _project_id(cur, tenant_id, dev, proj):
    cur.execute("SELECT p.id FROM projects p JOIN developers d ON d.id=p.developer_id "
                "WHERE p.tenant_id=%s AND lower(d.name)=lower(%s) AND lower(p.name)=lower(%s)", (tenant_id, dev, proj))
    r = cur.fetchone()
    return r["id"] if r else None


def load(tenant_id: str, kind: str, data: bytes) -> dict:
    """Parse, validate, then upsert in one transaction. Returns {inserted, updated, errors}."""
    rows, errs = parse(kind, data)
    if errs:
        return {"inserted": 0, "updated": 0, "errors": errs}
    ins = upd = 0
    with db.conn(tenant_id) as c:
        cur = c.cursor()
        for n, r in enumerate(rows, start=2):
            if kind == "developers":
                cur.execute("INSERT INTO developers(tenant_id,name,description,website) VALUES (%s,%s,%s,%s) "
                            "ON CONFLICT (tenant_id,name) DO UPDATE SET description=EXCLUDED.description, website=EXCLUDED.website "
                            "RETURNING (xmax = 0) AS inserted", (tenant_id, r["name"], r.get("description"), r.get("website")))
            elif kind == "projects":
                did = _developer_id(cur, tenant_id, r["developer"], create=True)
                cur.execute("INSERT INTO projects(tenant_id,developer_id,name,area,city,delivery_date,description) VALUES (%s,%s,%s,%s,%s,%s,%s) "
                            "ON CONFLICT (tenant_id,developer_id,name) DO UPDATE SET area=EXCLUDED.area, city=EXCLUDED.city, "
                            "delivery_date=EXCLUDED.delivery_date, description=EXCLUDED.description RETURNING (xmax = 0) AS inserted",
                            (tenant_id, did, r["name"], r.get("area"), r.get("city"), r["delivery_date"], r.get("description")))
            else:
                pid = _project_id(cur, tenant_id, r["developer"], r["project"])
                if not pid:
                    c.rollback()
                    return {"inserted": 0, "updated": 0,
                            "errors": [f"line {n}: project '{r['developer']} / {r['project']}' does not exist. Import projects first."]}
                if kind == "units":
                    cur.execute("INSERT INTO units(tenant_id,project_id,unit_code,type,bedrooms,bua_m2,floor,finishing,list_price_egp,status,price_as_of) "
                                "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,COALESCE(%s, now())) "
                                "ON CONFLICT (tenant_id,project_id,unit_code) DO UPDATE SET type=EXCLUDED.type, bedrooms=EXCLUDED.bedrooms, "
                                "bua_m2=EXCLUDED.bua_m2, floor=EXCLUDED.floor, finishing=EXCLUDED.finishing, list_price_egp=EXCLUDED.list_price_egp, "
                                "status=EXCLUDED.status, price_as_of=EXCLUDED.price_as_of RETURNING (xmax = 0) AS inserted",
                                (tenant_id, pid, r["unit_code"], r.get("type"), r["bedrooms"], r["bua_m2"], r["floor"],
                                 r.get("finishing"), r["list_price_egp"], r["status"], r["price_as_of"]))
                else:
                    cur.execute("INSERT INTO payment_plans(tenant_id,project_id,name,down_payment_pct,years,installment_freq,maintenance_pct,valid_from,valid_to,notes) "
                                "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s) "
                                "ON CONFLICT (tenant_id,project_id,name) DO UPDATE SET down_payment_pct=EXCLUDED.down_payment_pct, years=EXCLUDED.years, "
                                "installment_freq=EXCLUDED.installment_freq, maintenance_pct=EXCLUDED.maintenance_pct, valid_from=EXCLUDED.valid_from, "
                                "valid_to=EXCLUDED.valid_to, notes=EXCLUDED.notes RETURNING (xmax = 0) AS inserted",
                                (tenant_id, pid, r["name"], r["down_payment_pct"], r["years"], r["installment_freq"],
                                 r["maintenance_pct"], r["valid_from"], r["valid_to"], r.get("notes")))
            if cur.fetchone()["inserted"]:
                ins += 1
            else:
                upd += 1
    return {"inserted": ins, "updated": upd, "errors": []}
