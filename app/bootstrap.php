<?php
declare(strict_types=1);

/**
 * BGT PO Desk — bootstrap
 * One entry point for config, session, helpers and the DB.
 */

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

date_default_timezone_set('Africa/Lagos');

define('BGT_ROOT', dirname(__DIR__));
define('BGT_APP', __DIR__);
define('BGT_STORAGE', BGT_ROOT . '/storage');
define('BGT_DOCS', BGT_ROOT . '/docs');

foreach ([BGT_STORAGE, BGT_STORAGE . '/pos', BGT_STORAGE . '/outbox', BGT_STORAGE . '/tmp', BGT_STORAGE . '/inbox', BGT_STORAGE . '/quotes'] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
}

require_once BGT_APP . '/db.php';
require_once BGT_APP . '/auth.php';
require_once BGT_APP . '/pdf.php';
require_once BGT_APP . '/mailer.php';
require_once BGT_APP . '/match.php';
require_once BGT_APP . '/xlsx.php';
require_once BGT_APP . '/xlsx_writer.php';
require_once BGT_APP . '/replies.php';
require_once BGT_APP . '/quote_parse.php';
require_once BGT_APP . '/quotes.php';
require_once BGT_APP . '/analysis.php';
require_once BGT_APP . '/quote_export.php';

/* ------------------------------------------------------------
 * Output helpers
 * ---------------------------------------------------------- */

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $out = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $out;
}

function fmt_dt(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts ? date('d M Y, H:i', $ts) : $dt;
}

/* ------------------------------------------------------------
 * CSRF
 * ---------------------------------------------------------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['_token'] ?? '';
    if (!is_string($sent) || !hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        http_response_code(419);
        exit('Session expired. Go back and try again.');
    }
}

/* ------------------------------------------------------------
 * Settings
 * ---------------------------------------------------------- */

function setting(string $key, ?string $default = null): ?string
{
    if (!isset($GLOBALS['bgt_settings'])) {
        $GLOBALS['bgt_settings'] = [];
        foreach (getDB()->query('SELECT `key`, value FROM settings')->fetchAll() as $row) {
            $GLOBALS['bgt_settings'][$row['key']] = $row['value'];
        }
    }
    return $GLOBALS['bgt_settings'][$key] ?? $default;
}

function setting_set(string $key, string $value): void
{
    $sql = db_is_mysql()
        ? 'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)'
        : 'INSERT INTO settings (`key`, value) VALUES (?, ?) ON CONFLICT(`key`) DO UPDATE SET value = excluded.value';
    $stmt = getDB()->prepare($sql);
    $stmt->execute([$key, $value]);

    if (isset($GLOBALS['bgt_settings'])) {
        $GLOBALS['bgt_settings'][$key] = $value;
    }
}

/* ------------------------------------------------------------
 * Layout
 * ---------------------------------------------------------- */

function page_start(string $title, string $active = '', string $helpKey = ''): void
{
    $nav = [
        'dashboard' => ['index.php',  'Overview'],
        'batch'     => ['batch-new.php', 'New batch'],
        'rfq'       => ['rfqs.php', 'RFQs'],
        'replies'   => ['rfq-inbox.php', 'Reply inbox'],
        'vendors'   => ['vendors.php', 'Vendors'],
        'help'      => ['help.php', 'Help & guide'],
        'settings'  => ['settings.php', 'Settings'],
    ];
    $user = current_user();
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> · BGT PO Desk</title>
<link rel="icon" href="assets/bgt-logo.png">
<link rel="stylesheet" href="assets/app.css">
</head>
<body>
<div class="shell">
    <aside class="side">
        <a class="brand" href="index.php">
            <img src="assets/bgt-logo.png" alt="BGT">
            <span>PO Desk</span>
        </a>
        <nav>
        <?php foreach ($nav as $key => [$href, $label]): ?>
            <a href="<?= h($href) ?>" class="<?= $active === $key ? 'on' : '' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
        </nav>
        <div class="side-foot">
            <?php if (setting('mail_driver') === 'log'): ?>
                <span class="pill pill-amber" title="Emails are written to storage/outbox, not sent">Demo mode</span>
            <?php endif; ?>
            <div class="who"><?= h($user['name'] ?? '') ?></div>
            <a class="muted" href="logout.php">Sign out</a>
        </div>
    </aside>
    <main class="main">
        <header class="top">
            <h1><?= h($title) ?></h1>
            <?php if ($helpKey !== ''): ?>
                <a class="help-link" href="help.php#<?= h($helpKey) ?>">What is this? →</a>
            <?php endif; ?>
        </header>
        <div class="wrap">
            <?php foreach (take_flashes() as $f): ?>
                <div class="note note-<?= h($f['type']) ?>"><?= h($f['message']) ?></div>
            <?php endforeach; ?>
<?php }

function page_end(): void
{
    ?></div>
</main>
</div>
<script src="assets/app.js"></script>
</body>
</html><?php
}
