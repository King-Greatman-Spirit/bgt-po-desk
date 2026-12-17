<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();
$maxFiles = 200;

if (isset($_GET['discard'])) {
    unset($_SESSION['draft']);
    flash('info', 'Draft discarded. Nothing was created.');
    redirect('batch-new.php');
}

$draft = $_SESSION['draft'] ?? null;

/* ------------------------------------------------------------
 * Step 1 — receive files, read them, build a preview
 * ---------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'analyse') {
    csrf_check();

    $files = $_FILES['pdfs'] ?? null;
    $label = trim((string) ($_POST['label'] ?? '')) ?: 'Batch ' . date('Y-m-d H:i');

    if (!$files || !is_array($files['name']) || count($files['name']) === 0 || $files['name'][0] === '') {
        flash('error', 'Select at least one PDF.');
        redirect('batch-new.php');
    }

    if (count($files['name']) > $maxFiles) {
        flash('error', "That is more than $maxFiles files. Split the batch.");
        redirect('batch-new.php');
    }

    /* Optional manifest: po_no,vendor_code — the reliable path */
    $manifest = [];
    if (!empty($_FILES['manifest']['tmp_name'])) {
        if (($fh = fopen($_FILES['manifest']['tmp_name'], 'r')) !== false) {
            $head = array_map(static fn($c) => strtolower(trim((string) $c)), fgetcsv($fh) ?: []);
            $ix = array_flip($head);
            while (($row = fgetcsv($fh)) !== false) {
                $poNo = normalise_code((string) ($row[$ix['po_no'] ?? -1] ?? ''));
                $code = normalise_code((string) ($row[$ix['vendor_code'] ?? -1] ?? ''));
                if ($poNo !== '' && $code !== '') {
                    $manifest[$poNo] = $code;
                }
            }
            fclose($fh);
        }
    }

    $token = bin2hex(random_bytes(6));
    $tmpDir = BGT_STORAGE . '/tmp/' . $token;
    mkdir($tmpDir, 0775, true);

    $rows = [];
    $seenPo = [];

    foreach ($files['name'] as $i => $originalName) {
        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            continue;
        }

        $originalName = basename((string) $originalName);
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $originalName) ?: ('file-' . $i . '.pdf');
        $target = $tmpDir . '/' . $i . '-' . $safe;

        if (!move_uploaded_file($files['tmp_name'][$i], $target)) {
            continue;
        }

        $read = pdf_extract($target);
        $text = $read['text'];
        $found = extract_fields($text);

        $nameTokens = tokens_from_filename($originalName);

        /* PO number: prefer one that the manifest knows, then any read from the page,
           then one that appears in the filename. */
        $poNo = null;
        $manifestCode = null;

        foreach ($found['po_nos'] as $candidate) {
            if (isset($manifest[$candidate])) {
                $poNo = $candidate;
                $manifestCode = $manifest[$candidate];
                break;
            }
        }
        if ($poNo === null && $found['po_nos']) {
            $poNo = $found['po_nos'][0];
        }
        if ($poNo === null) {
            foreach ($nameTokens as $candidate) {
                if (isset($manifest[$candidate])) {
                    $poNo = $candidate;
                    $manifestCode = $manifest[$candidate];
                    break;
                }
            }
        }

        /* Vendor: manifest code first, then codes read off the page,
           then anything code-like in the filename, then vendor names. */
        $codeCandidates = array_values(array_unique(array_filter(array_merge(
            [$manifestCode],
            $found['vendor_codes'],
            $nameTokens
        ))));

        $nameCandidates = extract_vendor_names($text);

        [$vendor, $identifier, $how] = resolve_vendor_any($codeCandidates, $nameCandidates);

        $note = '';
        if ($read['source'] === 'ocr') {
            $note = 'Read by OCR';
        }
        if ($how === 'name') {
            $note = trim($note . ' · matched by vendor name', ' ·');
        }

        if ($poNo === null && $vendor === null) {
            $note = $read['source'] === 'none'
                ? 'No readable text (scanned? OCR not available)'
                : 'No PO number or vendor identifier found';
        } elseif ($vendor === null) {
            $note = $identifier
                ? 'Vendor "' . $identifier . '" is not in the vendor master'
                : 'No vendor identifier found';
        }

        if ($poNo !== null && isset($seenPo[$poNo])) {
            $note = 'Duplicate PO number inside this batch';
            $vendor = null;
        }
        if ($poNo !== null) {
            $seenPo[$poNo] = true;
        }

        $rows[] = [
            'file'        => $originalName,
            'stored'      => $target,
            'po_no'       => $poNo,
            'vendor_code' => $vendor['code'] ?? $identifier,
            'vendor_id'   => $vendor['id'] ?? null,
            'vendor_name' => $vendor['name'] ?? '',
            'email'       => $vendor['email'] ?? '',
            'note'        => $note,
        ];
    }

    $_SESSION['draft'] = [
        'token' => $token,
        'label' => $label,
        'rows'  => $rows,
    ];

    redirect('batch-new.php?preview=1');
}

/* ------------------------------------------------------------
 * Step 2 — commit the preview into a real batch
 * ---------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    csrf_check();

    if (!$draft || empty($draft['rows'])) {
        flash('error', 'The preview expired. Upload again.');
        redirect('batch-new.php');
    }

    $overrides = $_POST['vendor'] ?? [];
    $batchId = (int) ($_POST['batch_id'] ?? 0);

    $pdo->beginTransaction();

    if ($batchId <= 0) {
        $pdo->prepare('INSERT INTO batches (label, note, created_by) VALUES (?, ?, ?)')
            ->execute([$draft['label'], 'Uploaded ' . count($draft['rows']) . ' files', current_user()['id']]);
        $batchId = (int) $pdo->lastInsertId();
    }

    $dir = BGT_STORAGE . '/pos/' . $batchId;
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $insert = $pdo->prepare(
        'INSERT INTO pos (batch_id, po_no, vendor_id, vendor_code_raw, file_name, file_path, status)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );

    foreach ($draft['rows'] as $i => $row) {
        $chosen = (int) ($overrides[$i] ?? 0);
        $vendorId = $chosen > 0 ? $chosen : ($row['vendor_id'] ? (int) $row['vendor_id'] : null);

        $target = $dir . '/' . basename($row['stored']);
        if (is_file($row['stored']) && !is_file($target)) {
            rename($row['stored'], $target);
        }
        $rel = $batchId . '/' . basename($target);

        $status = $vendorId ? 'pending' : 'unmatched';

        $insert->execute([
            $batchId,
            $row['po_no'],
            $vendorId,
            $row['vendor_code'] ?: null,
            $row['file'],
            $rel,
            $status,
        ]);
    }

    $pdo->commit();
    unset($_SESSION['draft']);

    flash('success', 'Batch created. Review the matches, then send.');
    redirect('batch.php?id=' . $batchId);
}

/* ------------------------------------------------------------
 * Views
 * ---------------------------------------------------------- */

$vendors = $pdo->query('SELECT id, code, name, email FROM vendors WHERE is_active = 1 ORDER BY code')->fetchAll();

page_start('New batch', 'batch', 'new-batch');

if ($draft && isset($_GET['preview'])):
    $rows = $draft['rows'];
    $matched = count(array_filter($rows, static fn($r) => (int) ($r['vendor_id'] ?? 0) > 0));
    $unmatched = count($rows) - $matched;
?>

    <div class="card">
        <div class="card-head">
            <h2>Preview — <?= h($draft['label']) ?></h2>
            <span class="spacer"></span>
            <span class="muted small"><?= count($rows) ?> files</span>
        </div>

        <div class="row">
            <span class="badge sent"><?= $matched ?> matched</span>
            <?php if ($unmatched): ?>
                <span class="badge unmatched"><?= $unmatched ?> need a human</span>
            <?php endif; ?>
            <span class="spacer"></span>
            <span class="muted small">Nothing has been sent yet.</span>
        </div>

        <form method="post" class="mt">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="batch_id" value="0">

            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>File</th>
                            <th>PO number</th>
                            <th>Vendor code</th>
                            <th style="min-width:240px">Send to</th>
                            <th>State</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $i => $row): ?>
                        <tr class="<?= $row['vendor_id'] ? '' : 'unmatched' ?>">
                            <td class="small"><?= h($row['file']) ?></td>
                            <td class="mono"><?= h($row['po_no'] ?: '—') ?></td>
                            <td class="mono"><?= h($row['vendor_code'] ?: '—') ?></td>
                            <td>
                                <select name="vendor[<?= $i ?>]">
                                    <option value="0">— leave unmatched —</option>
                                    <?php foreach ($vendors as $v): ?>
                                        <option value="<?= (int) $v['id'] ?>"
                                            <?= (int) $row['vendor_id'] === (int) $v['id'] ? 'selected' : '' ?>>
                                            <?= h($v['code'] . ' · ' . $v['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="small muted"><?= h($row['email'] ?: 'no email on record') ?></div>
                            </td>
                            <td>
                                <?php if ($row['vendor_id']): ?>
                                    <span class="badge pending">ready</span>
                                <?php else: ?>
                                    <span class="badge unmatched">unmatched</span>
                                    <div class="small muted"><?= h($row['note']) ?></div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="row mt">
                <button class="btn btn-primary" type="submit">Create batch — <?= count($rows) ?> PO<?= count($rows) === 1 ? '' : 's' ?></button>
                <a class="btn" href="batch-new.php?discard=1">Discard</a>
                <span class="spacer"></span>
                <span class="muted small">Unmatched rows are kept, not dropped. They never send.</span>
            </div>
        </form>
    </div>

<?php else: ?>

    <div class="card">
        <div class="card-head">
            <h2>Upload purchase orders</h2>
        </div>

        <form method="post" enctype="multipart/form-data" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="analyse">

            <div class="grid-2">
                <div class="field">
                    <label for="label">Batch label</label>
                    <input id="label" name="label" type="text" placeholder="Batch 2026-041" value="<?= h('Batch ' . date('Y-m-d')) ?>">
                </div>
                <div class="field">
                    <label for="manifest">Manifest CSV <span class="muted">(optional, recommended)</span></label>
                    <input id="manifest" name="manifest" type="file" accept=".csv,text/csv">
                    <span class="hint">Columns <span class="mono">po_no, vendor_code</span> — removes all guesswork.</span>
                </div>
            </div>

            <div class="field">
                <label for="pdfs">PO PDFs</label>
                <div class="dropzone">
                    <strong>Choose the PDFs for this batch</strong>
                    <span class="muted small">Text-based PDFs are read automatically. Scans are kept but flagged for a human.</span>
                    <div class="mt"><input id="pdfs" name="pdfs[]" type="file" accept="application/pdf" multiple required data-count="#filecount"></div>
                    <div class="small muted mt" id="filecount">No files chosen</div>
                </div>
            </div>

            <div class="row">
                <button class="btn btn-primary" type="submit">Read files and preview</button>
                <span class="spacer"></span>
                <span class="muted small">Nothing is sent at this step.</span>
            </div>
        </form>
    </div>

    <div class="card">
        <h2>What happens next</h2>
        <div class="grid-3 mt">
            <div><strong>Read</strong><p class="muted small">Each PDF is searched for a PO number and a vendor code.</p></div>
            <div><strong>Match</strong><p class="muted small">The vendor code is looked up in the vendor master — once, in one place.</p></div>
            <div><strong>Confirm</strong><p class="muted small">You see every match before a single email exists.</p></div>
        </div>
    </div>

<?php endif; ?>

<?php page_end(); ?>
