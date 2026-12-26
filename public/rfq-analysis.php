<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();
$user = current_user();
$rfqId = (int) ($_GET['id'] ?? $_POST['rfq_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'recommend') {
        $result = decision_recommend($rfqId, $_POST, (int) $user['id']);
        flash(!empty($result['ok']) ? 'success' : 'error', (string) ($result['detail'] ?? 'Saved.'));
        redirect('rfq-analysis.php?id=' . $rfqId . '#signoff');
    }

    if ($action === 'approve') {
        $result = decision_approve($rfqId, $_POST, (int) $user['id']);
        flash(!empty($result['ok']) ? 'success' : 'error', (string) ($result['detail'] ?? 'Saved.'));
        redirect('rfq-analysis.php?id=' . $rfqId . '#signoff');
    }

    redirect('rfq-analysis.php?id=' . $rfqId);
}

$analysis = rfq_analysis($rfqId);
if (empty($analysis['rfq'])) {
    flash('error', 'That RFQ does not exist.');
    redirect('rfqs.php');
}

$rfq = $analysis['rfq'];
$vendors = array_values($analysis['vendors']);
$summary = $analysis['summary'];
$decision = $analysis['decision'];
$weights = $analysis['weights'];
$weightTotal = max(1, (int) $analysis['weight_total']);
$matrix = $analysis['item_matrix'];
$company = trim((string) setting('analysis_company_name', '')) ?: 'BGT Oilfield Services Limited';
$footerNote = trim((string) setting('analysis_footer_note', ''));
$recommenderDefault = trim((string) setting('recommender_name', ''));
$recommenderTitle = trim((string) setting('recommender_title', 'Procurement Officer'));
$approverDefault = trim((string) setting('approver_name', ''));
$approverTitle = trim((string) setting('approver_title', 'Head of Procurement'));

$weightLabels = [
    'price' => 'Price', 'delivery' => 'Delivery', 'response' => 'Response speed',
    'payment' => 'Payment terms', 'financial' => 'Financial capacity',
];

$confirmedQuotes = array_values(array_filter($vendors, static fn(array $v): bool => $v['confirmed'] && $v['total'] !== null));
$recommendedVendorId = $decision ? (int) $decision['recommended_vendor_id'] : 0;

page_start('Price analysis · ' . $rfq['title'], 'rfq', 'price-analysis');
?>

<div class="row no-print">
    <a class="btn btn-sm" href="rfq.php?id=<?= (int) $rfqId ?>">← RFQ #<?= (int) $rfqId ?></a>
    <a class="btn btn-sm" href="rfq-inbox.php">Reply inbox</a>
    <span class="spacer"></span>
    <a class="btn btn-sm" href="rfq-export.php?id=<?= (int) $rfqId ?>">⬇ Export Excel</a>
    <button class="btn btn-sm" type="button" onclick="window.print()">🖨 Print / PDF</button>
</div>

<div class="analysis-sheet">
    <div class="analysis-head">
        <div>
            <div class="eyebrow">RFQ Response &amp; Price Analysis</div>
            <h2 class="analysis-title"><?= h($rfq['title']) ?></h2>
            <div class="muted small">
                RFQ #<?= (int) $rfqId ?>
                <?php if (!empty($rfq['category'])): ?> · <?= h($rfq['category']) ?><?php endif; ?>
                <?php if (!empty($rfq['due_date'])): ?> · Quotes due <?= h($rfq['due_date']) ?><?php endif; ?>
            </div>
        </div>
        <div class="analysis-company">
            <strong><?= h($company) ?></strong>
            <div class="muted small">Generated <?= h(date('d M Y, H:i', strtotime((string) $analysis['generated_at']))) ?></div>
        </div>
    </div>

    <?php if (!empty($summary['mixed_currency'])): ?>
        <div class="note note-warn">
            <strong>Mixed currencies:</strong> quotes are in <?= h(implode(', ', $summary['currencies'])) ?>.
            Totals are not directly comparable across currencies, so price is scored only within each currency.
            Convert to one currency or compare carefully before recommending.
        </div>
    <?php endif; ?>
    <?php if ((int) $summary['drafts'] > 0): ?>
        <div class="note note-info">
            <strong><?= (int) $summary['drafts'] ?> draft quote(s)</strong> are still awaiting human confirmation.
            Draft figures are shown provisionally and can change.
        </div>
    <?php endif; ?>

    <div class="stat-grid">
        <div class="stat"><div class="stat-num"><?= (int) $summary['total'] ?></div><div class="stat-label">Invited vendors</div></div>
        <div class="stat"><div class="stat-num"><?= (int) $summary['sent'] ?></div><div class="stat-label">Invitations sent</div></div>
        <div class="stat"><div class="stat-num"><?= (int) $summary['replied'] ?></div><div class="stat-label">Replied</div></div>
        <div class="stat"><div class="stat-num"><?= (int) $summary['awaiting_reply'] ?></div><div class="stat-label">Awaiting reply</div></div>
        <div class="stat"><div class="stat-num"><?= (int) $summary['confirmed'] ?><span class="stat-sub">/<?= (int) $summary['quoted'] ?></span></div><div class="stat-label">Confirmed quotes</div></div>
        <div class="stat"><div class="stat-num"><?= (int) $summary['response_rate'] ?>%</div><div class="stat-label">Response rate</div></div>
    </div>

    <div class="card">
        <div class="card-head">
            <h2>Vendor comparison</h2>
            <span class="spacer"></span>
            <span class="muted small no-print">Weights:
                <?php $parts = []; foreach ($weightLabels as $k => $l): $parts[] = $l . ' ' . (int) $weights[$k]; endforeach; ?>
                <?= h(implode(' · ', $parts)) ?>
            </span>
        </div>

        <?php if (!$vendors): ?>
            <div class="empty"><strong>No vendors invited</strong>Add vendors to the RFQ first.</div>
        <?php else: ?>
            <div class="table-scroll">
                <table class="analysis-table">
                    <thead>
                    <tr>
                        <th>Vendor</th>
                        <th>Response</th>
                        <th>Quote</th>
                        <th class="right">Total</th>
                        <th class="right">Delivery</th>
                        <th class="right">Payment</th>
                        <th class="right">Validity</th>
                        <th class="right">Fin. rating</th>
                        <th class="right">Price</th>
                        <th class="right">Deliv.</th>
                        <th class="right">Resp.</th>
                        <th class="right">Pay</th>
                        <th class="right">Fin.</th>
                        <th class="right">Score</th>
                        <th class="right">Rank</th>
                        <th class="no-print"></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($vendors as $v): ?>
                        <?php
                        $isBest = $summary['best_vendor_id'] === (int) $v['vendor_id'];
                        $isLowest = $summary['lowest_vendor_id'] === (int) $v['vendor_id'];
                        ?>
                        <tr class="<?= $isBest ? 'row-best' : '' ?>">
                            <td>
                                <strong><?= h($v['vendor_name']) ?></strong>
                                <div class="small muted mono"><?= h($v['vendor_code']) ?></div>
                                <?php if ($v['flags']): ?>
                                    <div class="flag-list">
                                        <?php foreach ($v['flags'] as $flag): ?>
                                            <span class="flag <?= str_starts_with($flag, 'Lowest') ? 'flag-low' : (str_starts_with($flag, 'Missing') ? 'flag-warn' : '') ?>"><?= h($flag) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <?php if ($v['replied']): ?>
                                    <span class="badge confirmed">Replied</span>
                                    <div class="muted"><?= h(fmt_dt($v['first_reply_at'])) ?></div>
                                    <?php if ($v['response_hours'] !== null): ?>
                                        <div class="muted"><?= h(quote_format_number($v['response_hours'], 1)) ?> h after send</div>
                                    <?php endif; ?>
                                <?php elseif ($v['delivery_status'] === 'sent'): ?>
                                    <span class="badge pending">No reply yet</span>
                                <?php elseif ($v['delivery_status'] === 'pending'): ?>
                                    <span class="badge draft">Not sent</span>
                                <?php else: ?>
                                    <span class="badge failed">Send failed</span>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <?php if ($v['has_quote']): ?>
                                    <span class="badge <?= $v['confirmed'] ? 'confirmed' : 'draft' ?>"><?= h(quote_status_label((string) $v['quote_status'])) ?></span>
                                    <?php if ($v['quote_ref'] !== ''): ?><div class="muted mono"><?= h($v['quote_ref']) ?></div><?php endif; ?>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="right nowrap">
                                <?php if ($v['total'] !== null): ?>
                                    <strong><?= h(quote_format_money($v['total'], $v['currency'])) ?></strong>
                                    <?php if ($isLowest): ?><div><span class="flag flag-low">Lowest price</span></div><?php endif; ?>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="right"><?= $v['delivery_days'] !== null ? (int) $v['delivery_days'] . ' d' : '—' ?></td>
                            <td class="right"><?= $v['payment_days'] !== null ? (int) $v['payment_days'] . ' d' : '—' ?></td>
                            <td class="right"><?= $v['validity_days'] !== null ? (int) $v['validity_days'] . ' d' : '—' ?></td>
                            <td class="right"><?= $v['financial_rating'] !== null ? (int) $v['financial_rating'] . '/5' : '—' ?></td>
                            <td class="right"><?= $v['has_quote'] ? h(quote_format_number($v['scores']['price'], 1)) : '—' ?></td>
                            <td class="right"><?= $v['has_quote'] ? h(quote_format_number($v['scores']['delivery'], 1)) : '—' ?></td>
                            <td class="right"><?= $v['has_quote'] ? h(quote_format_number($v['scores']['response'], 1)) : '—' ?></td>
                            <td class="right"><?= $v['has_quote'] ? h(quote_format_number($v['scores']['payment'], 1)) : '—' ?></td>
                            <td class="right"><?= $v['has_quote'] ? h(quote_format_number($v['scores']['financial'], 1)) : '—' ?></td>
                            <td class="right"><strong><?= $v['has_quote'] ? h(quote_format_number($v['weighted'], 1)) : '—' ?></strong></td>
                            <td class="right">
                                <?php if ($v['rank'] !== null): ?>
                                    <span class="rank <?= $v['rank'] === 1 ? 'rank-1' : '' ?>">#<?= (int) $v['rank'] ?></span>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td class="right nowrap no-print">
                                <?php if ($v['has_quote']): ?>
                                    <a class="btn btn-sm" href="rfq-quote.php?id=<?= (int) $v['quote_id'] ?>"><?= $v['confirmed'] ? 'View' : 'Review' ?></a>
                                <?php else: ?>
                                    <a class="btn btn-sm" href="rfq-quote.php?rfq_id=<?= (int) $rfqId ?>&vendor_id=<?= (int) $v['vendor_id'] ?>">Enter quote</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="muted small mt">
                Score = weighted average of 0–100 criterion scores (weights normalised to <?= $weightTotal ?>).
                Price: lowest total in the same currency = 100. Delivery: fastest lead time = 100.
                Response: fastest reply after the invitation was sent = 100. Payment: 30+ credit days = 100.
                Financial capacity: manual 1–5 rating × 20. Rank is by evaluated score, not by price alone.
            </p>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-head">
            <h2>Line-item comparison</h2>
            <span class="spacer"></span>
            <span class="muted small">items grouped by matching description</span>
        </div>

        <?php if (!$matrix['items']): ?>
            <div class="empty"><strong>No line items yet</strong>Capture and confirm quotes to compare line items side by side.</div>
        <?php else: ?>
            <div class="table-scroll">
                <table class="analysis-table matrix">
                    <thead>
                    <tr>
                        <th>Item / measure</th>
                        <?php foreach ($vendors as $v): ?>
                            <th><?= h($v['vendor_name']) ?><div class="small muted"><?= h($v['currency']) ?></div></th>
                        <?php endforeach; ?>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($matrix['items'] as $key => $item): ?>
                        <tr>
                            <td><strong><?= h($item['label']) ?></strong></td>
                            <?php foreach ($vendors as $v): ?>
                                <?php $cells = $matrix['cells'][(int) $v['vendor_id']][$key] ?? []; ?>
                                <td class="small">
                                    <?php if (!$cells): ?>
                                        <span class="muted">—</span>
                                    <?php else: ?>
                                        <?php foreach ($cells as $cell): ?>
                                            <div>
                                                <?= h(quote_format_number((float) $cell['qty'])) ?> <?= h((string) ($cell['unit'] ?? '')) ?>
                                                @ <?= h(quote_format_money((float) $cell['unit_price'])) ?>
                                                = <strong><?= h(quote_format_money((float) $cell['amount'])) ?></strong>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>

                    <?php
                    $measureRows = [
                        ['Subtotal', 'subtotal', 'money'],
                        ['Tax / VAT', 'tax_amount', 'money'],
                        ['Total', 'total', 'money'],
                        ['Delivery (days)', 'delivery_days', 'int'],
                        ['Delivery wording', 'delivery_text', 'text'],
                        ['Payment terms (days)', 'payment_days', 'int'],
                        ['Payment wording', 'payment_terms', 'text'],
                        ['Validity (days)', 'validity_days', 'int'],
                        ['Validity wording', 'validity_text', 'text'],
                        ['Response time (hours)', 'response_hours', 'float'],
                        ['Financial rating (1–5)', 'financial_rating', 'int'],
                        ['Financial notes', 'financial_notes', 'text'],
                        ['Reviewer notes', 'notes', 'text'],
                    ];
                    foreach ($measureRows as [$label, $field, $type]):
                    ?>
                        <tr class="measure-row">
                            <td><strong><?= h($label) ?></strong></td>
                            <?php foreach ($vendors as $v): ?>
                                <?php $value = $v[$field] ?? null; ?>
                                <td class="small">
                                    <?php if ($type === 'money'): ?>
                                        <?= $value !== null ? h(quote_format_money((float) $value, $v['currency'])) : '<span class="muted">—</span>' ?>
                                    <?php elseif ($type === 'int'): ?>
                                        <?= $value !== null ? (int) $value : '<span class="muted">—</span>' ?>
                                    <?php elseif ($type === 'float'): ?>
                                        <?= $value !== null ? h(quote_format_number((float) $value, 1)) : '<span class="muted">—</span>' ?>
                                    <?php else: ?>
                                        <?= $value !== null && $value !== '' ? h((string) $value) : '<span class="muted">—</span>' ?>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="card" id="signoff">
        <div class="card-head">
            <h2>Recommendation &amp; approval sign-off</h2>
            <span class="spacer"></span>
            <span class="badge <?= $decision ? ($decision['status'] === 'approved' ? 'confirmed' : ($decision['status'] === 'declined' ? 'failed' : 'draft')) : 'pending' ?>">
                <?= h(decision_status_label($decision['status'] ?? null)) ?>
            </span>
        </div>

        <p class="muted small">
            This is a decision record only. Approving a recommendation does <strong>not</strong> award the job or issue a purchase order —
            continue with the normal PO process. The recommender signs with their name; a different person must approve or decline.
        </p>

        <?php if ($decision): ?>
            <div class="decision-box">
                <div class="grid-2">
                    <div>
                        <div class="eyebrow">Recommendation</div>
                        <p>
                            <strong><?= h($decision['recommended_vendor_name'] ?: 'Vendor removed') ?></strong>
                            <?php if ($decision['recommended_total'] !== null): ?>
                                — <?= h(quote_format_money((float) $decision['recommended_total'], (string) $decision['recommended_currency'])) ?>
                            <?php endif; ?>
                        </p>
                        <dl class="kv">
                            <dt>Recommended by</dt><dd><?= h($decision['recommended_by_name']) ?> · <?= h($decision['recommended_by_title']) ?></dd>
                            <dt>Signed</dt><dd><?= h(fmt_dt($decision['recommended_at'])) ?></dd>
                            <dt>Typed signature</dt><dd class="signature"><?= h($decision['recommendation_signature']) ?></dd>
                            <?php if (!empty($decision['recommendation_note'])): ?>
                                <dt>Note</dt><dd><?= nl2br(h((string) $decision['recommendation_note'])) ?></dd>
                            <?php endif; ?>
                        </dl>
                    </div>
                    <div>
                        <div class="eyebrow">Approval</div>
                        <?php if (!empty($decision['approval_decision'])): ?>
                            <p>
                                <strong><?= $decision['approval_decision'] === 'approved' ? 'Approved' : 'Declined' ?></strong>
                                by <?= h($decision['approver_name']) ?> · <?= h($decision['approver_title']) ?>
                            </p>
                            <dl class="kv">
                                <dt>Signed</dt><dd><?= h(fmt_dt($decision['approved_at'])) ?></dd>
                                <dt>Typed signature</dt><dd class="signature"><?= h($decision['approval_signature']) ?></dd>
                                <?php if (!empty($decision['approval_note'])): ?>
                                    <dt>Note</dt><dd><?= nl2br(h((string) $decision['approval_note'])) ?></dd>
                                <?php endif; ?>
                            </dl>
                        <?php else: ?>
                            <p class="muted">Waiting for a different person to approve or decline.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$decision || $decision['status'] !== 'recommended'): ?>
            <div class="signoff-block no-print">
                <h3 class="section-title"><?= $decision ? 'Revise the recommendation' : 'Make a recommendation' ?></h3>
                <?php if (!$confirmedQuotes): ?>
                    <div class="note note-info">
                        Confirm at least one vendor quote before making a recommendation.
                        <a href="rfq.php?id=<?= (int) $rfqId ?>#vendors">Go to the RFQ quotes →</a>
                    </div>
                <?php else: ?>
                    <form method="post" class="stack" data-busy>
                        <?= csrf_field() ?>
                        <input type="hidden" name="rfq_id" value="<?= (int) $rfqId ?>">
                        <input type="hidden" name="action" value="recommend">
                        <div class="grid-2">
                            <div class="field">
                                <label for="recommended_vendor_id">Recommended vendor (confirmed quotes only)</label>
                                <select id="recommended_vendor_id" name="recommended_vendor_id" required>
                                    <option value="">Choose a vendor…</option>
                                    <?php foreach ($confirmedQuotes as $v): ?>
                                        <option value="<?= (int) $v['vendor_id'] ?>" <?= $recommendedVendorId === (int) $v['vendor_id'] ? 'selected' : '' ?>>
                                            <?= h($v['vendor_name']) ?> — <?= h(quote_format_money($v['total'], $v['currency'])) ?><?= $v['rank'] !== null ? ' (rank #' . (int) $v['rank'] . ')' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="hint">You may recommend any confirmed quote, not only the lowest price. Explain why in the note.</span>
                            </div>
                            <div class="field">
                                <label for="recommendation_note">Recommendation note</label>
                                <textarea id="recommendation_note" name="recommendation_note" rows="3" placeholder="Why this vendor? e.g. best evaluated score, delivery fits site schedule, payment terms acceptable."><?= h((string) ($decision['recommendation_note'] ?? '')) ?></textarea>
                            </div>
                        </div>
                        <div class="grid-3">
                            <div class="field">
                                <label for="recommended_by_name">Recommending officer — full name</label>
                                <input id="recommended_by_name" name="recommended_by_name" type="text" required value="<?= h((string) ($decision['recommended_by_name'] ?? $recommenderDefault)) ?>">
                            </div>
                            <div class="field">
                                <label for="recommended_by_title">Job title</label>
                                <input id="recommended_by_title" name="recommended_by_title" type="text" required value="<?= h((string) ($decision['recommended_by_title'] ?? $recommenderTitle)) ?>">
                            </div>
                            <div class="field">
                                <label for="recommendation_signature">Typed signature (must match full name)</label>
                                <input id="recommendation_signature" name="recommendation_signature" type="text" required autocomplete="off" placeholder="Type your full name to sign">
                            </div>
                        </div>
                        <div class="row">
                            <button class="btn btn-primary" type="submit"><?= $decision ? 'Save revised recommendation' : 'Sign &amp; save recommendation' ?></button>
                            <?php if ($decision && !empty($decision['approval_decision'])): ?>
                                <span class="hint">Saving a revised recommendation clears the earlier approval and asks for a fresh sign-off.</span>
                            <?php endif; ?>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($decision && $decision['status'] === 'recommended'): ?>
            <div class="signoff-block no-print">
                <h3 class="section-title">Approval decision</h3>
                <form method="post" class="stack" data-busy>
                    <?= csrf_field() ?>
                    <input type="hidden" name="rfq_id" value="<?= (int) $rfqId ?>">
                    <input type="hidden" name="action" value="approve">
                    <div class="grid-3">
                        <div class="field">
                            <label for="approver_name">Approver — full name (must differ from recommender)</label>
                            <input id="approver_name" name="approver_name" type="text" required value="<?= h($approverDefault) ?>">
                        </div>
                        <div class="field">
                            <label for="approver_title">Job title</label>
                            <input id="approver_title" name="approver_title" type="text" required value="<?= h($approverTitle) ?>">
                        </div>
                        <div class="field">
                            <label for="approval_signature">Typed signature (must match full name)</label>
                            <input id="approval_signature" name="approval_signature" type="text" required autocomplete="off" placeholder="Type your full name to sign">
                        </div>
                    </div>
                    <div class="grid-2">
                        <div class="field">
                            <label for="approval_decision">Decision</label>
                            <select id="approval_decision" name="approval_decision" required>
                                <option value="approved">Approve recommendation</option>
                                <option value="declined">Decline recommendation</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="approval_note">Approval note</label>
                            <textarea id="approval_note" name="approval_note" rows="2" placeholder="Optional conditions or reason for declining."></textarea>
                        </div>
                    </div>
                    <div class="row">
                        <button class="btn btn-primary" type="submit">Sign &amp; record decision</button>
                        <span class="hint">No PO is issued automatically. Approved decisions are recorded here and in the activity log.</span>
                    </div>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-head">
            <h2>Activity log</h2>
            <span class="spacer"></span>
            <span class="muted small">most recent first</span>
        </div>
        <?php if (!$analysis['activity']): ?>
            <p class="muted small">No activity recorded yet.</p>
        <?php else: ?>
            <div class="table-scroll table-fit">
                <table>
                    <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Detail</th></tr></thead>
                    <tbody>
                    <?php foreach ($analysis['activity'] as $entry): ?>
                        <tr>
                            <td class="small nowrap"><?= h(fmt_dt($entry['created_at'])) ?></td>
                            <td class="small"><?= h($entry['user_name'] ?: 'System') ?></td>
                            <td class="small mono"><?= h($entry['action']) ?></td>
                            <td class="small"><?= h((string) ($entry['detail'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($footerNote !== ''): ?>
        <p class="muted small analysis-foot"><?= h($footerNote) ?></p>
    <?php endif; ?>
</div>

<?php page_end(); ?>
