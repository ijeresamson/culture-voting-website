<?php
/**
 * CultureVote - Voting Results (voter portal)
 * Lives in front-end/, alongside dashboard.php etc.
 *
 * "Total Votes" and the leaderboard use candidates.votes_count, scoped to
 * the selected event+category (each candidate belongs to exactly one of
 * each, so this is already correctly scoped without re-aggregating the
 * votes table live).
 *
 * "Participation" = unique voters in this event+category ÷ total active
 * users. That's one reasonable definition - say the word if you want a
 * different formula.
 *
 * "Export Results" is now a real CSV download instead of the old
 * data-demo placeholder.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

function h($str) { return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8'); }

$stmt = $pdo->prepare('SELECT id, full_name, status FROM users WHERE id = ?');
$stmt->execute([$_SESSION['user_id']]);
$currentUser = $stmt->fetch();

if (!$currentUser || $currentUser['status'] !== 'active') {
    session_unset();
    session_destroy();
    header('Location: login.php');
    exit;
}

$firstName = explode(' ', trim($currentUser['full_name']))[0];
$avatarInitial = strtoupper(substr(trim($currentUser['full_name']), 0, 1)) ?: 'U';

// ---- Events dropdown ----
$events = [];
try {
    $events = $pdo->query("
        SELECT id, name, status FROM voting_events
        ORDER BY FIELD(status, 'active', 'upcoming', 'closed', 'draft'), start_date DESC
    ")->fetchAll();
} catch (PDOException $e) {
    error_log('RESULTS EVENTS ERROR: ' . $e->getMessage());
}

$eventId = (int) ($_GET['event'] ?? ($events[0]['id'] ?? 0));
$selectedEvent = null;
foreach ($events as $ev) { if ((int) $ev['id'] === $eventId) { $selectedEvent = $ev; break; } }

// ---- Categories dropdown (only categories with candidates in this event) ----
$categories = [];
if ($eventId) {
    try {
        $stmt = $pdo->prepare("
            SELECT DISTINCT cat.id, cat.name
            FROM categories cat
            JOIN candidates c ON c.category_id = cat.id
            WHERE c.event_id = ? AND c.status = 1
            ORDER BY cat.name ASC
        ");
        $stmt->execute([$eventId]);
        $categories = $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log('RESULTS CATEGORIES ERROR: ' . $e->getMessage());
    }
}

$categoryId = (int) ($_GET['category'] ?? ($categories[0]['id'] ?? 0));
$selectedCategory = null;
foreach ($categories as $cat) { if ((int) $cat['id'] === $categoryId) { $selectedCategory = $cat; break; } }

// ---- Leaderboard ----
$leaderboard = [];
$totalVotes = 0;
$participation = 0;

if ($eventId && $categoryId) {
    try {
        $stmt = $pdo->prepare('
            SELECT full_name, votes_count
            FROM candidates
            WHERE event_id = ? AND category_id = ? AND status = 1
            ORDER BY votes_count DESC
        ');
        $stmt->execute([$eventId, $categoryId]);
        $leaderboard = $stmt->fetchAll();
        $totalVotes = array_sum(array_column($leaderboard, 'votes_count'));

        $stmt = $pdo->prepare('SELECT COUNT(DISTINCT user_id) FROM votes WHERE event_id = ? AND category_id = ?');
        $stmt->execute([$eventId, $categoryId]);
        $votedUsers = (int) $stmt->fetchColumn();

        $totalActiveUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn();
        $participation = $totalActiveUsers > 0 ? round(($votedUsers / $totalActiveUsers) * 100) : 0;
    } catch (PDOException $e) {
        error_log('RESULTS LEADERBOARD ERROR: ' . $e->getMessage());
    }
}

// ---- CSV export ----
if (isset($_GET['export']) && $_GET['export'] === 'csv' && !empty($leaderboard)) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="results-' . $eventId . '-' . $categoryId . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Rank', 'Candidate', 'Votes', 'Percentage']);
    $rank = 1;
    foreach ($leaderboard as $row) {
        $pct = $totalVotes > 0 ? round(($row['votes_count'] / $totalVotes) * 100, 1) : 0;
        fputcsv($out, [$rank++, $row['full_name'], $row['votes_count'], $pct . '%']);
    }
    fclose($out);
    exit;
}

?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Results | CultureVote</title>
<link rel="stylesheet" href="./front-end/assets/css/style.css">
</head>
<body>
<aside class="sidebar">
    <div class="brand"><div class="mark">CV</div>CULTURE<b>VOTE</b></div>
    <div class="nav">
        <div class="nav-title">MAIN</div>
        <a href="dashboard.php">🏠 &nbsp;Dashboard</a>
        <a href="vote-now.php">🗳️ &nbsp;Vote Now</a>
        <a href="events.php">📅 &nbsp;Voting Events</a>
        <a href="categories.php">📂 &nbsp;Categories</a>
        <a class="active" href="results.php">🏆 &nbsp;Results</a>
        <div class="nav-title">MY VOTING</div>
        <a href="history.php">📋 &nbsp;Voting History</a>
        <a href="favorites.php">❤️ &nbsp;My Favorites</a>
        <div class="nav-title">ACCOUNT</div>
        <a href="notifications.php">🔔 &nbsp;Notifications</a>
        <a href="profile.php">👤 &nbsp;My Profile</a>
        <a href="security.php">🔐 &nbsp;Security</a>
        <div class="nav-title">SUPPORT</div>
        <a href="help.php">❓ &nbsp;Help & FAQ</a>
        <div class="nav-title">ACCOUNT</div>
        <a href="logout.php" data-confirm="Are you sure you want to logout?">🚪 &nbsp;Logout</a>
    </div>
</aside>
<main class="main">
    <header class="top">
        <div style="display:flex;align-items:center;gap:10px">
            <button class="bell mobile" style="display:none">☰</button>
            <div><div class="title">Results</div><div class="sub">CultureVote voter portal</div></div>
        </div>
        <div class="user">
            <button class="bell" onclick="location.href='notifications.php'">🔔</button>
            <a href="profile.php"><div class="avatar"><?php echo h($avatarInitial); ?></div></a>
            <span><b><?php echo h($firstName); ?></b><br><small class="muted">Voter account</small></span>
        </div>
    </header>

    <section class="content">
        <div class="head">
            <div><h1>Voting Results</h1><p>View available live and final results.</p></div>
            <?php if (!empty($leaderboard)): ?>
                <a class="btn light" href="?event=<?php echo $eventId; ?>&category=<?php echo $categoryId; ?>&export=csv">Export Results</a>
            <?php else: ?>
                <button class="btn light" disabled>Export Results</button>
            <?php endif; ?>
        </div>

        <form method="GET" class="filters">
            <div class="field">
                <select name="event" onchange="this.form.submit()">
                    <?php if (empty($events)): ?>
                        <option>No events yet</option>
                    <?php endif; ?>
                    <?php foreach ($events as $ev): ?>
                        <option value="<?php echo (int) $ev['id']; ?>" <?php echo $eventId === (int) $ev['id'] ? 'selected' : ''; ?>><?php echo h($ev['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <select name="category" onchange="this.form.submit()">
                    <?php if (empty($categories)): ?>
                        <option>No categories yet</option>
                    <?php endif; ?>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo (int) $cat['id']; ?>" <?php echo $categoryId === (int) $cat['id'] ? 'selected' : ''; ?>><?php echo h($cat['name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="hidden" name="event" value="<?php echo $eventId; ?>">
            </div>
        </form>

        <div class="grid four">
            <div class="card"><span class="label">Total Votes</span><div class="value"><?php echo number_format($totalVotes); ?></div></div>
            <div class="card"><span class="label">Candidates</span><div class="value"><?php echo count($leaderboard); ?></div></div>
            <div class="card"><span class="label">Participation</span><div class="value"><?php echo $participation; ?>%</div></div>
            <div class="card"><span class="label">Status</span><div class="value" style="font-size:18px">
                <?php
                    $s = $selectedEvent['status'] ?? null;
                    echo $s === 'active' ? 'Live' : ($s === 'closed' ? 'Closed' : ($s === 'upcoming' ? 'Upcoming' : '—'));
                ?>
            </div></div>
        </div>
        <br>

        <div class="card">
            <div class="section"><?php echo h($selectedCategory['name'] ?? 'Leaderboard'); ?> — Leaderboard</div>
            <?php if (empty($leaderboard)): ?>
                <p class="muted">No votes recorded for this category yet.</p>
            <?php else: ?>
                <?php $rank = 1; foreach ($leaderboard as $row): ?>
                    <?php $pct = $totalVotes > 0 ? round(($row['votes_count'] / $totalVotes) * 100, 1) : 0; ?>
                    <div class="row">
                        <div>
                            <b><?php echo $rank; ?>. <?php echo h($row['full_name']); ?></b>
                            <div class="small muted"><?php echo number_format($row['votes_count']); ?> votes</div>
                            <div class="progress"><i style="width:<?php echo max(2, $pct); ?>%"></i></div>
                        </div>
                        <b><?php echo $pct; ?>%</b>
                    </div>
                    <?php $rank++; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>
</main>
</body>
<script src="./fornt-end/assets/js/app.js"></script>
</html>