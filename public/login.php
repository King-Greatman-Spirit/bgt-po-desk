<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

if (current_user() !== null) {
    redirect('index.php');
}

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (attempt_login((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''))) {
        $next = $_SESSION['next'] ?? 'index.php';
        unset($_SESSION['next']);
        redirect(is_string($next) && str_starts_with($next, '/') ? $next : 'index.php');
    }
    $error = 'That email and password do not match an account.';
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in · BGT PO Desk</title>
<link rel="icon" href="assets/bgt-logo.png">
<link rel="stylesheet" href="assets/app.css">
<script src="assets/app.js" defer></script>
</head>
<body class="login">
    <div class="panel">
        <img src="assets/bgt-logo.png" alt="BGT">
        <h1>PO Desk</h1>
        <div class="sub">Purchase order distribution &amp; delivery records</div>

        <?php if ($error): ?>
            <div class="note note-error"><?= h($error) ?></div>
        <?php endif; ?>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <div class="field">
                <label for="email">Work email</label>
                <input id="email" name="email" type="email" required autofocus
                       value="<?= h($_POST['email'] ?? '') ?>" autocomplete="username">
            </div>
            <div class="field">
                <label for="password">Password</label>
                <span class="password-wrap">
                    <input id="password" name="password" type="password" required autocomplete="current-password">
                    <button class="password-toggle" type="button"
                            data-password-toggle="password"
                            aria-controls="password" aria-pressed="false"
                            aria-label="Show password" title="Show password">
                        <svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                             stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                        <svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                             stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden>
                            <path d="M3 3l18 18"/>
                            <path d="M10.6 10.6a3 3 0 0 0 4.2 4.2"/>
                            <path d="M9.9 5.2A10.6 10.6 0 0 1 12 5c6.4 0 10 7 10 7a17.8 17.8 0 0 1-3.2 4.1"/>
                            <path d="M6.6 6.6C4 8.2 2 12 2 12s3.6 7 10 7a10.7 10.7 0 0 0 4.1-.8"/>
                        </svg>
                    </button>
                </span>
            </div>
            <button class="btn btn-primary" type="submit">Sign in</button>
        </form>

        <?php if (setting('demo_hint', '1') === '1'): ?>
            <div class="demo-creds">
                <strong>Demo account</strong><br>
                admin@bgt.local<br>
                BgtDemo!2026
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
