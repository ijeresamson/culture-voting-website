<?php
/**
 * CultureVote - Categories (public)
 * Save as categories.php at the PROJECT ROOT, next to index.php.
 *
 * Features:
 *  - filter by published event (drafts are never shown)
 *  - search by category name or description
 *  - each card shows the nominee count, a few nominee photos, and a link
 *    to candidates.php filtered to that category
 *  - categories with no nominees yet are shown as "coming soon"
 *
 * Links assume candidates.php accepts ?event=ID&category=SLUG. If your
 * candidates page uses different parameter names, change CANDIDATES_URL below.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';

const CANDIDATES_URL = 'candidates.php';

$isLoggedIn = !empty($_SESSION['user_id']);

function h($str)
{
    return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8');
}

/** A simple glyph per category, chosen from its name. */
function category_icon($name)
{
    $s = strtolower((string) $name);
    $map = [
        'beauty'    => '♛',
        'queen'     => '♛',
        'king'      => '♜',
        'leader'    => '♜',
        'chief'     => '♜',
        'talent'    => '♫',
        'music'     => '♫',
        'art'       => '✎',
        'impact'    => '✦',
        'community' => '✦',
        'sport'     => '⚑',
        'fashion'   => '✂',
        'style'     => '✂',
    ];
    foreach ($map as $key => $icon) {
        if (strpos($s, $key) !== false) {
            return $icon;
        }
    }
    return '★';
}

$eventId = (int) ($_GET['event'] ?? 0);
$q = trim((string) ($_GET['q'] ?? ''));
$q = function_exists('mb_substr') ? mb_substr($q, 0, 100) : substr($q, 0, 100);

// ---- Published events only ----
$events = [];
try {
    $events = $pdo->query("
        SELECT id, name, status FROM voting_events
        WHERE status <> 'draft'
        ORDER BY FIELD(status, 'active', 'upcoming', 'closed'), end_date DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('PUBLIC CATEGORIES EVENTS ERROR: ' . $e->getMessage());
}

$selectedEvent = null;
foreach ($events as $ev) {
    if ((int) $ev['id'] === $eventId) {
        $selectedEvent = $ev;
        break;
    }
}
if ($eventId > 0 && !$selectedEvent) {
    $eventId = 0; // unknown event in the URL: show all
}

// ---- Categories with nominee counts ----
$categories = [];
try {
    $params = [];
    $eventJoin = "c.event_id IN (SELECT id FROM voting_events WHERE status <> 'draft')";
    if ($eventId > 0) {
        $eventJoin = 'c.event_id = ?';
        $params[] = $eventId;
    }
    $stmt = $pdo->prepare("
        SELECT cat.id, cat.name, cat.slug, cat.description,
               COUNT(c.id) AS candidate_count
        FROM categories cat
        LEFT JOIN candidates c ON c.category_id = cat.id AND c.status = 1 AND $eventJoin
        WHERE cat.status = 1
        GROUP BY cat.id, cat.name, cat.slug, cat.description
        ORDER BY cat.name ASC
    ");
    $stmt->execute($params);
    $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('PUBLIC CATEGORIES ERROR: ' . $e->getMessage());
}

// ---- A few nominee photos per category (for the card preview) ----
$previews = [];
if (!empty($categories)) {
    try {
        $params = [];
        $eventWhere = "c.event_id IN (SELECT id FROM voting_events WHERE status <> 'draft')";
        if ($eventId > 0) {
            $eventWhere = 'c.event_id = ?';
            $params[] = $eventId;
        }
        $stmt = $pdo->prepare("
            SELECT c.category_id, c.full_name, c.profile_image, c.votes_count
            FROM candidates c
            WHERE c.status = 1 AND $eventWhere
            ORDER BY c.category_id, c.votes_count DESC, c.full_name ASC
        ");
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cid = (int) $row['category_id'];
            if (!isset($previews[$cid])) {
                $previews[$cid] = [];
            }
            if (count($previews[$cid]) < 4) {
                $previews[$cid][] = $row;
            }
        }
    } catch (PDOException $e) {
        error_log('PUBLIC CATEGORIES PREVIEW ERROR: ' . $e->getMessage());
    }
}

// ---- Search (name or description) ----
$visible = array_values(array_filter($categories, function ($cat) use ($q) {
    if ($q === '') {
        return true;
    }
    $hay = $cat['name'] . ' ' . ($cat['description'] ?? '');
    return function_exists('mb_stripos')
        ? mb_stripos($hay, $q) !== false
        : stripos($hay, $q) !== false;
}));

$totalNominees = 0;
$withNominees = 0;
foreach ($categories as $cat) {
    $totalNominees += (int) $cat['candidate_count'];
    if ((int) $cat['candidate_count'] > 0) {
        $withNominees++;
    }
}

function categories_link($eventId, $slug)
{
    $params = ['category' => $slug];
    if ($eventId > 0) {
        $params['event'] = $eventId;
    }
    return CANDIDATES_URL . '?' . http_build_query($params);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Categories | CultureVote</title>
<link rel="stylesheet" href="assets/css/style.css">
<style>
    .cg-toolbar { background:#fff; border:1px solid #e6e9ef; border-radius:14px; padding:14px; display:grid; grid-template-columns: minmax(180px, 1fr) 2fr; gap:10px; box-shadow:0 1px 2px rgba(16,24,40,.04); }
    .cg-toolbar select, .cg-toolbar input[type=search] { width:100%; padding:11px 12px; border:1px solid #d7dce5; border-radius:10px; font:inherit; background:#fff; }
    .cg-toolbar select:focus, .cg-toolbar input:focus { outline:2px solid #f5b91b; outline-offset:1px; border-color:transparent; }
    @media (max-width: 700px) { .cg-toolbar { grid-template-columns: 1fr; } }

    .cg-stats { display:grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap:14px; margin:22px 0 8px; }
    .cg-stat { background:#fff; border:1px solid #e6e9ef; border-radius:14px; padding:16px 18px; }
    .cg-stat small { display:block; color:#6b7385; font-size:12px; text-transform:uppercase; letter-spacing:.06em; }
    .cg-stat b { display:block; font-size:26px; margin-top:4px; color:#1b2230; }

    .cg-grid { display:grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap:20px; margin-top:22px; }
    .cg-card { background:#fff; border:1px solid #e6e9ef; border-radius:16px; padding:22px; display:flex; flex-direction:column; box-shadow:0 1px 2px rgba(16,24,40,.04); transition: transform .15s ease, box-shadow .15s ease, border-color .15s ease; }
    .cg-card:hover { transform: translateY(-3px); box-shadow:0 10px 24px rgba(16,24,40,.10); border-color:#f5b91b; }
    .cg-card.soon { opacity:.75; }
    .cg-card.soon:hover { transform:none; box-shadow:0 1px 2px rgba(16,24,40,.04); border-color:#e6e9ef; }

    .cg-top { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; }
    .cg-icon { width:48px; height:48px; border-radius:14px; background:linear-gradient(135deg,#fff3c4,#ffd76a); color:#6b4f00; display:flex; align-items:center; justify-content:center; font-size:22px; flex-shrink:0; }
    .cg-count { font-size:12px; font-weight:700; padding:5px 10px; border-radius:999px; background:#f1f3f7; color:#34405a; white-space:nowrap; }
    .cg-count.has { background:#e8f8ee; color:#1e7b45; }

    .cg-card h3 { margin:16px 0 6px; font-size:19px; color:#1b2230; }
    .cg-card p.desc { margin:0; color:#5b6378; font-size:14px; line-height:1.55; min-height:44px; }

    .cg-faces { display:flex; align-items:center; margin:16px 0 4px; min-height:36px; }
    .cg-face { width:36px; height:36px; border-radius:50%; border:2px solid #fff; margin-left:-10px; overflow:hidden; background:#667eea; color:#fff; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:12px; }
    .cg-face:first-child { margin-left:0; }
    .cg-face img { width:100%; height:100%; object-fit:cover; display:block; }
    .cg-faces-more { margin-left:8px; font-size:12px; color:#6b7385; }

    .cg-foot { margin-top:auto; padding-top:16px; display:flex; justify-content:space-between; align-items:center; gap:10px; }
    .cg-link { display:inline-flex; align-items:center; gap:6px; padding:10px 16px; border-radius:10px; background:#1b2230; color:#fff; font-weight:700; font-size:14px; text-decoration:none; }
    .cg-link:hover { background:#2b3648; }
    .cg-soon-label { font-size:13px; color:#6b7385; font-weight:600; }

    .cg-empty { background:#fff; border:1px dashed #d7dce5; border-radius:16px; padding:36px 24px; text-align:center; margin-top:24px; color:#4d5a70; }
    .cg-empty h3 { margin:0 0 8px; color:#1b2230; }
    .cg-reset { display:inline-block; margin-top:14px; color:#1b2230; font-weight:700; text-decoration:none; }
</style>
</head>
<body>
<header class="header">
    <div class="container nav">
        <a class="logo" href="index.php">CULTURE<span>VOTE</span></a>
        <nav class="navlinks">
            <a href="index.php">Home</a>
            <a class="active" href="user-categories.php">Categories</a>
            <a href="user-results.php">Results</a>
            <a href="about.php">About</a>
            <a href="contact.php">Contact</a>
        </nav>
        <div class="actions">
            <?php if ($isLoggedIn): ?>
                <a class="btn dark" href="front-end/dashboard.php">Dashboard</a>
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
        <div class="eyebrow">Where Your Voice Counts</div>
        <h1>Categories</h1>
        <p>Browse every voting category and meet the nominees competing in each one.</p>
    </div>
</section>

<section class="section">
    <div class="container">

        <form method="GET" class="cg-toolbar" role="search" id="catForm">
            <select name="event" aria-label="Event" onchange="this.form.submit()">
                <option value="0">All events</option>
                <?php foreach ($events as $ev): ?>
                    <option value="<?php echo (int) $ev['id']; ?>" <?php echo $eventId === (int) $ev['id'] ? 'selected' : ''; ?>>
                        <?php echo h($ev['name']); ?><?php echo $ev['status'] === 'active' ? ' (live)' : ''; ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input type="search" id="catSearch" name="q" value="<?php echo h($q); ?>" placeholder="Search categories…" aria-label="Search categories">
        </form>

        <div class="cg-stats">
            <div class="cg-stat"><small>Categories</small><b><?php echo count($categories); ?></b></div>
            <div class="cg-stat"><small>Nominees</small><b><?php echo number_format($totalNominees); ?></b></div>
            <div class="cg-stat"><small>Open for voting</small><b><?php echo $withNominees; ?></b></div>
            <div class="cg-stat"><small>Showing</small><b><?php echo count($visible); ?></b></div>
        </div>

        <?php if (empty($categories)): ?>
            <div class="cg-empty">
                <h3>No categories yet</h3>
                <p>Categories will appear here once they've been published.</p>
            </div>
        <?php elseif (empty($visible)): ?>
            <div class="cg-empty">
                <h3>No categories match “<?php echo h($q); ?>”</h3>
                <p>Try a different word, or clear the search to see everything.</p>
                <a class="cg-reset" href="categories.php<?php echo $eventId > 0 ? '?event=' . (int) $eventId : ''; ?>">Clear search</a>
            </div>
        <?php else: ?>
            <div class="cg-grid">
                <?php foreach ($visible as $cat): ?>
                    <?php
                        $cid = (int) $cat['id'];
                        $count = (int) $cat['candidate_count'];
                        $faces = $previews[$cid] ?? [];
                        $moreCount = max(0, $count - count($faces));
                    ?>
                    <article class="cg-card<?php echo $count === 0 ? ' soon' : ''; ?>">
                        <div class="cg-top">
                            <div class="cg-icon" aria-hidden="true"><?php echo category_icon($cat['name']); ?></div>
                            <span class="cg-count<?php echo $count > 0 ? ' has' : ''; ?>">
                                <?php echo $count; ?> nominee<?php echo $count === 1 ? '' : 's'; ?>
                            </span>
                        </div>

                        <h3><?php echo h($cat['name']); ?></h3>
                        <p class="desc"><?php echo h($cat['description'] ?: 'Celebrate the people shaping this category and support your favourite nominee.'); ?></p>

                        <?php if (!empty($faces)): ?>
                            <div class="cg-faces" aria-label="Some nominees in this category">
                                <?php foreach ($faces as $f): ?>
                                    <div class="cg-face" title="<?php echo h($f['full_name']); ?>">
                                        <?php if (!empty($f['profile_image'])): ?>
                                            <img src="<?php echo h($f['profile_image']); ?>" alt="">
                                        <?php else: ?>
                                            <?php echo h(strtoupper(substr($f['full_name'], 0, 1))); ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                                <?php if ($moreCount > 0): ?>
                                    <span class="cg-faces-more">+<?php echo $moreCount; ?> more</span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <div class="cg-foot">
                            <?php if ($count > 0): ?>
                                <a class="cg-link" href="login.php">View nominees →</a>
                            <?php else: ?>
                                <span class="cg-soon-label">Nominees coming soon</span>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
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
                <a href="categories.php">Categories</a>
                <a href="results.php">Results</a>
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