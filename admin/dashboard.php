<?php
/**
 * CultureVote Admin - Dashboard
 * Save as admin/dashboard.php. Needs admin/admin-layout.php beside it.
 *
 * Alerts:
 *   - Unread support messages from users (contact_messages, status = unread).
 *     The banner, the bell badge and the page title update, and a toast
 *     appears when new messages arrive. The page polls every 30 seconds
 *     (?live=1) without reloading. Desktop alerts are optional and need
 *     the browser's permission.
 *   - Candidates whose stored vote counter doesn't match their real votes.
 *   - Active events that end within 7 days.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$admin = admin_require($pdo, false);

// ============================================================================
// LIVE CHECK (polled by the page every 30 seconds)
// ============================================================================
if (isset($_GET['live'])) {
    header('Content-Type: application/json');
    $live = ['unread' => 0, 'out_of_sync' => 0, 'time' => date('H:i')];
    try {
        $live['unread'] = (int) $pdo->query("SELECT COUNT(*) FROM contact_messages WHERE status = 'unread'")->fetchColumn();
        $live['out_of_sync'] = (int) $pdo->query('
            SELECT COUNT(*) FROM candidates c
            WHERE c.votes_count <> (SELECT COUNT(*) FROM votes v WHERE v.candidate_id = c.id)
        ')->fetchColumn();
    } catch (PDOException $e) {
        error_log('ADMIN DASHBOARD LIVE ERROR: ' . $e->getMessage());
    }
    echo json_encode($live);
    exit;
}

function pct_change($current, $previous)
{
    if ($previous > 0) return round((($current - $previous) / $previous) * 100, 1);
    return $current > 0 ? 100 : 0;
}

function event_badge($status)
{
    return $status === 'active'
        ? '<span class="badge green">Active</span>'
        : '<span class="badge gold">Upcoming</span>';
}

// ============================================================================
// STATS
// ============================================================================
$totalVotes = $votesThisMonth = $votesLastMonth = 0;
$totalUsers = $usersThisMonth = $usersLastMonth = $newUsersToday = 0;
$totalCandidates = 0;
$activeEventsCount = 0;
$endingSoonCount = 0;
$unreadMessages = 0;
$outOfSync = 0;

try {
    $totalVotes = (int) $pdo->query('SELECT COUNT(*) FROM votes')->fetchColumn();
    $votesThisMonth = (int) $pdo->query("SELECT COUNT(*) FROM votes WHERE created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')")->fetchColumn();
    $votesLastMonth = (int) $pdo->query("
        SELECT COUNT(*) FROM votes
        WHERE created_at >= DATE_FORMAT(NOW() - INTERVAL 1 MONTH, '%Y-%m-01')
          AND created_at < DATE_FORMAT(NOW(), '%Y-%m-01')
    ")->fetchColumn();

    $totalUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $usersThisMonth = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')")->fetchColumn();
    $usersLastMonth = (int) $pdo->query("
        SELECT COUNT(*) FROM users
        WHERE created_at >= DATE_FORMAT(NOW() - INTERVAL 1 MONTH, '%Y-%m-01')
          AND created_at < DATE_FORMAT(NOW(), '%Y-%m-01')
    ")->fetchColumn();
    $newUsersToday = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE created_at >= NOW() - INTERVAL 1 DAY")->fetchColumn();

    $totalCandidates = (int) $pdo->query('SELECT COUNT(*) FROM candidates WHERE status = 1')->fetchColumn();
    $activeEventsCount = (int) $pdo->query("SELECT COUNT(*) FROM voting_events WHERE status = 'active'")->fetchColumn();
    $endingSoonCount = (int) $pdo->query("SELECT COUNT(*) FROM voting_events WHERE status = 'active' AND end_date <= (NOW() + INTERVAL 7 DAY)")->fetchColumn();

    $unreadMessages = (int) $pdo->query("SELECT COUNT(*) FROM contact_messages WHERE status = 'unread'")->fetchColumn();
    $outOfSync = (int) $pdo->query('
        SELECT COUNT(*) FROM candidates c
        WHERE c.votes_count <> (SELECT COUNT(*) FROM votes v WHERE v.candidate_id = c.id)
    ')->fetchColumn();
} catch (PDOException $e) {
    error_log('ADMIN DASHBOARD STATS ERROR: ' . $e->getMessage());
}

$voteChangePct = pct_change($votesThisMonth, $votesLastMonth);
$userChangePct = pct_change($usersThisMonth, $usersLastMonth);

// ============================================================================
// ATTENTION LISTS
// ============================================================================
$latestUnread = [];
$endingSoon = [];
try {
    $latestUnread = $pdo->query("
        SELECT id, name, subject, created_at FROM contact_messages
        WHERE status = 'unread' ORDER BY created_at DESC LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);

    $endingSoon = $pdo->query("
        SELECT name, end_date FROM voting_events
        WHERE status = 'active' AND end_date <= (NOW() + INTERVAL 7 DAY)
        ORDER BY end_date ASC LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN DASHBOARD ATTENTION ERROR: ' . $e->getMessage());
}

// ============================================================================
// ACTIVITY
// ============================================================================
$activityDays = [];
try {
    $stmt = $pdo->query("
        SELECT DATE(created_at) AS d, COUNT(*) AS c
        FROM votes
        WHERE created_at >= (NOW() - INTERVAL 6 DAY)
        GROUP BY DATE(created_at)
    ");
    $byDate = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $byDate[$r['d']] = (int) $r['c'];
    }
    for ($i = 6; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i day"));
        $activityDays[] = ['label' => date('D', strtotime($date)), 'count' => $byDate[$date] ?? 0];
    }
} catch (PDOException $e) {
    error_log('ADMIN ACTIVITY ERROR: ' . $e->getMessage());
    foreach (range(6, 0) as $i) {
        $activityDays[] = ['label' => date('D', strtotime("-$i day")), 'count' => 0];
    }
}
$maxActivity = max(1, max(array_column($activityDays, 'count')));

$eventsList = [];
try {
    $eventsList = $pdo->query("
        SELECT name, status, end_date FROM voting_events
        WHERE status IN ('active', 'upcoming')
        ORDER BY FIELD(status, 'active', 'upcoming'), end_date ASC
        LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN EVENTS LIST ERROR: ' . $e->getMessage());
}

$recentLogs = [];
try {
    $recentLogs = $pdo->query("
        SELECT action, details, user_email, created_at FROM admin_logs
        ORDER BY created_at DESC, id DESC LIMIT 8
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN DASHBOARD LOG ERROR: ' . $e->getMessage());
}

admin_header('Dashboard', 'dashboard', $admin);
?>
<div class="page-head">
    <div><h1>Dashboard</h1><p>Welcome back. Here's what needs your attention today.</p></div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn" href="notification-form.php">♢ Send Notification</a>
        <a class="btn" href="candidate-form.php">★ Add Candidate</a>
        <a class="btn btn-primary" href="event-form.php">＋ Create Event</a>
    </div>
</div>

<!-- Live alert banner: shown when something needs attention -->
<div id="alertBanner" style="margin-bottom:16px;padding:14px 18px;border-radius:8px;background:#fff7e0;color:#6b5300;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;<?php echo $unreadMessages > 0 ? 'display:flex;' : 'display:none;'; ?>">
    <span>
        🔔 <b id="alertCount"><?php echo $unreadMessages; ?></b>
        unread message<span id="alertPlural"><?php echo $unreadMessages === 1 ? '' : 's'; ?></span>
        from users need a reply.
    </span>
    <a class="btn btn-sm" href="messages.php?status=unread">Open messages</a>
</div>

<?php if ($outOfSync > 0): ?>
    <div style="margin-bottom:16px;padding:14px 18px;border-radius:8px;background:#fdecea;color:#c0392b;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <span>⚠ <b><?php echo $outOfSync; ?></b> candidate vote count<?php echo $outOfSync === 1 ? ' is' : 's are'; ?> out of step with the real votes.</span>
        <a class="btn btn-sm" href="candidates.php">Fix in Candidates</a>
    </div>
<?php endif; ?>

<?php if ($endingSoonCount > 0): ?>
    <div style="margin-bottom:16px;padding:14px 18px;border-radius:8px;background:#eef3ff;color:#2d4a9c;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <span>⏳ <b><?php echo $endingSoonCount; ?></b> active event<?php echo $endingSoonCount === 1 ? ' ends' : 's end'; ?> within 7 days.</span>
        <a class="btn btn-sm" href="events.php">View events</a>
    </div>
<?php endif; ?>

<div id="notifPrompt" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:8px;background:#f4f4f4;font-size:13px;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <span>Get a desktop alert when a user sends a message, even when this tab is in the background.</span>
    <button class="btn btn-sm" type="button" id="enableAlerts">Enable alerts</button>
</div>

<div id="toastHost" style="position:fixed;right:20px;bottom:20px;display:flex;flex-direction:column;gap:10px;z-index:1000;"></div>

<section style="padding:0;">
    <div class="grid stats">
        <div class="card stat">
            <div>
                <div class="label">TOTAL VOTES</div>
                <h3><?php echo number_format($totalVotes); ?></h3>
                <div class="change"><?php echo $voteChangePct >= 0 ? '↑' : '↓'; ?> <?php echo abs($voteChangePct); ?>% this month</div>
            </div>
            <div class="stat-icon">✓</div>
        </div>
        <div class="card stat">
            <div>
                <div class="label">REGISTERED USERS</div>
                <h3><?php echo number_format($totalUsers); ?></h3>
                <div class="change"><?php echo $userChangePct >= 0 ? '↑' : '↓'; ?> <?php echo abs($userChangePct); ?>% this month · <?php echo $newUsersToday; ?> today</div>
            </div>
            <div class="stat-icon">♙</div>
        </div>
        <div class="card stat">
            <div>
                <div class="label">ACTIVE EVENTS</div>
                <h3><?php echo $activeEventsCount; ?></h3>
                <div class="change"><?php echo $endingSoonCount; ?> ending within 7 days</div>
            </div>
            <div class="stat-icon">◉</div>
        </div>
        <div class="card stat">
            <div>
                <div class="label">OPEN MESSAGES</div>
                <h3 id="statMessages"><?php echo $unreadMessages; ?></h3>
                <div class="change"><?php echo number_format($totalCandidates); ?> live candidates</div>
            </div>
            <div class="stat-icon">✉</div>
        </div>
    </div>

    <div class="grid two">
        <div class="card">
            <div class="card-head"><h2>Needs attention</h2><a class="muted" href="messages.php?status=unread">View all</a></div>
            <div class="card-body">
                <?php if (empty($latestUnread)): ?>
                    <p class="muted" style="margin:0;">No unread messages. You're all caught up.</p>
                <?php else: ?>
                    <div class="list">
                        <?php foreach ($latestUnread as $m): ?>
                            <div class="list-item" style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start;">
                                <div style="min-width:0;">
                                    <b><?php echo h($m['name']); ?></b>
                                    <div class="muted" style="font-size:12px;"><?php echo h($m['subject'] ?: '(no subject)'); ?></div>
                                </div>
                                <div class="muted" style="font-size:12px;white-space:nowrap;"><?php echo h(date('M j, H:i', strtotime($m['created_at']))); ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><h2>Voting Activity</h2><span class="muted" style="font-size:12px;">Last 7 days</span></div>
            <div class="card-body">
                <div class="chart">
                    <?php foreach ($activityDays as $day): ?>
                        <div class="bar" style="height:<?php echo max(8, round(($day['count'] / $maxActivity) * 100)); ?>%"
                             title="<?php echo (int) $day['count']; ?> vote(s)"><span><?php echo h($day['label']); ?></span></div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="grid two">
        <div class="card">
            <div class="card-head"><h2>Active Events</h2><a class="muted" href="events.php">View all</a></div>
            <div class="card-body">
                <div class="list">
                    <?php if (empty($eventsList)): ?>
                        <div class="list-item"><span class="muted">No active or upcoming events.</span></div>
                    <?php else: ?>
                        <?php foreach ($eventsList as $ev): ?>
                            <div class="list-item" style="display:flex;justify-content:space-between;gap:12px;">
                                <span><b><?php echo h($ev['name']); ?></b> <?php echo event_badge($ev['status']); ?></span>
                                <span class="muted" style="font-size:12px;white-space:nowrap;">ends <?php echo h(date('M j', strtotime($ev['end_date']))); ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><h2>Recent activity</h2><a class="muted" href="admin-logs.php">View logs</a></div>
            <div class="card-body">
                <div class="list">
                    <?php if (empty($recentLogs)): ?>
                        <div class="list-item"><span class="muted">No activity recorded yet.</span></div>
                    <?php else: ?>
                        <?php foreach ($recentLogs as $log): ?>
                            <div class="list-item">
                                <b><?php echo h($log['action']); ?></b>
                                <div class="muted" style="font-size:12px;"><?php echo h(mb_strimwidth((string) $log['details'], 0, 90, '…')); ?></div>
                                <div class="muted" style="font-size:11px;"><?php echo h($log['user_email'] ?? 'system'); ?> · <?php echo h(date('M j, H:i', strtotime($log['created_at']))); ?></div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
(function () {
    var lastUnread = <?php echo (int) $unreadMessages; ?>;
    var baseTitle = document.title;
    var banner = document.getElementById('alertBanner');
    var alertCount = document.getElementById('alertCount');
    var alertPlural = document.getElementById('alertPlural');
    var statMessages = document.getElementById('statMessages');
    var toastHost = document.getElementById('toastHost');
    var prompt = document.getElementById('notifPrompt');
    var enableBtn = document.getElementById('enableAlerts');

    function toast(text, href) {
        var el = document.createElement('a');
        el.href = href;
        el.textContent = text;
        el.style.cssText = 'background:#1f2d3d;color:#fff;padding:12px 16px;border-radius:8px;font-size:14px;text-decoration:none;box-shadow:0 6px 18px rgba(0,0,0,.2);max-width:320px;';
        toastHost.appendChild(el);
        setTimeout(function () { el.remove(); }, 8000);
    }

    function desktopAlert(text) {
        if ('Notification' in window && Notification.permission === 'granted') {
            var n = new Notification('CultureVote', { body: text });
            n.onclick = function () { window.focus(); window.location.href = 'messages.php?status=unread'; };
        }
    }

    function render(unread) {
        if (alertCount) alertCount.textContent = unread;
        if (alertPlural) alertPlural.textContent = unread === 1 ? '' : 's';
        if (statMessages) statMessages.textContent = unread;
        if (banner) banner.style.display = unread > 0 ? '' : 'none';
        document.title = unread > 0 ? '(' + unread + ') ' + baseTitle : baseTitle;
    }

    function check() {
        fetch('dashboard.php?live=1', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.unread > lastUnread) {
                    var diff = d.unread - lastUnread;
                    var text = diff + ' new message' + (diff > 1 ? 's' : '') + ' from users';
                    toast(text + ' · open', 'messages.php?status=unread');
                    desktopAlert(text);
                }
                lastUnread = d.unread;
                render(d.unread);
            })
            .catch(function () { /* keep quiet; try again on the next tick */ });
    }

    if ('Notification' in window && Notification.permission === 'default' && prompt) {
        prompt.style.display = 'flex';
    }
    if (enableBtn) {
        enableBtn.addEventListener('click', function () {
            Notification.requestPermission().then(function () { prompt.style.display = 'none'; });
        });
    }

    render(lastUnread);
    setInterval(check, 30000);
})();
</script>
<?php admin_footer(); ?>