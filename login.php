<?php
/**
 * CultureVote Login System
 *
 * Matches the current schema: full_name column, status enum
 * ('pending','active','banned') - no 'inactive'.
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

function sanitize_input($data) {
    return htmlspecialchars(strip_tags(trim($data)));
}

function is_valid_email($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

function handle_login() {
    global $pdo;

    $email = sanitize_input($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $remember = isset($_POST['remember']);

    $errors = [];

    if (empty($email)) {
        $errors[] = 'Email address is required';
    } elseif (!is_valid_email($email)) {
        $errors[] = 'Please enter a valid email address';
    }

    if (empty($password)) {
        $errors[] = 'Password is required';
    }

    if (!empty($errors)) {
        http_response_code(400);
        return ['success' => false, 'errors' => $errors];
    }

    try {
        $stmt = $pdo->prepare('SELECT id, full_name, email, password, status, role FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            return ['success' => false, 'errors' => ['Email or password is incorrect']];
        }

        // status enum is only pending / active / banned on this schema.
        if ($user['status'] !== 'active') {
            if ($user['status'] === 'pending') {
                return [
                    'success' => false,
                    'errors' => ['Please verify your email first'],
                    'redirect' => 'register.php?resume=1&email=' . urlencode($email)
                ];
            } elseif ($user['status'] === 'banned') {
                return ['success' => false, 'errors' => ['Your account has been suspended']];
            }
            return ['success' => false, 'errors' => ['Your account is not active. Please contact support.']];
        }

        if (!password_verify($password, $user['password'])) {
            log_login_attempt($email, false);
            return ['success' => false, 'errors' => ['Email or password is incorrect']];
        }

        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_name'] = $user['full_name'];
        $_SESSION['user_role'] = $user['role'] ?? 'user';
        $_SESSION['login_time'] = time();

        if ($remember) {
            $token = bin2hex(random_bytes(32));
            $token_hash = hash('sha256', $token);
            $expiry = date('Y-m-d H:i:s', strtotime('+30 days'));

            $pdo->prepare('UPDATE users SET remember_token = ?, remember_expiry = ? WHERE id = ?')
                ->execute([$token_hash, $expiry, $user['id']]);

            setcookie('remember_token', $token, strtotime('+30 days'), '/', '', false, true);
        }

        log_login_attempt($email, true);

        $defaultRedirect = ($user['role'] === 'admin') ? 'admin/dashboard.php' : 'dashboard.php';
        $redirect = $defaultRedirect;

        // Allow a specific page to request where the user lands after login
        // (e.g. candidate.php sending them back to vote), but only accept
        // same-site relative paths - never an absolute/external URL.
        $requested = $_POST['redirect'] ?? '';
        if (
            $requested !== ''
            && strpos($requested, '://') === false
            && strpos($requested, '//') !== 0
            && strpos($requested, '..') === false
        ) {
            $redirect = $requested;
        }

        return [
            'success' => true,
            'message' => 'Login successful! Redirecting...',
            'redirect' => $redirect
        ];

    } catch (PDOException $e) {
        error_log('LOGIN DB ERROR: ' . $e->getMessage());
        http_response_code(500);
        return ['success' => false, 'errors' => ['A database error occurred. Please try again.']];
    }
}

function log_login_attempt($email, $success) {
    global $pdo;
    try {
        $status = $success ? 'successful' : 'failed';
        $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
            ->execute(['Login Attempt', "Login $status for user", $email]);
    } catch (Throwable $e) {
        error_log('Failed to log login attempt: ' . $e->getMessage());
    }
}

// ============================================================================
// HANDLE REQUESTS
// ============================================================================

if ($isApiRequest) {
    try {
        $response = handle_login();
        $buffered = ob_get_clean();
        if ($buffered !== '' && $buffered !== false) {
            error_log('STRAY OUTPUT during login: ' . $buffered);
        }
        header('Content-Type: application/json');
        echo json_encode($response);
    } catch (Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        error_log('FATAL LOGIN ERROR: ' . $e->getMessage());
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'errors' => ['Something went wrong. Please try again.']]);
    }
    exit;
}

// If user is already logged in, redirect to dashboard
if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

// Coming from a successful email verification?
$justVerified = isset($_GET['verified']) && $_GET['verified'] === '1';
$prefillEmail = htmlspecialchars(sanitize_input($_GET['email'] ?? ''));
$redirectTarget = htmlspecialchars(sanitize_input($_GET['redirect'] ?? ''));

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Login | CultureVote</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .login-container { max-width: 450px; margin: 60px auto; }
        .login-card { background: white; padding: 40px; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); }
        .login-header { text-align: center; margin-bottom: 30px; }
        .login-logo { font-size: 32px; font-weight: bold; color: #667eea; margin-bottom: 10px; }
        .login-logo span { color: #f5b91b; }
        .login-subtitle { color: #666; font-size: 14px; }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; margin-bottom: 8px; font-weight: 500; color: #333; }
        .form-group input { width: 100%; padding: 12px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; box-sizing: border-box; }
        .form-group input:focus { outline: none; border-color: #667eea; box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1); }
        .form-checkbox { display: flex; align-items: center; margin-bottom: 20px; }
        .form-checkbox input { margin-right: 8px; width: auto; }
        .form-checkbox label { margin: 0; }
        .form-footer { display: flex; justify-content: space-between; align-items: center; font-size: 13px; margin-bottom: 20px; }
        .form-footer a { color: #667eea; text-decoration: none; }
        .form-footer a:hover { text-decoration: underline; }
        .error-message { background: #fee; border: 1px solid #fcc; border-radius: 4px; padding: 15px; margin-bottom: 20px; display: none; }
        .error-message.show { display: block; }
        .error-message ul { margin: 0; padding-left: 20px; }
        .error-message li { color: #c00; margin-bottom: 8px; }
        .loading-spinner { display: none; width: 20px; height: 20px; border: 2px solid #f3f3f3; border-top: 2px solid #667eea; border-radius: 50%; animation: spin 1s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        .submit-button { display: flex; align-items: center; justify-content: center; gap: 10px; }
    </style>
</head>
<body>
    <header class="header">
        <div class="container nav">
            <a class="logo" href="index.php">CULTURE<span>VOTE</span></a>
            <nav class="navlinks">
                <a href="index.php">Home</a>
                <a href="user-categories.php">Categories</a>
                <a href="user-results.php">Results</a>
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

    <section class="section">
        <div class="login-container">
            <div class="login-card">
                <div class="login-header">
                    <div class="login-logo">CULTURE<span>VOTE</span></div>
                    <p class="login-subtitle">Sign in to your account</p>
                </div>

                <div class="error-message" id="errorBox">
                    <ul id="errorList"></ul>
                </div>

                <?php if ($justVerified): ?>
                <div class="error-message show" style="background: #efe; border-color: #cfc; color: #2b7a2b;">
                    ✅ Email verified! You can now sign in below.
                </div>
                <?php endif; ?>

                <form id="loginForm">
                    <input type="hidden" id="redirectTarget" value="<?php echo $redirectTarget; ?>">
                    <div class="form-group">
                        <label for="email">Email Address *</label>
                        <input 
                            type="email" 
                            id="email" 
                            name="email"
                            placeholder="you@example.com"
                            value="<?php echo $prefillEmail; ?>"
                            required
                            autocomplete="email"
                        >
                    </div>

                    <div class="form-group">
                        <label for="password">Password *</label>
                        <input 
                            type="password" 
                            id="password" 
                            name="password"
                            placeholder="Enter your password"
                            required
                            autocomplete="current-password"
                        >
                    </div>

                    <div class="form-checkbox">
                        <input type="checkbox" id="remember" name="remember">
                        <label for="remember">Remember me for 30 days</label>
                    </div>

                    <div class="form-footer">
                        <a href="forgot-password.php">Forgot password?</a>
                    </div>

                    <button type="submit" class="btn gold" style="width: 100%;">
                        <span class="submit-button">
                            <span>Sign In</span>
                            <div class="loading-spinner" id="spinner"></div>
                        </span>
                    </button>

                    <p style="text-align: center; margin-top: 20px; color: #666; font-size: 13px;">
                        Don't have an account? <a href="register.php" style="color: #667eea; text-decoration: none;">Register here</a>
                    </p>
                </form>
            </div>
        </div>
    </section>

    <footer class="footer">
        <div class="container">
            <div class="footergrid">
                <div>
                    <h3>CULTURE<span style="color: #f5b91b">VOTE</span></h3>
                    <p>Celebrating our culture, our people and our voice.</p>
                </div>
                <div>
                    <h4>Explore</h4>
                 <a href="user-categories.php">Categories</a>
               
                <a href="user-results.php">Results</a>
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
        const form = document.getElementById('loginForm');
        const emailInput = document.getElementById('email');
        const passwordInput = document.getElementById('password');
        const spinner = document.getElementById('spinner');

        function displayErrors(errors) {
            const errorBox = document.getElementById('errorBox');
            const errorList = document.getElementById('errorList');
            
            errorList.innerHTML = '';
            errors.forEach(error => {
                const li = document.createElement('li');
                li.textContent = error;
                errorList.appendChild(li);
            });
            
            errorBox.classList.add('show');
            spinner.style.display = 'none';
        }

        form.addEventListener('submit', async (e) => {
            e.preventDefault();

            const errorBox = document.getElementById('errorBox');
            errorBox.classList.remove('show');
            spinner.style.display = 'inline-block';

            const email = emailInput.value.trim();
            const password = passwordInput.value;

            if (!email || !password) {
                displayErrors(['Email and password are required']);
                return;
            }

            try {
                const formData = new FormData(form);
                const redirectTarget = document.getElementById('redirectTarget').value;
                if (redirectTarget) formData.set('redirect', redirectTarget);

                const response = await fetch('login.php', {
                    method: 'POST',
                    body: formData
                });

                const raw = await response.text();
                let data;
                try {
                    data = JSON.parse(raw);
                } catch (parseErr) {
                    console.error('Server did not return valid JSON:', raw);
                    displayErrors(['Server error. Please try again or contact support.']);
                    return;
                }

                if (data.success) {
                    window.location.href = data.redirect;
                } else {
                    if (data.redirect) {
                        setTimeout(() => {
                            window.location.href = data.redirect;
                        }, 2000);
                    }
                    displayErrors(data.errors || [data.message || 'Login failed']);
                }
            } catch (error) {
                console.error('Error:', error);
                displayErrors(['Network error. Please check your connection and try again.']);
            }
        });

        // Focus password if email was pre-filled (coming from verification), otherwise email
        if (emailInput.value) {
            passwordInput.focus();
        } else {
            emailInput.focus();
        }
    </script>

    <script src="assets/js/main.js"></script>
</body>
</html>