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
        $category = merge_categories((string) ($_POST['category'] ?? ''));
        $active = isset($_POST['is_active']) ? 1 : 0;

        if ($code === '' || $name === '' || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            flash('error', 'Vendor code and name are required, and the email must be valid when given.');
        } else {
            try {
                if ($id > 0) {
                    $pdo->prepare('UPDATE vendors SET code = ?, name = ?, email = ?, category = ?, is_active = ? WHERE id = ?')
                        ->execute([$code, $name, $email, $category !== '' ? $category : null, $active, $id]);
                    flash('success', 'Vendor ' . $code . ' updated.');
                } else {
                    $pdo->prepare('INSERT INTO vendors (code, name, email, category, is_active) VALUES (?, ?, ?, ?, 1)')
                        ->execute([$code, $name, $email, $category !== '' ? $category : null]);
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
        $pos = 0;
        $deliveries = 0;

        foreach ($ids as $id) {
            [$p, $d] = delete_vendor($id);
            $deleted++;
            $pos += $p;
            $deliveries += $d;
        }

        flash(
            'success',
            $deleted . ' vendor(s) deleted'
            . ($pos ? ", with $pos purchase order(s)" : '')
            . ($deliveries ? " and $deliveries delivery record(s)" : '') . '.'
        );
        redirect('vendors.php');
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        [$pos, $deliveries] = delete_vendor($id);
        flash(
            'success',
            'Vendor deleted'
            . ($pos ? ", with $pos purchase order(s)" : '')
            . ($deliveries ? " and $deliveries delivery record(s)" : '') . '.'
        );
        redirect('vendors.php');
    }

    if ($action === 'import' && isset($_FILES['csv'])) {
        $tmp = $_FILES['csv']['tmp_name'] ?? '';
        $original = (string) ($_FILES['csv']['name'] ?? '');
        $counts = null;

        if ($tmp && is_uploaded_file($tmp)) {
            if (str_ends_with(strtolower($original), '.xlsx')) {
                $work = BGT_STORAGE . '/tmp/import-' . bin2hex(random_bytes(4)) . '.xlsx';
                if (move_uploaded_file($tmp, $work)) {
                    $rows = xlsx_vendor_rows($work);
                    @unlink($work);
                    $counts = import_vendor_rows($rows);
                }
            } else {
                $counts = import_vendors_csv($tmp);
            }
        }

        if ($counts === null || array_sum($counts) === 0) {
            flash('error', 'Nothing could be read from that file. Use an Excel (.xlsx) or CSV file with vendor rows.');
        } else {
            [$added, $updated, $skipped, $noEmail] = $counts;
            $message = "Import finished: $added added, $updated updated, $skipped skipped.";
            if ($noEmail > 0) {
                $message .= " $noEmail had no usable email and were imported without one.";
            }
            flash('success', $message);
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
$category = trim((string) ($_GET['category'] ?? ''));

$where = [];
$params = [];

if ($search !== '') {
    $where[] = '(code LIKE ? OR name LIKE ? OR email LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}

if ($category !== '') {
    $where[] = "instr(';' || COALESCE(NULLIF(category, ''), 'Uncategorised') || ';', ';' || ? || ';') > 0";
    $params[] = $category;
}

$stmt = $pdo->prepare(
    'SELECT * FROM vendors'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . " ORDER BY COALESCE(NULLIF(category, ''), 'zzz Uncategorised'), name"
);
$stmt->execute($params);
$vendors = $stmt->fetchAll();

$categoryCounts = [];
foreach ($pdo->query('SELECT category FROM vendors') as $row) {
    foreach (category_list($row['category']) ?: ['Uncategorised'] as $c) {
        $categoryCounts[$c] = ($categoryCounts[$c] ?? 0) + 1;
    }
}
ksort($categoryCounts);
$categories = [];
foreach ($categoryCounts as $c => $n) {
    $categories[] = ['category' => $c, 'n' => $n];
}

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
                    <input id="email" name="email" type="email"
                           value="<?= h($editing['email'] ?? '') ?>" placeholder="vendor@example.com">
                    <span class="hint">Can stay empty, but then no PO can be sent.</span>
                </div>
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="name">Vendor name</label>
                    <input id="name" name="name" type="text" required value="<?= h($editing['name'] ?? '') ?>">
                </div>
                <div class="field">
                    <label for="category">Category</label>
                    <input id="category" name="category" type="text" list="categories"
                           value="<?= h($editing['category'] ?? '') ?>" placeholder="e.g. Marine Equipment">
                    <span class="hint">Groups the vendor list. Use a semicolon (;) for several: A;B.</span>
                </div>
            </div>
            <datalist id="categories">
                <?php foreach ($categories as $c): ?>
                    <?php if ($c['category'] !== 'Uncategorised'): ?>
                        <option value="<?= h($c['category']) ?>">
                    <?php endif; ?>
                <?php endforeach; ?>
            </datalist>

            <?php if ($editing): ?>
                <label class="row small"><input type="checkbox" name="is_active" value="1"
                    <?= (int) $editing['is_active'] === 1 ? 'checked' : '' ?>> Active</label>
            <?php endif; ?>

            <button class="btn btn-primary" type="submit"><?= $editing ? 'Save changes' : 'Add vendor' ?></button>
        </form>
    </div>

    <div class="card">
        <h2>Import vendors</h2>
        <p class="muted small mt">Excel (<span class="mono">.xlsx</span>) or CSV with <span class="mono">code, name, email, category</span>. Existing vendors are updated, new ones added.</p>
        <form method="post" enctype="multipart/form-data" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="import">
            <input type="file" name="csv" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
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
            <input type="text" name="q" value="<?= h($search) ?>" placeholder="Search name, code or email" style="width:220px">
            <select name="category" style="width:190px">
                <option value="">All categories</option>
                <?php foreach ($categories as $c): ?>
                    <option value="<?= h($c['category']) ?>" <?= $category === $c['category'] ? 'selected' : '' ?>>
                        <?= h($c['category']) ?> (<?= (int) $c['n'] ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-sm" type="submit">Filter</button>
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
                    data-confirm="Delete the selected vendors? Their purchase orders and delivery records are deleted too.">Delete selected</button>
        </form>

        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th style="width:36px"><input type="checkbox" id="select-all" title="Select all"></th>
                        <th>Code</th><th>Name</th><th>Category</th><th>Email</th><th>Status</th><th class="right col-actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($vendors as $v): ?>
                    <tr>
                        <td><input type="checkbox" class="row-check" name="ids[]" value="<?= (int) $v['id'] ?>" form="bulk"></td>
                        <td class="mono"><?= h($v['code']) ?></td>
                        <td><a href="vendor.php?id=<?= (int) $v['id'] ?>"><?= h($v['name']) ?></a></td>
                        <td>
                            <?php if ($v['category']): ?>
                                <?php foreach (category_list($v['category']) as $cat): ?>
                                    <span class="badge pending"><?= h($cat) ?></span>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="muted small">—</span>
                            <?php endif; ?>
                        </td>
                        <td><?= h($v['email']) ?></td>
                        <td>
                            <?php if ((int) $v['is_active'] === 1): ?>
                                <span class="badge sent">active</span>
                            <?php else: ?>
                                <span class="badge pending">inactive</span>
                            <?php endif; ?>
                        </td>
                        <td class="right nowrap col-actions">
                            <a class="btn btn-sm" href="vendor.php?id=<?= (int) $v['id'] ?>">View</a>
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
                                        data-confirm="Delete this vendor? Its purchase orders and delivery records are deleted too.">Delete</button>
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
