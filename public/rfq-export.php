<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$id = (int) ($_GET['id'] ?? 0);
$stmt = getDB()->prepare('SELECT id, title FROM rfqs WHERE id = ?');
$stmt->execute([$id]);
$rfq = $stmt->fetch();
if (!$rfq) {
    http_response_code(404);
    exit('RFQ not found.');
}

$tmp = BGT_STORAGE . '/tmp/analysis-' . $id . '-' . bin2hex(random_bytes(6)) . '.xlsx';
if (!analysis_export_write($id, $tmp)) {
    http_response_code(500);
    exit('Could not build the Excel export.');
}

log_rfq_activity($id, 'analysis_exported', 'Excel price analysis exported', (int) (current_user()['id'] ?? 0));

$filename = analysis_export_filename($id);
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . (string) filesize($tmp));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($tmp);
@unlink($tmp);
exit;
