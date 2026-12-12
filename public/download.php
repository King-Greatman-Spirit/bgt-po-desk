<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_login();

$pdo = getDB();
$type = (string) ($_GET['type'] ?? '');
$id = (int) ($_GET['id'] ?? 0);

if ($type === 'pdf') {
    $stmt = $pdo->prepare('SELECT po_no, file_path, file_name FROM pos WHERE id = ?');
    $stmt->execute([$id]);
    $po = $stmt->fetch();

    $path = $po ? BGT_ROOT . '/storage/pos/' . $po['file_path'] : '';

    if (!$po || !is_file($path)) {
        http_response_code(404);
        exit('File not found.');
    }

    $name = ($po['po_no'] ?: 'purchase-order') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . basename($name) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

if ($type === 'log') {
    $stmt = $pdo->prepare('SELECT * FROM batches WHERE id = ?');
    $stmt->execute([$id]);
    $batch = $stmt->fetch();

    if (!$batch) {
        http_response_code(404);
        exit('Batch not found.');
    }

    $stmt = $pdo->prepare(
        "SELECT p.po_no, p.file_name, p.status, p.attempts, p.sent_at, p.last_error,
                v.code AS vendor_code, v.name AS vendor_name, v.email
           FROM pos p
      LEFT JOIN vendors v ON v.id = p.vendor_id
          WHERE p.batch_id = ?
       ORDER BY p.id"
    );
    $stmt->execute([$id]);

    $name = 'delivery-log-' . preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $batch['label']) . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['po_no', 'file', 'vendor_code', 'vendor_name', 'email', 'status', 'attempts', 'sent_at', 'last_error']);
    foreach ($stmt->fetchAll() as $row) {
        fputcsv($out, [
            $row['po_no'], $row['file_name'], $row['vendor_code'], $row['vendor_name'],
            $row['email'], $row['status'], $row['attempts'], $row['sent_at'], $row['last_error'],
        ]);
    }
    fclose($out);
    exit;
}

http_response_code(400);
exit('Nothing to download.');
