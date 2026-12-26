<?php
declare(strict_types=1);

/**
 * Mail delivery.
 *
 * Two drivers, one interface:
 *   log  — writes a complete .eml to storage/outbox (demo / proof of content)
 *   smtp — speaks SMTP directly, no library, no composer
 *
 * send_mail() always returns ['ok' => bool, 'detail' => string]. Nothing throws,
 * so a bad vendor address can never break a batch run.
 */

function send_mail(string $toEmail, string $toName, string $subject, string $html, array $attachments = [], ?string $messageId = null): array
{
    $driver = setting('mail_driver', 'log');

    $result = $driver === 'smtp'
        ? smtp_send_mail($toEmail, $toName, $subject, $html, $attachments, null, $messageId)
        : log_send_mail($toEmail, $toName, $subject, $html, $attachments, $messageId);

    /* The records copy is its own email, addressed to the copy address.
       A hidden BCC is accepted by Gmail but silently not delivered. */
    $copy = copy_to_email();
    if ($result['ok'] && $copy !== '' && strcasecmp($copy, $toEmail) !== 0) {
        $copySubject = '[Copy] ' . $subject;
        $copyHtml = '<p style="color:#667">Copy of the email sent to ' . $toEmail . '.</p>' . $html;

        $copyResult = $driver === 'smtp'
            ? smtp_send_mail($copy, 'BGT records', $copySubject, $copyHtml, $attachments, gmail_account())
            : log_send_mail($copy, 'BGT records', $copySubject, $copyHtml, $attachments);

        $result['detail'] .= $copyResult['ok']
            ? ' · copy sent to ' . $copy
            : ' · copy FAILED: ' . $copyResult['detail'];
    }

    return $result;
}

/**
 * The address that receives a copy of every email, or ''.
 * The copy is a separate email addressed to it, so it always arrives;
 * the vendor never sees this address.
 */
function copy_to_email(): string
{
    $copy = trim((string) setting('mail_copy_to', ''));
    return filter_var($copy, FILTER_VALIDATE_EMAIL) ? $copy : '';
}

/**
 * The SMTP login, when it is a real address. The copy is sent from this
 * account so Gmail trusts it (no foreign sender domain).
 */
function gmail_account(): ?string
{
    $user = trim((string) setting('smtp_user', ''));
    return filter_var($user, FILTER_VALIDATE_EMAIL) ? $user : null;
}

/* ------------------------------------------------------------
 * Driver: log
 * ---------------------------------------------------------- */

function log_send_mail(string $toEmail, string $toName, string $subject, string $html, array $attachments, ?string $messageId = null): array
{
    $root = getenv('BGT_OUTBOX') ?: BGT_STORAGE . '/outbox';
    $dir = $root . '/' . date('Y-m-d');
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return ['ok' => false, 'detail' => 'Could not create outbox folder'];
    }

    $eml = build_eml($toEmail, $toName, $subject, $html, $attachments, null, $messageId);
    $safe = preg_replace('/[^a-z0-9]+/i', '-', $toEmail) ?? 'recipient';
    $unique = substr(bin2hex(random_bytes(4)), 0, 8);
    $file = $dir . '/' . date('His') . '-' . $unique . '-' . strtolower($safe) . '.eml';

    if (@file_put_contents($file, $eml) === false) {
        return ['ok' => false, 'detail' => 'Could not write outbox file'];
    }

    return ['ok' => true, 'detail' => 'Demo mode: written to storage/outbox/' . basename($dir) . '/' . basename($file)];
}

function build_eml(string $toEmail, string $toName, string $subject, string $html, array $attachments, ?string $fromEmail = null, ?string $messageId = null): string
{
    $boundary = 'bgt_' . bin2hex(random_bytes(8));
    $from = $fromEmail ?: setting('mail_from', 'purchase.orders@bgt.example');
    $fromName = trim((string) setting('mail_from_name', '')) ?: 'BGT Procurement';

    $head = [
        'From: ' . mb_encode_mimeheader($fromName) . ' <' . $from . '>',
        'To: ' . mb_encode_mimeheader($toName) . ' <' . $toEmail . '>',
        'Subject: ' . mb_encode_mimeheader($subject),
        'Date: ' . date('r'),
    ];
    if ($messageId !== null && trim($messageId) !== '') {
        $head[] = 'Message-ID: ' . trim($messageId);
    }
    $head[] = 'MIME-Version: 1.0';
    $head[] = 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';

    $body = "\r\n--$boundary\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html));

    foreach ($attachments as $file) {
        $bytes = @file_get_contents($file['path']);
        if ($bytes === false) {
            continue;
        }
        $body .= "\r\n--$boundary\r\n"
            . 'Content-Type: ' . ($file['mime'] ?? 'application/octet-stream') . "\r\n"
            . 'Content-Disposition: attachment; filename="' . ($file['name'] ?? 'attachment') . "\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($bytes));
    }

    $body .= "\r\n--$boundary--\r\n";

    return implode("\r\n", $head) . "\r\n" . $body;
}

/* ------------------------------------------------------------
 * Driver: smtp
 * ---------------------------------------------------------- */

function smtp_send_mail(string $toEmail, string $toName, string $subject, string $html, array $attachments = [], ?string $fromEmail = null, ?string $messageId = null): array
{
    $host = (string) setting('smtp_host', '');
    $port = (int) setting('smtp_port', '587');
    $secure = (string) setting('smtp_secure', 'tls');
    $user = (string) setting('smtp_user', '');
    $pass = (string) setting('smtp_pass', '');
    $from = $fromEmail ?: (string) setting('mail_from', '');

    if ($host === '' || $from === '') {
        return ['ok' => false, 'detail' => 'SMTP is not configured'];
    }

    try {
        $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $fp = @stream_socket_client($remote, $errno, $errstr, 20);
        if (!$fp) {
            return ['ok' => false, 'detail' => "Connect failed: $errstr ($errno)"];
        }
        stream_set_timeout($fp, 20);

        if (smtp_expect($fp, [220]) === null) {
            return ['ok' => false, 'detail' => 'Server did not greet'];
        }
        smtp_cmd($fp, 'EHLO bgt-local', [250]);

        if ($secure === 'tls') {
            smtp_cmd($fp, 'STARTTLS', [220]);
            if (!smtp_start_tls($fp)) {
                return ['ok' => false, 'detail' => 'TLS negotiation failed or timed out'];
            }
            smtp_cmd($fp, 'EHLO bgt-local', [250]);
        }

        if ($user !== '') {
            smtp_cmd($fp, 'AUTH LOGIN', [334]);
            smtp_cmd($fp, base64_encode($user), [334]);
            smtp_cmd($fp, base64_encode($pass), [235]);
        }

        smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', [250]);
        smtp_cmd($fp, 'RCPT TO:<' . $toEmail . '>', [250, 251]);
        smtp_cmd($fp, 'DATA', [354]);

        $message = build_eml($toEmail, $toName, $subject, $html, $attachments, $fromEmail, $messageId);
        $message = preg_replace('/^\./m', '..', $message) ?? $message;
        fwrite($fp, $message . "\r\n.\r\n");
        $reply = smtp_expect($fp, [250]);
        if ($reply === null) {
            return ['ok' => false, 'detail' => 'Message rejected'];
        }

        smtp_cmd($fp, 'QUIT', [221]);
        fclose($fp);

        return ['ok' => true, 'detail' => 'Sent through ' . $host];
    } catch (Throwable $e) {
        return ['ok' => false, 'detail' => 'SMTP error: ' . $e->getMessage()];
    }
}

/**
 * TLS handshake with a hard timeout. stream_socket_enable_crypto() can
 * wait forever on a blocking socket, which made sending appear to hang.
 */
function smtp_start_tls($fp, int $timeout = 15): bool
{
    stream_set_blocking($fp, false);
    $deadline = microtime(true) + $timeout;
    $ok = false;

    while (microtime(true) < $deadline) {
        $result = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($result === true) {
            $ok = true;
            break;
        }
        if ($result === false) {
            break;
        }
        $read = [$fp];
        $write = $except = null;
        @stream_select($read, $write, $except, 0, 200000);
    }

    stream_set_blocking($fp, true);
    return $ok;
}

function smtp_cmd($fp, string $command, array $codes): string{
    fwrite($fp, $command . "\r\n");
    $reply = smtp_expect($fp, $codes);
    if ($reply === null) {
        throw new RuntimeException('Unexpected reply to ' . strtok($command, ' '));
    }
    return $reply;
}

function smtp_expect($fp, array $codes): ?string
{
    $out = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $out .= $line;
        $code = (int) substr($line, 0, 3);
        if (strlen($line) < 4 || $line[3] !== '-') {
            return in_array($code, $codes, true) ? $out : null;
        }
    }
    return null;
}
