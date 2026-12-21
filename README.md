# BGT PO Desk

**One purchase order → one vendor → one receipt.**

A working PHP/SQLite app for a real procurement problem: **a purchase order must reach exactly one vendor, and we must be able to prove it did.**

Today, procurement emails 75 PO PDFs in one message to 38 vendors — so every vendor can read every other vendor's contract. BGT PO Desk replaces that with a controlled pipeline: upload → match → approve → send → receipt → retry.

No framework, no composer, no build step: PHP 8.2+, SQLite, and a browser.

![Overview](docs/screenshots/overview.png)

| Upload + manifest | Preview before sending |
|---|---|
| ![Upload](docs/screenshots/upload.png) | ![Preview](docs/screenshots/preview.png) |
| **Batch with a receipt per PO** | **Vendor master with categories** |
| ![Batch](docs/screenshots/batch.png) | ![Vendors](docs/screenshots/vendors.png) |
| **One PO: details, document, history** |  |
| ![PO](docs/screenshots/po.png) |  |

▶ *Walkthrough video (with voice-over): `public/demo/bgt-walkthrough.mp4`*

It sits beside the AntsPro Help Center, not inside it.

---

## What is in this folder

```
BGT/
├── public/          ← the only web-exposed folder (document root)
│   ├── index.php        overview / dashboard
│   ├── login.php        sign in
│   ├── vendors.php      vendor master (add, edit, CSV import)
│   ├── batch-new.php    upload + match preview
│   ├── batch.php        batch status, send, retry, export
│   ├── po.php           one PO: details, history, extracted text
│   ├── help.php         in-app help centre (what every screen does)
│   ├── settings.php     mail, reading, account
│   ├── download.php     PDF and CSV delivery log
│   └── assets/          stylesheet, script, BGT logo, help audio
├── app/             ← not web-exposed
│   ├── bootstrap.php    config, helpers, layout
│   ├── db.php           SQLite schema + settings
│   ├── auth.php         login, session guard
│   ├── pdf.php          PDF text extraction + demo PDF writer
│   ├── mailer.php       delivery (log driver / SMTP driver)
│   └── match.php        ⭐ the one delivery function
├── storage/         ← not web-exposed
│   ├── bgt.sqlite       the database (one file, copy = backup)
│   ├── pos/             the uploaded PDFs
│   └── outbox/          demo-mode emails (.eml, open in any mail client)
├── docs/
│   ├── po-foundation.md how POs work worldwide (the context document)
│   ├── FLOW.md          does it solve it + program officer runbook
│   ├── ARCHITECTURE.md  how the system is built and why
│   ├── GUIDE.md         how to run the demo and use every screen
│   ├── vendors-template.csv
│   └── manifest-template.csv
├── samples/         fake but real PDFs (incl. a scanned one) + CSV templates
├── public/demo/     narrated demo video (mp4), subtitles (srt), thumbnail
├── tests/run.php    dependency-free test suite
├── tools/           make_samples.php · ocr_check.php · build_audio.php
├── seed.php         reset + create the demo company
└── README.md        this file
```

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

## Check it works

```powershell
php tests\run.php                       # 21 checks: matching, PDF/OCR, delivery, retry, stats
php tools\ocr_check.php                 # is OCR found, and can it read the scanned sample?
php tools\make_samples.php              # rebuild the sample pack
```

Or with Composer scripts: `composer test`, `composer samples`, `composer serve`.

The sample pack (`samples/`) has text-based POs **and one scanned PO that only OCR can
read** — upload them through *New batch* to see both paths work.

---

## The demo in one line

Log in → **Batch 2026-041** → **Send remaining (73)** → watch 71 deliver, 2 fail → open **Vendors**, fix `BGT-V0031` → back to the batch → **Retry failed (2)** → 2 recovered.

That arc — *fail, fix, retry, recover* — is the thing Power Automate could not do. Full script in [`docs/GUIDE.md`](docs/GUIDE.md).

## Where to read what

The app explains itself. Click **Help & guide** in the sidebar — every screen is documented in the same shape:

**What it is → what you do there → a worked example.**

Every screen also has a **"What is this? →"** link in its top-right corner that jumps to that exact section.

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
| **One status column** | `pending → sent / failed / unmatched`. Status lives in the data, not in a flow. |
| **One vendor master** | Vendor identity and email exist in exactly one table. |
| **Nothing sends on a guess** | An unmatched PO becomes a row a human can fix, never an email. |
| **SQLite** | No server to install. The database is one file that travels with the app. |
| **Log mail driver by default** | The demo can never accidentally email a real supplier. |

---

## Going live — checklist

1. Open **Settings** and change the admin password.
2. In **Settings → Email delivery**, set the sender address and switch to **Live SMTP**, fill the server details, and press **Send test**.
3. Configure SPF/DKIM on the sending domain, or deliver through Microsoft Graph from the company mailbox.
4. Load the real vendor master (Vendors → CSV: `code, name, email, category`; template in `docs/`).
5. In **Settings → Document reading**, tune the PO / vendor patterns against a real redacted PO using the try-it box.
6. Install Tesseract + pdftoppm on the server if scanned POs are expected (Settings shows whether OCR is available).
7. Serve over HTTPS.
8. Keep `storage/` out of the web root and include it in backups.

---

## Honest limits

- **Scanned PDFs need OCR.** When Tesseract and pdftoppm are installed, the app reads scans automatically (Settings shows whether OCR is available). Without them, a scanned PO returns no text and lands in `unmatched`. That is deliberate: the system refuses to guess a vendor from a document it cannot read.
- **Email can still be forwarded.** This narrows the leak from *every vendor* to *the intended vendor*. It does not seal the channel. A vendor portal is the permanent fix (phase 2).
- **Sending is synchronous.** 75 emails in one request is fine for SMTP; at 500+ move the send loop to a CLI worker.
- **No amendments/cancellations yet.** A revised PO would need a revision field before this is production-safe for variation-heavy suppliers.
- **Demo data is fake.** `*.example` addresses, invented vendor names, synthetic totals.

---

## Where the thinking lives

- [`docs/po-foundation.md`](docs/po-foundation.md) — what a PO is, who touches it, how the world handles it, and why the confidentiality failure matters.
- [`docs/GUIDE.md`](docs/GUIDE.md) — the click-by-click demo script and screen-by-screen usage guide.
