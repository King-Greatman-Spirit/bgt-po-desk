<?php
declare(strict_types=1);

/**
 * Database layer.
 *
 * SQLite is the zero-setup default (single file, travels with the folder).
 * MySQL is supported through environment variables for a shared server:
 *
 *   BGT_DB_DRIVER=mysql
 *   BGT_DB_HOST=127.0.0.1   BGT_DB_PORT=3306   BGT_DB_NAME=bgt
 *   BGT_DB_USER=bgt         BGT_DB_PASS=secret
 *
 * Every query in the app uses plain PDO + portable SQL helpers below.
 */

function db_driver(): string
{
    $driver = strtolower(trim((string) (getenv('BGT_DB_DRIVER') ?: 'sqlite')));
    return $driver === 'mysql' ? 'mysql' : 'sqlite';
}

function db_is_mysql(): bool
{
    return db_driver() === 'mysql';
}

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
    if (db_is_mysql()) {
        $host = getenv('BGT_DB_HOST') ?: '127.0.0.1';
        $port = getenv('BGT_DB_PORT') ?: '3306';
        $name = getenv('BGT_DB_NAME') ?: 'bgt';
        $user = getenv('BGT_DB_USER') ?: 'root';
        $pass = getenv('BGT_DB_PASS');
        $dsn = getenv('BGT_DB_DSN');
        if (!$dsn) {
            $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
        }

        $pdo = new PDO($dsn, $user, $pass === false ? '' : $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } else {
        $file = getenv('BGT_DB_PATH') ?: BGT_STORAGE . '/bgt.sqlite';
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
    }

    install_schema($pdo);
    install_defaults($pdo);

    return $pdo;
}

function db_description(): string
{
    if (db_is_mysql()) {
        $host = getenv('BGT_DB_HOST') ?: '127.0.0.1';
        $name = getenv('BGT_DB_NAME') ?: 'bgt';
        return 'MySQL — ' . $name . ' @ ' . $host;
    }
    $file = getenv('BGT_DB_PATH') ?: BGT_STORAGE . '/bgt.sqlite';
    if (str_starts_with($file, BGT_ROOT)) {
        $file = ltrim(substr($file, strlen(BGT_ROOT)), '/\\');
    }
    return 'SQLite — ' . $file;
}

/**
 * Drop every table and reconnect with a clean schema. Used by seed.php and
 * by the optional MySQL test run. Never call this from a web request.
 */
function db_reset_database(bool $reconnect = true): void
{
    if (db_is_mysql()) {
        $pdo = getDB();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $safe = str_replace('`', '``', (string) $table);
            $pdo->exec("DROP TABLE IF EXISTS `{$safe}`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        closeDB();
        if ($reconnect) {
            getDB();
        }
        return;
    }

    $db = getenv('BGT_DB_PATH') ?: BGT_STORAGE . '/bgt.sqlite';
    closeDB();
    foreach ([$db, $db . '-wal', $db . '-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    if ($reconnect) {
        getDB();
    }
}

function db_table_columns(PDO $pdo, string $table): array
{
    if (db_is_mysql()) {
        $rows = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll();
        return array_map(static fn(array $row): string => (string) ($row['Field'] ?? ''), $rows);
    }

    return array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(), 'name');
}

function db_add_column(PDO $pdo, string $table, string $column, string $mysqlType, string $sqliteType = 'TEXT'): void
{
    if (in_array($column, db_table_columns($pdo, $table), true)) {
        return;
    }
    $type = db_is_mysql() ? $mysqlType : $sqliteType;
    $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$type}");
}

function db_create_index(PDO $pdo, string $table, string $name, string $columns): void
{
    if (db_is_mysql()) {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
        );
        $stmt->execute([$table, $name]);
        if ((int) $stmt->fetchColumn() > 0) {
            return;
        }
        $pdo->exec("CREATE INDEX `{$name}` ON `{$table}` ({$columns})");
        return;
    }

    $pdo->exec("CREATE INDEX IF NOT EXISTS {$name} ON {$table} ({$columns})");
}

/**
 * INSERT that silently skips a duplicate key on both engines.
 * Returns true when a row was written.
 */
function db_insert_ignore(string $table, array $data): bool
{
    $columns = array_keys($data);
    $sql = (db_is_mysql() ? 'INSERT IGNORE INTO ' : 'INSERT OR IGNORE INTO ') . $table
        . ' (' . implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns)) . ')'
        . ' VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';
    $stmt = getDB()->prepare($sql);
    $stmt->execute(array_values($data));
    return $stmt->rowCount() > 0;
}

function install_schema(PDO $pdo): void
{
    $mysql = db_is_mysql();
    $pk = $mysql ? 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $int = $mysql ? 'INT' : 'INTEGER';
    $ts = $mysql ? 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP' : 'TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP';
    $dt = $mysql ? 'DATETIME' : 'TEXT';
    $long = $mysql ? 'LONGTEXT' : 'TEXT';
    $v100 = $mysql ? 'VARCHAR(100)' : 'TEXT';
    $v191 = $mysql ? 'VARCHAR(191)' : 'TEXT';
    $v255 = $mysql ? 'VARCHAR(255)' : 'TEXT';
    $money = $mysql ? 'DECIMAL(18,2)' : 'NUMERIC';
    $qty = $mysql ? 'DECIMAL(14,2)' : 'NUMERIC';
    $rate = $mysql ? 'DECIMAL(6,2)' : 'NUMERIC';
    $ci = $mysql ? '' : ' COLLATE NOCASE';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    $tables = [];

    $tables[] = "CREATE TABLE IF NOT EXISTS users (
        id            {$pk},
        name          {$v255} NOT NULL,
        email         {$v191} NOT NULL UNIQUE,
        password_hash {$v255} NOT NULL,
        created_at    {$ts}
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS vendors (
        id         {$pk},
        code       {$v100} NOT NULL UNIQUE,
        name       {$v255} NOT NULL,
        email      {$v255} NOT NULL,
        category   {$long},
        is_active  {$int} NOT NULL DEFAULT 1,
        created_at {$ts}
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS batches (
        id         {$pk},
        label      {$v255} NOT NULL,
        note       {$long},
        created_by {$int},
        created_at {$ts}
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS pos (
        id              {$pk},
        batch_id        {$int} NOT NULL REFERENCES batches(id),
        po_no           {$v100},
        vendor_id       {$int} REFERENCES vendors(id),
        vendor_code_raw {$v100},
        file_name       {$v255} NOT NULL,
        file_path       {$v255} NOT NULL,
        status          {$v100} NOT NULL DEFAULT 'pending',
        attempts        {$int} NOT NULL DEFAULT 0,
        last_error      {$long},
        sent_at         {$dt},
        created_at      {$ts}
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS deliveries (
        id         {$pk},
        po_id      {$int} NOT NULL REFERENCES pos(id),
        vendor_id  {$int},
        email      {$v255},
        status     {$v100} NOT NULL,
        detail     {$long},
        created_at {$ts}
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS rfqs (
        id         {$pk},
        title      {$v255} NOT NULL,
        category   {$v255},
        body       {$long},
        due_date   {$v100},
        created_by {$int},
        created_at {$ts}
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS rfq_vendors (
        id              {$pk},
        rfq_id          {$int} NOT NULL REFERENCES rfqs(id),
        vendor_id       {$int} NOT NULL REFERENCES vendors(id),
        status          {$v100} NOT NULL DEFAULT 'pending',
        email           {$v255},
        attempts        {$int} NOT NULL DEFAULT 0,
        last_error      {$long},
        sent_at         {$dt},
        created_at      {$ts},
        sent_subject    {$v255},
        sent_body_html  {$long},
        sent_to         {$v255},
        sent_vendor_name {$v255},
        sent_from_name  {$v255},
        sent_message_id {$v255},
        UNIQUE (rfq_id, vendor_id)
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS rfq_presets (
        id         {$pk},
        kind       {$v100} NOT NULL CHECK (kind IN ('title', 'category')),
        value      {$v191} NOT NULL{$ci},
        created_at {$ts},
        UNIQUE (kind, value)
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS settings (
        `key` {$v191} PRIMARY KEY,
        value {$long}
    ){$engine}";

    /* ---- Replies, attachments, quotes, scoring, sign-off ---- */

    $tables[] = "CREATE TABLE IF NOT EXISTS rfq_replies (
        id            {$pk},
        rfq_id        {$int} NULL REFERENCES rfqs(id) ON DELETE SET NULL,
        vendor_id     {$int} NULL REFERENCES vendors(id) ON DELETE SET NULL,
        rfq_vendor_id {$int} NULL REFERENCES rfq_vendors(id) ON DELETE SET NULL,
        message_id    {$v191} NOT NULL UNIQUE,
        in_reply_to   {$v255},
        from_email    {$v255},
        from_name     {$v255},
        subject       {$v255},
        body_text     {$long},
        received_at   {$dt},
        captured_at   {$ts},
        source        {$v100} NOT NULL DEFAULT 'manual',
        matched_by    {$v100},
        match_note    {$long},
        created_by    {$int}
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS rfq_attachments (
        id             {$pk},
        reply_id       {$int} NOT NULL REFERENCES rfq_replies(id) ON DELETE CASCADE,
        rfq_id         {$int} NULL REFERENCES rfqs(id) ON DELETE SET NULL,
        file_name      {$v255} NOT NULL,
        stored_path    {$v255} NOT NULL,
        mime           {$v100},
        size           {$int} NOT NULL DEFAULT 0,
        sha256         {$v100},
        extracted_text {$long},
        text_source    {$v100},
        created_at     {$ts}
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS rfq_quotes (
        id                   {$pk},
        rfq_id               {$int} NOT NULL REFERENCES rfqs(id) ON DELETE CASCADE,
        vendor_id            {$int} NOT NULL REFERENCES vendors(id) ON DELETE CASCADE,
        reply_id             {$int} NULL REFERENCES rfq_replies(id) ON DELETE SET NULL,
        status               {$v100} NOT NULL DEFAULT 'draft',
        currency             {$v100} NOT NULL DEFAULT 'NGN',
        quote_ref            {$v100},
        subtotal             {$money},
        tax_amount           {$money},
        tax_rate             {$rate},
        total                {$money},
        delivery_days        {$int},
        delivery_text        {$v255},
        payment_days         {$int},
        payment_terms        {$v255},
        validity_days        {$int},
        validity_text        {$v255},
        financial_rating     {$int},
        financial_notes      {$long},
        notes                {$long},
        source               {$v100} NOT NULL DEFAULT 'manual',
        extraction_confidence {$int} NOT NULL DEFAULT 0,
        extraction_notes     {$long},
        confirmed_by         {$int},
        confirmed_at         {$dt},
        created_at           {$ts},
        updated_at           {$dt},
        UNIQUE (rfq_id, vendor_id)
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS rfq_quote_items (
        id          {$pk},
        quote_id    {$int} NOT NULL REFERENCES rfq_quotes(id) ON DELETE CASCADE,
        position    {$int} NOT NULL DEFAULT 0,
        description {$v255} NOT NULL,
        qty         {$qty},
        unit        {$v100},
        unit_price  {$money},
        amount      {$money},
        created_at  {$ts}
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS rfq_decisions (
        id                      {$pk},
        rfq_id                  {$int} NOT NULL UNIQUE REFERENCES rfqs(id) ON DELETE CASCADE,
        status                  {$v100} NOT NULL DEFAULT 'recommended',
        recommended_vendor_id   {$int} NULL REFERENCES vendors(id) ON DELETE SET NULL,
        recommended_quote_id    {$int} NULL REFERENCES rfq_quotes(id) ON DELETE SET NULL,
        recommendation_note     {$long},
        recommended_by_name     {$v255},
        recommended_by_title    {$v255},
        recommended_by_user_id  {$int},
        recommended_at         {$dt},
        recommendation_signature {$v255},
        approver_name           {$v255},
        approver_title          {$v255},
        approver_user_id        {$int},
        approved_at             {$dt},
        approval_decision       {$v100},
        approval_note           {$long},
        approval_signature      {$v255},
        updated_at              {$dt}
    ){$engine}";

    $tables[] = "CREATE TABLE IF NOT EXISTS rfq_activity_log (
        id         {$pk},
        rfq_id     {$int} NULL REFERENCES rfqs(id) ON DELETE CASCADE,
        user_id    {$int} NULL,
        action     {$v100} NOT NULL,
        detail     {$long},
        created_at {$ts}
    ){$engine}";

    foreach ($tables as $sql) {
        $pdo->exec($sql);
    }

    /* Indexes are created separately so both engines stay happy. */
    $indexes = [
        ['pos', 'ix_pos_batch', 'batch_id'],
        ['pos', 'ix_pos_status', 'status'],
        ['deliveries', 'ix_deliveries_po', 'po_id'],
        ['rfq_vendors', 'ix_rfq_vendors_rfq', 'rfq_id'],
        ['rfq_replies', 'ix_rfq_replies_rfq', 'rfq_id'],
        ['rfq_replies', 'ix_rfq_replies_vendor', 'vendor_id'],
        ['rfq_replies', 'ix_rfq_replies_rv', 'rfq_vendor_id'],
        ['rfq_attachments', 'ix_rfq_attachments_reply', 'reply_id'],
        ['rfq_attachments', 'ix_rfq_attachments_rfq', 'rfq_id'],
        ['rfq_quotes', 'ix_rfq_quotes_rfq', 'rfq_id'],
        ['rfq_quotes', 'ix_rfq_quotes_vendor', 'vendor_id'],
        ['rfq_quote_items', 'ix_rfq_quote_items_quote', 'quote_id'],
        ['rfq_activity_log', 'ix_rfq_activity_rfq', 'rfq_id'],
    ];
    foreach ($indexes as [$table, $name, $columns]) {
        db_create_index($pdo, $table, $name, $columns);
    }

    /* Older databases get new columns added in place. */
    db_add_column($pdo, 'vendors', 'category', $long, 'TEXT');
    db_add_column($pdo, 'rfq_vendors', 'sent_subject', $v255, 'TEXT');
    db_add_column($pdo, 'rfq_vendors', 'sent_body_html', $long, 'TEXT');
    db_add_column($pdo, 'rfq_vendors', 'sent_to', $v255, 'TEXT');
    db_add_column($pdo, 'rfq_vendors', 'sent_vendor_name', $v255, 'TEXT');
    db_add_column($pdo, 'rfq_vendors', 'sent_from_name', $v255, 'TEXT');
    db_add_column($pdo, 'rfq_vendors', 'sent_message_id', $v255, 'TEXT');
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

        /* Reply capture mailbox */
        'mailbox_driver'       => 'dropfolder',
        'mailbox_provider'     => 'gmail',
        'inbox_dir'            => '',
        'imap_host'            => '',
        'imap_port'            => '',
        'imap_secure'          => '',
        'imap_user'            => '',
        'imap_pass'            => '',
        'imap_folder'          => 'INBOX',
        'imap_mark_seen'       => '1',
        'mailbox_last_check'   => '',
        'mailbox_last_result'  => '',

        /* Quote analysis scoring and sign-off */
        'score_weight_price'     => '45',
        'score_weight_delivery'  => '20',
        'score_weight_response'  => '10',
        'score_weight_payment'   => '10',
        'score_weight_financial' => '15',
        'analysis_company_name'  => 'BGT Oilfield Services Limited',
        'analysis_default_currency' => 'NGN',
        'recommender_name'       => '',
        'recommender_title'      => 'Procurement Officer',
        'approver_name'          => '',
        'approver_title'         => 'Head of Procurement',
        'analysis_footer_note'   => 'Recommendation is a decision aid only. No award or purchase order is issued automatically.',
    ];

    $sql = db_is_mysql()
        ? 'INSERT IGNORE INTO settings (`key`, value) VALUES (?, ?)'
        : 'INSERT OR IGNORE INTO settings (`key`, value) VALUES (?, ?)';
    $stmt = $pdo->prepare($sql);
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
 * Replies/quotes are detached by the foreign keys (or removed with the vendor).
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
