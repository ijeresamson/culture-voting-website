<?php
/**
 * CultureVote - Public Contact page
 * Save as contact.php in the project root, beside index.php and login.php.
 *
 * Every valid message is saved to `contact_messages` with status 'unread',
 * so it appears on the admin Contact Messages page and in the dashboard alerts.
 *
 * Spam protection (no login needed):
 *   - a hidden trap field. Bots fill it in, and their submissions are dropped
 *     silently and logged. The field has an unusual name so browser autofill
 *     never fills it in for a real person.
 *   - a form token checked against the session
 *   - the form must stay open for at least 3 seconds
 *   - at most 3 messages per email address per hour, and per browser session
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';

const CONTACT_MIN_CHARS = 10;
const CONTACT_MAX_CHARS = 2000;
const CONTACT_MAX_PER_HOUR = 3;
const CONTACT_MIN_SECONDS = 3;
const CONTACT_TRAP_FIELD = 'cv_leave_blank';

function h($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function text_len($s)
{
    return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
}

function text_cut($s, $n)
{
    return function_exists('mb_substr') ? mb_substr($s, 0, $n) : substr($s, 0, $n);
}

/** Plain text for storage: no tags, no control characters, trimmed. */
function plain_text($s)
{
    $s = strip_tags((string) $s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
    return trim((string) $s);
}

function field_error($errors, $key)
{
    return isset($errors[$key])
        ? '<small style="display:block;color:#c0392b;margin-top:6px;">' . h($errors[$key]) . '</small>'
        : '';
}

// Form token, start time and send history for this browser session
if (empty($_SESSION['contact_token'])) {
    $_SESSION['contact_token'] = bin2hex(random_bytes(16));
}
if (empty($_SESSION['contact_started'])) {
    $_SESSION['contact_started'] = time();
}
if (!isset($_SESSION['contact_sent_times'])) {
    $_SESSION['contact_sent_times'] = [];
}

$errors = [];
$values = ['name' => '', 'email' => '', 'subject' => '', 'message' => ''];
$justSent = isset($_GET['sent']);

// ============================================================================
// SUBMIT (POST)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $values = [
        'name'    => plain_text($_POST['name'] ?? ''),
        'email'   => trim((string) ($_POST['email'] ?? '')),
        'subject' => plain_text($_POST['subject'] ?? ''),
        'message' => plain_text($_POST['message'] ?? ''),
    ];

    // Trap field filled in: almost certainly a bot. Log it and pretend it worked.
    if (trim((string) ($_POST[CONTACT_TRAP_FIELD] ?? '')) !== '') {
        error_log('CONTACT TRAP TRIGGERED from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . ' - message dropped');
        header('Location: contact.php?sent=1');
        exit;
    }

    // Keep only sends from the last hour
    $_SESSION['contact_sent_times'] = array_values(array_filter(
        $_SESSION['contact_sent_times'],
        function ($t) {
            return $t > time() - 3600;
        }
    ));

    $token = (string) ($_POST['csrf'] ?? '');
    $startedAt = (int) ($_SESSION['contact_started'] ?? 0);

    if (!hash_equals($_SESSION['contact_token'], $token)) {
        // Page was open too long or from an old session: issue a fresh token
        $errors['form'] = 'This form has expired. Please check your message and send it again.';
        $_SESSION['contact_token'] = bin2hex(random_bytes(16));
        $_SESSION['contact_started'] = time();
    } elseif (time() - $startedAt < CONTACT_MIN_SECONDS) {
        $errors['form'] = 'Please take a moment to check your message, then send it again.';
    } elseif (count($_SESSION['contact_sent_times']) >= CONTACT_MAX_PER_HOUR) {
        $errors['form'] = 'You have sent several messages recently. Please wait a while before sending another.';
    } else {
        if ($values['name'] === '') {
            $errors['name'] = 'Enter your name.';
        } elseif (text_len($values['name']) > 150) {
            $errors['name'] = 'Keep your name under 150 characters.';
        }

        if ($values['email'] === '') {
            $errors['email'] = 'Enter your email address.';
        } elseif (filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false || text_len($values['email']) > 150) {
            $errors['email'] = 'Enter a valid email address.';
        }

        if (text_len($values['subject']) > 150) {
            $errors['subject'] = 'Keep the subject under 150 characters.';
        }

        if (text_len($values['message']) < CONTACT_MIN_CHARS) {
            $errors['message'] = 'Please write at least ' . CONTACT_MIN_CHARS . ' characters so we can help.';
        } elseif (text_len($values['message']) > CONTACT_MAX_CHARS) {
            $errors['message'] = 'Please keep your message under ' . CONTACT_MAX_CHARS . ' characters.';
        }

        if (!$errors) {
            try {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM contact_messages WHERE email = ? AND created_at >= NOW() - INTERVAL 1 HOUR');
                $stmt->execute([$values['email']]);
                if ((int) $stmt->fetchColumn() >= CONTACT_MAX_PER_HOUR) {
                    $errors['form'] = 'You have sent several messages recently. Please wait a while before sending another.';
                }
            } catch (PDOException $e) {
                error_log('CONTACT RATE CHECK ERROR: ' . $e->getMessage());
                $errors['form'] = 'We could not send your message right now. Please try again in a few minutes.';
            }
        }

        if (!$errors) {
            try {
                $pdo->prepare("
                    INSERT INTO contact_messages (name, email, subject, message, status, created_at)
                    VALUES (?, ?, ?, ?, 'unread', NOW())
                ")->execute([
                    text_cut($values['name'], 150),
                    text_cut($values['email'], 150),
                    text_cut($values['subject'] !== '' ? $values['subject'] : 'General enquiry', 200),
                    $values['message'],
                ]);

                $_SESSION['contact_sent_times'][] = time();
                $_SESSION['contact_token'] = bin2hex(random_bytes(16));
                unset($_SESSION['contact_started']);

                header('Location: contact.php?sent=1');
                exit;
            } catch (PDOException $e) {
                error_log('CONTACT INSERT ERROR: ' . $e->getMessage());
                $errors['form'] = 'We could not send your message right now. Please try again in a few minutes.';
            }
        }
    }
}

// Site contact details from settings (with fallbacks)
$siteEmail = 'info@culturevote.local';
$sitePhone = '';
try {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('site_email', 'site_phone')");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['setting_key'] === 'site_email' && $r['setting_value'] !== '') {
            $siteEmail = $r['setting_value'];
        }
        if ($r['setting_key'] === 'site_phone') {
            $sitePhone = (string) $r['setting_value'];
        }
    }
} catch (PDOException $e) {
    error_log('CONTACT SETTINGS ERROR: ' . $e->getMessage());
}
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Contact | CultureVote</title>
<link rel="stylesheet" href="assets/css/style.css">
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
            <a class="active" href="contact.php">Contact</a>
        </nav>
        <div class="actions">
            <a class="btn dark" href="login.php">Login</a>
            <a class="btn gold" href="register.php">Register</a>
            <button class="menu">☰</button>
        </div>
    </div>
</header>

<section class="pagehero">
    <div class="container">
        <div class="eyebrow">CultureVote</div>
        <h1>Contact Us</h1>
        <p>Questions about CultureVote? Send us a message.</p>
    </div>
</section>

<section class="section">
    <div class="container" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:32px;align-items:start;">

        <div>
            <h2 style="margin-top:0;">Get in touch</h2>
            <p>Our team reads every message. Please include the email address you use on CultureVote, and your vote reference if your question is about a vote.</p>
            <p><b>Email:</b> <a href="mailto:<?php echo h($siteEmail); ?>"><?php echo h($siteEmail); ?></a></p>
            <?php if ($sitePhone !== ''): ?>
                <p><b>Phone:</b> <?php echo h($sitePhone); ?></p>
            <?php endif; ?>
            <p class="muted" style="font-size:14px;">Already have an account? <a href="login.php">Log in</a> to see your voting history and notifications.</p>
        </div>

        <div>
            <?php if ($justSent): ?>
                <div style="margin-bottom:16px;padding:14px 18px;border-radius:6px;background:#efe;color:#2b7a2b;">
                    Thanks, your message has been sent. We'll reply to the email address you gave us.
                </div>
            <?php endif; ?>
            <?php if (isset($errors['form'])): ?>
                <div style="margin-bottom:16px;padding:14px 18px;border-radius:6px;background:#fee;color:#c00;"><?php echo h($errors['form']); ?></div>
            <?php endif; ?>

            <form class="form" method="post" action="contact.php" novalidate>
                <input type="hidden" name="csrf" value="<?php echo h($_SESSION['contact_token']); ?>">

                <!-- Trap for bots. Real visitors never see it, so it must stay empty. -->
                <div style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;" aria-hidden="true">
                    <label>Leave this field empty <input type="text" name="<?php echo h(CONTACT_TRAP_FIELD); ?>" tabindex="-1" autocomplete="off"></label>
                </div>

                <div class="field">
                    <label for="name">Name</label>
                    <input type="text" id="name" name="name" maxlength="150" placeholder="Your name" value="<?php echo h($values['name']); ?>">
                    <?php echo field_error($errors, 'name'); ?>
                </div>

                <div class="field">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email" maxlength="150" placeholder="you@example.com" value="<?php echo h($values['email']); ?>">
                    <?php echo field_error($errors, 'email'); ?>
                </div>

                <div class="field">
                    <label for="subject">Subject <span class="muted">(optional)</span></label>
                    <input type="text" id="subject" name="subject" maxlength="150" placeholder="How can we help?" value="<?php echo h($values['subject']); ?>">
                    <?php echo field_error($errors, 'subject'); ?>
                </div>

                <div class="field">
                    <label for="message">Message</label>
                    <textarea id="message" name="message" rows="6" maxlength="<?php echo CONTACT_MAX_CHARS; ?>" placeholder="Write your message..."><?php echo h($values['message']); ?></textarea>
                    <?php echo field_error($errors, 'message'); ?>
                </div>

                <button class="btn gold" type="submit" style="width:100%">Send Message</button>
            </form>
        </div>
    </div>
</section>

<footer class="footer">
    <div class="container">
        <div class="footergrid">
            <div>
                <h3>CULTURE<span style="color:#f5b91b">VOTE</span></h3>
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
<script src="assets/js/main.js"></script>
</body>
</html>