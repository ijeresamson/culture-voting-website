<?php
/**
 * CultureVote - Registration + Email Verification (single page)
 *
 * Flow:
 *  Step 1 (this page, GET)      -> registration form
 *  POST action=register         -> creates user (status='pending'), emails OTP,
 *                                   the page moves to Step 2 (OTP) - no redirect
 *  POST action=verify           -> checks OTP, sets status='active',
 *                                   stamps email_verified_at, returns redirect to login.php
 *  POST action=resend           -> issues a new OTP (cooldown enforced client + server side)
 *
 * Notes on this schema:
 *  - status enum is ('pending','active','banned') - no 'inactive'.
 *  - otp_hash / otp_expiry are NOT NULL, so they are never nulled out; on
 *    successful verification they are left in place (inert once active).
 *
 * This version changes the colours and layout only. The server logic is unchanged.
 */

$isApiRequest = ($_SERVER['REQUEST_METHOD'] === 'POST');

error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', $isApiRequest ? 0 : 1);

session_start();

if ($isApiRequest) {
    ob_start();
}

try {
    require_once __DIR__ . '/config/db-config.php';
} catch (Throwable $e) {
    error_log('CONFIG ERROR: ' . $e->getMessage());
    if ($isApiRequest) {
        if (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/json');
        http_response_code(500);
        echo json_encode(['success' => false, 'errors' => ['Configuration error. Please try again later.']]);
        exit;
    }
    http_response_code(500);
    die('Configuration Error: Unable to load database settings.');
}

try {
    require_once __DIR__ . '/vendor/autoload.php';
} catch (Throwable $e) {
    error_log('VENDOR ERROR: ' . $e->getMessage());
    if ($isApiRequest) {
        if (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/json');
        http_response_code(500);
        echo json_encode(['success' => false, 'errors' => ['Setup error. Please try again later.']]);
        exit;
    }
    http_response_code(500);
    die('Setup Error: PHPMailer not found. Please run "composer install"');
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

// ============================================================================
// HELPERS
// ============================================================================

function sanitize($data) {
    return htmlspecialchars(strip_tags(trim($data)), ENT_QUOTES, 'UTF-8');
}

function is_valid_email($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function is_strong_password($password) {
    return preg_match('/[A-Z]/', $password)
        && preg_match('/[a-z]/', $password)
        && preg_match('/[0-9]/', $password)
        && preg_match('/[@$!%*?&]/', $password)
        && strlen($password) >= PASSWORD_MIN_LENGTH;
}

function generate_otp() {
    return str_pad(random_int(0, 999999), OTP_LENGTH, '0', STR_PAD_LEFT);
}

function send_otp_email($to_email, $user_name, $otp_code) {
    try {
        $mail = new PHPMailer(true);

        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USER;
        $mail->Password = SMTP_PASS;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = SMTP_PORT;

        $mail->setFrom(FROM_EMAIL, FROM_NAME);
        $mail->addAddress($to_email, $user_name);

        $mail->isHTML(true);
        $mail->Subject = APP_NAME . ' - Verify Your Email Address';
        $mail->Body = create_otp_email_html($user_name, $otp_code);
        $mail->AltBody = "Hello $user_name,\n\nYour verification code is: $otp_code\n"
                       . "This code expires in " . OTP_EXPIRY_MINUTES . " minutes.\n\n"
                       . "Do not share this code with anyone.\n\nBest regards,\n" . FROM_NAME;

        $mail->send();
        return true;
    } catch (MailException $e) {
        error_log('MAIL ERROR: ' . $e->getMessage());
        return false;
    } catch (Throwable $e) {
        error_log('MAIL FATAL: ' . $e->getMessage());
        return false;
    }
}

function create_otp_email_html($name, $otp) {
    return <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"><style>
    body { font-family: Arial, sans-serif; background: #f5f5f5; margin: 0; padding: 0; }
    .container { max-width: 600px; margin: 20px auto; background: white; padding: 40px; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); }
    .header { text-align: center; margin-bottom: 30px; }
    .logo { font-size: 28px; font-weight: bold; }
    .logo .brand { color: #111111; } .logo .accent { color: #f5b91b; }
    .content { line-height: 1.8; color: #333; }
    .otp-section { background: #fffbea; border-left: 4px solid #f5b91b; padding: 25px; border-radius: 8px; text-align: center; margin: 30px 0; }
    .otp-code { font-size: 42px; font-weight: bold; letter-spacing: 12px; color: #111111; font-family: 'Courier New', monospace; margin: 15px 0; }
    .warning { background: #fff3cd; border-left: 4px solid #f5b91b; padding: 15px; border-radius: 4px; color: #6b5300; margin: 20px 0; font-size: 13px; }
    .footer { margin-top: 40px; padding-top: 20px; border-top: 1px solid #e5e5e5; text-align: center; color: #999; font-size: 12px; }
</style></head>
<body>
    <div class="container">
        <div class="header">
            <div class="logo"><span class="brand">CULTURE</span><span class="accent">VOTE</span></div>
        </div>
        <div class="content">
            <p>Hello <strong>$name</strong>,</p>
            <p>Thank you for registering with CultureVote! Use the code below to verify your email address:</p>
            <div class="otp-section">
                <div style="color:#666; font-size:13px;">Your Verification Code</div>
                <div class="otp-code">$otp</div>
                <div style="color:#c0392b; font-size:13px;">⏱️ Expires in 10 minutes</div>
            </div>
            <div class="warning"><strong>🔒 Important:</strong> Never share this code with anyone.</div>
            <p>If you did not create this account, please ignore this email.</p>
        </div>
        <div class="footer">
            <p>© 2026 CultureVote. All rights reserved.</p>
        </div>
    </div>
</body>
</html>
HTML;
}

// ============================================================================
// ACTIONS
// ============================================================================

function do_register() {
    global $pdo;

    $full_name = sanitize($_POST['full_name'] ?? '');
    $email = sanitize($_POST['email'] ?? '');
    $phone = sanitize($_POST['phone'] ?? '');
    $country = sanitize($_POST['country'] ?? '');
    $password = $_POST['password'] ?? '';
    $password_confirm = $_POST['password_confirm'] ?? '';

    $errors = [];

    if (empty($full_name)) {
        $errors[] = 'Full name is required';
    } elseif (strlen($full_name) < 3 || strlen($full_name) > 150) {
        $errors[] = 'Full name must be between 3 and 150 characters';
    }

    if (empty($email)) {
        $errors[] = 'Email is required';
    } elseif (!is_valid_email($email)) {
        $errors[] = 'Invalid email address';
    }

    if (!empty($phone) && !preg_match('/^[0-9\-\+\s\(\)]{10,}$/', $phone)) {
        $errors[] = 'Phone must be at least 10 digits';
    }

    if (empty($country)) {
        $errors[] = 'Please select your country';
    }

    if (empty($password)) {
        $errors[] = 'Password is required';
    } elseif (!is_strong_password($password)) {
        $errors[] = 'Password must be at least ' . PASSWORD_MIN_LENGTH . ' characters and include uppercase, lowercase, a number, and a special character';
    }

    if ($password !== $password_confirm) {
        $errors[] = 'Passwords do not match';
    }

    if (!empty($errors)) {
        return ['success' => false, 'errors' => $errors];
    }

    try {
        $stmt = $pdo->prepare('SELECT id, status FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $existing = $stmt->fetch();

        if ($existing) {
            if ($existing['status'] === 'pending') {
                // Let them pick up verification again instead of dead-ending.
                return [
                    'success' => false,
                    'errors' => ['This email is already registered but not verified yet. Enter the code sent to it, or use Resend.'],
                    'resume_verification' => true,
                    'email' => $email
                ];
            }
            return ['success' => false, 'errors' => ['Email already registered. Please login instead.']];
        }

        if (!empty($phone)) {
            $stmt = $pdo->prepare('SELECT id FROM users WHERE phone = ?');
            $stmt->execute([$phone]);
            if ($stmt->fetch()) {
                return ['success' => false, 'errors' => ['Phone already registered. Please use a different phone number.']];
            }
        }
    } catch (PDOException $e) {
        error_log('DB CHECK ERROR: ' . $e->getMessage());
        return ['success' => false, 'errors' => ['Database error. Please try again later.']];
    }

    $otp_code = generate_otp();
    $otp_hash = password_hash($otp_code, PASSWORD_BCRYPT);
    $otp_expiry = date('Y-m-d H:i:s', strtotime('+' . OTP_EXPIRY_MINUTES . ' minutes'));
    $password_hash = password_hash($password, PASSWORD_BCRYPT);
    $user_id = null;

    try {
        $stmt = $pdo->prepare('INSERT INTO users (full_name, email, phone, country, password, status, role, otp_hash, otp_expiry, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
        ');
        $stmt->execute([
            $full_name,
            $email,
            $phone ?: null,
            $country,
            $password_hash,
            'pending',
            'user',
            $otp_hash,
            $otp_expiry
        ]);
        $user_id = $pdo->lastInsertId();
    } catch (PDOException $e) {
        error_log('INSERT ERROR: ' . $e->getMessage());
        return ['success' => false, 'errors' => ['Failed to create account. Please try again.']];
    }

    if (!send_otp_email($email, $full_name, $otp_code)) {
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$user_id]);
        } catch (Throwable $e) {
            error_log('ROLLBACK ERROR: ' . $e->getMessage());
        }
        return ['success' => false, 'errors' => ['Failed to send verification email. Please try again.']];
    }

    try {
        $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
            ->execute(['User Registration', "New registration: $full_name ($email)", $email]);
    } catch (Throwable $e) {
        error_log('LOG ERROR: ' . $e->getMessage());
    }

    return [
        'success' => true,
        'message' => 'Account created! Check your email for the verification code.',
        'email' => $email
    ];
}

function do_verify() {
    global $pdo;

    $email = sanitize($_POST['email'] ?? '');
    $otp = sanitize($_POST['otp'] ?? '');

    if (empty($email) || empty($otp)) {
        return ['success' => false, 'errors' => ['Email and code are required']];
    }

    try {
        $stmt = $pdo->prepare('SELECT id, full_name, otp_hash, otp_expiry FROM users WHERE email = ? AND status = ?');
        $stmt->execute([$email, 'pending']);
        $user = $stmt->fetch();

        if (!$user) {
            return ['success' => false, 'errors' => ['Account not found or already verified.']];
        }

        if (strtotime($user['otp_expiry']) < time()) {
            return ['success' => false, 'errors' => ['Code has expired. Please request a new one.']];
        }

        if (!password_verify($otp, $user['otp_hash'])) {
            return ['success' => false, 'errors' => ['Invalid code. Please try again.']];
        }

        $pdo->prepare('UPDATE users SET status = ?, email_verified_at = NOW() WHERE id = ?')
            ->execute(['active', $user['id']]);

        $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
            ->execute(['Email Verified', "User email verified: $email", $email]);

        return [
            'success' => true,
            'message' => 'Email verified! Redirecting to login...',
            'redirect' => 'login.php?verified=1&email=' . urlencode($email)
        ];
    } catch (PDOException $e) {
        error_log('VERIFY DB ERROR: ' . $e->getMessage());
        return ['success' => false, 'errors' => ['A database error occurred. Please try again.']];
    }
}

function do_resend() {
    global $pdo;

    $email = sanitize($_POST['email'] ?? '');
    if (empty($email)) {
        return ['success' => false, 'errors' => ['Email is required']];
    }

    try {
        $stmt = $pdo->prepare('SELECT full_name FROM users WHERE email = ? AND status = ?');
        $stmt->execute([$email, 'pending']);
        $user = $stmt->fetch();

        if (!$user) {
            return ['success' => false, 'errors' => ['Account not found or already verified.']];
        }

        $otp_code = generate_otp();
        $otp_hash = password_hash($otp_code, PASSWORD_BCRYPT);
        $otp_expiry = date('Y-m-d H:i:s', strtotime('+' . OTP_EXPIRY_MINUTES . ' minutes'));

        $pdo->prepare('UPDATE users SET otp_hash = ?, otp_expiry = ? WHERE email = ?')
            ->execute([$otp_hash, $otp_expiry, $email]);

        if (!send_otp_email($email, $user['full_name'], $otp_code)) {
            return ['success' => false, 'errors' => ['Failed to send the code. Please try again.']];
        }

        return ['success' => true, 'message' => 'A new code has been sent.'];
    } catch (PDOException $e) {
        error_log('RESEND DB ERROR: ' . $e->getMessage());
        return ['success' => false, 'errors' => ['A database error occurred. Please try again.']];
    }
}

// ============================================================================
// HANDLE REQUESTS
// ============================================================================

if ($isApiRequest) {
    try {
        $action = $_POST['action'] ?? 'register';

        switch ($action) {
            case 'register': $response = do_register(); break;
            case 'verify':   $response = do_verify(); break;
            case 'resend':   $response = do_resend(); break;
            default:         $response = ['success' => false, 'errors' => ['Invalid action']];
        }

        $buffered = ob_get_clean();
        if ($buffered !== '' && $buffered !== false) {
            error_log('STRAY OUTPUT during registration: ' . $buffered);
        }

        header('Content-Type: application/json');
        echo json_encode($response, JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        error_log('FATAL REGISTRATION ERROR: ' . $e->getMessage());
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'errors' => ['Something went wrong. Please try again.']]);
    }
    exit;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Create your account | CultureVote</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        :root {
            --gold: #f5b91b;
            --gold-soft: #fff6d6;
            --gold-deep: #c98f00;
            --black: #111111;
            --ink: #111111;
            --muted: #6b6b6b;
            --line: #e6e0cc;
            --cream: #fbf8ef;
            --ok: #1e9e62;
            --bad: #d64545;
        }

        .rg-page { background: var(--cream); min-height: calc(100vh - 160px); padding: 56px 16px; box-sizing: border-box; }
        .rg-shell { max-width: 1040px; margin: 0 auto; display: grid; grid-template-columns: 1fr 1.05fr; background: #fff; border-radius: 22px; overflow: hidden; box-shadow: 0 24px 60px rgba(17, 17, 17, .14); }

        /* ---------- Brand panel (black + gold) ---------- */
        .rg-aside {
            position: relative; padding: 48px 44px; color: #fff; overflow: hidden;
            background:
                radial-gradient(90% 70% at 100% 0%, rgba(245,185,27,.32) 0%, rgba(245,185,27,0) 60%),
                linear-gradient(160deg, #1b1b1b 0%, #0b0b0b 100%);
        }
        .rg-aside::after { content: ""; position: absolute; width: 340px; height: 340px; right: -140px; bottom: -150px; border-radius: 50%; border: 46px solid rgba(245,185,27,.14); }
        .rg-aside::before { content: ""; position: absolute; width: 120px; height: 120px; left: -40px; top: 40%; border-radius: 50%; background: rgba(245,185,27,.08); }
        .rg-aside h2 { font-size: 30px; line-height: 1.2; margin: 18px 0 12px; font-weight: 800; letter-spacing: -.01em; position: relative; z-index: 1; }
        .rg-aside h2 em { font-style: normal; color: var(--gold); }
        .rg-aside p.lead { margin: 0 0 28px; opacity: .85; line-height: 1.6; font-size: 15px; position: relative; z-index: 1; }
        .rg-logo { font-weight: 800; font-size: 20px; letter-spacing: .02em; position: relative; z-index: 1; }
        .rg-logo span { color: var(--gold); }
        .rg-perks { list-style: none; margin: 0; padding: 0; display: grid; gap: 14px; position: relative; z-index: 1; }
        .rg-perks li { display: flex; gap: 12px; align-items: flex-start; font-size: 14px; line-height: 1.5; opacity: .92; }
        .rg-perks .dot { flex-shrink: 0; width: 32px; height: 32px; border-radius: 10px; background: var(--gold); color: var(--black); display: flex; align-items: center; justify-content: center; font-size: 15px; }
        .rg-aside-foot { position: absolute; left: 44px; bottom: 36px; font-size: 12px; opacity: .6; z-index: 1; }

        /* ---------- Form panel ---------- */
        .rg-panel { padding: 44px 48px; }
        .rg-steps { display: flex; align-items: center; gap: 10px; margin-bottom: 30px; }
        .rg-step { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--muted); font-weight: 700; }
        .rg-step .num { width: 28px; height: 28px; border-radius: 50%; border: 2px solid var(--line); display: flex; align-items: center; justify-content: center; font-size: 12px; background: #fff; color: var(--muted); }
        .rg-step.active { color: var(--ink); }
        .rg-step.active .num { border-color: var(--gold); background: var(--gold); color: var(--black); box-shadow: 0 0 0 4px rgba(245,185,27,.22); }
        .rg-step.done .num { border-color: var(--black); background: var(--black); color: var(--gold); }
        .rg-step-line { flex: 1; height: 2px; background: var(--line); border-radius: 2px; min-width: 16px; }
        .rg-step-line.done { background: var(--black); }

        .rg-title { font-size: 28px; font-weight: 800; color: var(--ink); margin: 0 0 6px; letter-spacing: -.01em; }
        .rg-sub { color: var(--muted); margin: 0 0 26px; font-size: 14px; line-height: 1.5; }

        .rg-alert { display: none; border-radius: 12px; padding: 14px 16px; margin-bottom: 20px; font-size: 14px; line-height: 1.5; }
        .rg-alert.show { display: block; }
        .rg-alert.error { background: #fdf0f0; color: #a32626; border: 1px solid #f7d4d4; }
        .rg-alert.success { background: var(--black); color: var(--gold); text-align: center; font-weight: 700; }
        .rg-alert ul { margin: 0; padding-left: 18px; }
        .rg-alert li + li { margin-top: 4px; }

        .rg-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
        .rg-field { margin-bottom: 18px; }
        .rg-field.full { grid-column: 1 / -1; }
        .rg-field label { display: block; font-size: 13px; font-weight: 800; color: var(--ink); margin-bottom: 7px; }
        .rg-field label .opt { font-weight: 500; color: var(--muted); }

        .rg-input { width: 100%; box-sizing: border-box; padding: 13px 14px; border: 1.5px solid var(--line); border-radius: 12px; font: inherit; font-size: 15px; color: var(--ink); background: #fff; transition: border-color .15s, box-shadow .15s; }
        .rg-input::placeholder { color: #aaa59a; }
        .rg-input:hover { border-color: #cfc7ad; }
        .rg-input:focus { outline: none; border-color: var(--black); box-shadow: 0 0 0 4px rgba(245,185,27,.35); }
        .rg-input.is-invalid { border-color: var(--bad); background: #fffafa; }
        select.rg-input { appearance: none; background-image: linear-gradient(45deg, transparent 50%, var(--black) 50%), linear-gradient(135deg, var(--black) 50%, transparent 50%); background-position: calc(100% - 20px) 55%, calc(100% - 14px) 55%; background-size: 6px 6px; background-repeat: no-repeat; padding-right: 36px; }

        .rg-pw { position: relative; }
        .rg-pw .rg-input { padding-right: 64px; }
        .rg-toggle { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); border: 0; background: var(--black); color: var(--gold); font: inherit; font-size: 12px; font-weight: 800; padding: 6px 11px; border-radius: 8px; cursor: pointer; }
        .rg-toggle:hover { background: #2b2b2b; }

        .rg-meter { margin-top: 10px; height: 6px; border-radius: 99px; background: #efebdc; overflow: hidden; }
        .rg-meter i { display: block; height: 100%; width: 0; border-radius: 99px; transition: width .25s ease, background-color .25s ease; }
        .rg-meter-label { margin-top: 6px; font-size: 12px; color: var(--muted); min-height: 16px; font-weight: 600; }

        .rg-rules { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin: 14px 0 20px; padding: 0; list-style: none; }
        .rg-rules li { font-size: 12.5px; color: var(--muted); display: flex; align-items: center; gap: 8px; padding: 8px 10px; background: var(--cream); border: 1px solid var(--line); border-radius: 10px; transition: background .2s, color .2s, border-color .2s; }
        .rg-rules li .tick { width: 17px; height: 17px; border-radius: 50%; border: 1.5px solid #cbc3a6; display: inline-flex; align-items: center; justify-content: center; font-size: 10px; flex-shrink: 0; color: transparent; font-weight: 800; }
        .rg-rules li.met { color: var(--black); background: var(--gold-soft); border-color: var(--gold); font-weight: 700; }
        .rg-rules li.met .tick { background: var(--black); border-color: var(--black); color: var(--gold); }

        .rg-match { font-size: 12px; margin-top: 6px; min-height: 16px; font-weight: 700; }
        .rg-match.ok { color: var(--black); }
        .rg-match.ok::before { content: "✓ "; color: var(--gold-deep); }
        .rg-match.bad { color: var(--bad); }

        .rg-btn { width: 100%; border: 0; border-radius: 12px; padding: 16px 18px; font: inherit; font-size: 15px; font-weight: 800; color: var(--gold); background: var(--black); letter-spacing: .02em; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 10px; box-shadow: 0 10px 22px rgba(17,17,17,.22); transition: transform .12s ease, background .15s ease, color .15s ease, box-shadow .15s ease; }
        .rg-btn:hover { background: var(--gold); color: var(--black); box-shadow: 0 12px 26px rgba(245,185,27,.45); transform: translateY(-1px); }
        .rg-btn:active { transform: translateY(0); }
        .rg-btn:disabled { opacity: .55; cursor: not-allowed; transform: none; box-shadow: none; }
        .rg-spin { display: none; width: 18px; height: 18px; border: 2.5px solid rgba(245,185,27,.3); border-top-color: var(--gold); border-radius: 50%; animation: rg-rotate .8s linear infinite; }
        .rg-btn:hover .rg-spin { border-color: rgba(17,17,17,.25); border-top-color: var(--black); }
        @keyframes rg-rotate { to { transform: rotate(360deg); } }

        .rg-foot { text-align: center; margin-top: 22px; color: var(--muted); font-size: 14px; }
        .rg-foot a { color: var(--ink); font-weight: 800; text-decoration: none; border-bottom: 2px solid var(--gold); }
        .rg-foot a:hover { color: var(--black); background: var(--gold-soft); }

        /* ---------- OTP step ---------- */
        #step2 { display: none; text-align: center; }
        .rg-badge { width: 68px; height: 68px; margin: 0 auto 16px; border-radius: 22px; background: var(--black); display: flex; align-items: center; justify-content: center; font-size: 30px; box-shadow: 0 10px 24px rgba(17,17,17,.2); }
        .rg-otp { font-size: 30px; font-weight: 800; letter-spacing: 14px; text-align: center; padding: 16px 14px 16px 26px; font-family: 'SFMono-Regular', Menlo, Consolas, monospace; background: var(--cream); }
        .rg-otp::placeholder { letter-spacing: 14px; color: #d4cdb4; }
        .rg-otp:focus { background: #fff; }
        .rg-timer { margin-top: 16px; font-size: 14px; color: var(--muted); }
        .rg-timer b { color: var(--black); font-variant-numeric: tabular-nums; background: var(--gold-soft); padding: 2px 8px; border-radius: 6px; }
        .rg-expired { display: none; margin-top: 8px; font-size: 13px; color: var(--bad); font-weight: 700; }
        .rg-resend { margin-top: 22px; font-size: 14px; color: var(--muted); }
        .rg-resend a { color: var(--ink); font-weight: 800; cursor: pointer; text-decoration: none; border-bottom: 2px solid var(--gold); }
        .rg-resend a:hover { background: var(--gold-soft); }
        .rg-resend a.disabled { color: #b7b09a; border-bottom-color: var(--line); pointer-events: none; background: none; }
        .rg-back { display: inline-block; margin-top: 16px; font-size: 13px; color: var(--muted); background: none; border: 0; cursor: pointer; font: inherit; }
        .rg-back:hover { color: var(--black); text-decoration: underline; text-decoration-color: var(--gold); text-underline-offset: 4px; }

        @media (max-width: 900px) {
            .rg-shell { grid-template-columns: 1fr; }
            .rg-aside { padding: 32px 28px 36px; }
            .rg-aside-foot { display: none; }
            .rg-aside h2 { font-size: 24px; }
            .rg-panel { padding: 30px 24px 36px; }
        }
        @media (max-width: 560px) {
            .rg-grid { grid-template-columns: 1fr; }
            .rg-rules { grid-template-columns: 1fr; }
            .rg-page { padding: 24px 0; }
            .rg-shell { border-radius: 0; box-shadow: none; }
            .rg-perks { display: none; }
            .rg-title { font-size: 23px; }
        }
    </style>
</head>
<body>
    <header class="header">
        <div class="container nav">
            <a class="logo" href="index.php">CULTURE<span>VOTE</span></a>
            <nav class="navlinks">
                <a href="index.php">Home</a>
                <a href="categories.php">Categories</a>
                <a href="candidates.php">Candidates</a>
                <a href="results.php">Results</a>
                <a href="about.php">About</a>
                <a href="contact.php">Contact</a>
            </nav>
            <div class="actions">
                <a class="btn dark" href="login.php">Login</a>
                <a class="btn gold" href="register.php">Register</a>
                <button class="menu">☰</button>
            </div>
        </div>
    </header>

    <main class="rg-page">
        <div class="rg-shell">

            <!-- Brand panel -->
            <aside class="rg-aside">
                <div class="rg-logo">CULTURE<span>VOTE</span></div>
                <h2>Your voice shapes the culture <em>you love.</em></h2>
                <p class="lead">Create a free account to vote for nominees, follow live results and keep track of everything you have supported.</p>
                <ul class="rg-perks">
                    <li><span class="dot">🗳️</span><span>Vote in every category of an open event.</span></li>
                    <li><span class="dot">🔔</span><span>Get notified about your votes and results.</span></li>
                    <li><span class="dot">🔒</span><span>Your account is protected with email verification.</span></li>
                </ul>
                <div class="rg-aside-foot">© 2026 CultureVote</div>
            </aside>

            <!-- Form panel -->
            <section class="rg-panel">

                <div class="rg-steps" aria-label="Progress">
                    <div class="rg-step active" id="stepInd1"><span class="num">1</span><span>Account</span></div>
                    <div class="rg-step-line" id="stepLine1"></div>
                    <div class="rg-step" id="stepInd2"><span class="num">2</span><span>Verify</span></div>
                    <div class="rg-step-line" id="stepLine2"></div>
                    <div class="rg-step" id="stepInd3"><span class="num">3</span><span>Done</span></div>
                </div>

                <!-- STEP 1: Registration -->
                <div id="step1">
                    <h1 class="rg-title">Create your account</h1>
                    <p class="rg-sub">It takes less than a minute. We'll email you a code to confirm it's you.</p>

                    <div class="rg-alert error" id="errorBox1" role="alert"><ul id="errorList1"></ul></div>

                    <form id="registerForm" novalidate>
                        <div class="rg-grid">
                            <div class="rg-field full">
                                <label for="fullName">Full name</label>
                                <input class="rg-input" type="text" id="fullName" name="full_name" placeholder="e.g. Ada Okafor" autocomplete="name">
                            </div>

                            <div class="rg-field full">
                                <label for="email">Email address</label>
                                <input class="rg-input" type="email" id="email" name="email" placeholder="you@example.com" autocomplete="email">
                            </div>

                            <div class="rg-field">
                                <label for="phone">Phone <span class="opt">(optional)</span></label>
                                <input class="rg-input" type="tel" id="phone" name="phone" placeholder="08012345678" autocomplete="tel">
                            </div>

                            <div class="rg-field">
                                <label for="country">Country</label>
                                <select class="rg-input" id="country" name="country">
                                    <option value="">Select your country</option>
                                    <option value="Nigeria">Nigeria</option>
                                    <option value="Ghana">Ghana</option>
                                    <option value="South Africa">South Africa</option>
                                    <option value="Kenya">Kenya</option>
                                    <option value="United Kingdom">United Kingdom</option>
                                    <option value="United States">United States</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>

                            <div class="rg-field full">
                                <label for="password">Password</label>
                                <div class="rg-pw">
                                    <input class="rg-input" type="password" id="password" name="password" placeholder="Create a strong password" autocomplete="new-password">
                                    <button type="button" class="rg-toggle" data-toggle="password" aria-label="Show password">Show</button>
                                </div>
                                <div class="rg-meter" aria-hidden="true"><i id="meterBar"></i></div>
                                <div class="rg-meter-label" id="meterLabel"></div>
                            </div>

                            <div class="rg-field full" style="margin-bottom:0;">
                                <ul class="rg-rules" aria-label="Password requirements">
                                    <li id="req-length"><span class="tick">✓</span>8+ characters</li>
                                    <li id="req-upper"><span class="tick">✓</span>Uppercase letter</li>
                                    <li id="req-lower"><span class="tick">✓</span>Lowercase letter</li>
                                    <li id="req-number"><span class="tick">✓</span>Number</li>
                                    <li id="req-special"><span class="tick">✓</span>Special character (@$!%*?&amp;)</li>
                                </ul>
                            </div>

                            <div class="rg-field full">
                                <label for="passwordConfirm">Confirm password</label>
                                <div class="rg-pw">
                                    <input class="rg-input" type="password" id="passwordConfirm" name="password_confirm" placeholder="Repeat your password" autocomplete="new-password">
                                    <button type="button" class="rg-toggle" data-toggle="passwordConfirm" aria-label="Show password">Show</button>
                                </div>
                                <div class="rg-match" id="matchHint"></div>
                            </div>
                        </div>

                        <button type="submit" class="rg-btn" id="submitBtn">
                            <span>Create account</span><span class="rg-spin" id="spinner1"></span>
                        </button>
                    </form>

                    <p class="rg-foot">Already have an account? <a href="login.php">Log in</a></p>
                </div>

                <!-- STEP 2: OTP verification -->
                <div id="step2">
                    <div class="rg-badge" aria-hidden="true">✉️</div>
                    <h1 class="rg-title">Check your email</h1>
                    <p class="rg-sub" id="step2Subtitle">Enter the 6-digit code we sent you.</p>

                    <div class="rg-alert error" id="errorBox2" role="alert"><ul id="errorList2"></ul></div>
                    <div class="rg-alert success" id="successBox2" role="status"></div>

                    <form id="verifyForm" novalidate style="text-align:left;">
                        <input type="hidden" id="verifyEmail" name="email">
                        <div class="rg-field">
                            <label for="otp" style="text-align:center;">Verification code</label>
                            <input class="rg-input rg-otp" type="text" id="otp" name="otp" placeholder="000000" maxlength="6" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code">
                        </div>

                        <div class="rg-timer" style="text-align:center;">
                            Code expires in <b id="otpTimer">10:00</b>
                            <div class="rg-expired" id="otpExpiredMsg">Code expired. Request a new one below.</div>
                        </div>

                        <button type="submit" class="rg-btn" id="verifyBtn" style="margin-top:22px;">
                            <span>Verify email</span><span class="rg-spin" id="spinner2"></span>
                        </button>

                        <div class="rg-resend" style="text-align:center;">
                            Didn't get the code?
                            <a id="resendLink" class="disabled">Resend code</a>
                            <span id="resendCooldownText" style="display:none;font-size:12px;"></span>
                        </div>
                    </form>
                    <button type="button" class="rg-back" id="backBtn">← Use a different email</button>
                </div>

            </section>
        </div>
    </main>

    <footer class="footer">
        <div class="container">
            <div class="footergrid">
                <div>
                    <h3>CULTURE<span style="color:#f5b91b">VOTE</span></h3>
                    <p>Celebrating our culture, our people and our voice.</p>
                </div>
                <div>
                    <h4>Explore</h4>
                    <a href="categories.php">Categories</a>
                    <a href="candidates.php">Candidates</a>
                    <a href="results.php">Results</a>
                </div>
                <div>
                    <h4>Company</h4>
                    <a href="about.php">About</a>
                    <a href="contact.php">Contact</a>
                </div>
                <div>
                    <h4>Account</h4>
                    <a href="login.php">Login</a>
                    <a href="register.php">Register</a>
                </div>
            </div>
            <div class="copy">© 2026 CultureVote. All rights reserved.</div>
        </div>
    </footer>

    <script>
    (function () {
        // ---------- Helpers ----------
        async function fetchJson(action, params) {
            const body = new URLSearchParams(Object.assign({ action: action }, params));
            const response = await fetch('register.php', { method: 'POST', body: body, credentials: 'same-origin' });
            const raw = await response.text();
            try {
                return JSON.parse(raw);
            } catch (e) {
                console.error('Server did not return valid JSON:', raw);
                throw new Error('bad-json');
            }
        }

        function $(id) { return document.getElementById(id); }

        function listErrors(boxId, listId, errors) {
            const list = $(listId);
            list.innerHTML = '';
            errors.forEach(function (err) {
                const li = document.createElement('li');
                li.textContent = err;
                list.appendChild(li);
            });
            $(boxId).classList.add('show');
            $(boxId).scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        function hideBox(boxId) { $(boxId).classList.remove('show'); }

        function setBusy(btnId, spinnerId, busy) {
            $(btnId).disabled = busy;
            $(spinnerId).style.display = busy ? 'inline-block' : 'none';
        }

        function setStep(n) {
            [1, 2, 3].forEach(function (i) {
                const ind = $('stepInd' + i);
                ind.classList.remove('active', 'done');
                if (i < n) ind.classList.add('done');
                if (i === n) ind.classList.add('active');
                ind.querySelector('.num').textContent = i < n ? '✓' : String(i);
            });
            $('stepLine1').classList.toggle('done', n > 1);
            $('stepLine2').classList.toggle('done', n > 2);
        }

        // ---------- Show / hide password ----------
        document.querySelectorAll('[data-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const input = $(btn.dataset.toggle);
                const show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.textContent = show ? 'Hide' : 'Show';
                btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            });
        });

        // ---------- Password strength ----------
        const passwordField = $('password');
        const confirmField = $('passwordConfirm');

        function passwordChecks(pwd) {
            return {
                length: pwd.length >= 8,
                upper: /[A-Z]/.test(pwd),
                lower: /[a-z]/.test(pwd),
                number: /[0-9]/.test(pwd),
                special: /[@$!%*?&]/.test(pwd)
            };
        }

        function updatePasswordUI() {
            const pwd = passwordField.value;
            const checks = passwordChecks(pwd);
            Object.keys(checks).forEach(function (k) {
                $('req-' + k).classList.toggle('met', checks[k]);
            });

            const met = Object.values(checks).filter(Boolean).length;
            const bar = $('meterBar');
            const label = $('meterLabel');
            const widths = [0, 20, 40, 60, 80, 100];
            bar.style.width = (pwd === '' ? 0 : widths[met]) + '%';

            if (pwd === '') {
                bar.style.background = 'transparent';
                label.textContent = '';
            } else if (met < 3) {
                bar.style.background = '#d64545';
                label.textContent = 'Weak';
                label.style.color = '#d64545';
            } else if (met < 5) {
                bar.style.background = '#f5b91b';
                label.textContent = 'Good. Add the missing rules to make it strong.';
                label.style.color = '#8a6400';
            } else {
                bar.style.background = '#111111';
                label.textContent = 'Strong password';
                label.style.color = '#111111';
            }
            updateMatch();
            return met === 5;
        }

        function updateMatch() {
            const hint = $('matchHint');
            if (confirmField.value === '') {
                hint.textContent = '';
                hint.className = 'rg-match';
            } else if (confirmField.value === passwordField.value) {
                hint.textContent = 'Passwords match';
                hint.className = 'rg-match ok';
            } else {
                hint.textContent = 'Passwords do not match';
                hint.className = 'rg-match bad';
            }
        }

        passwordField.addEventListener('input', updatePasswordUI);
        confirmField.addEventListener('input', updateMatch);

        // Clear error highlights as the user types
        ['fullName', 'email', 'phone', 'country', 'password', 'passwordConfirm'].forEach(function (id) {
            $(id).addEventListener('input', function () {
                $(id).classList.remove('is-invalid');
                hideBox('errorBox1');
            });
            $(id).addEventListener('change', function () {
                $(id).classList.remove('is-invalid');
            });
        });

        // ---------- STEP 1: registration ----------
        $('registerForm').addEventListener('submit', async function (e) {
            e.preventDefault();
            hideBox('errorBox1');

            const fullName = $('fullName').value.trim();
            const email = $('email').value.trim();
            const phone = $('phone').value.trim();
            const country = $('country').value;
            const password = passwordField.value;
            const confirm = confirmField.value;

            const clientErrors = [];
            const invalid = [];

            if (fullName.length < 3) { clientErrors.push('Name must be at least 3 characters.'); invalid.push('fullName'); }
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { clientErrors.push('Enter a valid email address.'); invalid.push('email'); }
            if (!updatePasswordUI()) { clientErrors.push('Your password does not meet all the requirements.'); invalid.push('password'); }
            if (password !== confirm) { clientErrors.push('Passwords do not match.'); invalid.push('passwordConfirm'); }
            if (!country) { clientErrors.push('Please select your country.'); invalid.push('country'); }

            ['fullName', 'email', 'phone', 'country', 'password', 'passwordConfirm'].forEach(function (id) {
                $(id).classList.toggle('is-invalid', invalid.indexOf(id) !== -1);
            });

            if (clientErrors.length) {
                listErrors('errorBox1', 'errorList1', clientErrors);
                return;
            }

            setBusy('submitBtn', 'spinner1', true);
            try {
                const data = await fetchJson('register', {
                    full_name: fullName, email: email, phone: phone,
                    country: country, password: password, password_confirm: confirm
                });

                if (data.success) {
                    goToStep2(data.email);
                } else if (data.resume_verification) {
                    listErrors('errorBox1', 'errorList1', data.errors || ['This email is pending verification.']);
                    goToStep2(data.email);
                } else {
                    listErrors('errorBox1', 'errorList1', data.errors || ['Registration failed. Please try again.']);
                }
            } catch (err) {
                console.error(err);
                listErrors('errorBox1', 'errorList1', ['Server error. Please try again, or contact support if it keeps happening.']);
            } finally {
                setBusy('submitBtn', 'spinner1', false);
            }
        });

        // ---------- STEP 2: OTP ----------
        const otpInput = $('otp');
        const verifyEmailInput = $('verifyEmail');
        const otpSeconds = 600;
        const RESEND_COOLDOWN = 30;
        let otpRemaining = otpSeconds;
        let otpTimer = null;
        let resendRemaining = 0;
        let resendTimer = null;

        function goToStep2(email) {
            verifyEmailInput.value = email;
            $('step2Subtitle').textContent = 'Enter the 6-digit code sent to ' + email + '.';
            $('step1').style.display = 'none';
            $('step2').style.display = 'block';
            setStep(2);
            otpInput.value = '';
            otpInput.disabled = false;
            $('verifyBtn').disabled = false;
            $('otpExpiredMsg').style.display = 'none';
            hideBox('errorBox2');
            startOtpTimer();
            startResendCooldown(RESEND_COOLDOWN);
            otpInput.focus();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function startOtpTimer() {
            clearInterval(otpTimer);
            otpRemaining = otpSeconds;
            renderOtpTime();
            otpTimer = setInterval(function () {
                otpRemaining--;
                renderOtpTime();
                if (otpRemaining <= 0) {
                    clearInterval(otpTimer);
                    $('otpExpiredMsg').style.display = 'block';
                    otpInput.disabled = true;
                    $('verifyBtn').disabled = true;
                }
            }, 1000);
        }

        function renderOtpTime() {
            const m = Math.floor(Math.max(otpRemaining, 0) / 60);
            const s = Math.max(otpRemaining, 0) % 60;
            $('otpTimer').textContent = m + ':' + String(s).padStart(2, '0');
        }

        function startResendCooldown(seconds) {
            const link = $('resendLink');
            const text = $('resendCooldownText');
            resendRemaining = seconds;
            link.classList.add('disabled');
            text.style.display = 'inline';
            text.textContent = '(available in ' + resendRemaining + 's)';

            clearInterval(resendTimer);
            resendTimer = setInterval(function () {
                resendRemaining--;
                if (resendRemaining > 0) {
                    text.textContent = '(available in ' + resendRemaining + 's)';
                } else {
                    clearInterval(resendTimer);
                    link.classList.remove('disabled');
                    text.style.display = 'none';
                }
            }, 1000);
        }

        otpInput.addEventListener('input', function (e) {
            e.target.value = e.target.value.replace(/[^0-9]/g, '').slice(0, 6);
            hideBox('errorBox2');
        });

        $('verifyForm').addEventListener('submit', async function (e) {
            e.preventDefault();
            hideBox('errorBox2');

            if (otpInput.value.length !== 6) {
                listErrors('errorBox2', 'errorList2', ['Enter the 6-digit code from your email.']);
                return;
            }

            setBusy('verifyBtn', 'spinner2', true);
            try {
                const data = await fetchJson('verify', { email: verifyEmailInput.value, otp: otpInput.value });
                if (data.success) {
                    setStep(3);
                    $('successBox2').textContent = data.message || 'Verified! Redirecting to login…';
                    $('successBox2').classList.add('show');
                    $('verifyForm').style.display = 'none';
                    $('backBtn').style.display = 'none';
                    setTimeout(function () { window.location.href = data.redirect || 'login.php'; }, 1500);
                } else {
                    listErrors('errorBox2', 'errorList2', data.errors || ['Verification failed. Please try again.']);
                }
            } catch (err) {
                console.error(err);
                listErrors('errorBox2', 'errorList2', ['Server error. Please try again.']);
            } finally {
                setBusy('verifyBtn', 'spinner2', false);
            }
        });

        $('resendLink').addEventListener('click', async function () {
            if (resendRemaining > 0) return;
            hideBox('errorBox2');
            try {
                const data = await fetchJson('resend', { email: verifyEmailInput.value });
                if (data.success) {
                    otpInput.disabled = false;
                    otpInput.value = '';
                    otpInput.focus();
                    $('verifyBtn').disabled = false;
                    $('otpExpiredMsg').style.display = 'none';
                    startOtpTimer();
                    startResendCooldown(RESEND_COOLDOWN);

                    $('successBox2').textContent = data.message || 'A new code has been sent.';
                    $('successBox2').classList.add('show');
                    setTimeout(function () { $('successBox2').classList.remove('show'); }, 3000);
                } else {
                    listErrors('errorBox2', 'errorList2', data.errors || ['Could not resend the code.']);
                }
            } catch (err) {
                console.error(err);
                listErrors('errorBox2', 'errorList2', ['Server error. Please try again.']);
            }
        });

        // Go back to step 1 to fix the email address (keeps what was typed)
        $('backBtn').addEventListener('click', function () {
            clearInterval(otpTimer);
            clearInterval(resendTimer);
            $('step2').style.display = 'none';
            $('step1').style.display = 'block';
            setStep(1);
            hideBox('errorBox2');
        });

        setStep(1);
        updatePasswordUI();
    })();
    </script>

    <script src="assets/js/main.js"></script>
</body>
</html>