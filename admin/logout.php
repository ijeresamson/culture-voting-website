<?php
/**
 * CultureVote Admin - Logout
 * Lives in admin/ (saved here as admin-logout.php).
 *
 * Same real cleanup as front-end/logout.php:
 *  1. Clears the "remember me" cookie AND invalidates its token in the
 *     database - destroying the session alone would leave a valid
 *     remember_token sitting in users that could log the browser back in.
 *  2. Logs the logout to admin_logs for an audit trail.
 *  3. Reads session data before destroying it, so we don't lose track of
 *     who's logging out partway through.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';

$userId = $_SESSION['user_id'] ?? null;
$userEmail = $_SESSION['user_email'] ?? null;

try {
    if ($userId) {
        $pdo->prepare('UPDATE users SET remember_token = NULL, remember_expiry = NULL WHERE id = ?')
            ->execute([$userId]);
    }
    if ($userEmail) {
        $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
            ->execute(['Admin Logout', 'Admin logged out', $userEmail]);
    }
} catch (Throwable $e) {
    error_log('ADMIN LOGOUT CLEANUP ERROR: ' . $e->getMessage());
}

if (isset($_COOKIE['remember_token'])) {
    setcookie('remember_token', '', time() - 3600, '/', '', false, true);
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_unset();
session_destroy();

header('Location: ../login.php?logged_out=1');
exit;