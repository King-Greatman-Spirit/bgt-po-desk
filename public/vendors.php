<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();
$editing = null;

/* ---------------- Actions ---------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $code = normalise_code((string) ($_POST['code'] ?? ''));
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $active = isset($_POST['is_active']) ? 1 : 0;

        if ($code === '' || $name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Vendor code, name and a valid email are all required.');
        } else {
            try {
                if ($id > 0) {
                    $pdo->prepare('UPDATE vendors SET code = ?, name = ?, email = ?, is_active = ? WHERE id = ?')
                        ->execute([$code, $name, $email, $active, $id]);
                    flash('success', 'Vendor ' . $code . ' updated.');
                } else {
                    $pdo->prepare('INSERT INTO vendors (code, name, email, is_active) VALUES (?, ?, ?, 1)')
                        ->execute([$code, $name, $email]);
                    flash('success', 'Vendor ' . $code . ' added.');
                }
            } catch (PDOException $e) {
                flash('error', 'That vendor code already exists.');
            }
        }
        redirect('vendors.php');
    }

    if ($action === 'toggle') {
        $pdo->prepare('UPDATE vendors SET is_active = 1 - is_active WHERE id = ?')
            ->execute([(int) ($_POST['id'] ?? 0)]);
        flash('success', 'Vendor status changed.');
        redirect('vendors.php');
    }

    if ($action === 'bulk_delete' || $action === 'bulk_deactivate') {
        $ids = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))));

        if (!$ids) {
            flash('warn', 'Nothing was selected.');
            redirect('vendors.php');
        }

        if ($action === 'bulk_deactivate') {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("UPDATE vendors SET is_active = 0 WHERE id IN ($marks)")->execute($ids);
            flash('success', count($ids) . ' vendor(s) deactivated.');
            redirect('vendors.php');
        }

        $deleted = 0;
        $kept = [];

        foreach ($ids as $id) {
            $stmt = $pdo->prepare('SELECT code FROM vendors WHERE id = ?');
            $stmt->execute([$id]);
            $code = $stmt->fetchColumn();
            if ($code === false) {
                continue;
            }

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM pos WHERE vendor_id = ?');
            $stmt->execute([$id]);
            $poCount = (int) $stmt->fetchColumn();

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM deliveries WHERE vendor_id = ?');
            $stmt->execute([$id]);
            $deliveryCount = (int) $stmt->fetchColumn();

            if ($poCount > 0 || $deliveryCount > 0) {
                $kept[] = $code;
                continue;
            }

            $pdo->prepare('DELETE FROM vendors WHERE id = ?')->execute([$id]);
            $deleted++;
        }

        $message = $deleted . ' vendor(s) deleted.';
        if ($kept) {
            $message .= ' Kept ' . count($kept) . ' with purchase order or delivery history ('
                . implode(', ', array_slice($kept, 0, 5)) . (count($kept) > 5 ? '…' : '')
                . ') — deactivate those instead.';
        }
        flash($kept ? 'warn' : 'success', $message);
        redirect('vendors.php');
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM pos WHERE vendor_id = ?');
        $stmt->execute([$id]);
        $poCount = (int) $stmt->fetchColumn();

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM deliveries WHERE vendor_id = ?');
        $stmt->execute([$id]);
        $deliveryCount = (int) $stmt->fetchColumn();

        if ($poCount > 0 || $deliveryCount > 0) {
            $parts = [];
            if ($poCount > 0) {
                $parts[] = $poCount . ' purchase order' . ($poCount === 1 ? '' : 's');
            }
            if ($deliveryCount > 0) {
                $parts[] = $deliveryCount . ' delivery record' . ($deliveryCount === 1 ? '' : 's');
            }
            flash(
                'warn',
                'That vendor has ' . implode(' and ', $parts) . '. Deactivate it instead — its history must stay intact.'
            );
        } else {
            $pdo->prepare('DELETE FROM vendors WHERE id = ?')->execute([$id]);
            flash('success', 'Vendor deleted. It had no purchase orders or delivery records.');
        }
        redirect('vendors.php');
    }

    if ($action === 'import' && isset($_FILES['csv'])) {
        $tmp = $_FILES['csv']['tmp_name'] ?? '';
        [$added, $updated, $skipped] = [0, 0, 0];

        if ($tmp && ($fh = fopen($tmp, 'r')) !== false) {
            $head = fgetcsv($fh) ?: [];
            $head = array_map(static fn($c) => strtolower(trim((string) $c)), $head);
            $ix = array_flip($head);

            while (($row = fgetcsv($fh)) !== false) {
                $code = normalise_code((string) ($row[$ix['code'] ?? -1] ?? ''));
                $name = trim((string) ($row[$ix['name'] ?? -1] ?? ''));
                $email = trim((string) ($row[$ix['email'] ?? -1] ?? ''));

                if ($code === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                    $skipped++;
                    continue;
                }

                $existing = find_vendor($code);
                if ($existing) {
                    $pdo->prepare('UPDATE vendors SET name = ?, email = ? WHERE id = ?')
                        ->execute([$name ?: $existing['name'], $email, $existing['id']]);
                    $updated++;
                } else {
                    $pdo->prepare('INSERT INTO vendors (code, name, email) VALUES (?, ?, ?)')
                        ->execute([$code, $name ?: $code, $email]);
                    $added++;
                }
            }
            fclose($fh);
            flash('success', "Import finished: $added added, $updated updated, $skipped skipped.");
        } else {
            flash('error', 'Could not read that file.');
        }
        redirect('vendors.php');
    }
}

if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare('SELECT * FROM vendors WHERE id = ?');
    $stmt->execute([(int) $_GET['edit']]);
    $editing = $stmt->fetch() ?: null;
}

$search = trim((string) ($_GET['q'] ?? ''));
if ($search !== '') {
    $stmt = $pdo->prepare('SELECT * FROM vendors WHERE code LIKE ? OR name LIKE ? ORDER BY code');
    $stmt->execute(['%' . $search . '%', '%' . $search . '%']);
} else {
    $stmt = $pdo->query('SELECT * FROM vendors ORDER BY code');
}
$vendors = $stmt->fetchAll();

page_start('Vendors', 'vendors', 'vendors');
?>

<div class="grid-2">
    <div class="card">
        <div class="card-head">
            <h2><?= $editing ? 'Edit vendor' : 'Add vendor' ?></h2>
            <?php if ($editing): ?>
                <span class="spacer"></span>
                <a class="btn btn-sm" href="vendors.php">Cancel</a>
            <?php endif; ?>
        </div>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">

            <div class="grid-2">
                <div class="field">
                    <label for="code">Vendor code</label>
                    <input id="code" name="code" type="text" required
                           value="<?= h($editing['code'] ?? '') ?>" placeholder="BGT-V0001">
                    <span class="hint">Must match the code printed on the PO.</span>
                </div>
                <div class="field">
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" required
                           value="<?= h($editing['email'] ?? '') ?>" placeholder="vendor@example.com">
                </div>
            </div>

            <div class="field">
                <label for="name">Vendor name</label>
                <input id="name" name="name" type="text" required value="<?= h($editing['name'] ?? '') ?>">
            </div>

            <?php if ($editing): ?>
                <label class="row small"><input type="checkbox" name="is_active" value="1"
                    <?= (int) $editing['is_active'] === 1 ? 'checked' : '' ?>> Active</label>
            <?php endif; ?>

            <button class="btn btn-primary" type="submit"><?= $editing ? 'Save changes' : 'Add vendor' ?></button>
        </form>
    </div>

    <div class="card">
        <h2>Import from CSV</h2>
        <p class="muted small mt">Columns: <span class="mono">code, name, email</span>. Existing codes are updated, new ones added.</p>
        <form method="post" enctype="multipart/form-data" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="import">
            <input type="file" name="csv" accept=".csv,text/csv" required>
            <button class="btn" type="submit">Import vendors</button>
        </form>
        <p class="muted small">The vendor master is the only source of truth for who receives a PO. One record per vendor.</p>
    </div>
</div>

<div class="card mt">
    <div class="card-head">
        <h2><?= count($vendors) ?> vendor<?= count($vendors) === 1 ? '' : 's' ?></h2>
        <span class="spacer"></span>
        <form method="get" class="row">
            <input type="text" name="q" value="<?= h($search) ?>" placeholder="Search code or name" style="width:240px">
            <button class="btn btn-sm" type="submit">Search</button>
        </form>
    </div>

    <?php if (!$vendors): ?>
        <div class="empty"><strong>No vendors</strong>Add one on the left, or import a CSV.</div>
    <?php else: ?>
        <form id="bulk" method="post" class="row bulk-bar">
            <?= csrf_field() ?>
            <span class="muted small" id="bulk-count">0 selected</span>
            <button class="btn btn-sm" type="submit" name="action" value="bulk_deactivate">Deactivate selected</button>
            <button class="btn btn-sm btn-danger" type="submit" name="action" value="bulk_delete"
                    data-confirm="Delete the selected vendors? Vendors with purchase order history are kept.">Delete selected</button>
        </form>

        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th style="width:36px"><input type="checkbox" id="select-all" title="Select all"></th>
                        <th>Code</th><th>Name</th><th>Email</th><th>Status</th><th class="right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($vendors as $v): ?>
                    <tr>
                        <td><input type="checkbox" class="row-check" name="ids[]" value="<?= (int) $v['id'] ?>" form="bulk"></td>
                        <td class="mono"><?= h($v['code']) ?></td>
                        <td><?= h($v['name']) ?></td>
                        <td><?= h($v['email']) ?></td>
                        <td>
                            <?php if ((int) $v['is_active'] === 1): ?>
                                <span class="badge sent">active</span>
                            <?php else: ?>
                                <span class="badge pending">inactive</span>
                            <?php endif; ?>
                        </td>
                        <td class="right nowrap">
                            <a class="btn btn-sm" href="vendors.php?edit=<?= (int) $v['id'] ?>">Edit</a>
                            <form method="post" style="display:inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
                                <button class="btn btn-sm" type="submit"><?= (int) $v['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                            </form>
                            <form method="post" style="display:inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
                                <button class="btn btn-sm btn-danger" type="submit"
                                        data-confirm="Delete this vendor? Only possible when it has no POs or delivery records.">Delete</button>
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
