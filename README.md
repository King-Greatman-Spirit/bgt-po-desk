# BGT PO Desk

### One purchase order → one vendor → one receipt. Proof included.

A focused PHP procurement desk (SQLite by default, MySQL-ready) that solves a real confidentiality problem: **a purchase order must reach exactly one vendor — and we must be able to prove it did.**

Emailing 75 PO PDFs in one message to 38 vendors leaks every contract to every supplier. BGT PO Desk replaces that with a controlled, auditable workflow:

**Upload → match → review → send → receipt → retry**

No framework. No Composer install. No build step. Just PHP 8.2+, SQLite (or MySQL) and a browser.

![BGT PO Desk overview](docs/screenshots/overview.png)

---

## ✨ New: Request for Quotes (RFQ)

Ask many vendors to quote for the same job — while every vendor receives **their own personalised email**.

| Create an RFQ with a live email preview | Per-vendor email, delivery status and history |
|---|---|
| ![New RFQ with rich-text editor and live preview](docs/screenshots/rfqs.png) | ![RFQ details and email preview](docs/screenshots/rfq.png) |

### Why the RFQ module is a big deal

- **One request, many private replies** — each selected vendor gets a separate email addressed to them; no shared To/CC list exposing your supplier base.
- **Target by category** — pick an existing category and every active vendor in it is added automatically, or type a custom category on the fly.
- **Saved or custom titles** — reuse an earlier RFQ title from the dropdown or write a new one without leaving the page.
- **Rich-text message, safely sanitised** — bold, italic, lists and paragraphs are allowed; scripts, styles and event attributes are stripped before saving or emailing.
- **Live preview as you type** — see the sender, subject, recipient category, formatting and due date before a single email goes out.
- **Per-vendor delivery log** — send all waiting vendors in one click, send or resend individual emails, remove a recipient, and see exactly who is pending, sent or failed.
- **Due dates included** — add “Quotes due by” and it appears in every vendor’s email.

The RFQ screen lives beside the PO pipeline in the sidebar under **RFQs**.

---

## 📊 RFQ Response & Price Analysis

Collect the supplier replies, turn them into editable quotes, compare them side by side, and record a signed recommendation and approval — **with a person checking every extracted figure**.

**Capture → review quote → confirm → score → recommend → approve**  
*(nothing is awarded or ordered automatically)*

### What it does

- **Reply inbox** — capture supplier replies from a **configurable mailbox**:
  - **Demo drop folder** (default): drop `.eml` files into `storage/inbox` and press *Check mailbox*.
  - **Upload `.eml`** or **draw a reply manually** — safe fallback with no mailbox setup.
  - **IMAP**: Gmail (`imap.gmail.com:993` SSL), Outlook / Microsoft 365 (`outlook.office365.com:993` SSL) or custom server. Gmail needs an App Password; Outlook/Microsoft 365 depends on the tenant allowing IMAP and basic auth.
- **Smart matching** — replies are matched to the right RFQ and vendor by `In-Reply-To` (against our stored outbound `Message-ID`), sender address, or RFQ reference in the subject. Anything uncertain waits in the inbox for a human to **assign**; duplicate `Message-ID`s are skipped.
- **Attachments** — PDF, XLSX, CSV/TSV, DOCX and text/HTML attachments are stored safely and their text is read for quote extraction.
- **Human-reviewed quote extraction** — reads line items, subtotal, VAT/tax, total, currency, delivery lead time, payment terms, validity and quote reference into a **draft** form. Confidence and extraction notes are shown. Nothing is final until a buyer confirms it.
- **Response tracking** — per RFQ: how many vendors were invited, how many replied, who is still awaiting a reply, and how many quotes are draft vs confirmed.
- **Price analysis sheet** — vendor comparison matrix and line-item comparison, with configurable weighted scoring (defaults: **Price 45 · Delivery 20 · Response 10 · Payment 10 · Financial capacity 15**). The **lowest price** and **best evaluated score** are highlighted separately; mixed currencies are flagged.
- **Financial capacity** — a manual 1–5 rating based on your own checks; the app never fetches financial data.
- **Recommendation & approval sign-off** — configurable default names/titles, typed signature that must match the signer's full name, and an approver who must be a **different person** from the recommender. Revising the recommendation clears the prior approval.
- **Exports** — print / save as PDF (print stylesheet) and **Excel `.xlsx`** with tabs: Summary, Item Comparison, Line Items, Replies, Activity Log. The workbook contains values only (no formulas), so supplier text cannot inject formulas.

### Demo data included

`php seed.php` creates **RFQ Demo — Hydraulic Hose Supply** with 4 invited vendors:

| Vendor | Reply | Quote | Result |
|---|---|---|---|
| Prime Hydraulics | 6 h after send | Confirmed, NGN 3,332,500 | Best evaluated score |
| Zenith Oilfield Supplies | 20 h after send | Confirmed, NGN 3,476,550 | Strongest financial rating |
| Delta Marine Services | 30 h after send | Waiting in the demo inbox (`.eml`) | Press *Check mailbox* to capture & draft |
| Nova Industrial Supplies | — | — | Non-responder |

The same `.eml` samples live in [`samples/`](samples/) for upload tests. All names, addresses and figures are invented demo data.

**Mailbox & scoring configuration** lives in **Settings → Mailbox capture** and **Settings → Price analysis & sign-off**.

---

## What else it does

| Upload + manifest | Preview before sending |
|---|---|
| ![Upload](docs/screenshots/upload.png) | ![Preview](docs/screenshots/preview.png) |
| **Batch with a receipt per PO** | **Vendor master with categories** |
| ![Batch](docs/screenshots/batch.png) | ![Vendors](docs/screenshots/vendors.png) |
| **One PO: details, document, history** |  |
| ![PO](docs/screenshots/po.png) |  |

▶ *Walkthrough videos (with voice-over): `public/demo/bgt-walkthrough.mp4` (PO desk),
`public/demo/rfq-walkthrough.mp4` (sending RFQs), and
`public/demo/analysis-walkthrough.mp4` (replies, quotes, price analysis, sign-off and export).*

### The top reasons it works

- **No more accidental “reply all” leaks** — every PO and every RFQ goes to exactly one vendor per email.
- **Nothing sends on a guess** — an unmatched PO becomes a human task, never an email to the wrong supplier.
- **Fail, fix, retry, recover** — when a delivery fails, fix the vendor and retry from the same batch with the full history intact.
- **Proof in plain files** — emails, delivery records, uploaded PDFs and the SQLite database are all inspectable and easy to back up.
- **Demo-safe by default** — the log mail driver writes `.eml` files to `storage/outbox` so tests and demos can never email a real supplier.
- **Tiny operational footprint** — one folder, one database file, no background services.

It sits beside the AntsPro Help Center, not inside it.

---

## The old way vs BGT PO Desk

| Problem | How BGT PO Desk fixes it |
|---|---|
| One email to all vendors exposes every PO | One `deliver()` path sends one PO to one vendor |
| No record of who received what | Every attempt is stored with status, timestamp and detail |
| A bad vendor email breaks the whole run | Failed POs are isolated and can be retried after fixing |
| Quotes collected by scattered email threads | RFQs create one request per vendor with its own tracking row |
| No idea what the vendor will actually see | Live preview shows the exact email before sending |

---

## Run it

**Option A — quick server (works right now)**

```powershell
cd C:\laragon\www\BGT
php seed.php                 # reset demo data (75 POs, 38 vendors)
php -S 127.0.0.1:8099 -t public
```

Open <http://127.0.0.1:8099>

**Option B — Laragon vhost**

Point a vhost's document root at `C:\laragon\www\BGT\public` (not at `BGT`). Then the app is served at `bgt.test` or whatever host name you choose.

**Sign in**

| | |
|---|---|
| Email | `admin@bgt.local` |
| Password | `BgtDemo!2026` |

Run `php seed.php` at any time to return the demo to a clean state.

### Database: SQLite by default, MySQL when needed

No setup is required for a demo — data lives in `storage/bgt.sqlite`. For a shared server, point the app at MySQL with environment variables (the schema and default settings are created automatically on first connection):

```text
BGT_DB_DRIVER=mysql
BGT_DB_HOST=127.0.0.1
BGT_DB_PORT=3306
BGT_DB_NAME=bgt
BGT_DB_USER=bgt
BGT_DB_PASS=secret
```

All queries use portable PDO SQL; `php tests/run.php` passes on both engines (see the MySQL test command below). `php seed.php` resets whichever database is configured — **never run it against a production database**. Settings → Current system status shows the active database. The included `Dockerfile` installs `pdo_mysql` alongside SQLite.

---

## Check it works

```powershell
php tests\run.php                       # 102 checks: matching, PDF/OCR, delivery, retry, RFQ, replies, scoring, sign-off, XLSX
php tools\ocr_check.php                 # is OCR found, and can it read the scanned sample?
php tools\make_samples.php              # rebuild the sample pack
```

The same suite also runs against **MySQL** (the named test database is wiped):

```powershell
$env:BGT_TEST_MYSQL='1'; $env:BGT_TEST_MYSQL_DB='bgt_test'; php tests\run.php
```

Or with Composer scripts: `composer test`, `composer samples`, `composer serve`, `composer seed`.

The sample pack (`samples/`) has text-based POs **and one scanned PO that only OCR can read** — upload them through *New batch* to see both paths work. It also includes demo supplier reply `.eml` files for the reply inbox.

---

## The demo in one line

Log in → **Batch 2026-041** → **Send remaining (73)** → watch 71 deliver, 2 fail → open **Vendors**, fix `BGT-V0031` → back to the batch → **Retry failed (2)** → 2 recovered.

Then open **RFQs** → choose a title and category → write a formatted message → watch the preview update → **Create RFQ** → review the vendor list → **Send all waiting**.

Then open **Reply inbox** → **Check mailbox** → Delta Marine's reply is captured and drafted → review and confirm it → **Price analysis** → check the comparison, recommend a vendor and sign → have a different person approve → **Export Excel** or **Print / PDF**.

That arc — *fail, fix, retry, recover* — is the thing Power Automate could not do. Full script in [`docs/GUIDE.md`](docs/GUIDE.md).

---

## What is in this folder

```text
BGT/
├── public/          ← the only web-exposed folder (document root)
│   ├── index.php        overview / dashboard
│   ├── login.php        sign in
│   ├── vendors.php      vendor master (add, edit, CSV import)
│   ├── batch-new.php    upload + match preview
│   ├── batch.php        batch status, send, retry, export
│   ├── po.php           one PO: details, history, extracted text
│   ├── rfqs.php         RFQ list + rich-text RFQ builder with live preview
│   ├── rfq.php          one RFQ: details, email preview, recipients, send/retry
│   ├── rfq-inbox.php    reply capture (mailbox check, .eml upload, manual, assignment)
│   ├── rfq-reply.php    one captured reply + attachments + assignment
│   ├── rfq-quote.php    editable quote review / confirm / reopen
│   ├── rfq-analysis.php price analysis sheet + recommendation/approval sign-off
│   ├── rfq-export.php   Excel (.xlsx) export endpoint
│   ├── rfq-file.php     safe attachment download
│   ├── help.php         in-app help centre (what every screen does)
│   ├── settings.php     mail, mailbox capture, scoring, sign-off, reading, account
│   ├── download.php     PDF and CSV delivery log
│   └── assets/          stylesheet, script, BGT logo, help audio
├── app/             ← not web-exposed
│   ├── bootstrap.php    config, helpers, layout
│   ├── db.php           portable SQLite / MySQL schema + settings
│   ├── auth.php         login, session guard
│   ├── pdf.php          PDF text extraction + demo PDF writer
│   ├── mailer.php       delivery (log driver / SMTP driver)
│   ├── match.php        ⭐ delivery + RFQ email/send functions
│   ├── replies.php      mailbox capture, .eml/MIME parser, attachments, matching
│   ├── quote_parse.php  best-effort quote text & line-item extraction
│   ├── quotes.php       quote draft/confirm/reopen logic
│   ├── analysis.php     scoring, ranking, item matrix, sign-off rules
│   ├── quote_export.php Excel sheet builders for the analysis
│   ├── xlsx.php         spreadsheet reader
│   └── xlsx_writer.php  dependency-free .xlsx writer (PharData ZIP)
├── storage/         ← not web-exposed
│   ├── bgt.sqlite       the SQLite database (one file, copy = backup)
│   ├── pos/             the uploaded PDFs
│   ├── outbox/          demo-mode emails (.eml, open in any mail client)
│   ├── inbox/           demo reply drop folder (+ processed/)
│   └── quotes/          stored reply attachments
├── docs/
│   ├── screenshots/     UI previews used in this README
│   ├── po-foundation.md how POs work worldwide (the context document)
│   ├── FLOW.md          does it solve it + program officer runbook
│   ├── ARCHITECTURE.md  how the system is built and why
│   ├── GUIDE.md         how to run the demo and use every screen
│   ├── vendors-template.csv
│   └── manifest-template.csv
├── samples/         fake but real PDFs (incl. a scanned one) + CSV templates
├── public/demo/     narrated walkthrough videos (mp4), subtitles (vtt/srt), thumbnails
├── tests/run.php    dependency-free test suite
├── tools/           make_samples.php · ocr_check.php · build_audio.php · build_*_walkthrough.py
├── seed.php         reset + create the demo company
└── README.md        this file
```

---

## Where to read what

The app explains itself. Click **Help & guide** in the sidebar — every screen is documented in the same shape:

**What it is → what you do there → a worked example.**

Every numbered topic has a **spoken audio guide** (press *Listen*) and there are **three narrated, captioned video walkthroughs**: PO desk, sending RFQs, and RFQ replies & price analysis. Two “7 clicks” quick tours walk through both demo flows.

Every screen also has a **“What is this? →”** link in its top-right corner that jumps to that exact section.

---

## Let other people use it (temporary hosting)

**On your network (safest, zero setup)**

```powershell
php -S 0.0.0.0:8099 -t public
ipconfig | findstr IPv4        # share http://<your-ip>:8099
```

Anyone on the same Wi-Fi/office network can open that address, log in, and use it. Windows Firewall may ask once — allow it for Private networks.

**From anywhere (public link)**

Use a tunnel — no hosting account, no deployment:

```powershell
# if installed
cloudflared tunnel --url http://localhost:8099
# or
ngrok http 8099
```

You get an `https://…` link that works for a few hours. **Only put the seeded demo data behind a public link.** Never expose real vendor emails or real POs this way.

**Persisting a demo on shared hosting**

Copy the folder, point the domain at `public/`, ensure PHP 8.2+ with `pdo_sqlite`. `storage/` must sit outside the document root — that is already how this is laid out.

**One-click deploy on Render (free plan)**

`Dockerfile` and `render.yaml` are included, so the repo can be deployed as-is:

1. Sign in at [render.com](https://render.com) with your GitHub account.
2. **New → Blueprint**, pick this repository, apply.
3. Render builds the Docker image and gives you an `https://bgt-po-desk.onrender.com` link.

The database is seeded with demo data on first boot, and the free plan sleeps after a while of inactivity (the first visit is then slow). Data added in the demo is lost on redeploy.

---

## Design decisions (the KISS / DRY part)

| Decision | Why |
|---|---|
| **One `deliver()` function** | First run, retry, and resend all call the same code. There is no second path to drift. |
| **One RFQ send path** | Bulk send, single send and resend all go through `rfq_send()` and share the same per-vendor record. |
| **One status column per recipient** | `pending → sent / failed` lives in the data, not in a flow. |
| **One vendor master** | Vendor identity, email and categories exist in exactly one place. |
| **Nothing sends on a guess** | An unmatched PO becomes a row a human can fix, never an email. |
| **Automation + human review** | Reply extraction drafts quotes; a buyer must confirm every quote before it is scored. |
| **No automatic award or PO** | Approval records a signed decision only — the normal PO process continues separately. |
| **Portable database layer** | SQLite by default; the same schema, helpers and tests run on MySQL. |
| **Sanitised rich text** | RFQ messages keep only safe formatting tags; attributes and scripts are stripped on both input and output. |
| **Values-only Excel export** | `.xlsx` writer writes inline strings/numbers (no formulas), avoiding formula injection from supplier text. |
| **Log mail driver by default** | The demo can never accidentally email a real supplier. Mailbox capture only reads. |

---

## Going live — checklist

1. Open **Settings** and change the admin password.
2. In **Settings → Email delivery**, set the sender address and switch to **Live SMTP**, fill the server details, and press **Send test**.
3. Configure SPF/DKIM on the sending domain, or deliver through Microsoft Graph from the company mailbox.
4. Load the real vendor master (Vendors → CSV: `code, name, email, category`; template in `docs/`). Categories power RFQ targeting.
5. In **Settings → Mailbox capture**, choose **IMAP** (or keep the drop folder/manual mode), fill the company mailbox details and press **Save & test connection**. Gmail needs an App Password; Outlook/Microsoft 365 needs IMAP/basic auth enabled by the tenant admin. Capture only reads replies.
6. In **Settings → Price analysis & sign-off**, review the scoring weights, company name, default recommender and approver names/titles.
7. In **Settings → Document reading**, tune the PO / vendor patterns against a real redacted PO using the try-it box.
8. Install Tesseract + pdftoppm on the server if scanned POs are expected (Settings shows whether OCR is available).
9. For shared production use, configure MySQL (`BGT_DB_DRIVER=mysql` + credentials) and back up the database and `storage/`.
10. Serve over HTTPS.
11. Keep `storage/` out of the web root.

---

## Honest limits

- **Scanned PDFs need OCR.** When Tesseract and pdftoppm are installed, the app reads scans automatically (Settings shows whether OCR is available). Without them, a scanned PO returns no text and lands in `unmatched`. That is deliberate: the system refuses to guess a vendor from a document it cannot read.
- **Email can still be forwarded.** This narrows the leak from *every vendor* to *the intended vendor*. It does not seal the channel. A vendor portal is the permanent fix (phase 2).
- **Sending is synchronous.** 75 emails in one request is fine for SMTP; at 500+ move the send loop to a CLI worker.
- **Quote extraction is best-effort.** Supplier formats vary, so figures are drafted for human review and never auto-awarded. Scanned attachments need OCR (or manual entry); messy tables may need correction on the quote form.
- **Live IMAP uses basic LOGIN.** Gmail requires an App Password; Outlook/Microsoft 365 may block IMAP/basic auth by tenant policy. The demo drop folder and manual capture work without any mailbox.
- **Mixed currencies are flagged, not converted.** Price is scored within each currency and the lowest-price flag is withheld across currencies.
- **Scoring defaults are generic** (price/delivery/response/payment/financial weights) until real company rules are agreed; weights and sign-off defaults are configurable in Settings.
- **Production MySQL still needs provisioning.** Local MySQL 8.0 passes the same test suite, but production credentials/hosting are a deployment step; `seed.php` wipes the configured database.
- **No amendments/cancellations yet.** A revised PO would need a revision field before this is production-safe for variation-heavy suppliers.
- **Demo data is fake.** `*.example` addresses, invented vendor names, synthetic totals. Never contact real suppliers without approval.

---

## Where the thinking lives

- [`docs/po-foundation.md`](docs/po-foundation.md) — what a PO is, who touches it, how the world handles it, and why the confidentiality failure matters.
- [`docs/GUIDE.md`](docs/GUIDE.md) — the click-by-click demo script and screen-by-screen usage guide.
- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) — how the app is wired and the decisions behind it.
- [`docs/FLOW.md`](docs/FLOW.md) — the operational runbook.
