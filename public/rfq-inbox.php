<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();
$user = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'check_mailbox') {
        $summary = mailbox_check((int) $user['id']);
        $text = $summary['message'];
        if (!empty($summary['details'])) {
            $text .= ' ' . implode(' | ', array_slice($summary['details'], 0, 6));
        }
        flash(!empty($summary['ok']) ? 'success' : 'error', $text);
        redirect('rfq-inbox.php');
    }

    if ($action === 'upload_eml') {
        $file = $_FILES['eml_file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            flash('error', 'Choose an .eml file to upload.');
            redirect('rfq-inbox.php');
        }
        if ((int) $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            flash('error', 'The upload failed (code ' . (int) $file['error'] . ').');
            redirect('rfq-inbox.php');
        }
        if ((int) $file['size'] > 15 * 1024 * 1024) {
            flash('error', 'That .eml is larger than 15 MB.');
            redirect('rfq-inbox.php');
        }
        $raw = (string) file_get_contents((string) $file['tmp_name']);
        if (trim($raw) === '') {
            flash('error', 'That file is empty.');
            redirect('rfq-inbox.php');
        }
        $message = reply_parse_eml($raw);
        $recipientId = (int) ($_POST['rfq_vendor_id'] ?? 0);
        $result = reply_ingest_message($message, 'upload', $recipientId > 0 ? $recipientId : null, (int) $user['id']);
        if (empty($result['ok'])) {
            flash('error', (string) ($result['detail'] ?? 'Could not capture that email.'));
            redirect('rfq-inbox.php');
        }
        $text = $result['message'] ?? 'Captured.';
        if (!empty($result['match_note'])) {
            $text .= ' ' . $result['match_note'];
        }
        if (!empty($result['parse_error'])) {
            $text .= ' Quote warning: ' . $result['parse_error'];
        }
        flash(!empty($result['duplicate']) ? 'info' : (!empty($result['matched']) ? 'success' : 'warn'), $text);
        redirect('rfq-inbox.php');
    }

    if ($action === 'manual_capture') {
        $recipientId = (int) ($_POST['rfq_vendor_id'] ?? 0);
        $body = trim((string) ($_POST['body_text'] ?? ''));
        $subject = trim((string) ($_POST['subject'] ?? ''));
        $fromEmail = trim((string) ($_POST['from_email'] ?? ''));
        $fromName = trim((string) ($_POST['from_name'] ?? ''));
        $receivedRaw = trim((string) ($_POST['received_at'] ?? ''));
        $receivedAt = $receivedRaw !== '' && strtotime($receivedRaw) !== false
            ? date('Y-m-d H:i:s', (int) strtotime($receivedRaw))
            : date('Y-m-d H:i:s');

        if ($recipientId <= 0) {
            flash('error', 'Choose which invited vendor this reply belongs to.');
            redirect('rfq-inbox.php');
        }
        if ($body === '') {
            flash('error', 'Paste the supplier\'s reply or quotation text.');
            redirect('rfq-inbox.php');
        }

        $stmt = $pdo->prepare(
            'SELECT rv.email AS rv_email, v.email AS vendor_email
               FROM rfq_vendors rv JOIN vendors v ON v.id = rv.vendor_id WHERE rv.id = ?'
        );
        $stmt->execute([$recipientId]);
        $contact = $stmt->fetch() ?: [];
        if ($fromEmail === '') {
            $fromEmail = (string) ($contact['rv_email'] ?: ($contact['vendor_email'] ?? ''));
        }

        $message = [
            'message_id' => 'manual-' . date('Ymd-His') . '-' . bin2hex(random_bytes(5)) . '@bgt.local',
            'in_reply_to' => '',
            'from_email' => $fromEmail,
            'from_name' => $fromName,
            'subject' => $subject !== '' ? $subject : 'Quotation (captured manually)',
            'body_text' => $body,
            'received_at' => $receivedAt,
            'attachments' => [],
        ];
        $result = reply_ingest_message($message, 'manual', $recipientId, (int) $user['id']);
        if (empty($result['ok'])) {
            flash('error', (string) ($result['detail'] ?? 'Could not capture the reply.'));
            redirect('rfq-inbox.php');
        }
        $text = 'Reply captured manually. ' . ($result['message'] ?? '');
        if (!empty($result['quote_id'])) {
            $text .= ' Draft quote #' . (int) $result['quote_id'] . ' prepared for review.';
        } elseif (!empty($result['parse_error'])) {
            $text .= ' Quote warning: ' . $result['parse_error'];
        }
        flash('success', $text);
        redirect('rfq-inbox.php');
    }

    if ($action === 'assign') {
        $replyId = (int) ($_POST['reply_id'] ?? 0);
        $rfqVendorId = (int) ($_POST['rfq_vendor_id'] ?? 0);
        $result = reply_assign($replyId, $rfqVendorId, (int) $user['id']);
        if (!empty($result['ok'])) {
            $text = (string) ($result['detail'] ?? 'Reply assigned.');
            if (!empty($result['quote_id'])) {
                $text .= ' Draft quote #' . (int) $result['quote_id'] . ' prepared for review.';
            }
            if (!empty($result['error'])) {
                $text .= ' Quote warning: ' . $result['error'];
            }
            flash('success', $text);
        } else {
            flash('error', (string) ($result['detail'] ?? 'Could not assign the reply.'));
        }
        redirect('rfq-inbox.php');
    }

    if ($action === 'delete_reply') {
        $replyId = (int) ($_POST['reply_id'] ?? 0);
        $deleted = delete_reply($replyId, (int) $user['id']);
        flash($deleted ? 'success' : 'error', $deleted ? 'Reply and its stored attachments deleted.' : 'Reply not found.');
        redirect('rfq-inbox.php');
    }

    redirect('rfq-inbox.php');
}

$config = mailbox_config();
$providers = mailbox_providers();
$provider = $providers[$config['provider']] ?? ['label' => $config['provider'], 'note' => ''];
$driverLabels = mailbox_driver_labels();
$lastCheck = (string) setting('mailbox_last_check', '');
$lastResult = (string) setting('mailbox_last_result', '');

$recipients = $pdo->query(
    'SELECT rv.id, rv.rfq_id, rv.vendor_id, rv.status, r.title AS rfq_title, v.name AS vendor_name
       FROM rfq_vendors rv
       JOIN rfqs r ON r.id = rv.rfq_id
       JOIN vendors v ON v.id = rv.vendor_id
   ORDER BY r.id DESC, v.name'
)->fetchAll();

$unmatched = $pdo->query(
    'SELECT rp.*, (SELECT COUNT(*) FROM rfq_attachments a WHERE a.reply_id = rp.id) AS attachment_count
       FROM rfq_replies rp
      WHERE rp.rfq_id IS NULL
   ORDER BY rp.received_at DESC, rp.id DESC'
)->fetchAll();

$matched = $pdo->query(
    'SELECT rp.*, r.title AS rfq_title, v.name AS vendor_name, q.status AS quote_status, q.id AS quote_id,
            (SELECT COUNT(*) FROM rfq_attachments a WHERE a.reply_id = rp.id) AS attachment_count
       FROM rfq_replies rp
       JOIN rfqs r ON r.id = rp.rfq_id
  LEFT JOIN vendors v ON v.id = rp.vendor_id
  LEFT JOIN rfq_quotes q ON q.rfq_id = rp.rfq_id AND q.vendor_id = rp.vendor_id
      WHERE rp.rfq_id IS NOT NULL
   ORDER BY rp.received_at DESC, rp.id DESC
      LIMIT 60'
)->fetchAll();

page_start('Reply inbox', 'replies', 'reply-inbox');
?>

<div class="row end mb">
    <a class="btn btn-sm" href="settings.php#mailbox">Mailbox settings</a>
    <a class="btn btn-sm" href="rfqs.php">RFQs</a>
</div>

<div class="grid-2">
    <div class="card">
        <div class="card-head">
            <h2>Mailbox capture</h2>
            <span class="spacer"></span>
            <span class="badge <?= $config['driver'] === 'imap' ? 'sent' : ($config['driver'] === 'manual' ? 'pending' : 'draft') ?>">
                <?= h($driverLabels[$config['driver']] ?? $config['driver']) ?>
            </span>
        </div>

        <dl class="kv">
            <dt>Mode</dt><dd><?= h($driverLabels[$config['driver']] ?? $config['driver']) ?></dd>
            <?php if ($config['driver'] === 'imap'): ?>
                <dt>Provider</dt><dd><?= h($provider['label']) ?></dd>
                <dt>Server</dt><dd class="mono"><?= h($config['host']) ?>:<?= (int) $config['port'] ?> (<?= h(strtoupper($config['secure'])) ?>)</dd>
                <dt>Account</dt><dd><?= h($config['user'] !== '' ? $config['user'] : 'not set') ?></dd>
                <dt>Folder</dt><dd><?= h($config['folder']) ?></dd>
            <?php elseif ($config['driver'] === 'dropfolder'): ?>
                <dt>Drop folder</dt><dd class="mono small"><?= h($config['inbox_dir']) ?></dd>
            <?php endif; ?>
            <dt>Last checked</dt><dd><?= $lastCheck !== '' ? h(fmt_dt($lastCheck)) : 'Never' ?></dd>
            <?php if ($lastResult !== ''): ?>
                <dt>Last result</dt><dd class="small"><?= h($lastResult) ?></dd>
            <?php endif; ?>
        </dl>

        <p class="muted small mt">
            <?php if ($config['driver'] === 'dropfolder'): ?>
                Demo mode is safe: no real mailbox is contacted. Put supplier reply files (<span class="mono">.eml</span>) in the
                drop folder above, then press <strong>Check mailbox</strong>. Captured files move to its
                <span class="mono">processed</span> subfolder so each reply is only read once. Duplicate Message-IDs are always skipped.
            <?php elseif ($config['driver'] === 'imap'): ?>
                <strong>Check mailbox</strong> connects to the real IMAP inbox, reads unread messages and records them here.
                Nothing is sent to suppliers. Keep a copy of replies in-house as well.
            <?php else: ?>
                Capture is set to manual only. Use the manual capture or .eml upload forms below, or switch mode in Settings.
            <?php endif; ?>
        </p>
        <?php if ($config['driver'] === 'imap' && $provider['note'] !== ''): ?>
            <p class="muted small"><?= h($provider['note']) ?></p>
        <?php endif; ?>

        <form method="post" class="row mt" data-busy>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="check_mailbox">
            <button class="btn btn-primary" type="submit">Check mailbox now</button>
            <span class="hint muted small">Replies are auto-matched by sender, subject and RFQ reference; unmatched ones wait below.</span>
        </form>
    </div>

    <div class="card">
        <div class="card-head">
            <h2>Add a reply yourself</h2>
            <span class="spacer"></span>
            <span class="muted small">uploads or pasted text</span>
        </div>

        <form method="post" enctype="multipart/form-data" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="upload_eml">
            <div class="field">
                <label for="eml_file">Upload an email file (.eml)</label>
                <input id="eml_file" name="eml_file" type="file" accept=".eml,message/rfc822" required>
                <span class="hint">Save a supplier's reply from your mail app as .eml and upload it. Attachments inside are stored and read.</span>
            </div>
            <div class="field">
                <label for="upload_recipient">Assign to (optional)</label>
                <select id="upload_recipient" name="rfq_vendor_id">
                    <option value="">Auto-match the sender</option>
                    <?php foreach ($recipients as $r): ?>
                        <option value="<?= (int) $r['id'] ?>">RFQ #<?= (int) $r['rfq_id'] ?> — <?= h($r['rfq_title']) ?> → <?= h($r['vendor_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="btn" type="submit">Upload .eml</button>
        </form>

        <details class="mt">
            <summary><strong>Paste a reply or quotation manually</strong></summary>
            <form method="post" class="stack mt">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="manual_capture">
                <div class="field">
                    <label for="manual_recipient">Vendor reply belongs to</label>
                    <select id="manual_recipient" name="rfq_vendor_id" required>
                        <option value="">Choose RFQ and vendor…</option>
                        <?php foreach ($recipients as $r): ?>
                            <option value="<?= (int) $r['id'] ?>">RFQ #<?= (int) $r['rfq_id'] ?> — <?= h($r['rfq_title']) ?> → <?= h($r['vendor_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="manual_subject">Subject</label>
                        <input id="manual_subject" name="subject" type="text" placeholder="Quotation for Hydraulic Hose Supply">
                    </div>
                    <div class="field">
                        <label for="manual_received">Received</label>
                        <input id="manual_received" name="received_at" type="datetime-local" value="<?= h(date('Y-m-d\TH:i')) ?>">
                    </div>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="manual_from_email">From email (optional)</label>
                        <input id="manual_from_email" name="from_email" type="email" placeholder="Uses the vendor's email">
                    </div>
                    <div class="field">
                        <label for="manual_from_name">Sender name (optional)</label>
                        <input id="manual_from_name" name="from_name" type="text" placeholder="Sales desk">
                    </div>
                </div>
                <div class="field">
                    <label for="manual_body">Reply / quotation text</label>
                    <textarea id="manual_body" name="body_text" rows="7" required
                              placeholder="Paste the supplier's prices, totals, delivery time, payment terms and validity.&#10;&#10;Line items can be pipe-separated: Description | Qty | Unit | Unit Price | Amount"></textarea>
                    <span class="hint">The extractor drafts a quote for you to check; nothing is confirmed automatically.</span>
                </div>
                <button class="btn" type="submit">Capture reply</button>
            </form>
        </details>
    </div>
</div>

<div class="card mt">
    <div class="card-head">
        <h2>Waiting for assignment (<?= count($unmatched) ?>)</h2>
        <span class="spacer"></span>
        <span class="muted small">These replies could not be matched to one RFQ vendor with confidence</span>
    </div>

    <?php if (!$unmatched): ?>
        <div class="empty"><strong>Nothing waiting</strong>Every captured reply has been matched to an RFQ vendor.</div>
    <?php else: ?>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Received</th><th>From / subject</th><th>Why it needs you</th><th>Assign to</th><th class="col-actions"></th></tr></thead>
                <tbody>
                <?php foreach ($unmatched as $r): ?>
                    <tr class="unmatched">
                        <td class="small nowrap"><?= h(fmt_dt($r['received_at'])) ?><div class="muted"><?= h(reply_source_label((string) $r['source'])) ?></div></td>
                        <td>
                            <a href="rfq-reply.php?id=<?= (int) $r['id'] ?>"><strong><?= h($r['subject']) ?></strong></a>
                            <div class="small muted"><?= h($r['from_name'] ? $r['from_name'] . ' · ' : '') ?><?= h($r['from_email'] ?: 'unknown sender') ?></div>
                            <div class="small muted"><?= (int) $r['attachment_count'] ?> attachment(s)</div>
                        </td>
                        <td class="small"><?= h($r['match_note'] ?: 'Not matched automatically.') ?></td>
                        <td>
                            <form method="post" class="row">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="assign">
                                <input type="hidden" name="reply_id" value="<?= (int) $r['id'] ?>">
                                <select name="rfq_vendor_id" required aria-label="Assign reply to RFQ vendor" style="min-width:230px">
                                    <option value="">Choose RFQ → vendor…</option>
                                    <?php foreach ($recipients as $rec): ?>
                                        <option value="<?= (int) $rec['id'] ?>">RFQ #<?= (int) $rec['rfq_id'] ?> — <?= h($rec['rfq_title']) ?> → <?= h($rec['vendor_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="btn btn-sm btn-primary" type="submit">Assign</button>
                            </form>
                        </td>
                        <td class="col-actions">
                            <form method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete_reply">
                                <input type="hidden" name="reply_id" value="<?= (int) $r['id'] ?>">
                                <button class="btn btn-sm btn-danger" type="submit" data-confirm="Delete this reply and its stored attachments?">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card mt">
    <div class="card-head">
        <h2>Captured replies (<?= count($matched) ?>)</h2>
        <span class="spacer"></span>
        <span class="muted small">most recent first</span>
    </div>

    <?php if (!$matched): ?>
        <div class="empty"><strong>No matched replies yet</strong>Check the mailbox, upload an .eml, or capture a reply manually above.</div>
    <?php else: ?>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Received</th><th>RFQ → vendor</th><th>From / subject</th><th>Source</th><th>Attachments</th><th>Quote</th><th class="col-actions"></th></tr></thead>
                <tbody>
                <?php foreach ($matched as $r): ?>
                    <tr>
                        <td class="small nowrap"><?= h(fmt_dt($r['received_at'])) ?></td>
                        <td class="small">
                            <a href="rfq.php?id=<?= (int) $r['rfq_id'] ?>"><strong>RFQ #<?= (int) $r['rfq_id'] ?></strong></a>
                            <div class="muted"><?= h($r['rfq_title']) ?></div>
                            <div><?= h($r['vendor_name'] ?: '—') ?></div>
                        </td>
                        <td class="small">
                            <a href="rfq-reply.php?id=<?= (int) $r['id'] ?>"><strong><?= h($r['subject']) ?></strong></a>
                            <div class="muted"><?= h($r['from_email'] ?: 'unknown sender') ?></div>
                        </td>
                        <td class="small"><?= h(reply_source_label((string) $r['source'])) ?><div class="muted"><?= h($r['matched_by'] ?? '') ?></div></td>
                        <td class="right"><?= (int) $r['attachment_count'] ?></td>
                        <td>
                            <?php if ($r['quote_id']): ?>
                                <a class="badge <?= $r['quote_status'] === 'confirmed' ? 'confirmed' : 'draft' ?>" href="rfq-quote.php?id=<?= (int) $r['quote_id'] ?>">
                                    <?= h(quote_status_label((string) $r['quote_status'])) ?>
                                </a>
                            <?php else: ?>
                                <span class="badge pending">No quote yet</span>
                            <?php endif; ?>
                        </td>
                        <td class="col-actions nowrap">
                            <a class="btn btn-sm" href="rfq-reply.php?id=<?= (int) $r['id'] ?>">Open reply</a>
                            <a class="btn btn-sm btn-primary" href="rfq-analysis.php?id=<?= (int) $r['rfq_id'] ?>">Analysis</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php page_end(); ?>
