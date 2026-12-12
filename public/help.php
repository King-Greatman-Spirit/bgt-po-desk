<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$topics = [
    'start'       => 'Start here',
    'overview'    => '1. Overview',
    'new-batch'   => '2. New batch',
    'preview'     => '3. Checking the matches',
    'batch'       => '4. Batch — send & retry',
    'po'          => '5. One purchase order',
    'vendors'     => '6. Vendor master',
    'failures'    => 'Why things stop',
    'walkthrough' => 'See it working',
    'glossary'    => 'Words used',
];

page_start('Help & guide', 'help');
?>

<div class="help-grid">

    <nav class="toc">
        <div class="toc-title">In this guide</div>
        <?php foreach ($topics as $id => $label): ?>
            <a href="#<?= h($id) ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <div>

<!-- ============================================================ -->
<section class="card topic" id="start">
    <h2>What this system does, in one minute</h2>

    <p><strong>A purchase order (PO) is a contract.</strong> It says what is being bought, from which company,
    at what price. It is confidential. Today procurement puts 75 of them in one email and sends that email
    to 38 vendors — so every vendor can read all the others' contracts.</p>

    <p><strong>This app makes sure one PO reaches one vendor.</strong> Every delivery is written down, so you can
    prove what was sent, to whom, and when — and fix anything that failed.</p>

    <div class="example">
        <strong>The number that matters</strong>
        75 POs × 38 vendors = <b>2,850 copies</b> of contract documents in circulation.<br>
        What it should have been: <b>75</b>.
    </div>

    <p class="mt"><strong>Three rules the system enforces:</strong></p>
    <ol class="steps">
        <li><b>Never guess.</b> If it cannot tell which vendor a document belongs to, it stops and asks a human.</li>
        <li><b>Never send twice by accident.</b> A delivered PO is locked; resending is a deliberate, separate click.</li>
        <li><b>Never lose a failure.</b> Every attempt is a row — so it can be found, fixed and re-run.</li>
    </ol>

    <p class="mt muted small">The rest of this guide explains each screen the same way: what it is, what you do
    there, and a concrete example from the demo data.</p>
</section>

<!-- ============================================================ -->
<section class="card topic" id="overview">
    <div class="row">
        <h2>1. Overview</h2>
        <span class="spacer"></span>
        <a class="btn btn-sm" href="index.php">Open Overview</a>
    </div>

    <p><strong>What it is:</strong> the front page. It answers one question — <i>where do we stand right now?</i>
    — without opening a single PO.</p>

    <p><strong>What you do here:</strong> read the four counters, then click a batch to work on it.</p>

    <ul class="plain">
        <li><b>Purchase orders</b> — how many POs exist in the system.</li>
        <li><b>Delivered</b> — sent and recorded.</li>
        <li><b>Failed</b> — attempted, but something was wrong (bad email, missing file).</li>
        <li><b>Needs matching</b> — no vendor could be identified. Nothing was sent.</li>
    </ul>

    <div class="example">
        <strong>Example</strong>
        <b>Before sending:</b> POs 75 · Delivered 0 · Failed 0 · Needs matching 2.<br>
        <b>After pressing send:</b> POs 75 · Delivered 71 · Failed 2 · Needs matching 2.<br>
        The 2 in "needs matching" are the honest ones — the system refused to guess.
    </div>
</section>

<!-- ============================================================ -->
<section class="card topic" id="new-batch">
    <div class="row">
        <h2>2. New batch</h2>
        <span class="spacer"></span>
        <a class="btn btn-sm" href="batch-new.php">Open New batch</a>
    </div>

    <p><strong>What it is:</strong> where a delivery run starts. You give the system the PO files; it works out
    which vendor each one belongs to.</p>

    <p><strong>What you do here:</strong></p>
    <ol class="steps">
        <li>Give the batch a label — anything you will recognise later, e.g. <span class="mono">Batch 2026-041</span>.</li>
        <li>Optionally attach a <b>manifest CSV</b> (<span class="mono">po_no, vendor_code</span>). If the ERP can export one, this removes all guesswork.</li>
        <li>Choose the PO PDFs.</li>
        <li>Click <b>Read files and preview</b>.</li>
    </ol>

    <div class="example">
        <strong>Example — three files uploaded</strong>
        <span class="mono">PO-2026-0417.pdf</span> → reads <span class="mono">PO NO: PO-2026-0417</span> and
        <span class="mono">VENDOR CODE: BGT-V0012</span> → matched to <b>Midwest Instruments</b><br>
        <span class="mono">PO-2026-0418.pdf</span> → reads <span class="mono">VENDOR CODE: BGT-V0003</span> → matched to <b>Nova Industrial Parts</b><br>
        <span class="mono">scan-004.pdf</span> → no readable text → <b>needs matching</b>, because it is a scan
    </div>

    <div class="note note-info">
        <b>Nothing is sent at this step.</b> This screen only reads. You approve on the next screen.
    </div>
</section>

<!-- ============================================================ -->
<section class="card topic" id="preview">
    <h2>3. Checking the matches</h2>

    <p><strong>What it is:</strong> the approval step. Every file is listed with the PO number found, the vendor
    code read from the page, and the vendor it resolved to. This is the last chance to catch a wrong match
    before an email exists.</p>

    <p><strong>What you do here:</strong> scan the list. Where the system got it wrong — or could not decide —
    use the <b>Send to</b> dropdown on that row to choose the right vendor. Rows you leave blank stay
    unmatched and will never send.</p>

    <div class="example">
        <strong>Example</strong>
        Row for <span class="mono">PO-2026-0450.pdf</span>: PO number <span class="mono">PO-2026-0450</span>,
        vendor code <span class="mono">BGT-V0001</span>, dropdown = <b>BGT-V0001 · Zenith Oilfield Supplies</b>,
        state = <b>ready</b>.<br>
        Row for <span class="mono">scan-004.pdf</span>: no PO number, no code, state = <b>unmatched</b>,
        reason "No readable text (scanned?)".<br>
        Bottom of screen: <b>Create batch — 3 POs</b>.
    </div>

    <p class="muted small">Why a dropdown and not automatic correction? Because a wrong delivery is worse than a
    late one. The system may suggest; a person decides.</p>
</section>

<!-- ============================================================ -->
<section class="card topic" id="batch">
    <div class="row">
        <h2>4. Batch — send &amp; retry</h2>
        <span class="spacer"></span>
        <a class="btn btn-sm" href="batch.php?id=1">Open the demo batch</a>
    </div>

    <p><strong>What it is:</strong> the control room for one run. A progress bar, a button to send, a button to
    retry, and the full list of every PO with its status.</p>

    <p><strong>What you do here:</strong></p>
    <ul class="plain">
        <li><b>Send remaining (n)</b> — sends every waiting PO. Each one goes to its own vendor, alone.</li>
        <li><b>Retry failed (n)</b> — after you fix the cause, sends only the failed ones. Same code path as the first send.</li>
        <li><b>Export delivery log</b> — downloads a CSV: PO, file, vendor, email, status, attempts, time, error.</li>
        <li><b>Resend</b> — a deliberate duplicate, and it asks you to confirm first.</li>
    </ul>

    <div class="example">
        <strong>Example — the demo run</strong>
        Start: 73 waiting, 2 unmatched.<br>
        Press <b>Send remaining (73)</b> → <b>71 delivered, 2 failed</b>.<br>
        The 2 failures are both POs for <span class="mono">BGT-V0031</span>, whose email address is malformed.
        The 2 unmatched never moved: they still have no vendor.<br>
        You fix the vendor's email, press <b>Retry failed (2)</b> → <b>2 recovered</b>.<br>
        Total delivered: 73. Every one of them has a record.
    </div>

    <div class="example">
        <strong>What the exported log looks like</strong>
        <span class="mono">po_no,vendor,email,status,attempts,sent_at,last_error</span><br>
        <span class="mono">PO-2026-0417,BGT-V0012,vendor@…,sent,1,2026-12-12 17:43,</span><br>
        <span class="mono">PO-2026-0452,BGT-V0031,broken@…,failed,2,,Vendor email is not valid</span>
    </div>
</section>

<!-- ============================================================ -->
<section class="card topic" id="po">
    <h2>5. One purchase order</h2>

    <p><strong>What it is:</strong> the detail page for a single document — its vendor, recipient, how many times
    it was attempted, every attempt with its result, and what the system actually read from the PDF.</p>

    <p><strong>What you do here:</strong> investigate a failure, open the original PDF, or prove a delivery.</p>

    <div class="example">
        <strong>Example — the failing PO</strong>
        Status <b>failed</b> · Vendor <b>Highpoint Survey</b> · Recipient <span class="mono">broken@@highpoint-survey.example</span>
        · Attempts <b>1</b> · Last error <b>"Vendor email is not valid"</b>.<br>
        Delivery history shows one row: when, to whom, result, reason.<br>
        Below, "What the system read from the PDF" shows the extracted text — proof that the vendor code
        really was on the page, so the problem is the email, not the document.
    </div>
</section>

<!-- ============================================================ -->
<section class="card topic" id="vendors">
    <div class="row">
        <h2>6. Vendor master</h2>
        <span class="spacer"></span>
        <a class="btn btn-sm" href="vendors.php">Open Vendors</a>
    </div>

    <p><strong>What it is:</strong> the list of who exists, with one code and one email each. It is the
    <b>only</b> place the system looks up a recipient. If a vendor is not here, their PO cannot send.</p>

    <p><strong>What you do here:</strong> add a vendor, correct an email, deactivate a company, or import a
    whole list from CSV.</p>

    <div class="example">
        <strong>Example — fixing the failure</strong>
        Search <span class="mono">BGT-V0031</span> → Edit → change
        <span class="mono">broken@@highpoint-survey.example</span> to
        <span class="mono">accounts@highpoint.example</span> → Save.<br>
        Go back to the batch and press <b>Retry failed</b>. Both of that vendor's POs now deliver.
    </div>

    <div class="example">
        <strong>CSV import</strong>
        <span class="mono">code,name,email</span><br>
        <span class="mono">BGT-V0039,Ashford Tooling,accounts@ashford.example</span><br>
        Existing codes are updated; new ones are added.
    </div>

    <p class="muted small">Deactivating a vendor stops future deliveries but never rewrites history — already
    sent POs keep their record.</p>
</section>

<!-- ============================================================ -->
<section class="card topic" id="failures">
    <h2>Why things stop</h2>

    <p>Four states, four different meanings. Knowing which one you are looking at tells you exactly what to do.</p>

    <div class="table-scroll mt">
        <table>
            <thead>
                <tr><th>Status</th><th>What happened</th><th>What to do</th></tr>
            </thead>
            <tbody>
                <tr>
                    <td><span class="badge pending">pending</span></td>
                    <td>Matched to a vendor, not sent yet.</td>
                    <td>Press <b>Send remaining</b>.</td>
                </tr>
                <tr>
                    <td><span class="badge unmatched">unmatched</span></td>
                    <td>No vendor could be identified. Nothing was sent.</td>
                    <td>Add the vendor, then re-upload; or pick the vendor in the preview before creating the batch.</td>
                </tr>
                <tr>
                    <td><span class="badge failed">failed</span></td>
                    <td>It tried to send and could not — bad email, inactive vendor, missing file.</td>
                    <td>Fix the vendor record or file, then <b>Retry failed</b>.</td>
                </tr>
                <tr>
                    <td><span class="badge sent">sent</span></td>
                    <td>Delivered and recorded.</td>
                    <td>Nothing. Resend only on purpose.</td>
                </tr>
            </tbody>
        </table>
    </div>

    <p class="mt"><strong>The difference that matters:</strong> <i>unmatched</i> means "we do not know who this
    belongs to" — the system stops before doing harm. <i>Failed</i> means "we knew who, but could not deliver"
    — the fix is usually outside the document, in the vendor record.</p>
</section>

<!-- ============================================================ -->
<section class="card topic" id="walkthrough">
    <h2>See it working — 7 clicks</h2>

    <p>Everything below uses the demo data that ships with the project. It takes about two minutes.</p>

    <ol class="steps">
        <li>Go to <a href="index.php">Overview</a>. Note <b>75 purchase orders</b> and <b>needs matching: 2</b>.</li>
        <li>Open <b>Batch 2026-041</b>. The bar shows 73 waiting, 2 unmatched.</li>
        <li>Press <b>Send remaining (73)</b>. Watch the result: 71 delivered, 2 failed.</li>
        <li>Click a red <b>failed</b> row. Read the reason and the delivery history.</li>
        <li>Go to <a href="vendors.php">Vendors</a>, find <span class="mono">BGT-V0031</span>, fix the email.</li>
        <li>Return to the batch, press <b>Retry failed (2)</b>. Both recover.</li>
        <li>Press <b>Export delivery log</b>. That CSV is your proof for auditors.</li>
    </ol>

    <div class="note note-success">
        That is the whole product: <b>send → see what failed → fix → retry → export the receipt.</b>
        Nothing is hidden, nothing is silently dropped.
    </div>

    <p class="mt"><a class="btn" href="batch.php?id=1">Start step 2 →</a></p>
</section>

<!-- ============================================================ -->
<section class="card topic" id="glossary">
    <h2>Words used</h2>

    <dl class="glossary">
        <dt>PO — purchase order</dt>
        <dd>The buyer's written order to a supplier. Once accepted, it is the contract.</dd>

        <dt>Vendor</dt>
        <dd>The supplier who receives the PO. In this system, one code and one email each.</dd>

        <dt>Vendor code</dt>
        <dd>The unique identifier printed on the PO, e.g. <span class="mono">BGT-V0012</span>. It is how a
        document is matched to a company.</dd>

        <dt>Batch</dt>
        <dd>One upload and delivery run — the 75 POs you are sending today.</dd>

        <dt>Manifest</dt>
        <dd>A CSV listing <span class="mono">po_no, vendor_code</span>. Optional, but it makes matching exact.</dd>

        <dt>Delivery log</dt>
        <dd>The permanent record of every attempt: what, to whom, when, and what happened.</dd>

        <dt>Demo mode</dt>
        <dd>Emails are written to a folder instead of being sent. The document and the receipt are real;
        only the transport is switched off.</dd>
    </dl>
</section>

    </div>
</div>

<?php page_end(); ?>
