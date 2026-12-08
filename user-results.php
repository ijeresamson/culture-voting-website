<?php
/**
 * CultureVote - Results (public)
 * Save as results.php at the PROJECT ROOT, next to index.php.
 * (The voter portal's own results page lives inside front-end/.)
 *
 * Features:
 *  - pick an event; drafts are never shown
 *  - search by category name or nominee name (a matching category is shown whole)
 *  - filter to one category to see every nominee ranked
 *  - ties share a rank (1, 1, 3); a closed event names its winner or tie
 *  - signed-in voters see which nominee they voted for
 *  - a live event refreshes itself every 60 seconds
 *
 * Vote totals are counted from the `votes` table, so the page is correct even
 * if candidates.votes_count has drifted.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';

$isLoggedIn = !empty($_SESSION['user_id']);
$userId = (int) ($_SESSION['user_id'] ?? 0);

function h($str)
{
    return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8');
}

function text_contains($haystack, $needle)
{
    if ($needle === '') {
        return true;
    }
    return function_exists('mb_stripos')
        ? mb_stripos((string) $haystack, $needle) !== false
        : stripos((string) $haystack, $needle) !== false;
}

function initials_of($name)
{
    $parts = preg_split('/\s+/', trim((string) $name));
    return strtoupper(substr($parts[0] ?? '', 0, 1) . substr($parts[1] ?? '', 0, 1));
}

function medal($rank)
{
    return [1 => '🥇', 2 => '🥈', 3 => '🥉'][$rank] ?? null;
}

$q = trim((string) ($_GET['q'] ?? ''));
$q = function_exists('mb_substr') ? mb_substr($q, 0, 100) : substr($q, 0, 100);
$categorySlug = trim((string) ($_GET['category'] ?? ''));
$eventId = (int) ($_GET['event'] ?? 0);

// ---- Published events (never drafts) ----
$events = [];
try {
    $events = $pdo->query("
        SELECT id, name, status, end_date FROM voting_events
        WHERE status <> 'draft'
        ORDER BY FIELD(status, 'active', 'closed', 'upcoming'), end_date DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('RESULTS EVENTS ERROR: ' . $e->getMessage());
}

$selectedEvent = null;
foreach ($events as $ev) {
    if ((int) $ev['id'] === $eventId) {
        $selectedEvent = $ev;
        break;
    }
}
if (!$selectedEvent && !empty($events)) {
    $selectedEvent = $events[0];
    $eventId = (int) $selectedEvent['id'];
}
$eventStatus = $selectedEvent['status'] ?? '';

// ---- Your votes in this event (signed-in voters only) ----
$myVotes = [];
if ($isLoggedIn && $selectedEvent) {
    try {
        $stmt = $pdo->prepare('SELECT category_id, candidate_id FROM votes WHERE user_id = ? AND event_id = ?');
        $stmt->execute([$userId, $eventId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $myVotes[(int) $r['category_id']] = (int) $r['candidate_id'];
        }
    } catch (PDOException $e) {
        error_log('RESULTS MY VOTES ERROR: ' . $e->getMessage());
    }
}

// ---- Nominees grouped by category and ranked ----
$groups = [];
$eventTotalVotes = 0;
$nomineeTotal = 0;
if ($selectedEvent) {
    try {
        $stmt = $pdo->prepare('
            SELECT c.id, c.full_name, c.tribe, c.state, c.profile_image,
                   (SELECT COUNT(*) FROM votes v WHERE v.candidate_id = c.id) AS total_votes,
                   cat.id AS category_id, cat.name AS category_name, cat.slug AS category_slug,
                   cat.description AS category_description
            FROM candidates c
            JOIN categories cat ON cat.id = c.category_id AND cat.status = 1
            WHERE c.event_id = ? AND c.status = 1
            ORDER BY cat.name ASC, total_votes DESC, c.full_name ASC
        ');
        $stmt->execute([$eventId]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cid = (int) $row['category_id'];
            if (!isset($groups[$cid])) {
                $groups[$cid] = [
                    'id' => $cid,
                    'name' => $row['category_name'],
                    'slug' => $row['category_slug'],
                    'description' => $row['category_description'],
                    'total' => 0,
                    'rows' => [],
                ];
            }
            $row['total_votes'] = (int) $row['total_votes'];
            $row['id'] = (int) $row['id'];
            $groups[$cid]['rows'][] = $row;
            $groups[$cid]['total'] += $row['total_votes'];
            $eventTotalVotes += $row['total_votes'];
            $nomineeTotal++;
        }
    } catch (PDOException $e) {
        error_log('RESULTS QUERY ERROR: ' . $e->getMessage());
    }
}

// Ties share a rank: 1, 1, 3
foreach ($groups as $cid => $g) {
    $position = 0;
    $rank = 0;
    $prev = null;
    foreach ($g['rows'] as $i => $r) {
        $position++;
        if ($prev === null || $r['total_votes'] < $prev) {
            $rank = $position;
        }
        $groups[$cid]['rows'][$i]['rank'] = $rank;
        $prev = $r['total_votes'];
    }
}

// Category dropdown options
$categoryOptions = [];
foreach ($groups as $g) {
    $categoryOptions[$g['slug']] = $g['name'];
}
if ($categorySlug !== '' && !isset($categoryOptions[$categorySlug])) {
    $categorySlug = '';
}

// ---- Apply the category filter and the search ----
$visible = [];
foreach ($groups as $cid => $g) {
    if ($categorySlug !== '' && $g['slug'] !== $categorySlug) {
        continue;
    }
    if ($q !== '') {
        $match = text_contains($g['name'], $q);
        if (!$match) {
            foreach ($g['rows'] as $r) {
                if (text_contains($r['full_name'], $q)) {
                    $match = true;
                    break;
                }
            }
        }
        if (!$match) {
            continue;
        }
    }
    $visible[$cid] = $g;
}

$filtersActive = ($q !== '' || $categorySlug !== '');
$singleCategoryView = ($categorySlug !== '');
$statusPill = [
    'active'   => ['Live', 'live'],
    'closed'   => ['Final', 'final'],
    'upcoming' => ['Not started', 'soon'],
];
$pill = $statusPill[$eventStatus] ?? ['', ''];
$autoRefresh = ($eventStatus === 'active');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Results | CultureVote</title>
<?php if ($autoRefresh): ?>
<meta http-equiv="refresh" content="60">
<?php endif; ?>
<link rel="stylesheet" href="assets/css/style.css">
<style>
    .rs-hero-meta { display:flex; gap:12px; align-items:center; flex-wrap:wrap; margin-top:10px; }
    .rs-pill { display:inline-flex; align-items:center; gap:6px; padding:4px 12px; border-radius:999px; font-size:12px; font-weight:700; letter-spacing:.04em; text-transform:uppercase; }
    .rs-pill::before { content:""; width:8px; height:8px; border-radius:50%; background:currentColor; }
    .rs-pill.live { background:#e8f8ee; color:#1e7b45; }
    .rs-pill.live::before { animation: rs-pulse 1.4s infinite; }
    .rs-pill.final { background:#fff4d6; color:#8a6400; }
    .rs-pill.soon { background:#eef1f6; color:#4d5a70; }
    @keyframes rs-pulse { 0%,100% { opacity:1; } 50% { opacity:.25; } }

    .rs-toolbar { background:#fff; border:1px solid #e6e9ef; border-radius:14px; padding:14px; display:grid; grid-template-columns: 1fr 1fr 2fr auto auto; gap:10px; align-items:center; box-shadow:0 1px 2px rgba(16,24,40,.04); }
    .rs-toolbar select, .rs-toolbar input[type=search] { width:100%; padding:11px 12px; border:1px solid #d7dce5; border-radius:10px; font:inherit; background:#fff; }
    .rs-toolbar select:focus, .rs-toolbar input:focus { outline:2px solid #f5b91b; outline-offset:1px; border-color:transparent; }
    .rs-btn { padding:11px 16px; border-radius:10px; border:0; font:inherit; font-weight:700; cursor:pointer; text-decoration:none; text-align:center; white-space:nowrap; }
    .rs-btn-gold { background:#f5b91b; color:#1b2230; }
    .rs-btn-ghost { background:#f1f3f7; color:#1b2230; }
    @media (max-width: 900px) { .rs-toolbar { grid-template-columns: 1fr 1fr; } .rs-toolbar input[type=search] { grid-column: 1 / -1; } }

    .rs-stats { display:grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap:14px; margin:22px 0 8px; }
    .rs-stat { background:#fff; border:1px solid #e6e9ef; border-radius:14px; padding:16px 18px; }
    .rs-stat small { display:block; color:#6b7385; font-size:12px; text-transform:uppercase; letter-spacing:.06em; }
    .rs-stat b { display:block; font-size:26px; margin-top:4px; color:#1b2230; }

    .rs-status-line { color:#6b7385; font-size:13px; margin:10px 0 0; }

    .rs-grid { display:grid; grid-template-columns: repeat(auto-fill, minmax(<?php echo $singleCategoryView ? '440' : '340'; ?>px, 1fr)); gap:20px; margin-top:22px; }
    .rs-card { background:#fff; border:1px solid #e6e9ef; border-radius:16px; overflow:hidden; display:flex; flex-direction:column; box-shadow:0 1px 2px rgba(16,24,40,.04); }
    .rs-card-head { padding:18px 20px 14px; border-bottom:1px solid #eef0f4; }
    .rs-card-head h3 { margin:0; font-size:18px; color:#1b2230; }
    .rs-card-head p { margin:6px 0 0; color:#6b7385; font-size:13px; }
    .rs-leader { margin:12px 0 0; padding:10px 12px; border-radius:10px; background:#fff8e1; color:#6b4f00; font-weight:600; font-size:14px; }
    .rs-leader.tie { background:#f1f3f7; color:#34405a; }
    .rs-leader.leading { background:#eaf7ef; color:#1e6b41; }

    .rs-rows { padding:6px 20px 8px; flex:1; }
    .rs-row { display:grid; grid-template-columns: 34px 40px 1fr auto; gap:12px; align-items:center; padding:12px 0; border-bottom:1px dashed #eceef3; }
    .rs-row:last-child { border-bottom:0; }
    .rs-rank { width:30px; height:30px; border-radius:50%; background:#f1f3f7; color:#34405a; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:13px; }
    .rs-rank.medal { background:transparent; font-size:22px; width:auto; height:auto; }
    .rs-avatar { width:40px; height:40px; border-radius:50%; overflow:hidden; background:#667eea; color:#fff; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:13px; }
    .rs-avatar img { width:100%; height:100%; object-fit:cover; display:block; }
    .rs-name { min-width:0; }
    .rs-name b { display:block; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; color:#1b2230; }
    .rs-name small { color:#6b7385; font-size:12px; }
    .rs-mine { display:inline-block; margin-left:6px; padding:2px 8px; border-radius:999px; background:#e8f0ff; color:#2d4a9c; font-size:11px; font-weight:700; vertical-align:middle; }
    .rs-figure { text-align:right; font-variant-numeric: tabular-nums; }
    .rs-figure b { display:block; color:#1b2230; }
    .rs-figure small { color:#6b7385; font-size:12px; }
    .rs-bar { grid-column: 2 / -1; height:6px; border-radius:99px; background:#eef0f4; overflow:hidden; margin-top:-4px; }
    .rs-bar i { display:block; height:100%; background:linear-gradient(90deg,#f5b91b,#ffcf4d); border-radius:99px; }

    .rs-card-foot { padding:12px 20px 16px; border-top:1px solid #eef0f4; display:flex; justify-content:space-between; align-items:center; gap:10px; font-size:13px; color:#6b7385; }
    .rs-card-foot a { color:#1b2230; font-weight:700; text-decoration:none; }
    .rs-card-foot a:hover { text-decoration:underline; }

    .rs-empty { background:#fff; border:1px dashed #d7dce5; border-radius:16px; padding:36px 24px; text-align:center; margin-top:24px; color:#4d5a70; }
    .rs-empty h3 { margin:0 0 8px; color:#1b2230; }
    .rs-back { display:inline-block; margin-top:18px; color:#1b2230; font-weight:700; text-decoration:none; }
    .rs-back:hover { text-decoration:underline; }
</style>
</head>
<body>
<header class="header">
    <div class="container nav">
        <a class="logo" href="index.php">CULTURE<span>VOTE</span></a>
        <nav class="navlinks">
            <a href="index.php">Home</a>
            <a href="user-categories.php">Categories</a>
            <a class="active" href="user-results.php">Results</a>
            <a href="about.php">About</a>
            <a href="contact.php">Contact</a>
        </nav>
        <div class="actions">
            <?php if ($isLoggedIn): ?>
                <a class="btn dark" href="dashboard.php">Dashboard</a>
            <?php else: ?>
                <a class="btn dark" href="login.php">Login</a>
                <a class="btn gold" href="register.php">Register</a>
            <?php endif; ?>
            <button class="menu">☰</button>
        </div>
    </div>
</header>

<section class="pagehero">
    <div class="container">
        <div class="eyebrow">The Standings</div>
        <h1><?php echo h($selectedEvent['name'] ?? 'Results'); ?></h1>
        <p>Search any category or nominee and see exactly where they stand.</p>
        <?php if ($selectedEvent && $pill[0] !== ''): ?>
            <div class="rs-hero-meta">
                <span class="rs-pill <?php echo h($pill[1]); ?>"><?php echo h($pill[0]); ?></span>
                <span><?php echo number_format($eventTotalVotes); ?> votes counted</span>
                <?php if ($autoRefresh): ?><span>· Updated <?php echo h(date('g:i A')); ?> · refreshes every minute</span><?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="section">
    <div class="container">
        <?php if (empty($events)): ?>
            <div class="rs-empty">
                <h3>No results yet</h3>
                <p>There are no published events. Check back soon.</p>
            </div>
        <?php else: ?>

            <form method="GET" class="rs-toolbar" role="search">
                <select name="event" aria-label="Event" onchange="this.form.category.value=''; this.form.submit();">
                    <?php foreach ($events as $ev): ?>
                        <option value="<?php echo (int) $ev['id']; ?>" <?php echo $eventId === (int) $ev['id'] ? 'selected' : ''; ?>><?php echo h($ev['name']); ?></option>
                    <?php endforeach; ?>
                </select>

                <select name="category" aria-label="Category" onchange="this.form.submit();">
                    <option value="">All categories</option>
                    <?php foreach ($categoryOptions as $slug => $name): ?>
                        <option value="<?php echo h($slug); ?>" <?php echo $categorySlug === $slug ? 'selected' : ''; ?>><?php echo h($name); ?></option>
                    <?php endforeach; ?>
                </select>

                <input type="search" name="q" value="<?php echo h($q); ?>" placeholder="Search categories or nominees…" aria-label="Search">
                <button type="submit" class="rs-btn rs-btn-gold">Search</button>
                <?php if ($filtersActive): ?>
                    <a class="rs-btn rs-btn-ghost" href="results.php?event=<?php echo (int) $eventId; ?>">Clear</a>
                <?php else: ?>
                    <span></span>
                <?php endif; ?>
            </form>

            <?php if ($selectedEvent && $eventStatus !== 'upcoming' && !empty($groups)): ?>
                <div class="rs-stats">
                    <div class="rs-stat"><small>Total votes</small><b><?php echo number_format($eventTotalVotes); ?></b></div>
                    <div class="rs-stat"><small>Categories</small><b><?php echo count($groups); ?></b></div>
                    <div class="rs-stat"><small>Nominees</small><b><?php echo number_format($nomineeTotal); ?></b></div>
                    <div class="rs-stat"><small>Showing</small><b><?php echo count($visible); ?> <span style="font-size:14px;color:#6b7385;font-weight:600;">of <?php echo count($groups); ?></span></b></div>
                </div>
            <?php endif; ?>

            <?php if ($eventStatus === 'upcoming'): ?>
                <div class="rs-empty">
                    <h3>Voting hasn't started yet</h3>
                    <p>Results will appear here once voting opens.</p>
                </div>

            <?php elseif (empty($groups)): ?>
                <div class="rs-empty">
                    <h3>No nominees yet</h3>
                    <p>No nominees have been added to this event.</p>
                </div>

            <?php elseif (empty($visible)): ?>
                <div class="rs-empty">
                    <h3>Nothing matches “<?php echo h($q); ?>”</h3>
                    <p>Try a shorter word, check the spelling, or choose a different event.</p>
                    <a class="rs-back" href="results.php?event=<?php echo (int) $eventId; ?>">← Show all categories</a>
                </div>

            <?php else: ?>
                <?php if ($singleCategoryView): ?>
                    <a class="rs-back" href="results.php?event=<?php echo (int) $eventId; ?>">← All categories</a>
                <?php endif; ?>

                <div class="rs-grid">
                    <?php foreach ($visible as $g): ?>
                        <?php
                            $leaders = array_values(array_filter($g['rows'], function ($r) {
                                return $r['rank'] === 1 && $r['total_votes'] > 0;
                            }));
                            $rowsToShow = $singleCategoryView ? $g['rows'] : array_slice($g['rows'], 0, 5);
                            $myCandidateId = $myVotes[$g['id']] ?? null;
                        ?>
                        <article class="rs-card">
                            <header class="rs-card-head">
                                <h3><?php echo h($g['name']); ?></h3>
                                <p>
                                    <?php echo number_format($g['total']); ?> votes ·
                                    <?php echo count($g['rows']); ?> nominee<?php echo count($g['rows']) === 1 ? '' : 's'; ?>
                                </p>

                                <?php if ($eventStatus === 'closed' && count($leaders) === 1): ?>
                                    <div class="rs-leader">🏆 Winner: <?php echo h($leaders[0]['full_name']); ?></div>
                                <?php elseif ($eventStatus === 'closed' && count($leaders) > 1): ?>
                                    <div class="rs-leader tie">🤝 Tie: <?php echo h(implode(', ', array_column($leaders, 'full_name'))); ?></div>
                                <?php elseif ($eventStatus === 'active' && count($leaders) === 1): ?>
                                    <div class="rs-leader leading">Leading now: <?php echo h($leaders[0]['full_name']); ?></div>
                                <?php elseif ($g['total'] === 0): ?>
                                    <div class="rs-leader tie">No votes yet in this category.</div>
                                <?php endif; ?>
                            </header>

                            <div class="rs-rows">
                                <?php foreach ($rowsToShow as $r): ?>
                                    <?php
                                        $pct = $g['total'] > 0 ? round(($r['total_votes'] / $g['total']) * 100, 1) : 0;
                                        $isMatch = ($q !== '' && text_contains($r['full_name'], $q));
                                        $isMine = ($myCandidateId === $r['id']);
                                        $medalIcon = medal($r['rank']);
                                        $subtitle = implode(' · ', array_filter([$r['tribe'], $r['state']]));
                                    ?>
                                    <div class="rs-row" style="<?php echo $isMatch ? 'background:#fffbea;margin:0 -20px;padding-left:20px;padding-right:20px;' : ''; ?>">
                                        <?php if ($medalIcon): ?>
                                            <div class="rs-rank medal" aria-label="Rank <?php echo (int) $r['rank']; ?>"><?php echo $medalIcon; ?></div>
                                        <?php else: ?>
                                            <div class="rs-rank"><?php echo (int) $r['rank']; ?></div>
                                        <?php endif; ?>

                                        <div class="rs-avatar">
                                            <?php if (!empty($r['profile_image'])): ?>
                                                <img src="<?php echo h($r['profile_image']); ?>" alt="">
                                            <?php else: ?>
                                                <?php echo h(initials_of($r['full_name'])); ?>
                                            <?php endif; ?>
                                        </div>

                                        <div class="rs-name">
                                            <b>
                                                <?php echo h($r['full_name']); ?>
                                                <?php if ($isMine): ?><span class="rs-mine">Your vote</span><?php endif; ?>
                                            </b>
                                            <small><?php echo h($subtitle !== '' ? $subtitle : ' '); ?></small>
                                        </div>

                                        <div class="rs-figure">
                                            <b><?php echo number_format($r['total_votes']); ?></b>
                                            <small><?php echo $pct; ?>%</small>
                                        </div>

                                        <div class="rs-bar" aria-hidden="true">
                                            <i style="width:<?php echo min(100, max($pct > 0 ? 2 : 0, $pct)); ?>%"></i>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <?php if (!$singleCategoryView && count($g['rows']) > 5): ?>
                                <footer class="rs-card-foot">
                                    <span>Top 5 of <?php echo count($g['rows']); ?></span>
                                    <a href="results.php?event=<?php echo (int) $eventId; ?>&category=<?php echo urlencode($g['slug']); ?>">See all nominees →</a>
                                </footer>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

        <?php endif; ?>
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