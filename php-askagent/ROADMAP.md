# ASK roadmap

## What ASK is
ASK is the AI sales-agent layer that sits on top of a brokerage's existing CRM. It is not a replacement CRM. Leads and deals stay where the team already works. ASK answers first, from live inventory, in Egyptian Arabic, and hands a qualified lead to a human.

## The promise
**First WhatsApp reply in under 60 seconds, from the live catalog, at any hour.** The Dashboard shows it: leads tracked, how many got a reply within 60 seconds, median and slowest-10% time.

How the clock works:
- A lead who writes first: the clock runs from their first message to our first sent reply. This is the live-inventory path.
- A lead who arrives by webhook, Google Sheet or form: WhatsApp only allows a template as the first message. With the switch on (Settings > Lead intake) and an approved template, a consent source, and outside quiet hours, the template goes out in seconds. The lead's reply then gets the live-inventory answer.
- Replies held for approval count as slow. That is honest.
- CSV imports are saved only. Nobody is messaged.

## Shipped
- 3.1 to 3.2: AI control page (what it may do, test chat, runs, approvals), per-job models, webhook live send, one-file catalog import, brokerage copy.
- 3.3.3: alerts to WhatsApp (window or template, email fallback), estimated USD daily cap, automatic backup before every upgrade.
- 3.3.2: team roles (owner, manager, agent) enforced, Team page, round-robin lead routing, tasks with due reminders.
- 3.3.1: in-app daily database backups (7 kept, download, restore steps) and alerts (stuck queue, failed sends, AI failing, token cap, failed backup; optional email).
- 3.3: lead intake (webhook, Google Sheets script, CSV), 60-second metric on the dashboard, ~110-question Egyptian Arabic eval with a runner per model.

## Next
1. **Eval gate.** Run the eval on every model change. Do not switch a brokerage's model if pass rate or any of grounding, refusal, dialect drops.
2. **Real-key calibration.** Run the eval with a live key, read the failures, tune the rule lists and the prompt. Add the brokerage's own hard questions to eval/questions.json.
3. **CRM sync.** Push qualified leads, notes and handoffs into the brokerage's CRM through its API or webhook (dispatch URL already exists).
4. **Voice via a partner.** Voice notes in and out already work. Phone calls go through a telephony partner, not built in.
5. **Pilots.** Two or three brokerages, two weeks each, with the 60-second number and handoff quality as the success measure.

## Not in scope
Full CRM, pipelines for agents' daily work, contracts, payments, unit holds, discounts, legal or return promises.
