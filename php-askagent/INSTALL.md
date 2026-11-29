# ASK CRM v2 (PHP + MySQL) - install on Hostinger

Target folder: `/domains/aipreneura.com/public_html/askagent`. No shell needed.

## 1. Database
hPanel > Databases > MySQL: create a database, a user and a password. Note the three names.

## 2. Config file (one file, no WhatsApp/OpenAI secrets in it)
1. Copy `config.sample.php` to `ask-config.php` and fill it in.
2. Upload it to `/domains/aipreneura.com/ask-config.php` (one level ABOVE `public_html`, so the web cannot reach it).
   If File Manager will not let you, save it as `askagent/config.php` instead (`.htaccess` blocks it).
3. `app_key` encrypts all saved secrets. Use 40+ random characters. Never change it later.
   `setup_key` (16+) is used once on the install page. `cron_key` (20+) is used by the n8n scheduler.

## 3. Upload
Upload the whole `askagent` folder contents to `public_html/askagent` (keep the `.htaccess` files; enable "show hidden files" in File Manager).
hPanel > Advanced > PHP Configuration: PHP 8.1+, extensions curl, mbstring, openssl, pdo_mysql, zip on. Raise `upload_max_filesize`/`post_max_size` to 20M for brochures.
Enable SSL (Meta only calls HTTPS).

## 4. Create the admin
Open `https://aipreneura.com/askagent/admin/install.php`, enter the setup_key, choose a username and a 12+ character password. This creates the tables. The page locks itself afterwards.
Then open Diagnostics: every line should say OK (the "Not readable from the web" lines prove the `.htaccess` files work).

## 5. Add a brokerage company (repeat for each one)
Admin > Brokerage companies > Add. Then on its Settings page:
- WhatsApp: phone number ID, access token, app secret (Meta > WhatsApp > API setup / App settings > Basic). Use "Test token".
- OpenAI: key, chat model, embedding model. Use "Test OpenAI".
- API token: "Generate token" (shown once) for web forms or other systems.
- Callback URL and verify token for Meta are shown on that page. In Meta: Webhooks > WhatsApp Business Account: callback `https://aipreneura.com/askagent/webhook.php`, subscribe to `messages`. The same URL serves every brokerage.
Everything is stored encrypted per brokerage. Nothing is stored in n8n.

## 6. Catalog and knowledge base
- CSV import page: developers, projects, units, plans (templates on the page). Prices and availability come only from these tables. Prices older than 48h are marked stale to the agent.
- Knowledge base: upload txt, md, csv, html, docx, text-PDF, or paste text. Pick project/developer/type or let the project be auto-detected. Prices written in documents are never shown to the agent.
- Use the Retrieval test console to check what the agent will find (try Arabic, Egyptian and Arabizi questions). Press "Reindex everything" after changing the embedding model.

## 7. n8n (hosted elsewhere)
Import `workflows/ask-scheduler.json`: it only calls `?r=cron` every hour (follow-ups for all brokerages). Create a Header Auth credential: name `X-Cron-Key`, value = your cron_key. Set `crm_url` in the Config node. Activate.
`workflows/ask-meta-relay.json` is optional: use it only if you prefer Meta to call n8n. Otherwise point Meta straight at `webhook.php`.
Alternative to n8n for follow-ups: a Hostinger cron job calling `curl -s -X POST -H "X-Cron-Key: KEY" "https://aipreneura.com/askagent/api/index.php?r=cron"`.

## API (per-brokerage token, `Authorization: Bearer TOKEN`)
`POST api/index.php?r=` ping, lead, handoff, handback, message, kb_search, inventory.

## Security notes
Passwords are hashed, logins lock after repeated failures, all forms use CSRF tokens, all SQL is parameterised, all output is escaped, WhatsApp webhooks are rejected unless the signature matches the brokerage's app secret, and each brokerage can only see its own data. Delete `setup_key` from the config after install.
