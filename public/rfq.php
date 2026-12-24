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
            $pdo->prepare('INSERT OR IGNORE INTO rfq_vendors (rfq_id, vendor_id, email) VALUES (?, ?, ?)')
                ->execute([$rfqId, $vendorId, $vendor['email']]);
            flash('success', $vendor['name'] . ' added to the RFQ.');
        }
    }

    if ($action === 'add_vendors') {
        $vendorIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($_POST['vendor_ids'] ?? [])),
            static fn(int $id): bool => $id > 0
        )));
        $insert = $pdo->prepare(
            'INSERT OR IGNORE INTO rfq_vendors (rfq_id, vendor_id, email) VALUES (?, ?, ?)'
        );
        $added = 0;
        foreach ($vendorIds as $vendorId) {
            $vendor = find_vendor_by_id($vendorId);
            if (!$vendor) {
                continue;
            }
            $insert->execute([$rfqId, $vendorId, $vendor['email']]);
            $added += $insert->rowCount();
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
                <thead><tr><th></th><th>Vendor</th><th>Email</th><th>Status</th><th class="right">Tries</th><th>Last activity</th><th class="right"></th></tr></thead>
                <tbody>
                <?php foreach ($recipients as $r): ?>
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
                        <td class="right nowrap">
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
