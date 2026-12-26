<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();
$rfqId = (int) ($_GET['id'] ?? $_POST['rfq_id'] ?? 0);

$stmt = $pdo->prepare('SELECT * FROM rfqs WHERE id = ?');
$stmt->execute([$rfqId]);
$rfq = $stmt->fetch();

if (!$rfq) {
    flash('error', 'That RFQ does not exist.');
    redirect('rfqs.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'add_vendor') {
        $vendorId = (int) ($_POST['vendor_id'] ?? 0);
        $vendor = find_vendor_by_id($vendorId);
        if ($vendor) {
            db_insert_ignore('rfq_vendors', ['rfq_id' => $rfqId, 'vendor_id' => $vendorId, 'email' => $vendor['email']]);
            flash('success', $vendor['name'] . ' added to the RFQ.');
        }
    }

    if ($action === 'add_vendors') {
        $vendorIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($_POST['vendor_ids'] ?? [])),
            static fn(int $id): bool => $id > 0
        )));
        $added = 0;
        foreach ($vendorIds as $vendorId) {
            $vendor = find_vendor_by_id($vendorId);
            if (!$vendor) {
                continue;
            }
            if (db_insert_ignore('rfq_vendors', ['rfq_id' => $rfqId, 'vendor_id' => $vendorId, 'email' => $vendor['email']])) {
                $added++;
            }
        }
        flash('success', $added ? "{$added} vendor(s) added to the RFQ." : 'No new vendors were added.');
    }

    if ($action === 'remove') {
        $pdo->prepare('DELETE FROM rfq_vendors WHERE id = ? AND rfq_id = ?')
            ->execute([(int) ($_POST['recipient_id'] ?? 0), $rfqId]);
        flash('success', 'Vendor removed from this RFQ.');
    }

    if ($action === 'send_one') {
        $result = rfq_send((int) ($_POST['recipient_id'] ?? 0));
        flash($result['ok'] ? 'success' : 'error', 'Send: ' . $result['detail']);
    }

    if ($action === 'send_selected') {
        $tally = rfq_send_selected((array) ($_POST['recipient_ids'] ?? []));
        flash(
            $tally['failed'] ? 'warn' : 'success',
            "Selected run: {$tally['sent']} sent, {$tally['failed']} failed, {$tally['skipped']} skipped."
        );
    }

    if ($action === 'send_all') {
        $tally = rfq_send_all($rfqId);
        flash($tally['failed'] ? 'warn' : 'success', "Run finished: {$tally['sent']} sent, {$tally['failed']} failed.");
    }

    if ($action === 'delete') {
        /* Remove stored reply attachment files before the rows cascade away. */
        $stmt = $pdo->prepare('SELECT stored_path FROM rfq_attachments WHERE rfq_id = ?');
        $stmt->execute([$rfqId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $storedPath) {
            $full = reply_attachment_path((string) $storedPath);
            if (is_file($full)) {
                @unlink($full);
            }
        }
        $pdo->prepare('DELETE FROM rfq_vendors WHERE rfq_id = ?')->execute([$rfqId]);
        $pdo->prepare('DELETE FROM rfqs WHERE id = ?')->execute([$rfqId]);
        flash('success', 'RFQ deleted.');
        redirect('rfqs.php');
    }

    redirect('rfq.php?id=' . $rfqId);
}

$stmt = $pdo->prepare(
    'SELECT rv.*, v.code AS v_code, v.name AS v_name, v.is_active AS v_active
       FROM rfq_vendors rv
       JOIN vendors v ON v.id = rv.vendor_id
      WHERE rv.rfq_id = ?
   ORDER BY rv.id'
);
$stmt->execute([$rfqId]);
$recipients = $stmt->fetchAll();

$stats = rfq_stats($rfqId);
$replyStats = rfq_reply_stats($rfqId);
$latestQuotes = rfq_latest_quotes($rfqId);
$replyCounts = [];
$stmt = $pdo->prepare('SELECT vendor_id, COUNT(*) AS n FROM rfq_replies WHERE rfq_id = ? AND vendor_id IS NOT NULL GROUP BY vendor_id');
$stmt->execute([$rfqId]);
foreach ($stmt->fetchAll() as $row) {
    $replyCounts[(int) $row['vendor_id']] = (int) $row['n'];
}

$stmt = $pdo->prepare(
    'SELECT id, code, name, email FROM vendors
      WHERE is_active = 1
        AND id NOT IN (SELECT vendor_id FROM rfq_vendors WHERE rfq_id = ?)
   ORDER BY name'
);
$stmt->execute([$rfqId]);
$available = $stmt->fetchAll();

/* The preview is the exact email the first vendor would get. */
$previewVendor = $recipients[0] ?? ['name' => 'Vendor name', 'email' => 'vendor@example.com'];
$previewHtml = rfq_email_html($rfq, $previewVendor);
$previewSubject = 'Request for Quote: ' . $rfq['title'];

page_start('RFQ · ' . $rfq['title'], 'rfq', 'rfq');
?>

<div class="row">
    <a class="btn btn-sm" href="rfqs.php">← RFQs</a>
    <span class="spacer"></span>
    <a class="btn btn-sm" href="rfq-inbox.php">Reply inbox</a>
    <a class="btn btn-sm btn-primary" href="rfq-analysis.php?id=<?= (int) $rfqId ?>">📊 Price analysis</a>
</div>

<div class="grid-2 mt">
    <div class="card">
        <div class="card-head">
            <h2>Details</h2>
            <span class="spacer"></span>
            <span class="badge <?= $stats['failed'] ? 'failed' : ($stats['pending'] ? 'pending' : 'sent') ?>">
                <?= $stats['sent'] ?>/<?= $stats['total'] ?> sent
            </span>
        </div>

        <div class="table-scroll table-fit mt">
            <table>
                <thead><tr><th style="width:150px">Field</th><th>Value</th></tr></thead>
                <tbody>
                    <tr><td><strong>Title</strong></td><td><?= h($rfq['title']) ?></td></tr>
                    <tr><td><strong>Category</strong></td><td><?= h($rfq['category'] ?: '—') ?></td></tr>
                    <tr><td><strong>Quotes due</strong></td><td><?= h($rfq['due_date'] ?: '—') ?></td></tr>
                    <tr><td><strong>Message</strong></td><td><?= $rfq['body'] ? rfq_clean_body((string) $rfq['body']) : '—' ?></td></tr>
                    <tr><td><strong>Created</strong></td><td><?= h(fmt_dt($rfq['created_at'])) ?></td></tr>
                    <tr><td><strong>Vendors</strong></td><td><?= $stats['total'] ?> (<?= $stats['pending'] ?> waiting, <?= $stats['failed'] ?> failed)</td></tr>
                    <tr>
                        <td><strong>Responses</strong></td>
                        <td>
                            <strong><?= (int) $replyStats['replied'] ?></strong> of <?= (int) $replyStats['sent'] ?> sent vendors replied
                            · <?= (int) $replyStats['confirmed'] ?> confirmed quote(s)
                            <?php if ((int) $replyStats['quotes'] > (int) $replyStats['confirmed']): ?>
                                · <?= (int) $replyStats['quotes'] - (int) $replyStats['confirmed'] ?> draft(s) to review
                            <?php endif; ?>
                            <?php if ((int) $replyStats['awaiting'] > 0): ?>
                                · <span class="muted"><?= (int) $replyStats['awaiting'] ?> awaiting reply</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <form method="post" class="mt">
            <?= csrf_field() ?>
            <input type="hidden" name="rfq_id" value="<?= $rfqId ?>">
            <input type="hidden" name="action" value="delete">
            <button class="btn btn-danger" type="submit"
                    data-confirm="Delete this RFQ and its send records?">Delete this RFQ</button>
        </form>
    </div>

    <div class="card">
        <div class="card-head">
            <h2>Email preview</h2>
            <span class="spacer"></span>
            <span class="muted small">exactly what a vendor receives</span>
        </div>

        <div class="table-scroll table-fit mt">
            <table>
                <tbody>
                    <tr><td style="width:90px"><strong>From</strong></td><td><?= h(setting('mail_from_name', '') ?: 'BGT Procurement') ?></td></tr>
                    <tr><td><strong>Subject</strong></td><td><?= h($previewSubject) ?></td></tr>
                </tbody>
            </table>
        </div>

        <div class="mt" style="border:1px solid var(--line);border-radius:8px;padding:16px;background:#fff">
            <?= $previewHtml ?>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h2>Vendor deliveries (<?= count($recipients) ?>)</h2>
        <span class="spacer"></span>
        <?php if ($stats['pending'] > 0): ?>
            <form id="rfq-selected-form" method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="rfq_id" value="<?= $rfqId ?>">
                <input type="hidden" name="action" value="send_selected">
            </form>
            <button class="btn btn-sm" type="submit" form="rfq-selected-form"
                    data-confirm="Send only the checked vendor email(s)?">Send selected</button>
        <?php endif; ?>
        <?php if ($stats['pending'] > 0): ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="rfq_id" value="<?= $rfqId ?>">
                <input type="hidden" name="action" value="send_all">
                <button class="btn btn-primary btn-sm" type="submit"
                        data-confirm="Send this RFQ to <?= $stats['pending'] ?> vendor(s)?">Send all waiting (<?= $stats['pending'] ?>)</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if (!$recipients): ?>
        <div class="empty"><strong>No vendors yet</strong>Add some below.</div>
    <?php else: ?>
        <p class="muted small">One row is one vendor email. Tick only the pending rows you want to send.</p>
        <div class="table-scroll">
            <table>
                <thead><tr><th></th><th>Vendor</th><th>Email</th><th>Status</th><th class="right">Tries</th><th>Last activity</th><th>Reply / quote</th><th class="right"></th></tr></thead>
                <tbody>
                <?php foreach ($recipients as $r): ?>
                    <?php
                    $vid = (int) $r['vendor_id'];
                    $vendorQuote = $latestQuotes[$vid] ?? null;
                    $vendorReplyCount = $replyCounts[$vid] ?? 0;
                    ?>
                    <tr>
                        <td>
                            <?php if ($r['status'] === 'pending'): ?>
                                <input type="checkbox" name="recipient_ids[]" value="<?= (int) $r['id'] ?>"
                                       form="rfq-selected-form" aria-label="Select <?= h($r['v_name']) ?>">
                            <?php endif; ?>
                        </td>
                        <td>
                            <a href="vendor.php?id=<?= (int) $r['vendor_id'] ?>"><?= h($r['v_name']) ?></a>
                            <div class="small muted mono"><?= h($r['v_code']) ?></div>
                        </td>
                        <td class="small"><?= h($r['email'] ?: '—') ?></td>
                        <td>
                            <span class="badge <?= h($r['status']) ?>"><?= h($r['status']) ?></span>
                            <?php if ($r['last_error']): ?>
                                <div class="small muted"><?= h($r['last_error']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="right"><?= (int) $r['attempts'] ?></td>
                        <td class="small muted nowrap"><?= h(fmt_dt($r['sent_at'] ?: $r['created_at'])) ?></td>
                        <td class="small">
                            <?php if ($vendorReplyCount > 0): ?>
                                <span class="badge confirmed"><?= $vendorReplyCount ?> repl<?= $vendorReplyCount === 1 ? 'y' : 'ies' ?></span>
                            <?php elseif ($r['status'] === 'sent'): ?>
                                <span class="badge pending">Awaiting reply</span>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                            <?php if ($vendorQuote): ?>
                                <div class="mt-xs">
                                    <a class="badge <?= $vendorQuote['status'] === 'confirmed' ? 'confirmed' : 'draft' ?>"
                                       href="rfq-quote.php?id=<?= (int) $vendorQuote['id'] ?>">
                                        <?= h(quote_status_label((string) $vendorQuote['status'])) ?>
                                    </a>
                                    <?php if ($vendorQuote['total'] !== null): ?>
                                        <div class="muted mono"><?= h(quote_format_money((float) $vendorQuote['total'], (string) $vendorQuote['currency'])) ?></div>
                                    <?php endif; ?>
                                </div>
                            <?php elseif ($r['status'] === 'sent'): ?>
                                <div class="mt-xs"><a class="small" href="rfq-quote.php?rfq_id=<?= (int) $rfqId ?>&vendor_id=<?= $vid ?>">Enter quote manually</a></div>
                            <?php endif; ?>
                        </td>
                        <td class="right nowrap">
                            <?php if ($vendorQuote): ?>
                                <a class="btn btn-sm" href="rfq-quote.php?id=<?= (int) $vendorQuote['id'] ?>"><?= $vendorQuote['status'] === 'confirmed' ? 'View quote' : 'Review quote' ?></a>
                            <?php endif; ?>
                            <?php if ($r['status'] === 'sent'): ?>
                                <a class="btn btn-sm" href="rfq-email.php?recipient_id=<?= (int) $r['id'] ?>">View email</a>
                            <?php endif; ?>
                            <form method="post" style="display:inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="rfq_id" value="<?= $rfqId ?>">
                                <input type="hidden" name="recipient_id" value="<?= (int) $r['id'] ?>">
                                <input type="hidden" name="action" value="send_one">
                                <button class="btn btn-sm" type="submit"><?= $r['status'] === 'sent' ? 'Resend' : 'Send' ?></button>
                            </form>
                            <form method="post" style="display:inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="rfq_id" value="<?= $rfqId ?>">
                                <input type="hidden" name="recipient_id" value="<?= (int) $r['id'] ?>">
                                <input type="hidden" name="action" value="remove">
                                <button class="btn btn-sm btn-danger" type="submit">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <?php if ($available): ?>
        <form method="post" class="stack mt">
            <?= csrf_field() ?>
            <input type="hidden" name="rfq_id" value="<?= $rfqId ?>">
            <input type="hidden" name="action" value="add_vendors">
            <label for="vendor_ids"><strong>Add one or more vendors</strong></label>
            <select id="vendor_ids" name="vendor_ids[]" multiple size="6" style="max-width:620px">
                <?php foreach ($available as $v): ?>
                    <option value="<?= (int) $v['id'] ?>"><?= h($v['name']) ?> (<?= h($v['code']) ?>)</option>
                <?php endforeach; ?>
            </select>
            <span class="hint">Hold Ctrl (Windows) or Command (Mac) to select several vendors.</span>
            <button class="btn btn-sm" type="submit">Add selected vendors</button>
        </form>
    <?php endif; ?>
</div>

<?php page_end(); ?>
