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
    unset($GLOBALS['bgt_db']);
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

        CREATE TABLE IF NOT EXISTS settings (
            key   TEXT PRIMARY KEY,
            value TEXT
        );
    SQL);
}

function install_defaults(PDO $pdo): void
{
    $defaults = [
        'app_name'      => 'BGT PO Desk',
        'mail_driver'   => 'log',
        'mail_from'     => 'purchase.orders@bgt.example',
        'mail_from_name'=> 'BGT Procurement',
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
