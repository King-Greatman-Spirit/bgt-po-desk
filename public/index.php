<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();

$totals = $pdo->query(
    "SELECT
        COUNT(*) AS total,
        SUM(status = 'sent')      AS sent,
        SUM(status = 'failed')    AS failed,
        SUM(status = 'unmatched') AS unmatched,
        SUM(status = 'pending')   AS pending
     FROM pos"
)->fetch() ?: [];

$batchCount = (int) $pdo->query('SELECT COUNT(*) FROM batches')->fetchColumn();
$vendorCount = (int) $pdo->query('SELECT COUNT(*) FROM vendors WHERE is_active = 1')->fetchColumn();

$recent = $pdo->query(
    "SELECT b.*,
            (SELECT COUNT(*) FROM pos p WHERE p.batch_id = b.id) AS total,
            (SELECT COUNT(*) FROM pos p WHERE p.batch_id = b.id AND p.status = 'sent') AS sent,
            (SELECT COUNT(*) FROM pos p WHERE p.batch_id = b.id AND p.status IN ('failed','unmatched')) AS issues
       FROM batches b
   ORDER BY b.id DESC
      LIMIT 8"
)->fetchAll();

page_start('Overview', 'dashboard', 'overview');
?>

<?php if (setting('mail_driver') === 'log'): ?>
    <div class="banner">
        <strong>Demo mode.</strong> Every delivery is written to <span class="mono">storage/outbox</span>
        instead of being emailed. The document, the recipient and the receipt are all real — the transport is not.
        Switch to SMTP in <span class="mono">app/db.php</span> defaults or the settings table when you go live.
    </div>
<?php endif; ?>

<div class="stats">
    <div class="stat"><div class="k">Purchase orders</div><div class="v"><?= (int) ($totals['total'] ?? 0) ?></div></div>
    <div class="stat"><div class="k">Delivered</div><div class="v ok"><?= (int) ($totals['sent'] ?? 0) ?></div></div>
    <div class="stat"><div class="k">Failed</div><div class="v bad"><?= (int) ($totals['failed'] ?? 0) ?></div></div>
    <div class="stat"><div class="k">Needs matching</div><div class="v warn"><?= (int) ($totals['unmatched'] ?? 0) ?></div></div>
</div>

<div class="row mt">
    <a class="btn btn-primary" href="batch-new.php">Upload a batch</a>
    <a class="btn" href="vendors.php">Vendor master (<?= $vendorCount ?>)</a>
    <span class="spacer"></span>
    <span class="muted small"><?= $batchCount ?> batch<?= $batchCount === 1 ? '' : 'es' ?> on record</span>
</div>

<div class="card mt">
    <div class="card-head">
        <h2>Batches</h2>
        <span class="spacer"></span>
        <span class="muted small">Upload → preview matches → send → retry</span>
    </div>

    <?php if (!$recent): ?>
        <div class="empty">
            <strong>No batches yet</strong>
            Upload your first set of purchase order PDFs to begin.
        </div>
    <?php else: ?>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Batch</th>
                        <th>Created</th>
                        <th class="right">POs</th>
                        <th class="right">Delivered</th>
                        <th class="right">Issues</th>
                        <th>Progress</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($recent as $b):
                    $total = (int) $b['total'];
                    $sent = (int) $b['sent'];
                    $pct = $total ? (int) round($sent / $total * 100) : 0;
                ?>
                    <tr>
                        <td><a href="batch.php?id=<?= (int) $b['id'] ?>"><strong><?= h($b['label']) ?></strong></a></td>
                        <td class="nowrap muted"><?= h(fmt_dt($b['created_at'])) ?></td>
                        <td class="right"><?= $total ?></td>
                        <td class="right"><?= $sent ?></td>
                        <td class="right"><?= (int) $b['issues'] ?: '—' ?></td>
                        <td style="min-width:120px">
                            <div class="bar"><span class="s-sent" style="width:<?= $pct ?>%"></span></div>
                            <div class="small muted"><?= $pct ?>%</div>
                        </td>
                        <td class="right nowrap">
                            <a class="btn btn-sm" href="batch.php?id=<?= (int) $b['id'] ?>">Open</a>
                            <form method="post" action="batch.php" style="display:inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="batch_id" value="<?= (int) $b['id'] ?>">
                                <input type="hidden" name="action" value="delete">
                                <button class="btn btn-sm btn-danger" type="submit"
                                        data-confirm="Delete this batch? Its purchase orders and delivery records are deleted too.">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2>How it works</h2>
    <div class="grid-3 mt">
        <div>
            <strong>1. Upload</strong>
            <p class="muted small">Drop the PO PDFs. Each file is read for its PO number and vendor code.</p>
        </div>
        <div>
            <strong>2. Check the matches</strong>
            <p class="muted small">Nothing sends until you approve. Unmatched files wait for a human.</p>
        </div>
        <div>
            <strong>3. Send and prove</strong>
            <p class="muted small">One PO per vendor. Every delivery becomes a row you can retry or export.</p>
        </div>
    </div>
</div>

<?php page_end(); ?>
