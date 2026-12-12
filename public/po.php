<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();

$stmt = $pdo->prepare(
    'SELECT p.*, v.code AS v_code, v.name AS v_name, v.email AS v_email, b.label AS batch_label
       FROM pos p
  LEFT JOIN vendors v ON v.id = p.vendor_id
  LEFT JOIN batches b ON b.id = p.batch_id
      WHERE p.id = ?'
);
$stmt->execute([(int) ($_GET['id'] ?? 0)]);
$po = $stmt->fetch();

if (!$po) {
    flash('error', 'That purchase order does not exist.');
    redirect('index.php');
}

$stmt = $pdo->prepare('SELECT * FROM deliveries WHERE po_id = ? ORDER BY id DESC');
$stmt->execute([$po['id']]);
$deliveries = $stmt->fetchAll();

$path = BGT_ROOT . '/storage/pos/' . $po['file_path'];
$text = is_file($path) ? trim(pdf_text($path)) : '';

page_start('PO · ' . ($po['po_no'] ?: ('#' . $po['id'])), 'dashboard', 'po');
?>

<div class="row">
    <a class="btn btn-sm" href="batch.php?id=<?= (int) $po['batch_id'] ?>">← <?= h($po['batch_label']) ?></a>
</div>

<div class="grid-2 mt">
    <div class="card">
        <div class="card-head">
            <h2>Details</h2>
            <span class="spacer"></span>
            <span class="badge <?= h($po['status']) ?>"><?= h($po['status']) ?></span>
        </div>

        <dl class="kv">
            <dt>PO number</dt><dd class="mono"><?= h($po['po_no'] ?: '—') ?></dd>
            <dt>Vendor</dt><dd><?= h($po['v_name'] ?: 'Not matched') ?></dd>
            <dt>Vendor code</dt><dd class="mono"><?= h($po['v_code'] ?: ($po['vendor_code_raw'] ?: '—')) ?></dd>
            <dt>Recipient</dt><dd><?= h($po['v_email'] ?: '—') ?></dd>
            <dt>File</dt><dd><?= h($po['file_name']) ?></dd>
            <dt>Attempts</dt><dd><?= (int) $po['attempts'] ?></dd>
            <dt>Delivered</dt><dd><?= h(fmt_dt($po['sent_at'])) ?></dd>
            <dt>Created</dt><dd><?= h(fmt_dt($po['created_at'])) ?></dd>
            <?php if ($po['last_error']): ?>
                <dt>Last error</dt><dd style="color:var(--bad)"><?= h($po['last_error']) ?></dd>
            <?php endif; ?>
        </dl>

        <div class="row mt">
            <a class="btn btn-sm" href="download.php?type=pdf&id=<?= (int) $po['id'] ?>" target="_blank">Open PDF</a>
        </div>
    </div>

    <div class="card">
        <h2>Delivery history</h2>
        <?php if (!$deliveries): ?>
            <p class="muted small mt">No attempts yet.</p>
        <?php else: ?>
            <div class="table-scroll mt">
                <table>
                    <thead><tr><th>When</th><th>To</th><th>Result</th><th>Detail</th></tr></thead>
                    <tbody>
                    <?php foreach ($deliveries as $d): ?>
                        <tr>
                            <td class="small nowrap muted"><?= h(fmt_dt($d['created_at'])) ?></td>
                            <td class="small"><?= h($d['email'] ?: '—') ?></td>
                            <td><span class="badge <?= h($d['status']) ?>"><?= h($d['status']) ?></span></td>
                            <td class="small muted"><?= h($d['detail'] ?: '') ?></td>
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
        <h2>What the system read from the PDF</h2>
        <span class="spacer"></span>
        <span class="muted small"><?= $text === '' ? 'No readable text' : strlen($text) . ' characters' ?></span>
    </div>

    <?php if ($text === ''): ?>
        <div class="note note-warn">
            This file returned no text. It is probably a scan. It still needs a human decision — the system will not guess.
        </div>
    <?php else: ?>
        <pre class="extract"><?= h($text) ?></pre>
    <?php endif; ?>
</div>

<?php page_end(); ?>
