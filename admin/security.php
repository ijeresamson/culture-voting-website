<?php
/**
 * CultureVote Admin - Security
 * Save as admin/security.php. Needs admin/admin-layout.php beside it.
 *
 * Password change (Current / New / Confirm) with these protections:
 *   - Five wrong current-password attempts in 15 minutes pause password
 *     changes for 15 minutes. Failed attempts (with the IP address) are
 *     recorded in admin_logs, so no schema change is needed.
 *   - The new password can't be the same as the current one.
 *   - Capped at 72 characters: bcrypt only reads the first 72 bytes, so a
 *     longer password would quietly be cut short and wouldn't mean what the
 *     person typed.
 *   - A successful change clears any saved "remember me" sign-in and
 *     regenerates this session's ID.
 *
 * Every request carries the page's CSRF token (read from the page's meta
 * tag). Without it the server refuses the change.
 *
 * Not included: two-factor authentication. The users table has no column to
 * store a 2FA secret or method yet.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

const PW_MAX_FAILS = 5;
const PW_LOCK_MINUTES = 15;
const PW_MAX_LENGTH = 72; // bcrypt ignores everything after 72 bytes

function is_strong_password(string $password): bool
{
    return strlen($password) >= 8
        && strlen($password) <= PW_MAX_LENGTH
        && preg_match('/[A-Z]/', $password)
        && preg_match('/[a-z]/', $password)
        && preg_match('/[0-9]/', $password)
        && preg_match('/[@$!%*?&]/', $password);
}

$clientIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

// ============================================================================
// ACTION (POST, JSON)
// ============================================================================
if ($isPost) {
    admin_api_guard();
    try {
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');
        $email = $admin['email'];

        // Paused after too many wrong current-password attempts
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM admin_logs
            WHERE action = 'Admin Password Failed' AND user_email = ?
              AND created_at >= NOW() - INTERVAL " . PW_LOCK_MINUTES . " MINUTE
        ");
        $stmt->execute([$email]);
        if ((int) $stmt->fetchColumn() >= PW_MAX_FAILS) {
            admin_fail('Too many incorrect attempts. Password changes are paused for ' . PW_LOCK_MINUTES . ' minutes.');
        }

        $stmt = $pdo->prepare('SELECT password FROM users WHERE id = ?');
        $stmt->execute([(int) $admin['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $errors = [];
        if (!$row || !password_verify($current, $row['password'])) {
            $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
                ->execute(['Admin Password Failed', "Wrong current password entered from IP $clientIp", $email]);
            $errors[] = 'Current password is incorrect.';
        }
        if (strlen($new) > PW_MAX_LENGTH) {
            $errors[] = 'New password can be at most ' . PW_MAX_LENGTH . ' characters long.';
        } elseif (!is_strong_password($new)) {
            $errors[] = 'New password must be at least 8 characters and include an uppercase letter, a lowercase letter, a number and a special character (@$!%*?&).';
        }
        if ($new !== '' && $new === $current) {
            $errors[] = 'New password must be different from your current password.';
        }
        if ($new !== $confirm) {
            $errors[] = 'New passwords do not match.';
        }

        if ($errors) {
            admin_json(['success' => false, 'errors' => $errors]);
        }

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET password = ?, remember_token = NULL, remember_expiry = NULL, updated_at = NOW() WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_BCRYPT), (int) $admin['id']]);
        $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
            ->execute(['Admin Password Changed', "Admin changed their own password from IP $clientIp; saved remember-me sign-ins cleared", $email]);
        $pdo->commit();

        session_regenerate_id(true);
        admin_json(['success' => true, 'message' => 'Password updated. Any saved "remember me" sign-in was cleared.']);
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('ADMIN PASSWORD CHANGE ERROR: ' . $e->getMessage());
        admin_fail('Something went wrong. Your password was not changed.', 500, admin_dev() ? ['debug' => $e->getMessage()] : []);
    }
}

// ============================================================================
// PAGE (GET)
// ============================================================================
$history = [];
$lastChange = null;
try {
    $stmt = $pdo->prepare("
        SELECT action, details, created_at FROM admin_logs
        WHERE user_email = ?
          AND (action LIKE 'Login%' OR action LIKE 'Admin Password%')
        ORDER BY created_at DESC, id DESC
        LIMIT 10
    ");
    $stmt->execute([$admin['email']]);
    $history = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT MAX(created_at) FROM admin_logs WHERE user_email = ? AND action = 'Admin Password Changed'");
    $stmt->execute([$admin['email']]);
    $ts = $stmt->fetchColumn();
    if ($ts) $lastChange = date('M j, Y H:i', strtotime($ts));
} catch (PDOException $e) {
    error_log('ADMIN SECURITY HISTORY ERROR: ' . $e->getMessage());
}

$userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120);

admin_header('Security', 'security', $admin);
?>
<div class="page-head">
    <div><h1>Security</h1><p>Manage your admin account password and review recent sign-in activity.</p></div>
</div>

<div id="pwMsg" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;"></div>

<div class="grid two">
    <div class="card">
        <div class="card-head"><h2>Change password</h2></div>
        <div class="card-body">
            <p class="muted" style="font-size:13px;margin:0 0 16px;">
                Last password change: <b><?php echo $lastChange ? h($lastChange) : 'none recorded'; ?></b>
            </p>
            <form id="passwordForm" novalidate style="display:grid;gap:16px;">
                <div class="field">
                    <label for="current_password">Current password</label>
                    <input class="input" type="password" id="current_password" autocomplete="current-password" style="width:100%;">
                </div>
                <div class="field">
                    <label for="new_password">New password</label>
                    <input class="input" type="password" id="new_password" autocomplete="new-password" maxlength="72" style="width:100%;">
                </div>
                <div class="field">
                    <label for="confirm_password">Confirm new password</label>
                    <input class="input" type="password" id="confirm_password" autocomplete="new-password" maxlength="72" style="width:100%;">
                    <div id="matchHint" class="muted" style="font-size:12px;margin-top:4px;"></div>
                </div>

                <ul id="rules" class="muted" style="font-size:12px;margin:0;padding-left:18px;line-height:1.7;list-style:none;">
                    <li data-rule="len">At least 8 characters</li>
                    <li data-rule="upper">An uppercase letter</li>
                    <li data-rule="lower">A lowercase letter</li>
                    <li data-rule="num">A number</li>
                    <li data-rule="special">A special character (@$!%*?&amp;)</li>
                </ul>

                <label style="font-size:13px;display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" id="showPw"> Show passwords
                </label>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary" id="saveBtn">Update password</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-head"><h2>Recent sign-in activity</h2></div>
        <div class="card-body">
            <p class="muted" style="font-size:12px;margin:0 0 14px;">
                This session: <b><?php echo h($clientIp); ?></b><?php echo $userAgent !== '' ? ' · ' . h($userAgent) : ''; ?>
            </p>
            <?php if (empty($history)): ?>
                <p class="muted" style="margin:0;">No recent activity recorded for this account.</p>
            <?php else: ?>
                <div class="list">
                    <?php foreach ($history as $row): ?>
                        <div class="list-item">
                            <b><?php echo h($row['action']); ?></b>
                            <div class="muted" style="font-size:12px;"><?php echo h($row['details'] ?? ''); ?></div>
                            <div class="muted" style="font-size:11px;"><?php echo h(date('M j, Y H:i', strtotime($row['created_at']))); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <p class="muted" style="font-size:12px;margin:14px 0 0;">
                If you don't recognise any of this activity, change your password and tell another administrator.
            </p>
        </div>
    </div>
</div>

<script>
(function () {
    var meta = document.querySelector('meta[name="csrf-token"]');
    var CSRF = meta ? meta.getAttribute('content') : '';

    var form = document.getElementById('passwordForm');
    var msgBox = document.getElementById('pwMsg');
    var btn = document.getElementById('saveBtn');
    var currentPw = document.getElementById('current_password');
    var newPw = document.getElementById('new_password');
    var confirmPw = document.getElementById('confirm_password');
    var matchHint = document.getElementById('matchHint');
    var showPw = document.getElementById('showPw');

    var checks = {
        len: function (p) { return p.length >= 8; },
        upper: function (p) { return /[A-Z]/.test(p); },
        lower: function (p) { return /[a-z]/.test(p); },
        num: function (p) { return /[0-9]/.test(p); },
        special: function (p) { return /[@$!%*?&]/.test(p); }
    };

    function showMsg(ok, text) {
        msgBox.style.display = 'block';
        msgBox.style.background = ok ? '#efe' : '#fee';
        msgBox.style.color = ok ? '#2b7a2b' : '#c00';
        msgBox.textContent = text;
        msgBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function updateRules() {
        var p = newPw.value;
        document.querySelectorAll('#rules li').forEach(function (li) {
            var met = p !== '' && checks[li.dataset.rule](p);
            li.style.color = met ? '#2b7a2b' : '';
            li.textContent = (met ? '✓ ' : '• ') + li.dataset.label;
        });
        if (confirmPw.value === '') {
            matchHint.textContent = '';
        } else if (confirmPw.value === p) {
            matchHint.textContent = '✓ Passwords match';
            matchHint.style.color = '#2b7a2b';
        } else {
            matchHint.textContent = 'Passwords do not match';
            matchHint.style.color = '#c00';
        }
    }

    function setVisible(visible) {
        [currentPw, newPw, confirmPw].forEach(function (input) {
            input.type = visible ? 'text' : 'password';
        });
        showPw.checked = visible;
    }

    // Remember each rule's wording, then add the tick or dot in front of it
    document.querySelectorAll('#rules li').forEach(function (li) {
        li.dataset.label = li.textContent.trim();
    });
    newPw.addEventListener('input', updateRules);
    confirmPw.addEventListener('input', updateRules);
    showPw.addEventListener('change', function () { setVisible(showPw.checked); });
    updateRules();

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        btn.disabled = true;
        btn.textContent = 'Updating...';

        try {
            var body = new URLSearchParams({
                csrf_token: CSRF,
                current_password: currentPw.value,
                new_password: newPw.value,
                confirm_password: confirmPw.value
            });
            var response = await fetch('security.php', { method: 'POST', credentials: 'same-origin', body: body });
            var raw = await response.text();
            var data;
            try {
                data = JSON.parse(raw);
            } catch (parseError) {
                console.error('Security response was not JSON (HTTP ' + response.status + '):', raw);
                throw new Error('The server sent an unexpected reply (HTTP ' + response.status + '). Check the PHP error log.');
            }

            if (data.success) {
                showMsg(true, data.message);
                form.reset();
                setVisible(false);
                updateRules();
                // Reload shortly so "Last password change" and the activity list refresh.
                setTimeout(function () { window.location.reload(); }, 2200);
            } else {
                showMsg(false, ((data.errors && data.errors[0]) || 'Failed to update password.') + (data.debug ? ' [' + data.debug + ']' : ''));
            }
        } catch (err) {
            console.error(err);
            showMsg(false, err.message || 'Server error. Your password was not changed.');
        }
        btn.disabled = false;
        btn.textContent = 'Update password';
    });
})();
</script>
<?php admin_footer(); ?>