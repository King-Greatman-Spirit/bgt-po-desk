<?php
declare(strict_types=1);

/**
 * RFQ replies: mailbox settings, .eml parsing, attachment storage,
 * auto-matching to RFQ recipients, and the reply inbox helpers.
 *
 * Demo default: replies are captured from the local drop folder
 * (storage/inbox/*.eml) or added manually. Nothing touches a real mailbox
 * until the mailbox driver is switched to IMAP in Settings.
 */

/* ------------------------------------------------------------
 * Mailbox settings
 * ---------------------------------------------------------- */

function mailbox_providers(): array
{
    return [
        'gmail' => [
            'label'  => 'Gmail',
            'host'   => 'imap.gmail.com',
            'port'   => 993,
            'secure' => 'ssl',
            'note'   => 'Gmail needs 2-Step Verification and a Google App Password. Your normal Gmail password will not work over IMAP.',
        ],
        'outlook' => [
            'label'  => 'Outlook / Microsoft 365',
            'host'   => 'outlook.office365.com',
            'port'   => 993,
            'secure' => 'ssl',
            'note'   => 'Microsoft 365 may need your admin to enable IMAP and an app password (basic auth availability depends on your tenant).',
        ],
        'custom' => [
            'label'  => 'Custom IMAP server',
            'host'   => '',
            'port'   => 993,
            'secure' => 'ssl',
            'note'   => 'Enter the IMAP host, port and security used by your mail provider.',
        ],
    ];
}

function mailbox_driver_labels(): array
{
    return [
        'manual'     => 'Manual capture only',
        'dropfolder' => 'Demo drop folder (safe for testing)',
        'imap'       => 'IMAP mailbox',
    ];
}

function reply_source_label(string $source): string
{
    return [
        'dropfolder' => 'Demo inbox',
        'imap'       => 'IMAP mailbox',
        'manual'     => 'Manual entry',
        'upload'     => 'Uploaded .eml',
        'demo'       => 'Demo data',
    ][$source] ?? ucfirst($source);
}

function reply_store_dir(): string
{
    $env = getenv('BGT_ATTACHMENTS');
    if ($env !== false && $env !== '') {
        return rtrim($env, '/\\');
    }
    return BGT_STORAGE . '/quotes';
}

function inbox_dir(): string
{
    $env = getenv('BGT_INBOX');
    if ($env !== false && $env !== '') {
        return rtrim($env, '/\\');
    }
    $set = trim((string) setting('inbox_dir', ''));
    if ($set !== '') {
        return rtrim($set, '/\\');
    }
    return BGT_STORAGE . '/inbox';
}

function mailbox_config(): array
{
    $providers = mailbox_providers();
    $provider = (string) setting('mailbox_provider', 'gmail');
    if (!isset($providers[$provider])) {
        $provider = 'gmail';
    }
    $preset = $providers[$provider];

    $driver = (string) setting('mailbox_driver', 'dropfolder');
    if (!in_array($driver, ['manual', 'dropfolder', 'imap'], true)) {
        $driver = 'dropfolder';
    }

    $secure = (string) setting('imap_secure', '');
    if (!in_array($secure, ['ssl', 'tls', 'none'], true)) {
        $secure = (string) $preset['secure'];
    }

    $host = trim((string) setting('imap_host', ''));
    $port = (int) setting('imap_port', '');
    $folder = trim((string) setting('imap_folder', 'INBOX'));

    return [
        'driver'    => $driver,
        'provider'  => $provider,
        'host'      => $host !== '' ? $host : (string) $preset['host'],
        'port'      => $port > 0 ? $port : (int) $preset['port'],
        'secure'    => $secure,
        'user'      => trim((string) setting('imap_user', '')),
        'pass'      => (string) setting('imap_pass', ''),
        'folder'    => $folder !== '' ? $folder : 'INBOX',
        'mark_seen' => setting('imap_mark_seen', '1') === '1',
        'inbox_dir' => inbox_dir(),
    ];
}

/* ------------------------------------------------------------
 * Audit log
 * ---------------------------------------------------------- */

function log_rfq_activity(?int $rfqId, string $action, string $detail = '', ?int $userId = null): void
{
    try {
        getDB()->prepare(
            'INSERT INTO rfq_activity_log (rfq_id, user_id, action, detail) VALUES (?, ?, ?, ?)'
        )->execute([$rfqId, $userId, $action, mb_substr($detail, 0, 4000)]);
    } catch (Throwable $e) {
        /* Logging must never break the workflow. */
    }
}

function rfq_activity(int $rfqId, int $limit = 30): array
{
    $stmt = getDB()->prepare(
        'SELECT l.*, u.name AS user_name
           FROM rfq_activity_log l
      LEFT JOIN users u ON u.id = l.user_id
          WHERE l.rfq_id = ?
       ORDER BY l.id DESC'
    );
    $stmt->execute([$rfqId]);
    return array_slice($stmt->fetchAll(), 0, max(1, $limit));
}

/* ------------------------------------------------------------
 * Small parsing helpers
 * ---------------------------------------------------------- */

function reply_decode_header(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (function_exists('iconv_mime_decode')) {
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if (is_string($decoded) && $decoded !== '') {
            return $decoded;
        }
    }
    $decoded = @mb_decode_mimeheader($value);
    return is_string($decoded) ? $decoded : $value;
}

function reply_to_utf8(string $text, string $charset): string
{
    $charset = strtoupper(trim($charset, " \t\"'"));
    if ($charset === '' || in_array($charset, ['UTF-8', 'UTF8', 'US-ASCII', 'ASCII'], true)) {
        return $text;
    }
    if (function_exists('mb_convert_encoding')) {
        $converted = @mb_convert_encoding($text, 'UTF-8', $charset);
        if (is_string($converted)) {
            return $converted;
        }
    }
    if (function_exists('iconv')) {
        $converted = @iconv($charset, 'UTF-8//IGNORE', $text);
        if (is_string($converted)) {
            return $converted;
        }
    }
    return $text;
}

function reply_split_entity(string $raw): array
{
    foreach ([["\r\n\r\n", 4], ["\n\n", 2], ["\r\r", 2]] as [$sep, $len]) {
        $at = strpos($raw, $sep);
        if ($at !== false) {
            return [substr($raw, 0, $at), substr($raw, $at + $len)];
        }
    }
    return [$raw, ''];
}

function reply_parse_headers(string $head): array
{
    $head = preg_replace('/\r\n[ \t]+|\n[ \t]+|\r[ \t]+/', ' ', $head) ?? $head;
    $headers = [];
    foreach (preg_split('/\r\n|\r|\n/', $head) ?: [] as $line) {
        $at = strpos($line, ':');
        if ($at === false) {
            continue;
        }
        $name = strtolower(trim(substr($line, 0, $at)));
        $value = trim(substr($line, $at + 1));
        if ($name !== '') {
            $headers[$name][] = $value;
        }
    }
    return $headers;
}

function reply_parse_header_value(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return ['value' => '', 'params' => []];
    }
    $parts = preg_split('/;(?=(?:[^"]*"[^"]*")*[^"]*$)/', $raw) ?: [$raw];
    $value = strtolower(trim((string) array_shift($parts)));
    $params = [];
    foreach ($parts as $part) {
        $eq = strpos($part, '=');
        if ($eq === false) {
            continue;
        }
        $key = strtolower(trim(substr($part, 0, $eq)));
        $val = trim(substr($part, $eq + 1));
        if (strlen($val) >= 2 && $val[0] === '"' && substr($val, -1) === '"') {
            $val = stripslashes(substr($val, 1, -1));
        }
        if (str_ends_with($key, '*')) {
            $key = substr($key, 0, -1);
            if (preg_match("/^[^']*'[^']*'(.*)$/s", $val, $m)) {
                $val = rawurldecode($m[1]);
            }
        }
        if ($key !== '') {
            $params[$key] = $val;
        }
    }
    return ['value' => $value, 'params' => $params];
}

function reply_clean_filename(string $name): string
{
    $name = str_replace('\\', '/', $name);
    $name = basename($name);
    $name = preg_replace('/[\x00-\x1F\x7F"<>:|?*]+/', '_', $name) ?? $name;
    $name = trim($name, " .\t");
    if ($name === '' || $name === '.' || $name === '..') {
        $name = 'attachment.bin';
    }
    if (strlen($name) > 140) {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $base = pathinfo($name, PATHINFO_FILENAME);
        $name = substr($base, 0, 120) . ($ext !== '' ? '.' . substr($ext, 0, 12) : '');
    }
    return $name;
}

function reply_html_to_text(string $html): string
{
    $html = preg_replace('/<(script|style|head)\b[^>]*>.*?<\/\1>/is', '', $html) ?? $html;
    $html = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
    $html = preg_replace('/<\/(p|div|li|tr|h[1-6])>/i', "\n", $html) ?? $html;
    $html = preg_replace('/<li\b[^>]*>/i', '- ', $html) ?? $html;
    $html = preg_replace('/<td\b[^>]*>/i', ' | ', $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\u{00A0}", ' ', $text);
    $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
    $text = preg_replace('/\n[ \t]+/', "\n", $text) ?? $text;
    $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
    return trim($text);
}

function reply_parse_address(string $raw): array
{
    $raw = trim($raw);
    $name = '';
    $email = '';
    if (preg_match('/<([^>]+)>/', $raw, $m)) {
        $email = trim($m[1]);
        $name = trim(substr($raw, 0, (int) strpos($raw, '<')));
    } else {
        $email = $raw;
    }
    if (preg_match('/([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i', $email, $m)) {
        $email = strtolower($m[1]);
    } else {
        $email = '';
    }
    $name = trim($name, " \t\"'");
    $name = reply_decode_header($name);
    return [$name, $email];
}

function reply_message_id(string $headerValue, string $seed): string
{
    $id = trim(trim($headerValue), '<> ');
    if ($id === '') {
        $id = 'sha1-' . sha1($seed) . '@bgt.local';
    }
    if (strlen($id) > 180) {
        $id = 'sha1-' . sha1($id) . '@bgt.local';
    }
    return $id;
}

/* ------------------------------------------------------------
 * .eml parser (multipart, base64, quoted-printable, attachments)
 * ---------------------------------------------------------- */

function reply_parse_eml(string $raw): array
{
    $out = [
        '_plain'      => [],
        '_html'       => [],
        'attachments' => [],
    ];

    $topHeaders = [];
    [$head, $body] = reply_split_entity($raw);
    $topHeaders = reply_parse_headers($head);

    reply_parse_entity($raw, $out, 0);

    $plain = array_values(array_filter(array_map('trim', $out['_plain']), static fn($t) => $t !== ''));
    $html = array_values(array_filter(array_map('trim', $out['_html']), static fn($t) => $t !== ''));

    $bodyText = '';
    if ($plain) {
        $bodyText = implode("\n\n", $plain);
    } elseif ($html) {
        $bodyText = implode("\n\n", array_map('reply_html_to_text', $html));
    }
    $bodyText = mb_substr(trim(str_replace(["\r\n", "\r"], "\n", $bodyText)), 0, 200000);

    $subject = reply_decode_header($topHeaders['subject'][0] ?? '');
    if (trim($subject) === '') {
        $subject = '(no subject)';
    }
    [$fromName, $fromEmail] = reply_parse_address(reply_decode_header($topHeaders['from'][0] ?? ''));

    $dateHeader = reply_decode_header($topHeaders['date'][0] ?? '');
    $ts = $dateHeader !== '' ? strtotime($dateHeader) : false;
    $receivedAt = date('Y-m-d H:i:s', $ts !== false ? $ts : time());

    $messageId = reply_message_id(reply_decode_header($topHeaders['message-id'][0] ?? ''), $raw);
    $inReplyToRaw = reply_decode_header($topHeaders['in-reply-to'][0] ?? '');
    $inReplyTo = '';
    if ($inReplyToRaw !== '' && preg_match('/<([^>]+)>/', $inReplyToRaw, $m)) {
        $inReplyTo = trim($m[1]);
    } elseif ($inReplyToRaw !== '') {
        $inReplyTo = mb_substr(trim($inReplyToRaw), 0, 255);
    }

    return [
        'message_id'  => $messageId,
        'in_reply_to' => $inReplyTo,
        'from_email'  => $fromEmail,
        'from_name'   => $fromName,
        'subject'     => mb_substr($subject, 0, 255),
        'body_text'   => $bodyText,
        'received_at' => $receivedAt,
        'attachments' => $out['attachments'],
    ];
}

function reply_parse_entity(string $raw, array &$out, int $depth = 0): void
{
    if ($depth > 10) {
        return;
    }
    [$head, $body] = reply_split_entity($raw);
    $headers = reply_parse_headers($head);

    $typeInfo = reply_parse_header_value($headers['content-type'][0] ?? 'text/plain; charset=utf-8');
    $type = $typeInfo['value'] ?: 'text/plain';
    $params = $typeInfo['params'];

    if (str_starts_with($type, 'multipart/') && !empty($params['boundary'])) {
        $boundary = $params['boundary'];
        $chunks = explode('--' . $boundary, $body);
        foreach ($chunks as $i => $chunk) {
            if ($i === 0) {
                continue; /* preamble */
            }
            if (str_starts_with($chunk, '--')) {
                break; /* closing boundary and epilogue */
            }
            $chunk = preg_replace('/^\r?\n/', '', $chunk, 1) ?? $chunk;
            $chunk = preg_replace('/\r?\n$/', '', $chunk, 1) ?? $chunk;
            if (trim($chunk) !== '') {
                reply_parse_entity($chunk, $out, $depth + 1);
            }
        }
        return;
    }

    $encoding = strtolower(trim($headers['content-transfer-encoding'][0] ?? ''));
    if ($encoding === 'base64') {
        $clean = preg_replace('/[^A-Za-z0-9+\/=]/', '', $body) ?? $body;
        $decoded = base64_decode($clean, false);
        if ($decoded !== false) {
            $body = $decoded;
        }
    } elseif ($encoding === 'quoted-printable') {
        $body = quoted_printable_decode($body);
    }

    $dispInfo = reply_parse_header_value($headers['content-disposition'][0] ?? '');
    $filename = $dispInfo['params']['filename'] ?? ($params['name'] ?? '');
    $isAttachment = str_starts_with($dispInfo['value'], 'attachment') || $filename !== '';

    if ($isAttachment) {
        $out['attachments'][] = [
            'name' => reply_clean_filename($filename !== '' ? $filename : 'attachment.bin'),
            'mime' => $type,
            'data' => $body,
        ];
        return;
    }

    $charset = $params['charset'] ?? 'UTF-8';
    if ($type === 'text/html') {
        $out['_html'][] = reply_to_utf8($body, $charset);
        return;
    }
    if ($type === '' || str_starts_with($type, 'text/')) {
        $out['_plain'][] = reply_to_utf8($body, $charset);
        return;
    }

    /* Inline images and other unnamed binary parts become attachments. */
    if ($body !== '') {
        $out['attachments'][] = [
            'name' => reply_clean_filename('part-' . (count($out['attachments']) + 1) . '.bin'),
            'mime' => $type,
            'data' => $body,
        ];
    }
}

/* ------------------------------------------------------------
 * Attachment storage and text extraction
 * ---------------------------------------------------------- */

function reply_attachment_path(string $storedPath): string
{
    return reply_store_dir() . '/' . ltrim(str_replace('\\', '/', $storedPath), '/');
}

function reply_attachment_extract(string $path, string $fileName, string $mime = ''): array
{
    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    $text = '';
    $source = 'none';

    try {
        if ($ext === 'pdf' || $mime === 'application/pdf') {
            $read = pdf_extract($path);
            $text = (string) ($read['text'] ?? '');
            $source = match ($read['source'] ?? 'none') {
                'text' => 'pdf-text',
                'ocr'  => 'pdf-ocr',
                default => 'none',
            };
        } elseif ($ext === 'xlsx' || $mime === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') {
            $lines = [];
            foreach (xlsx_read_rows($path) as $sheet) {
                foreach ($sheet['rows'] as $row) {
                    $cells = array_map(static fn($c) => trim((string) $c), $row);
                    while ($cells && end($cells) === '') {
                        array_pop($cells);
                    }
                    if ($cells) {
                        $lines[] = implode(' | ', $cells);
                    }
                }
            }
            $text = implode("\n", $lines);
            $source = $text !== '' ? 'xlsx' : 'none';
        } elseif (in_array($ext, ['csv', 'tsv'], true)) {
            $delimiter = $ext === 'tsv' ? "\t" : ',';
            $lines = [];
            $fh = @fopen($path, 'r');
            if ($fh !== false) {
                while (($row = fgetcsv($fh, 0, $delimiter)) !== false) {
                    $cells = array_map(static fn($c) => trim((string) $c), $row);
                    if (array_filter($cells, static fn($c) => $c !== '')) {
                        $lines[] = implode(' | ', $cells);
                    }
                }
                fclose($fh);
            }
            $text = implode("\n", $lines);
            $source = $text !== '' ? 'csv' : 'none';
        } elseif ($ext === 'docx') {
            try {
                $zip = new PharData($path);
                if (isset($zip['word/document.xml'])) {
                    $xml = (string) $zip['word/document.xml']->getContent();
                    $xml = preg_replace('/<w:tab\b[^>]*\/>/i', ' | ', $xml) ?? $xml;
                    $xml = preg_replace('/<\/w:p>/i', "\n", $xml) ?? $xml;
                    $xml = preg_replace('/<w:br\b[^>]*\/>/i', "\n", $xml) ?? $xml;
                    $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
                    $text = trim($text);
                    $source = $text !== '' ? 'docx' : 'none';
                }
            } catch (Throwable $e) {
                $text = '';
                $source = 'none';
            }
        } elseif (in_array($ext, ['txt', 'text', 'md', 'log', 'html', 'htm'], true) || str_starts_with($mime, 'text/')) {
            $raw = @file_get_contents($path);
            if ($raw !== false) {
                if ($ext === 'html' || $ext === 'htm' || $mime === 'text/html') {
                    $text = reply_html_to_text($raw);
                } else {
                    $text = $raw;
                }
                $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
                $source = $text !== '' ? 'text' : 'none';
            }
        }
    } catch (Throwable $e) {
        $text = '';
        $source = 'none';
    }

    return ['text' => mb_substr($text, 0, 200000), 'source' => $source];
}

function reply_store_attachment(int $replyId, ?int $rfqId, array $attachment): int
{
    $pdo = getDB();
    $name = reply_clean_filename((string) ($attachment['name'] ?? 'attachment.bin'));
    $data = (string) ($attachment['data'] ?? '');
    $mime = (string) ($attachment['mime'] ?? 'application/octet-stream');

    $base = reply_store_dir();
    $sub = $rfqId ? ('rfq-' . $rfqId) : 'unmatched';
    $dir = $base . '/' . $sub;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?? 'attachment.bin';
    $safe = trim($safe, '-.');
    if ($safe === '') {
        $safe = 'attachment.bin';
    }
    $stored = $sub . '/' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '-' . $safe;
    $full = $base . '/' . $stored;
    @file_put_contents($full, $data);

    $extracted = is_file($full)
        ? reply_attachment_extract($full, $name, $mime)
        : ['text' => '', 'source' => 'none'];

    $pdo->prepare(
        'INSERT INTO rfq_attachments (reply_id, rfq_id, file_name, stored_path, mime, size, sha256, extracted_text, text_source)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $replyId,
        $rfqId,
        $name,
        $stored,
        $mime,
        strlen($data),
        hash('sha256', $data),
        $extracted['text'],
        $extracted['source'],
    ]);

    return (int) $pdo->lastInsertId();
}

function reply_attachments(int $replyId): array
{
    $stmt = getDB()->prepare('SELECT * FROM rfq_attachments WHERE reply_id = ? ORDER BY id');
    $stmt->execute([$replyId]);
    return $stmt->fetchAll();
}

function reply_attachment_url(array $attachment): string
{
    return 'reply-file.php?id=' . (int) $attachment['id'];
}

/* ------------------------------------------------------------
 * Reply matching and capture
 * ---------------------------------------------------------- */

function reply_sender_matches(array $recipient, string $email): bool
{
    $email = strtolower(trim($email));
    if ($email === '') {
        return false;
    }
    foreach (['rv_email', 'sent_to', 'vendor_email'] as $key) {
        $candidate = strtolower(trim((string) ($recipient[$key] ?? '')));
        if ($candidate !== '' && $candidate === $email) {
            return true;
        }
    }
    return false;
}

function reply_match_score(string $title, string $subject, string $body): float
{
    $titleNorm = strtolower(trim($title));
    if ($titleNorm === '') {
        return 0.0;
    }
    $haySubject = strtolower($subject);
    $hayBody = strtolower($body);
    if ($haySubject !== '' && str_contains($haySubject, $titleNorm)) {
        return 1.0;
    }

    $stop = ['the', 'and', 'for', 'with', 'from', 'quote', 'quotation', 'request', 'rfq', 'supply', 'supplies'];
    $tokens = array_values(array_unique(array_filter(
        preg_split('/[^a-z0-9]+/', $titleNorm) ?: [],
        static fn(string $t): bool => strlen($t) >= 3 && !in_array($t, $stop, true)
    )));
    if (!$tokens) {
        return 0.0;
    }
    $score = 0.0;
    foreach ($tokens as $token) {
        if (str_contains($haySubject, $token)) {
            $score += 1.0;
        } elseif (str_contains($hayBody, $token)) {
            $score += 0.35;
        }
    }
    return min(1.0, $score / count($tokens));
}

function reply_match_candidates(): array
{
    return getDB()->query(
        'SELECT rv.id AS rv_id, rv.rfq_id, rv.vendor_id, rv.status, rv.email AS rv_email,
                rv.sent_to, rv.sent_at, rv.sent_message_id,
                r.title AS rfq_title, v.name AS vendor_name, v.code AS vendor_code, v.email AS vendor_email
           FROM rfq_vendors rv
           JOIN rfqs r ON r.id = rv.rfq_id
           JOIN vendors v ON v.id = rv.vendor_id
          ORDER BY rv.id'
    )->fetchAll();
}

/**
 * Find the RFQ recipient an incoming message belongs to.
 * Returns ['rfq_id','vendor_id','rfq_vendor_id','how','note'].
 * Never guesses between two equally likely RFQs.
 */
function reply_match(array $message): array
{
    $none = static fn(string $note): array => [
        'rfq_id' => null, 'vendor_id' => null, 'rfq_vendor_id' => null,
        'how' => null, 'note' => $note,
    ];

    $fromEmail = strtolower(trim((string) ($message['from_email'] ?? '')));
    $subject = (string) ($message['subject'] ?? '');
    $body = (string) ($message['body_text'] ?? '');
    $inReplyTo = trim((string) ($message['in_reply_to'] ?? ''));

    $candidates = reply_match_candidates();
    if (!$candidates) {
        return $none('No RFQ recipients exist yet.');
    }

    $found = static fn(array $r, string $how, string $note = ''): array => [
        'rfq_id' => (int) $r['rfq_id'],
        'vendor_id' => (int) $r['vendor_id'],
        'rfq_vendor_id' => (int) $r['rv_id'],
        'how' => $how,
        'note' => $note,
    ];

    /* 1. Thread header matches the outbound email we stored. */
    $normId = static fn(string $id): string => trim(trim($id), '<>');
    if ($inReplyTo !== '') {
        $wanted = $normId($inReplyTo);
        foreach ($candidates as $r) {
            $stored = $normId((string) ($r['sent_message_id'] ?? ''));
            if ($stored !== '' && $stored === $wanted) {
                return $found($r, 'in-reply-to', 'Matched by email thread header');
            }
        }
    }

    /* 2. Explicit "RFQ #12" reference in the subject or body. */
    $rfqRef = 0;
    foreach ([$subject, $body] as $hay) {
        if ($rfqRef === 0 && preg_match('/\bRFQ\s*(?:#|NO\.?|NUMBER)?\s*[:#\-]?\s*(\d{1,7})\b/i', $hay, $m)) {
            $rfqRef = (int) $m[1];
        }
    }

    if ($rfqRef > 0) {
        $inRfq = array_values(array_filter($candidates, static fn(array $r): bool => (int) $r['rfq_id'] === $rfqRef));
        if (!$inRfq) {
            return $none("Message references RFQ #{$rfqRef}, but that RFQ does not exist.");
        }
        $senderInRfq = array_values(array_filter($inRfq, static fn(array $r): bool => reply_sender_matches($r, $fromEmail)));
        if (count($senderInRfq) === 1) {
            return $found($senderInRfq[0], 'rfq-ref+sender', "RFQ #{$rfqRef} reference and sender match");
        }
        if (count($senderInRfq) > 1) {
            $sentOnes = array_values(array_filter($senderInRfq, static fn(array $r): bool => $r['status'] === 'sent'));
            if (count($sentOnes) === 1) {
                return $found($sentOnes[0], 'rfq-ref+sender', "RFQ #{$rfqRef} reference and sender match");
            }
            return $none("RFQ #{$rfqRef} references a sender shared by more than one vendor.");
        }
        return $none("RFQ #{$rfqRef} was referenced, but sender {$fromEmail} is not an invited vendor on it.");
    }

    if ($fromEmail === '') {
        return $none('The message has no sender email address.');
    }

    /* 3. Sender email alone. */
    $senderMatches = array_values(array_filter($candidates, static fn(array $r): bool => reply_sender_matches($r, $fromEmail)));
    if (!$senderMatches) {
        return $none("Sender {$fromEmail} is not on any RFQ.");
    }

    $matchable = array_values(array_filter($senderMatches, static fn(array $r): bool => $r['status'] === 'sent' || !empty($r['sent_at'])));
    if (!$matchable) {
        $rfqList = implode(', ', array_unique(array_map(static fn(array $r): string => '#' . $r['rfq_id'], $senderMatches)));
        return $none("Sender {$fromEmail} is invited on RFQ {$rfqList}, but it has not been sent yet.");
    }
    if (count($matchable) === 1) {
        return $found($matchable[0], 'sender', "Sender email matched {$matchable[0]['vendor_name']} on RFQ #{$matchable[0]['rfq_id']}");
    }

    /* 4. Sender appears on several RFQs: use the subject/body against RFQ titles. */
    $scored = [];
    foreach ($matchable as $r) {
        $scored[] = ['row' => $r, 'score' => reply_match_score((string) $r['rfq_title'], $subject, $body)];
    }
    usort($scored, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    $best = $scored[0]['score'];
    if ($best > 0) {
        $top = array_values(array_filter($scored, static fn(array $s): bool => abs($s['score'] - $best) < 0.001));
        if (count($top) === 1) {
            return $found($top[0]['row'], 'sender+subject', "Sender and subject matched RFQ #{$top[0]['row']['rfq_id']}");
        }
    }

    $rfqList = implode(', ', array_unique(array_map(static fn(array $r): string => '#' . $r['rfq_id'], $matchable)));
    return $none("Sender {$fromEmail} appears on several RFQs ({$rfqList}); assign this reply manually.");
}

function reply_find_by_message_id(string $messageId): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM rfq_replies WHERE message_id = ? LIMIT 1');
    $stmt->execute([mb_substr($messageId, 0, 191)]);
    return $stmt->fetch() ?: null;
}

/**
 * Store one parsed message, its attachments, and (when matched) the quote.
 * Duplicate Message-IDs are skipped so repeated scans are safe.
 */
function reply_ingest_message(array $message, string $source = 'manual', ?int $explicitRecipientId = null, ?int $userId = null, bool $parse = true): array
{
    $pdo = getDB();
    $messageId = reply_message_id((string) ($message['message_id'] ?? ''), json_encode($message) ?: 'message');
    $existing = reply_find_by_message_id($messageId);
    if ($existing) {
        return [
            'ok' => true,
            'duplicate' => true,
            'reply_id' => (int) $existing['id'],
            'matched' => !empty($existing['rfq_id']),
            'rfq_id' => $existing['rfq_id'] ? (int) $existing['rfq_id'] : null,
            'vendor_id' => $existing['vendor_id'] ? (int) $existing['vendor_id'] : null,
            'message' => 'Already captured.',
        ];
    }

    $match = [
        'rfq_id' => null, 'vendor_id' => null, 'rfq_vendor_id' => null,
        'how' => null, 'note' => '',
    ];
    if ($explicitRecipientId) {
        $stmt = $pdo->prepare(
            'SELECT rv.id AS rv_id, rv.rfq_id, rv.vendor_id, rv.status, rv.email AS rv_email,
                    rv.sent_to, rv.sent_at, rv.sent_message_id,
                    r.title AS rfq_title, v.name AS vendor_name, v.email AS vendor_email
               FROM rfq_vendors rv
               JOIN rfqs r ON r.id = rv.rfq_id
               JOIN vendors v ON v.id = rv.vendor_id
              WHERE rv.id = ?'
        );
        $stmt->execute([$explicitRecipientId]);
        $row = $stmt->fetch();
        if (!$row) {
            return ['ok' => false, 'detail' => 'The selected RFQ vendor was not found.'];
        }
        $match = [
            'rfq_id' => (int) $row['rfq_id'],
            'vendor_id' => (int) $row['vendor_id'],
            'rfq_vendor_id' => (int) $row['rv_id'],
            'how' => 'manual',
            'note' => 'Assigned while capturing',
        ];
    } else {
        $match = reply_match($message);
    }

    $subject = trim((string) ($message['subject'] ?? ''));
    $fromEmail = strtolower(trim((string) ($message['from_email'] ?? '')));
    $fromName = trim((string) ($message['from_name'] ?? ''));
    if ($fromEmail === '' && $match['rfq_vendor_id']) {
        $fromEmail = '';
    }
    $receivedAt = (string) ($message['received_at'] ?? '');
    if ($receivedAt === '' || strtotime($receivedAt) === false) {
        $receivedAt = date('Y-m-d H:i:s');
    }

    $pdo->prepare(
        'INSERT INTO rfq_replies
            (rfq_id, vendor_id, rfq_vendor_id, message_id, in_reply_to, from_email, from_name,
             subject, body_text, received_at, source, matched_by, match_note, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $match['rfq_id'],
        $match['vendor_id'],
        $match['rfq_vendor_id'],
        $messageId,
        mb_substr(trim((string) ($message['in_reply_to'] ?? '')), 0, 255),
        mb_substr($fromEmail, 0, 255),
        mb_substr($fromName, 0, 255),
        mb_substr($subject !== '' ? $subject : '(no subject)', 0, 255),
        (string) ($message['body_text'] ?? ''),
        $receivedAt,
        mb_substr($source, 0, 100),
        $match['how'] ? mb_substr((string) $match['how'], 0, 100) : null,
        $match['note'] ?? null,
        $userId,
    ]);
    $replyId = (int) $pdo->lastInsertId();

    foreach ((array) ($message['attachments'] ?? []) as $attachment) {
        if (!is_array($attachment)) {
            continue;
        }
        if (($attachment['data'] ?? '') === '' && ($attachment['name'] ?? '') === '') {
            continue;
        }
        reply_store_attachment($replyId, $match['rfq_id'], $attachment);
    }

    $quoteId = null;
    $parseError = '';
    if ($match['rfq_id'] && $parse && function_exists('quote_ingest_reply')) {
        try {
            $ingested = quote_ingest_reply($replyId, $userId);
            $quoteId = $ingested['quote_id'] ?? null;
        } catch (Throwable $e) {
            $parseError = $e->getMessage();
        }
    }

    if ($match['rfq_id']) {
        $subjectForLog = $subject !== '' ? $subject : '(no subject)';
        log_rfq_activity(
            $match['rfq_id'],
            'reply_captured',
            'Reply from ' . ($fromEmail ?: 'unknown sender') . ': ' . $subjectForLog
                . ($quoteId ? ' · quote #' . $quoteId . ' drafted' : ''),
            $userId
        );
    }

    return [
        'ok' => true,
        'duplicate' => false,
        'reply_id' => $replyId,
        'matched' => $match['rfq_id'] !== null,
        'rfq_id' => $match['rfq_id'],
        'vendor_id' => $match['vendor_id'],
        'rfq_vendor_id' => $match['rfq_vendor_id'],
        'quote_id' => $quoteId,
        'match_note' => $match['note'] ?? '',
        'parse_error' => $parseError,
        'message' => $match['rfq_id'] ? 'Reply captured and matched.' : 'Reply captured, waiting for assignment.',
    ];
}

function reply_assign(int $replyId, int $rfqVendorId, ?int $userId = null): array
{
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT * FROM rfq_replies WHERE id = ?');
    $stmt->execute([$replyId]);
    $reply = $stmt->fetch();
    if (!$reply) {
        return ['ok' => false, 'detail' => 'Reply not found.'];
    }

    $stmt = $pdo->prepare(
        'SELECT rv.id AS rv_id, rv.rfq_id, rv.vendor_id, v.name AS vendor_name, r.title AS rfq_title
           FROM rfq_vendors rv
           JOIN vendors v ON v.id = rv.vendor_id
           JOIN rfqs r ON r.id = rv.rfq_id
          WHERE rv.id = ?'
    );
    $stmt->execute([$rfqVendorId]);
    $recipient = $stmt->fetch();
    if (!$recipient) {
        return ['ok' => false, 'detail' => 'Select a valid RFQ vendor.'];
    }

    $pdo->prepare('UPDATE rfq_quotes SET reply_id = NULL WHERE reply_id = ? AND NOT (rfq_id = ? AND vendor_id = ?)')
        ->execute([$replyId, (int) $recipient['rfq_id'], (int) $recipient['vendor_id']]);

    $pdo->prepare(
        'UPDATE rfq_replies
            SET rfq_id = ?, vendor_id = ?, rfq_vendor_id = ?, matched_by = ?, match_note = ?
          WHERE id = ?'
    )->execute([
        (int) $recipient['rfq_id'],
        (int) $recipient['vendor_id'],
        (int) $recipient['rv_id'],
        'manual',
        'Assigned manually',
        $replyId,
    ]);

    $result = ['ok' => true, 'quote_id' => null, 'error' => ''];
    try {
        $ingested = quote_ingest_reply($replyId, $userId);
        $result['quote_id'] = $ingested['quote_id'] ?? null;
    } catch (Throwable $e) {
        $result['error'] = $e->getMessage();
    }

    log_rfq_activity(
        (int) $recipient['rfq_id'],
        'reply_assigned',
        'Assigned reply "' . $reply['subject'] . '" to ' . $recipient['vendor_name'],
        $userId
    );

    return $result + [
        'rfq_id' => (int) $recipient['rfq_id'],
        'vendor_id' => (int) $recipient['vendor_id'],
        'detail' => 'Reply assigned to ' . $recipient['vendor_name'] . '.',
    ];
}

function delete_reply(int $replyId, ?int $userId = null): bool
{
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT * FROM rfq_replies WHERE id = ?');
    $stmt->execute([$replyId]);
    $reply = $stmt->fetch();
    if (!$reply) {
        return false;
    }

    $base = realpath(reply_store_dir()) ?: reply_store_dir();
    foreach (reply_attachments($replyId) as $attachment) {
        $full = reply_attachment_path((string) $attachment['stored_path']);
        $real = realpath($full);
        if ($real && str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $base) . '/')) {
            @unlink($real);
        }
    }

    $pdo->prepare('DELETE FROM rfq_replies WHERE id = ?')->execute([$replyId]);
    if (!empty($reply['rfq_id'])) {
        log_rfq_activity((int) $reply['rfq_id'], 'reply_deleted', 'Deleted reply: ' . $reply['subject'], $userId);
    }
    return true;
}

function reply_find(int $id): ?array
{
    $stmt = getDB()->prepare(
        'SELECT rp.*, r.title AS rfq_title, r.due_date, r.category AS rfq_category,
                v.name AS vendor_name, v.code AS vendor_code, v.email AS vendor_email,
                rv.email AS recipient_email, rv.status AS delivery_status, rv.sent_at AS delivery_sent_at
           FROM rfq_replies rp
      LEFT JOIN rfqs r ON r.id = rp.rfq_id
      LEFT JOIN vendors v ON v.id = rp.vendor_id
      LEFT JOIN rfq_vendors rv ON rv.id = rp.rfq_vendor_id
          WHERE rp.id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Latest reply per vendor for one RFQ, keyed by vendor_id. */
function rfq_latest_replies(int $rfqId): array
{
    $stmt = getDB()->prepare(
        'SELECT rp.*, (SELECT COUNT(*) FROM rfq_attachments a WHERE a.reply_id = rp.id) AS attachment_count
           FROM rfq_replies rp
          WHERE rp.rfq_id = ?
       ORDER BY rp.received_at DESC, rp.id DESC'
    );
    $stmt->execute([$rfqId]);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $vendorId = (int) $row['vendor_id'];
        if ($vendorId > 0 && !isset($map[$vendorId])) {
            $map[$vendorId] = $row;
        }
    }
    return $map;
}

function rfq_replies_all(int $rfqId): array
{
    $stmt = getDB()->prepare(
        'SELECT rp.*, v.name AS vendor_name, v.code AS vendor_code,
                (SELECT COUNT(*) FROM rfq_attachments a WHERE a.reply_id = rp.id) AS attachment_count
           FROM rfq_replies rp
      LEFT JOIN vendors v ON v.id = rp.vendor_id
          WHERE rp.rfq_id = ?
       ORDER BY rp.received_at DESC, rp.id DESC'
    );
    $stmt->execute([$rfqId]);
    return $stmt->fetchAll();
}

function rfq_latest_quotes(int $rfqId): array
{
    $stmt = getDB()->prepare(
        'SELECT q.*, v.name AS vendor_name, v.code AS vendor_code
           FROM rfq_quotes q
           JOIN rfq_vendors rv ON rv.rfq_id = q.rfq_id AND rv.vendor_id = q.vendor_id
           JOIN vendors v ON v.id = q.vendor_id
          WHERE q.rfq_id = ?
       ORDER BY v.name'
    );
    $stmt->execute([$rfqId]);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int) $row['vendor_id']] = $row;
    }
    return $map;
}

/**
 * Response and quote counts for one RFQ, across invited vendors.
 */
function rfq_reply_stats(int $rfqId): array
{
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT vendor_id, status FROM rfq_vendors WHERE rfq_id = ?');
    $stmt->execute([$rfqId]);
    $recipients = $stmt->fetchAll();

    $statusCounts = ['total' => 0, 'sent' => 0, 'failed' => 0, 'pending' => 0];
    $recipientIds = [];
    $sentIds = [];
    foreach ($recipients as $r) {
        $statusCounts['total']++;
        $status = (string) $r['status'];
        if (isset($statusCounts[$status])) {
            $statusCounts[$status]++;
        }
        $vid = (int) $r['vendor_id'];
        $recipientIds[$vid] = true;
        if ($status === 'sent') {
            $sentIds[$vid] = true;
        }
    }

    $replied = [];
    $stmt = $pdo->prepare('SELECT DISTINCT vendor_id FROM rfq_replies WHERE rfq_id = ? AND vendor_id IS NOT NULL');
    $stmt->execute([$rfqId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $vid) {
        if (isset($recipientIds[(int) $vid])) {
            $replied[(int) $vid] = true;
        }
    }

    $quoted = [];
    $confirmed = [];
    $stmt = $pdo->prepare('SELECT vendor_id, status FROM rfq_quotes WHERE rfq_id = ?');
    $stmt->execute([$rfqId]);
    foreach ($stmt->fetchAll() as $q) {
        $vid = (int) $q['vendor_id'];
        if (!isset($recipientIds[$vid])) {
            continue;
        }
        $quoted[$vid] = true;
        if ($q['status'] === 'confirmed') {
            $confirmed[$vid] = true;
        }
    }

    $responded = $replied + $quoted;
    $awaiting = 0;
    foreach (array_keys($sentIds) as $vid) {
        if (!isset($responded[$vid])) {
            $awaiting++;
        }
    }

    return [
        'total'     => $statusCounts['total'],
        'sent'      => $statusCounts['sent'],
        'failed'    => $statusCounts['failed'],
        'pending'   => $statusCounts['pending'],
        'replied'   => count($replied),
        'quotes'    => count($quoted),
        'confirmed' => count($confirmed),
        'responded' => count($responded),
        'awaiting'  => $awaiting,
    ];
}

/* ------------------------------------------------------------
 * Mailbox check: drop folder and IMAP
 * ---------------------------------------------------------- */

function mailbox_check(?int $userId = null, int $limit = 30): array
{
    $config = mailbox_config();
    $summary = [
        'ok' => true,
        'driver' => $config['driver'],
        'scanned' => 0,
        'new' => 0,
        'matched' => 0,
        'unmatched' => 0,
        'duplicates' => 0,
        'errors' => 0,
        'details' => [],
        'message' => '',
    ];

    if ($config['driver'] === 'manual') {
        $summary['ok'] = false;
        $summary['message'] = 'Mailbox capture is set to manual only. Use Draw a reply manually or upload an .eml file.';
        return $summary;
    }

    if ($config['driver'] === 'dropfolder') {
        $dir = $config['inbox_dir'];
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            $summary['ok'] = false;
            $summary['message'] = 'Could not create or read the demo inbox folder: ' . $dir;
            return $summary;
        }
        $processedDir = $dir . '/processed';
        if (!is_dir($processedDir)) {
            @mkdir($processedDir, 0775, true);
        }

        $files = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || is_dir($dir . '/' . $entry)) {
                continue;
            }
            if (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) !== 'eml') {
                continue;
            }
            $files[] = $dir . '/' . $entry;
        }
        sort($files);

        foreach ($files as $file) {
            $summary['scanned']++;
            $raw = @file_get_contents($file);
            if ($raw === false) {
                $summary['errors']++;
                $summary['details'][] = basename($file) . ': could not read file';
                continue;
            }
            try {
                $message = reply_parse_eml($raw);
                $result = reply_ingest_message($message, 'dropfolder', null, $userId);
                if (!empty($result['duplicate'])) {
                    $summary['duplicates']++;
                    $summary['details'][] = basename($file) . ': duplicate already captured';
                } elseif (!empty($result['ok'])) {
                    $summary['new']++;
                    if (!empty($result['matched'])) {
                        $summary['matched']++;
                        $summary['details'][] = basename($file) . ': matched to RFQ #' . $result['rfq_id'];
                    } else {
                        $summary['unmatched']++;
                        $summary['details'][] = basename($file) . ': waiting for assignment';
                    }
                    if (!empty($result['parse_error'])) {
                        $summary['details'][] = 'Quote parse warning: ' . $result['parse_error'];
                    }
                } else {
                    $summary['errors']++;
                    $summary['details'][] = basename($file) . ': ' . ($result['detail'] ?? 'could not capture');
                    continue;
                }

                $destination = $processedDir . '/' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '-' . basename($file);
                if (!@rename($file, $destination)) {
                    @copy($file, $destination);
                    @unlink($file);
                }
            } catch (Throwable $e) {
                $summary['errors']++;
                $summary['details'][] = basename($file) . ': ' . $e->getMessage();
            }
        }

        if ($summary['scanned'] === 0) {
            $summary['message'] = 'Demo inbox is empty. Add .eml files to the drop folder and check again.';
        } else {
            $summary['message'] = "Demo inbox: {$summary['scanned']} file(s) scanned — {$summary['new']} new reply(ies), "
                . "{$summary['matched']} matched, {$summary['unmatched']} waiting for assignment, {$summary['duplicates']} duplicate(s)"
                . ($summary['errors'] ? ", {$summary['errors']} error(s)" : '') . '.';
            if ($summary['errors']) {
                $summary['ok'] = false;
            }
        }
    } else {
        try {
            $fetched = imap_fetch_messages($config, $limit);
            $seenUids = [];
            foreach ($fetched as $item) {
                $summary['scanned']++;
                try {
                    $message = reply_parse_eml($item['raw']);
                    $result = reply_ingest_message($message, 'imap', null, $userId);
                    if (!empty($result['duplicate'])) {
                        $summary['duplicates']++;
                    } elseif (!empty($result['ok'])) {
                        $summary['new']++;
                        if (!empty($result['matched'])) {
                            $summary['matched']++;
                        } else {
                            $summary['unmatched']++;
                        }
                    } else {
                        $summary['errors']++;
                        $summary['details'][] = 'UID ' . $item['uid'] . ': ' . ($result['detail'] ?? 'could not capture');
                        continue;
                    }
                    $seenUids[] = (int) $item['uid'];
                } catch (Throwable $e) {
                    $summary['errors']++;
                    $summary['details'][] = 'UID ' . $item['uid'] . ': ' . $e->getMessage();
                }
            }
            if ($seenUids && !empty($config['mark_seen'])) {
                try {
                    imap_mark_seen($config, $seenUids);
                } catch (Throwable $e) {
                    $summary['details'][] = 'Could not mark messages as seen: ' . $e->getMessage();
                }
            }
            if ($summary['scanned'] === 0) {
                $summary['message'] = 'Mailbox ' . $config['folder'] . ' has no unread messages.';
            } else {
                $summary['message'] = "Mailbox: {$summary['scanned']} unread message(s) checked — {$summary['new']} new reply(ies), "
                    . "{$summary['matched']} matched, {$summary['unmatched']} waiting for assignment, {$summary['duplicates']} duplicate(s)"
                    . ($summary['errors'] ? ", {$summary['errors']} error(s)" : '') . '.';
                if ($summary['errors']) {
                    $summary['ok'] = false;
                }
            }
        } catch (Throwable $e) {
            $summary['ok'] = false;
            $summary['errors']++;
            $summary['message'] = 'Mailbox check failed: ' . $e->getMessage();
        }
    }

    try {
        setting_set('mailbox_last_check', date('Y-m-d H:i:s'));
        setting_set('mailbox_last_result', $summary['message']);
    } catch (Throwable $e) {
        /* Never let a status write hide the real result. */
    }

    return $summary;
}

/* ---- Minimal IMAP client (raw sockets, no extension needed) ---- */

function imap_quote_string(string $value): string
{
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

function imap_cmd($fp, string $command): array
{
    $GLOBALS['bgt_imap_tag'] = (int) ($GLOBALS['bgt_imap_tag'] ?? 0) + 1;
    $tag = 'A' . str_pad((string) $GLOBALS['bgt_imap_tag'], 4, '0', STR_PAD_LEFT);
    if (@fwrite($fp, $tag . ' ' . $command . "\r\n") === false) {
        return ['ok' => false, 'status' => 'WRITE', 'text' => 'Could not write to IMAP socket', 'raw' => '', 'tag' => $tag];
    }

    $raw = '';
    while (!feof($fp)) {
        $line = fgets($fp, 8192);
        if ($line === false) {
            $meta = stream_get_meta_data($fp);
            $reason = !empty($meta['timed_out']) ? 'IMAP timed out' : 'IMAP connection closed';
            return ['ok' => false, 'status' => 'EOF', 'text' => $reason, 'raw' => $raw, 'tag' => $tag];
        }
        $raw .= $line;

        if (preg_match('/\{(\d+)\}\r?\n$/', $line, $m)) {
            $need = (int) $m[1];
            $got = 0;
            while ($got < $need) {
                $chunk = fread($fp, min(65536, $need - $got));
                if ($chunk === '' || $chunk === false) {
                    break;
                }
                $raw .= $chunk;
                $got += strlen($chunk);
            }
            continue;
        }

        if (preg_match('/^' . preg_quote($tag, '/') . ' (OK|NO|BAD)\b(.*)$/i', $line, $mm)) {
            return [
                'ok' => strtoupper($mm[1]) === 'OK',
                'status' => strtoupper($mm[1]),
                'text' => trim($mm[2]),
                'raw' => $raw,
                'tag' => $tag,
            ];
        }
    }

    return ['ok' => false, 'status' => 'EOF', 'text' => 'IMAP connection closed', 'raw' => $raw, 'tag' => $tag];
}

function imap_open_stream(array $config)
{
    $host = trim((string) $config['host']);
    $port = (int) $config['port'];
    if ($host === '' || $port <= 0) {
        throw new RuntimeException('IMAP host and port are not configured.');
    }
    $transport = $config['secure'] === 'ssl' ? 'ssl://' : 'tcp://';
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
        ],
    ]);
    $fp = @stream_socket_client(
        $transport . $host . ':' . $port,
        $errno,
        $errstr,
        15,
        STREAM_CLIENT_CONNECT,
        $context
    );
    if (!$fp) {
        throw new RuntimeException("Could not connect to {$host}:{$port} — {$errstr} ({$errno})");
    }
    stream_set_timeout($fp, 20);

    $greeting = fgets($fp, 4096);
    if ($greeting === false || !preg_match('/^\*\s+(OK|PREAUTH)\b/i', $greeting)) {
        fclose($fp);
        throw new RuntimeException('Unexpected IMAP greeting: ' . trim((string) $greeting));
    }

    if ($config['secure'] === 'tls') {
        $result = imap_cmd($fp, 'STARTTLS');
        if (!$result['ok']) {
            fclose($fp);
            throw new RuntimeException('Server refused STARTTLS: ' . $result['text']);
        }
        $ok = function_exists('smtp_start_tls')
            ? smtp_start_tls($fp, 15)
            : @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if (!$ok) {
            fclose($fp);
            throw new RuntimeException('TLS negotiation with the mail server failed.');
        }
    }

    return $fp;
}

function imap_login($fp, array $config): void
{
    $user = trim((string) $config['user']);
    $pass = (string) $config['pass'];
    if ($user === '' || $pass === '') {
        throw new RuntimeException('IMAP username and password/app password are required.');
    }
    $result = imap_cmd($fp, 'LOGIN ' . imap_quote_string($user) . ' ' . imap_quote_string($pass));
    if (!$result['ok']) {
        throw new RuntimeException('IMAP login failed: ' . $result['text']);
    }
}

function imap_logout($fp): void
{
    try {
        imap_cmd($fp, 'LOGOUT');
    } catch (Throwable $e) {
        /* ignore */
    }
    @fclose($fp);
}

function imap_fetch_messages(array $config, int $limit = 30): array
{
    $fp = imap_open_stream($config);
    try {
        imap_login($fp, $config);
        $selected = imap_cmd($fp, 'SELECT ' . imap_quote_string((string) $config['folder']));
        if (!$selected['ok']) {
            throw new RuntimeException('Could not open IMAP folder ' . $config['folder'] . ': ' . $selected['text']);
        }

        $search = imap_cmd($fp, 'UID SEARCH UNSEEN');
        if (!$search['ok']) {
            throw new RuntimeException('IMAP search failed: ' . $search['text']);
        }
        $uids = [];
        if (preg_match('/^\*\s+SEARCH\b(.*)$/mi', $search['raw'], $m)) {
            $uids = array_values(array_filter(preg_split('/\s+/', trim($m[1])) ?: []));
        }
        $uids = array_slice($uids, -max(1, $limit));
        if (!$uids) {
            imap_logout($fp);
            return [];
        }

        $fetch = imap_cmd($fp, 'UID FETCH ' . implode(',', $uids) . ' (UID BODY.PEEK[])');
        if (!$fetch['ok']) {
            throw new RuntimeException('IMAP fetch failed: ' . $fetch['text']);
        }

        $messages = [];
        $raw = (string) $fetch['raw'];
        $offset = 0;
        while (preg_match('/\*\s+\d+\s+FETCH\s+\(([^\r\n]*?)\{(\d+)\}\r?\n/i', $raw, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $headerText = $m[1][0];
            $size = (int) $m[2][0];
            $start = $m[0][1] + strlen($m[0][0]);
            $data = substr($raw, $start, $size);
            $offset = $start + $size;
            if (preg_match('/\bUID\s+(\d+)/i', $headerText, $um)) {
                $messages[] = ['uid' => (int) $um[1], 'raw' => $data];
            }
        }

        imap_logout($fp);
        return $messages;
    } catch (Throwable $e) {
        @fclose($fp);
        throw $e;
    }
}

function imap_mark_seen(array $config, array $uids): void
{
    $uids = array_values(array_filter(array_map('intval', $uids)));
    if (!$uids) {
        return;
    }
    $fp = imap_open_stream($config);
    try {
        imap_login($fp, $config);
        imap_cmd($fp, 'SELECT ' . imap_quote_string((string) $config['folder']));
        imap_cmd($fp, 'UID STORE ' . implode(',', $uids) . ' +FLAGS (\\Seen)');
        imap_logout($fp);
    } catch (Throwable $e) {
        @fclose($fp);
        throw $e;
    }
}

function mailbox_imap_test(array $config): array
{
    try {
        $fp = imap_open_stream($config);
        try {
            imap_login($fp, $config);
            $selected = imap_cmd($fp, 'SELECT ' . imap_quote_string((string) $config['folder']));
            if (!$selected['ok']) {
                throw new RuntimeException('Could not open folder ' . $config['folder'] . ': ' . $selected['text']);
            }
            $unseen = 'unknown';
            $search = imap_cmd($fp, 'UID SEARCH UNSEEN');
            if ($search['ok'] && preg_match('/^\*\s+SEARCH\b(.*)$/mi', $search['raw'], $m)) {
                $list = array_filter(preg_split('/\s+/', trim($m[1])) ?: []);
                $unseen = (string) count($list);
            }
            imap_logout($fp);
            return [
                'ok' => true,
                'detail' => 'Connected to ' . $config['host'] . ' — folder ' . $config['folder'] . ' has ' . $unseen . ' unread message(s).',
            ];
        } catch (Throwable $e) {
            @fclose($fp);
            throw $e;
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'detail' => $e->getMessage()];
    }
}
