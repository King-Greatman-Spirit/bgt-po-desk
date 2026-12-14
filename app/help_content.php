<?php
declare(strict_types=1);

/**
 * Help content — the single source for both the page and the audio.
 *
 * Each topic has:
 *   id      anchor + audio file name
 *   n       the number shown on the chip (0 = no number)
 *   title   heading
 *   speech  what the narrator says (short, spoken English — not the page text verbatim)
 *   html    what the page shows
 *
 * Change the copy here once. Re-run `php tools/build_audio.php` to refresh the voice.
 */

return [

[
    'id'    => 'start',
    'n'     => 0,
    'title' => 'What this system does',
    'speech' => 'Start here. A purchase order is a contract. It says what is being bought, from which company, and at what price. It is confidential. Today, procurement puts seventy five purchase orders in one email and sends that email to thirty eight vendors. So every vendor can read everyone else\'s contract. That is twenty eight hundred and fifty copies of contract documents in circulation. It should have been seventy five. This app makes sure one purchase order reaches one vendor, and that every delivery is written down. Three rules. Never guess which vendor a document belongs to. Never send the same purchase order twice by accident. And never lose a failure. Every attempt is a record, so it can be found, fixed, and re-run.',
    'html' => <<<'HTML'
        <p><strong>A purchase order (PO) is a contract</strong> — what is being bought, from whom, at what price.
        It is confidential.</p>

        <p>Today procurement sends 75 POs in one email to 38 vendors, so every vendor reads everyone else's
        contract. This app makes sure <strong>one PO reaches one vendor</strong>, and records every delivery.</p>

        <div class="example">
            <strong>The number that matters</strong>
            75 POs × 38 vendors = <b>2,850 copies</b> in circulation. It should be <b>75</b>.
        </div>

        <p><strong>Three rules it enforces:</strong> never guess a vendor · never send twice by accident ·
        never lose a failure.</p>
        HTML,
],

[
    'id'    => 'overview',
    'n'     => 1,
    'title' => 'Overview',
    'speech' => 'Section one. Overview. This is the front page, and it answers one question: where do we stand right now? You see four numbers. Purchase orders, delivered, failed, and needs matching. In the demo, before sending, you have seventy five purchase orders, and two that need matching. After you press send, seventy one are delivered, two failed, and the two unmatched are still waiting. The unmatched ones are the honest ones. The system refused to guess who they belong to.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> the front page. It answers one question — <i>where do we stand?</i></p>

        <p><strong>What you do:</strong> read the four counters, then click a batch to work on it.</p>

        <ul class="plain">
            <li><b>Purchase orders</b> — how many POs the system holds.</li>
            <li><b>Delivered</b> — sent and recorded.</li>
            <li><b>Failed</b> — tried, but something was wrong (bad email, missing file).</li>
            <li><b>Needs matching</b> — no vendor could be identified. Nothing was sent.</li>
        </ul>

        <div class="example">
            <strong>Example</strong>
            Before: 75 POs · 0 delivered · 0 failed · 2 need matching.<br>
            After pressing send: 71 delivered · 2 failed · 2 need matching.
        </div>
        HTML,
],

[
    'id'    => 'new-batch',
    'n'     => 2,
    'title' => 'New batch',
    'speech' => 'Section two. New batch. This is where a delivery run starts. You give the system the purchase order files, and it works out which vendor each one belongs to. Give the batch a label. If your ERP can export a manifest, attach it. Then choose the PDFs, and press read files and preview. For example, the file P O dash twenty twenty six dash zero four one seven is read, and it finds vendor code B G T dash V zero zero one two. That matches Midwest Instruments. A scanned file has no readable text, so it is marked needs matching. Nothing is sent at this step. This screen only reads.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> where a delivery run starts.</p>

        <ol class="steps">
            <li>Give the batch a label — e.g. <span class="mono">Batch 2026-041</span>.</li>
            <li>Optionally attach a <b>manifest CSV</b> (<span class="mono">po_no, vendor_code</span>) — removes all guesswork.</li>
            <li>Choose the PO PDFs.</li>
            <li>Press <b>Read files and preview</b>.</li>
        </ol>

        <div class="example">
            <strong>Example — three files</strong>
            <span class="mono">PO-2026-0417.pdf</span> → finds vendor code <span class="mono">BGT-V0012</span>
            → <b>Midwest Instruments</b><br>
            <span class="mono">scan-004.pdf</span> → no readable text → <b>needs matching</b>
        </div>

        <div class="note note-info"><b>Nothing is sent here.</b> This screen only reads.</div>
        HTML,
],

[
    'id'    => 'preview',
    'n'     => 3,
    'title' => 'Checking the matches',
    'speech' => 'Section three. Checking the matches. This is the approval step. Every file is listed with the purchase order number found, the vendor code read from the page, and the vendor it resolved to. This is your last chance to catch a wrong match before an email exists. If the system is wrong, or cannot decide, use the send to dropdown on that row. Any row you leave blank stays unmatched, and never sends. Nothing has been sent yet.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> the approval step — your last chance to catch a wrong match.</p>

        <p><strong>What you do:</strong> scan the list. Where the system is wrong or unsure, use the
        <b>Send to</b> dropdown on that row. Blank rows stay unmatched and never send.</p>

        <div class="example">
            <strong>Example</strong>
            <span class="mono">PO-2026-0450</span> · code <span class="mono">BGT-V0001</span> ·
            dropdown <b>BGT-V0001 · Zenith Oilfield Supplies</b> · state <b>ready</b>.<br>
            <span class="mono">scan-004.pdf</span> · no code · state <b>unmatched</b> · "No readable text (scanned?)".
        </div>

        <p class="muted small">A person decides, because a wrong delivery is worse than a late one.</p>
        HTML,
],

[
    'id'    => 'batch',
    'n'     => 4,
    'title' => 'Batch — send and retry',
    'speech' => 'Section four. Batch. This is the control room for one run. Send remaining sends every waiting purchase order, each one to its own vendor, alone. Retry failed sends only the failed ones, after you fix the cause. Export delivery log gives you the receipt as a spreadsheet. In the demo, you start with seventy three waiting. You press send, and seventy one are delivered and two fail. Both failures are the same vendor, with a broken email address. You fix the email, press retry failed, and both recover. Total delivered: seventy three. Every one recorded.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> the control room for one run.</p>

        <ul class="plain">
            <li><b>Send remaining</b> — sends every waiting PO, one vendor at a time.</li>
            <li><b>Retry failed</b> — after you fix the cause, sends only the failed ones.</li>
            <li><b>Export delivery log</b> — CSV: PO, vendor, email, status, attempts, time, error.</li>
            <li><b>Resend</b> — a deliberate duplicate; it asks you to confirm.</li>
        </ul>

        <div class="example">
            <strong>Example — the demo run</strong>
            73 waiting · 2 unmatched → <b>Send</b> → 71 delivered, 2 failed.<br>
            Both failures are <span class="mono">BGT-V0031</span>, whose email is malformed.<br>
            Fix the email → <b>Retry failed (2)</b> → 2 recovered. Total 73.
        </div>
        HTML,
],

[
    'id'    => 'po',
    'n'     => 5,
    'title' => 'One purchase order',
    'speech' => 'Section five. One purchase order. This is the detail page for a single document. You see its vendor, the recipient, how many times it was attempted, every attempt with its result, and what the system actually read from the PDF. Use it to investigate a failure, open the original document, or prove a delivery. In the example, the status is failed, and the reason is: vendor email is not valid. The extracted text below proves the vendor code was on the page. So the problem is the email, not the document.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> everything about a single document — vendor, recipient, attempts,
        delivery history, and the text read from the PDF.</p>

        <p><strong>What you do:</strong> investigate a failure, open the original, or prove a delivery.</p>

        <div class="example">
            <strong>Example — the failing PO</strong>
            failed · <b>Highpoint Survey</b> · <span class="mono">broken@@highpoint-survey.example</span> ·
            attempts 1 · "Vendor email is not valid".<br>
            The extracted text shows the vendor code really was on the page — so the fault is the email,
            not the document.
        </div>
        HTML,
],

[
    'id'    => 'vendors',
    'n'     => 6,
    'title' => 'Vendor master',
    'speech' => 'Section six. Vendor master. This is the list of who exists, with one code and one email each. It is the only place the system looks up a recipient. If a vendor is not here, their purchase order cannot send. To fix the demo failure, search for B G T dash V zero zero three one, open it, change the broken email to a valid one, and save. Then go back to the batch and press retry failed. Both of that vendor\'s purchase orders now deliver. You can also import a whole list from a CSV file.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> who exists, with one code and one email each. The <b>only</b> place a
        recipient is looked up — if a vendor is missing here, their PO cannot send.</p>

        <p><strong>What you do:</strong> add, correct, deactivate, or import from CSV.</p>

        <div class="example">
            <strong>Example — fixing the failure</strong>
            Search <span class="mono">BGT-V0031</span> → Edit → replace the broken email → Save →
            back to the batch → <b>Retry failed</b> → both POs deliver.
        </div>

        <div class="example">
            <strong>CSV import</strong>
            <span class="mono">code,name,email</span><br>
            <span class="mono">BGT-V0039,Ashford Tooling,accounts@ashford.example</span>
        </div>
        HTML,
],

[
    'id'    => 'failures',
    'n'     => 7,
    'title' => 'Why things stop',
    'speech' => 'Section seven. Why things stop. There are four states, and each one tells you what to do. Pending means matched but not sent yet: press send. Unmatched means no vendor could be identified, and nothing was sent: add the vendor, or pick it in the preview. Failed means it tried and could not deliver: fix the email or the file, then retry. Sent means delivered and recorded: do nothing. The important difference: unmatched means we do not know who it belongs to, so the system stops before doing harm. Failed means we knew who, but could not deliver.',
    'html' => <<<'HTML'
        <div class="table-scroll">
            <table>
                <thead><tr><th>Status</th><th>What happened</th><th>What to do</th></tr></thead>
                <tbody>
                    <tr><td><span class="badge pending">pending</span></td><td>Matched, not sent yet.</td><td>Press <b>Send remaining</b>.</td></tr>
                    <tr><td><span class="badge unmatched">unmatched</span></td><td>No vendor identified. Nothing sent.</td><td>Add the vendor, then pick it in the preview.</td></tr>
                    <tr><td><span class="badge failed">failed</span></td><td>Tried and could not deliver.</td><td>Fix the email or file, then <b>Retry failed</b>.</td></tr>
                    <tr><td><span class="badge sent">sent</span></td><td>Delivered and recorded.</td><td>Nothing. Resend only on purpose.</td></tr>
                </tbody>
            </table>
        </div>

        <p class="mt"><b>Unmatched</b> = we don't know who it belongs to, so it stops before harm.
        <b>Failed</b> = we knew who, but couldn't deliver.</p>
        HTML,
],

];
