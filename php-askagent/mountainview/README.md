# Mountain View iCity starter data

Loaded by `admin/upgrade.php` (step 12) into the first brokerage. Source: the broker's handwritten notes and price list, Dec 1 2026.

- `01_developers.csv`, `02_projects.csv` (5 phases), `03_units.csv` (38 unit models with their starting price), `04_plans.csv` (3 plans per phase)
- `kb/` six price-free knowledge files for the RAG
- The client list is NOT in this folder or in git. On the upgrade page you choose leads.csv from your device; it is read from the upload into the database and never saved on the server. Leads get no conversation, consent record or message.

Prices are the STARTING price of each model (the notes give a low and a high). The high end is in the notes, not in the app. Prices carry the date 2026-12-01; the app flags prices older than 48 hours as stale, so refresh them from the Catalog before a live demo.

Safe to run twice: catalog rows update in place, knowledge files are skipped if the title exists, leads are skipped if the phone exists.
