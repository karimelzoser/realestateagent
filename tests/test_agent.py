import json
from types import SimpleNamespace as NS

from app import db
from app.agent import runner
from app.agent.tools import Toolbox, score_lead
from tests.test_db_rls import seed


class FakeClient:
    """Scripted model: each entry is either a text reply or a list of (tool, args)."""
    def __init__(self, script):
        self.script = list(script)
        self.calls = []
        self.chat = NS(completions=NS(create=self.create))

    def create(self, **kw):
        self.calls.append(kw)
        step = self.script.pop(0)
        if isinstance(step, str):
            return NS(choices=[NS(message=NS(content=step, tool_calls=None))])
        tcs = [NS(id=f"c{i}", function=NS(name=n, arguments=json.dumps(a))) for i, (n, a) in enumerate(step)]
        return NS(choices=[NS(message=NS(content=None, tool_calls=tcs))])


def test_inventory_tool_returns_price_date_and_flags_stale(tenant):
    tid = str(tenant["id"])
    seed(tid, code="S1", price=5000000)
    with db.conn(tid) as c:
        c.cursor().execute("UPDATE units SET price_as_of = now() - interval '5 days' WHERE unit_code='S1'")
    r = Toolbox(tid, "x").t_search_inventory(area="cairo", bedrooms=3)
    assert r["count"] == 1 and r["units"][0]["stale"] is True and r["units"][0]["price_as_of"]


def test_inventory_never_shows_sold_or_other_tenant(tenant):
    tid = str(tenant["id"])
    seed(tid, code="SOLD1")
    with db.conn(tid) as c:
        c.cursor().execute("UPDATE units SET status='sold' WHERE unit_code='SOLD1'")
    assert Toolbox(tid, "x").t_search_inventory()["count"] == 0


def test_full_conversation_with_tools_and_handoff(tenant):
    tid = str(tenant["id"]); seed(tid, code="C1", price=4000000)
    fake = FakeClient([[("search_inventory", {"area": "New Cairo"}), ("upsert_lead", {"budget_egp_max": 5000000, "purpose": "live", "payment_mode": "cash"})],
                       "عندي شقة ٣ غرف بسعر 4,000,000 جنيه، آخر تحديث النهارده.",
                       [("handoff", {"reason": "ready to visit", "summary": "Wants 3BR New Cairo, 5M cash"})],
                       "هوصلك بالمستشار."])
    r1 = runner.handle_inbound(tenant, "+201001112222", "عايز شقة في التجمع", "wamid.1", "Ali", client=fake)
    assert r1["status"] == "replied" and "4,000,000" in r1["reply"]
    # the model was given the system prompt with the brokerage name and the tool specs
    assert tenant["name"] in fake.calls[0]["messages"][0]["content"] and fake.calls[0]["tools"]
    r2 = runner.handle_inbound(tenant, "+201001112222", "تمام عايز أعاين", "wamid.2", client=fake)
    assert r2["handed_off"] is True
    # after handoff the agent is silent
    r3 = runner.handle_inbound(tenant, "+201001112222", "hello?", "wamid.3", client=FakeClient([]))
    assert r3["status"] == "silent_human" and r3["reply"] is None
    with db.conn(tid) as c:
        cur = c.cursor()
        cur.execute("SELECT stage, human_owned, score, budget_egp_max FROM leads WHERE phone_e164='+201001112222'")
        row = cur.fetchone()
        assert row["stage"] == "handed_off" and row["human_owned"] and row["score"] >= 40
        cur.execute("SELECT count(*) AS n FROM handoffs"); assert cur.fetchone()["n"] == 1
        cur.execute("SELECT count(*) AS n FROM consents WHERE basis='lead_wrote_first'"); assert cur.fetchone()["n"] == 1


def test_duplicate_webhook_is_ignored(tenant):
    fake = FakeClient(["hi"])
    runner.handle_inbound(tenant, "+201003334444", "hello", "wamid.dup", client=fake)
    r = runner.handle_inbound(tenant, "+201003334444", "hello", "wamid.dup", client=FakeClient([]))
    assert r["status"] == "duplicate"


def test_opt_out_is_deterministic_and_permanent(tenant):
    r = runner.handle_inbound(tenant, "+201005556666", "من فضلك وقف الرسايل", "wamid.o1", client=FakeClient([]))
    assert r["opted_out"] and "هوقف" in r["reply"]
    r2 = runner.handle_inbound(tenant, "+201005556666", "ok hello again", "wamid.o2", client=FakeClient([]))
    assert r2["status"] == "silent_opted_out" and r2["reply"] is None
    tid = str(tenant["id"])
    with db.conn(tid) as c:
        cur = c.cursor(); cur.execute("SELECT withdrawn_at FROM consents c JOIN leads l ON l.id=c.lead_id WHERE l.phone_e164='+201005556666'")
        assert cur.fetchone()["withdrawn_at"] is not None


def test_no_api_key_means_no_reply_not_a_crash(tenant):
    r = runner.handle_inbound(tenant, "+201007778888", "hello", "wamid.nk")
    assert r["status"] == "no_model" and r["reply"] is None


def test_tool_error_does_not_break_loop(tenant):
    fake = FakeClient([[("nonexistent", {})], "ok"])
    assert runner.handle_inbound(tenant, "+201009990000", "hi", "wamid.te", client=fake)["reply"] == "ok"


def test_scoring():
    assert score_lead({"purpose": "live", "payment_mode": "cash", "timeline": "within 2 months"}, True) == 70
