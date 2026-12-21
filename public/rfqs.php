<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create') {
        $title = trim((string) ($_POST['title'] ?? ''));
        $category = trim((string) ($_POST['category'] ?? ''));
        $body = trim((string) ($_POST['body'] ?? ''));
        $due = trim((string) ($_POST['due_date'] ?? ''));

        if ($title === '') {
            flash('error', 'Give the RFQ a title.');
        } else {
            $pdo->prepare('INSERT INTO rfqs (title, category, body, due_date, created_by) VALUES (?, ?, ?, ?, ?)')
                ->execute([
                    $title,
                    $category !== '' ? $category : null,
                    $body !== '' ? $body : null,
                    $due !== '' ? $due : null,
                    (int) (current_user()['id'] ?? 0),
                ]);
            $rfqId = (int) $pdo->lastInsertId();

            /* Vendors of the chosen category are added up front; you can
               still remove or add more before sending. */
            if ($category !== '') {
                $insert = $pdo->prepare(
                    'INSERT OR IGNORE INTO rfq_vendors (rfq_id, vendor_id, email) VALUES (?, ?, ?)'
                );
                foreach ($pdo->query('SELECT id, email, category FROM vendors WHERE is_active = 1 ORDER BY name') as $v) {
                    if (in_array($category, category_list($v['category']), true)) {
                        $insert->execute([$rfqId, $v['id'], $v['email']]);
                    }
                }
            }

            flash('success', 'RFQ created. Check the vendors, preview the email, then send.');
            redirect('rfq.php?id=' . $rfqId);
        }
        redirect('rfqs.php');
    }
}

$rfqs = $pdo->query('SELECT * FROM rfqs ORDER BY id DESC')->fetchAll();

$categoryCounts = [];
foreach ($pdo->query('SELECT category FROM vendors') as $row) {
    foreach (category_list($row['category']) ?: ['Uncategorised'] as $c) {
        $categoryCounts[$c] = ($categoryCounts[$c] ?? 0) + 1;
    }
}
ksort($categoryCounts);

page_start('RFQs', 'rfq', 'rfq');
?>

<div class="grid-2">
    <div class="card">
        <h2>New RFQ</h2>
        <p class="muted small mt">Ask many vendors to quote for the same job. Each one gets their own email.</p>

        <form method="post" class="stack mt">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">

            <div class="field">
                <label for="title">Title</label>
                <input id="title" name="title" type="text" required placeholder="e.g. Supply of hydraulic hoses">
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="category">Category (adds its vendors)</label>
                    <input id="category" name="category" type="text" list="categories" placeholder="e.g. Marine Equipment">
                </div>
                <div class="field">
                    <label for="due_date">Quotes due by</label>
                    <input id="due_date" name="due_date" type="date">
                </div>
            </div>
            <datalist id="categories">
                <?php foreach (array_keys($categoryCounts) as $c): ?>
                    <option value="<?= h($c) ?>">
                <?php endforeach; ?>
            </datalist>

            <div class="field">
                <label for="body">Message to vendors</label>
                <textarea id="body" name="body" rows="5" placeholder="What you need, quantity, site, delivery location..."></textarea>
                <span class="hint">This text goes into the email exactly as you write it.</span>
            </div>

            <button class="btn btn-primary" type="submit">Create RFQ</button>
        </form>
    </div>

    <div class="card">
        <div class="card-head">
            <h2>All RFQs</h2>
            <span class="spacer"></span>
            <span class="muted small"><?= count($rfqs) ?> on record</span>
        </div>

        <?php if (!$rfqs): ?>
            <div class="empty"><strong>No RFQs yet</strong>Create one on the left.</div>
        <?php else: ?>
            <div class="table-scroll">
                <table>
                    <thead><tr><th>RFQ</th><th>Category</th><th>Due</th><th class="right">Vendors</th><th class="right">Sent</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($rfqs as $r): ?>
                        <?php $s = rfq_stats((int) $r['id']); ?>
                        <tr>
                            <td><a href="rfq.php?id=<?= (int) $r['id'] ?>"><strong><?= h($r['title']) ?></strong></a>
                                <div class="small muted">#<?= (int) $r['id'] ?> · <?= h(fmt_dt($r['created_at'])) ?></div>
                            </td>
                            <td class="small"><?= h($r['category'] ?: '—') ?></td>
                            <td class="small"><?= h($r['due_date'] ?: '—') ?></td>
                            <td class="right"><?= $s['total'] ?></td>
                            <td class="right"><?= $s['sent'] ?></td>
                            <td class="right"><a class="btn btn-sm" href="rfq.php?id=<?= (int) $r['id'] ?>">Open</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php page_end(); ?>
