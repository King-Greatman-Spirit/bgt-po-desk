<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$user = current_user();
$replyId = (int) ($_GET['id'] ?? $_POST['reply_id'] ?? 0);
$reply = reply_find($replyId);

if (!$reply) {
    flash('error', 'That reply does not exist.');
    redirect('rfq-inbox.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'assign') {
        $result = reply_assign($replyId, (int) ($_POST['rfq_vendor_id'] ?? 0), (int) $user['id']);
        if (!empty($result['ok'])) {
            $text = (string) ($result['detail'] ?? 'Reply assigned.');
            if (!empty($result['quote_id'])) {
                $text .= ' Draft quote #' . (int) $result['quote_id'] . ' prepared for review.';
            }
            if (!empty($result['error'])) {
                $text .= ' Quote warning: ' . $result['error'];
            }
            flash('success', $text);
            redirect('rfq.php?id=' . (int) $result['rfq_id']);
        }
        flash('error', (string) ($result['detail'] ?? 'Could not assign the reply.'));
        redirect('rfq-reply.php?id=' . $replyId);
    }

    if ($action === 'delete') {
        delete_reply($replyId, (int) $user['id']);
        flash('success', 'Reply and its stored attachments deleted.');
        redirect('rfq-inbox.php');
    }

    redirect('rfq-reply.php?id=' . $replyId);
}

$attachments = reply_attachments($replyId);
$pdo = getDB();
$recipients = $pdo->query(
    'SELECT rv.id, rv.rfq_id, rv.status, r.title AS rfq_title, v.name AS vendor_name
       FROM rfq_vendors rv
       JOIN rfqs r ON r.id = rv.rfq_id
       JOIN vendors v ON v.id = rv.vendor_id
   ORDER BY r.id DESC, v.name'
)->fetchAll();

$quote = null;
if (!empty($reply['rfq_id']) && !empty($reply['vendor_id'])) {
    $quote = quote_find_for_vendor((int) $reply['rfq_id'], (int) $reply['vendor_id']);
}
if (!$quote && !empty($reply['rfq_vendor_id'])) {
    $stmt = $pdo->prepare(
        'SELECT q.*, 1 AS matched_by_recipient
           FROM rfq_quotes q
           JOIN rfq_vendors rv ON rv.rfq_id = q.rfq_id AND rv.vendor_id = q.vendor_id
          WHERE rv.id = ?'
    );
    $stmt->execute([(int) $reply['rfq_vendor_id']]);
    $quote = $stmt->fetch() ?: null;
}

$selectedRecipient = (int) ($reply['rfq_vendor_id'] ?? 0);

page_start('Reply · ' . $reply['subject'], 'replies', 'reply-inbox');
?>

<div class="row mb">
    <a class="btn btn-sm" href="rfq-inbox.php">← Reply inbox</a>
    <?php if (!empty($reply['rfq_id'])): ?>
        <a class="btn btn-sm" href="rfq.php?id=<?= (int) $reply['rfq_id'] ?>">Open RFQ #<?= (int) $reply['rfq_id'] ?></a>
        <a class="btn btn-sm btn-primary" href="rfq-analysis.php?id=<?= (int) $reply['rfq_id'] ?>">Price analysis</a>
    <?php endif; ?>
</div>

<div class="grid-2">
    <div class="card">
        <div class="card-head">
            <h2>Message</h2>
            <span class="spacer"></span>
            <span class="badge <?= !empty($reply['rfq_id']) ? 'confirmed' : 'unmatched' ?>">
                <?= !empty($reply['rfq_id']) ? 'Matched' : 'Needs assignment' ?>
            </span>
        </div>

        <dl class="kv">
            <dt>From</dt><dd><?= h($reply['from_name'] ?: '—') ?> &lt;<?= h($reply['from_email'] ?: 'unknown') ?>&gt;</dd>
            <dt>Subject</dt><dd><strong><?= h($reply['subject']) ?></strong></dd>
            <dt>Received</dt><dd><?= h(fmt_dt($reply['received_at'])) ?></dd>
            <dt>Captured</dt><dd><?= h(fmt_dt($reply['captured_at'])) ?> · <?= h(reply_source_label((string) $reply['source'])) ?></dd>
            <?php if (!empty($reply['rfq_id'])): ?>
                <dt>Matched to</dt>
                <dd>
                    <a href="rfq.php?id=<?= (int) $reply['rfq_id'] ?>"><strong>RFQ #<?= (int) $reply['rfq_id'] ?></strong></a>
                    · <?= h($reply['rfq_title']) ?><br>
                    <?= h($reply['vendor_name'] ?: 'Vendor removed') ?>
                    <?php if (!empty($reply['vendor_code'])): ?><span class="muted small mono">(<?= h($reply['vendor_code']) ?>)</span><?php endif; ?>
                </dd>
            <?php endif; ?>
            <dt>How matched</dt>
            <dd class="small"><?= h($reply['matched_by'] ?: '—') ?><?= !empty($reply['match_note']) ? ' — ' . h($reply['match_note']) : '' ?></dd>
            <dt>Message-ID</dt><dd class="small mono" style="overflow-wrap:anywhere">&lt;<?= h($reply['message_id']) ?>&gt;</dd>
        </dl>

        <div class="reply-body mt">
            <?= nl2br(h((string) $reply['body_text'])) ?>
        </div>

        <form method="post" class="mt">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="reply_id" value="<?= $replyId ?>">
            <button class="btn btn-sm btn-danger" type="submit"
                    data-confirm="Delete this reply, its stored attachments and files? A linked quote stays.">Delete reply</button>
        </form>
    </div>

    <div>
        <div class="card">
            <div class="card-head">
                <h2>RFQ assignment</h2>
                <span class="spacer"></span>
                <?php if ($quote): ?>
                    <a class="badge <?= $quote['status'] === 'confirmed' ? 'confirmed' : 'draft' ?>" href="rfq-quote.php?id=<?= (int) $quote['id'] ?>">
                        Quote: <?= h(quote_status_label((string) $quote['status'])) ?>
                    </a>
                <?php endif; ?>
            </div>

            <p class="muted small">
                Assign this reply to the invited vendor it came from. If it belongs to another RFQ or vendor, change it here.
            </p>
            <form method="post" class="stack">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="assign">
                <input type="hidden" name="reply_id" value="<?= $replyId ?>">
                <div class="field">
                    <label for="rfq_vendor_id">RFQ and vendor</label>
                    <select id="rfq_vendor_id" name="rfq_vendor_id" required>
                        <option value="">Choose RFQ → vendor…</option>
                        <?php foreach ($recipients as $r): ?>
                            <option value="<?= (int) $r['id'] ?>" <?= (int) $r['id'] === $selectedRecipient ? 'selected' : '' ?>>
                                RFQ #<?= (int) $r['rfq_id'] ?> — <?= h($r['rfq_title']) ?> → <?= h($r['vendor_name']) ?><?= $r['status'] !== 'sent' ? ' (' . h(quote_delivery_status_label((string) $r['status'])) . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <span class="hint">Assigning reads the message and attachments again and drafts a quote for review.</span>
                </div>
                <button class="btn btn-primary" type="submit"><?= !empty($reply['rfq_id']) ? 'Re-assign reply' : 'Assign reply' ?></button>
            </form>

            <?php if ($quote): ?>
                <p class="small mt">
                    Draft quote ready? <a href="rfq-quote.php?id=<?= (int) $quote['id'] ?>"><strong>Review and edit the quote →</strong></a>
                </p>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-head">
                <h2>Attachments (<?= count($attachments) ?>)</h2>
            </div>
            <?php if (!$attachments): ?>
                <p class="muted small">No attachments on this reply.</p>
            <?php else: ?>
                <?php foreach ($attachments as $a): ?>
                    <div class="attachment">
                        <div>
                            <a href="rfq-file.php?id=<?= (int) $a['id'] ?>"><strong><?= h($a['file_name']) ?></strong></a>
                            <div class="small muted">
                                <?= h($a['mime'] ?: 'application/octet-stream') ?> · <?= number_format(((int) $a['size']) / 1024, 1) ?> KB
                                · <?= h($a['text_source'] !== 'none' && $a['text_source'] ? 'text read (' . $a['text_source'] . ')' : 'no readable text') ?>
                            </div>
                        </div>
                        <a class="btn btn-sm" href="rfq-file.php?id=<?= (int) $a['id'] ?>">Download</a>
                    </div>
                    <?php if (trim((string) $a['extracted_text']) !== ''): ?>
                        <details class="mt">
                            <summary class="small"><strong>Text read from this file</strong></summary>
                            <pre class="extract"><?= h((string) $a['extracted_text']) ?></pre>
                        </details>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php page_end(); ?>
