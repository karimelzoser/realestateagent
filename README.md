# ASK real estate sales agent

A WhatsApp-first sales agent for Egyptian real estate brokerages. Each brokerage has its own data: developers, projects, units, price lists, payment plans, brochures and FAQs. The agent qualifies leads in Egyptian Arabic, quotes only prices it reads from the database, books visits, and hands the lead to a human consultant.

Design reference: the build blueprint, https://files.instinct.com/4vn1xp1hzz3c-sales-agent-blueprint-for-ask (private link, owner only).

## What is in the box

| Part | Where | State |
| --- | --- | --- |
| Postgres + pgvector schema, per-brokerage row-level security | `db/migrations/` | Tested |
| Admin web app: brokerages, developers, projects, units, payment plans, CSV import, knowledge base, leads, conversations | `app/web/` | Tested with a test client, not in a real browser |
| CSV import (all-or-nothing, with line-numbered errors) | `app/csvio.py` | Tested |
| RAG: chunk, embed, store, search, per brokerage | `app/rag/` | Tested with a stand-in embedder |
| Agent: system prompt, 7 tools, OpenAI tool-calling loop | `prompts/`, `app/agent/` | Tested with a scripted fake model |
| Agent API for n8n | `app/web/main.py` (`/api/*`) | Tested |
| n8n workflows (inbound reply, first touch, follow-ups, handoff alerts) | `n8n/` | JSON structure checked only. Never imported into n8n. |
| docker-compose (db, app, n8n) | `docker-compose.yml` | Not run (no Docker where this was built) |

**Not tested anywhere:** real OpenAI calls, real WhatsApp messages, Meta webhook, voice calls (not built, see below), `docker compose up`, n8n import. Expect small fixes on first run.

## Quick start

```bash
cp .env.example .env        # fill in passwords, AGENT_API_KEY, OPENAI_API_KEY
docker compose up -d --build
open http://localhost:8000  # log in with ADMIN_USER / ADMIN_PASSWORD
```

Then in the admin app:
1. Add a brokerage (name, agent name, Meta WhatsApp phone number ID, consultant's WhatsApp number).
2. Add developers, then projects, then units and payment plans. Or use **CSV import** (download the templates there). Import order: developers, projects, units, payment plans.
3. Paste brochures and FAQs under **Knowledge**. Use **Test retrieval** to check what the agent would find.
4. Add leads under **Leads** with a consent basis. No consent record, no first message.

Optional demo data: `docker compose exec app python scripts/seed_demo.py` (fake brokerage, fake prices).

### n8n
1. Open http://localhost:5678, import `n8n/1-inbound-whatsapp.json` and `n8n/2-outbound-and-handoff.json`.
2. In Meta for Developers, set the webhook callback to `<your public n8n URL>/webhook/ask-whatsapp` with the verify token from `.env`, and subscribe to `messages`. Meta needs a public HTTPS URL, so put n8n behind a reverse proxy first.
3. Submit the templates in `docs/whatsapp-templates.md` to Meta and wait for approval.
4. Activate the workflows. They ship inactive.

Message path: lead writes, Meta calls n8n, n8n calls `POST /api/inbound`, the app saves the message, runs the model with tools, and returns the reply, n8n sends it through the Cloud API.

## How the agent stays honest
- **Prices come from SQL only.** The `search_inventory` tool returns each price with `price_as_of` and a `stale` flag (older than 48 hours). The prompt forbids quoting stale prices without saying a consultant will confirm.
- **Only available units are returned.** Sold and reserved units never reach the model.
- **The server picks the brokerage**, from the WhatsApp phone number ID. The model cannot choose or switch tenants. Every query also filters by tenant, and Postgres row-level security backs that up.
- **Stop words are handled in code**, before the model runs. After "stop" the lead is opted out and the agent stays silent.
- **After a handoff the agent is silent** until a consultant hands the lead back in the admin app.
- Duplicate Meta webhooks (same message ID) are ignored.

## Security notes
- The admin app uses HTTP Basic auth with one shared password and refuses to serve until `ADMIN_PASSWORD` is set. Run it behind HTTPS. Cross-site form posts are blocked.
- The agent API needs the `X-API-Key` header (`AGENT_API_KEY`).
- Row-level security only applies to non-superuser database roles. The compose file creates `ask_app` for the running app and keeps the owner role for migrations. Do not point `DATABASE_URL` at a superuser. The admin console sets a bypass flag on purpose, so RLS is a safety net for bugs, not a wall against code that sets that flag.
- **The n8n inbound webhook does not verify Meta's `X-Hub-Signature-256`.** Anyone who finds the URL could post fake messages. Before real traffic, add signature checking (n8n Code node with `NODE_FUNCTION_ALLOW_BUILTIN=crypto` and the raw body) or restrict the path at your proxy to Meta's IP ranges.
- Only text, button and list replies are handled. Voice notes and images get no reply.

## Voice calls: not built
The blueprint explains why: Egyptian telephony and routing rules are the risky part. This repo has no call code. The `calls` table from the blueprint is intentionally not created. Do phase 3 only after a lawyer and the carrier confirm the line setup.

## Compliance you still have to do
Not legal advice, and none of it is handled by code alone: Egyptian PDPL licence and cross-border transfer review (lead data goes to OpenAI), consent evidence for each lead, Meta business verification, and a native Egyptian Arabic review of the prompt and templates.

## Cost
Rough numbers are in the blueprint. Meta's marketing template fee is the biggest line, not the model. Set a monthly spend limit on the OpenAI key.

## Develop and test
```bash
python -m venv .venv && . .venv/bin/activate
pip install -r requirements-dev.txt
ruff check .
pytest            # starts a throwaway Postgres 16 + pgvector via the pgserver package
```
Tests cover migrations, row-level security (as a non-superuser), CSV import, ingestion and tenant-isolated search, the agent loop with a scripted model (tools, handoff, opt-out, duplicates, no API key), the admin pages and the API.

Without `OPENAI_API_KEY` the app still runs, uses a hash-based stand-in embedder for knowledge search (fine for demos, poor quality), and the agent returns no reply (`status: no_model`).

## Known limits
- Knowledge ingestion takes pasted text or .txt/.md. PDF and Excel parsing are not included; use the CSV import for price sheets.
- No diff-and-approve step for price sheets yet (the blueprint recommends one). Imports apply immediately.
- Lead scoring weights are a starting guess.
- One shared admin login, no per-brokerage users.
- One Meta token (`WHATSAPP_TOKEN`) for all brokerages. Fine for a Meta system user that owns all numbers, not for brokerages that each own their own Meta account.
