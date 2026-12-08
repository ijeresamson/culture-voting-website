<?php
/**
 * CultureVote - Voter Dashboard
 * Lives in fornt-end/ (needs portal-layout.php in the same folder).
 *
 * "Votes Cast" is the number of votes the user currently has standing.
 * Unvoting deletes the vote row, so removing a vote lowers this number.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';
require_once __DIR__ . '/portal-layout.php';

$user = portal_current_user($pdo);
$userId = (int) $user['id'];
$firstName = explode(' ', trim($user['full_name']))[0];

// ---- Stats ----
$activeEventsCount = 0;
$votesCastCount = 0;
$unreadNotifCount = 0;
$favoritesCount = null; // stays null (shows a dash) if the favorites table isn't there

try {
    $activeEventsCount = (int) $pdo->query("SELECT COUNT(*) FROM voting_events WHERE status = 'active'")->fetchColumn();

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM votes WHERE user_id = ?');
    $stmt->execute([$userId]);
    $votesCastCount = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
    $stmt->execute([$userId]);
    $unreadNotifCount = (int) $stmt->fetchColumn();
} catch (PDOException $e) {
    error_log('DASHBOARD STATS ERROR: ' . $e->getMessage());
}

try {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM favorites WHERE user_id = ?');
    $stmt->execute([$userId]);
    $favoritesCount = (int) $stmt->fetchColumn();
} catch (PDOException $e) {
    error_log('DASHBOARD FAVORITES ERROR: ' . $e->getMessage());
}

// ---- Weekly voting activity (rolling last 7 days) ----
$activityDays = [];
try {
    $stmt = $pdo->prepare("
        SELECT DATE(created_at) AS d, COUNT(*) AS c
        FROM votes
        WHERE user_id = ? AND created_at >= (NOW() - INTERVAL 6 DAY)
        GROUP BY DATE(created_at)
    ");
    $stmt->execute([$userId]);
    $byDate = [];
    foreach ($stmt->fetchAll() as $r) { $byDate[$r['d']] = (int) $r['c']; }

    for ($i = 6; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i day"));
        $activityDays[] = ['label' => date('D', strtotime($date)), 'count' => $byDate[$date] ?? 0];
    }
} catch (PDOException $e) {
    error_log('DASHBOARD ACTIVITY ERROR: ' . $e->getMessage());
    for ($i = 6; $i >= 0; $i--) {
        $activityDays[] = ['label' => date('D', strtotime("-$i day")), 'count' => 0];
    }
}
$maxActivity = max(1, max(array_column($activityDays, 'count')));

// ---- Active events, with how far through each one this user is ----
$activeEvents = [];
try {
    $stmt = $pdo->prepare("
        SELECT e.id, e.name, e.end_date,
               (SELECT COUNT(DISTINCT c.category_id) FROM candidates c WHERE c.event_id = e.id AND c.status = 1) AS total_categories,
               (SELECT COUNT(*) FROM votes v WHERE v.event_id = e.id AND v.user_id = ?) AS my_votes
        FROM voting_events e
        WHERE e.status = 'active'
        ORDER BY e.end_date ASC
        LIMIT 5
    ");
    $stmt->execute([$userId]);
    $activeEvents = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('DASHBOARD EVENTS ERROR: ' . $e->getMessage());
}

// ---- Nearest deadline = the active event ending soonest ----
$deadlineEvent = $activeEvents[0] ?? null;
$daysLeft = null;
if ($deadlineEvent) {
    $daysLeft = (int) floor((strtotime(date('Y-m-d', strtotime($deadlineEvent['end_date']))) - strtotime(date('Y-m-d'))) / 86400);
}

// ---- Categories in active events where this user hasn't voted yet ----
$stillToVote = [];
try {
    $stmt = $pdo->prepare("
        SELECT DISTINCT cat.id, cat.name, cat.slug, e.id AS event_id, e.name AS event_name, e.end_date
        FROM candidates c
        JOIN categories cat ON cat.id = c.category_id AND cat.status = 1
        JOIN voting_events e ON e.id = c.event_id AND e.status = 'active'
        WHERE c.status = 1
          AND NOT EXISTS (
              SELECT 1 FROM votes v
              WHERE v.user_id = ? AND v.event_id = c.event_id AND v.category_id = c.category_id
          )
        ORDER BY e.end_date ASC, cat.name ASC
        LIMIT 5
    ");
    $stmt->execute([$userId]);
    $stillToVote = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('DASHBOARD STILL-TO-VOTE ERROR: ' . $e->getMessage());
}

// ---- Recent votes ----
$recentVotes = [];
try {
    $stmt = $pdo->prepare('
        SELECT v.created_at, c.full_name AS candidate_name, cat.name AS category_name, e.name AS event_name
        FROM votes v
        JOIN candidates c ON c.id = v.candidate_id
        JOIN categories cat ON cat.id = v.category_id
        JOIN voting_events e ON e.id = v.event_id
        WHERE v.user_id = ?
        ORDER BY v.created_at DESC
        LIMIT 5
    ');
    $stmt->execute([$userId]);
    $recentVotes = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('DASHBOARD RECENT VOTES ERROR: ' . $e->getMessage());
}

// ---- Recent notifications ----
$recentNotifications = [];
try {
    $stmt = $pdo->prepare('
        SELECT title, type, is_read, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age
        FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 4
    ');
    $stmt->execute([$userId]);
    $recentNotifications = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('DASHBOARD NOTIFICATIONS ERROR: ' . $e->getMessage());
}

function notif_icon($type) {
    $type = strtolower($type ?? '');
    if (strpos($type, 'vote') !== false) return '✓';
    if (strpos($type, 'result') !== false) return '🏆';
    return '🔔';
}

portal_header('Dashboard', 'dashboard', $user);
?>
<div class="head">
    <div><h1>Welcome back, <?php echo h($firstName); ?> 👋</h1><p>Here is what is happening with your CultureVote account.</p></div>
    <a class="btn primary" href="vote-now.php">🗳️ Vote Now</a>
</div>

<div class="grid four">
    <div class="card stat"><span class="label">Active Events</span><div class="value"><?php echo $activeEventsCount; ?></div><span class="icon">🗳️</span></div>
    <div class="card stat"><span class="label">Votes Cast</span><div class="value"><?php echo $votesCastCount; ?></div><span class="icon">✓</span></div>
    <div class="card stat"><span class="label">Favorites</span><div class="value"><?php echo $favoritesCount === null ? '—' : $favoritesCount; ?></div><span class="icon">♥</span></div>
    <div class="card stat"><span class="label">Notifications</span><div class="value"><?php echo $unreadNotifCount; ?></div><span class="icon">🔔</span></div>
</div>
<br>

<div class="grid two">
    <div class="card">
        <div class="section">Voting Activity</div>
        <div class="chart">
            <?php foreach ($activityDays as $day): ?>
                <div class="bar" style="height:<?php echo max(8, round(($day['count'] / $maxActivity) * 100)); ?>%"><span><?php echo h($day['label']); ?></span></div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="card">
        <div class="section">Upcoming Deadline</div>
        <?php if ($deadlineEvent): ?>
            <div class="notice">
                Voting for <b><?php echo h($deadlineEvent['name']); ?></b> closes <?php echo date('F j, Y', strtotime($deadlineEvent['end_date'])); ?>
                <?php
                    if ($daysLeft > 1) echo '(' . $daysLeft . ' days left).';
                    elseif ($daysLeft === 1) echo '(1 day left).';
                    elseif ($daysLeft === 0) echo '(today).';
                    else echo '(end date has passed).';
                ?>
            </div>
        <?php else: ?>
            <div class="notice">No active voting events right now.</div>
        <?php endif; ?>
        <br>
        <a class="btn dark" href="vote-now.php">Continue Voting</a>
    </div>
</div>
<br>

<div class="grid two">
    <div class="card">
        <div class="section">Active Events</div>
        <div class="tablewrap">
            <table class="table">
                <tr><th>Event</th><th>Ends</th><th>Your progress</th><th></th></tr>
                <?php if (empty($activeEvents)): ?>
                    <tr><td colspan="4" class="muted">No active events.</td></tr>
                <?php else: ?>
                    <?php foreach ($activeEvents as $ev): ?>
                        <?php $pct = $ev['total_categories'] > 0 ? round(($ev['my_votes'] / $ev['total_categories']) * 100) : 0; ?>
                        <tr>
                            <td><?php echo h($ev['name']); ?></td>
                            <td><?php echo date('M d', strtotime($ev['end_date'])); ?></td>
                            <td>
                                <?php echo (int) $ev['my_votes']; ?> / <?php echo (int) $ev['total_categories']; ?> categories
                                <div class="progress"><i style="width:<?php echo min(100, $pct); ?>%"></i></div>
                            </td>
                            <td><a class="btn light" href="vote-now.php?event=<?php echo (int) $ev['id']; ?>">Vote</a></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="section">Still To Vote</div>
        <?php if (empty($stillToVote)): ?>
            <p class="small muted"><?php echo $activeEventsCount > 0 ? "🎉 You've voted in every available category." : 'Nothing to vote on right now.'; ?></p>
        <?php else: ?>
            <?php foreach ($stillToVote as $s): ?>
                <div class="row">
                    <div>
                        <b><?php echo h($s['name']); ?></b>
                        <div class="small muted"><?php echo h($s['event_name']); ?> · ends <?php echo date('M d', strtotime($s['end_date'])); ?></div>
                    </div>
                    <a class="btn light" href="vote-now.php?event=<?php echo (int) $s['event_id']; ?>&category=<?php echo urlencode($s['slug']); ?>">Vote</a>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>
<br>

<div class="grid two">
    <div class="card">
        <div class="section">My Recent Votes</div>
        <?php if (empty($recentVotes)): ?>
            <p class="small muted">You haven't voted yet. <a href="vote-now.php">Start voting →</a></p>
        <?php else: ?>
            <?php foreach ($recentVotes as $rv): ?>
                <div class="row">
                    <div>
                        <b><?php echo h($rv['candidate_name']); ?></b>
                        <div class="small muted"><?php echo h($rv['category_name']); ?> · <?php echo h($rv['event_name']); ?></div>
                    </div>
                    <span class="small muted"><?php echo date('M j', strtotime($rv['created_at'])); ?></span>
                </div>
            <?php endforeach; ?>
            <a href="history.php" class="small">View full history →</a>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="section">Recent Notifications</div>
        <?php if (empty($recentNotifications)): ?>
            <p class="small muted">No notifications yet.</p>
        <?php else: ?>
            <?php foreach ($recentNotifications as $n): ?>
                <p class="small">
                    <?php echo notif_icon($n['type']); ?>
                    <?php echo $n['is_read'] ? h($n['title']) : '<b>' . h($n['title']) . '</b>'; ?>
                    <span class="muted">· <?php echo h(age_label($n['age'])); ?></span>
                </p>
            <?php endforeach; ?>
        <?php endif; ?>
        <a href="notifications.php" class="small">View all →</a>
    </div>
</div>
<?php portal_footer(); ?>