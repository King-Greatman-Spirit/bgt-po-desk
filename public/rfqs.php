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
        if ($category === '__new') {
            $category = trim((string) ($_POST['new_category'] ?? ''));
        }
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
        <h2>📨 New RFQ</h2>
        <p class="muted small mt">Ask many vendors to quote for the same job. Each one gets their own email.</p>

        <form method="post" class="stack mt">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">

            <div class="field">
                <label for="title">📝 Title</label>
                <input id="title" name="title" type="text" required list="titles"
                       placeholder="e.g. Supply of hydraulic hoses">
                <span class="hint">This is the subject line: “Request for Quote: …”</span>
            </div>
            <datalist id="titles">
                <?php foreach ($rfqs as $r): ?>
                    <option value="<?= h($r['title']) ?>">
                <?php endforeach; ?>
            </datalist>

            <div class="grid-2">
                <div class="field">
                    <label for="category">🏷️ Category</label>
                    <select id="category" name="category">
                        <option value="">All active vendors</option>
                        <?php foreach ($categoryCounts as $c => $n): ?>
                            <option value="<?= h($c) ?>"><?= h($c) ?> (<?= $n ?>)</option>
                        <?php endforeach; ?>
                        <option value="__new">➕ New category…</option>
                    </select>
                    <span class="hint">Every active vendor in it is added (you can remove some later).</span>
                </div>
                <div class="field">
                    <label for="due_date">📅 Quotes due by</label>
                    <input id="due_date" name="due_date" type="date">
                </div>
            </div>

            <div class="field" id="new-category-field" hidden>
                <label for="new_category">New category name</label>
                <input id="new_category" name="new_category" type="text" placeholder="e.g. Drilling Equipment">
            </div>

            <div class="field">
                <label for="body">✍️ Message to vendors</label>
                <textarea id="body" name="body" rows="6"
                          placeholder="What you need, quantity, site, delivery location..."></textarea>
                <span class="hint">It goes into the email exactly as you write it. Watch the preview →</span>
            </div>

            <button class="btn btn-primary" type="submit">✅ Create RFQ</button>
        </form>
    </div>

    <div class="card">
        <div class="card-head">
            <h2>👀 Preview</h2>
            <span class="spacer"></span>
            <span class="muted small">updates as you type</span>
        </div>

        <div class="table-scroll mt">
            <table>
                <tbody>
                    <tr><td style="width:90px"><strong>From</strong></td><td><?= h(setting('mail_from_name', '') ?: 'BGT Procurement') ?></td></tr>
                    <tr><td><strong>To</strong></td><td id="p-cat">All active vendors</td></tr>
                    <tr><td><strong>Subject</strong></td><td id="p-subject">Request for Quote: …</td></tr>
                </tbody>
            </table>
        </div>

        <div class="mt" style="border:1px solid var(--line);border-radius:8px;padding:16px;background:#fff;font-size:14px;line-height:1.5">
            <p>Dear <em>Vendor name</em>,</p>
            <p>We would like to request a quotation for the following:</p>
            <p><strong id="p-title">…</strong></p>
            <p id="p-body" style="opacity:.55">What you need, quantity, site, delivery location...</p>
            <p id="p-due" class="small"></p>
            <p>Please reply with your best price, delivery time and how long the quote is valid.</p>
            <p>Kind regards,<br><?= h(setting('mail_from_name', '') ?: 'BGT Procurement') ?></p>
        </div>
    </div>
</div>

<div class="card mt">
    <div class="card-head">
        <h2>All RFQs</h2>
        <span class="spacer"></span>
        <span class="muted small"><?= count($rfqs) ?> on record</span>
    </div>

    <?php if (!$rfqs): ?>
        <div class="empty"><strong>No RFQs yet</strong>Create one above.</div>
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

<script>
(() => {
    const $ = id => document.getElementById(id);
    const update = () => {
        const title = $('title').value.trim();
        const body = $('body').value.trim();
        const due = $('due_date').value;
        const isNew = $('category').value === '__new';
        const cat = isNew ? $('new_category').value.trim() : $('category').value;

        $('new-category-field').hidden = !isNew;
        $('p-cat').textContent = cat || 'All active vendors';
        $('p-subject').textContent = 'Request for Quote: ' + (title || '…');
        $('p-title').textContent = title || '…';
        $('p-body').textContent = body || 'What you need, quantity, site, delivery location...';
        $('p-body').style.opacity = body ? 1 : .55;
        $('p-due').textContent = due ? 'Quotes due by: ' + due : '';
    };
    ['title', 'body', 'due_date', 'category', 'new_category'].forEach(id => {
        $(id).addEventListener('input', update);
        $(id).addEventListener('change', update);
    });
    update();
})();
</script>

<?php page_end(); ?>
