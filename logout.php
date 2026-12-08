<?php
/**
 * CultureVote - Logout
 *
 * Important features beyond just clearing $_SESSION:
 *  1. Clears the "remember me" cookie in the browser AND invalidates its
 *     token in the database - just destroying the session would leave a
 *     valid remember_token sitting in the users table that could still log
 *     the browser back in automatically.
 *  2. Logs the logout to admin_logs for an audit trail, same as login
 *     attempts and registrations already are.
 *  3. Session data is read BEFORE destroying it, and the DB update happens
 *     before the session is torn down, so we don't lose track of who is
 *     logging out partway through.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';

$userId = $_SESSION['user_id'] ?? null;
$userEmail = $_SESSION['user_email'] ?? null;

try {
    if ($userId) {
        // Invalidate any remember-me token tied to this account.
        $pdo->prepare('UPDATE users SET remember_token = NULL, remember_expiry = NULL WHERE id = ?')
            ->execute([$userId]);
    }

    if ($userEmail) {
        $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
            ->execute(['Logout', 'User logged out', $userEmail]);
    }
} catch (Throwable $e) {
    // Don't block logout on a logging/cleanup failure - just record it.
    error_log('LOGOUT CLEANUP ERROR: ' . $e->getMessage());
}

// Clear the remember-me cookie in the browser regardless of whether a
// session existed, in case it's the only thing lingering.
if (isset($_COOKIE['remember_token'])) {
    setcookie('remember_token', '', time() - 3600, '/', '', false, true);
}

// Tear down the session completely.
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_unset();
session_destroy();

header('Location: login.php?logged_out=1');
exit;