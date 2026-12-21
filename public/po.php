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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        $poNo = normalise_code((string) ($_POST['po_no'] ?? ''));
        $vendorId = (int) ($_POST['vendor_id'] ?? 0);

        $pdo->prepare('UPDATE pos SET po_no = ?, vendor_id = ? WHERE id = ?')
            ->execute([$poNo !== '' ? $poNo : null, $vendorId > 0 ? $vendorId : null, $po['id']]);

        if ($vendorId > 0 && $po['status'] === 'unmatched') {
            $pdo->prepare("UPDATE pos SET status = 'pending', last_error = NULL WHERE id = ?")->execute([$po['id']]);
        }

        flash('success', 'PO details saved.');
        redirect('po.php?id=' . $po['id']);
    }

    if ($action === 'delete') {
        delete_po((int) $po['id']);
        flash('success', 'Purchase order deleted, with its delivery records.');
        redirect('batch.php?id=' . $po['batch_id']);
    }
}

$allVendors = $pdo->query('SELECT id, code, name FROM vendors ORDER BY name')->fetchAll();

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

        <?php
        $detailRows = [
            'PO number'   => ['mono', $po['po_no'] ?: '—'],
            'Vendor'      => ['', $po['v_name'] ?: 'Not matched'],
            'Vendor code' => ['mono', $po['v_code'] ?: ($po['vendor_code_raw'] ?: '—')],
            'Recipient'   => ['', $po['v_email'] ?: '—'],
            'File'        => ['', $po['file_name']],
            'Attempts'    => ['', (string) (int) $po['attempts']],
            'Delivered'   => ['', fmt_dt($po['sent_at'])],
            'Created'     => ['', fmt_dt($po['created_at'])],
        ];
        if ($po['last_error']) {
            $detailRows['Last error'] = ['error', $po['last_error']];
        }
        ?>

        <div class="table-scroll">
            <table>
                <thead><tr><th style="width:170px">Field</th><th>Value</th></tr></thead>
                <tbody>
                <?php foreach ($detailRows as $label => [$style, $value]): ?>
                    <tr>
                        <td><strong><?= h($label) ?></strong></td>
                        <td class="<?= $style === 'mono' ? 'mono' : '' ?>"<?= $style === 'error' ? ' style="color:var(--bad)"' : '' ?>>
                            <?= h($value) ?>
                            <?php if ($label === 'Vendor' && $po['vendor_id']): ?>
                                <a class="btn btn-sm" style="margin-left:8px" href="vendor.php?id=<?= (int) $po['vendor_id'] ?>">View</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <form method="post" class="stack mt">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">

            <div class="grid-2">
                <div class="field">
                    <label for="po_no">PO number</label>
                    <input id="po_no" name="po_no" type="text" value="<?= h($po['po_no'] ?? '') ?>" placeholder="e.g. 9004">
                    <span class="hint">Correct it here when the document did not give one.</span>
                </div>
                <div class="field">
                    <label for="vendor_id">Vendor</label>
                    <select id="vendor_id" name="vendor_id">
                        <option value="0">— not matched —</option>
                        <?php foreach ($allVendors as $v): ?>
                            <option value="<?= (int) $v['id'] ?>" <?= (int) ($po['vendor_id'] ?? 0) === (int) $v['id'] ? 'selected' : '' ?>>
                                <?= h($v['name']) ?> (<?= h($v['code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="row">
                <button class="btn btn-primary" type="submit">Save details</button>
                <a class="btn" href="download.php?type=pdf&id=<?= (int) $po['id'] ?>" target="_blank">Open PDF</a>
            </div>
        </form>

        <form method="post" class="mt">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <button class="btn btn-danger" type="submit"
                    data-confirm="Delete this purchase order and its delivery records?">Delete this PO</button>
        </form>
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
        <h2>The document</h2>
        <span class="spacer"></span>
        <a class="btn btn-sm" href="download.php?type=pdf&id=<?= (int) $po['id'] ?>" target="_blank">Open in a new tab</a>
    </div>
    <embed class="mt" src="download.php?type=pdf&id=<?= (int) $po['id'] ?>" type="application/pdf"
           style="width:100%;height:640px;border:0;border-radius:8px">
    <p class="muted small">If the preview stays blank, use “Open in a new tab”.</p>
</div>

<div class="card">
    <div class="card-head">
        <h2>What the system read from the PDF</h2>
        <span class="spacer"></span>
        <span class="muted small"><?= $text === '' ? 'No readable text' : strlen($text) . ' characters' ?></span>
    </div>

    <?php if ($text === ''): ?>
        <div class="note note-warn">
            This file returned no text. It is probably a scan and OCR could not read it.
            It needs a human decision — the system will not guess.
        </div>
    <?php else: ?>
        <?php $details = parse_po_details($text); ?>

        <?php if (!$details['fields'] && !$details['items']): ?>
            <div class="note note-info">Nothing structured could be recognised. The raw text is below.</div>
        <?php endif; ?>

        <?php if ($details['fields']): ?>
            <div class="table-scroll">
                <table>
                    <thead><tr><th style="width:220px">Field</th><th>Value read</th></tr></thead>
                    <tbody>
                    <?php foreach ($details['fields'] as $label => $value): ?>
                        <tr><td><strong><?= h($label) ?></strong></td><td><?= h($value) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?php if ($details['items']): ?>
            <h3 class="small mt" style="margin-bottom:8px">Line items</h3>
            <div class="table-scroll">
                <table>
                    <thead><tr><th>#</th><th>Description</th><th class="right">Qty</th><th class="right">Unit price</th><th class="right">Amount</th></tr></thead>
                    <tbody>
                    <?php foreach ($details['items'] as $item): ?>
                        <tr>
                            <td><?= h($item['no']) ?></td>
                            <td><?= h($item['description']) ?></td>
                            <td class="right"><?= h($item['qty']) ?></td>
                            <td class="right"><?= h($item['unit_price']) ?></td>
                            <td class="right"><?= h($item['amount']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <details class="mt">
            <summary class="muted small" style="cursor:pointer">Raw extracted text</summary>
            <pre class="extract mt"><?= h($text) ?></pre>
        </details>
    <?php endif; ?>
</div>

<?php page_end(); ?>
