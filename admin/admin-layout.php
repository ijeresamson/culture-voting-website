<?php
/**
 * CultureVote Admin - shared layout and helpers.
 * Save as admin/admin-layout.php (keep this exact file name - the pages
 * load it by that name).
 *
 * A page that uses it does its own session_start() and db-config require
 * first (so $pdo exists), then:
 *
 *   $isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
 *   $admin  = admin_require($pdo, $isPost);   // admins only, or redirect / JSON error
 *   if ($isPost) { admin_api_guard(); ... admin_json([...]); }
 *   admin_header('Title', 'nav-key', $admin);
 *   ... content ...
 *   admin_footer();
 *
 * The sidebar lives in ONE place (the $nav array below). Any button with
 * data-admin-action="..." is handled by the script in admin_footer(): it
 * asks for confirmation, posts to the current page with the CSRF token and
 * reloads on success.
 */

function h($str) {
    return htmlspecialchars((string) ($str ?? ''), ENT_QUOTES, 'UTF-8');
}

function initials($name) {
    $parts = preg_split('/\s+/', trim((string) $name));
    return strtoupper(($parts[0][0] ?? '') . ($parts[1][0] ?? ''));
}

// development shows the real error reason on screen; set APP_ENV to 'production' to hide it.
function admin_dev() {
    return defined('APP_ENV') && APP_ENV === 'development';
}

// Read a query-string value as plain trimmed text (a ?q[]=x style value can't crash the page).
function admin_get($key, $default = '') {
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

// Uploaded images are stored relative to the PROJECT ROOT; admin pages are one folder deeper.
function admin_media_url($path) {
    $path = trim((string) $path);
    if ($path === '') return '';
    if (preg_match('#^(https?:)?//#i', $path) || $path[0] === '/') return $path;
    return '../' . $path;
}

// Delete an uploaded file - but ONLY if it really is inside the project's uploads/ folder.
function admin_delete_upload($relativePath) {
    $relativePath = trim((string) $relativePath);
    if ($relativePath === '' || strpos($relativePath, 'uploads/') !== 0 || strpos($relativePath, '..') !== false) return;

    $root = realpath(__DIR__ . '/..');
    $uploads = $root ? realpath($root . '/uploads') : false;
    $full = $root ? realpath($root . '/' . $relativePath) : false;

    if ($uploads && $full && strpos($full, $uploads . DIRECTORY_SEPARATOR) === 0 && is_file($full)) {
        @unlink($full);
    }
}

function admin_csrf() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function admin_json($payload, $status = 200) {
    while (ob_get_level() > 0) ob_end_clean();
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        http_response_code($status);
    }
    echo json_encode($payload);
    exit;
}

function admin_fail($message, $status = 200, $extra = []) {
    admin_json(array_merge(['success' => false, 'errors' => [$message]], $extra), $status);
}

// Only active accounts with role = admin get in. API requests get JSON, pages get a redirect.
function admin_require($pdo, $isApi = false) {
    $deny = function ($location, $message, $status) use ($isApi) {
        if ($isApi) admin_fail($message, $status);
        header('Location: ' . $location);
        exit;
    };

    if (empty($_SESSION['user_id'])) {
        $deny('../login.php', 'Please log in again.', 401);
    }

    $stmt = $pdo->prepare('SELECT id, full_name, email, role, status FROM users WHERE id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$admin || $admin['status'] !== 'active') {
        session_unset();
        session_destroy();
        $deny('../login.php', 'Please log in again.', 401);
    }
    if ($admin['role'] !== 'admin') {
        $deny('../fornt-end/dashboard.php', 'You are not allowed to do that.', 403);
    }
    return $admin;
}

// Every state-changing request must carry the page's token.
function admin_api_guard() {
    $sent = (string) ($_POST['csrf_token'] ?? '');
    $expected = (string) ($_SESSION['csrf_token'] ?? '');
    if ($expected === '' || !hash_equals($expected, $sent)) {
        admin_fail('Your session expired. Refresh the page and try again.', 403);
    }
}

function admin_log($pdo, $email, $action, $details) {
    try {
        $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
            ->execute([$action, $details, $email]);
    } catch (Throwable $e) {
        error_log('ADMIN LOG ERROR: ' . $e->getMessage());
    }
}

// After votes are removed by a database cascade (deleting a candidate / category),
// make each voter's per-event total match the real rows in `votes` again.
function admin_recount_user_votes($pdo, array $eventIds) {
    $eventIds = array_values(array_unique(array_map('intval', $eventIds)));
    if (empty($eventIds)) return;
    $marks = implode(',', array_fill(0, count($eventIds), '?'));
    $pdo->prepare("
        UPDATE user_votes uv
        SET uv.total_votes = (SELECT COUNT(*) FROM votes v WHERE v.user_id = uv.user_id AND v.event_id = uv.event_id)
        WHERE uv.event_id IN ($marks)
    ")->execute($eventIds);
}

// Spreadsheets treat a cell starting with = + - @ as a formula; defuse it.
function admin_csv_cell($value) {
    if (is_string($value) && preg_match('/^[=+\-@]/', $value)) return "'" . $value;
    return $value;
}

function admin_csv($filename, array $headers, array $rows) {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // byte-order mark so Excel reads accents correctly
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, array_map('admin_csv_cell', $row));
    }
    fclose($out);
    exit;
}

// "Showing 1-15 of 42" plus page links; keeps whatever filters are in the address.
function admin_pager($page, $pages, $total, $perPage) {
    $from = $total === 0 ? 0 : (($page - 1) * $perPage) + 1;
    $to = min($total, $page * $perPage);

    $params = $_GET;
    unset($params['page'], $params['export'], $params['saved']);
    $url = function ($p) use ($params) {
        return '?' . http_build_query(array_merge($params, ['page' => $p]));
    };

    echo '<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-top:16px;">';
    echo '<span class="muted" style="font-size:13px;">Showing ' . number_format($from) . '–' . number_format($to) . ' of ' . number_format($total) . '</span>';

    if ($pages > 1) {
        echo '<div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">';
        if ($page > 1) echo '<a class="btn btn-sm" href="' . h($url($page - 1)) . '">← Prev</a>';

        $start = max(1, $page - 2);
        $end = min($pages, $page + 2);
        if ($start > 1) {
            echo '<a class="btn btn-sm" href="' . h($url(1)) . '">1</a>';
            if ($start > 2) echo '<span class="muted">…</span>';
        }
        for ($p = $start; $p <= $end; $p++) {
            echo '<a class="btn btn-sm' . ($p === $page ? ' btn-primary' : '') . '" href="' . h($url($p)) . '">' . $p . '</a>';
        }
        if ($end < $pages) {
            if ($end < $pages - 1) echo '<span class="muted">…</span>';
            echo '<a class="btn btn-sm" href="' . h($url($pages)) . '">' . $pages . '</a>';
        }
        if ($page < $pages) echo '<a class="btn btn-sm" href="' . h($url($page + 1)) . '">Next →</a>';
        echo '</div>';
    }
    echo '</div>';
}

function admin_header($title, $active, $admin) {
    // [key, file, icon, label]
    $nav = [
        'Main' => [
            ['dashboard', 'dashboard.php', '⌂', 'Dashboard'],
        ],
        'Voting Management' => [
            ['events',     'events.php',     '◉', 'Voting Events'],
            ['categories', 'categories.php', '▦', 'Categories'],
            ['candidates', 'candidates.php', '★', 'Candidates'],
            ['votes',      'votes.php',      '✓', 'Votes'],
            ['results',    'results.php',    '▥', 'Results'],
        ],
        'User Management' => [
            ['users',          'users.php',          '♙', 'Users / Voters'],
        ],
        'Communication' => [
            ['notifications', 'notifications.php', '♢', 'Notifications'],
            ['messages',      'messages.php',      '✉', 'Contact Messages'],
           
        ],
        'Content Management' => [
            ['media',        'media.php',        '▣', 'Media Library'],
            ['faq',          'faq.php',          '?', 'FAQ'],
            ['about_page',    'about-page.php',   '?',  'About Page'],
        ],
       
        'System' => [
            ['security',   'security.php',   '⌾', 'Security'], 
        ],
    ];
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="<?php echo h(admin_csrf()); ?>">
<title><?php echo h($title); ?> — CultureVote Admin</title>
<link rel="stylesheet" href="assets/css/admin.css">
</head>
<body>
<div class="app">
<aside class="sidebar">
    <div class="brand"><div class="logo">CV</div><strong>CULTURE<span>VOTE</span></strong></div> 
    <nav class="nav">
<?php foreach ($nav as $group => $items): ?>
        <div class="nav-title"><?php echo h($group); ?></div>
<?php foreach ($items as $item): ?>
        <a <?php echo $active === $item[0] ? 'class="active" ' : ''; ?>href="<?php echo h($item[1]); ?>"><?php echo h($item[2]); ?> <?php echo h($item[3]); ?></a>
<?php endforeach; ?>
<?php endforeach; ?>
        <div class="sidebar-bottom"><a href="logout.php">↪ Logout</a></div>
    </nav>
</aside>
<main class="main">
    <header class="topbar">
        <button class="menu-btn">☰</button>
        <span class="muted">Admin Control Center</span>
        <div class="top-actions">
            <button class="icon-btn">♢</button>
            <div class="admin">
                <div class="avatar"><?php echo h(initials($admin['full_name'])); ?></div>
                <div><b><?php echo h($admin['full_name']); ?></b><small>Administrator</small></div>
            </div>
        </div>
    </header>
    <section class="content">
<?php
}

function admin_footer() {
    $script = <<<'JS'
(function () {
    var meta = document.querySelector('meta[name="csrf-token"]');
    var CSRF = meta ? meta.getAttribute('content') : '';
    var flash = document.getElementById('adminFlash');

    function showFlash(text, ok) {
        if (!flash) { window.alert(text); return; }
        flash.style.display = 'block';
        flash.style.background = ok ? '#efe' : '#fee';
        flash.style.color = ok ? '#2b7a2b' : '#c00';
        flash.textContent = text;
        flash.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    document.addEventListener('click', async function (e) {
        var btn = e.target.closest('[data-admin-action]');
        if (!btn) return;
        e.preventDefault();

        var text = btn.dataset.confirm || '';
        if (text) {
            if (btn.dataset.typeConfirm === '1') {
                var typed = window.prompt(text + '\n\nThis cannot be undone. Type DELETE to confirm:');
                if (typed === null) return;
                if (typed.trim().toUpperCase() !== 'DELETE') {
                    showFlash('Cancelled: you did not type DELETE.', false);
                    return;
                }
            } else if (!window.confirm(text)) {
                return;
            }
        }

        btn.disabled = true;
        var params = new URLSearchParams({ action: btn.dataset.adminAction, id: btn.dataset.id || '', csrf_token: CSRF });
        if (btn.dataset.value !== undefined) params.set('value', btn.dataset.value);

        try {
            var response = await fetch(window.location.pathname, { method: 'POST', credentials: 'same-origin', body: params });
            var raw = await response.text();
            var data;
            try {
                data = JSON.parse(raw);
            } catch (parseError) {
                console.error('Admin response was not JSON (HTTP ' + response.status + '):', raw);
                throw new Error('The server sent an unexpected reply (HTTP ' + response.status + '). Check the PHP error log.');
            }

            if (data.success) {
                showFlash(data.message || 'Done.', true);
                setTimeout(function () { window.location.reload(); }, 800);
            } else {
                showFlash(((data.errors && data.errors[0]) || 'That did not work.') + (data.debug ? ' [' + data.debug + ']' : ''), false);
                btn.disabled = false;
            }
        } catch (err) {
            console.error(err);
            showFlash(err.message || 'Server error. Please try again.', false);
            btn.disabled = false;
        }
    });
})();
JS;
    ?>
    </section>
    <footer class="footer">© 2026 CultureVote Admin</footer>
</main>
</div>
<script><?php echo $script; ?></script>
<script src="assets/js/admin.js"></script>
</body>
</html>
<?php
}