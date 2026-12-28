# Using BGT PO Desk

Operator guide and demo script. Keep this open while you present.

> **Shortcut:** the app has its own help centre at **Help & guide** in the sidebar (`help.php`).
> It explains every screen with a worked example, and each screen has a **"What is this? →"** link
> that jumps straight to the right section. This file is the presenter's version.

---

## Before you start

```powershell
cd C:\laragon\www\BGT
php seed.php                              # clean demo: 75 POs, 38 vendors
php -S 127.0.0.1:8099 -t public           # or 0.0.0.0:8099 to share on the network
```

Open <http://127.0.0.1:8099> and sign in:

| | |
|---|---|
| Email | `admin@bgt.local` |
| Password | `BgtDemo!2026` |

> If the port is busy, change `8099` to any free number (8000, 8080, 9000…).

---

## The screens

### 1. Overview

Counters across every batch: purchase orders, delivered, failed, needs matching. Below that, the batch list with a progress bar.

**What it answers:** "Where do we stand right now, without opening anything?"

### 2. New batch

1. Give the batch a label.
2. *(Optional but recommended)* attach a **manifest CSV** — columns `po_no, vendor_code`. When present it overrides what the system reads from the page.
3. Choose the PO PDFs.
4. **Read files and preview** — nothing is sent at this point.

The preview lists every file with its PO number, the vendor code found, and the vendor it resolved to. Each row has a dropdown so a human can correct a match before anything is created.

- **Matched rows** → `ready`
- **Unmatched rows** → kept, never sent, labelled with the reason ("no vendor code found", "vendor not in master", "duplicate PO number")

Press **Create batch** to commit. You land on the batch screen.

### 3. Batch

The control room.

| Element | Meaning |
|---|---|
| Progress bar | delivered / failed / unmatched / waiting, at a glance |
| **Send remaining (n)** | runs the pending rows through `deliver()` |
| **Retry failed (n)** | runs only the failed rows through the *same* `deliver()` |
| **Export delivery log** | CSV: PO, file, vendor, email, status, attempts, sent time, error |
| Row status | `pending`, `sent`, `failed`, `unmatched` |
| **Resend** | deliberate duplicate; asks for confirmation |
| Tries | how many times that PO has been attempted — proof the retry is bounded |

### 4. PO detail

Everything about one document: vendor, recipient, attempts, delivery history (every attempt with its reason), and **what the system actually read from the PDF**.

That last panel is the honest one. If a file is a scan, it says so instead of inventing a vendor.

### 5. Vendors

The single source of truth for who receives what.

- **Add / edit** — code, name, email, category, active flag
- **Import CSV** — `code, name, email, category`; existing codes update, new ones are added
- **Deactivate** — keeps history, stops new deliveries

Deactivating a vendor does **not** change POs already sent. Their log stays intact.

### 6. RFQ response & price analysis

**RFQs → Reply inbox → quote review → Price analysis → sign-off.**

- **RFQs** — create a request, choose vendors, preview and send from the queue. Each RFQ shows replied / awaiting counts and draft vs confirmed quotes.
- **Reply inbox** — press **Check mailbox** (demo drop folder or IMAP), upload a `.eml`, or paste a reply manually. Replies are matched by `In-Reply-To`, sender, subject reference, or assigned by hand. Attachments are stored and read.
- **Quote review** — extraction drafts a quote; check confidence and notes, fix fields and line items, set the manual 1–5 financial rating, then **Save & confirm quote**. Drafts stay out of final scoring until confirmed.
- **Price analysis** — response counts, weighted vendor scores, lowest-price and best-score highlights, line-item matrix, mixed-currency warnings, activity log, **Print / PDF** and **Export Excel**.
- **Sign-off** — recommending officer signs with their full name; a different person approves or declines. Approval is a decision record only — no award or PO is automatic.

Demo: after `php seed.php`, open **Reply inbox → Check mailbox** to capture Delta Marine's waiting `.eml` as a draft quote, then review it on **Price analysis** for RFQ #1.

Narrated video with captions: `public/demo/analysis-walkthrough.mp4` (also on **Help & guide**).

---

## The six-minute demo

Say the problem out loud first. Then prove the fix.

**0:00 — The problem (20 seconds)**

> "Procurement sends one email with 75 purchase order PDFs to 38 vendors. Each vendor is told to find their own. So every vendor can read every other vendor's contract — prices, volumes, terms. Some of those vendors bid against each other on the same tender. A PO is a contract, so that is a confidentiality breach, not a filing mistake."

**0:30 — The scale (10 seconds)**

> "75 documents, 38 recipients: that is 2,850 copies of contract documents in circulation. It should have been 75."

**0:45 — The old attempt (20 seconds)**

> "Power Automate was tried. It matched vendor numbers and sent, but it could not tell you what failed — the status lived inside the flow, so a failed lookup simply disappeared. That is the design mistake this fixes."

**1:05 — The app (15 seconds)**

Open **Overview**. Point at the counters.

> "Every PO in one place, with one status each."

**1:20 — Send (60 seconds)**

Open **Batch 2026-041**. Point at the bar: 73 waiting.

> "One PO, one vendor. Press send."

Click **Send remaining (73)**.

> "71 delivered. 2 failed. Not zero, not 'all good' — two real failures you can see."

**2:20 — Find the failure (40 seconds)**

Click a failed row → **PO detail**.

> "Vendor V0031 has a malformed email address. The system refused to send and said exactly why. And here is every attempt, timestamped."

**3:00 — Fix and retry (60 seconds)**

Go to **Vendors**, edit `BGT-V0031`, correct the email. Back to the batch → **Retry failed (2)**.

> "Two recovered. Same function, same log. The failure did not vanish — it was a row, so it could be fixed and re-run."

**4:00 — The proof (40 seconds)**

Click **Export delivery log**.

> "This is the receipt: which PO, to which address, when, how many attempts, what error. If someone asks who received PO-2026-0423, we answer in one second."

Optionally open `storage/outbox/` and open an `.eml` in a mail client.

> "In demo mode the email is captured here instead of leaving the building. The content, the recipient and the attachment are real."

**4:40 — The hard part (40 seconds)**

Open **New batch**, upload a PO, show the preview, and point at the unmatched rows.

> "This is where every competitor solution lies to you. The system will not guess which vendor a scanned or ambiguous PDF belongs to. It stops, shows you why, and waits for a human. A wrong delivery is worse than a late one."

**5:20 — Close**

> "One PO reaches one vendor. Every delivery is logged. Failures are fixable. And when we are ready, the same vendor master can drive a portal instead of email — the security model does not change."

---

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| "That email and password do not match" | Demo data was reset or typed differently | Re-run `php seed.php`; password `BgtDemo!2026` |
| Port already in use | Another PHP server running | Use a different port, or stop the old one |
| "Could not connect" / blank page | Server not running | Run the `php -S` command again in the project folder |
| A PO shows `unmatched` | No vendor code readable, or code not in the master | Add the vendor, then re-upload or correct the row |
| Delivery says "Vendor email is not valid" | Typo in the vendor record | Fix it in **Vendors**, then **Retry failed** |
| No emails in `storage/outbox` | Nothing has been sent yet, or SMTP driver is on | Send from the batch screen; check the `mail_driver` setting |
| Everything reset unexpectedly | `seed.php` was run | Expected — it wipes and recreates the demo |

---

## Changing settings

Use **Settings** in the sidebar:

| Section | What you can change |
|---|---|
| Email delivery | Demo (outbox) or live SMTP, sender address, server details, send a test email |
| Mailbox capture | Manual, demo drop folder, or IMAP (Gmail / Outlook presets, custom host/port/security, folder, mark seen, save & test connection) |
| Price analysis & sign-off | Scoring weights (price, delivery, response, payment, financial), default currency, company name, footer note, default recommender/approver names and titles |
| Document reading | pdftotext, Tesseract / pdftoppm for OCR, OCR page limit, PO and vendor patterns (with a try-it box) |
| Account | Your password |
| Login page | Whether the demo credentials are shown, plus current system status (mail, capture, PDF/OCR, SQLite/MySQL database) |

The underlying values live in the `settings` table (SQLite at `storage/bgt.sqlite`, or the configured MySQL database). The two regex patterns are the tuning knobs for real documents: paste a redacted PO's text into the try-it box and adjust until it finds the right PO number and vendor code.

---

## Reset for the next audience

```powershell
php seed.php
```

Wipes the configured database, the PDFs, the outbox, captured replies/attachments and the demo inbox, then rebuilds the 75-PO demo batch and the demo RFQ with replies/quotes. Takes about a second. **Never run it against a production MySQL database.**

---

## What the demo deliberately does not pretend

- It does not send to real vendors.
- It does not OCR scanned documents.
- It does not hide its own failures — that is the point.
- It does not claim email is a sealed channel. It narrows the audience; a portal closes it.
