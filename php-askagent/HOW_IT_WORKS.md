# How the assistant works, start to finish

## One message, step by step
1. The lead writes on WhatsApp. Meta calls `webhook.php`. The app checks the signature, answers Meta in a blink, then keeps working.
2. The app finds or creates the lead and the chat. It saves the message. Voice notes are turned into text, images are described.
3. Safety checks: lead asked to stop? Daily message cap? Chat taken over by a human? If yes, the assistant stays quiet.
4. It marks the message read, adds a small reaction, shows "typing".
5. It waits about 4 seconds. If the lead sends 2 or 3 short messages in a row, it answers once, to the last one.
6. It builds the assistant's instructions: persona, Egyptian dialect, human texting rules, today's date, what it already knows about this lead (saved facts and a short memory summary), and the last 18 messages.
7. The model answers. If it needs facts it calls tools. It never invents prices:
   - search units and prices (your catalog, with the date)
   - payment plans
   - knowledge search (your documents, prices removed)
   - save what the lead said, move the pipeline stage
   - send location or brochure link
   - record a viewing request
   - hand over to a human, or stop messaging if the lead asks
8. The server checks every tool call against your switches (AI control, "What it may do"). Off means the tool does not exist for the model. Ask first means it waits in Approvals for you.
9. The answer comes back as 1 to 3 short bubbles. Repeated lines are removed. Each bubble is sent after a human pause (2 to 8 seconds by length). Replies leave right after the webhook, within seconds, with no need to wait for cron.
10. Every run is logged: tools used, time, tokens, what the lead said, what it answered. See AI control, "AI runs".
11. Every 6 messages it rewrites a short memory of the lead so it never re-asks the same questions.
12. Quiet leads get a follow-up after 20 and 72 hours (inside the WhatsApp 24h window as text, outside it only as an approved template). Cron runs these and retries failed sends. Keep the 1-minute cron on.

## What you control (AI control page)
- **What it may do**: per action On, Ask first or Off. Safety actions stay on.
- **Reply approval**: set "Every reply" to Ask first to approve each answer before it is sent.
- **Test chat**: talk to the real assistant as a pretend lead. Nothing is sent and nothing is saved. You see the tools it used and what it would have done.
- **AI runs**: every answer with its tools and timing.
- **Approvals**: held replies, links and viewings. Approve sends or saves them. Reject drops them.
- **Model**: Settings, AI. Try `gpt-4o` for a more natural voice, or test it first in the Test chat with the model box.

## Honest limits
- Price accuracy comes from your catalog. Keep it fresh, prices older than 48 hours are flagged.
- The assistant says it is an AI if asked. It does not negotiate, hold units or promise returns.
- How natural the Arabic feels depends on the model. Judge it in the Test chat with your own key.

## More than one brokerage
Brokerages page: add one in a minute, copy persona, pacing, switches and models from an existing one, connect its WhatsApp number, import its catalog (one CSV with developer, project and unit on each row). Leads, catalog, documents and numbers are never shared between brokerages.

## Lead intake and the 60-second number (3.3)
Send new leads to `POST api/index.php?r=intake` (same token as the other API calls) with `phone`, and optionally `name`, `email`, `project`, `campaign`, `message`, `source`, `consent_source`. The same call is available as `r=lead`. Three ways in:
- **Webhook / form / CRM:** `curl -X POST -H "Authorization: Bearer TOKEN" -H "Content-Type: application/json" -d '{"phone":"+201001234567","name":"Ahmed","project":"Mountain View","consent_source":"Meta lead ad"}' https://YOUR-SITE/askagent/api/index.php?r=intake`
- **Google Sheets:** paste `GOOGLE_SHEETS_INTAKE.gs` into Extensions > Apps Script, set the URL and token, add the trigger. It has not been run against a live Google account.
- **CSV:** Leads > Import CSV. Saved only, never messages anyone.
Automatic first contact is off by default. Settings > Lead intake lists what must be true before the approved template is sent.

## Eval (Admin > AI control > Eval)
About 110 Egyptian Arabic questions in `eval/questions.json` (prices, payment plans, knowledge, unknown projects, forbidden asks, handoff, opt-out, injection, Arabizi, English, upset, follow-ups). Each answer is scored for grounding, refusal and dialect by fixed rules, plus an optional judge model for naturalness. Run it from the page or `php eval/run.php --brokerage=1 --model=MODEL [--judge=MODEL]`, once per model, and compare runs. It costs one model call per question. The rules were checked against a mock, not real model output.

## Backups and alerts (3.3.1)
Admin > Diagnostics > Backups and alerts (owner only). The scheduler makes a gzip SQL backup about daily and keeps 7 outside the web folder; "Back up now" and download are on that page. Restore by importing the file in phpMyAdmin. Media files are not included. Alerts are raised by the scheduler at most once per 6 hours per kind and shown on the same page. Add `'alert_email' => 'you@example.com'` and optionally `'daily_token_cap' => 2000000` to the config file; email uses the host's mail function and is untested on Hostinger.

## Team, routing and tasks (3.3.2)
Team page (owner only): add managers and agents with their own login (password 10+ characters). Owner: everything. Manager: leads, inbox, catalog, templates, AI control, settings. Agent: dashboard, inbox, pipeline, leads, tasks, and only leads assigned to them or still unassigned; blocked pages return 403. Lead routing (Team page): off, or round robin across agents and managers for new leads from chats, intake and webhook (CSV imports are not routed). Each routed lead gets a "Follow up" task due in one hour. Tasks page and a card on each lead; the scheduler logs one reminder per due task and emails the assignee if they have an email (host mail, untested). Overdue tasks show on the dashboard. Limit: the pipeline board is not yet filtered for agents.

## Alerts to WhatsApp, USD cap, backup before upgrade (3.3.3)
Config file keys: `'alert_whatsapp' => '2012xxxxxxx'` (the number that gets alerts), `'alert_email'` (fallback), `'daily_usd_cap' => 5` (default 5 per brokerage per day, alerts at 80% and 100%, it does not stop the AI), `'usd_per_1m_in'` and `'usd_per_1m_out'` (assumed token prices, default 1 and 4: set your model's real prices, the figure is an estimate not a bill). WhatsApp rules: free text only while that person has written to your number in the last 24 hours, otherwise an approved template named `ask_alert` with one variable (create it on the Templates page and have Meta approve it), otherwise email. Each upgrade run first saves a full database backup and stops without changing anything if the backup fails.
