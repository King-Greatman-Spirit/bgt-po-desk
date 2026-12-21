<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();

$stmt = $pdo->prepare('SELECT * FROM vendors WHERE id = ?');
$stmt->execute([(int) ($_GET['id'] ?? 0)]);
$vendor = $stmt->fetch();

if (!$vendor) {
    flash('error', 'That vendor does not exist.');
    redirect('vendors.php');
}

$stmt = $pdo->prepare(
    'SELECT p.*, b.label AS batch_label
       FROM pos p
       JOIN batches b ON b.id = p.batch_id
      WHERE p.vendor_id = ?
   ORDER BY p.id DESC'
);
$stmt->execute([$vendor['id']]);
$pos = $stmt->fetchAll();

$stmt = $pdo->prepare(
    'SELECT d.*, p.po_no, p.id AS po_ref
       FROM deliveries d
  LEFT JOIN pos p ON p.id = d.po_id
      WHERE d.vendor_id = ? OR p.vendor_id = ?
   ORDER BY d.id DESC
      LIMIT 50'
);
$stmt->execute([$vendor['id'], $vendor['id']]);
$deliveries = $stmt->fetchAll();

$sent = count(array_filter($pos, static fn($p) => $p['status'] === 'sent'));

page_start('Vendor · ' . $vendor['name'], 'vendors', 'vendors');
?>

<div class="row">
    <a class="btn btn-sm" href="vendors.php">← Vendors</a>
    <span class="spacer"></span>
    <a class="btn btn-sm" href="vendors.php?edit=<?= (int) $vendor['id'] ?>">Edit</a>
</div>

<div class="grid-2 mt">
    <div class="card">
        <div class="card-head">
            <h2>Details</h2>
            <span class="spacer"></span>
            <?php if ((int) $vendor['is_active'] === 1): ?>
                <span class="badge sent">active</span>
            <?php else: ?>
                <span class="badge pending">inactive</span>
            <?php endif; ?>
        </div>

        <div class="table-scroll">
            <table>
                <thead><tr><th style="width:170px">Field</th><th>Value</th></tr></thead>
                <tbody>
                    <tr><td><strong>Code</strong></td><td class="mono"><?= h($vendor['code']) ?></td></tr>
                    <tr><td><strong>Name</strong></td><td><?= h($vendor['name']) ?></td></tr>
                    <tr><td><strong>Email</strong></td><td><?= h($vendor['email'] ?: '—') ?></td></tr>
                    <tr>
                        <td><strong>Categories</strong></td>
                        <td>
                            <?php if ($vendor['category']): ?>
                                <?php foreach (category_list($vendor['category']) as $cat): ?>
                                    <span class="badge pending"><?= h($cat) ?></span>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="muted small">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr><td><strong>Added</strong></td><td><?= h(fmt_dt($vendor['created_at'])) ?></td></tr>
                    <tr><td><strong>Purchase orders</strong></td><td><?= count($pos) ?> (<?= $sent ?> delivered)</td></tr>
                    <tr><td><strong>Delivery attempts</strong></td><td><?= count($deliveries) ?></td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2>Delivery history</h2>
        <?php if (!$deliveries): ?>
            <p class="muted small mt">No emails sent to this vendor yet.</p>
        <?php else: ?>
            <div class="table-scroll mt">
                <table>
                    <thead><tr><th>When</th><th>PO</th><th>To</th><th>Result</th><th class="right"></th></tr></thead>
                    <tbody>
                    <?php foreach ($deliveries as $d): ?>
                        <tr>
                            <td class="small nowrap muted"><?= h(fmt_dt($d['created_at'])) ?></td>
                            <td class="mono small"><?= h($d['po_no'] ?: '—') ?></td>
                            <td class="small"><?= h($d['email'] ?: '—') ?></td>
                            <td>
                                <span class="badge <?= h($d['status']) ?>"><?= h($d['status']) ?></span>
                                <?php if ($d['detail']): ?>
                                    <div class="small muted"><?= h($d['detail']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="right">
                                <?php if ($d['po_ref']): ?>
                                    <a class="btn btn-sm" href="po.php?id=<?= (int) $d['po_ref'] ?>">View</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h2>Purchase orders</h2>
        <span class="spacer"></span>
        <span class="muted small">One row per PO sent to this vendor.</span>
    </div>

    <?php if (!$pos): ?>
        <div class="empty"><strong>None yet</strong>No purchase order has been addressed to this vendor.</div>
    <?php else: ?>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr><th>PO number</th><th>Batch</th><th>Document</th><th>Status</th><th class="right">Tries</th><th>Last activity</th><th></th></tr>
                </thead>
                <tbody>
                <?php foreach ($pos as $po): ?>
                    <tr>
                        <td class="mono"><a href="po.php?id=<?= (int) $po['id'] ?>"><?= h($po['po_no'] ?: '#' . $po['id']) ?></a></td>
                        <td class="small"><a href="batch.php?id=<?= (int) $po['batch_id'] ?>"><?= h($po['batch_label']) ?></a></td>
                        <td class="small"><?= h($po['file_name']) ?></td>
                        <td><span class="badge <?= h($po['status']) ?>"><?= h($po['status']) ?></span></td>
                        <td class="right"><?= (int) $po['attempts'] ?></td>
                        <td class="small muted nowrap"><?= h(fmt_dt($po['sent_at'] ?: $po['created_at'])) ?></td>
                        <td class="right"><a class="btn btn-sm" href="po.php?id=<?= (int) $po['id'] ?>">View</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php page_end(); ?>
