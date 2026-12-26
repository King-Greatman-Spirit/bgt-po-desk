<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();
$user = current_user();
$tryResult = null;
$tryText = '';

/* ------------------------------------------------------------
 * Actions
 * ---------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_mail') {
        $driver = in_array($_POST['mail_driver'] ?? '', ['log', 'smtp'], true) ? $_POST['mail_driver'] : 'log';
        $from = trim((string) ($_POST['mail_from'] ?? ''));
        $copy = trim((string) ($_POST['mail_copy_to'] ?? ''));

        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'The sender address is not a valid email.');
            redirect('settings.php');
        }

        if ($copy !== '' && !filter_var($copy, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'The copy address is not a valid email.');
            redirect('settings.php');
        }

        setting_set('mail_driver', $driver);
        setting_set('mail_from', $from);
        setting_set('mail_from_name', trim((string) ($_POST['mail_from_name'] ?? 'Procurement')));
        setting_set('mail_copy_to', $copy);
        setting_set('smtp_host', trim((string) ($_POST['smtp_host'] ?? '')));
        setting_set('smtp_port', (string) max(1, (int) ($_POST['smtp_port'] ?? 587)));
        setting_set('smtp_secure', in_array($_POST['smtp_secure'] ?? '', ['none', 'tls', 'ssl'], true) ? $_POST['smtp_secure'] : 'tls');
        setting_set('smtp_user', trim((string) ($_POST['smtp_user'] ?? '')));

        $pass = (string) ($_POST['smtp_pass'] ?? '');
        if ($pass !== '') {
            setting_set('smtp_pass', $pass);
        }

        if (isset($_POST['do_test'])) {
            $to = trim((string) ($_POST['test_to'] ?? ''));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                flash('error', 'Settings saved, but enter a valid address for the test email.');
                redirect('settings.php');
            }
            $result = send_mail(
                $to,
                'Test recipient',
                'BGT PO Desk — test email',
                '<p>This is a test from BGT PO Desk. If you can read this, delivery is configured correctly.</p>'
            );
            flash($result['ok'] ? 'success' : 'error', 'Settings saved. Test email: ' . $result['detail']);
            redirect('settings.php');
        }

        flash('success', 'Email settings saved.');
        redirect('settings.php');
    }

    if ($action === 'save_mailbox') {
        $driver = in_array($_POST['mailbox_driver'] ?? '', ['manual', 'dropfolder', 'imap'], true)
            ? (string) $_POST['mailbox_driver'] : 'dropfolder';
        $provider = in_array($_POST['mailbox_provider'] ?? '', ['gmail', 'outlook', 'custom'], true)
            ? (string) $_POST['mailbox_provider'] : 'gmail';
        $secure = in_array($_POST['imap_secure'] ?? '', ['ssl', 'tls', 'none'], true)
            ? (string) $_POST['imap_secure'] : 'ssl';

        setting_set('mailbox_driver', $driver);
        setting_set('mailbox_provider', $provider);
        setting_set('inbox_dir', trim((string) ($_POST['inbox_dir'] ?? '')));
        setting_set('imap_host', trim((string) ($_POST['imap_host'] ?? '')));
        $port = (int) ($_POST['imap_port'] ?? 0);
        setting_set('imap_port', $port > 0 ? (string) $port : '');
        setting_set('imap_secure', $secure);
        setting_set('imap_user', trim((string) ($_POST['imap_user'] ?? '')));
        setting_set('imap_folder', trim((string) ($_POST['imap_folder'] ?? 'INBOX')) ?: 'INBOX');
        setting_set('imap_mark_seen', isset($_POST['imap_mark_seen']) ? '1' : '0');

        $pass = (string) ($_POST['imap_pass'] ?? '');
        if ($pass !== '') {
            setting_set('imap_pass', $pass);
        }
        if (isset($_POST['clear_imap_pass'])) {
            setting_set('imap_pass', '');
        }

        if (isset($_POST['do_test'])) {
            $config = mailbox_config();
            if ($config['driver'] !== 'imap') {
                flash('warn', 'Settings saved. Switch mode to IMAP before testing a live connection.');
                redirect('settings.php#mailbox');
            }
            $test = mailbox_imap_test($config);
            flash($test['ok'] ? 'success' : 'error', 'Settings saved. Connection test: ' . $test['detail']);
            redirect('settings.php#mailbox');
        }

        flash('success', 'Mailbox capture settings saved.');
        redirect('settings.php#mailbox');
    }

    if ($action === 'save_analysis') {
        foreach (['price', 'delivery', 'response', 'payment', 'financial'] as $key) {
            $value = max(0, min(100, (int) round((float) ($_POST['score_weight_' . $key] ?? 0))));
            setting_set('score_weight_' . $key, (string) $value);
        }
        $currency = strtoupper(trim((string) ($_POST['analysis_default_currency'] ?? 'NGN')));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            $currency = 'NGN';
        }
        setting_set('analysis_default_currency', $currency);
        setting_set('analysis_company_name', trim((string) ($_POST['analysis_company_name'] ?? '')));
        setting_set('analysis_footer_note', trim((string) ($_POST['analysis_footer_note'] ?? '')));
        setting_set('recommender_name', trim((string) ($_POST['recommender_name'] ?? '')));
        setting_set('recommender_title', trim((string) ($_POST['recommender_title'] ?? '')));
        setting_set('approver_name', trim((string) ($_POST['approver_name'] ?? '')));
        setting_set('approver_title', trim((string) ($_POST['approver_title'] ?? '')));
        flash('success', 'Price analysis and sign-off settings saved.');
        redirect('settings.php#analysis');
    }

    if ($action === 'save_docs') {
        $vendorPattern = (string) ($_POST['vendor_pattern'] ?? '');
        $poPattern = (string) ($_POST['po_pattern'] ?? '');

        foreach ([['vendor', $vendorPattern], ['PO', $poPattern]] as [$label, $pattern]) {
            if ($pattern !== '' && @preg_match($pattern, '') === false) {
                flash('error', "The $label pattern is not a valid regular expression.");
                redirect('settings.php');
            }
        }

        setting_set('pdftotext_bin', trim((string) ($_POST['pdftotext_bin'] ?? '')));
        setting_set('tesseract_bin', trim((string) ($_POST['tesseract_bin'] ?? '')));
        setting_set('pdftoppm_bin', trim((string) ($_POST['pdftoppm_bin'] ?? '')));
        setting_set('ocr_max_pages', (string) max(1, min(20, (int) ($_POST['ocr_max_pages'] ?? 3))));
        setting_set('vendor_pattern', $vendorPattern);
        setting_set('po_pattern', $poPattern);

        if (isset($_POST['do_try'])) {
            $tryText = (string) ($_POST['try_text'] ?? '');
            $found = extract_fields($tryText);
            [$vendor, $code] = resolve_vendor($found['vendor_codes']);
            $tryResult = [
                'po_nos' => $found['po_nos'],
                'codes'  => $found['vendor_codes'],
                'chosen' => $code,
                'vendor' => $vendor['name'] ?? null,
            ];
            flash('success', 'Reading settings saved.');
        } else {
            flash('success', 'Reading settings saved.');
            redirect('settings.php');
        }
    }

    if ($action === 'save_password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $again = (string) ($_POST['new_password_2'] ?? '');

        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        $hash = (string) $stmt->fetchColumn();

        if (!password_verify($current, $hash)) {
            flash('error', 'The current password is not correct.');
        } elseif (strlen($new) < 8) {
            flash('error', 'The new password must be at least 8 characters.');
        } elseif ($new !== $again) {
            flash('error', 'The two new passwords do not match.');
        } else {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
            flash('success', 'Password changed.');
        }
        redirect('settings.php');
    }

    if ($action === 'save_login_hint') {
        setting_set('demo_hint', isset($_POST['demo_hint']) ? '1' : '0');
        flash('success', 'Login page updated.');
        redirect('settings.php');
    }

    if ($action === 'clear_history') {
        $pdo->exec('DELETE FROM deliveries');
        $pdo->exec('DELETE FROM pos');
        $pdo->exec('DELETE FROM batches');

        foreach (glob(BGT_STORAGE . '/pos/*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob(BGT_STORAGE . '/pos/*') ?: [] as $folder) {
            @rmdir($folder);
        }
        foreach (glob(BGT_STORAGE . '/outbox/*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob(BGT_STORAGE . '/outbox/*') ?: [] as $folder) {
            @rmdir($folder);
        }

        flash('success', 'All batches and delivery history cleared. Vendors can now be deleted.');
        redirect('settings.php');
    }

    if ($action === 'reset_demo') {
        /* Release the database first: seed.php replaces the file, and Windows
           will not replace an open file. */
        $pdo = null;
        closeDB();

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BGT_ROOT . '/seed.php') . ' 2>&1', $out, $code);

        if ($code === 0) {
            flash('success', 'Demo reset: 38 vendors, the 75-PO batch, and the demo password are back.');
        } else {
            flash('error', 'Reset failed: ' . implode(' ', array_slice($out, -3)));
        }
        redirect('index.php');
    }
}

/* ------------------------------------------------------------
 * View data
 * ---------------------------------------------------------- */

$driver = setting('mail_driver', 'log');
$hasPass = setting('smtp_pass', '') !== '';
$ocr = ocr_bins();
$mailbox = mailbox_config();
$mailboxProviders = mailbox_providers();
$mailboxHasPass = $mailbox['pass'] !== '';
$weights = score_weights();

page_start('Settings', 'settings');
?>

<div class="grid-2">

    <div class="card">
        <div class="card-head"><h2>Email delivery</h2></div>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_mail">

            <div class="field">
                <label for="mail_driver">Mode</label>
                <select id="mail_driver" name="mail_driver">
                    <option value="log" <?= $driver === 'log' ? 'selected' : '' ?>>Demo — write emails to storage/outbox</option>
                    <option value="smtp" <?= $driver === 'smtp' ? 'selected' : '' ?>>Live — send through SMTP</option>
                </select>
                <span class="hint">Demo mode never contacts a real supplier. Switch to SMTP only when you are ready.</span>
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="mail_from">Sender address</label>
                    <input id="mail_from" name="mail_from" type="email" required value="<?= h(setting('mail_from', '')) ?>">
                </div>
                <div class="field">
                    <label for="mail_from_name">Sender name</label>
                    <input id="mail_from_name" name="mail_from_name" type="text" value="<?= h(setting('mail_from_name', '')) ?>">
                </div>
            </div>

            <div class="field">
                <label for="mail_copy_to">Copy every email to</label>
                <input id="mail_copy_to" name="mail_copy_to" type="email" value="<?= h(setting('mail_copy_to', '')) ?>" placeholder="you@gmail.com">
                <span class="hint">A silent copy (BCC) of every PO email sent, for your records. Leave empty for none.</span>
            </div>

            <div class="grid-3">
                <div class="field">
                    <label for="smtp_host">SMTP host</label>
                    <input id="smtp_host" name="smtp_host" type="text" value="<?= h(setting('smtp_host', '')) ?>" placeholder="smtp.office365.com">
                </div>
                <div class="field">
                    <label for="smtp_port">Port</label>
                    <input id="smtp_port" name="smtp_port" type="text" inputmode="numeric" value="<?= h(setting('smtp_port', '587')) ?>">
                </div>
                <div class="field">
                    <label for="smtp_secure">Security</label>
                    <select id="smtp_secure" name="smtp_secure">
                        <?php foreach (['tls' => 'STARTTLS', 'ssl' => 'SSL', 'none' => 'None'] as $value => $label): ?>
                            <option value="<?= $value ?>" <?= setting('smtp_secure') === $value ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="smtp_user">Username</label>
                    <input id="smtp_user" name="smtp_user" type="text" value="<?= h(setting('smtp_user', '')) ?>" autocomplete="off">
                </div>
                <div class="field">
                    <label for="smtp_pass">Password</label>
                    <input id="smtp_pass" name="smtp_pass" type="password" autocomplete="new-password"
                           placeholder="<?= $hasPass ? 'saved — leave blank to keep' : 'not set' ?>">
                </div>
            </div>

            <div class="row">
                <button class="btn btn-primary" type="submit">Save email settings</button>
            </div>

            <div class="field" style="border-top:1px solid var(--line); padding-top:14px">
                <label for="test_to">Send a test email</label>
                <div class="row">
                    <input id="test_to" name="test_to" type="email" placeholder="you@company.com" style="max-width:280px">
                    <button class="btn" type="submit" name="do_test" value="1" formnovalidate>Send test</button>
                </div>
                <span class="hint">Saves the settings above first, then sends. In demo mode it lands in the outbox.</span>
            </div>
        </form>
    </div>

    <div class="card" id="mailbox">
        <div class="card-head">
            <h2>Mailbox capture (supplier replies)</h2>
            <span class="spacer"></span>
            <span class="badge <?= $mailbox['driver'] === 'imap' ? 'sent' : ($mailbox['driver'] === 'manual' ? 'pending' : 'draft') ?>">
                <?= h(mailbox_driver_labels()[$mailbox['driver']] ?? $mailbox['driver']) ?>
            </span>
        </div>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_mailbox">

            <div class="grid-2">
                <div class="field">
                    <label for="mailbox_driver">Capture mode</label>
                    <select id="mailbox_driver" name="mailbox_driver">
                        <?php foreach (mailbox_driver_labels() as $value => $label): ?>
                            <option value="<?= h($value) ?>" <?= $mailbox['driver'] === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="hint">Demo drop folder and manual capture never contact a real mailbox. IMAP reads unread replies from the account below.</span>
                </div>
                <div class="field">
                    <label for="mailbox_provider">Mail provider preset</label>
                    <select id="mailbox_provider" name="mailbox_provider">
                        <?php foreach ($mailboxProviders as $key => $preset): ?>
                            <option value="<?= h($key) ?>" <?= $mailbox['provider'] === $key ? 'selected' : '' ?>
                                    data-host="<?= h($preset['host']) ?>" data-port="<?= (int) $preset['port'] ?>" data-secure="<?= h($preset['secure']) ?>">
                                <?= h($preset['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <span class="hint">Choosing a preset fills the server details below. You can still edit them.</span>
                </div>
            </div>

            <div class="grid-3">
                <div class="field">
                    <label for="imap_host">IMAP host</label>
                    <input id="imap_host" name="imap_host" type="text" value="<?= h(setting('imap_host', '')) ?>" placeholder="<?= h($mailbox['host']) ?>">
                </div>
                <div class="field">
                    <label for="imap_port">Port</label>
                    <input id="imap_port" name="imap_port" type="text" inputmode="numeric" value="<?= h(setting('imap_port', '')) ?>" placeholder="<?= (int) $mailbox['port'] ?>">
                </div>
                <div class="field">
                    <label for="imap_secure">Security</label>
                    <select id="imap_secure" name="imap_secure">
                        <?php foreach (['ssl' => 'SSL/TLS (993)', 'tls' => 'STARTTLS (143)', 'none' => 'None (not recommended)'] as $value => $label): ?>
                            <option value="<?= h($value) ?>" <?= $mailbox['secure'] === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="grid-3">
                <div class="field">
                    <label for="imap_user">Mailbox username / address</label>
                    <input id="imap_user" name="imap_user" type="text" value="<?= h(setting('imap_user', '')) ?>" autocomplete="off" placeholder="procurement@company.com">
                </div>
                <div class="field">
                    <label for="imap_pass">Password / app password</label>
                    <input id="imap_pass" name="imap_pass" type="password" autocomplete="new-password"
                           placeholder="<?= $mailboxHasPass ? 'saved — leave blank to keep' : 'not set' ?>">
                    <?php if ($mailboxHasPass): ?>
                        <label class="row small mt-xs"><input type="checkbox" name="clear_imap_pass" value="1"> Clear saved password</label>
                    <?php endif; ?>
                </div>
                <div class="field">
                    <label for="imap_folder">Folder</label>
                    <input id="imap_folder" name="imap_folder" type="text" value="<?= h(setting('imap_folder', 'INBOX')) ?>" placeholder="INBOX">
                </div>
            </div>

            <div class="field">
                <label for="inbox_dir">Demo drop folder (optional)</label>
                <input id="inbox_dir" name="inbox_dir" type="text" class="mono" value="<?= h(setting('inbox_dir', '')) ?>" placeholder="<?= h(BGT_STORAGE . '/inbox') ?>">
                <span class="hint">Leave blank to use <span class="mono">storage/inbox</span>. In drop-folder mode, <span class="mono">.eml</span> files placed here are read when you press <strong>Check mailbox</strong>.</span>
            </div>

            <label class="row small">
                <input type="checkbox" name="imap_mark_seen" value="1" <?= $mailbox['mark_seen'] ? 'checked' : '' ?>>
                Mark messages as read after capture (IMAP only)
            </label>

            <div class="note note-info small">
                <strong>Gmail:</strong> turn on 2-Step Verification, then create a Google <em>App Password</em> and use that here — your normal Gmail password will not work over IMAP.<br>
                <strong>Outlook / Microsoft 365:</strong> your tenant admin may need to enable IMAP and app passwords; basic-auth availability depends on the organisation's policy.
                <strong>Nothing is sent to suppliers</strong> by checking the mailbox — it only reads replies.
            </div>

            <div class="row">
                <button class="btn btn-primary" type="submit">Save mailbox settings</button>
                <button class="btn" type="submit" name="do_test" value="1" formnovalidate>Save &amp; test connection</button>
                <a class="btn btn-sm" href="rfq-inbox.php">Open reply inbox</a>
            </div>
        </form>
    </div>

    <div class="card" id="analysis">
        <div class="card-head"><h2>Price analysis &amp; sign-off</h2></div>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_analysis">

            <div class="section-title">Scoring weights</div>
            <p class="muted small">Weights are relative and normalised automatically — only their ratio matters. Set a weight to 0 to ignore that criterion.</p>
            <div class="grid-3">
                <?php
                $weightFields = [
                    'price' => 'Price (lowest total)',
                    'delivery' => 'Delivery / lead time',
                    'response' => 'Response speed',
                    'payment' => 'Payment terms',
                    'financial' => 'Financial capacity (manual 1–5 rating)',
                ];
                foreach ($weightFields as $key => $label):
                ?>
                    <div class="field">
                        <label for="score_weight_<?= h($key) ?>"><?= h($label) ?></label>
                        <input id="score_weight_<?= h($key) ?>" name="score_weight_<?= h($key) ?>" type="text" inputmode="numeric"
                               value="<?= (int) $weights[$key] ?>" style="max-width:120px">
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="section-title">Sheet defaults</div>
            <div class="grid-2">
                <div class="field">
                    <label for="analysis_company_name">Company name on the analysis sheet</label>
                    <input id="analysis_company_name" name="analysis_company_name" type="text" value="<?= h(setting('analysis_company_name', '')) ?>">
                </div>
                <div class="field">
                    <label for="analysis_default_currency">Default currency</label>
                    <input id="analysis_default_currency" name="analysis_default_currency" type="text" maxlength="3" class="mono"
                           value="<?= h(setting('analysis_default_currency', 'NGN')) ?>" style="max-width:120px">
                    <span class="hint">Used when a supplier's quote does not state a currency.</span>
                </div>
            </div>
            <div class="field">
                <label for="analysis_footer_note">Footer note on the analysis sheet</label>
                <textarea id="analysis_footer_note" name="analysis_footer_note" rows="2"><?= h(setting('analysis_footer_note', '')) ?></textarea>
            </div>

            <div class="section-title">Sign-off defaults</div>
            <p class="muted small">These pre-fill the recommendation and approval forms. The typed signature must still match the signer's full name, and the approver must be a different person from the recommender.</p>
            <div class="grid-2">
                <div class="field">
                    <label for="recommender_name">Default recommending officer</label>
                    <input id="recommender_name" name="recommender_name" type="text" value="<?= h(setting('recommender_name', '')) ?>" placeholder="Full name">
                </div>
                <div class="field">
                    <label for="recommender_title">Recommender job title</label>
                    <input id="recommender_title" name="recommender_title" type="text" value="<?= h(setting('recommender_title', '')) ?>" placeholder="Procurement Officer">
                </div>
                <div class="field">
                    <label for="approver_name">Default approver</label>
                    <input id="approver_name" name="approver_name" type="text" value="<?= h(setting('approver_name', '')) ?>" placeholder="Full name">
                </div>
                <div class="field">
                    <label for="approver_title">Approver job title</label>
                    <input id="approver_title" name="approver_title" type="text" value="<?= h(setting('approver_title', '')) ?>" placeholder="Head of Procurement">
                </div>
            </div>

            <div class="row">
                <button class="btn btn-primary" type="submit">Save analysis settings</button>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="card-head"><h2>Document reading</h2></div>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_docs">

            <div class="field">
                <label for="pdftotext_bin">pdftotext path</label>
                <input id="pdftotext_bin" name="pdftotext_bin" type="text" value="<?= h(setting('pdftotext_bin', '')) ?>" placeholder="pdftotext">
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="tesseract_bin">Tesseract (OCR)</label>
                    <input id="tesseract_bin" name="tesseract_bin" type="text" value="<?= h(setting('tesseract_bin', '')) ?>" placeholder="<?= $ocr ? 'detected' : 'not installed' ?>">
                </div>
                <div class="field">
                    <label for="pdftoppm_bin">pdftoppm</label>
                    <input id="pdftoppm_bin" name="pdftoppm_bin" type="text" value="<?= h(setting('pdftoppm_bin', '')) ?>" placeholder="pdftoppm">
                </div>
            </div>

            <div class="field">
                <label for="ocr_max_pages">OCR pages per document</label>
                <input id="ocr_max_pages" name="ocr_max_pages" type="text" inputmode="numeric" value="<?= h(setting('ocr_max_pages', '3')) ?>" style="max-width:120px">
                <span class="hint">OCR only runs when the PDF has no readable text. It costs seconds per page.</span>
            </div>

            <div class="field">
                <label for="po_pattern">PO number pattern</label>
                <input id="po_pattern" name="po_pattern" type="text" class="mono" value="<?= h(setting('po_pattern', '')) ?>">
            </div>

            <div class="field">
                <label for="vendor_pattern">Vendor code pattern</label>
                <input id="vendor_pattern" name="vendor_pattern" type="text" class="mono" value="<?= h(setting('vendor_pattern', '')) ?>">
            </div>

            <div class="field">
                <label for="try_text">Paste a PO's text here to test the patterns</label>
                <textarea id="try_text" name="try_text" rows="5" placeholder="PO NO: PO-2026-0410&#10;VENDOR CODE: BGT-V0001"><?= h($tryText) ?></textarea>
            </div>

            <div class="row">
                <button class="btn btn-primary" type="submit">Save reading settings</button>
                <button class="btn" type="submit" name="do_try" value="1" formnovalidate>Save &amp; try on the text</button>
            </div>

            <?php if ($tryResult !== null): ?>
                <div class="note note-info">
                    <b>PO numbers found:</b> <?= h(implode(', ', $tryResult['po_nos']) ?: 'none') ?><br>
                    <b>Vendor codes found:</b> <?= h(implode(', ', $tryResult['codes']) ?: 'none') ?><br>
                    <b>Would use:</b> <?= h($tryResult['chosen'] ?: 'none') ?>
                    <?= $tryResult['vendor'] ? '→ ' . h($tryResult['vendor']) : '(not in vendor master)' ?>
                </div>
            <?php endif; ?>
        </form>
    </div>

    <div class="card">
        <div class="card-head"><h2>Account</h2></div>
        <p class="muted small"><?= h($user['name']) ?> · <?= h($user['email']) ?></p>

        <form method="post" class="stack mt">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_password">

            <div class="field">
                <label for="current_password">Current password</label>
                <input id="current_password" name="current_password" type="password" required autocomplete="current-password">
            </div>
            <div class="grid-2">
                <div class="field">
                    <label for="new_password">New password</label>
                    <input id="new_password" name="new_password" type="password" required minlength="8" autocomplete="new-password">
                </div>
                <div class="field">
                    <label for="new_password_2">Repeat new password</label>
                    <input id="new_password_2" name="new_password_2" type="password" required autocomplete="new-password">
                </div>
            </div>
            <button class="btn" type="submit">Change password</button>
        </form>
    </div>

    <div class="card">
        <div class="card-head"><h2>Demo data</h2></div>

        <p class="muted small">
            Vendors that already have purchase orders or delivery records are never deleted,
            because the delivery history is the point of the system. To clean up a demo, use one of these.
        </p>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <button class="btn" type="submit" name="action" value="clear_history"
                    data-confirm="Delete ALL batches and delivery history? Vendors stay, and can then be deleted.">
                Clear batches &amp; delivery history
            </button>
            <button class="btn btn-danger" type="submit" name="action" value="reset_demo"
                    data-confirm="Reset the whole demo? Restores the 38 seeded vendors, the 75-PO batch, and the demo password. Everything you added is lost.">
                Reset demo data
            </button>
            <span class="hint">Reset puts the password back to <span class="mono">BgtDemo!2026</span>.</span>
        </form>
    </div>

    <div class="card" id="system">
        <div class="card-head"><h2>Login page</h2></div>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_login_hint">

            <label class="row small">
                <input type="checkbox" name="demo_hint" value="1" <?= setting('demo_hint', '1') === '1' ? 'checked' : '' ?>>
                Show the demo credentials on the login page
            </label>
            <p class="muted small">Turn this off before anyone outside the demo uses the system.</p>

            <button class="btn" type="submit">Save</button>
        </form>

        <hr style="border:none;border-top:1px solid var(--line);margin:18px 0">

        <h3 class="small" style="margin-bottom:6px">Current system status</h3>
        <dl class="kv">
            <dt>Email</dt><dd><?= $driver === 'smtp' ? 'Live SMTP' : 'Demo (outbox)' ?></dd>
            <dt>Reply capture</dt><dd><?= h(mailbox_driver_labels()[$mailbox['driver']] ?? $mailbox['driver']) ?></dd>
            <dt>PDF text</dt><dd><?= setting('pdftotext_bin') !== '' ? 'pdftotext available' : 'PHP fallback only' ?></dd>
            <dt>OCR</dt><dd><?= $ocr ? 'Available' : 'Not installed' ?></dd>
            <dt>Database</dt><dd><?= h(db_description()) ?></dd>
        </dl>
    </div>

</div>

<script>
(() => {
    const provider = document.getElementById('mailbox_provider');
    const host = document.getElementById('imap_host');
    const port = document.getElementById('imap_port');
    const secure = document.getElementById('imap_secure');
    if (provider && host && port && secure) {
        provider.addEventListener('change', () => {
            const opt = provider.options[provider.selectedIndex];
            if (!opt || opt.value === 'custom') return;
            host.value = opt.dataset.host || '';
            port.value = opt.dataset.port || '';
            secure.value = opt.dataset.secure || 'ssl';
        });
    }
})();
</script>

<?php page_end(); ?>
