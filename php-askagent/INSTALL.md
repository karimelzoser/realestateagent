# ASK CRM v3 - install on Hostinger (shared hosting, no terminal needed)

You need: hPanel access, the ZIP file, and about 20 minutes.

---

## 1. Upload the app

1. hPanel → **Files → File Manager** → open **`public_html`**.
2. Click **Upload**, choose the ZIP, wait for it to finish.
3. Right-click the ZIP → **Extract** → extract into `public_html`.
4. You should now see `public_html/askagent/` with `admin`, `lib`, `assets`, `webhook.php`.
5. Delete the ZIP file.

The CRM will live at `https://yourdomain.com/askagent/admin/`.

> Keep the folder name `askagent` unless you also change the links in Meta and the cron job.

---

## 2. Create the database

1. hPanel → **Databases → Management** → **Create new database**.
2. Database name: `ask` (hPanel adds your account prefix, e.g. `u123456789_ask`).
3. Username: `ask`. Password: click **Generate** and copy it somewhere safe.
4. Write down the four values shown: host (`localhost`), database name, username, password.

---

## 3. Create the config file

The file holds your database password, so it must sit **outside** `public_html`.

1. In File Manager, go **up one level** so you see `domains/yourdomain.com/` (not `public_html`).
2. Click **+ File** → name it `ask-config.php` → Create.
3. Right-click → **Edit**. Paste the contents of `askagent/config.sample.php` and fill in:

| Setting | What to put |
|---|---|
| `db_name`, `db_user`, `db_pass` | the values from step 2 |
| `app_key` | 40+ random characters (use the password **Generate** button in hPanel, twice, joined) |
| `setup_key` | 16+ random characters |
| `cron_key` | 20+ random characters |

4. Save. Never change `app_key` after this: it encrypts the WhatsApp and OpenAI keys you save later.

> If File Manager will not let you write above `public_html`, save the file as `askagent/config.php` instead. It is blocked from the web by `.htaccess`.

---

## 4. Install

1. Open `https://yourdomain.com/askagent/admin/install.php`.
2. Paste the `setup_key` from your config file.
3. Choose your email, a password for the admin account, and the brokerage (company) name.
4. Click **Install**. Tables are created and you land on the login screen.
5. Log in.
6. **Delete `admin/install.php`** afterwards (File Manager → right-click → Delete).

---

## 5. Settings (left menu → Settings)

**General** - brokerage name, assistant name, default language (Arabic or English), consultant phone for handoffs, currency and budget defaults.

**Persona** - how the assistant sounds: dialect (Egyptian / Gulf / formal), warmth, emoji use, reply length, whether it sends voice replies to voice notes, whether it reacts to messages, quiet hours, follow-up ladder.

**Channels** - one card per account:
- WhatsApp: **Phone number ID**, **Access token**, **App secret**. The **verify token** is generated for you - copy it into Meta.
- Instagram / Messenger: the page or IG account id, the same kind of token and secret.
- Use **Test** on each card; it calls Meta and tells you what came back.

**AI** - OpenAI key, chat model, embedding model. **Test OpenAI** checks the key. The embedding model must stay the same once you have documents indexed (or re-index the knowledge base afterwards).

**API** - generates a token for the API (web forms, ads, an external workflow). It is shown once; save it.

---

## 6. Connect Meta (WhatsApp Cloud API)

1. developers.facebook.com → your app → **WhatsApp → Configuration**.
2. **Callback URL**: `https://yourdomain.com/askagent/webhook.php`
3. **Verify token**: the value shown on the WhatsApp card in Settings.
4. Click **Verify and save** (Meta calls the app immediately; if it fails, the token does not match).
5. **Webhook fields**: subscribe to `messages` (and `message_template_status_update` if you want template status in the app).
6. For Instagram / Messenger: same URL and token under the Instagram / Messenger product webhook settings, subscribed to `messages`, `messaging_postbacks`, `message_reactions`.

The app answers Meta in under a second and then does the slow work (transcription, image understanding, the model), so Meta never retries because of a timeout.

---

## 7. Scheduler (follow-ups and sending queue)

Nothing is sent directly from the web request: replies and follow-ups go through a queue that a scheduler drains. Pick **one**:

**Option A - hPanel cron (recommended)**
1. hPanel → **Advanced → Cron Jobs** → Create.
2. Every hour (or every 5 minutes for the sending queue): `*/5 * * * *`
3. Command:
   ```
   curl -s -H "X-Cron-Key: YOUR_CRON_KEY" "https://yourdomain.com/askagent/api/index.php?r=cron"
   ```
4. Save, then open the URL in a browser with the same header (or check **Diagnostics → Cron**) to confirm it ran.

**Option B - n8n** - import `workflows/ask-scheduler.json`, set the two values in the HTTP node (base URL and cron key), activate. Same endpoint.

Follow-ups only run inside the hours you set in Persona, and only to leads who have not opted out.

---

## 8. Fill it with your data

- **Catalog** - import your units CSV (download the sample from the import screen) or add projects, developers and units by hand. Prices and payment plans live here, never in the knowledge base.
- **Knowledge** - upload brochures, FAQs and policies (txt, md, csv, html, docx, text PDF). Use **Test retrieval** to see exactly what the assistant would read for a question. Prices inside documents are hidden from the assistant on purpose.
- **Templates** - add the WhatsApp templates you submitted to Meta (name, language, body with `{{1}}` variables) and mark them approved. Follow-ups outside the 24-hour window can only use approved templates.
- **Pipeline** - rename the stages if you like; drag leads between columns.

---

## 9. Daily use

- **Inbox** - one list for WhatsApp, Instagram and Messenger. Each chat shows **AI** or **Human**. Switch to Human before you type, otherwise the assistant keeps answering. Outside the 24-hour window the composer offers a template instead of free text (a WhatsApp rule, not ours).
- **Pipeline** - drag a card to move a stage; the lead page shows qualification data, facts the assistant learned, viewings and the full history.
- **Dashboard** - response times, open chats needing a human, follow-ups due, stage counts.

---

## 10. Security notes

- The app checks Meta's signature on every webhook with each account's own app secret. No secret, no processing.
- Tokens and API keys are stored encrypted with `app_key`; the screens only ever show a masked hint.
- `lib/`, `tests/`, `workflows/`, `*.sql`, `*.md` and `config.php` are blocked by `.htaccess`. If your host ignores `.htaccess`, move the folder outside `public_html` or ask support to enable it.
- Media from leads is stored in `media_dir` (default `ask-media` next to the app, outside the web root) and served only to logged-in staff.
- If a token is ever pasted somewhere public, revoke it in Meta / OpenAI and save a new one in Settings.

## Troubleshooting

| What you see | What it means |
|---|---|
| "Configuration file not found" | `ask-config.php` is not one level above `public_html` and not inside `askagent/`. |
| Meta says "the callback URL couldn't be validated" | The verify token in Meta does not match the one on the channel card, or the URL is wrong. |
| Webhook returns 401 | The app secret saved for that account is wrong (Meta signs with it). |
| Webhook returns 404 | The phone number ID / page id in the payload is not saved on any channel card. |
| Nothing is sent | The scheduler is not running. Check **Diagnostics** and run the cron URL by hand. |
| "Window closed" in the inbox | More than 24 hours passed since the lead's last message: use an approved template. |
| The assistant answers in the wrong language | Set the default language in General and the dialect in Persona. |


## What is new in 3.1
- **AI control** page: Test chat (nothing sent), AI runs log, per-action On / Ask first / Off, Approvals. Read `HOW_IT_WORKS.md`.
- **Brokerages** page: add a brokerage and copy settings from another. The catalog import accepts one CSV with developer, project and unit per row (type `catalog`).
- Replies now leave within seconds of the webhook (live send plus a short wait to combine quick messages). Keep the 1-minute cron as backup for retries and follow-ups.
- Upgrade is the same one step: copy the files, open `admin/upgrade.php`, enter the key. Safe to run again.

## What is new in 3.2
- Settings > AI: model dropdowns for chat, images, voice in, voice replies and knowledge search, retiring models marked, "Check my models" button, Gemini voice (off until a Gemini key is saved).
- Diagnostics: send queue, failures, retiring models, held approvals. AI runs: 7-day summary.
- Read `PRODUCTION.md` for backups, spend limits and the rollout steps.
- Upgrade: copy files, open `admin/upgrade.php`, key, Upgrade. Safe to run again.
