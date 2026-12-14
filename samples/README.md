# Sample pack

All data here is fake, but the documents are real PDFs.

| File | What it proves |
|---|---|
| `vendors.csv` | the vendor master import format |
| `manifest.csv` | the PO → vendor manifest format |
| `PO-2026-0410..0412.pdf` | normal, text-based POs |
| `PO-2026-0413.pdf` | a **scanned** PO: an image with no text layer. Only OCR can read it. |

## Try it

1. Sign in, open **Vendors** and import `vendors.csv`.
2. Open **New batch**, attach `manifest.csv` and all four PDFs, press *Read files and preview*.
3. The three text PDFs match directly. `PO-2026-0413` matches only if OCR is available
   (Settings shows whether Tesseract + pdftoppm were found).

The vendor codes also match the demo master created by `seed.php`, so the pack works
without importing anything.