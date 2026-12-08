<?php
/**
 * CultureVote - Security (voter portal)
 * Lives in front-end/, alongside dashboard.php etc.
 *
 * No template was given for this page, so it's built around what a
 * "Security" page in this app can actually do with the current schema:
 *  - Change password (verifies current password, enforces the same
 *    strength rules as registration)
 *  - Remember-me device control: shows whether a remember_token is set on
 *    this account and lets the user clear it (signs out any browser that
 *    was relying on "Remember me")
 */

$isApiRequest = ($_SERVER['REQUEST_METHOD'] === 'POST');

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', $isApiRequest ? 0 : 1);

require_once __DIR__ . '/config/db-config.php';

if (empty($_SESSION['user_id'])) {
    if ($isApiRequest) {
        header('Content-Type: application/json');
        http_response_code(401);
        echo json_encode(['success' => false, 'errors' => ['Please log in again.']]);
        exit;
    }
    header('Location: login.php');
    exit;
}

function h($str) { return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8'); }
function is_strong_password($password) {
    return preg_match('/[A-Z]/', $password)
        && preg_match('/[a-z]/', $password)
        && preg_match('/[0-9]/', $password)
        && preg_match('/[@$!%*?&]/', $password)
        && strlen($password) >= 8;
}

$userId = (int) $_SESSION['user_id'];

// ============================================================================
// API
// ============================================================================

if ($isApiRequest) {
    ob_start();
    try {
        $action = $_POST['action'] ?? '';
        $response = ['success' => false, 'errors' => ['Invalid action']];

        if ($action === 'change_password') {
            $current = $_POST['current_password'] ?? '';
            $new = $_POST['new_password'] ?? '';
            $confirm = $_POST['confirm_password'] ?? '';

            $errors = [];
            $stmt = $pdo->prepare('SELECT password FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $row = $stmt->fetch();

            if (!$row || !password_verify($current, $row['password'])) {
                $errors[] = 'Current password is incorrect';
            }
            if (!is_strong_password($new)) {
                $errors[] = 'New password must be at least 8 characters and include uppercase, lowercase, a number, and a special character';
            }
            if ($new !== $confirm) {
                $errors[] = 'New passwords do not match';
            }

            if (empty($errors)) {
                $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
                    ->execute([password_hash($new, PASSWORD_BCRYPT), $userId]);
                $response = ['success' => true, 'message' => 'Password updated successfully.'];
            } else {
                $response = ['success' => false, 'errors' => $errors];
            }
        } elseif ($action === 'clear_remember') {
            $pdo->prepare('UPDATE users SET remember_token = NULL, remember_expiry = NULL WHERE id = ?')
                ->execute([$userId]);
            if (isset($_COOKIE['remember_token'])) {
                setcookie('remember_token', '', time() - 3600, '/', '', false, true);
            }
            $response = ['success' => true, 'message' => 'Other devices have been signed out.'];
        }

        $buffered = ob_get_clean();
        if ($buffered !== '' && $buffered !== false) {
            error_log('STRAY OUTPUT during security action: ' . $buffered);
        }
        header('Content-Type: application/json');
        echo json_encode($response);
    } catch (Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        error_log('SECURITY ACTION ERROR: ' . $e->getMessage());
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'errors' => ['Something went wrong. Please try again.']]);
    }
    exit;
}

// ============================================================================
// PAGE DISPLAY
// ============================================================================

$stmt = $pdo->prepare('SELECT id, full_name, email, status, remember_token, remember_expiry, email_verified_at, created_at FROM users WHERE id = ?');
$stmt->execute([$userId]);
$currentUser = $stmt->fetch();

if (!$currentUser || $currentUser['status'] !== 'active') {
    session_unset();
    session_destroy();
    header('Location: login.php');
    exit;
}

$firstName = explode(' ', trim($currentUser['full_name']))[0];
$avatarInitial = strtoupper(substr(trim($currentUser['full_name']), 0, 1)) ?: 'U';
$hasRememberDevice = !empty($currentUser['remember_token']);

?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Security | CultureVote</title>
<link rel="stylesheet" href="./front-end/assets/css/style.css">
</head>
<body>
<aside class="sidebar">
    <div class="brand"><div class="mark">CV</div>CULTURE<b>VOTE</b></div>
    <div class="nav">
        <div class="nav-title">MAIN</div>
        <a href="dashboard.php">🏠 &nbsp;Dashboard</a>
        <a href="vote-now.php">🗳️ &nbsp;Vote Now</a>
        <a href="events.php">📅 &nbsp;Voting Events</a>
        <a href="categories.php">📂 &nbsp;Categories</a>
        <a href="results.php">🏆 &nbsp;Results</a>
        <div class="nav-title">MY VOTING</div>
        <a href="history.php">📋 &nbsp;Voting History</a>
        <a href="favorites.php">❤️ &nbsp;My Favorites</a>
        <div class="nav-title">ACCOUNT</div>
        <a href="notifications.php">🔔 &nbsp;Notifications</a>
        <a href="profile.php">👤 &nbsp;My Profile</a>
        <a class="active" href="security.php">🔐 &nbsp;Security</a>
        <div class="nav-title">SUPPORT</div>
        <a href="help.php">❓ &nbsp;Help & FAQ</a>
        <div class="nav-title">ACCOUNT</div>
        <a href="logout.php" data-confirm="Are you sure you want to logout?">🚪 &nbsp;Logout</a>
    </div>
</aside>
<main class="main">
    <header class="top">
        <div style="display:flex;align-items:center;gap:10px">
            <button class="bell mobile" style="display:none">☰</button>
            <div><div class="title">Security</div><div class="sub">CultureVote voter portal</div></div>
        </div>
        <div class="user">
            <button class="bell" onclick="location.href='notifications.php'">🔔</button>
            <a href="profile.php"><div class="avatar"><?php echo h($avatarInitial); ?></div></a>
            <span><b><?php echo h($firstName); ?></b><br><small class="muted">Voter account</small></span>
        </div>
    </header>

    <section class="content">
        <div class="head">
            <div><h1>Security</h1><p>Manage your password and signed-in devices.</p></div>
        </div>

        <div id="pwMsg" style="display:none; margin-bottom:16px; padding:12px 16px; border-radius:6px; font-size:13px;"></div>

        <div class="grid two">
            <div class="card">
                <div class="section">Change Password</div>
                <form id="passwordForm">
                    <div class="field">
                        <label>Current Password</label>
                        <input type="password" id="current_password" required autocomplete="current-password">
                    </div>
                    <div class="field">
                        <label>New Password</label>
                        <input type="password" id="new_password" required autocomplete="new-password">
                    </div>
                    <div class="field">
                        <label>Confirm New Password</label>
                        <input type="password" id="confirm_password" required autocomplete="new-password">
                    </div>
                    <small class="muted" style="display:block; margin:8px 0 16px;">At least 8 characters, with uppercase, lowercase, a number, and a special character (@$!%*?&amp;).</small>
                    <button type="submit" class="btn primary" id="pwSubmitBtn">Update Password</button>
                </form>
            </div>

            <div class="card">
                <div class="section">Account Info</div>
                <p class="small muted">Email</p>
                <p class="small"><?php echo h($currentUser['email']); ?> <?php echo !empty($currentUser['email_verified_at']) ? '· <span class="badge green">Verified</span>' : ''; ?></p>
                <p class="small muted" style="margin-top:14px;">Member since</p>
                <p class="small"><?php echo date('F j, Y', strtotime($currentUser['created_at'])); ?></p>

                <br>
                <div class="section">Remember Me</div>
                <?php if ($hasRememberDevice): ?>
                    <p class="small muted">A device is currently staying signed in via "Remember me".</p>
                    <button class="btn light" id="clearRememberBtn">Sign Out Other Devices</button>
                <?php else: ?>
                    <p class="small muted">No device is currently using "Remember me".</p>
                <?php endif; ?>
            </div>
        </div>
    </section>
</main>
</body>
<script>
const msgBox = document.getElementById('pwMsg');

function showMsg(success, text) {
    msgBox.style.display = 'block';
    msgBox.style.background = success ? '#efe' : '#fee';
    msgBox.style.color = success ? '#2b7a2b' : '#c00';
    msgBox.textContent = text;
}

document.getElementById('passwordForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('pwSubmitBtn');
    btn.disabled = true;
    btn.textContent = 'Updating...';

    try {
        const body = new URLSearchParams({
            action: 'change_password',
            current_password: document.getElementById('current_password').value,
            new_password: document.getElementById('new_password').value,
            confirm_password: document.getElementById('confirm_password').value
        });
        const response = await fetch('security.php', { method: 'POST', body });
        const raw = await response.text();
        const data = JSON.parse(raw);

        if (data.success) {
            showMsg(true, data.message);
            document.getElementById('passwordForm').reset();
        } else {
            showMsg(false, (data.errors && data.errors[0]) || 'Failed to update password.');
        }
    } catch (err) {
        console.error(err);
        showMsg(false, 'Server error. Please try again.');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Update Password';
    }
});

const clearBtn = document.getElementById('clearRememberBtn');
if (clearBtn) {
    clearBtn.addEventListener('click', async () => {
        clearBtn.disabled = true;
        try {
            const body = new URLSearchParams({ action: 'clear_remember' });
            const response = await fetch('security.php', { method: 'POST', body });
            const raw = await response.text();
            const data = JSON.parse(raw);
            if (data.success) {
                showMsg(true, data.message);
                clearBtn.remove();
            }
        } catch (err) {
            console.error(err);
            showMsg(false, 'Server error. Please try again.');
            clearBtn.disabled = false;
        }
    });
}
</script>
<script src="./fornt-end/assets/js/app.js"></script>
</html>