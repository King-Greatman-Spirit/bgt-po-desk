# Purchase Orders: How They Work — and What That Means for Us

**Status:** Foundation document · v1 · December 2026
**Purpose:** one shared understanding of POs, so the distribution system we build is designed from facts, not assumptions.
**Read this if:** you are building it, approving it, or presenting it.

---

## 0. The five lines for a meeting

> A purchase order is a contract. It says *what* we are buying, *from whom*, at *what price*. It is confidential commercial information, not a memo. Today procurement puts 75 of them in one email and sends that email to every vendor — so each vendor can read everyone else's contract. We are going to make sure **one PO reaches one vendor**, and that we can prove it did.

---

## 1. What a PO actually is

A **purchase order** is the buyer's written offer to buy a stated quantity of goods or services, at a stated price, from a named supplier, on stated terms. When the supplier accepts — by signing, acknowledging, or simply delivering — it becomes the binding record of that transaction, normally governed by the master supply agreement behind it.

Three consequences follow, and every one of them matters to us:

| # | Consequence | Why it matters here |
|---|---|---|
| 1 | **It is a contract, not an internal memo** | Mishandling it is not a filing error; it is a contractual and reputational exposure. |
| 2 | **It contains commercially sensitive data** — prices, volumes, discounts, delivery terms | A competitor reading it learns your cost base and your supplier's pricing. |
| 3 | **It must be provable** — who sent it, to whom, when, and which version | "We think we emailed it" is not a defence. A log is. |

That is the whole legal foundation. Everything else in this document is process built on top of it.

---

## 2. Where a PO sits: procure-to-pay

Nearly every organisation on earth runs some version of this eight-step chain. The PO is the hinge — the point where intent becomes a commitment.

| # | Step | Who owns it | Artefact |
|---|---|---|---|
| 1 | Someone needs something | Requester | Purchase requisition |
| 2 | Approved and budgeted | Budget holder / finance | Approved requisition |
| 3 | Supplier chosen | Procurement | RFQ / tender / quote comparison |
| 4 | **Commitment made** | **Procurement / authorised buyer** | **Purchase order** |
| 5 | Goods or service delivered | Stores / requester | Goods received note (GRN) |
| 6 | Supplier bills us | Accounts payable | Supplier invoice |
| 7 | **Three-way match** | AP | PO = GRN = invoice |
| 8 | Paid | Treasury | Payment |

The rule that governs the whole chain is **"no PO, no pay."** If there is no approved PO behind an invoice, AP has nothing to match against, and the payment should not happen. This is why PO discipline is a financial control, not just admin.

### The step nobody automates

Steps 6–8 are heavily regulated and heavily automated — e-invoicing mandates exist precisely for them. **Step 4 is not.** There is no global law telling you how to *deliver* a purchase order to a supplier. That gap is exactly where our problem lives.

---

## 3. Anatomy of a PO

**Header** — one per order
`PO number` · `PO date` · `buyer legal entity` · `supplier name, code and address` · `currency` · `payment terms` · `delivery terms (Incoterms)` · `ship-to address` · `required-by date` · `buyer contact` · `authorised signature` · `terms & conditions reference`

**Lines** — one per item
`line no` · `item code / description` · `quantity` · `unit of measure` · `unit price` · `line total` · `tax code` · `delivery date`

**Trailer**
`subtotal` · `tax` · `freight` · `total` · `notes`

Two rules that are universal and non-negotiable:

- **The PO number is unique and never reused.** Reusing numbers destroys the audit trail and breaks the match.
- **A change is a new revision, not a new number.** Amendments are versioned (`PO-1042 Rev 2`) so the invoice still matches the original commitment.

---

## 4. Types of PO

| Type | What it is | Typical use |
|---|---|---|
| **Standard** | One order, one delivery, one fixed scope | Most purchases |
| **Blanket / standing** | A ceiling and a price list, drawn down over a period | Consumables, repeat items |
| **Contract** | Committed volume or value over a term, released by call-offs | Long-term supply |
| **Planned / scheduled** | A forecast converted into dated releases | Manufacturing, distribution |
| **Service order** | A PO for work, not goods, often with milestones | Consultancy, maintenance |
| **Consignment** | Stock sits with you, invoiced only on use | Spare parts, medical |

A batch of 75 PDFs can easily contain three of these types at once. Any matching logic must survive that.

---

## 5. How POs travel: the four channels

From most to least mature. Almost every organisation is a mix, not a choice.

| Channel | How it works | Where you see it |
|---|---|---|
| **System to system** | ERP sends structured data: EDI `850` (order) → `855` (acknowledgement) → `856` (despatch) → `810` (invoice) → `997` (receipt). International equivalent: UN/EDIFACT `ORDERS`. | US and European manufacturing, retail, logistics |
| **Network / platform** | Documents exchanged as structured data over a regulated network — Peppol, or a national platform (Italy SdI, Poland KSeF, France's approved platforms, Nigeria's NRS MBS). | Europe, and increasingly Africa and the Middle East |
| **Supplier portal** | The vendor logs in and sees only their own orders — SAP Ariba, Coupa, Oracle, Jaggaer, or a homegrown portal. | Large corporates |
| **PDF by email** | A person exports PDFs and emails them, one at a time or in batches. | **Most of the world's small and mid-sized business — and us** |

Note the direction of travel: **buyers are being pushed to structured data for invoices, while POs are still routinely handled by hand.** That asymmetry is why PO distribution is a live problem almost everywhere, not just here.

---

## 6. The world map, as at December 2026

The mandates below are **invoice** mandates. None of them tells you how to distribute a *purchase order*.

| Region | State of play |
|---|---|
| **EU** | ViDA (Directive 2025/516) makes structured e-invoicing the default for intra-EU B2B from **1 July 2030**; member states may mandate domestic e-invoicing now. Country rollouts vary: Italy (2019), Romania, Belgium, Croatia, Poland, Greece live; Germany receiving since 2025, issuing from 2027 (large) / 2028 (all); France via approved platforms since Sept 2026, SMEs from Sept 2027; Spain from Oct 2027 by size. |
| **UK** | VAT invoices to become e-invoices from **April 2029**, on Peppol. |
| **Nigeria** | NRS **Merchant Buyer Solution** (formerly FIRS), Peppol BIS Billing 3.0, IRN + QR + digital signature. Large taxpayers (≥ ₦5bn) live since Nov 2025, compliance deadline 31 Jul 2026; medium (₦1bn–₦5bn) from 1 Jul 2026; emerging (< ₦1bn) from 1 Jul 2027. |
| **Middle East** | UAE phased B2B e-invoicing from Jan 2027 (revenue ≥ AED 50m first). |
| **US / Canada** | No federal B2B e-invoicing mandate. EDI and portals dominate; PDF still normal. |
| **Asia-Pacific** | Fragmented: India GST e-invoicing by turnover, China's fully digital invoices, Singapore's InvoiceNow on Peppol, Japan's qualified invoice system. |
| **Latin America** | The pioneers — Brazil, Mexico, Chile, Peru have run clearance e-invoicing for over a decade. |

**Take-away for us:** Nigeria's regulation governs invoices, not purchase orders. Sending a PO as a PDF is *legal*. The problem Mr Ola raised is **confidentiality**, not compliance — and a confidentiality failure can cost more, faster, than a compliance one.

---

## 7. The money trail

```
requisition ─ approved ─ PO ─┬─ goods received (GRN) ─┐
                             │                          ├─ 3-way match ─ payment
                             └─ supplier invoice ──────┘
```

If the match fails, one of three things is wrong: no valid PO, no proof of delivery, or the invoice does not match the order. Chasing that after the fact is where AP teams lose their weeks.

---

## 8. Controls that exist around a PO

These are the controls auditors expect. They are also the vocabulary our system must respect.

| Control | What it means |
|---|---|
| **Approval thresholds** | Spend above a limit needs a named approver at the right level. |
| **Segregation of duties** | The person who raises a PO is not the person who approves it, and neither pays it. |
| **Versioning** | Amendments create revisions; history is preserved. |
| **Cancellation** | A cancelled PO is recorded as cancelled, never silently deleted. |
| **Audit trail** | Who did what, when, and to which version. |
| **Supplier master** | One record per supplier, with a unique supplier code. |

---

## 9. Why batching POs by email is a breach

This is the heart of the matter, stated plainly.

When 75 POs go out in one email to every vendor:

1. **Every vendor receives every other vendor's contract.** Price, volume, discount, payment terms — all of it.
2. **Bidders in the same tender can see each other's winning terms.** That is a competition problem, and in a tender it can look like collusion even when there is none.
3. **Suppliers can see what you pay their competitors.** Your negotiating position leaks with every batch.
4. **It breaches the confidentiality clause** most supply agreements already contain.
5. **There is no record** of who received which document, so you cannot tell how far it spread.

The fix is not a better email etiquette note. It is a rule enforced by the system: **one PO, one vendor, one delivery, one receipt.**

---

## 10. Case study — the batch that went wrong

A realistic reconstruction of the situation in the voice note.

```
Batch 2026-041
  75 purchase orders
  38 different vendors
  22 vendors appear on 2 or more POs
  3 vendors bid against each other on tender RFQ-118

What actually happened
  Procurement exported all 75 PDFs
  → attached them to ONE email
  → sent it to all 38 vendor addresses
  → 2,850 contract documents now sitting in 38 inboxes
  → each vendor should have received 1–2

What should have happened
  38 separate emails
  → 75 documents delivered in total
  → each vendor sees only their own PO
  → each delivery logged: vendor, PO, time, status
```

**The metric to present:** 2,850 exposures became 75. Every vendor went from seeing 75 contracts to seeing their own 1–2. And for the first time, there is a receipt for each one.

The Power Automate attempt was the right idea and failed for one specific reason: **the status lived in the automation flow instead of in the data.** When a lookup failed, the flow forgot about it. When status is a database row, a failure is a row you can find, fix and re-run.

---

## 11. What this means for the system

Each requirement traces to a fact above. Nothing here is invented.

| Fact from this document | Requirement |
|---|---|
| A PO is a contract (§1) | Never send a PO to a vendor it is not addressed to. |
| The PO carries sensitive pricing (§1, §9) | Default to the minimum disclosure: one PO per vendor, nothing else attached. |
| Proof matters (§1, §8) | Immutable per-PO delivery log: vendor, email, timestamp, status. |
| PO numbers are unique and never reused (§3) | Use the PO number as the matching key, and enforce it unique. |
| Amendments create revisions (§3) | Treat a revision as the same PO — do not double-send it. |
| A batch contains mixed PO types (§4) | Matching must not assume one layout; keep a manual override for exceptions. |
| "No PO, no pay" (§2) | If a PO cannot be matched to a known vendor, it does not send — it queues. |
| Supplier master is a control (§8) | One vendor table is the only source of vendor identity and email. |
| Mandates cover invoices, not POs (§6) | No regulatory constraint blocks this design. |
| Emails can be forwarded (§9) | Log what we controlled, and state plainly what we do not: forwarding. |

The counter-argument to record honestly: a PDF, once sent, can be forwarded. Email narrows the leak from *everyone* to *the intended vendor* — that is a large, immediate win — but it is not a sealed channel. The permanent fix is a **vendor portal** where the vendor logs in and sees only their own documents. Phase 2.

---

## 12. What to ask procurement (the data request)

Send this as-is. The answers decide the build.

1. **One PO per PDF, or many POs inside one PDF?** (And are any scanned images rather than text?)
2. **What does the vendor code look like** — format, length, where it appears on the page?
3. **Can the ERP export a PO register** (CSV: PO number, vendor code, date, amount) for a batch? This single answer decides whether matching is a lookup or a guess.
4. **What is the vendor master export** — which columns exactly (code, name, email, status)?
5. **How many POs and how many vendors per batch**, typically and at peak?
6. **What email address should the POs come from**, and is that domain configured for bulk sending (SPF/DKIM)?
7. **Who is allowed to release a batch**, and does anything need approval before it goes out?
8. **How are amendments, cancellations and re-issues handled today?**
9. **How long must delivery records be retained?**
10. **Send one redacted real PO and one real vendor list** — nothing can be validated without samples.

---

## 13. Glossary

| Term | Meaning |
|---|---|
| **PO** | Purchase order — the buyer's offer to purchase. |
| **GRN** | Goods received note — proof of delivery. |
| **PR** | Purchase requisition — the internal request before a PO. |
| **RFQ** | Request for quotation — the tender step. |
| **Three-way match** | PO = GRN = invoice. |
| **Incoterms** | Standard delivery terms (who pays freight, who carries risk). |
| **EDIFACT / X12** | The two classic structured B2B message languages. |
| **EDI 850** | The X12 transaction set for a purchase order. |
| **Peppol** | Open network and document standard for structured B2B documents. |
| **e-invoicing** | Legally mandated structured invoicing. |
| **IRN** | Invoice Reference Number issued by a tax platform (Nigeria). |
| **Segregation of duties** | No single person can raise, approve and pay. |

---

*This is the foundation. When the procurement answers arrive in §12, they replace assumptions here — not in a second document.*
