<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$recipientId = (int) ($_GET['recipient_id'] ?? 0);
$stmt = getDB()->prepare(
    'SELECT rv.*, r.title, r.body, r.due_date, v.name AS v_name, v.code AS v_code,
            v.email AS current_email
       FROM rfq_vendors rv
       JOIN rfqs r ON r.id = rv.rfq_id
       JOIN vendors v ON v.id = rv.vendor_id
      WHERE rv.id = ?'
);
$stmt->execute([$recipientId]);
$delivery = $stmt->fetch();

if (!$delivery) {
    flash('error', 'That RFQ delivery was not found.');
    redirect('rfq-queue.php');
}

$subject = (string) ($delivery['sent_subject'] ?: ('Request for Quote: ' . $delivery['title']));
$to = (string) ($delivery['sent_to'] ?: $delivery['email'] ?: $delivery['current_email']);
$fromName = (string) ($delivery['sent_from_name'] ?: (setting('mail_from_name', '') ?: 'BGT Procurement'));
$bodyHtml = (string) ($delivery['sent_body_html'] ?: '');
if ($bodyHtml === '') {
    $bodyHtml = rfq_email_html($delivery, ['name' => $delivery['sent_vendor_name'] ?: $delivery['v_name']]);
}

page_start('Sent RFQ email', 'rfq', 'rfq');
?>

<div class="row">
    <a class="btn btn-sm" href="rfq.php?id=<?= (int) $delivery['rfq_id'] ?>">← Back to RFQ</a>
    <a class="btn btn-sm" href="rfq-queue.php">Sending queue</a>
</div>

<div class="card mt">
    <div class="card-head">
        <h2>📨 Email delivery details</h2>
        <span class="spacer"></span>
        <span class="badge <?= h($delivery['status']) ?>"><?= h($delivery['status']) ?></span>
    </div>
    <dl class="kv">
        <dt>RFQ</dt><dd><a href="rfq.php?id=<?= (int) $delivery['rfq_id'] ?>"><?= h($delivery['title']) ?></a></dd>
        <dt>Vendor</dt><dd><?= h($delivery['sent_vendor_name'] ?: $delivery['v_name']) ?> <span class="muted mono">(<?= h($delivery['v_code']) ?>)</span></dd>
        <dt>To</dt><dd><?= h($to ?: '—') ?></dd>
        <dt>From</dt><dd><?= h($fromName) ?></dd>
        <dt>Subject</dt><dd><?= h($subject) ?></dd>
        <dt>Attempts</dt><dd><?= (int) $delivery['attempts'] ?></dd>
        <dt>Last activity</dt><dd><?= h(fmt_dt($delivery['sent_at'] ?: $delivery['created_at'])) ?></dd>
        <?php if ($delivery['last_error']): ?>
            <dt>Send detail</dt><dd><?= h($delivery['last_error']) ?></dd>
        <?php endif; ?>
    </dl>
</div>

<div class="card mt">
    <div class="card-head">
        <h2>Email content</h2>
        <span class="spacer"></span>
        <span class="muted small">Saved snapshot from the latest successful send</span>
    </div>
    <div class="mt" style="border:1px solid var(--line);border-radius:8px;padding:18px;background:#fff">
        <?= $bodyHtml ?>
    </div>
</div>

<?php page_end(); ?>
