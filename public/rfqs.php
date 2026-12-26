<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create') {
        $titleChoice = trim((string) ($_POST['title_choice'] ?? ''));
        $title = $titleChoice === '__custom'
            ? trim((string) ($_POST['title_custom'] ?? ''))
            : $titleChoice;
        $category = trim((string) ($_POST['category'] ?? ''));
        if ($category === '__custom') {
            $category = trim((string) ($_POST['category_custom'] ?? ''));
        }
        $body = rfq_clean_body((string) ($_POST['body'] ?? ''));
        $due = trim((string) ($_POST['due_date'] ?? ''));
        $saveTitle = isset($_POST['save_title']) && $titleChoice === '__custom';
        $saveCategory = isset($_POST['save_category']) && $category !== ''
            && trim((string) ($_POST['category'] ?? '')) === '__custom';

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

            if ($saveTitle) {
                db_insert_ignore('rfq_presets', ['kind' => 'title', 'value' => $title]);
            }
            if ($saveCategory) {
                db_insert_ignore('rfq_presets', ['kind' => 'category', 'value' => $category]);
            }

            /* Add all active vendors, or the matching category, up front. */
            foreach ($pdo->query('SELECT id, email, category FROM vendors WHERE is_active = 1 ORDER BY name') as $v) {
                $vendorCategories = category_list($v['category']);
                if (!$vendorCategories) {
                    $vendorCategories = ['Uncategorised'];
                }
                if ($category === '' || in_array($category, $vendorCategories, true)) {
                    db_insert_ignore('rfq_vendors', ['rfq_id' => $rfqId, 'vendor_id' => (int) $v['id'], 'email' => $v['email']]);
                }
            }

            flash('success', 'RFQ created. Check the vendors, preview the email, then send.');
            redirect('rfq.php?id=' . $rfqId);
        }
        redirect('rfqs.php');
    }
}

$rfqs = $pdo->query('SELECT * FROM rfqs ORDER BY id DESC')->fetchAll();
$savedTitles = array_column($pdo->query("SELECT value FROM rfq_presets WHERE kind = 'title' ORDER BY value")->fetchAll(), 'value');
$titleOptions = array_values(array_unique(array_merge($savedTitles, array_column($rfqs, 'title'))));
sort($titleOptions, SORT_NATURAL | SORT_FLAG_CASE);
$savedCategories = array_column($pdo->query("SELECT value FROM rfq_presets WHERE kind = 'category' ORDER BY value")->fetchAll(), 'value');

$categoryCounts = [];
foreach ($pdo->query('SELECT category FROM vendors') as $row) {
    foreach (category_list($row['category']) ?: ['Uncategorised'] as $c) {
        $categoryCounts[$c] = ($categoryCounts[$c] ?? 0) + 1;
    }
}
ksort($categoryCounts);

page_start('RFQs', 'rfq', 'rfq');
?>

<div class="row end mb">
    <a class="btn btn-primary" href="rfq-queue.php">📤 Open sending queue</a>
</div>

<div class="grid-2">
    <div class="card">
        <h2>📨 New RFQ</h2>
        <p class="muted small mt">Ask many vendors to quote for the same job. Each one gets their own email.</p>

        <form method="post" class="stack mt">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">

            <div class="field">
                <label for="title-choice">📝 Title</label>
                <select id="title-choice" name="title_choice" required>
                    <option value="">Choose a saved title…</option>
                    <option value="__custom">➕ Customize title…</option>
                    <?php foreach ($titleOptions as $savedTitle): ?>
                        <option value="<?= h($savedTitle) ?>"><?= h($savedTitle) ?></option>
                    <?php endforeach; ?>
                </select>
                <input id="title-custom" name="title_custom" type="text" placeholder="Enter a new RFQ title" hidden disabled>
                <button id="title-saved-toggle" class="btn btn-sm customize-back" type="button" hidden>← Choose a saved title</button>
                <label id="save-title-wrap" class="preset-save" hidden><input type="checkbox" name="save_title" value="1"> Save this title for future RFQs</label>
                <span class="hint">This is the subject line: “Request for Quote: …”</span>
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="category">🏷️ Category</label>
                    <select id="category" name="category">
                        <option value="">All active vendors</option>
                        <option value="__custom">➕ Customize category…</option>
                        <?php foreach ($savedCategories as $c): ?>
                            <?php if (!isset($categoryCounts[$c])): ?>
                                <option value="<?= h($c) ?>"><?= h($c) ?> (saved)</option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php foreach ($categoryCounts as $c => $n): ?>
                            <option value="<?= h($c) ?>"><?= h($c) ?> (<?= $n ?>)</option>
                        <?php endforeach; ?>
                    </select>
                    <input id="category-custom" name="category_custom" type="text" placeholder="Enter a new category" hidden disabled>
                    <button id="category-saved-toggle" class="btn btn-sm customize-back" type="button" hidden>← Choose a saved category</button>
                    <label id="save-category-wrap" class="preset-save" hidden><input type="checkbox" name="save_category" value="1"> Save this category for future RFQs</label>
                    <span class="hint">Every active vendor in it is added (you can remove some later).</span>
                </div>
                <div class="field">
                    <label for="due_date">📅 Quotes due by</label>
                    <input id="due_date" name="due_date" type="date">
                </div>
            </div>

            <div class="field">
                <label for="body">✍️ Message to vendors</label>
                <div class="editor-tools" role="toolbar" aria-label="Message formatting">
                    <button class="btn btn-sm" type="button" data-command="bold" title="Bold"><strong>B</strong></button>
                    <button class="btn btn-sm" type="button" data-command="italic" title="Italic"><em>I</em></button>
                    <button class="btn btn-sm" type="button" data-command="removeFormat" title="Normal text">Normal</button>
                </div>
                <div id="body-editor" class="rich-editor" contenteditable="true" role="textbox" aria-multiline="true"
                     data-placeholder="What you need, quantity, site, delivery location..."></div>
                <textarea id="body" name="body" hidden></textarea>
                <span class="hint">Select text and choose bold, italic or normal. The preview shows the email formatting.</span>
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

        <div class="table-scroll table-fit mt">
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
                <thead><tr><th>RFQ</th><th>Category</th><th>Due</th><th class="right">Vendors</th><th class="right">Sent</th><th class="right">Replied</th><th class="right">Quotes</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rfqs as $r): ?>
                    <?php
                    $s = rfq_stats((int) $r['id']);
                    $rs = rfq_reply_stats((int) $r['id']);
                    ?>
                    <tr>
                        <td><a href="rfq.php?id=<?= (int) $r['id'] ?>"><strong><?= h($r['title']) ?></strong></a>
                            <div class="small muted">#<?= (int) $r['id'] ?> · <?= h(fmt_dt($r['created_at'])) ?></div>
                        </td>
                        <td class="small"><?= h($r['category'] ?: '—') ?></td>
                        <td class="small"><?= h($r['due_date'] ?: '—') ?></td>
                        <td class="right"><?= $s['total'] ?></td>
                        <td class="right"><?= $s['sent'] ?></td>
                        <td class="right">
                            <?= (int) $rs['replied'] ?>
                            <?php if ((int) $rs['awaiting'] > 0): ?><div class="small muted"><?= (int) $rs['awaiting'] ?> awaiting</div><?php endif; ?>
                        </td>
                        <td class="right">
                            <?= (int) $rs['confirmed'] ?><span class="muted">/<?= (int) $rs['quotes'] ?></span>
                            <?php if ((int) $rs['quotes'] > (int) $rs['confirmed']): ?><div class="small muted">draft to review</div><?php endif; ?>
                        </td>
                        <td class="right nowrap">
                            <a class="btn btn-sm" href="rfq.php?id=<?= (int) $r['id'] ?>">Open</a>
                            <a class="btn btn-sm btn-primary" href="rfq-analysis.php?id=<?= (int) $r['id'] ?>">Analysis</a>
                        </td>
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
    const safeEditorHtml = () => {
        const copy = $('body-editor').cloneNode(true);
        const allowed = new Set(['P', 'BR', 'STRONG', 'B', 'EM', 'I', 'U', 'UL', 'OL', 'LI']);
        copy.querySelectorAll('*').forEach(node => {
            if (!allowed.has(node.tagName)) {
                node.replaceWith(document.createTextNode(node.textContent || ''));
                return;
            }
            [...node.attributes].forEach(attribute => node.removeAttribute(attribute.name));
        });
        return copy.innerHTML;
    };
    const update = () => {
        const titleIsCustom = $('title-choice').value === '__custom';
        const title = titleIsCustom ? $('title-custom').value.trim() : $('title-choice').value;
        const editor = $('body-editor');
        const body = safeEditorHtml().trim();
        const due = $('due_date').value;
        const isCustomCategory = $('category').value === '__custom';
        const cat = isCustomCategory ? $('category-custom').value.trim() : $('category').value;

        $('title-choice').hidden = titleIsCustom;
        $('title-custom').hidden = !titleIsCustom;
        $('title-custom').disabled = !titleIsCustom;
        $('title-saved-toggle').hidden = !titleIsCustom;
        $('save-title-wrap').hidden = !titleIsCustom;
        $('category').hidden = isCustomCategory;
        $('category-custom').hidden = !isCustomCategory;
        $('category-custom').disabled = !isCustomCategory;
        $('category-saved-toggle').hidden = !isCustomCategory;
        $('save-category-wrap').hidden = !isCustomCategory;
        $('body').value = body;
        $('p-cat').textContent = cat || 'All active vendors';
        $('p-subject').textContent = 'Request for Quote: ' + (title || '…');
        $('p-title').textContent = title || '…';
        $('p-body').innerHTML = body || 'What you need, quantity, site, delivery location...';
        $('p-body').style.opacity = editor.textContent.trim() ? 1 : .55;
        $('p-due').textContent = due ? 'Quotes due by: ' + due : '';
    };
    ['title-choice', 'title-custom', 'body-editor', 'due_date', 'category', 'category-custom'].forEach(id => {
        $(id).addEventListener('input', update);
        $(id).addEventListener('change', update);
    });
    document.querySelectorAll('[data-command]').forEach(button => {
        button.addEventListener('mousedown', event => event.preventDefault());
        button.addEventListener('click', () => {
            $('body-editor').focus();
            document.execCommand(button.dataset.command, false);
            update();
        });
    });
    $('title-saved-toggle').addEventListener('click', () => {
        $('title-choice').value = '';
        update();
        $('title-choice').focus();
    });
    $('category-saved-toggle').addEventListener('click', () => {
        $('category').value = '';
        update();
        $('category').focus();
    });
    document.querySelector('form.stack').addEventListener('submit', () => {
        $('body').value = safeEditorHtml().trim();
    });
    update();
})();
</script>

<?php page_end(); ?>
