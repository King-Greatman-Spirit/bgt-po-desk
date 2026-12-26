# Architecture

How BGT PO Desk is put together, and why.

## What it is

A small PHP application that distributes purchase orders to vendors one at a time,
and keeps a permanent record of every delivery attempt. No framework, no build step,
no composer dependencies. PHP 8.2+, SQLite, and the filesystem.

The product rule everything is built around:

> **One PO, one vendor, one delivery, one receipt.**

## Folder layout

```
BGT/
├── public/                  the ONLY web-exposed directory
│   ├── index.php            overview
│   ├── login.php · logout.php
│   ├── vendors.php          vendor master
│   ├── batch-new.php        upload → preview → create
│   ├── batch.php            send / retry / export
│   ├── po.php               one PO, history and extracted text
│   ├── rfqs.php · rfq.php   RFQ builder, recipients and sending queue view
│   ├── rfq-inbox.php        reply capture, upload, manual entry, assignment
│   ├── rfq-reply.php        one captured reply, attachments, assignment
│   ├── rfq-quote.php        editable quote review / confirm / reopen
│   ├── rfq-analysis.php     price analysis sheet and sign-off
│   ├── rfq-export.php       .xlsx export endpoint
│   ├── rfq-file.php         safe attachment download
│   ├── settings.php         mail, mailbox capture, analysis, reading, account
│   ├── help.php             in-app guide
│   ├── download.php         PDF and CSV exports
│   ├── flowchart.html       presentation page
│   └── assets/              css, js, logo, help audio
├── app/                     application code (not web-exposed)
│   ├── bootstrap.php        config, session, helpers, layout
│   ├── db.php               portable SQLite/MySQL schema, defaults, settings
│   ├── auth.php             login and session guard
│   ├── pdf.php              text extraction, OCR, PDF writing
│   ├── mailer.php           log driver and raw SMTP driver
│   ├── match.php            extraction, delivery, RFQ send, stats
│   ├── replies.php          mailbox config/IMAP/dropfolder, MIME parser, matching
│   ├── quote_parse.php      best-effort quote and line-item extraction
│   ├── quotes.php           quote draft/confirm/reopen/reparse
│   ├── analysis.php         scoring, ranking, line-item matrix, sign-off rules
│   ├── quote_export.php     analysis workbook sheet builders
│   ├── xlsx.php · xlsx_writer.php  spreadsheet reader and values-only .xlsx writer
│   └── help_content.php     help topics (single source for page + audio)
├── storage/                 runtime data (not web-exposed)
│   ├── bgt.sqlite           database (SQLite default)
│   ├── pos/                 uploaded PDFs, one folder per batch
│   ├── outbox/              demo-mode .eml files
│   ├── inbox/               demo reply drop folder (+ processed/)
│   ├── quotes/              stored reply attachments
│   └── tmp/                 uploads being analysed
├── samples/                 fake but real PDFs, incl. a scanned one
├── docs/                    foundation, flow, guide, templates
├── tests/run.php            dependency-free test suite
├── tools/                   sample generator, audio builder, OCR check
├── seed.php                 reset and build the demo company
├── serve.ps1                local server helper
└── composer.json            metadata and scripts (no dependencies)
```

**Why `public/` is separate:** `app/` and `storage/` contain code and data that must
never be served. Pointing the web server at `public/` makes that structural, not a
matter of remembering.

## Request lifecycle

1. `public/<page>.php` requires `app/bootstrap.php`.
2. Bootstrap starts the session, defines paths, loads `db`, `auth`, `pdf`, `mailer`, `match`,
   plus the reply/quote/analysis modules (`replies`, `quote_parse`, `quotes`, `analysis`, `quote_export`)
   and the spreadsheet helpers (`xlsx`, `xlsx_writer`).
3. The page calls `require_login()` (except login), handles `POST` actions after
   `csrf_check()`, reads data with prepared statements, then renders through
   `page_start()` / `page_end()`.
4. `getDB()` opens SQLite (default) or MySQL once per request, creates the schema if missing, and
   fills in any missing default settings.

There is no router. Each page is a file. The `.htaccess` in `public/` only denies
dotfiles and sets headers.

## Data model

| Table | Holds |
|---|---|
| `users` | admin accounts (bcrypt hashes) |
| `vendors` | the vendor master: unique code, name, email, active flag |
| `batches` | one upload/delivery run |
| `pos` | one row per PO file: batch, PO number, vendor, file, **status**, attempts, last error, sent time |
| `deliveries` | one row per attempt: PO, vendor, email, status, detail, time |
| `rfqs` · `rfq_vendors` | RFQ header and one recipient row per vendor (delivery status, sent snapshot, Message-ID) |
| `rfq_presets` | reusable RFQ titles/categories |
| `rfq_replies` | captured supplier replies (Message-ID unique, sender, body, match info, source) |
| `rfq_attachments` | reply attachments: stored path, size, SHA-256, extracted text |
| `rfq_quotes` · `rfq_quote_items` | one quote per (RFQ, vendor): draft/confirmed status, money, terms, financial rating, line items |
| `rfq_decisions` | one recommendation/approval record per RFQ with typed signatures and signer names |
| `rfq_activity_log` | append-only history of RFQ, capture, quote and sign-off events |
| `settings` | key/value configuration |

`pos.status` is the single state field:

```
pending ──► sent
   │
   ├──► failed       (tried, could not deliver)
   └──► unmatched    (no vendor identified; nothing sent)
```

There are no parallel flags. Every screen reads the same column, which is exactly
what the Power Automate version lacked.

## Matching pipeline

For each uploaded PDF:

1. **Text**: `pdftotext` → pure-PHP reader → OCR (only if the first two are blank).
2. **Candidates**:
   - PO numbers: regex on the text (all matches).
   - Vendor codes: manifest → page text → filename tokens.
3. **Resolution**: the first vendor-code candidate that exists in `vendors` wins.
   If none exists, the first candidate is kept as `vendor_code_raw` for the human.
4. **PO number preference**: a candidate that the manifest knows → first page match
   → a filename token the manifest knows.
5. **Duplicate guard**: the same PO number twice inside one batch is flagged.
6. **Nothing sends if no vendor resolved.** The row is stored as `unmatched`.

The manifest (`po_no,vendor_code`) is the reliable path and always wins.

## Delivery pipeline

There is exactly **one** function that sends: `deliver($poId, $force = false)`.

It re-reads the PO from the database, checks (vendor exists, email valid, vendor
active, file exists), sends through `send_mail()`, then writes both the `pos` row
and a `deliveries` row. First send, retry and resend are all the same call.

`send_mail()` has two drivers behind one signature:

- `log` — writes a complete `.eml` to `storage/outbox` (the default; cannot email anyone)
- `smtp` — a minimal SMTP client: EHLO, STARTTLS/SSL, AUTH LOGIN, DATA

SMTP is deliberately hand-written: no dependency, easy to read, easy to replace
with Microsoft Graph later.

## Reply capture & price analysis pipeline

1. **Capture** — `mailbox_check()` reads the configured source: demo drop folder
   (`storage/inbox/*.eml`, moved to `processed/`), IMAP over a raw socket (no PHP `imap`
   extension needed), or manual upload/paste. `reply_parse_eml()` handles MIME multipart,
   base64/quoted-printable and attachments. Duplicates are skipped by `Message-ID`.
2. **Match** — `reply_match()` tries `In-Reply-To` against the stored outbound
   `sent_message_id`, sender address, RFQ reference in the subject, and otherwise leaves
   the reply unmatched for a person to assign.
3. **Extract** — `quote_ingest_reply()` reads the reply text and readable attachments with
   `quote_parse_text()` and writes a **draft** quote (`rfq_quotes` + `rfq_quote_items`) with
   confidence and notes. A confirmed quote is never overwritten by a later reply; a buyer
   must edit/confirm on `rfq-quote.php`.
4. **Score** — `rfq_analysis()` builds the vendor and line-item matrices, applies
   `score_weights()` (price/delivery/response/payment auto-scored; financial capacity from
   the manual 1–5 rating), flags mixed currencies, and ranks by weighted score separately
   from the lowest-price flag.
5. **Sign off** — `decision_recommend()` / `decision_approve()` store typed-signature
   decisions. The normalised signature must match the signer's name and the approver must
   differ from the recommender. Approval creates no PO and never awards automatically.
6. **Export** — `analysis_export_sheets()` builds the workbook data; `xlsx_write()` writes
   a minimal `.xlsx` via `PharData` ZIP (no PHP `zip` extension needed), inline strings and
   numbers only — no formulas.

## PDF handling

- `pdf_text()`: external `pdftotext` when available, else a small PHP reader that
  only accepts streams containing text operators (binary image streams are skipped).
- `pdf_extract()`: text → OCR → honest empty result.
- `pdf_ocr()`: `pdftoppm` renders pages to PNG, `tesseract` reads them. Returns
  `null` when the tools are absent, so callers never see a fake result.
- `pdf_make_demo()` / `pdf_make_scan()` / `pdf_assemble()`: generate real PDFs
  (vector text, or an image-only "scan") for the demo and samples.

Blank detection strips the form feed that `pdftotext` always emits for empty pages.

## Security model

| Concern | Measure |
|---|---|
| Unauthenticated access | `require_login()` on every page except login |
| CSRF | per-session token, `hash_equals` on every POST |
| XSS | every dynamic value goes through `h()` |
| SQL injection | prepared statements only |
| Password storage | `password_hash()` / `password_verify()` |
| Session fixation | `session_regenerate_id(true)` on login |
| Accidental real email | `log` driver is the default |
| Data exposure | `storage/` and `app/` sit outside the document root |
| Wrong-recipient delivery | no send without a resolved, active vendor and a valid email |

Known limits (documented, not hidden): the SMTP password is stored in the settings
table in plain text; email can be forwarded by its recipient; there is no login rate
limiting yet. A vendor portal is the planned fix for the forwarding limit.

## Configuration

Settings live in the `settings` table, edited through the **Settings** screen:
mail driver and SMTP details, sender identity, mailbox capture (driver, provider preset,
IMAP host/port/security/user/folder, demo drop folder), analysis scoring weights and
sign-off defaults, OCR tool paths and page limit, PO and vendor regex patterns (with a
try-it box), and login-page options.

Database selection is via environment variables:
`BGT_DB_DRIVER=mysql` with `BGT_DB_HOST`, `BGT_DB_PORT`, `BGT_DB_NAME`, `BGT_DB_USER`,
`BGT_DB_PASS` (or `BGT_DB_DSN`). SQLite uses `BGT_DB_PATH`.
Tests also use `BGT_OUTBOX`, `BGT_INBOX`, `BGT_ATTACHMENTS`.
The schema is created in `install_schema()` with portable PDO SQL; `db_insert_ignore()`,
`db_add_column()`, `db_create_index()` and driver-specific defaults bridge the small
SQLite/MySQL differences.

## Testing

`php tests/run.php` (or `composer test`) runs on a throwaway database, outbox, inbox and
attachment folder. Set `BGT_TEST_MYSQL=1` and `BGT_TEST_MYSQL_DB=bgt_test` to run the same
suite against MySQL (that database is wiped):

- code normalisation, filename tokens, vendor resolution
- field extraction from text
- PDF reading: text sample; scanned sample (OCR when available, honest stop otherwise)
- delivery: success, duplicate guard, invalid email → fix → retry, unmatched block
- batch statistics, RFQ presets, queue selection, send snapshots, Message-IDs
- EML parsing and attachments, drop-folder capture/dedupe, quote extraction
- quote draft/confirm/reopen, analysis scoring/ranking, mixed currencies
- signature and different-approver rules, no automatic PO, Excel export (sheets, no formulas)

## Extension points

- **Vendor portal** (phase 2): a login per vendor, showing only their own POs.
  It reuses `vendors`, `pos` and `deliveries`; only the "transport" changes.
- **Microsoft Graph** instead of SMTP: implement one function with the same
  signature as the SMTP driver.
- **ERP manifest sync**: the manifest CSV is already the contract.

## Conventions

- KISS: one thing that does the job, named after the job.
- DRY: one delivery function, one status column, one vendor master, one help source.
- Honest failure: stop and explain rather than guess.
- Plain PHP: readable by whoever maintains it next.
