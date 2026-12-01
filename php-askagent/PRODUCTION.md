# Production checklist (ASK 3.2)

What the app now does by itself, and what you still must do outside it.

## Inside the app
- Models per brokerage, per job (chat, images, voice in, voice out, knowledge search). Settings > AI. Retiring OpenAI models are marked with their date and warned about on that page and in Diagnostics. "Check my models" tests each one with your key.
- Gemini voice replies stay disabled until a Gemini key is saved. They need ffmpeg on the server (check with Diagnostics or ask Hostinger). If voice fails for any reason the reply goes out as text.
- Chat calls retry once after a rate limit, server error or network drop.
- Every AI answer is logged (AI control > AI runs) with tools, time and tokens. A 7-day summary sits on top.
- Diagnostics also checks: stuck send queue (cron not running), failed sends, AI failures in the last 24h, held approvals, retiring models.
- Per-action switches and approvals (AI control). Safety actions cannot be switched off.
- Already in place from 3.0: signed webhooks, secrets encrypted with app_key, CSRF on every form, login lockout, strict cookies, CSP, per-brokerage isolation of every query.

## You must do outside the app
1. **Cron every minute** (hPanel > Cron Jobs). Needed for retries, follow-ups and as backup for sending.
2. **Backups**: daily database dump kept off the server. Example cron line (change the values): `mysqldump -u DBUSER -pDBPASS DBNAME | gzip > ~/backups/ask-$(date +\%F).sql.gz`, then copy it somewhere else (another host or cloud storage) and delete the oldest after 14 days. Also back up `config.php` and the media folder.
3. **Remove `setup_key`** from config.php after install and upgrades (Diagnostics warns).
4. **One OpenAI project key per brokerage** with a monthly spend limit set in the OpenAI dashboard. Add a billing alert.
5. **Meta**: verified business, approved templates (Arabic), the app in Live mode. Without this you cannot message anyone first.
6. **Consent and privacy**: record how each lead agreed to be contacted. Imported lists have no consent record and are never messaged automatically. Check Egypt's data protection rules with a lawyer before paying clients.
7. **Rollout per brokerage**: week 1 set "Every reply" to Ask first and approve answers by hand. Then move to On for simple chats once the AI runs log looks right. Keep Ask first for viewings.
8. **Quality set**: write 50 to 100 real conversations (Egyptian voice notes and typos included), run them in the Test chat on two models, keep the notes.

## Not verified by the developer
- Real model quality and exact model IDs: the IDs in the dropdown come from research on 2026-12-01 and have not been called with a live key.
- Gemini voice end to end (audio conversion needs ffmpeg, untested here).
- Live webhook early-return behaviour on LiteSpeed (works locally with the built-in server, replies sent within seconds).
