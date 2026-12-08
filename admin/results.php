<?php
/**
 * CultureVote Admin - Results
 * Save as admin/results.php. Needs admin/admin-layout.php beside it.
 *
 * Built from your mockup (event + category selectors, one card per category
 * with a ranked list and progress bars), plus:
 *  - "All categories" view (every category's leaderboard at once)
 *  - vote totals counted from the real rows in `votes`
 *  - ties share a rank (1, 1, 3), and a CLOSED event names its winners
 *  - summary cards: votes, unique voters, participation, leader
 *  - Export CSV and Print
 *  - draft events are included here (admins can preview them); disabled
 *    candidates are shown and marked "inactive" rather than hidden
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$admin = admin_require($pdo);

// ---- Events (all, including drafts) ----
$events = [];
try {
    $events = $pdo->query("
        SELECT id, name, status FROM voting_events
        ORDER BY FIELD(status, 'active', 'upcoming', 'closed', 'draft'), end_date DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN RESULTS EVENTS ERROR: ' . $e->getMessage());
}

$eventId = ctype_digit(admin_get('event')) ? (int) admin_get('event') : 0;
$selectedEvent = null;
foreach ($events as $ev) {
    if ((int) $ev['id'] === $eventId) { $selectedEvent = $ev; break; }
}
if (!$selectedEvent && !empty($events)) {
    $selectedEvent = $events[0];
    $eventId = (int) $selectedEvent['id'];
}

// ---- Categories that have candidates in this event ----
$categoryOptions = [];
if ($selectedEvent) {
    try {
        $stmt = $pdo->prepare('
            SELECT DISTINCT cat.id, cat.name
            FROM categories cat JOIN candidates c ON c.category_id = cat.id
            WHERE c.event_id = ? ORDER BY cat.name ASC
        ');
        $stmt->execute([$eventId]);
        $categoryOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('ADMIN RESULTS CATEGORIES ERROR: ' . $e->getMessage());
    }
}
$categoryId = ctype_digit(admin_get('category')) ? (int) admin_get('category') : 0;
$validCategory = false;
foreach ($categoryOptions as $co) {
    if ((int) $co['id'] === $categoryId) { $validCategory = true; break; }
}
if (!$validCategory) $categoryId = 0;

// ---- Candidates with real vote totals, grouped by category ----
$groups = [];
if ($selectedEvent) {
    try {
        $sql = '
            SELECT c.id, c.full_name, c.status,
                   (SELECT COUNT(*) FROM votes v WHERE v.candidate_id = c.id) AS total_votes,
                   cat.id AS category_id, cat.name AS category_name
            FROM candidates c
            JOIN categories cat ON cat.id = c.category_id
            WHERE c.event_id = ?
        ';
        $params = [$eventId];
        if ($categoryId > 0) { $sql .= ' AND c.category_id = ?'; $params[] = $categoryId; }
        $sql .= ' ORDER BY cat.name ASC, total_votes DESC, c.full_name ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cid = $row['category_id'];
            if (!isset($groups[$cid])) {
                $groups[$cid] = ['name' => $row['category_name'], 'total' => 0, 'rows' => []];
            }
            $row['total_votes'] = (int) $row['total_votes'];
            $groups[$cid]['rows'][] = $row;
            $groups[$cid]['total'] += $row['total_votes'];
        }
    } catch (PDOException $e) {
        error_log('ADMIN RESULTS QUERY ERROR: ' . $e->getMessage());
    }
}

// Rank with ties (1, 1, 3); rows arrive best-first from the query.
foreach ($groups as $cid => $g) {
    $pos = 0; $rank = 0; $prev = null;
    foreach ($g['rows'] as $i => $r) {
        $pos++;
        if ($prev === null || $r['total_votes'] < $prev) $rank = $pos;
        $groups[$cid]['rows'][$i]['rank'] = $rank;
        $prev = $r['total_votes'];
    }
}

$eventStatus = $selectedEvent['status'] ?? '';

// ---- CSV export ----
if (admin_get('export') === 'csv' && $selectedEvent) {
    $rows = [];
    foreach ($groups as $g) {
        foreach ($g['rows'] as $r) {
            $pct = $g['total'] > 0 ? round(($r['total_votes'] / $g['total']) * 100, 1) : 0;
            $rows[] = [$selectedEvent['name'], $g['name'], $r['rank'], $r['full_name'], $r['total_votes'], $pct . '%', $r['status'] ? 'Active' : 'Inactive'];
        }
    }
    admin_csv('results-' . date('Y-m-d') . '.csv', ['Event', 'Category', 'Rank', 'Candidate', 'Votes', 'Share', 'Candidate status'], $rows);
}

// ---- Summary cards (whole event, not just the chosen category) ----
$eventVotes = 0;
$uniqueVoters = 0;
$activeUsers = 0;
$leader = null;
if ($selectedEvent) {
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*), COUNT(DISTINCT user_id) FROM votes WHERE event_id = ?');
        $stmt->execute([$eventId]);
        $row = $stmt->fetch(PDO::FETCH_NUM);
        $eventVotes = (int) ($row[0] ?? 0);
        $uniqueVoters = (int) ($row[1] ?? 0);
        $activeUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn();

        $stmt = $pdo->prepare('
            SELECT c.full_name, cat.name AS category_name, COUNT(v.id) AS n
            FROM candidates c
            JOIN categories cat ON cat.id = c.category_id
            LEFT JOIN votes v ON v.candidate_id = c.id
            WHERE c.event_id = ?
            GROUP BY c.id, c.full_name, cat.name
            ORDER BY n DESC, c.full_name ASC LIMIT 1
        ');
        $stmt->execute([$eventId]);
        $top = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($top && (int) $top['n'] > 0) $leader = $top;
    } catch (PDOException $e) {
        error_log('ADMIN RESULTS STATS ERROR: ' . $e->getMessage());
    }
}
$participation = $activeUsers > 0 ? round(($uniqueVoters / $activeUsers) * 100) : 0;

function results_badge($status) {
    switch ($status) {
        case 'active':   return '<span class="badge green">Live Results</span>';
        case 'closed':   return '<span class="badge gold">Final Results</span>';
        case 'upcoming': return '<span class="badge">Not started</span>';
        default:         return '<span class="badge">Draft</span>';
    }
}

$exportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));

admin_header('Results', 'results', $admin);
?>
<style>
@media print {
    .sidebar, .topbar, .no-print, .footer { display: none !important; }
    .main { margin: 0 !important; width: 100% !important; }
}
</style>

<div class="page-head">
    <div><h1>Results</h1><p>View voting totals and category leaderboards.</p></div>
    <div class="no-print" style="display:flex;gap:10px;flex-wrap:wrap;">
        <?php if ($selectedEvent): ?><a class="btn" href="<?php echo h($exportUrl); ?>">⭳ Export CSV</a><?php endif; ?>
        <button class="btn" type="button" onclick="window.print()">🖨 Print</button>
    </div>
</div>

<?php if (empty($events)): ?>
    <div class="card"><div class="card-body"><p class="muted">There are no events yet. <a href="event-form.php">Create the first one →</a></p></div></div>
<?php else: ?>

<div class="card no-print">
    <div class="card-body">
        <form method="GET" class="filters">
            <select class="select" name="event" onchange="document.getElementById('categorySelect').value=''; this.form.submit();">
                <?php foreach ($events as $ev): ?>
                    <option value="<?php echo (int) $ev['id']; ?>" <?php echo $eventId === (int) $ev['id'] ? 'selected' : ''; ?>><?php echo h($ev['name']); ?> (<?php echo h(ucfirst($ev['status'])); ?>)</option>
                <?php endforeach; ?>
            </select>
            <select class="select" name="category" id="categorySelect">
                <option value="">All categories</option>
                <?php foreach ($categoryOptions as $co): ?>
                    <option value="<?php echo (int) $co['id']; ?>" <?php echo $categoryId === (int) $co['id'] ? 'selected' : ''; ?>><?php echo h($co['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-dark" type="submit">Apply</button>
        </form>
    </div>
</div>

<div class="grid stats" style="margin-top:18px;">
    <div class="card stat"><div><div class="label">TOTAL VOTES</div><h3><?php echo number_format($eventVotes); ?></h3><div class="change"><?php echo h($selectedEvent['name']); ?></div></div><div class="stat-icon">✓</div></div>
    <div class="card stat"><div><div class="label">UNIQUE VOTERS</div><h3><?php echo number_format($uniqueVoters); ?></h3><div class="change">accounts that voted</div></div><div class="stat-icon">♙</div></div>
    <div class="card stat"><div><div class="label">PARTICIPATION</div><h3><?php echo $participation; ?>%</h3><div class="change">of <?php echo number_format($activeUsers); ?> active users</div></div><div class="stat-icon">▥</div></div>
    <div class="card stat"><div><div class="label">LEADING</div><h3 style="font-size:20px;"><?php echo $leader ? h($leader['full_name']) : '—'; ?></h3><div class="change"><?php echo $leader ? number_format((int) $leader['n']) . ' votes · ' . h($leader['category_name']) : 'no votes yet'; ?></div></div><div class="stat-icon">★</div></div>
</div>

<?php if (empty($groups)): ?>
    <div class="card" style="margin-top:18px;"><div class="card-body"><p class="muted">No candidates have been added to this event yet. <a href="candidate-form.php">Add a candidate →</a></p></div></div>
<?php else: ?>
    <?php foreach ($groups as $g): ?>
        <?php
            $leaders = array_values(array_filter($g['rows'], function ($r) {
                return $r['rank'] === 1 && $r['total_votes'] > 0;
            }));
        ?>
        <div class="card" style="margin-top:18px">
            <div class="card-head">
                <h2><?php echo h($g['name']); ?></h2>
                <?php echo results_badge($eventStatus); ?>
            </div>
            <div class="card-body">
                <p class="muted" style="font-size:13px;margin:0 0 12px;"><?php echo number_format($g['total']); ?> votes · <?php echo count($g['rows']); ?> candidate<?php echo count($g['rows']) === 1 ? '' : 's'; ?></p>

                <?php if ($eventStatus === 'closed' && count($leaders) === 1): ?>
                    <p style="font-weight:700;margin:0 0 14px;">🏆 Winner: <?php echo h($leaders[0]['full_name']); ?></p>
                <?php elseif ($eventStatus === 'closed' && count($leaders) > 1): ?>
                    <p style="font-weight:700;margin:0 0 14px;">🤝 Tie: <?php echo h(implode(', ', array_column($leaders, 'full_name'))); ?></p>
                <?php endif; ?>

                <?php if ($g['total'] === 0): ?>
                    <p class="muted">No votes in this category yet.</p>
                <?php endif; ?>

                <div class="list">
                    <?php foreach ($g['rows'] as $r): ?>
                        <?php $pct = $g['total'] > 0 ? round(($r['total_votes'] / $g['total']) * 100, 1) : 0; ?>
                        <div>
                            <b><?php echo (int) $r['rank']; ?>. <?php echo h($r['full_name']); ?></b>
                            <?php if (!(int) $r['status']): ?><span class="muted" style="font-size:12px;">(inactive)</span><?php endif; ?>
                            <span style="float:right"><?php echo number_format($r['total_votes']); ?> · <?php echo $pct; ?>%</span>
                            <div class="progress"><i style="width:<?php echo $pct; ?>%"></i></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php endif; ?>
<?php admin_footer(); ?>