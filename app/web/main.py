"""Admin console + agent API. Server-rendered, no JS build step."""
import secrets
import uuid
from pathlib import Path
from urllib.parse import urlparse

from fastapi import Depends, FastAPI, File, Form, HTTPException, Request, UploadFile
from fastapi.responses import HTMLResponse, PlainTextResponse, RedirectResponse
from fastapi.security import HTTPBasic, HTTPBasicCredentials
from fastapi.staticfiles import StaticFiles
from fastapi.templating import Jinja2Templates
from pydantic import BaseModel

from .. import config, csvio, db
from ..agent import runner
from ..rag import ingest

app = FastAPI(title="ASK real estate sales agent")
templates = Jinja2Templates(directory=str(Path(__file__).parent / "templates"))
app.mount("/static", StaticFiles(directory=str(Path(__file__).parent / "static")), name="static")
basic = HTTPBasic(auto_error=False)


def admin(creds: HTTPBasicCredentials | None = Depends(basic)):
    if not config.ADMIN_PASSWORD:
        raise HTTPException(503, "Set ADMIN_PASSWORD in the environment first.")
    ok = creds and secrets.compare_digest(creds.username, config.ADMIN_USER) and \
        secrets.compare_digest(creds.password, config.ADMIN_PASSWORD)
    if not ok:
        raise HTTPException(401, "Login required", headers={"WWW-Authenticate": 'Basic realm="ASK admin"'})


def api_key(request: Request):
    key = request.headers.get("x-api-key", "")
    if not config.AGENT_API_KEY or not secrets.compare_digest(key, config.AGENT_API_KEY):
        raise HTTPException(401, "Bad or missing X-API-Key")


@app.middleware("http")
async def same_origin_for_posts(request: Request, call_next):
    """Basic auth is cached by browsers, so block cross-site form posts to the admin pages."""
    if request.method == "POST" and not request.url.path.startswith("/api/"):
        src = request.headers.get("origin") or request.headers.get("referer")
        if src and urlparse(src).netloc != request.headers.get("host"):
            return PlainTextResponse("Cross-site request blocked", status_code=403)
    return await call_next(request)


def page(request: Request, name: str, **ctx):
    return templates.TemplateResponse(request, name, ctx)


def _uuid(v: str) -> str:
    try:
        return str(uuid.UUID(v))
    except ValueError:
        raise HTTPException(404, "Not found") from None


def tenant_or_404(tid: str) -> dict:
    tid = _uuid(tid)
    with db.conn(bypass=True) as c:
        cur = c.cursor()
        cur.execute("SELECT * FROM tenants WHERE id=%s", (tid,))
        t = cur.fetchone()
    if not t:
        raise HTTPException(404, "Brokerage not found")
    return t


def rows(tid: str, sql: str, args=()):
    with db.conn(tid) as c:
        cur = c.cursor()
        cur.execute(sql, args)
        return cur.fetchall()


def flash(url: str, msg: str, error: bool = False):
    from urllib.parse import quote
    return RedirectResponse(f"{url}?{'err' if error else 'msg'}={quote(msg)}", status_code=303)


@app.get("/healthz")
def healthz():
    with db.conn(bypass=True) as c:
        c.cursor().execute("SELECT 1")
    return {"ok": True}


# ---------- brokerages ----------
@app.get("/", response_class=HTMLResponse, dependencies=[Depends(admin)])
def home(request: Request):
    with db.conn(bypass=True) as c:
        cur = c.cursor()
        cur.execute("SELECT t.*, (SELECT count(*) FROM units u WHERE u.tenant_id=t.id) AS units, "
                    "(SELECT count(*) FROM leads l WHERE l.tenant_id=t.id) AS leads FROM tenants t ORDER BY t.name")
        ts = cur.fetchall()
    return page(request, "home.html", tenants=ts, t=None)


@app.post("/brokerages", dependencies=[Depends(admin)])
def create_brokerage(name: str = Form(...), agent_name: str = Form("Sara"), wa_phone_number_id: str = Form(""),
                     handoff_phone: str = Form("")):
    name = name.strip()
    if not name:
        return flash("/", "Name is required", True)
    try:
        with db.conn(bypass=True) as c:
            c.cursor().execute("INSERT INTO tenants(name, agent_name, wa_phone_number_id, handoff_phone) VALUES (%s,%s,%s,%s)",
                               (name, agent_name.strip() or "Sara", wa_phone_number_id.strip() or None, handoff_phone.strip() or None))
    except Exception as e:
        return flash("/", "Could not create: name or WhatsApp number ID already exists" if "unique" in str(e).lower() else str(e), True)
    return flash("/", f"Created {name}")


@app.get("/b/{tid}", response_class=HTMLResponse, dependencies=[Depends(admin)])
def brokerage(request: Request, tid: str):
    t = tenant_or_404(tid)
    tid = str(t["id"])
    counts = rows(tid, "SELECT (SELECT count(*) FROM developers) d, (SELECT count(*) FROM projects) p, (SELECT count(*) FROM units) u, "
                       "(SELECT count(*) FROM payment_plans) pp, (SELECT count(*) FROM documents) doc, (SELECT count(*) FROM leads) l")[0]
    return page(request, "brokerage.html", t=t, counts=counts, tab="overview")


@app.post("/b/{tid}/settings", dependencies=[Depends(admin)])
def settings(tid: str, agent_name: str = Form(...), wa_phone_number_id: str = Form(""), handoff_phone: str = Form(""),
             handoff_value_egp: int = Form(15000000)):
    t = tenant_or_404(tid)
    with db.conn(bypass=True) as c:
        c.cursor().execute("UPDATE tenants SET agent_name=%s, wa_phone_number_id=%s, handoff_phone=%s, handoff_value_egp=%s WHERE id=%s",
                           (agent_name.strip() or "Sara", wa_phone_number_id.strip() or None, handoff_phone.strip() or None, handoff_value_egp, t["id"]))
    return flash(f"/b/{t['id']}", "Saved")


# ---------- developers ----------
@app.get("/b/{tid}/developers", response_class=HTMLResponse, dependencies=[Depends(admin)])
def developers(request: Request, tid: str):
    t = tenant_or_404(tid)
    ds = rows(str(t["id"]), "SELECT d.*, (SELECT count(*) FROM projects p WHERE p.developer_id=d.id) AS projects FROM developers d ORDER BY d.name")
    return page(request, "developers.html", t=t, items=ds, tab="developers")


@app.post("/b/{tid}/developers", dependencies=[Depends(admin)])
def add_developer(tid: str, name: str = Form(...), description: str = Form(""), website: str = Form("")):
    t = tenant_or_404(tid)
    if not name.strip():
        return flash(f"/b/{t['id']}/developers", "Name is required", True)
    with db.conn(str(t["id"])) as c:
        c.cursor().execute("INSERT INTO developers(tenant_id,name,description,website) VALUES (%s,%s,%s,%s) "
                           "ON CONFLICT (tenant_id,name) DO UPDATE SET description=EXCLUDED.description, website=EXCLUDED.website",
                           (t["id"], name.strip(), description or None, website or None))
    return flash(f"/b/{t['id']}/developers", "Saved")


@app.post("/b/{tid}/developers/{did}/delete", dependencies=[Depends(admin)])
def del_developer(tid: str, did: str):
    t = tenant_or_404(tid)
    with db.conn(str(t["id"])) as c:
        c.cursor().execute("DELETE FROM developers WHERE id=%s AND tenant_id=%s", (_uuid(did), t["id"]))
    return flash(f"/b/{t['id']}/developers", "Developer and its projects, units and plans deleted")


# ---------- projects ----------
@app.get("/b/{tid}/projects", response_class=HTMLResponse, dependencies=[Depends(admin)])
def projects(request: Request, tid: str):
    t = tenant_or_404(tid); k = str(t["id"])
    ps = rows(k, "SELECT p.*, d.name AS developer, (SELECT count(*) FROM units u WHERE u.project_id=p.id) AS units "
                 "FROM projects p JOIN developers d ON d.id=p.developer_id ORDER BY d.name, p.name")
    ds = rows(k, "SELECT id, name FROM developers ORDER BY name")
    return page(request, "projects.html", t=t, items=ps, developers=ds, tab="projects")


@app.post("/b/{tid}/projects", dependencies=[Depends(admin)])
def add_project(tid: str, developer_id: str = Form(...), name: str = Form(...), area: str = Form(""), city: str = Form(""),
                delivery_date: str = Form(""), description: str = Form("")):
    t = tenant_or_404(tid)
    try:
        dd = csvio.date.fromisoformat(delivery_date) if delivery_date else None
    except ValueError:
        return flash(f"/b/{t['id']}/projects", "Delivery date must be YYYY-MM-DD", True)
    with db.conn(str(t["id"])) as c:
        cur = c.cursor()
        cur.execute("SELECT 1 FROM developers WHERE id=%s AND tenant_id=%s", (_uuid(developer_id), t["id"]))
        if not cur.fetchone():
            return flash(f"/b/{t['id']}/projects", "Choose a developer first", True)
        cur.execute("INSERT INTO projects(tenant_id,developer_id,name,area,city,delivery_date,description) VALUES (%s,%s,%s,%s,%s,%s,%s) "
                    "ON CONFLICT (tenant_id,developer_id,name) DO UPDATE SET area=EXCLUDED.area, city=EXCLUDED.city, "
                    "delivery_date=EXCLUDED.delivery_date, description=EXCLUDED.description",
                    (t["id"], developer_id, name.strip(), area or None, city or None, dd, description or None))
    return flash(f"/b/{t['id']}/projects", "Saved")


@app.post("/b/{tid}/projects/{pid}/delete", dependencies=[Depends(admin)])
def del_project(tid: str, pid: str):
    t = tenant_or_404(tid)
    with db.conn(str(t["id"])) as c:
        c.cursor().execute("DELETE FROM projects WHERE id=%s AND tenant_id=%s", (_uuid(pid), t["id"]))
    return flash(f"/b/{t['id']}/projects", "Project deleted")


# ---------- units ----------
@app.get("/b/{tid}/units", response_class=HTMLResponse, dependencies=[Depends(admin)])
def units(request: Request, tid: str, project: str = ""):
    t = tenant_or_404(tid); k = str(t["id"])
    sql = ("SELECT u.*, p.name AS project, d.name AS developer FROM units u JOIN projects p ON p.id=u.project_id "
           "JOIN developers d ON d.id=p.developer_id ")
    args: list = []
    if project:
        sql += "WHERE u.project_id=%s "; args.append(_uuid(project))
    sql += "ORDER BY d.name, p.name, u.unit_code LIMIT 500"
    ps = rows(k, "SELECT p.id, p.name, d.name AS developer FROM projects p JOIN developers d ON d.id=p.developer_id ORDER BY d.name, p.name")
    return page(request, "units.html", t=t, items=rows(k, sql, args), projects=ps, selected=project, tab="units")


@app.post("/b/{tid}/units", dependencies=[Depends(admin)])
def add_unit(tid: str, project_id: str = Form(...), unit_code: str = Form(...), type: str = Form(""), bedrooms: str = Form(""),
             bua_m2: str = Form(""), floor: str = Form(""), finishing: str = Form(""), list_price_egp: str = Form(""),
             status: str = Form("available")):
    t = tenant_or_404(tid)
    back = f"/b/{t['id']}/units"
    try:
        def num(v, integer=False):
            v = v.strip().replace(",", "")
            return None if not v else (int(float(v)) if integer else float(v))
        b, m2, fl, pr = num(bedrooms, True), num(bua_m2), num(floor, True), num(list_price_egp, True)
    except ValueError:
        return flash(back, "Bedrooms, area, floor and price must be numbers", True)
    if status not in csvio.STATUSES or (pr is not None and pr <= 0) or not unit_code.strip():
        return flash(back, "Check unit code, status and price (must be above zero)", True)
    with db.conn(str(t["id"])) as c:
        cur = c.cursor()
        cur.execute("SELECT 1 FROM projects WHERE id=%s AND tenant_id=%s", (_uuid(project_id), t["id"]))
        if not cur.fetchone():
            return flash(back, "Choose a project first", True)
        cur.execute("INSERT INTO units(tenant_id,project_id,unit_code,type,bedrooms,bua_m2,floor,finishing,list_price_egp,status,price_as_of) "
                    "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,now()) ON CONFLICT (tenant_id,project_id,unit_code) DO UPDATE SET "
                    "type=EXCLUDED.type, bedrooms=EXCLUDED.bedrooms, bua_m2=EXCLUDED.bua_m2, floor=EXCLUDED.floor, finishing=EXCLUDED.finishing, "
                    "list_price_egp=EXCLUDED.list_price_egp, status=EXCLUDED.status, price_as_of=now()",
                    (t["id"], project_id, unit_code.strip(), type or None, b, m2, fl, finishing or None, pr, status))
    return flash(back, "Saved. Price date set to now.")


@app.post("/b/{tid}/units/{uid}/status", dependencies=[Depends(admin)])
def unit_status(tid: str, uid: str, status: str = Form(...), list_price_egp: str = Form("")):
    t = tenant_or_404(tid)
    if status not in csvio.STATUSES:
        raise HTTPException(400, "bad status")
    with db.conn(str(t["id"])) as c:
        cur = c.cursor()
        if list_price_egp.strip():
            try:
                p = int(float(list_price_egp.replace(",", "")))
            except ValueError:
                return flash(f"/b/{t['id']}/units", "Price must be a number", True)
            if p <= 0:
                return flash(f"/b/{t['id']}/units", "Price must be above zero", True)
            cur.execute("UPDATE units SET status=%s, list_price_egp=%s, price_as_of=now() WHERE id=%s AND tenant_id=%s", (status, p, _uuid(uid), t["id"]))
        else:
            cur.execute("UPDATE units SET status=%s WHERE id=%s AND tenant_id=%s", (status, _uuid(uid), t["id"]))
    return flash(f"/b/{t['id']}/units", "Updated")


@app.post("/b/{tid}/units/{uid}/delete", dependencies=[Depends(admin)])
def del_unit(tid: str, uid: str):
    t = tenant_or_404(tid)
    with db.conn(str(t["id"])) as c:
        c.cursor().execute("DELETE FROM units WHERE id=%s AND tenant_id=%s", (_uuid(uid), t["id"]))
    return flash(f"/b/{t['id']}/units", "Unit deleted")


# ---------- payment plans ----------
@app.get("/b/{tid}/plans", response_class=HTMLResponse, dependencies=[Depends(admin)])
def plans(request: Request, tid: str):
    t = tenant_or_404(tid); k = str(t["id"])
    items = rows(k, "SELECT pp.*, p.name AS project, d.name AS developer FROM payment_plans pp JOIN projects p ON p.id=pp.project_id "
                    "JOIN developers d ON d.id=p.developer_id ORDER BY d.name, p.name, pp.name")
    ps = rows(k, "SELECT p.id, p.name, d.name AS developer FROM projects p JOIN developers d ON d.id=p.developer_id ORDER BY d.name, p.name")
    return page(request, "plans.html", t=t, items=items, projects=ps, tab="plans")


@app.post("/b/{tid}/plans", dependencies=[Depends(admin)])
def add_plan(tid: str, project_id: str = Form(...), name: str = Form(...), down_payment_pct: str = Form(""), years: str = Form(""),
             installment_freq: str = Form("quarterly"), maintenance_pct: str = Form(""), valid_to: str = Form(""), notes: str = Form("")):
    t = tenant_or_404(tid)
    back = f"/b/{t['id']}/plans"
    try:
        dp = float(down_payment_pct) if down_payment_pct.strip() else None
        yr = int(years) if years.strip() else None
        mt = float(maintenance_pct) if maintenance_pct.strip() else None
        vt = csvio.date.fromisoformat(valid_to) if valid_to.strip() else None
    except ValueError:
        return flash(back, "Check the numbers and the date (YYYY-MM-DD)", True)
    if (dp is not None and not 0 <= dp <= 100) or (yr is not None and not 0 <= yr <= 20) or installment_freq not in csvio.FREQS or not name.strip():
        return flash(back, "Down payment must be 0-100, years 0-20, and a name is required", True)
    with db.conn(str(t["id"])) as c:
        cur = c.cursor()
        cur.execute("SELECT 1 FROM projects WHERE id=%s AND tenant_id=%s", (_uuid(project_id), t["id"]))
        if not cur.fetchone():
            return flash(back, "Choose a project first", True)
        cur.execute("INSERT INTO payment_plans(tenant_id,project_id,name,down_payment_pct,years,installment_freq,maintenance_pct,valid_to,notes) "
                    "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s) ON CONFLICT (tenant_id,project_id,name) DO UPDATE SET "
                    "down_payment_pct=EXCLUDED.down_payment_pct, years=EXCLUDED.years, installment_freq=EXCLUDED.installment_freq, "
                    "maintenance_pct=EXCLUDED.maintenance_pct, valid_to=EXCLUDED.valid_to, notes=EXCLUDED.notes",
                    (t["id"], project_id, name.strip(), dp, yr, installment_freq, mt, vt, notes or None))
    return flash(back, "Saved")


@app.post("/b/{tid}/plans/{pid}/delete", dependencies=[Depends(admin)])
def del_plan(tid: str, pid: str):
    t = tenant_or_404(tid)
    with db.conn(str(t["id"])) as c:
        c.cursor().execute("DELETE FROM payment_plans WHERE id=%s AND tenant_id=%s", (_uuid(pid), t["id"]))
    return flash(f"/b/{t['id']}/plans", "Plan deleted")


# ---------- CSV import ----------
@app.get("/b/{tid}/import", response_class=HTMLResponse, dependencies=[Depends(admin)])
def import_page(request: Request, tid: str):
    t = tenant_or_404(tid)
    return page(request, "import.html", t=t, formats=csvio.FORMATS, tab="import", result=None)


@app.get("/templates/{kind}.csv", dependencies=[Depends(admin)])
def csv_template(kind: str):
    if kind not in csvio.FORMATS:
        raise HTTPException(404)
    return PlainTextResponse(csvio.template(kind), media_type="text/csv",
                             headers={"Content-Disposition": f'attachment; filename="{kind}_template.csv"'})


@app.post("/b/{tid}/import/{kind}", response_class=HTMLResponse, dependencies=[Depends(admin)])
async def import_csv(request: Request, tid: str, kind: str, file: UploadFile = File(...)):
    t = tenant_or_404(tid)
    if kind not in csvio.FORMATS:
        raise HTTPException(404)
    data = await file.read()
    if len(data) > 5_000_000:
        raise HTTPException(413, "File too large (5 MB max)")
    res = csvio.load(str(t["id"]), kind, data)
    return page(request, "import.html", t=t, formats=csvio.FORMATS, tab="import", result={"kind": kind, **res})


# ---------- knowledge (RAG) ----------
@app.get("/b/{tid}/knowledge", response_class=HTMLResponse, dependencies=[Depends(admin)])
def knowledge(request: Request, tid: str):
    t = tenant_or_404(tid); k = str(t["id"])
    docs = rows(k, "SELECT d.*, p.name AS project, (SELECT count(*) FROM chunks c WHERE c.document_id=d.id) AS chunks "
                   "FROM documents d LEFT JOIN projects p ON p.id=d.project_id ORDER BY d.ingested_at DESC")
    ps = rows(k, "SELECT p.id, p.name, d.name AS developer FROM projects p JOIN developers d ON d.id=p.developer_id ORDER BY d.name, p.name")
    return page(request, "knowledge.html", t=t, docs=docs, projects=ps, tab="knowledge", hits=None, q="")


@app.post("/b/{tid}/knowledge", dependencies=[Depends(admin)])
async def add_knowledge(tid: str, title: str = Form(...), kind: str = Form("faq"), project_id: str = Form(""),
                        text: str = Form(""), file: UploadFile | None = File(None)):
    t = tenant_or_404(tid)
    back = f"/b/{t['id']}/knowledge"
    body = text
    if file and file.filename:
        try:
            body = ingest.extract_text(file.filename, await file.read())
        except ValueError as e:
            return flash(back, str(e), True)
    if kind not in ("brochure", "faq", "policy", "notes") or not body.strip():
        return flash(back, "Add some text and pick a type", True)
    try:
        res = ingest.ingest_text(str(t["id"]), title.strip(), body, kind, _uuid(project_id) if project_id else None)
    except Exception as e:
        return flash(back, f"Ingestion failed: {e}", True)
    return flash(back, "This text was already ingested" if res["duplicate"] else f"Ingested {res['chunks']} chunks")


@app.post("/b/{tid}/knowledge/{did}/delete", dependencies=[Depends(admin)])
def del_doc(tid: str, did: str):
    t = tenant_or_404(tid)
    with db.conn(str(t["id"])) as c:
        c.cursor().execute("DELETE FROM documents WHERE id=%s AND tenant_id=%s", (_uuid(did), t["id"]))
    return flash(f"/b/{t['id']}/knowledge", "Document deleted")


@app.post("/b/{tid}/knowledge/test", response_class=HTMLResponse, dependencies=[Depends(admin)])
def test_search(request: Request, tid: str, q: str = Form(...)):
    from ..rag.search import search_knowledge
    t = tenant_or_404(tid); k = str(t["id"])
    docs = rows(k, "SELECT d.*, p.name AS project, (SELECT count(*) FROM chunks c WHERE c.document_id=d.id) AS chunks "
                   "FROM documents d LEFT JOIN projects p ON p.id=d.project_id ORDER BY d.ingested_at DESC")
    ps = rows(k, "SELECT p.id, p.name, d.name AS developer FROM projects p JOIN developers d ON d.id=p.developer_id ORDER BY d.name, p.name")
    return page(request, "knowledge.html", t=t, docs=docs, projects=ps, tab="knowledge", hits=search_knowledge(k, q), q=q)


# ---------- leads ----------
@app.get("/b/{tid}/leads", response_class=HTMLResponse, dependencies=[Depends(admin)])
def leads(request: Request, tid: str, stage: str = ""):
    t = tenant_or_404(tid); k = str(t["id"])
    sql, args = "SELECT * FROM leads ", []
    if stage:
        sql += "WHERE stage=%s "; args.append(stage)
    sql += "ORDER BY score DESC, first_seen DESC LIMIT 500"
    return page(request, "leads.html", t=t, items=rows(k, sql, args), tab="leads", stage=stage)


@app.post("/b/{tid}/leads", dependencies=[Depends(admin)])
def add_lead(tid: str, phone: str = Form(...), name: str = Form(""), source: str = Form("manual"), consent_basis: str = Form(...),
             consent_evidence: str = Form("")):
    import re
    t = tenant_or_404(tid)
    back = f"/b/{t['id']}/leads"
    p = re.sub(r"[\s\-()]", "", phone)
    if not re.fullmatch(r"\+?[1-9]\d{9,14}", p):
        return flash(back, "Phone must be international format, e.g. +201001234567", True)
    p = p if p.startswith("+") else "+" + p
    if not consent_basis.strip():
        return flash(back, "Consent basis is required: no consent record, no first message", True)
    with db.conn(str(t["id"])) as c:
        cur = c.cursor()
        cur.execute("INSERT INTO leads(tenant_id, phone_e164, name, source, stage) VALUES (%s,%s,%s,%s,'new') "
                    "ON CONFLICT (tenant_id, phone_e164) DO NOTHING RETURNING id", (t["id"], p, name or None, source))
        r = cur.fetchone()
        if not r:
            return flash(back, "That phone number is already a lead", True)
        cur.execute("INSERT INTO consents(tenant_id, lead_id, channel, basis, evidence_ref) VALUES (%s,%s,'whatsapp',%s,%s)",
                    (t["id"], r["id"], consent_basis.strip(), consent_evidence or None))
    return flash(back, "Lead added with consent record")


@app.get("/b/{tid}/leads/{lid}", response_class=HTMLResponse, dependencies=[Depends(admin)])
def lead_detail(request: Request, tid: str, lid: str):
    t = tenant_or_404(tid); k = str(t["id"]); lid = _uuid(lid)
    lead = rows(k, "SELECT * FROM leads WHERE id=%s", (lid,))
    if not lead:
        raise HTTPException(404)
    return page(request, "lead.html", t=t, lead=lead[0], tab="leads",
                msgs=rows(k, "SELECT * FROM messages WHERE lead_id=%s ORDER BY created_at", (lid,)),
                handoffs=rows(k, "SELECT * FROM handoffs WHERE lead_id=%s ORDER BY created_at DESC", (lid,)),
                consents=rows(k, "SELECT * FROM consents WHERE lead_id=%s ORDER BY given_at", (lid,)))


@app.post("/b/{tid}/leads/{lid}/owner", dependencies=[Depends(admin)])
def lead_owner(tid: str, lid: str, human_owned: str = Form(...)):
    t = tenant_or_404(tid)
    h = human_owned == "1"
    with db.conn(str(t["id"])) as c:
        cur = c.cursor()
        cur.execute("UPDATE leads SET human_owned=%s, stage=CASE WHEN %s THEN 'handed_off' WHEN stage='handed_off' THEN 'engaged' ELSE stage END "
                    "WHERE id=%s AND tenant_id=%s", (h, h, _uuid(lid), t["id"]))
        if h:
            cur.execute("UPDATE handoffs SET accepted_at=COALESCE(accepted_at, now()) WHERE lead_id=%s", (_uuid(lid),))
    return flash(f"/b/{t['id']}/leads/{lid}", "Consultant has the lead. The agent is silent." if h else "Handed back to the agent")


@app.get("/b/{tid}/leads.csv", dependencies=[Depends(admin)])
def leads_csv(tid: str):
    import csv
    import io
    t = tenant_or_404(tid)
    out = io.StringIO()
    w = csv.writer(out)
    cols = ["name", "phone_e164", "source", "stage", "score", "budget_egp_min", "budget_egp_max", "payment_mode", "unit_type", "purpose", "timeline", "human_owned"]
    w.writerow(cols)
    for r in rows(str(t["id"]), "SELECT * FROM leads ORDER BY score DESC"):
        w.writerow([("'" + str(r[c]) if isinstance(r[c], str) and r[c][:1] in "=+-@" else r[c]) for c in cols])
    return PlainTextResponse(out.getvalue(), media_type="text/csv", headers={"Content-Disposition": 'attachment; filename="leads.csv"'})


# ---------- agent API (used by n8n) ----------
class Inbound(BaseModel):
    phone_number_id: str
    from_phone: str
    text: str
    message_id: str | None = None
    name: str | None = None


@app.post("/api/inbound", dependencies=[Depends(api_key)])
def api_inbound(body: Inbound):
    tenant = runner.tenant_by_phone_number_id(body.phone_number_id)
    if not tenant:
        raise HTTPException(404, "No brokerage has this WhatsApp phone number ID")
    phone = body.from_phone if body.from_phone.startswith("+") else "+" + body.from_phone
    res = runner.handle_inbound(tenant, phone, body.text, body.message_id, body.name)
    return {"reply": res["reply"], "status": res["status"], "lead_id": res["lead_id"], "to": phone.lstrip("+"),
            "phone_number_id": body.phone_number_id}


@app.get("/api/outbound/first-touch", dependencies=[Depends(api_key)])
def api_first_touch(limit: int = 20):
    """Leads in stage 'new' that have an active WhatsApp consent record. n8n sends the approved template to them."""
    with db.conn(bypass=True) as c:
        cur = c.cursor()
        cur.execute("SELECT l.id, l.name, l.phone_e164, t.name AS brokerage, t.agent_name, t.wa_phone_number_id "
                    "FROM leads l JOIN tenants t ON t.id=l.tenant_id "
                    "WHERE l.stage='new' AND t.wa_phone_number_id IS NOT NULL AND EXISTS "
                    "(SELECT 1 FROM consents c WHERE c.lead_id=l.id AND c.channel='whatsapp' AND c.withdrawn_at IS NULL) "
                    "ORDER BY l.first_seen LIMIT %s", (min(limit, 100),))
        return {"leads": [{**r, "id": str(r["id"]), "to": r["phone_e164"].lstrip("+")} for r in cur.fetchall()]}


@app.get("/api/outbound/followups", dependencies=[Depends(api_key)])
def api_followups(limit: int = 20):
    """Engaged leads quiet for 24h+ with fewer than 2 follow-ups. Outside the 24h window these must go as templates."""
    with db.conn(bypass=True) as c:
        cur = c.cursor()
        cur.execute("SELECT l.id, l.name, l.phone_e164, l.followups_sent, t.name AS brokerage, t.wa_phone_number_id "
                    "FROM leads l JOIN tenants t ON t.id=l.tenant_id "
                    "WHERE l.stage IN ('contacted','engaged','qualified') AND NOT l.human_owned AND l.followups_sent < 2 "
                    "AND t.wa_phone_number_id IS NOT NULL "
                    "AND greatest(coalesce(l.last_outbound_at, l.first_seen), coalesce(l.last_inbound_at, l.first_seen)) < now() - interval '24 hours' "
                    "AND EXISTS (SELECT 1 FROM consents c WHERE c.lead_id=l.id AND c.channel='whatsapp' AND c.withdrawn_at IS NULL) "
                    "ORDER BY l.first_seen LIMIT %s", (min(limit, 100),))
        return {"leads": [{**r, "id": str(r["id"]), "to": r["phone_e164"].lstrip("+")} for r in cur.fetchall()]}


class Sent(BaseModel):
    kind: str  # first_touch | followup
    template_name: str | None = None
    wa_message_id: str | None = None


@app.post("/api/outbound/{lead_id}/sent", dependencies=[Depends(api_key)])
def api_sent(lead_id: str, body: Sent):
    if body.kind not in ("first_touch", "followup"):
        raise HTTPException(400, "kind must be first_touch or followup")
    lid = _uuid(lead_id)
    with db.conn(bypass=True) as c:
        cur = c.cursor()
        cur.execute("SELECT tenant_id FROM leads WHERE id=%s", (lid,))
        r = cur.fetchone()
        if not r:
            raise HTTPException(404)
        cur.execute("INSERT INTO messages(tenant_id, lead_id, direction, wa_message_id, body, template_name) VALUES (%s,%s,'out',%s,%s,%s)",
                    (r["tenant_id"], lid, body.wa_message_id, f"[template:{body.template_name or ''}]", body.template_name))
        if body.kind == "first_touch":
            cur.execute("UPDATE leads SET stage='contacted', last_outbound_at=now() WHERE id=%s AND stage='new'", (lid,))
        else:
            cur.execute("UPDATE leads SET followups_sent=followups_sent+1, last_outbound_at=now(), "
                        "stage=CASE WHEN followups_sent+1>=2 THEN 'dormant' ELSE stage END WHERE id=%s", (lid,))
    return {"ok": True}


@app.get("/api/handoffs/pending", dependencies=[Depends(api_key)])
def api_handoffs_pending():
    """Handoffs the consultant has not been pinged about yet."""
    with db.conn(bypass=True) as c:
        cur = c.cursor()
        cur.execute("SELECT h.id, h.reason, h.summary, l.name, l.phone_e164, t.name AS brokerage, t.handoff_phone, t.wa_phone_number_id "
                    "FROM handoffs h JOIN leads l ON l.id=h.lead_id JOIN tenants t ON t.id=h.tenant_id "
                    "WHERE h.notified_at IS NULL AND t.handoff_phone IS NOT NULL AND t.wa_phone_number_id IS NOT NULL ORDER BY h.created_at LIMIT 20")
        return {"handoffs": [{**r, "id": str(r["id"]), "to": r["handoff_phone"].lstrip("+")} for r in cur.fetchall()]}


@app.post("/api/handoffs/{hid}/notified", dependencies=[Depends(api_key)])
def api_handoff_notified(hid: str):
    with db.conn(bypass=True) as c:
        c.cursor().execute("UPDATE handoffs SET notified_at=now() WHERE id=%s", (_uuid(hid),))
    return {"ok": True}
