<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();
$user = current_user();

$quoteId = (int) ($_POST['quote_id'] ?? $_GET['id'] ?? 0);
$rfqId = (int) ($_POST['rfq_id'] ?? $_GET['rfq_id'] ?? 0);
$vendorId = (int) ($_POST['vendor_id'] ?? $_GET['vendor_id'] ?? 0);

$quote = $quoteId > 0 ? quote_find($quoteId) : null;
if ($quote) {
    $rfqId = (int) $quote['rfq_id'];
    $vendorId = (int) $quote['vendor_id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if (in_array($action, ['save_draft', 'save_confirm'], true)) {
        $confirm = $action === 'save_confirm';
        $result = quote_save($rfqId, $vendorId, $_POST, (int) $user['id'], $confirm);
        flash(!empty($result['ok']) ? 'success' : 'error', (string) ($result['detail'] ?? 'Saved.'));
        if (!empty($result['ok'])) {
            if ($confirm) {
                redirect('rfq-analysis.php?id=' . $rfqId . '#signoff');
            }
            redirect('rfq-quote.php?id=' . (int) $result['quote_id']);
        }
        redirect($quote ? ('rfq-quote.php?id=' . (int) $quote['id']) : ('rfq-quote.php?rfq_id=' . $rfqId . '&vendor_id=' . $vendorId));
    }

    if ($action === 'reopen' && $quote) {
        $result = quote_reopen((int) $quote['id'], (int) $user['id']);
        flash(!empty($result['ok']) ? 'success' : 'error', (string) $result['detail']);
        redirect('rfq-quote.php?id=' . (int) $quote['id']);
    }

    if ($action === 'reparse' && $quote) {
        $result = quote_reparse_draft((int) $quote['id'], (int) $user['id']);
        flash(!empty($result['ok']) ? 'success' : 'error', (string) ($result['detail'] ?? 'Re-read done.'));
        redirect('rfq-quote.php?id=' . (int) $quote['id']);
    }

    if ($action === 'delete' && $quote) {
        $result = quote_delete((int) $quote['id'], (int) $user['id']);
        flash(!empty($result['ok']) ? 'success' : 'error', (string) $result['detail']);
        redirect('rfq.php?id=' . $rfqId);
    }

    redirect('rfq.php?id=' . $rfqId);
}

/* Load and validate the RFQ + invited vendor. */
$stmt = $pdo->prepare(
    'SELECT rv.id AS rv_id, rv.status AS delivery_status, rv.email AS rv_email, rv.sent_at,
            r.*, v.name AS vendor_name, v.code AS vendor_code, v.email AS vendor_email
       FROM rfq_vendors rv
       JOIN rfqs r ON r.id = rv.rfq_id
       JOIN vendors v ON v.id = rv.vendor_id
      WHERE rv.rfq_id = ? AND rv.vendor_id = ?'
);
$stmt->execute([$rfqId, $vendorId]);
$context = $stmt->fetch();
if (!$context) {
    flash('error', 'That vendor is not invited on this RFQ.');
    redirect('rfqs.php');
}

$items = $quote ? quote_items((int) $quote['id']) : [];
$defaultCurrency = strtoupper(trim((string) setting('analysis_default_currency', 'NGN'))) ?: 'NGN';

$values = [
    'quote_ref'        => $quote ? (string) ($quote['quote_ref'] ?? '') : '',
    'currency'         => $quote ? (string) $quote['currency'] : $defaultCurrency,
    'subtotal'         => $quote && $quote['subtotal'] !== null ? quote_format_number((float) $quote['subtotal']) : '',
    'tax_rate'         => $quote && $quote['tax_rate'] !== null ? quote_format_number((float) $quote['tax_rate']) : '',
    'tax_amount'       => $quote && $quote['tax_amount'] !== null ? quote_format_number((float) $quote['tax_amount']) : '',
    'total'            => $quote && $quote['total'] !== null ? quote_format_number((float) $quote['total']) : '',
    'delivery_days'    => $quote && $quote['delivery_days'] !== null ? (string) (int) $quote['delivery_days'] : '',
    'delivery_text'    => $quote ? (string) ($quote['delivery_text'] ?? '') : '',
    'payment_days'     => $quote && $quote['payment_days'] !== null ? (string) (int) $quote['payment_days'] : '',
    'payment_terms'    => $quote ? (string) ($quote['payment_terms'] ?? '') : '',
    'validity_days'    => $quote && $quote['validity_days'] !== null ? (string) (int) $quote['validity_days'] : '',
    'validity_text'    => $quote ? (string) ($quote['validity_text'] ?? '') : '',
    'financial_rating' => $quote && $quote['financial_rating'] !== null ? (string) (int) $quote['financial_rating'] : '',
    'financial_notes'  => $quote ? (string) ($quote['financial_notes'] ?? '') : '',
    'notes'            => $quote ? (string) ($quote['notes'] ?? '') : '',
    'items_text'       => $quote ? quote_items_to_text($items) : '',
];

$stmt = $pdo->prepare(
    'SELECT id, subject, received_at, from_email, source FROM rfq_replies
      WHERE rfq_id = ? AND vendor_id = ? ORDER BY received_at DESC, id DESC LIMIT 6'
);
$stmt->execute([$rfqId, $vendorId]);
$vendorReplies = $stmt->fetchAll();

$confirmed = $quote && $quote['status'] === 'confirmed';
$confidence = $quote ? (int) $quote['extraction_confidence'] : 0;
$statusClass = $confirmed ? 'confirmed' : ($quote ? 'draft' : 'pending');

page_start(($quote ? 'Quote · ' : 'New quote · ') . $context['vendor_name'], 'rfq', 'quote-review');
?>

<div class="row mb">
    <a class="btn btn-sm" href="rfq.php?id=<?= (int) $rfqId ?>">← RFQ #<?= (int) $rfqId ?></a>
    <a class="btn btn-sm" href="rfq.php?id=<?= (int) $rfqId ?>#vendors">All quotes</a>
    <a class="btn btn-sm btn-primary" href="rfq-analysis.php?id=<?= (int) $rfqId ?>">Price analysis</a>
    <span class="spacer"></span>
    <span class="badge <?= $statusClass ?>"><?= h($quote ? quote_status_label((string) $quote['status']) : 'No quote yet') ?></span>
</div>

<div class="card">
    <div class="card-head">
        <div>
            <h2><?= h($context['vendor_name']) ?> <span class="muted small mono"><?= h($context['vendor_code']) ?></span></h2>
            <div class="muted small">RFQ #<?= (int) $rfqId ?> · <?= h($context['title']) ?></div>
        </div>
        <span class="spacer"></span>
        <?php if ($quote): ?>
            <span class="muted small"><?= h(quote_source_label((string) $quote['source'])) ?></span>
        <?php endif; ?>
    </div>

    <?php if ($quote && $quote['source'] !== 'manual'): ?>
        <div class="extraction-box">
            <div class="row">
                <strong>Extraction confidence</strong>
                <div class="meter" aria-label="Extraction confidence <?= $confidence ?>%"><span style="width:<?= max(0, min(100, $confidence)) ?>%"></span></div>
                <span class="small muted"><?= $confidence ?>%</span>
                <span class="spacer"></span>
                <span class="small muted">Machine-drafted — check every field before confirming.</span>
            </div>
            <?php if (!empty($quote['extraction_notes'])): ?>
                <details class="mt">
                    <summary class="small"><strong>What the extractor read</strong></summary>
                    <pre class="extract"><?= h((string) $quote['extraction_notes']) ?></pre>
                </details>
            <?php endif; ?>
            <?php if (!empty($quote['reply_id'])): ?>
                <div class="small mt"><a href="rfq-reply.php?id=<?= (int) $quote['reply_id'] ?>">Open the reply this was read from →</a></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (!$quote && !$vendorReplies): ?>
        <div class="note note-info">
            No reply from this vendor has been captured yet. You can still enter a quote manually if they sent it another way.
        </div>
    <?php endif; ?>

    <form method="post" class="stack mt" action="rfq-quote.php">
        <?= csrf_field() ?>
        <input type="hidden" name="quote_id" value="<?= $quote ? (int) $quote['id'] : 0 ?>">
        <input type="hidden" name="rfq_id" value="<?= (int) $rfqId ?>">
        <input type="hidden" name="vendor_id" value="<?= (int) $vendorId ?>">

        <div class="grid-3">
            <div class="field">
                <label for="quote_ref">Supplier quote reference</label>
                <input id="quote_ref" name="quote_ref" type="text" maxlength="100" value="<?= h($values['quote_ref']) ?>" placeholder="e.g. Q-2026-118">
            </div>
            <div class="field">
                <label for="currency">Currency</label>
                <input id="currency" name="currency" type="text" maxlength="3" class="mono" value="<?= h($values['currency']) ?>" placeholder="NGN">
                <span class="hint">3-letter code. All quotes on one RFQ should use the same currency for comparison.</span>
            </div>
            <div class="field">
                <label>Stage</label>
                <div class="stage-note">
                    <?php if ($confirmed): ?>
                        <span class="badge confirmed">Confirmed</span>
                        <span class="small muted">Included in scoring. Editing and saving as draft reopens it.</span>
                    <?php elseif ($quote): ?>
                        <span class="badge draft">Draft</span>
                        <span class="small muted">Not yet part of the confirmed comparison.</span>
                    <?php else: ?>
                        <span class="badge pending">New</span>
                        <span class="small muted">Saving creates a draft.</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="section-title">Prices</div>
        <div class="grid-4">
            <div class="field">
                <label for="subtotal">Subtotal</label>
                <input id="subtotal" name="subtotal" type="text" inputmode="decimal" value="<?= h($values['subtotal']) ?>" placeholder="auto from items">
            </div>
            <div class="field">
                <label for="tax_rate">Tax / VAT rate (%)</label>
                <input id="tax_rate" name="tax_rate" type="text" inputmode="decimal" value="<?= h($values['tax_rate']) ?>" placeholder="e.g. 7.5">
            </div>
            <div class="field">
                <label for="tax_amount">Tax / VAT amount</label>
                <input id="tax_amount" name="tax_amount" type="text" inputmode="decimal" value="<?= h($values['tax_amount']) ?>" placeholder="auto from rate">
            </div>
            <div class="field">
                <label for="total">Total (incl. tax)</label>
                <input id="total" name="total" type="text" inputmode="decimal" value="<?= h($values['total']) ?>" placeholder="auto from subtotal + tax">
            </div>
        </div>
        <p class="hint muted small">Leave Subtotal, Tax amount or Total blank to calculate them from the line items and tax rate. Confirm the figures before a quote can be confirmed.</p>

        <div class="section-title">Line items</div>
        <div class="field">
            <label for="items_text">Items — one per line: Description | Qty | Unit | Unit Price | Amount</label>
            <textarea id="items_text" name="items_text" rows="8" class="mono line-items"
                      placeholder="Hydraulic hose 1/2 inch R2 | 100 | m | 12,500.00 | 1,250,000.00"><?= h($values['items_text']) ?></textarea>
            <div class="row">
                <button class="btn btn-sm" type="button" data-add-line="items_text">＋ Add a line</button>
                <span class="hint">Leave Amount blank to calculate Qty × Unit Price. Lines without a description are ignored. Use "/" instead of a pipe inside a description.</span>
            </div>
        </div>

        <div class="section-title">Delivery, payment &amp; validity</div>
        <div class="grid-3">
            <div class="field">
                <label for="delivery_days">Delivery / lead time (days)</label>
                <input id="delivery_days" name="delivery_days" type="text" inputmode="numeric" value="<?= h($values['delivery_days']) ?>" placeholder="e.g. 7">
                <span class="hint">Use 0 for ex-stock / same day.</span>
            </div>
            <div class="field">
                <label for="delivery_text">Delivery wording</label>
                <input id="delivery_text" name="delivery_text" type="text" maxlength="255" value="<?= h($values['delivery_text']) ?>" placeholder="e.g. Delivery: 7 working days">
            </div>
            <div class="field">
                <label for="delivery_preview">What buyers see</label>
                <div class="readonly-box small">
                    <?= $values['delivery_days'] !== '' ? h($values['delivery_days']) . ' day(s)' : 'Delivery time not set' ?>
                    <?php if ($values['delivery_text'] !== ''): ?><div class="muted"><?= h($values['delivery_text']) ?></div><?php endif; ?>
                </div>
            </div>
        </div>
        <div class="grid-3">
            <div class="field">
                <label for="payment_days">Payment terms (days)</label>
                <input id="payment_days" name="payment_days" type="text" inputmode="numeric" value="<?= h($values['payment_days']) ?>" placeholder="e.g. 30">
                <span class="hint">Credit days after invoice. 0 = advance / on delivery. 30+ scores full marks.</span>
            </div>
            <div class="field">
                <label for="payment_terms">Payment wording</label>
                <input id="payment_terms" name="payment_terms" type="text" maxlength="255" value="<?= h($values['payment_terms']) ?>" placeholder="e.g. 30 days from invoice">
            </div>
            <div class="field">
                <label for="validity_days">Quote validity (days)</label>
                <input id="validity_days" name="validity_days" type="text" inputmode="numeric" value="<?= h($values['validity_days']) ?>" placeholder="e.g. 30">
            </div>
        </div>
        <div class="grid-2">
            <div class="field">
                <label for="validity_text">Validity wording</label>
                <input id="validity_text" name="validity_text" type="text" maxlength="255" value="<?= h($values['validity_text']) ?>" placeholder="e.g. Valid until 31 January 2027">
            </div>
            <div class="field">
                <label for="financial_rating">Financial capacity — manual rating (1–5)</label>
                <select id="financial_rating" name="financial_rating">
                    <option value="">Not rated yet (scores 0 for this criterion)</option>
                    <?php foreach ([1 => '1 — Very weak', 2 => '2 — Weak', 3 => '3 — Adequate', 4 => '4 — Strong', 5 => '5 — Excellent'] as $rating => $label): ?>
                        <option value="<?= $rating ?>" <?= $values['financial_rating'] === (string) $rating ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="hint">Based on your own checks (references, capacity, credit standing). The system does not fetch financial data.</span>
            </div>
        </div>
        <div class="field">
            <label for="financial_notes">Financial capacity notes</label>
            <textarea id="financial_notes" name="financial_notes" rows="2" placeholder="What the rating is based on — e.g. bank reference seen, past order capacity."><?= h($values['financial_notes']) ?></textarea>
        </div>
        <div class="field">
            <label for="notes">Reviewer notes / exclusions</label>
            <textarea id="notes" name="notes" rows="3" placeholder="Anything the recommendation sign-off should know, e.g. excludes VAT, delivery to Port Harcourt included."><?= h($values['notes']) ?></textarea>
        </div>

        <div class="row">
            <?php if ($confirmed): ?>
                <button class="btn btn-primary" type="submit" name="action" value="save_confirm">Save &amp; keep confirmed</button>
                <button class="btn" type="submit" name="action" value="save_draft"
                        data-confirm="Save these edits as a draft? The quote leaves the confirmed comparison until you confirm it again.">Save changes &amp; reopen for review</button>
            <?php else: ?>
                <button class="btn btn-primary" type="submit" name="action" value="save_confirm">Save &amp; confirm quote</button>
                <button class="btn" type="submit" name="action" value="save_draft">Save draft</button>
            <?php endif; ?>
        </div>
    </form>

    <?php if ($quote): ?>
        <hr class="soft">
        <div class="row">
            <?php if ($confirmed): ?>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="quote_id" value="<?= (int) $quote['id'] ?>">
                    <input type="hidden" name="action" value="reopen">
                    <button class="btn btn-sm" type="submit" data-confirm="Reopen this confirmed quote for editing? It stays draft until confirmed again.">Reopen for editing</button>
                </form>
            <?php elseif (!empty($quote['reply_id'])): ?>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="quote_id" value="<?= (int) $quote['id'] ?>">
                    <input type="hidden" name="action" value="reparse">
                    <button class="btn btn-sm" type="submit" data-confirm="Replace the fields and line items with a fresh reading of the linked reply? Your manual edits on this draft are lost.">Re-read from reply</button>
                </form>
            <?php endif; ?>
            <span class="spacer"></span>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="quote_id" value="<?= (int) $quote['id'] ?>">
                <input type="hidden" name="action" value="delete">
                <button class="btn btn-sm btn-danger" type="submit" data-confirm="Delete this quote for <?= h($context['vendor_name']) ?>? The replies stay in history.">Delete quote</button>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php if ($vendorReplies): ?>
    <div class="card">
        <div class="card-head">
            <h2>Replies from this vendor (<?= count($vendorReplies) ?>)</h2>
            <span class="spacer"></span>
            <a class="small" href="rfq-inbox.php">Reply inbox</a>
        </div>
        <div class="table-scroll table-fit">
            <table>
                <thead><tr><th>Received</th><th>Subject</th><th>From</th><th>Source</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($vendorReplies as $r): ?>
                    <tr>
                        <td class="small nowrap"><?= h(fmt_dt($r['received_at'])) ?></td>
                        <td><?= h($r['subject']) ?></td>
                        <td class="small"><?= h($r['from_email'] ?: '—') ?></td>
                        <td class="small"><?= h(reply_source_label((string) $r['source'])) ?></td>
                        <td class="right"><a class="btn btn-sm" href="rfq-reply.php?id=<?= (int) $r['id'] ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php page_end(); ?>
