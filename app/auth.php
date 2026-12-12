<?php
declare(strict_types=1);

/**
 * Authentication + access control.
 */

function current_user(): ?array
{
    static $user = null;

    if ($user !== null) {
        return $user;
    }
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $stmt = getDB()->prepare('SELECT id, name, email FROM users WHERE id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch() ?: null;

    if ($user === null) {
        unset($_SESSION['user_id']);
    }
    return $user;
}

function attempt_login(string $email, string $password): bool
{
    $stmt = getDB()->prepare('SELECT id, password_hash FROM users WHERE email = ?');
    $stmt->execute([strtolower(trim($email))]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($password, $row['password_hash'])) {
        return false;
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $row['id'];
    return true;
}

function logout(): void
{
    $_SESSION = [];
    session_destroy();
}

function require_login(): void
{
    if (current_user() === null) {
        $_SESSION['next'] = $_SERVER['REQUEST_URI'] ?? 'index.php';
        redirect('login.php');
    }
}
