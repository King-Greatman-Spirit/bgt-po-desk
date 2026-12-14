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
                <input id="password" name="password" type="password" required autocomplete="current-password">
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
