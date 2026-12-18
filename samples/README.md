# Sample pack

All data here is fake, but the documents are real PDFs.

## Documents

| File | What it is | How the app reads it |
|---|---|---|
| `PO-2026-0410.pdf` | standard BGT purchase order | text (pdftotext) |
| `PO-2026-0411.pdf` | standard BGT purchase order | text (pdftotext) |
| `PO-2026-0412.pdf` | standard BGT purchase order | text (pdftotext) |
| `PO-2026-0413.pdf` | **scanned** BGT purchase order — image only, no text layer | **OCR only** |
| `REDACTED-PO-8842.pdf` | a different buyer, different layout, prices and supplier name redacted | text; vendor code `SUP-204` |

## Data files

| File | Columns | Used for |
|---|---|---|
| `vendors.csv` | `code, name, email, category` | vendor master import |
| `manifest.csv` | `po_no, vendor_code` | exact PO → vendor matching |

## Try it

1. Sign in and open **Vendors** → import `vendors.csv`.
2. Open **New batch**, attach `manifest.csv` and the four BGT PDFs, press *Read files and preview*.
3. The three text PDFs match directly. `PO-2026-0413` matches only through OCR
   (Settings shows whether Tesseract and pdftoppm were found).
4. Then upload `REDACTED-PO-8842.pdf` alone. It has a different layout and a vendor
   code in a different format (`SUP-204`) — it should still match, and its detail page
   should show the fields it could read while the redacted prices stay unreadable.

The BGT vendor codes also exist in the demo master created by `seed.php`.