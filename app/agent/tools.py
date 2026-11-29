"""Tools the model can call. The tenant and lead are fixed by the server, never chosen by the model."""
from datetime import datetime, timedelta, timezone

from .. import db
from ..rag.search import search_knowledge as _search_knowledge

STALE_AFTER = timedelta(hours=48)

TOOL_SPECS = [
    {"type": "function", "function": {
        "name": "search_inventory",
        "description": "Search available units for this brokerage. Returns at most 5, cheapest first. Always quote price_as_of.",
        "parameters": {"type": "object", "properties": {
            "area": {"type": "string"}, "developer": {"type": "string"}, "project": {"type": "string"},
            "type": {"type": "string", "description": "apartment, villa, townhouse, duplex, studio, office..."},
            "bedrooms": {"type": "integer"}, "min_price_egp": {"type": "integer"}, "max_price_egp": {"type": "integer"}}}}},
    {"type": "function", "function": {
        "name": "get_payment_plans", "description": "Payment plans of one project (use project_id from search_inventory).",
        "parameters": {"type": "object", "properties": {"project_id": {"type": "string"}}, "required": ["project_id"]}}},
    {"type": "function", "function": {
        "name": "search_knowledge", "description": "Descriptive facts: amenities, location, FAQs, policies. Never use it for prices.",
        "parameters": {"type": "object", "properties": {"query": {"type": "string"}, "project_id": {"type": "string"}}, "required": ["query"]}}},
    {"type": "function", "function": {
        "name": "upsert_lead", "description": "Save facts learned about the lead.",
        "parameters": {"type": "object", "properties": {
            "name": {"type": "string"}, "budget_egp_min": {"type": "integer"}, "budget_egp_max": {"type": "integer"},
            "payment_mode": {"type": "string", "enum": ["cash", "installments"]}, "down_payment_egp": {"type": "integer"},
            "areas": {"type": "array", "items": {"type": "string"}}, "unit_type": {"type": "string"},
            "purpose": {"type": "string", "enum": ["live", "invest"]}, "timeline": {"type": "string"}, "notes": {"type": "string"}}}}},
    {"type": "function", "function": {
        "name": "book_visit", "description": "Record a visit slot the lead agreed to, then hand off.",
        "parameters": {"type": "object", "properties": {"slot": {"type": "string"}}, "required": ["slot"]}}},
    {"type": "function", "function": {
        "name": "handoff", "description": "Pass the lead to a human consultant. The agent stops replying afterwards.",
        "parameters": {"type": "object", "properties": {"reason": {"type": "string"}, "summary": {"type": "string",
                       "description": "Three lines: who, what they want with budget and timeline, what was promised."}},
                       "required": ["reason", "summary"]}}},
    {"type": "function", "function": {
        "name": "opt_out", "description": "The lead asked to stop. Permanently stop messaging.",
        "parameters": {"type": "object", "properties": {}}}},
]


def score_lead(lead: dict, has_matching_unit: bool = False) -> int:
    s = 0
    if has_matching_unit:
        s += 30
    if lead.get("down_payment_egp") or lead.get("payment_mode") == "cash":
        s += 15
    tl = (lead.get("timeline") or "").lower()
    if any(w in tl for w in ("now", "month", "immediate", "week", "فورا", "شهر", "اسبوع")) and not any(w in tl for w in ("year", "سنة")):
        s += 15
    if lead.get("purpose"):
        s += 10
    return min(s, 100)


class Toolbox:
    def __init__(self, tenant_id: str, lead_id: str):
        self.tenant_id, self.lead_id = tenant_id, lead_id
        self.opted_out = False
        self.handed_off = False

    def run(self, name: str, args: dict) -> dict:
        fn = getattr(self, f"t_{name}", None)
        if not fn:
            return {"error": f"unknown tool {name}"}
        try:
            return fn(**args)
        except TypeError as e:
            return {"error": f"bad arguments: {e}"}

    # ---- facts ----
    def t_search_inventory(self, area=None, developer=None, project=None, type=None, bedrooms=None,
                           min_price_egp=None, max_price_egp=None) -> dict:
        sql = ("SELECT u.unit_code, u.type, u.bedrooms, u.bua_m2, u.floor, u.finishing, u.list_price_egp, u.price_as_of, "
               "p.id AS project_id, p.name AS project, p.area, p.delivery_date, d.name AS developer "
               "FROM units u JOIN projects p ON p.id=u.project_id JOIN developers d ON d.id=p.developer_id "
               "WHERE u.tenant_id=%s AND u.status='available' AND u.list_price_egp IS NOT NULL")
        a: list = [self.tenant_id]
        for col, val, op in (("p.area", area, "ILIKE"), ("d.name", developer, "ILIKE"), ("p.name", project, "ILIKE"), ("u.type", type, "ILIKE")):
            if val:
                sql += f" AND {col} {op} %s"
                a.append(f"%{val}%")
        if bedrooms is not None:
            sql += " AND u.bedrooms=%s"; a.append(bedrooms)
        if min_price_egp is not None:
            sql += " AND u.list_price_egp>=%s"; a.append(min_price_egp)
        if max_price_egp is not None:
            sql += " AND u.list_price_egp<=%s"; a.append(max_price_egp)
        sql += " ORDER BY u.list_price_egp ASC LIMIT 5"
        now = datetime.now(timezone.utc)
        with db.conn(self.tenant_id) as c:
            cur = c.cursor()
            cur.execute(sql, a)
            rows = cur.fetchall()
        out = []
        for r in rows:
            out.append({"project_id": str(r["project_id"]), "developer": r["developer"], "project": r["project"], "area": r["area"],
                        "unit_code": r["unit_code"], "type": r["type"], "bedrooms": r["bedrooms"],
                        "bua_m2": float(r["bua_m2"]) if r["bua_m2"] is not None else None, "floor": r["floor"],
                        "finishing": r["finishing"], "price_egp": int(r["list_price_egp"]),
                        "price_as_of": r["price_as_of"].date().isoformat(),
                        "stale": (now - r["price_as_of"]) > STALE_AFTER,
                        "delivery_date": r["delivery_date"].isoformat() if r["delivery_date"] else None})
        return {"units": out, "count": len(out)}

    def t_get_payment_plans(self, project_id: str) -> dict:
        with db.conn(self.tenant_id) as c:
            cur = c.cursor()
            cur.execute("SELECT name, down_payment_pct, years, installment_freq, maintenance_pct, valid_from, valid_to, notes "
                        "FROM payment_plans WHERE tenant_id=%s AND project_id=%s "
                        "AND (valid_to IS NULL OR valid_to >= current_date) ORDER BY down_payment_pct", (self.tenant_id, project_id))
            rows = cur.fetchall()
        plans = [{"name": r["name"], "down_payment_pct": float(r["down_payment_pct"]) if r["down_payment_pct"] is not None else None,
                  "years": r["years"], "installment_freq": r["installment_freq"],
                  "maintenance_pct": float(r["maintenance_pct"]) if r["maintenance_pct"] is not None else None,
                  "valid_to": r["valid_to"].isoformat() if r["valid_to"] else None, "notes": r["notes"]} for r in rows]
        return {"plans": plans, "count": len(plans)}

    def t_search_knowledge(self, query: str, project_id: str | None = None) -> dict:
        return {"chunks": _search_knowledge(self.tenant_id, query, project_id, 4)}

    # ---- lead actions ----
    def t_upsert_lead(self, **fields) -> dict:
        allowed = {"name", "budget_egp_min", "budget_egp_max", "payment_mode", "down_payment_egp", "areas", "unit_type",
                   "purpose", "timeline", "notes"}
        f = {k: v for k, v in fields.items() if k in allowed and v is not None}
        if not f:
            return {"saved": False}
        sets = ", ".join(f"{k}=%s" for k in f)
        with db.conn(self.tenant_id) as c:
            cur = c.cursor()
            cur.execute(f"UPDATE leads SET {sets} WHERE id=%s AND tenant_id=%s RETURNING *",
                        [*f.values(), self.lead_id, self.tenant_id])
            lead = cur.fetchone()
            matches = False
            if lead and lead["budget_egp_max"]:
                cur.execute("SELECT 1 FROM units WHERE tenant_id=%s AND status='available' AND list_price_egp<=%s LIMIT 1",
                            (self.tenant_id, lead["budget_egp_max"]))
                matches = cur.fetchone() is not None
            sc = score_lead(lead or {}, matches)
            stage = "qualified" if sc >= 60 and lead["stage"] in ("new", "contacted", "engaged") else None
            cur.execute("UPDATE leads SET score=%s, stage=COALESCE(%s, CASE WHEN stage IN ('new','contacted') THEN 'engaged' ELSE stage END) "
                        "WHERE id=%s", (sc, stage, self.lead_id))
        return {"saved": True, "score": sc}

    def t_book_visit(self, slot: str) -> dict:
        with db.conn(self.tenant_id) as c:
            cur = c.cursor()
            cur.execute("INSERT INTO visits(tenant_id, lead_id, slot) VALUES (%s,%s,%s)", (self.tenant_id, self.lead_id, slot))
            cur.execute("UPDATE leads SET stage='visit_booked' WHERE id=%s", (self.lead_id,))
        return {"booked": True, "slot": slot, "next": "call handoff now"}

    def t_handoff(self, reason: str, summary: str) -> dict:
        with db.conn(self.tenant_id) as c:
            cur = c.cursor()
            cur.execute("INSERT INTO handoffs(tenant_id, lead_id, reason, summary) VALUES (%s,%s,%s,%s)",
                        (self.tenant_id, self.lead_id, reason, summary))
            cur.execute("UPDATE leads SET human_owned=true, stage='handed_off' WHERE id=%s", (self.lead_id,))
            cur.execute("INSERT INTO events(tenant_id, lead_id, type, payload) VALUES (%s,%s,'handoff',%s::jsonb)",
                        (self.tenant_id, self.lead_id, __import__("json").dumps({"reason": reason, "summary": summary})))
        self.handed_off = True
        return {"handed_off": True}

    def t_opt_out(self) -> dict:
        opt_out(self.tenant_id, self.lead_id)
        self.opted_out = True
        return {"opted_out": True}


def opt_out(tenant_id: str, lead_id: str) -> None:
    with db.conn(tenant_id) as c:
        cur = c.cursor()
        cur.execute("UPDATE leads SET stage='opted_out' WHERE id=%s", (lead_id,))
        cur.execute("UPDATE consents SET withdrawn_at=now() WHERE lead_id=%s AND withdrawn_at IS NULL", (lead_id,))
        cur.execute("INSERT INTO events(tenant_id, lead_id, type) VALUES (%s,%s,'opt_out')", (tenant_id, lead_id))
