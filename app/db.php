<?php
declare(strict_types=1);

/**
 * Database — SQLite, single file, zero setup.
 * Portable: copy the folder and the data travels with it.
 */

function getDB(): PDO
{
    if (!isset($GLOBALS['bgt_db'])) {
        $GLOBALS['bgt_db'] = db_connect();
    }

    return $GLOBALS['bgt_db'];
}

/**
 * Release the connection. Needed by tests and long-running CLI workers,
 * because Windows will not delete an open database file.
 */
function closeDB(): void
{
    unset($GLOBALS['bgt_db'], $GLOBALS['bgt_settings']);
}

function db_connect(): PDO
{
    $file = getenv('BGT_DB_PATH') ?: BGT_STORAGE . '/bgt.sqlite';
    $pdo = new PDO('sqlite:' . $file);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');

    install_schema($pdo);
    install_defaults($pdo);

    return $pdo;
}

function install_schema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            name          TEXT NOT NULL,
            email         TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            created_at    TEXT NOT NULL DEFAULT (datetime('now'))
        );

        CREATE TABLE IF NOT EXISTS vendors (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            code       TEXT NOT NULL UNIQUE,
            name       TEXT NOT NULL,
            email      TEXT NOT NULL,
            category   TEXT,
            is_active  INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );

        CREATE TABLE IF NOT EXISTS batches (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            label      TEXT NOT NULL,
            note       TEXT,
            created_by INTEGER,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );

        CREATE TABLE IF NOT EXISTS pos (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id        INTEGER NOT NULL REFERENCES batches(id),
            po_no           TEXT,
            vendor_id       INTEGER REFERENCES vendors(id),
            vendor_code_raw TEXT,
            file_name       TEXT NOT NULL,
            file_path       TEXT NOT NULL,
            status          TEXT NOT NULL DEFAULT 'pending',
            attempts        INTEGER NOT NULL DEFAULT 0,
            last_error      TEXT,
            sent_at         TEXT,
            created_at      TEXT NOT NULL DEFAULT (datetime('now'))
        );

        CREATE INDEX IF NOT EXISTS ix_pos_batch  ON pos(batch_id);
        CREATE INDEX IF NOT EXISTS ix_pos_status ON pos(status);

        CREATE TABLE IF NOT EXISTS deliveries (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            po_id      INTEGER NOT NULL REFERENCES pos(id),
            vendor_id  INTEGER,
            email      TEXT,
            status     TEXT NOT NULL,
            detail     TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );

        CREATE INDEX IF NOT EXISTS ix_deliveries_po ON deliveries(po_id);

        CREATE TABLE IF NOT EXISTS rfqs (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            title      TEXT NOT NULL,
            category   TEXT,
            body       TEXT,
            due_date   TEXT,
            created_by INTEGER,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );

        CREATE TABLE IF NOT EXISTS rfq_vendors (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            rfq_id     INTEGER NOT NULL REFERENCES rfqs(id),
            vendor_id  INTEGER NOT NULL REFERENCES vendors(id),
            status     TEXT NOT NULL DEFAULT 'pending',
            email      TEXT,
            attempts   INTEGER NOT NULL DEFAULT 0,
            last_error TEXT,
            sent_at    TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE (rfq_id, vendor_id)
        );

        CREATE INDEX IF NOT EXISTS ix_rfq_vendors_rfq ON rfq_vendors(rfq_id);

        CREATE TABLE IF NOT EXISTS rfq_presets (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            kind       TEXT NOT NULL CHECK (kind IN ('title', 'category')),
            value      TEXT NOT NULL COLLATE NOCASE,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE (kind, value)
        );

        CREATE TABLE IF NOT EXISTS settings (
            key   TEXT PRIMARY KEY,
            value TEXT
        );
    SQL);

    /* Older databases get new columns added in place. */
    $columns = array_column($pdo->query('PRAGMA table_info(vendors)')->fetchAll(), 'name');
    if (!in_array('category', $columns, true)) {
        $pdo->exec('ALTER TABLE vendors ADD COLUMN category TEXT');
    }

    $rfqVendorColumns = array_column($pdo->query('PRAGMA table_info(rfq_vendors)')->fetchAll(), 'name');
    foreach ([
        'sent_subject' => 'TEXT',
        'sent_body_html' => 'TEXT',
        'sent_to' => 'TEXT',
        'sent_vendor_name' => 'TEXT',
        'sent_from_name' => 'TEXT',
    ] as $column => $type) {
        if (!in_array($column, $rfqVendorColumns, true)) {
            $pdo->exec("ALTER TABLE rfq_vendors ADD COLUMN {$column} {$type}");
        }
    }
}

function install_defaults(PDO $pdo): void
{
    $defaults = [
        'app_name'      => 'BGT PO Desk',
        'mail_driver'   => 'log',
        'mail_from'     => 'purchase.orders@bgt.example',
        'mail_from_name'=> 'BGT Procurement',
        'mail_copy_to'  => '',
        'smtp_host'     => '',
        'smtp_port'     => '587',
        'smtp_secure'   => 'tls',
        'smtp_user'     => '',
        'smtp_pass'     => '',
        'pdftotext_bin' => detect_pdftotext(),
        'tesseract_bin' => '',
        'pdftoppm_bin'  => '',
        'ocr_max_pages' => '3',
        'demo_hint'     => '1',
        'vendor_pattern'=> '/(?:VENDOR|SUPPLIER)[ \t]*(?:CODE|NO\.?|NUMBER|ID|#)[ \t]*[:\-]?[ \t]*([A-Z0-9][A-Z0-9\-\/]{2,19})/i',
        'po_pattern'    => '/\b(?:PO|P\.O\.|PURCHASE[ \t]*ORDER)[ \t]*(?:NO\.?|NUMBER|#)[ \t]*[:\-]?[ \t]*([A-Z0-9][A-Z0-9\-\/.]{2,24})/i',
    ];

    $stmt = $pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)');
    foreach ($defaults as $key => $value) {
        $stmt->execute([$key, (string) $value]);
    }
}

function detect_pdftotext(): string
{
    foreach (['pdftotext', 'C:/laragon/bin/git/mingw64/bin/pdftotext.exe'] as $candidate) {
        $probe = @shell_exec('"' . $candidate . '" -v 2>&1');
        if ($probe !== null && stripos((string) $probe, 'pdftotext') !== false) {
            return $candidate;
        }
    }
    return '';
}

/* ------------------------------------------------------------
 * Deleting things
 * ---------------------------------------------------------- */

/** Remove the stored PDF behind a PO row. Never throws. Returns true when a file was removed. */
function delete_po_file(string $path): bool
{
    foreach ([$path, BGT_ROOT . '/storage/pos/' . $path] as $candidate) {
        if ($path !== '' && is_file($candidate)) {
            return @unlink($candidate);
        }
    }
    return false;
}

/**
 * Delete a batch and everything under it: its POs, their delivery
 * records and the stored PDF files. Returns [pos, deliveries, files].
 */
function delete_batch(int $id): array
{
    $pdo = getDB();

    $stmt = $pdo->prepare('SELECT id, file_path FROM pos WHERE batch_id = ?');
    $stmt->execute([$id]);
    $pos = $stmt->fetchAll();

    $ids = array_map(static fn($p) => (int) $p['id'], $pos);
    $deliveries = 0;
    $files = 0;

    if ($ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("DELETE FROM deliveries WHERE po_id IN ($marks)");
        $stmt->execute($ids);
        $deliveries = $stmt->rowCount();

        $pdo->prepare("DELETE FROM pos WHERE id IN ($marks)")->execute($ids);
    }

    foreach ($pos as $p) {
        $files += delete_po_file((string) $p['file_path']) ? 1 : 0;
    }

    $pdo->prepare('DELETE FROM batches WHERE id = ?')->execute([$id]);

    return [count($ids), $deliveries, $files];
}

/**
 * Delete a vendor and everything that belongs to it: its POs (and their
 * PDFs), their delivery records, and delivery records addressed to it.
 * Returns [pos, deliveries, files].
 */
function delete_vendor(int $id): array
{
    $pdo = getDB();

    $stmt = $pdo->prepare('SELECT id, file_path FROM pos WHERE vendor_id = ?');
    $stmt->execute([$id]);
    $pos = $stmt->fetchAll();

    $ids = array_map(static fn($p) => (int) $p['id'], $pos);
    $deliveries = 0;
    $files = 0;

    if ($ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("DELETE FROM deliveries WHERE po_id IN ($marks)");
        $stmt->execute($ids);
        $deliveries += $stmt->rowCount();

        $pdo->prepare("DELETE FROM pos WHERE id IN ($marks)")->execute($ids);
    }

    $stmt = $pdo->prepare('DELETE FROM deliveries WHERE vendor_id = ?');
    $stmt->execute([$id]);
    $deliveries += $stmt->rowCount();

    /* RFQ send records reference the vendor too. */
    $pdo->prepare('DELETE FROM rfq_vendors WHERE vendor_id = ?')->execute([$id]);

    foreach ($pos as $p) {
        $files += delete_po_file((string) $p['file_path']) ? 1 : 0;
    }

    $pdo->prepare('DELETE FROM vendors WHERE id = ?')->execute([$id]);

    return [count($ids), $deliveries, $files];
}

/**
 * Delete one purchase order: its delivery records and the stored PDF.
 */
function delete_po(int $id): bool
{
    $pdo = getDB();

    $stmt = $pdo->prepare('SELECT file_path FROM pos WHERE id = ?');
    $stmt->execute([$id]);
    $path = $stmt->fetchColumn();

    if ($path === false) {
        return false;
    }

    $pdo->prepare('DELETE FROM deliveries WHERE po_id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM pos WHERE id = ?')->execute([$id]);
    delete_po_file((string) $path);

    return true;
}
