<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$id = (int) ($_GET['id'] ?? 0);
$stmt = getDB()->prepare('SELECT * FROM rfq_attachments WHERE id = ?');
$stmt->execute([$id]);
$attachment = $stmt->fetch();

if (!$attachment) {
    http_response_code(404);
    exit('Attachment not found.');
}

$base = realpath(reply_store_dir());
$full = reply_attachment_path((string) $attachment['stored_path']);
$real = realpath($full);
if ($base === false || $real === false || !is_file($real)
    || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $base) . '/')) {
    http_response_code(404);
    exit('Attachment file is missing.');
}

$name = reply_clean_filename((string) $attachment['file_name']);
$mime = trim((string) ($attachment['mime'] ?? ''));
if ($mime === '' || !preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $mime)) {
    $mime = 'application/octet-stream';
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($real));
header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($real);
exit;
