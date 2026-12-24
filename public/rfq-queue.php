<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();
$rfqFilter = max(0, (int) ($_GET['rfq_id'] ?? $_POST['rfq_filter'] ?? 0));
$vendorFilter = max(0, (int) ($_GET['vendor_id'] ?? $_POST['vendor_filter'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'send_selected') {
        $tally = rfq_send_selected((array) ($_POST['recipient_ids'] ?? []));
        flash(
            $tally['failed'] ? 'warn' : 'success',
            "Selected run: {$tally['sent']} sent, {$tally['failed']} failed, {$tally['skipped']} skipped."
        );
        redirect('rfq-queue.php?rfq_id=' . $rfqFilter . '&vendor_id=' . $vendorFilter);
    }

    if ($action === 'send_all') {
        $sql = "SELECT rv.id
                  FROM rfq_vendors rv
                  JOIN vendors v ON v.id = rv.vendor_id
                 WHERE rv.status = 'pending'";
        $params = [];
        if ($rfqFilter > 0) {
            $sql .= ' AND rv.rfq_id = ?';
            $params[] = $rfqFilter;
        }
        if ($vendorFilter > 0) {
            $sql .= ' AND rv.vendor_id = ?';
            $params[] = $vendorFilter;
        }
        $sql .= ' ORDER BY rv.rfq_id, v.name';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $tally = rfq_send_selected(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        flash($tally['failed'] ? 'warn' : 'success', "Queue run: {$tally['sent']} sent, {$tally['failed']} failed.");
        redirect('rfq-queue.php?rfq_id=' . $rfqFilter . '&vendor_id=' . $vendorFilter);
    }

    redirect('rfq-queue.php');
}

$rfqs = $pdo->query('SELECT id, title FROM rfqs ORDER BY id DESC')->fetchAll();
$vendors = $pdo->query('SELECT id, name, code FROM vendors ORDER BY name')->fetchAll();

$sql = 'SELECT rv.*, r.title AS rfq_title, r.due_date, v.name AS vendor_name, v.code AS vendor_code
          FROM rfq_vendors rv
          JOIN rfqs r ON r.id = rv.rfq_id
          JOIN vendors v ON v.id = rv.vendor_id
         WHERE 1 = 1';
$params = [];
if ($rfqFilter > 0) {
    $sql .= ' AND rv.rfq_id = ?';
    $params[] = $rfqFilter;
}
if ($vendorFilter > 0) {
    $sql .= ' AND rv.vendor_id = ?';
    $params[] = $vendorFilter;
}
$sql .= " ORDER BY CASE rv.status WHEN 'pending' THEN 0 WHEN 'failed' THEN 1 ELSE 2 END,
                   rv.rfq_id DESC, v.name";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$deliveries = $stmt->fetchAll();
$pendingCount = count(array_filter($deliveries, static fn(array $r): bool => $r['status'] === 'pending'));

page_start('RFQ sending queue', 'rfq', 'rfq');
?>

<div class="row">
    <a class="btn btn-sm" href="rfqs.php">← All RFQs</a>
    <span class="spacer"></span>
    <span class="badge pending"><?= $pendingCount ?> waiting</span>
</div>

<div class="card mt">
    <div class="card-head">
        <div>
            <h2>📤 RFQ sending queue</h2>
            <p class="muted small mt">Each row is one RFQ email to one vendor. Select any combination across RFQs and vendors.</p>
        </div>
    </div>

    <form method="get" class="row mb">
        <div class="field" style="min-width:240px">
            <label for="rfq-filter">RFQ</label>
            <select id="rfq-filter" name="rfq_id">
                <option value="0">All RFQs</option>
                <?php foreach ($rfqs as $rfq): ?>
                    <option value="<?= (int) $rfq['id'] ?>" <?= $rfqFilter === (int) $rfq['id'] ? 'selected' : '' ?>>
                        #<?= (int) $rfq['id'] ?> · <?= h($rfq['title']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field" style="min-width:240px">
            <label for="vendor-filter">Vendor</label>
            <select id="vendor-filter" name="vendor_id">
                <option value="0">All vendors</option>
                <?php foreach ($vendors as $vendor): ?>
                    <option value="<?= (int) $vendor['id'] ?>" <?= $vendorFilter === (int) $vendor['id'] ? 'selected' : '' ?>>
                        <?= h($vendor['name']) ?> (<?= h($vendor['code']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-sm" type="submit">Apply filters</button>
        <a class="btn btn-sm" href="rfq-queue.php">Clear</a>
    </form>

    <?php if (!$deliveries): ?>
        <div class="empty"><strong>No RFQ deliveries yet</strong>Create an RFQ and add vendors to start a queue.</div>
    <?php else: ?>
        <form method="post" id="rfq-queue-form">
            <?= csrf_field() ?>
            <input type="hidden" name="rfq_filter" value="<?= $rfqFilter ?>">
            <input type="hidden" name="vendor_filter" value="<?= $vendorFilter ?>">
            <div class="row mb">
                <button class="btn btn-primary btn-sm" type="submit" name="action" value="send_selected"
                        data-confirm="Send only the checked pending RFQ emails?">Send selected</button>
                <?php if ($pendingCount > 0): ?>
                    <button class="btn btn-sm" type="submit" name="action" value="send_all"
                            data-confirm="Send all <?= $pendingCount ?> waiting RFQ emails in this view?">
                        Send all waiting (<?= $pendingCount ?>)
                    </button>
                <?php endif; ?>
                <span class="muted small">Only pending rows can be selected; failed rows can be retried from their RFQ.</span>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th><input type="checkbox" id="queue-select-all" aria-label="Select all pending rows"></th>
                        <th>RFQ</th><th>Vendor</th><th>Email</th><th>Status</th>
                        <th class="right">Tries</th><th>Last activity</th><th class="right">Email</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($deliveries as $delivery): ?>
                        <tr>
                            <td>
                                <?php if ($delivery['status'] === 'pending'): ?>
                                    <input class="queue-pending" type="checkbox" name="recipient_ids[]"
                                           value="<?= (int) $delivery['id'] ?>" aria-label="Select RFQ delivery to <?= h($delivery['vendor_name']) ?>">
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="rfq.php?id=<?= (int) $delivery['rfq_id'] ?>"><strong><?= h($delivery['rfq_title']) ?></strong></a>
                                <div class="small muted">#<?= (int) $delivery['rfq_id'] ?> · due <?= h($delivery['due_date'] ?: '—') ?></div>
                            </td>
                            <td>
                                <a href="vendor.php?id=<?= (int) $delivery['vendor_id'] ?>"><?= h($delivery['vendor_name']) ?></a>
                                <div class="small muted mono"><?= h($delivery['vendor_code']) ?></div>
                            </td>
                            <td class="small"><?= h($delivery['email'] ?: '—') ?></td>
                            <td>
                                <span class="badge <?= h($delivery['status']) ?>"><?= h($delivery['status']) ?></span>
                                <?php if ($delivery['last_error'] && $delivery['status'] === 'failed'): ?>
                                    <div class="small muted"><?= h($delivery['last_error']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="right"><?= (int) $delivery['attempts'] ?></td>
                            <td class="small muted nowrap"><?= h(fmt_dt($delivery['sent_at'] ?: $delivery['created_at'])) ?></td>
                            <td class="right">
                                <?php if ($delivery['status'] === 'sent'): ?>
                                    <a class="btn btn-sm" href="rfq-email.php?recipient_id=<?= (int) $delivery['id'] ?>">View email</a>
                                <?php else: ?>
                                    <a class="btn btn-sm" href="rfq.php?id=<?= (int) $delivery['rfq_id'] ?>">Open RFQ</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </form>
    <?php endif; ?>
</div>

<script>
(() => {
    const master = document.getElementById('queue-select-all');
    if (!master) return;
    const boxes = [...document.querySelectorAll('.queue-pending')];
    master.addEventListener('change', () => boxes.forEach(box => { box.checked = master.checked; }));
    boxes.forEach(box => box.addEventListener('change', () => {
        master.checked = boxes.length > 0 && boxes.every(item => item.checked);
        master.indeterminate = boxes.some(item => item.checked) && !master.checked;
    }));
})();
</script>

<?php page_end(); ?>
