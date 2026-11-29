"""Orchestrator: one inbound WhatsApp message in, one reply out."""
import json
import re
from pathlib import Path

from .. import config, db
from .tools import TOOL_SPECS, Toolbox, opt_out

PROMPT = (Path(__file__).resolve().parent.parent.parent / "prompts" / "system_prompt.md").read_text(encoding="utf-8")
STOP_RE = re.compile(r"(^|\s)(stop|unsubscribe|ايقاف|إيقاف|وقف|لا شكرا|لا شكراً|مش عايز|متبعتش)(\s|$|[.!؟?])", re.I)
OPT_OUT_REPLY = "تمام، هوقف الرسايل فوراً ومش هبعتلك تاني. شكراً لوقتك."
FALLBACK_REPLY = "ثواني وهرجعلك، هراجع المعلومة مع المستشار."
MAX_STEPS = 6


def build_prompt(tenant: dict) -> str:
    return (PROMPT.replace("{agent_name}", tenant["agent_name"])
            .replace("{brokerage_name}", tenant["name"])
            .replace("{handoff_value_egp}", f"{int(tenant['handoff_value_egp']):,}"))


def get_client():
    from openai import OpenAI
    return OpenAI(api_key=config.OPENAI_API_KEY)


def tenant_by_phone_number_id(phone_number_id: str) -> dict | None:
    with db.conn(bypass=True) as c:
        cur = c.cursor()
        cur.execute("SELECT * FROM tenants WHERE wa_phone_number_id=%s", (phone_number_id,))
        return cur.fetchone()


def handle_inbound(tenant: dict, phone: str, text: str, wa_message_id: str | None = None,
                   name: str | None = None, client=None) -> dict:
    """Returns {reply, status, lead_id}. status: replied | silent_human | silent_opted_out | duplicate | no_model."""
    tid = str(tenant["id"])
    with db.conn(tid) as c:
        cur = c.cursor()
        if wa_message_id:
            cur.execute("SELECT 1 FROM messages WHERE tenant_id=%s AND wa_message_id=%s", (tid, wa_message_id))
            if cur.fetchone():
                return {"reply": None, "status": "duplicate", "lead_id": None}
        cur.execute("INSERT INTO leads(tenant_id, phone_e164, name, source, last_inbound_at, stage) "
                    "VALUES (%s,%s,%s,'whatsapp_inbound', now(), 'engaged') "
                    "ON CONFLICT (tenant_id, phone_e164) DO UPDATE SET last_inbound_at=now(), "
                    "name=COALESCE(leads.name, EXCLUDED.name), "
                    "stage=CASE WHEN leads.stage IN ('new','contacted','dormant') THEN 'engaged' ELSE leads.stage END "
                    "RETURNING *, (xmax = 0) AS created", (tid, phone, name))
        lead = cur.fetchone()
        lead_id = str(lead["id"])
        if lead["created"]:
            cur.execute("INSERT INTO consents(tenant_id, lead_id, channel, basis, evidence_ref) VALUES (%s,%s,'whatsapp','lead_wrote_first',%s)",
                        (tid, lead["id"], wa_message_id))
        cur.execute("INSERT INTO messages(tenant_id, lead_id, direction, wa_message_id, body) VALUES (%s,%s,'in',%s,%s)",
                    (tid, lead["id"], wa_message_id, text))
        stage, human = lead["stage"], lead["human_owned"]

    if stage == "opted_out":
        return {"reply": None, "status": "silent_opted_out", "lead_id": lead_id}
    if STOP_RE.search(text):
        opt_out(tid, lead_id)
        _store_out(tid, lead_id, OPT_OUT_REPLY)
        return {"reply": OPT_OUT_REPLY, "status": "replied", "lead_id": lead_id, "opted_out": True}
    if human:
        return {"reply": None, "status": "silent_human", "lead_id": lead_id}
    if client is None and not config.OPENAI_API_KEY:
        return {"reply": None, "status": "no_model", "lead_id": lead_id}
    client = client or get_client()

    with db.conn(tid) as c:
        cur = c.cursor()
        cur.execute("SELECT direction, body FROM messages WHERE lead_id=%s ORDER BY created_at DESC LIMIT 20", (lead["id"],))
        history = list(reversed(cur.fetchall()))
        cur.execute("SELECT name, stage, budget_egp_min, budget_egp_max, payment_mode, down_payment_egp, areas, unit_type, purpose, timeline "
                    "FROM leads WHERE id=%s", (lead["id"],))
        known = cur.fetchone()
    msgs = [{"role": "system", "content": build_prompt(tenant) + "\n\nKNOWN ABOUT THIS LEAD (from our database):\n" +
             json.dumps(known, default=str, ensure_ascii=False)}]
    for h in history:
        msgs.append({"role": "user" if h["direction"] == "in" else "assistant", "content": h["body"]})

    box = Toolbox(tid, lead_id)
    reply, calls_log = None, []
    for _ in range(MAX_STEPS):
        r = client.chat.completions.create(model=config.OPENAI_CHAT_MODEL, messages=msgs, tools=TOOL_SPECS, temperature=0.4)
        m = r.choices[0].message
        if not m.tool_calls:
            reply = (m.content or "").strip()
            break
        msgs.append({"role": "assistant", "content": m.content, "tool_calls": [
            {"id": t.id, "type": "function", "function": {"name": t.function.name, "arguments": t.function.arguments}} for t in m.tool_calls]})
        for t in m.tool_calls:
            try:
                args = json.loads(t.function.arguments or "{}")
            except json.JSONDecodeError:
                args = {}
            res = box.run(t.function.name, args)
            calls_log.append({"tool": t.function.name, "args": args})
            msgs.append({"role": "tool", "tool_call_id": t.id, "content": json.dumps(res, ensure_ascii=False, default=str)})
    if not reply:
        reply = FALLBACK_REPLY
        with db.conn(tid) as c:
            c.cursor().execute("INSERT INTO events(tenant_id, lead_id, type) VALUES (%s,%s,'agent_no_reply')", (tid, lead["id"]))
    _store_out(tid, lead_id, reply, calls_log)
    return {"reply": reply, "status": "replied", "lead_id": lead_id, "handed_off": box.handed_off, "opted_out": box.opted_out}


def _store_out(tid: str, lead_id: str, body: str, calls: list | None = None) -> None:
    with db.conn(tid) as c:
        c.cursor().execute("INSERT INTO messages(tenant_id, lead_id, direction, body, tool_calls) VALUES (%s,%s,'out',%s,%s::jsonb)",
                           (tid, lead_id, body, json.dumps(calls) if calls else None))
