<?php
/**
 * CultureVote - shared layout and helpers for the voter portal.
 * Lives in fornt-end/, right next to dashboard.php, vote-now.php, etc.
 *
 * A page using it does its own session_start() and db-config require first
 * (so $pdo exists), then:
 *
 *   $user = portal_current_user($pdo);        // logged-in ACTIVE user, or redirect
 *   portal_header('Page Title', 'nav-key', $user);
 *   ... page content ...
 *   portal_footer();
 *
 * Changing the sidebar later (adding/removing a link) now means editing the
 * $nav array below once, not every page.
 */

function h($str) {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

// Uploaded images are stored as paths relative to the PROJECT ROOT
// (e.g. uploads/candidates/x.jpg). Portal pages live one folder deeper, so
// they need a "../" in front or the image 404s.
function media_url($path) {
    $path = trim((string) $path);
    if ($path === '') return '';
    if (preg_match('#^(https?:)?//#i', $path) || $path[0] === '/') return $path;
    return './' . $path;
}

function initials($name) {
    $parts = preg_split('/\s+/', trim((string) $name));
    return strtoupper(($parts[0][0] ?? '') . ($parts[1][0] ?? ''));
}

// One token per session. Every page that casts/removes a vote embeds it, and
// candidate.php refuses vote requests that don't carry it - so another
// website can't make a logged-in voter's browser submit votes for them.
function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// "5 min ago" style label from a number of seconds (computed in SQL with
// TIMESTAMPDIFF so a PHP/MySQL timezone mismatch can't skew it).
function age_label($seconds) {
    $seconds = max(0, (int) $seconds);
    if ($seconds < 60) return 'Just now';
    if ($seconds < 3600) return floor($seconds / 60) . ' min ago';
    if ($seconds < 86400) return floor($seconds / 3600) . ' hr ago';
    $days = (int) floor($seconds / 86400);
    if ($days < 7) return $days . ' day' . ($days === 1 ? '' : 's') . ' ago';
    return date('M j, Y', time() - $seconds);
}

function portal_current_user($pdo, $isApi = false) {
    $deny = function () use ($isApi) {
        if ($isApi) {
            header('Content-Type: application/json');
            http_response_code(401);
            echo json_encode(['success' => false, 'errors' => ['Please log in again.']]);
        } else {
            header('Location: login.php');
        }
        exit;
    };

    if (empty($_SESSION['user_id'])) $deny();

    $stmt = $pdo->prepare('SELECT id, full_name, email, status, role FROM users WHERE id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'active') {
        session_unset();
        session_destroy();
        $deny();
    }
    return $user;
}

function portal_header($title, $active, $user, $subtitle = 'CultureVote voter portal') {
    global $pdo;

    $unread = 0;
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        $stmt->execute([$user['id']]);
        $unread = (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('PORTAL HEADER UNREAD ERROR: ' . $e->getMessage());
    }

    $firstName = explode(' ', trim($user['full_name']))[0];
    $avatar = strtoupper(substr(trim($user['full_name']), 0, 1)) ?: 'U';

    // [key, file, icon, label]
    $nav = [
        'MAIN' => [
            ['dashboard',     'dashboard.php',     '🏠', 'Dashboard'],
            ['vote-now',      'vote-now.php',      '🗳️', 'Vote Now'],
            ['events',        'events.php',        '📅', 'Voting Events'],
            ['categories',    'categories.php',    '📂', 'Categories'],
            ['results',       'results.php',       '🏆', 'Results'],
        ],
        'MY VOTING' => [
            ['history',       'history.php',       '📋', 'Voting History'],
            ['favorites',     'favorites.php',     '❤️', 'My Favorites'],
        ],
        'ACCOUNT' => [
            ['notifications', 'notifications.php', '🔔', 'Notifications'],
            ['profile',       'profile.php',       '👤', 'My Profile'],
            ['security',      'security.php',      '🔐', 'Security'],
        ],
        'SUPPORT' => [
            ['help',          'help.php',          '❓', 'Help & FAQ'],
        ],
    ];
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo h($title); ?> | CultureVote</title>
<!-- <link rel="stylesheet" href="assets/css/style.css"> -->
<link rel="stylesheet" href="./front-end/assets/css/style.css">
</head>
<body>
<aside class="sidebar">
   <a href="index.php"> <div class="brand"><div class="mark">CV</div>CULTURE<b>VOTE</b></div></a>
    <div class="nav">
<?php foreach ($nav as $group => $items): ?>
        <div class="nav-title"><?php echo h($group); ?></div>
<?php foreach ($items as $item): ?>
        <a <?php echo $active === $item[0] ? 'class="active" ' : ''; ?>
            href="<?php echo h($item[1]); ?>"><?php echo $item[2]; ?> &nbsp;<?php echo h($item[3]); ?>
            <?php if ($item[0] === 'notifications' && $unread > 0): ?> <span class="badge gold">
                <?php echo $unread; ?></span><?php endif; ?></a>
<?php endforeach; ?>
<?php endforeach; ?>
        <div class="nav-title">ACCOUNT</div>
        <a href="logout.php" data-confirm="Are you sure you want to logout?">🚪 &nbsp;Logout</a>
    </div>
</aside>
<main class="main">
    <header class="top">
        <div style="display:flex;align-items:center;gap:10px">
            <button class="bell mobile" style="display:none">☰</button>
            <div><div class="title"><?php echo h($title); ?></div><div class="sub"><?php echo h($subtitle); ?></div></div>
        </div>
        <div class="user">
            <button class="bell" onclick="location.href='notifications.php'">🔔<?php if ($unread > 0): ?><sup><?php echo $unread; ?></sup><?php endif; ?></button>
            <a href="profile.php"><div class="avatar"><?php echo h($avatar); ?></div></a>
            <span><b><?php echo h($firstName); ?></b><br><small class="muted">Voter account</small></span>
        </div>
    </header>
    <section class="content">
<?php
}

function portal_footer() {
    ?>
    </section>
</main>
<!-- <script src="assets/js/app.js"></script> -->
<script src="./fornt-end/assets/js/app.js"></script>
</body>
</html>
<?php
}