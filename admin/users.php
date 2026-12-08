<?php
/**
 * CultureVote Admin - Users / Voters
 * Save as admin/users.php. Needs admin/admin-layout.php beside it.
 *
 * This page manages voters (and moderators). Admin accounts are never listed
 * or changed here, and you can't act on your own account.
 *
 * Per user:
 *  - View       a popup with contact details, join date, last login, votes
 *               cast, recent votes and the IP addresses they voted from
 *  - Ban/Unban/Activate   change the account status. A banned user can't log
 *               in or vote; nothing is deleted
 *  - Verify     mark the email as verified and activate a pending account
 *               (for people who never received their verification code)
 *  - Delete     remove the account for good
 *
 * Deleting a user removes, in one transaction:
 *   - their votes (and the candidates' counters are recounted so totals drop)
 *   - their per-event vote totals, saved favorites and notifications
 * The audit log keeps its entries (it stores the email as text), so there is
 * still a record of who the account was and who deleted it.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

// Names saved by the older registration form were HTML-escaped before saving
// (an apostrophe became &#039;). Decode for display; h() re-escapes safely.
function plain_text($value) {
    return html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
}

// ============================================================================
// ACTIONS (POST, JSON)
// ============================================================================
if ($isPost) {
    admin_api_guard();
    try {
        $action = (string) ($_POST['action'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);

        if ($id <= 0) {
            admin_fail('Invalid request.');
        }
        if ($id === (int) $admin['id']) {
            admin_fail("You can't change your own account from this page.");
        }

        $stmt = $pdo->prepare('SELECT id, full_name, email, phone, country, role, status, email_verified_at, created_at FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            admin_fail('That user no longer exists. Refresh the page.');
        }
        if ($target['role'] === 'admin') {
            admin_fail('Admin accounts are managed from the Admins page, not here.');
        }
        $name = plain_text($target['full_name']);

        // ---- Details popup ----
        if ($action === 'details') {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM votes WHERE user_id = ?');
            $stmt->execute([$id]);
            $voteCount = (int) $stmt->fetchColumn();

            $stmt = $pdo->prepare('
                SELECT v.created_at, c.full_name AS candidate, cat.name AS category, e.name AS event
                FROM votes v
                JOIN candidates c ON c.id = v.candidate_id
                JOIN categories cat ON cat.id = v.category_id
                JOIN voting_events e ON e.id = v.event_id
                WHERE v.user_id = ? ORDER BY v.created_at DESC LIMIT 5
            ');
            $stmt->execute([$id]);
            $recent = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $recent[] = ['candidate' => plain_text($r['candidate']), 'category' => plain_text($r['category']), 'event' => plain_text($r['event']), 'date' => date('M j, Y', strtotime($r['created_at']))];
            }

            $favorites = null;
            try {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM favorites WHERE user_id = ?');
                $stmt->execute([$id]);
                $favorites = (int) $stmt->fetchColumn();
            } catch (PDOException $e) {
                error_log('USER DETAILS (favorites): ' . $e->getMessage());
            }

            $lastLogin = null;
            try {
                $stmt = $pdo->prepare("SELECT MAX(created_at) FROM admin_logs WHERE user_email = ? AND action = 'Login Attempt' AND details LIKE 'Login successful%'");
                $stmt->execute([$target['email']]);
                $ts = $stmt->fetchColumn();
                if ($ts) $lastLogin = date('M j, Y g:i A', strtotime($ts));
            } catch (PDOException $e) {
                error_log('USER DETAILS (last login): ' . $e->getMessage());
            }

            $stmt = $pdo->prepare("SELECT DISTINCT ip_address FROM votes WHERE user_id = ? AND ip_address IS NOT NULL AND ip_address <> '' LIMIT 5");
            $stmt->execute([$id]);
            $ips = $stmt->fetchAll(PDO::FETCH_COLUMN);

            admin_json([
                'success' => true,
                'user' => [
                    'full_name' => $name,
                    'email' => $target['email'],
                    'phone' => $target['phone'],
                    'country' => $target['country'],
                    'role' => $target['role'],
                    'status' => ucfirst($target['status']),
                    'verified_at' => $target['email_verified_at'] ? date('M j, Y', strtotime($target['email_verified_at'])) : null,
                    'joined' => $target['created_at'] ? date('M j, Y', strtotime($target['created_at'])) : null,
                ],
                'vote_count' => $voteCount,
                'favorites' => $favorites,
                'last_login' => $lastLogin,
                'recent_votes' => $recent,
                'ips' => $ips,
            ]);
        }

        // ---- Ban / Unban / Activate ----
        if ($action === 'set_status') {
            $value = (string) ($_POST['value'] ?? '');
            if (!in_array($value, ['active', 'pending', 'banned'], true)) {
                admin_fail('Invalid status.');
            }
            // Banning also drops any "remember me" login so it can't be used again.
            $pdo->prepare('UPDATE users SET status = ?, remember_token = CASE WHEN ? = \'banned\' THEN NULL ELSE remember_token END, remember_expiry = CASE WHEN ? = \'banned\' THEN NULL ELSE remember_expiry END, updated_at = NOW() WHERE id = ?')
                ->execute([$value, $value, $value, $id]);
            admin_log($pdo, $admin['email'], 'User Status Changed', "{$target['email']}: {$target['status']} -> $value (by {$admin['email']})");
            $verb = ['active' => 'is now active', 'banned' => 'has been banned', 'pending' => 'is now pending'][$value];
            admin_json(['success' => true, 'message' => "$name $verb."]);
        }

        // ---- Manually verify the email (and activate a pending account) ----
        if ($action === 'verify') {
            $pdo->prepare("UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()), status = CASE WHEN status = 'pending' THEN 'active' ELSE status END, updated_at = NOW() WHERE id = ?")
                ->execute([$id]);
            admin_log($pdo, $admin['email'], 'User Email Verified by Admin', "{$target['email']} verified manually by {$admin['email']}");
            admin_json(['success' => true, 'message' => "$name's email was marked as verified and the account is active."]);
        }

        // ---- Delete the account ----
        if ($action === 'delete') {
            $stmt = $pdo->prepare('SELECT DISTINCT candidate_id FROM votes WHERE user_id = ?');
            $stmt->execute([$id]);
            $candidateIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM votes WHERE user_id = ?');
            $stmt->execute([$id]);
            $voteCount = (int) $stmt->fetchColumn();

            $pdo->beginTransaction();

            $pdo->prepare('DELETE FROM votes WHERE user_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM user_votes WHERE user_id = ?')->execute([$id]);
            foreach (['favorites', 'notifications'] as $table) {
                try {
                    $pdo->prepare("DELETE FROM `$table` WHERE user_id = ?")->execute([$id]);
                } catch (PDOException $e) {
                    error_log("USER DELETE ($table cleanup): " . $e->getMessage());
                }
            }

            // Their votes are gone, so bring those candidates' counters back in line.
            if (!empty($candidateIds)) {
                $marks = implode(',', array_fill(0, count($candidateIds), '?'));
                $pdo->prepare("UPDATE candidates c SET c.votes_count = (SELECT COUNT(*) FROM votes v WHERE v.candidate_id = c.id) WHERE c.id IN ($marks)")
                    ->execute($candidateIds);
            }

            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
            admin_log($pdo, $admin['email'], 'User Deleted', "Account {$target['email']} ($name) deleted by {$admin['email']} with $voteCount vote(s)");
            $pdo->commit();

            admin_json(['success' => true, 'message' => "$name's account was deleted ($voteCount vote(s) removed)."]);
        }

        admin_fail('Unknown action.');
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('ADMIN USERS ACTION ERROR: ' . $e->getMessage());
        admin_fail('Something went wrong. Nothing was changed.', 500, admin_dev() ? ['debug' => $e->getMessage()] : []);
    }
}

// ============================================================================
// LIST (GET)
// ============================================================================
$search = admin_get('q');
$search = function_exists('mb_substr') ? mb_substr($search, 0, 100) : substr($search, 0, 100);
$statusFilter = admin_get('status');
if (!in_array($statusFilter, ['active', 'pending', 'banned'], true)) $statusFilter = '';
$verifiedFilter = admin_get('verified');
if (!in_array($verifiedFilter, ['yes', 'no'], true)) $verifiedFilter = '';
$countryFilter = substr(admin_get('country'), 0, 100);

$sortOptions = [
    'newest' => ['Newest first',   'u.id DESC'],
    'oldest' => ['Oldest first',   'u.id ASC'],
    'name'   => ['Name A–Z',       'u.full_name ASC'],
    'votes'  => ['Most votes',     'vote_count DESC, u.full_name ASC'],
];
$sort = admin_get('sort');
if (!isset($sortOptions[$sort])) $sort = 'newest';

$countries = [];
try {
    $countries = $pdo->query("SELECT DISTINCT country FROM users WHERE country IS NOT NULL AND country <> '' AND role <> 'admin' ORDER BY country ASC")->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    error_log('ADMIN USERS COUNTRIES ERROR: ' . $e->getMessage());
}

$where = ["u.role <> 'admin'"];
$params = [];
if ($statusFilter !== '')   { $where[] = 'u.status = ?'; $params[] = $statusFilter; }
if ($verifiedFilter === 'yes') $where[] = 'u.email_verified_at IS NOT NULL';
if ($verifiedFilter === 'no')  $where[] = 'u.email_verified_at IS NULL';
if ($countryFilter !== '')  { $where[] = 'u.country = ?'; $params[] = $countryFilter; }
if ($search !== '') {
    $where[] = '(u.full_name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
$whereSql = implode(' AND ', $where);

$select = "
    SELECT u.id, u.full_name, u.email, u.phone, u.country, u.role, u.status, u.email_verified_at, u.created_at,
           (SELECT COUNT(*) FROM votes v WHERE v.user_id = u.id) AS vote_count
    FROM users u
    WHERE $whereSql
    ORDER BY {$sortOptions[$sort][1]}
";

$users = [];
$total = 0;
$perPage = 20;
$page = 1;
$pages = 1;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE $whereSql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    if (admin_get('export') === 'csv') {
        $stmt = $pdo->prepare($select);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['id'], plain_text($r['full_name']), $r['email'], $r['phone'], $r['country'], $r['status'], $r['email_verified_at'] ? 'Verified' : 'Unverified', $r['vote_count'], $r['created_at']];
        }
        admin_csv('users-' . date('Y-m-d') . '.csv', ['ID', 'Name', 'Email', 'Phone', 'Country', 'Status', 'Email', 'Votes', 'Joined'], $rows);
    }

    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, (int) admin_get('page', '1')), $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare($select . " LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN USERS LIST ERROR: ' . $e->getMessage());
}

// Summary cards (not affected by the filters)
$stats = ['total' => 0, 'active' => 0, 'pending' => 0, 'banned' => 0, 'unverified' => 0, 'newWeek' => 0];
try {
    $row = $pdo->query("
        SELECT COUNT(*) AS total,
               SUM(status = 'active') AS active, SUM(status = 'pending') AS pending, SUM(status = 'banned') AS banned,
               SUM(email_verified_at IS NULL) AS unverified,
               SUM(created_at >= (NOW() - INTERVAL 7 DAY)) AS new_week
        FROM users WHERE role <> 'admin'
    ")->fetch(PDO::FETCH_ASSOC);
    $stats = [
        'total' => (int) ($row['total'] ?? 0), 'active' => (int) ($row['active'] ?? 0),
        'pending' => (int) ($row['pending'] ?? 0), 'banned' => (int) ($row['banned'] ?? 0),
        'unverified' => (int) ($row['unverified'] ?? 0), 'newWeek' => (int) ($row['new_week'] ?? 0),
    ];
} catch (PDOException $e) {
    error_log('ADMIN USERS STATS ERROR: ' . $e->getMessage());
}

function account_badge($status) {
    switch ($status) {
        case 'active':  return '<span class="badge green">Active</span>';
        case 'pending': return '<span class="badge gold">Pending</span>';
        case 'banned':  return '<span class="badge">Banned</span>';
        default:        return '<span class="badge">' . h($status) . '</span>';
    }
}

$exportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
$danger = 'color:#c0392b;border-color:#e6b0aa;';
$filtersActive = ($search !== '' || $statusFilter !== '' || $verifiedFilter !== '' || $countryFilter !== '' || $sort !== 'newest');

admin_header('Users / Voters', 'users', $admin);
?>
<div class="page-head">
    <div><h1>Users / Voters</h1><p>Manage registered voters and account status.</p></div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn" href="<?php echo h($exportUrl); ?>">⭳ Export CSV</a>
    </div>
</div>

<div id="adminFlash" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;"></div>

<div class="grid stats">
    <div class="card stat"><div><div class="label">TOTAL VOTERS</div><h3><?php echo number_format($stats['total']); ?></h3><div class="change"><?php echo $stats['newWeek']; ?> joined this week</div></div><div class="stat-icon">♙</div></div>
    <div class="card stat"><div><div class="label">ACTIVE</div><h3><?php echo number_format($stats['active']); ?></h3><div class="change">can log in and vote</div></div><div class="stat-icon">✓</div></div>
    <div class="card stat"><div><div class="label">PENDING / UNVERIFIED</div><h3><?php echo number_format($stats['pending']); ?></h3><div class="change"><?php echo $stats['unverified']; ?> email(s) not verified</div></div><div class="stat-icon">◷</div></div>
    <div class="card stat"><div><div class="label">BANNED</div><h3><?php echo number_format($stats['banned']); ?></h3><div class="change">blocked from the site</div></div><div class="stat-icon">!</div></div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="filters" style="flex-wrap:wrap;">
            <input class="input search" type="text" name="q" placeholder="Search name, email or phone..." value="<?php echo h($search); ?>">
            <select class="select" name="status">
                <option value="">All Status</option>
                <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>Active</option>
                <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                <option value="banned" <?php echo $statusFilter === 'banned' ? 'selected' : ''; ?>>Banned</option>
            </select>
            <select class="select" name="verified">
                <option value="">Any email state</option>
                <option value="yes" <?php echo $verifiedFilter === 'yes' ? 'selected' : ''; ?>>Verified</option>
                <option value="no" <?php echo $verifiedFilter === 'no' ? 'selected' : ''; ?>>Not verified</option>
            </select>
            <select class="select" name="country">
                <option value="">All Countries</option>
                <?php foreach ($countries as $co): ?>
                    <option value="<?php echo h($co); ?>" <?php echo $countryFilter === $co ? 'selected' : ''; ?>><?php echo h($co); ?></option>
                <?php endforeach; ?>
            </select>
            <select class="select" name="sort">
                <?php foreach ($sortOptions as $key => $opt): ?>
                    <option value="<?php echo h($key); ?>" <?php echo $sort === $key ? 'selected' : ''; ?>><?php echo h($opt[0]); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn">Filter</button>
            <?php if ($filtersActive): ?><a class="btn" href="users.php">Clear</a><?php endif; ?>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>ID</th><th>Name</th><th>Email</th><th>Votes</th><th>Verification</th><th>Account</th><th>Joined</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($users)): ?>
                        <tr><td colspan="8" class="muted">No users found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($users as $u): ?>
                            <?php
                                $name = plain_text($u['full_name']);
                                $sub = implode(' · ', array_filter([$u['phone'], $u['country']]));
                                $votes = (int) $u['vote_count'];

                                if ($u['status'] === 'active') {
                                    $sLabel = 'Ban'; $sValue = 'banned';
                                    $sConfirm = 'Ban ' . $name . '? They will not be able to log in or vote. Nothing is deleted, and you can unban them later.';
                                } elseif ($u['status'] === 'banned') {
                                    $sLabel = 'Unban'; $sValue = 'active';
                                    $sConfirm = 'Unban ' . $name . '? They will be able to log in and vote again.';
                                } else {
                                    $sLabel = 'Activate'; $sValue = 'active';
                                    $sConfirm = 'Activate ' . $name . "'s account without waiting for email verification?";
                                }
                                $delConfirm = 'Delete the account of ' . $name . ' (' . $u['email'] . ')?' . "\n\n"
                                    . 'This permanently deletes their ' . $votes . " vote(s), saved favorites and notifications.\n"
                                    . 'The vote counts of the candidates they voted for will go down.' . "\n"
                                    . 'If you only want to stop them voting, use Ban instead.';
                            ?>
                            <tr>
                                <td>USR-<?php echo str_pad((string) $u['id'], 4, '0', STR_PAD_LEFT); ?></td>
                                <td>
                                    <b><?php echo h($name); ?></b>
                                    <?php if ($u['role'] === 'moderator'): ?><span class="badge gold">Moderator</span><?php endif; ?>
                                    <?php if ($sub !== ''): ?><div class="muted" style="font-size:12px;"><?php echo h($sub); ?></div><?php endif; ?>
                                </td>
                                <td><?php echo h($u['email']); ?></td>
                                <td><?php echo $votes; ?></td>
                                <td><?php echo !empty($u['email_verified_at']) ? '<span class="badge green">Verified</span>' : '<span class="badge gold">Unverified</span>'; ?></td>
                                <td><?php echo account_badge($u['status']); ?></td>
                                <td><?php echo $u['created_at'] ? h(date('M j, Y', strtotime($u['created_at']))) : '—'; ?></td>
                                <td>
                                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                        <button class="btn btn-sm view-btn" type="button" data-id="<?php echo (int) $u['id']; ?>">View</button>
                                        <button class="btn btn-sm" type="button" data-admin-action="set_status" data-id="<?php echo (int) $u['id']; ?>" data-value="<?php echo h($sValue); ?>" data-confirm="<?php echo h($sConfirm); ?>"><?php echo h($sLabel); ?></button>
                                        <?php if (empty($u['email_verified_at'])): ?>
                                            <button class="btn btn-sm" type="button" data-admin-action="verify" data-id="<?php echo (int) $u['id']; ?>" data-confirm="<?php echo h('Mark ' . $name . "'s email as verified and activate the account?"); ?>">Verify</button>
                                        <?php endif; ?>
                                        <button class="btn btn-sm" type="button" style="<?php echo $danger; ?>" data-admin-action="delete" data-id="<?php echo (int) $u['id']; ?>" data-confirm="<?php echo h($delConfirm); ?>" data-type-confirm="1">Delete</button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php admin_pager($page, $pages, $total, $perPage); ?>
    </div>
</div>

<!-- Details popup -->
<div id="userModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:1000;align-items:center;justify-content:center;padding:20px;">
    <div id="userModalBody" style="background:#fff;color:#222;border-radius:12px;max-width:560px;width:100%;max-height:90vh;overflow:auto;padding:26px;"></div>
</div>

<script>
(function () {
    var meta = document.querySelector('meta[name="csrf-token"]');
    var CSRF = meta ? meta.getAttribute('content') : '';
    var modal = document.getElementById('userModal');
    var body = document.getElementById('userModalBody');

    function el(tag, text, css) {
        var e = document.createElement(tag);
        if (text !== undefined && text !== null) e.textContent = text;
        if (css) e.style.cssText = css;
        return e;
    }
    function close() { modal.style.display = 'none'; body.innerHTML = ''; }
    function open() { modal.style.display = 'flex'; }
    function field(label, value) {
        var wrap = el('div');
        wrap.appendChild(el('div', label, 'font-size:12px;color:#888;text-transform:uppercase;letter-spacing:.04em;'));
        wrap.appendChild(el('div', value || '—', 'font-weight:600;word-break:break-word;'));
        return wrap;
    }
    function closeButton() {
        var wrap = el('div', null, 'margin-top:18px;display:flex;justify-content:flex-end;');
        var b = el('button', 'Close');
        b.className = 'btn';
        b.type = 'button';
        b.addEventListener('click', close);
        wrap.appendChild(b);
        return wrap;
    }

    function render(data) {
        var u = data.user;
        body.innerHTML = '';
        body.appendChild(el('h2', u.full_name, 'margin:0 0 4px;'));
        body.appendChild(el('div', u.email, 'color:#666;margin-bottom:16px;word-break:break-all;'));

        var grid = el('div', null, 'display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-bottom:18px;');
        grid.appendChild(field('Account', u.status));
        grid.appendChild(field('Email verified', u.verified_at || 'Not verified'));
        grid.appendChild(field('Phone', u.phone));
        grid.appendChild(field('Country', u.country));
        grid.appendChild(field('Joined', u.joined));
        grid.appendChild(field('Last login', data.last_login || 'No login recorded'));
        grid.appendChild(field('Votes cast', String(data.vote_count)));
        grid.appendChild(field('Favorites', data.favorites === null ? '—' : String(data.favorites)));
        body.appendChild(grid);

        body.appendChild(el('h3', 'Recent votes', 'margin:0 0 8px;font-size:15px;'));
        if (!data.recent_votes.length) {
            body.appendChild(el('p', 'No votes yet.', 'color:#888;margin:0 0 14px;'));
        } else {
            data.recent_votes.forEach(function (v) {
                var line = el('div', null, 'padding:8px 0;border-top:1px solid rgba(128,128,128,.2);font-size:14px;display:flex;justify-content:space-between;gap:10px;');
                var left = el('div');
                left.appendChild(el('b', v.candidate));
                left.appendChild(el('div', v.category + ' · ' + v.event, 'font-size:12px;color:#888;'));
                line.appendChild(left);
                line.appendChild(el('span', v.date, 'font-size:12px;color:#888;white-space:nowrap;'));
                body.appendChild(line);
            });
        }

        if (data.ips && data.ips.length) {
            body.appendChild(el('h3', 'IP addresses used to vote', 'margin:14px 0 6px;font-size:15px;'));
            body.appendChild(el('p', data.ips.join(', '), 'margin:0;color:#444;font-size:14px;'));
        }
        body.appendChild(closeButton());
    }

    function showError(text) {
        body.innerHTML = '';
        body.appendChild(el('p', text, 'color:#c00;margin:0;'));
        body.appendChild(closeButton());
        open();
    }

    document.addEventListener('click', async function (e) {
        var btn = e.target.closest('.view-btn');
        if (!btn) {
            if (e.target === modal) close();
            return;
        }
        btn.disabled = true;
        try {
            var params = new URLSearchParams({ action: 'details', id: btn.dataset.id, csrf_token: CSRF });
            var response = await fetch(window.location.pathname, { method: 'POST', credentials: 'same-origin', body: params });
            var raw = await response.text();
            var data;
            try {
                data = JSON.parse(raw);
            } catch (parseError) {
                console.error('User details response was not JSON (HTTP ' + response.status + '):', raw);
                throw new Error('The server sent an unexpected reply (HTTP ' + response.status + '). Check the PHP error log.');
            }
            if (data.success) { render(data); open(); }
            else showError(((data.errors && data.errors[0]) || 'Could not load that user.') + (data.debug ? ' [' + data.debug + ']' : ''));
        } catch (err) {
            console.error(err);
            showError(err.message || 'Server error. Please try again.');
        }
        btn.disabled = false;
    });

    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
</script>
<?php admin_footer(); ?>