<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

set_time_limit(300);

$pdo = getDB();
$batchId = (int) ($_GET['id'] ?? $_POST['batch_id'] ?? 0);

$stmt = $pdo->prepare('SELECT * FROM batches WHERE id = ?');
$stmt->execute([$batchId]);
$batch = $stmt->fetch();

if (!$batch) {
    flash('error', 'That batch does not exist.');
    redirect('index.php');
}

/* ---------------- Actions ---------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'send') {
        $tally = deliver_batch($batchId, 'pending');
        flash(
            $tally['failed'] ? 'warn' : 'success',
            "Run finished: {$tally['sent']} delivered, {$tally['failed']} failed, {$tally['blocked']} blocked."
        );
    }

    if ($action === 'retry') {
        $tally = deliver_batch($batchId, 'failed');
        flash(
            $tally['failed'] ? 'warn' : 'success',
            "Retry finished: {$tally['sent']} recovered, {$tally['failed']} still failing."
        );
    }

    if ($action === 'resend') {
        $result = deliver((int) ($_POST['po_id'] ?? 0), true);
        flash($result['ok'] ? 'success' : 'error', 'Resend: ' . $result['detail']);
    }

    if ($action === 'delete_po') {
        delete_po((int) ($_POST['po_id'] ?? 0));
        flash('success', 'Purchase order deleted, with its delivery records.');
        redirect('batch.php?id=' . $batchId);
    }

    if ($action === 'delete') {
        [$pos, $deliveries] = delete_batch($batchId);
        flash(
            'success',
            'Batch deleted, with ' . $pos . ' purchase order(s)'
            . ($deliveries ? ' and ' . $deliveries . ' delivery record(s)' : '') . '.'
        );
        redirect('index.php');
    }

    redirect('batch.php?id=' . $batchId);
}

$stats = batch_stats($batchId);

$stmt = $pdo->prepare(
    "SELECT p.*, v.code AS v_code, v.name AS v_name, v.email AS v_email
       FROM pos p
  LEFT JOIN vendors v ON v.id = p.vendor_id
      WHERE p.batch_id = ?
   ORDER BY CASE p.status
                WHEN 'failed' THEN 0
                WHEN 'unmatched' THEN 1
                WHEN 'pending' THEN 2
                WHEN 'sending' THEN 3
                ELSE 4
            END, p.id"
);
$stmt->execute([$batchId]);
$pos = $stmt->fetchAll();

$pct = $stats['total'] ? (int) round($stats['sent'] / $stats['total'] * 100) : 0;

page_start('Batch · ' . $batch['label'], 'dashboard', 'batch');
?>

<div class="card">
    <div class="card-head">
        <div>
            <h2><?= h($batch['label']) ?></h2>
            <div class="muted small">Created <?= h(fmt_dt($batch['created_at'])) ?> · <?= $stats['total'] ?> purchase orders</div>
        </div>
        <span class="spacer"></span>
        <a class="btn btn-sm" href="download.php?type=log&id=<?= $batchId ?>">Export delivery log</a>
    </div>

    <div class="bar" style="height:10px">
        <?php foreach (['sent', 'failed', 'unmatched', 'pending'] as $key):
            $n = (int) $stats[$key];
            if (!$n) continue;
            $w = $stats['total'] ? $n / $stats['total'] * 100 : 0; ?>
            <span class="s-<?= $key ?>" style="width:<?= $w ?>%"></span>
        <?php endforeach; ?>
    </div>

    <div class="legend">
        <span><i style="background:#16a06a"></i><?= $stats['sent'] ?> delivered</span>
        <span><i style="background:#e04b3c"></i><?= $stats['failed'] ?> failed</span>
        <span><i style="background:#e0a127"></i><?= $stats['unmatched'] ?> unmatched</span>
        <span><i style="background:#c7cfdf"></i><?= $stats['pending'] ?> waiting</span>
        <span class="spacer"></span>
        <strong><?= $pct ?>%</strong>
    </div>

    <div class="row mt">
        <?php if ($stats['pending'] > 0): ?>
            <form method="post" data-busy>
                <?= csrf_field() ?>
                <input type="hidden" name="batch_id" value="<?= $batchId ?>">
                <input type="hidden" name="action" value="send">
                <button class="btn btn-primary" type="submit"
                        data-confirm="Send <?= $stats['pending'] ?> purchase order(s) to their vendors?">
                    Send remaining (<?= $stats['pending'] ?>)
                </button>
            </form>
        <?php endif; ?>

        <?php if ($stats['failed'] > 0): ?>
            <form method="post" data-busy>
                <?= csrf_field() ?>
                <input type="hidden" name="batch_id" value="<?= $batchId ?>">
                <input type="hidden" name="action" value="retry">
                <button class="btn" type="submit" data-confirm="Retry <?= $stats['failed'] ?> failed delivery(s)?">
                    Retry failed (<?= $stats['failed'] ?>)
                </button>
            </form>
        <?php endif; ?>

        <?php if ($stats['unmatched'] > 0): ?>
            <a class="btn" href="vendors.php">Fix vendor master (<?= $stats['unmatched'] ?> unmatched)</a>
        <?php endif; ?>

        <a class="btn" href="batch-new.php">Upload another batch</a>

        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="batch_id" value="<?= $batchId ?>">
            <input type="hidden" name="action" value="delete">
            <button class="btn btn-danger" type="submit"
                    data-confirm="Delete this whole batch? Its purchase orders and delivery records are deleted too.">Delete batch</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h2>Deliveries</h2>
        <span class="spacer"></span>
        <span class="muted small">One PO, one vendor, one receipt.</span>
    </div>

    <?php if (!$pos): ?>
        <div class="empty"><strong>Empty batch</strong>No purchase orders were attached.</div>
    <?php else: ?>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>PO number</th>
                        <th>Document</th>
                        <th>Vendor</th>
                        <th>Recipient</th>
                        <th>Status</th>
                        <th class="right">Tries</th>
                        <th>Last activity</th>
                        <th class="right"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pos as $po): ?>
                    <tr class="<?= $po['status'] === 'failed' ? 'failed' : ($po['status'] === 'unmatched' ? 'unmatched' : '') ?>">
                        <td class="mono">
                            <a href="po.php?id=<?= (int) $po['id'] ?>"><?= h($po['po_no'] ?: '—') ?></a>
                        </td>
                        <td class="small"><?= h($po['file_name']) ?></td>
                        <td>
                            <?php if ($po['v_code']): ?>
                                <a href="vendor.php?id=<?= (int) $po['vendor_id'] ?>"><?= h($po['v_name']) ?></a>
                                <div class="small muted mono"><?= h($po['v_code']) ?></div>
                            <?php else: ?>
                                <span class="muted">Not matched</span>
                                <?php if ($po['vendor_code_raw']): ?>
                                    <div class="small muted mono">read: <?= h($po['vendor_code_raw']) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td class="small"><?= h($po['v_email'] ?: '—') ?></td>
                        <td>
                            <span class="badge <?= h($po['status']) ?>"><?= h($po['status']) ?></span>
                            <?php if ($po['last_error']): ?>
                                <div class="small muted"><?= h($po['last_error']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="right"><?= (int) $po['attempts'] ?></td>
                        <td class="small muted nowrap"><?= h(fmt_dt($po['sent_at'] ?: $po['created_at'])) ?></td>
                        <td class="right nowrap">
                            <a class="btn btn-sm" href="po.php?id=<?= (int) $po['id'] ?>">View</a>
                            <?php if ($po['status'] === 'sent'): ?>
                                <form method="post" style="display:inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="batch_id" value="<?= $batchId ?>">
                                    <input type="hidden" name="po_id" value="<?= (int) $po['id'] ?>">
                                    <input type="hidden" name="action" value="resend">
                                    <button class="btn btn-sm" type="submit"
                                            data-confirm="Send this PO again? The vendor will receive a duplicate.">Resend</button>
                                </form>
                            <?php elseif ($po['status'] === 'failed'): ?>
                                <form method="post" style="display:inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="batch_id" value="<?= $batchId ?>">
                                    <input type="hidden" name="po_id" value="<?= (int) $po['id'] ?>">
                                    <input type="hidden" name="action" value="resend">
                                    <button class="btn btn-sm" type="submit">Try now</button>
                                </form>
                            <?php endif; ?>
                            <form method="post" style="display:inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="batch_id" value="<?= $batchId ?>">
                                <input type="hidden" name="po_id" value="<?= (int) $po['id'] ?>">
                                <input type="hidden" name="action" value="delete_po">
                                <button class="btn btn-sm btn-danger" type="submit"
                                        data-confirm="Delete this PO and its delivery records?">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php page_end(); ?>
