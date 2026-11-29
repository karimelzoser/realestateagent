# ASK demo data pack

A complete demo brokerage for the ASK CRM: six projects across New Cairo and Sheikh Zayed, 138 units, 18 payment plans, fourteen knowledge documents for the RAG, and the ASK brand persona.

Everything here is fictional. Developer names, project names, prices, phone numbers and leads are invented for testing. The market shape behind the numbers is real: unit mixes, price bands per meter, payment-plan structure and the way Egyptian developers sell off-plan were checked against current Cairo listings and project pages in November 2026.

## What is inside

```
data/01_developers.csv        5 developers
data/02_projects.csv          6 projects
data/03_units.csv             138 units (103 available, 21 reserved, 14 sold)
data/04_plans.csv             18 payment plans
data/optional_demo_leads.sql  14 leads for the pipeline board (optional)
kb/                           14 documents to upload for the RAG
persona/ask_persona.md        the brand persona, with sources and settings (realestate.aipreneura.com)
persona/extra_instructions.txt  paste into Settings > Persona
rag_test_queries.md           24 questions with the source each should retrieve
```

The projects:

| Project | Developer | Area | Delivery |
| --- | --- | --- | --- |
| Nile Garden Residences | Nile Urban Development | New Cairo, Fifth Settlement | Q4 2028 |
| Almanar Residence | Almanar Developments | New Cairo, Beit Al Watan | Q3 2027 |
| Delta Stone Business Park | Delta Stone Developments | New Cairo, North Teseen | Q1 2028 |
| Zahra Park | Zahra Developments | Sheikh Zayed City | Q2 2029 |
| Zahra One | Zahra Developments | Sheikh Zayed City | Ready |
| Westline Gardens | Westline Developments | New Zayed | Q4 2029 |

## Load the catalog (5 minutes)

Admin > Catalog > Import CSV. One file at a time, and the order matters: developers, then projects, then units, then plans. The import is all-or-nothing, and re-importing the same names or unit codes updates them.

1. Type: **developers**, file `01_developers.csv`.
2. Type: **projects**, file `02_projects.csv`.
3. Type: **units**, file `03_units.csv`.
4. Type: **plans**, file `04_plans.csv`.

Then open Catalog and check one project: six projects, 138 units, the unit codes start with NGR, ALR, DSB, ZHP, ZHO and WLG.

The `price_date` in the files is 2026-11-30. The app flags prices older than 48 hours as stale to the assistant, so if you demo this later than a couple of days, re-import `03_units.csv` and `04_plans.csv` with a fresh date, or edit the date in phpMyAdmin. That is the same behaviour a real brokerage lives with.

## Load the knowledge base (10 minutes)

Admin > Knowledge. Upload in batches by document type, because the type applies to the whole batch:

| Batch | Documents | Type |
| --- | --- | --- |
| 1 | the six project guides | brochure |
| 2 | the two area guides | location |
| 3 | ASK service and brand guide, Buying process and fees, Handover finishing and maintenance | policy |
| 4 | Buyer FAQ, أسئلة المشترين الشائعة | faq |
| 5 | ملخصات المشاريع | brochure |

Leave the project field empty on upload. The app detects which project a chunk is about from its text, which keeps cross-project documents like the FAQ usable for every project.

After the last batch, open Knowledge and check the header: 14 documents, about 180 chunks, all embedded (the embedded count equals the chunk count when the OpenAI key is set). If a document shows 0 chunks, its text was not extracted; tell me and I will convert it.

Then use **Test retrieval** with the questions in `rag_test_queries.md`. Each line there names the document and section the answer should come from, so you can see the retrieval working rather than guessing.

## Set the persona (3 minutes)

Settings > General: brokerage name `ASK`, assistant name `ASK`, default language Arabic, consultant phone your number.

Settings > Persona: paste `persona/extra_instructions.txt` into the brokerage instructions box, and set the fields as `persona/ask_persona.md` recommends: warm, egyptian, emoji 1, human speed, 3 bubbles, voice on, reactions on, quiet hours 22 to 9.

Settings > AI: OpenAI key, model gpt-4o-mini, embedding model text-embedding-3-small with 512 dimensions. Do not change the embedding model after the documents are indexed, or reindex.

## Optional: the pipeline board

`data/optional_demo_leads.sql` adds 14 leads spread across the stages, so the board and the dashboard are not empty in a demo. Import it in phpMyAdmin on the same database, after the CSVs.

It creates no conversations, so the follow-up cron has nothing to send and no message can leave the server for those numbers. The numbers are invented and start with +2010000001.

## What to try once it is loaded

1. Send "عايز شقة غرفتين في التجمع الخامس" and watch it search inventory rather than guess.
2. Send "الفرق بين زهرة بارك وزهرة ون؟" and watch it pull two project guides and compare.
3. Send "الكاش في خصم؟" and watch it reach the payment plans and the buying-process document.
4. Send "عايز أتكلم مع حد" and watch the handoff.
5. Open Inbox, Lead and Pipeline to see the facts it saved and the stage it moved.

## Replacing this with real data

The CSVs are the same format as the developer's own price sheet: one row per unit with project, code, type, bedrooms, size, price and price date. The knowledge documents are ordinary Markdown; keep the headings, because the chunker splits on them, and keep prices out of the documents, because the app hides them on purpose and takes prices from the catalog only.
