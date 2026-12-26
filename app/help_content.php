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

/* ============================================================
 * RFQ response & price analysis
 * ============================================================ */

[
    'id'    => 'rfq',
    'n'     => 8,
    'title' => 'RFQs & sending invitations',
    'speech' => 'Section eight. RFQs. An RFQ is a request for quotation. Give it a title and category, choose the vendors who should quote, save it, then send each vendor its own email. Nothing sends until you press send in the sending queue, and in demo mode every email goes to the outbox folder, not to a real supplier. On each RFQ you can see how many vendors replied, how many quotes are confirmed, which vendors are still waiting, and open the reply inbox or price analysis.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> a request for quotation sent to selected vendors, with a record of who was
        asked, who replied, and which quotes are ready for comparison.</p>

        <ol class="steps">
            <li>On <a href="rfqs.php">RFQs</a>, enter a title and category — save them as presets if you will reuse them.</li>
            <li>Pick the vendors to invite, or add the matching category automatically.</li>
            <li>Save the RFQ, preview the email, then tick the vendors and send from the <b>sending queue</b>.</li>
            <li>Open the RFQ to see per-vendor delivery status, replies, draft or confirmed quotes, and quick links to
                <b>Price analysis</b> and <b>Reply inbox</b>.</li>
        </ol>

        <div class="example">
            <strong>Example — RFQ Demo</strong>
            “RFQ Demo — Hydraulic Hose Supply” invited four vendors.<br>
            In demo mode, invitations and replies never leave the system — they are written to
            <span class="mono">storage/outbox</span> or read from the demo inbox.
        </div>

        <div class="note note-info"><b>One RFQ email per vendor.</b> Vendors never see who else was invited.
        <b>View email</b> shows the exact message that was stored for a sent invitation.</div>
        HTML,
],

[
    'id'    => 'reply-inbox',
    'n'     => 9,
    'title' => 'Capturing supplier replies',
    'speech' => 'Section nine. Reply inbox. Supplier answers arrive as emails, and the inbox captures them in one of three ways: read the demo drop folder, connect a real mailbox over I M A P, or upload a dot eml file or paste a reply manually. The system reads the message and attachments, then matches it to the right R F Q and vendor by thread header, sender address, subject reference, or by asking you to assign it. Unmatched replies wait in the inbox and nothing is guessed.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> the place where supplier replies land and get matched to an RFQ vendor.</p>

        <p><strong>Ways a reply can arrive:</strong></p>
        <ul class="plain">
            <li><b>Check mailbox</b> — in demo mode this reads <span class="mono">.eml</span> files from the drop
                folder (<span class="mono">storage/inbox</span>). In IMAP mode it reads unread messages from the configured mailbox.</li>
            <li><b>Upload .eml</b> — save an email file from your mail app and upload it here.</li>
            <li><b>Draw a reply manually</b> — capture a phone call or forwarded quote by typing the sender, subject,
                body and quote figures.</li>
        </ul>

        <p>Matching tries the <b>In-Reply-To</b> header against our sent email, then the sender address, the RFQ
        reference in the subject, and finally asks you to <b>assign</b> the reply to an RFQ vendor.</p>

        <div class="example">
            <strong>What happens next</strong>
            Matched reply → a <b>draft quote</b> is extracted and queued for your review.<br>
            Unmatched reply → stays in the inbox until a person assigns it.
        </div>

        <div class="note note-info">Replies and attachments are stored locally; duplicate Message-IDs are skipped when
        you check the mailbox again. Capture only reads — it never emails suppliers.</div>
        HTML,
],

[
    'id'    => 'quote-review',
    'n'     => 10,
    'title' => 'Reviewing a supplier quote',
    'speech' => 'Section ten. Reviewing a quote. The assistant reads prices, line items, currency, tax, delivery, payment terms and validity from the reply, but supplier formats vary, so every extracted quote starts as a draft. Check the confidence and notes, correct any field or line item, add a manual financial capacity rating from one to five, then press save and confirm. Only confirmed quotes are compared. You can reopen a confirmed quote later, or re-read the original reply to discard edits.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> the editable quote form — the human check before figures count.</p>

        <ul class="plain">
            <li><b>Draft — needs review</b> — extraction is only a suggestion; it is not used for final comparison until confirmed.</li>
            <li>Check the <b>extraction confidence</b> and notes, then correct totals, tax, line items, delivery days,
                payment terms and validity.</li>
            <li>Line items use one row per line: <span class="mono">Description | Qty | Unit | Unit Price | Amount</span>.
                Leave Amount blank to calculate Qty × Unit Price.</li>
            <li>Give a <b>financial capacity</b> rating (1–5) from your own checks — the system does not fetch financial data.</li>
            <li><b>Save &amp; confirm quote</b> adds it to scoring. <b>Reopen</b> for edits sends it back to draft.</li>
        </ul>

        <div class="example">
            <strong>Example</strong>
            A supplier writes “Total including VAT: NGN 3,332,500.00” and “Delivery: 10 working days”.<br>
            The draft shows those figures and four line items; you check them, rate financial capacity 4, and confirm.
        </div>

        <div class="note note-info">A later reply never overwrites a confirmed quote — it stays in the reply history
        until you choose to reopen and re-read.</div>
        HTML,
],

[
    'id'    => 'price-analysis',
    'n'     => 11,
    'title' => 'Price analysis sheet',
    'speech' => 'Section eleven. Price analysis. For one R F Q this sheet compares every invited vendor: who replied, how fast, whether their quote is draft or confirmed, their total, line items, delivery, payment and financial rating. Each vendor gets a score from zero to one hundred weighted by your settings. The lowest price and the best evaluated score are highlighted separately, because they are not always the same vendor. Draft quotes are shown as provisional, and mixed currencies are flagged. You can print the sheet or save it as P D F, or export it to Excel.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> one sheet that shows responses, compares quotes line by line, scores vendors,
        and records the recommendation and approval.</p>

        <div class="stat-grid">
            <div class="stat"><div class="stat-num">Replied</div><div class="stat-label">who answered</div></div>
            <div class="stat"><div class="stat-num">Awaiting</div><div class="stat-label">non-responders</div></div>
            <div class="stat"><div class="stat-num">Confirmed</div><div class="stat-label">quotes in scoring</div></div>
        </div>

        <p><strong>How scoring works:</strong> criteria scores are 0–100 and combined using the weights in Settings
        (defaults: Price 45, Delivery 20, Response 10, Payment 10, Financial 15). Price is relative to the lowest
        total in the same currency; delivery to the fastest lead time; response speed to the fastest reply;
        payment reaches 100 at 30 credit days; financial capacity is the manual rating × 20.
        <b>Rank is by evaluated score, not price alone.</b></p>

        <ul class="plain">
            <li><b>Vendor comparison</b> — response, quote status, total, delivery, payment, validity, scores, rank and flags.</li>
            <li><b>Line-item comparison</b> — matching item descriptions side by side, plus quote measures.</li>
            <li><b>Mixed currencies</b> — flagged; price is scored within each currency and lowest price is withheld.</li>
            <li><b>Print / PDF</b> and <b>Export Excel</b> — workbook tabs: Summary, Item Comparison, Line Items, Replies, Activity Log.</li>
        </ul>

        <div class="note note-info">Excel exports contain values only (no formulas), so text from supplier emails cannot
        execute as a formula.</div>
        HTML,
],

[
    'id'    => 'signoff',
    'n'     => 12,
    'title' => 'Recommendation & approval sign-off',
    'speech' => 'Section twelve. Sign off. The recommending officer chooses a confirmed quote, explains why, and signs by typing their full name. A different person must then approve or decline, also signing with their own name. If the recommendation is revised, the earlier approval is cleared and needs a fresh signature. This is a decision record only. Approving never awards the job and never creates a purchase order automatically.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> the decision record at the bottom of the price analysis sheet.</p>

        <ol class="steps">
            <li><b>Recommend</b> — pick any confirmed quote (not only the lowest price), add a note, type the
                recommending officer's full name, job title and signature.</li>
            <li><b>Approve or decline</b> — a different person enters their name, title, decision, note and typed signature.</li>
            <li>Revising the recommendation after approval clears the old approval and asks for a fresh sign-off.</li>
        </ol>

        <div class="example">
            <strong>Signature rule</strong>
            The typed signature must match the signer's full name (spaces and capitals are ignored).<br>
            The approver's normalised name must differ from the recommender's.
        </div>

        <div class="note note-warn"><b>No automatic award or PO.</b> Approving records a decision only — continue with
        the normal PO process. Defaults for names and titles live in <a href="settings.php#analysis">Settings</a>.</div>
        HTML,
],

[
    'id'    => 'mailbox-settings',
    'n'     => 13,
    'title' => 'Mailbox capture settings',
    'speech' => 'Section thirteen. Mailbox settings. Under Settings you choose how replies are captured: manual, demo drop folder, or a real I M A P mailbox. Presets fill the server details for Gmail and Outlook. Gmail needs two step verification and an app password. Outlook and Microsoft three sixty five depend on your tenant admin enabling I M A P and basic authentication. Saving settings never contacts suppliers; testing the connection only signs in and checks the folder.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> <a href="settings.php#mailbox">Settings → Mailbox capture</a>.</p>

        <ul class="plain">
            <li><b>Manual</b> — capture replies only by upload, paste, or manual entry.</li>
            <li><b>Demo drop folder</b> — read <span class="mono">.eml</span> files from <span class="mono">storage/inbox</span>
                (or your chosen folder). Safe default; never contacts a mailbox.</li>
            <li><b>IMAP</b> — read unread replies from Gmail, Outlook/Microsoft 365, or a custom IMAP server.</li>
        </ul>

        <div class="grid-2">
            <div class="example">
                <strong>Gmail</strong>
                Host <span class="mono">imap.gmail.com</span> · port <span class="mono">993</span> · SSL<br>
                Turn on 2-Step Verification, create a Google <b>App Password</b>, and use it here —
                your normal Gmail password will not work over IMAP.
            </div>
            <div class="example">
                <strong>Outlook / Microsoft 365</strong>
                Host <span class="mono">outlook.office365.com</span> · port <span class="mono">993</span> · SSL<br>
                Your tenant admin may need to enable IMAP and app passwords; basic-auth availability depends
                on the organisation's policy.
            </div>
        </div>

        <p>The <b>Save &amp; test connection</b> button signs in, opens the chosen folder and reports how many unread
        messages it sees. Nothing is sent to suppliers.</p>
        HTML,
],

[
    'id'    => 'database',
    'n'     => 14,
    'title' => 'SQLite & MySQL',
    'speech' => 'Section fourteen. Database. By default the app stores everything in a single SQLite file inside the storage folder, so it runs with no setup for a demo. For a shared server, switch to MySQL using environment variables for host, port, database name, user and password. The same schema and tests run on both engines, and Settings shows which database is in use.',
    'html' => <<<'HTML'
        <p><strong>What it is:</strong> where the app keeps its data. <a href="settings.php#system">Settings → System status</a>
        shows the active database.</p>

        <ul class="plain">
            <li><b>SQLite (default)</b> — one file at <span class="mono">storage/bgt.sqlite</span>. No server setup;
                good for local use and demos.</li>
            <li><b>MySQL</b> — set <span class="mono">BGT_DB_DRIVER=mysql</span> and
                <span class="mono">BGT_DB_HOST</span>, <span class="mono">BGT_DB_PORT</span>,
                <span class="mono">BGT_DB_NAME</span>, <span class="mono">BGT_DB_USER</span>,
                <span class="mono">BGT_DB_PASS</span>. Tables are created automatically on first connection.</li>
        </ul>

        <div class="example">
            <strong>Local test on both engines</strong>
            <span class="mono">php tests/run.php</span> — SQLite<br>
            <span class="mono">BGT_TEST_MYSQL=1 BGT_TEST_MYSQL_DB=bgt_test php tests/run.php</span> — MySQL
            <span class="muted">(the named test database is wiped)</span>
        </div>

        <p class="muted small">Production MySQL credentials and hosting are still a deployment step; everything in the
        app is portable between the two engines.</p>
        HTML,
],

];
