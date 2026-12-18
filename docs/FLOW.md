# Does it solve the voice note? — the flow

## The problem, in one line

One email carries 75 purchase orders to 38 vendors, so every vendor can read every other vendor's contract.

## The solution, in one line

Each PO is matched to one vendor, delivered alone, and every delivery is recorded so failures can be retried.

---

## Flowchart

```mermaid
flowchart TD
    A[Procurement has PO PDFs] --> B[Program officer uploads the batch]
    B --> C{Manifest CSV available?}
    C -- yes --> D[Use PO no → vendor code from manifest]
    C -- no --> E[Read each PDF: PO number + vendor code]
    D --> F[Look up vendor in the vendor master]
    E --> F
    F --> G{Vendor found?}
    G -- no --> H[UNMATCHED<br/>nothing is sent<br/>queued for a human]
    H --> I[Add / correct vendor in master]
    I --> F
    G -- yes --> J[Preview: every match visible<br/>a human can correct any row]
    J --> K[Create batch]
    K --> L[Send remaining<br/>ONE email per vendor, only their PO]
    L --> M{Delivery result}
    M -- success --> N[SENT<br/>recorded in the delivery log]
    M -- failure --> O[FAILED<br/>reason recorded]
    O --> P[Fix the cause<br/>e.g. wrong vendor email]
    P --> L
    N --> Q[Export delivery log CSV<br/>the receipt]
```

## Before and after

| | Before | After |
|---|---|---|
| Emails sent | 1 | 1 per vendor |
| Documents in circulation | 75 × 38 = **2,850** | **75** |
| Vendor sees | everyone's contracts | only their own |
| Failure handling | invisible, cannot revisit | a row you can fix and retry |
| Proof | none | per-PO log with timestamps |

## The four states

| State | Meaning | What to do |
|---|---|---|
| `pending` | matched, not sent | press Send |
| `unmatched` | no vendor identified, nothing sent | fix the vendor master, re-run |
| `failed` | tried and could not deliver | fix the cause, press Retry |
| `sent` | delivered and recorded | nothing |

---

# Program officer runbook

The operator's job, from arriving at the desk to having a receipt.

## First day (one-time setup)

1. **Load the vendor master.** Vendors → import CSV with `code, name, email, category`.
   Every vendor code that appears on a PO must exist here, or that PO cannot send.
2. **Check the sender.** The `mail_from` address is the mailbox POs will come from.
3. **Confirm who can release a batch.** Decide before the first send.

## Every batch

1. **Collect the files.** PO PDFs from procurement. Ask for the ERP manifest if one exists.
2. **Upload.** New batch → label it (e.g. `Batch 2026-041`) → attach manifest if you have it → choose the PDFs → *Read files and preview*.
3. **Check the matches.** Every row shows the PO, the code read, and the vendor. Correct wrong rows with the dropdown. Leave unknown rows unmatched.
4. **Create the batch.**
5. **Send remaining.** One PO goes to one vendor. Watch the result line.
6. **Handle failures.**
   - `failed` → open the PO → read the reason → fix (usually the vendor email) → *Retry failed*.
   - `unmatched` → add the vendor, then re-upload those files.
7. **Export the delivery log.** Keep the CSV. It is the answer to "who received PO-XXXX?".
8. **Reset the demo** (only in demo): `php seed.php`.

## End of the run

Every PO is in exactly one state: `sent` or still visible as `failed` / `unmatched`.
Nothing is silently dropped, and nothing was sent to the wrong vendor.
