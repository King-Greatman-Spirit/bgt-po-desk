<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$topics = require BGT_APP . '/help_content.php';

/* Where each topic's "open the screen" button goes. Routing only — the words live in help_content.php. */
$links = [
    'overview'        => ['index.php', 'Open Overview'],
    'new-batch'       => ['batch-new.php', 'Open New batch'],
    'batch'           => ['batch.php?id=1', 'Open the demo batch'],
    'vendors'         => ['vendors.php', 'Open Vendors'],
    'rfq'             => ['rfqs.php', 'Open RFQs'],
    'reply-inbox'     => ['rfq-inbox.php', 'Open Reply inbox'],
    'quote-review'    => ['rfq-analysis.php?id=1', 'Open demo analysis'],
    'price-analysis'  => ['rfq-analysis.php?id=1', 'Open demo analysis'],
    'signoff'         => ['rfq-analysis.php?id=1#signoff', 'Open sign-off'],
    'mailbox-settings'=> ['settings.php#mailbox', 'Open mailbox settings'],
    'database'        => ['settings.php#system', 'Open system status'],
];

$numbered = array_values(array_filter($topics, static fn(array $t): bool => $t['n'] > 0));

page_start('Help & guide', 'help');
?>

<div class="card help-hero">
    <h2>Every screen, explained — with audio</h2>
    <p class="muted">
        Short version of every screen: what it is, what you do there, and one example.
        Press play and listen while you read, then click a number to jump to it.
        Three narrated video walkthroughs are below — PO desk, sending RFQs, and replies &amp; price analysis.
    </p>
    <div class="chips">
        <?php foreach ($numbered as $t): ?>
            <a class="chip" href="#<?= h($t['id']) ?>"><b><?= (int) $t['n'] ?></b><?= h($t['title']) ?></a>
        <?php endforeach; ?>
    </div>
</div>

<div class="card mt">
    <div class="card-head">
        <h2>PO Desk walkthrough</h2>
        <span class="spacer"></span>
        <span class="muted small">Upload → match → preview → send → retry</span>
    </div>
    <video class="mt" controls preload="metadata"
           style="width:100%;max-width:900px;border-radius:8px">
        <source src="demo/bgt-walkthrough.mp4" type="video/mp4">
        Your browser cannot play this video. <a href="demo/bgt-walkthrough.mp4">Download it instead</a>.
    </video>
</div>

<div class="card mt">
    <div class="card-head">
        <h2>RFQ walkthrough</h2>
        <span class="spacer"></span>
        <span class="muted small">Create → preview → select vendors → send · captions included</span>
    </div>
    <video class="mt" controls preload="metadata"
           style="width:100%;max-width:900px;border-radius:8px">
        <source src="demo/rfq-walkthrough.mp4" type="video/mp4">
        <track kind="subtitles" src="demo/rfq-walkthrough.vtt" srclang="en" label="English" default>
        Your browser cannot play this video. <a href="demo/rfq-walkthrough.mp4">Download it instead</a>.
    </video>
</div>

<div class="card mt">
    <div class="card-head">
        <h2>RFQ response &amp; price analysis walkthrough</h2>
        <span class="spacer"></span>
        <span class="muted small">Capture replies → review quotes → score → sign off → export · captions included</span>
    </div>
    <video class="mt" controls preload="metadata"
           style="width:100%;max-width:900px;border-radius:8px">
        <source src="demo/analysis-walkthrough.mp4" type="video/mp4">
        <track kind="subtitles" src="demo/analysis-walkthrough.vtt" srclang="en" label="English" default>
        Your browser cannot play this video. <a href="demo/analysis-walkthrough.mp4">Download it instead</a>.
    </video>
</div>

<div class="help-grid mt">

    <nav class="toc">
        <div class="toc-title">In this guide</div>
        <?php foreach ($topics as $t): ?>
            <a href="#<?= h($t['id']) ?>">
                <?= $t['n'] > 0 ? '<span class="toc-n">' . (int) $t['n'] . '</span> ' : '' ?><?= h($t['title']) ?>
            </a>
        <?php endforeach; ?>
        <a href="#walkthrough"><span class="toc-n">+</span> PO desk: 7 clicks</a>
        <a href="#analysis-tour"><span class="toc-n">+</span> Replies &amp; analysis: 7 clicks</a>
        <a href="#glossary"><span class="toc-n">+</span> Words used</a>
    </nav>

    <div>

    <?php foreach ($topics as $t): ?>
        <section class="card topic" id="<?= h($t['id']) ?>">
            <div class="topic-head">
                <?php if ($t['n'] > 0): ?>
                    <span class="num"><?= (int) $t['n'] ?></span>
                <?php endif; ?>
                <h2><?= h($t['title']) ?></h2>
                <?php if (isset($links[$t['id']])): ?>
                    <a class="btn btn-sm" href="<?= h($links[$t['id']][0]) ?>"><?= h($links[$t['id']][1]) ?></a>
                <?php endif; ?>
            </div>

            <?php if (is_file(__DIR__ . '/assets/audio/' . $t['id'] . '.mp3')): ?>
            <div class="audio-block">
                <span class="audio-label">Listen</span>
                <audio controls preload="metadata" src="assets/audio/<?= h($t['id']) ?>.mp3"></audio>
                <span class="audio-fail">Audio for this section is not available.</span>
            </div>
            <?php endif; ?>

            <?= $t['html'] ?>
        </section>
    <?php endforeach; ?>

<!-- ============================================================ -->
<section class="card topic" id="walkthrough">
    <div class="topic-head">
        <h2>PO desk — 7 clicks</h2>
    </div>

    <ol class="steps">
        <li><a href="index.php">Overview</a>: note <b>75 POs</b> and <b>needs matching: 2</b>.</li>
        <li>Open <b>Batch 2026-041</b>. 73 waiting, 2 unmatched.</li>
        <li>Press <b>Send remaining (73)</b> → 71 delivered, 2 failed.</li>
        <li>Click a red <b>failed</b> row and read the reason.</li>
        <li><a href="vendors.php">Vendors</a>: fix the email for <span class="mono">BGT-V0031</span>.</li>
        <li>Back to the batch → <b>Retry failed (2)</b> → both recover.</li>
        <li><b>Export delivery log</b> — that CSV is your proof.</li>
    </ol>

    <p><a class="btn" href="batch.php?id=1">Start step 2 →</a></p>
</section>

<!-- ============================================================ -->
<section class="card topic" id="analysis-tour">
    <div class="topic-head">
        <h2>Replies &amp; price analysis — 7 clicks</h2>
    </div>

    <ol class="steps">
        <li><a href="settings.php#mailbox">Settings → Mailbox capture</a>: keep the safe demo drop folder, or choose IMAP for a real mailbox.</li>
        <li><a href="rfq-inbox.php">Reply inbox → Check mailbox now</a>: Delta Marine's reply is captured, matched to RFQ #1 and drafted.</li>
        <li>Click <b>Draft — needs review</b> to open the editable quote form.</li>
        <li>Check the extracted figures and line items, set a manual <b>financial capacity (1–5)</b>, then <b>Save &amp; confirm quote</b>.</li>
        <li><a href="rfq-analysis.php?id=1">Price analysis</a>: compare response counts, weighted scores, lowest price vs best score, and the line-item matrix.</li>
        <li>Under <b>Recommendation &amp; approval sign-off</b>: recommend a confirmed quote and sign; a different person approves or declines.</li>
        <li><b>Export Excel</b> or <b>Print / PDF</b> → the analysis sheet for the file.</li>
    </ol>

    <p><a class="btn" href="rfq-inbox.php">Start step 2 →</a></p>
</section>

<!-- ============================================================ -->
<section class="card topic" id="glossary">
    <div class="topic-head">
        <h2>Words used</h2>
    </div>

    <dl class="glossary">
        <dt>PO</dt><dd>Purchase order — the buyer's written order, and the contract behind it.</dd>
        <dt>Vendor</dt><dd>The supplier who receives the PO. One code, one email.</dd>
        <dt>Vendor code</dt><dd>Unique identifier printed on the PO, e.g. <span class="mono">BGT-V0012</span>.</dd>
        <dt>Batch</dt><dd>One upload and delivery run.</dd>
        <dt>Manifest</dt><dd>CSV of <span class="mono">po_no, vendor_code</span> that removes guesswork.</dd>
        <dt>Delivery log</dt><dd>The permanent record of every attempt.</dd>
        <dt>RFQ</dt><dd>Request for quotation — an invitation to selected vendors to quote for goods or services.</dd>
        <dt>Reply inbox</dt><dd>Captured supplier replies waiting to be matched to an RFQ vendor and turned into quotes.</dd>
        <dt>Draft quote</dt><dd>Extracted or entered figures that a person still has to check. Not scored as final.</dd>
        <dt>Confirmed quote</dt><dd>A quote a person has checked and confirmed. Included in the price comparison.</dd>
        <dt>Price analysis</dt><dd>The comparison sheet: responses, line items, scores, rank, recommendation and approval.</dd>
        <dt>Typed signature</dt><dd>Signer types their full name to sign a recommendation or approval decision.</dd>
        <dt>IMAP</dt><dd>The mail protocol used to read supplier replies from a mailbox (Gmail, Outlook, custom).</dd>
        <dt>Drop folder</dt><dd>Local <span class="mono">.eml</span> folder used to capture replies in demo mode, without a real mailbox.</dd>
        <dt>Demo mode</dt><dd>Emails are written to a folder, not sent. Everything else is real.</dd>
    </dl>
</section>

    </div>
</div>

<?php page_end(); ?>
