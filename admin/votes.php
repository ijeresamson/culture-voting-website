<?php
/**
 * CultureVote Admin - Votes
 * Save as admin/votes.php. Needs admin/admin-layout.php beside it.
 *
 * What's here beyond the old 200-row list:
 *  - Real pagination, plus search / event / category / date-range / IP filters
 *  - Summary cards and a 14-day activity chart
 *  - IP address and device on every vote. If one IP address was used by
 *    several different accounts, the row is flagged - the usual sign of
 *    someone creating accounts to stuff votes. "Shared IPs only" shows
 *    just those. (Households, offices and phone networks legitimately share
 *    an IP, so treat it as a lead to look at, not proof.)
 *  - CSV export of whatever is filtered
 *  - Delete a vote: removes it, takes 1 off the candidate's count and the
 *    voter's event total, notifies the voter, and writes the audit log.
 *    All in one transaction.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

// How many different accounts on one IP before it is flagged.
$SHARED_IP_THRESHOLD = 3;

// ============================================================================
// ACTIONS (POST, JSON)
// ============================================================================
if ($isPost) {
    admin_api_guard();
    try {
        if ((string) ($_POST['action'] ?? '') !== 'delete') {
            admin_fail('Unknown action.');
        }
        $id = (int) ($_POST['id'] ?? 0);

        $stmt = $pdo->prepare('
            SELECT v.id, v.user_id, v.event_id, v.candidate_id, v.vote_reference,
                   c.full_name AS candidate_name, cat.name AS category_name, u.email AS voter_email
            FROM votes v
            JOIN candidates c ON c.id = v.candidate_id
            JOIN categories cat ON cat.id = v.category_id
            JOIN users u ON u.id = v.user_id
            WHERE v.id = ?
        ');
        $stmt->execute([$id]);
        $vote = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$vote) {
            admin_fail('That vote no longer exists. Refresh the page.');
        }

        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM votes WHERE id = ?')->execute([$id]);
        // The columns are UNSIGNED, so "x - 1" on a 0 would error; CASE keeps it at 0.
        $pdo->prepare('UPDATE candidates SET votes_count = CASE WHEN votes_count > 0 THEN votes_count - 1 ELSE 0 END WHERE id = ?')
            ->execute([$vote['candidate_id']]);
        $pdo->prepare('UPDATE user_votes SET total_votes = CASE WHEN total_votes > 0 THEN total_votes - 1 ELSE 0 END, updated_at = NOW() WHERE user_id = ? AND event_id = ?')
            ->execute([$vote['user_id'], $vote['event_id']]);

        try {
            $pdo->prepare('INSERT INTO notifications (user_id, title, message, type, is_read, created_at) VALUES (?, ?, ?, ?, 0, NOW())')
                ->execute([
                    $vote['user_id'], 'Vote removed',
                    'Your vote for "' . $vote['candidate_name'] . '" in ' . $vote['category_name'] . ' was removed by an administrator.',
                    'vote',
                ]);
        } catch (PDOException $e) {
            error_log('VOTE DELETE (notify voter): ' . $e->getMessage());
        }

        admin_log($pdo, $admin['email'], 'Vote Deleted by Admin', "Vote {$vote['vote_reference']} for \"{$vote['candidate_name']}\" by {$vote['voter_email']} removed");
        $pdo->commit();

        admin_json(['success' => true, 'message' => "Vote {$vote['vote_reference']} was removed. The voter has been notified."]);
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('ADMIN VOTES ACTION ERROR: ' . $e->getMessage());
        admin_fail('Something went wrong. Nothing was changed.', 500, admin_dev() ? ['debug' => $e->getMessage()] : []);
    }
}

// ============================================================================
// LIST (GET)
// ============================================================================
$search = admin_get('q');
$search = function_exists('mb_substr') ? mb_substr($search, 0, 100) : substr($search, 0, 100);
$eventFilter = admin_get('event_id');
$categoryFilter = admin_get('category_id');
$ipFilter = substr(admin_get('ip'), 0, 45);
$dateFrom = admin_get('date_from');
$dateTo = admin_get('date_to');
$sharedOnly = admin_get('shared') === '1';
$sort = admin_get('sort') === 'oldest' ? 'oldest' : 'newest';

if (!ctype_digit($eventFilter)) $eventFilter = '';
if (!ctype_digit($categoryFilter)) $categoryFilter = '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) $dateTo = '';

$events = [];
$categories = [];
try {
    $events = $pdo->query("SELECT id, name FROM voting_events ORDER BY FIELD(status,'active','upcoming','draft','closed'), name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $categories = $pdo->query('SELECT id, name FROM categories ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN VOTES LOOKUPS ERROR: ' . $e->getMessage());
}

$where = ['1=1'];
$params = [];
if ($eventFilter !== '')    { $where[] = 'v.event_id = ?';    $params[] = (int) $eventFilter; }
if ($categoryFilter !== '') { $where[] = 'v.category_id = ?'; $params[] = (int) $categoryFilter; }
if ($ipFilter !== '')       { $where[] = 'v.ip_address = ?';  $params[] = $ipFilter; }
if ($dateFrom !== '')       { $where[] = 'v.created_at >= ?'; $params[] = $dateFrom . ' 00:00:00'; }
if ($dateTo !== '')         { $where[] = 'v.created_at < DATE_ADD(?, INTERVAL 1 DAY)'; $params[] = $dateTo; }
if ($search !== '') {
    $where[] = '(v.vote_reference LIKE ? OR u.full_name LIKE ? OR u.email LIKE ? OR c.full_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($sharedOnly) {
    $where[] = "v.ip_address IN (
        SELECT ip_address FROM votes
        WHERE ip_address IS NOT NULL AND ip_address <> ''
        GROUP BY ip_address HAVING COUNT(DISTINCT user_id) >= " . (int) $SHARED_IP_THRESHOLD . '
    )';
}
$whereSql = implode(' AND ', $where);
$orderSql = $sort === 'oldest' ? 'v.created_at ASC, v.id ASC' : 'v.created_at DESC, v.id DESC';

$joins = '
    FROM votes v
    JOIN users u ON u.id = v.user_id
    JOIN candidates c ON c.id = v.candidate_id
    JOIN categories cat ON cat.id = v.category_id
    JOIN voting_events e ON e.id = v.event_id
';

$select = "
    SELECT v.id, v.vote_reference, v.created_at, v.ip_address, v.user_agent,
           u.full_name AS voter_name, u.email AS voter_email,
           c.full_name AS candidate_name, cat.name AS category_name, e.name AS event_name,
           (CASE WHEN v.ip_address IS NULL OR v.ip_address = '' THEN 0
                 ELSE (SELECT COUNT(DISTINCT v2.user_id) FROM votes v2 WHERE v2.ip_address = v.ip_address) END) AS ip_voters
    $joins
    WHERE $whereSql
    ORDER BY $orderSql
";

$votes = [];
$total = 0;
$perPage = 25;
$page = 1;
$pages = 1;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) $joins WHERE $whereSql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    if (admin_get('export') === 'csv') {
        $stmt = $pdo->prepare($select);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['vote_reference'], $r['voter_name'], $r['voter_email'], $r['candidate_name'], $r['category_name'], $r['event_name'], $r['created_at'], $r['ip_address'], $r['ip_voters']];
        }
        admin_csv('votes-' . date('Y-m-d') . '.csv', ['Reference', 'Voter', 'Voter email', 'Candidate', 'Category', 'Event', 'Date/Time', 'IP address', 'Accounts on this IP'], $rows);
    }

    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, (int) admin_get('page', '1')), $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare($select . " LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $votes = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN VOTES LIST ERROR: ' . $e->getMessage());
}

// Summary cards and the activity chart (not affected by the filters)
$stats = ['total' => 0, 'today' => 0, 'voters' => 0, 'sharedIps' => 0];
$days = [];
try {
    $stats['total'] = (int) $pdo->query('SELECT COUNT(*) FROM votes')->fetchColumn();
    $stats['today'] = (int) $pdo->query('SELECT COUNT(*) FROM votes WHERE DATE(created_at) = CURDATE()')->fetchColumn();
    $stats['voters'] = (int) $pdo->query('SELECT COUNT(DISTINCT user_id) FROM votes')->fetchColumn();
    $stats['sharedIps'] = (int) $pdo->query("
        SELECT COUNT(*) FROM (
            SELECT ip_address FROM votes
            WHERE ip_address IS NOT NULL AND ip_address <> ''
            GROUP BY ip_address HAVING COUNT(DISTINCT user_id) >= " . (int) $SHARED_IP_THRESHOLD . '
        ) t
    ')->fetchColumn();

    $byDate = [];
    foreach ($pdo->query('SELECT DATE(created_at) AS d, COUNT(*) AS c FROM votes WHERE created_at >= (CURDATE() - INTERVAL 13 DAY) GROUP BY DATE(created_at)')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $byDate[$r['d']] = (int) $r['c'];
    }
    for ($i = 13; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i day"));
        $days[] = ['label' => date('j', strtotime($d)), 'title' => date('M j', strtotime($d)), 'count' => $byDate[$d] ?? 0];
    }
} catch (PDOException $e) {
    error_log('ADMIN VOTES STATS ERROR: ' . $e->getMessage());
}
$maxDay = max(1, !empty($days) ? max(array_column($days, 'count')) : 1);

function format_vote_time($datetime) {
    $ts = strtotime($datetime);
    if (!$ts) return '—';
    if (date('Y-m-d', $ts) === date('Y-m-d')) return 'Today ' . date('H:i', $ts);
    return date('M j, Y H:i', $ts);
}

$exportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
$danger = 'color:#c0392b;border-color:#e6b0aa;';
$filtersActive = ($search !== '' || $eventFilter !== '' || $categoryFilter !== '' || $ipFilter !== '' || $dateFrom !== '' || $dateTo !== '' || $sharedOnly || $sort !== 'newest');

admin_header('Votes', 'votes', $admin);
?>
<div class="page-head">
    <div><h1>Votes</h1><p>Review submitted votes, spot suspicious activity and remove invalid votes.</p></div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn" href="<?php echo h($exportUrl); ?>">⭳ Export CSV</a>
    </div>
</div>

<div id="adminFlash" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;"></div>

<div class="grid stats">
    <div class="card stat"><div><div class="label">TOTAL VOTES</div><h3><?php echo number_format($stats['total']); ?></h3><div class="change">all events</div></div><div class="stat-icon">✓</div></div>
    <div class="card stat"><div><div class="label">VOTES TODAY</div><h3><?php echo number_format($stats['today']); ?></h3><div class="change">since midnight</div></div><div class="stat-icon">◷</div></div>
    <div class="card stat"><div><div class="label">UNIQUE VOTERS</div><h3><?php echo number_format($stats['voters']); ?></h3><div class="change">accounts that have voted</div></div><div class="stat-icon">♙</div></div>
    <div class="card stat"><div><div class="label">SHARED IPs</div><h3><?php echo number_format($stats['sharedIps']); ?></h3><div class="change"><a href="?shared=1">used by <?php echo (int) $SHARED_IP_THRESHOLD; ?>+ accounts →</a></div></div><div class="stat-icon">!</div></div>
</div>

<div class="card" style="margin-bottom:18px;">
    <div class="card-head"><h2>Votes per day</h2><span class="muted">Last 14 days</span></div>
    <div class="card-body">
        <div class="chart">
            <?php foreach ($days as $d): ?>
                <div class="bar" title="<?php echo h($d['title'] . ': ' . $d['count'] . ' vote(s)'); ?>" style="height:<?php echo max(6, round(($d['count'] / $maxDay) * 100)); ?>%"><span><?php echo h($d['label']); ?></span></div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="filters" style="flex-wrap:wrap;">
            <input class="input search" type="text" name="q" placeholder="Search reference, voter, email or candidate..." value="<?php echo h($search); ?>">
            <select class="select" name="event_id">
                <option value="">All Events</option>
                <?php foreach ($events as $ev): ?>
                    <option value="<?php echo (int) $ev['id']; ?>" <?php echo $eventFilter === (string) $ev['id'] ? 'selected' : ''; ?>><?php echo h($ev['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <select class="select" name="category_id">
                <option value="">All Categories</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?php echo (int) $cat['id']; ?>" <?php echo $categoryFilter === (string) $cat['id'] ? 'selected' : ''; ?>><?php echo h($cat['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <input class="input" type="date" name="date_from" value="<?php echo h($dateFrom); ?>" title="From date" style="max-width:160px;">
            <input class="input" type="date" name="date_to" value="<?php echo h($dateTo); ?>" title="To date" style="max-width:160px;">
            <select class="select" name="shared">
                <option value="">All IPs</option>
                <option value="1" <?php echo $sharedOnly ? 'selected' : ''; ?>>Shared IPs only</option>
            </select>
            <select class="select" name="sort">
                <option value="newest" <?php echo $sort === 'newest' ? 'selected' : ''; ?>>Newest first</option>
                <option value="oldest" <?php echo $sort === 'oldest' ? 'selected' : ''; ?>>Oldest first</option>
            </select>
            <?php if ($ipFilter !== ''): ?><input type="hidden" name="ip" value="<?php echo h($ipFilter); ?>"><?php endif; ?>
            <button type="submit" class="btn">Filter</button>
            <?php if ($filtersActive): ?><a class="btn" href="votes.php">Clear</a><?php endif; ?>
        </form>

        <?php if ($ipFilter !== ''): ?>
            <p style="font-size:13px;margin:0 0 10px;">Showing only votes from IP <b><?php echo h($ipFilter); ?></b>. <a href="votes.php">Show all</a></p>
        <?php endif; ?>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Reference</th><th>Voter</th><th>Candidate</th><th>Category</th><th>Event</th><th>Date / Time</th><th>IP address</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($votes)): ?>
                        <tr><td colspan="8" class="muted">No votes found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($votes as $v): ?>
                            <?php
                                $shared = (int) $v['ip_voters'] >= $SHARED_IP_THRESHOLD;
                                $delConfirm = 'Remove vote ' . $v['vote_reference'] . ' by ' . $v['voter_name'] . ' for "' . $v['candidate_name'] . '"?' . "\n\n"
                                    . "The candidate's count drops by 1, the voter is notified, and they can vote again if the event is still open.";
                            ?>
                            <tr>
                                <td><b><?php echo h($v['vote_reference']); ?></b></td>
                                <td>
                                    <a href="users.php?q=<?php echo urlencode($v['voter_email']); ?>"><?php echo h($v['voter_name']); ?></a>
                                    <div class="muted" style="font-size:12px;"><?php echo h($v['voter_email']); ?></div>
                                </td>
                                <td><?php echo h($v['candidate_name']); ?></td>
                                <td><?php echo h($v['category_name']); ?></td>
                                <td><?php echo h($v['event_name']); ?></td>
                                <td><?php echo format_vote_time($v['created_at']); ?></td>
                                <td title="<?php echo h($v['user_agent']); ?>">
                                    <?php if (!empty($v['ip_address'])): ?>
                                        <a href="?ip=<?php echo urlencode($v['ip_address']); ?>"><?php echo h($v['ip_address']); ?></a>
                                        <?php if ($shared): ?>
                                            <div><span class="badge gold" title="This IP address was used by <?php echo (int) $v['ip_voters']; ?> different accounts">⚠ <?php echo (int) $v['ip_voters']; ?> accounts</span></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td><button class="btn btn-sm" type="button" style="<?php echo $danger; ?>" data-admin-action="delete" data-id="<?php echo (int) $v['id']; ?>" data-confirm="<?php echo h($delConfirm); ?>">Remove</button></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php admin_pager($page, $pages, $total, $perPage); ?>
    </div>
</div>
<?php admin_footer(); ?>