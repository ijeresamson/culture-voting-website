<?php
/**
 * CultureVote - Homepage
 *
 * Pulls live data instead of the old hardcoded HTML:
 *  - Featured Candidates: top 4 by candidates.votes_count (already maintained
 *    on that table, so no need to aggregate the votes table live)
 *  - Popular Categories: categories ordered by how many active candidates
 *    they have
 *  - Stats bar: real counts from votes / candidates / categories / users
 *  - A small "active voting event" banner, since voting_events.status can
 *    be draft/upcoming/active/closed and knowing what's open to vote on
 *    right now is useful info the old static page never showed
 */

error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';

// ============================================================================
// HELPERS
// ============================================================================

function h($str) {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

function truncate($text, $length = 90) {
    $text = trim($text ?? '');
    if (strlen($text) <= $length) return $text;
    return rtrim(substr($text, 0, $length)) . '…';
}

function initials($name) {
    $parts = preg_split('/\s+/', trim($name));
    $first = $parts[0][0] ?? '';
    $second = $parts[1][0] ?? '';
    return strtoupper($first . $second);
}

function category_icon($nameOrSlug) {
    $s = strtolower($nameOrSlug);
    if (strpos($s, 'beauty') !== false || strpos($s, 'queen') !== false) return '♛';
    if (strpos($s, 'leader') !== false || strpos($s, 'chief') !== false || strpos($s, 'king') !== false) return '♜';
    if (strpos($s, 'talent') !== false || strpos($s, 'music') !== false || strpos($s, 'art') !== false) return '♫';
    if (strpos($s, 'impact') !== false || strpos($s, 'community') !== false) return '✦';
    if (strpos($s, 'sport') !== false) return '⚑';
    if (strpos($s, 'fashion') !== false || strpos($s, 'style') !== false) return '✂';
    return '✦';
}

// ============================================================================
// DATA
// ============================================================================

$stats = ['votes' => 0, 'candidates' => 0, 'categories' => 0, 'users' => 0];
$featuredCandidates = [];
$popularCategories = [];
$activeEvent = null;

try {
    $stats['votes'] = (int) $pdo->query('SELECT COUNT(*) FROM votes')->fetchColumn();
    $stats['candidates'] = (int) $pdo->query('SELECT COUNT(*) FROM candidates WHERE status = 1')->fetchColumn();
    $stats['categories'] = (int) $pdo->query('SELECT COUNT(*) FROM categories WHERE status = 1')->fetchColumn();
    $stats['users'] = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
} catch (PDOException $e) {
    error_log('HOMEPAGE STATS ERROR: ' . $e->getMessage());
}

try {
    $stmt = $pdo->query('
        SELECT c.id, c.full_name, c.slug, c.tribe, c.profile_image, c.votes_count,
               cat.name AS category_name
        FROM candidates c
        JOIN categories cat ON cat.id = c.category_id
        JOIN voting_events ev ON ev.id = c.event_id AND ev.status <> "draft"
        WHERE c.status = 1
        ORDER BY c.votes_count DESC, c.created_at DESC
        LIMIT 4
    ');
    $featuredCandidates = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('HOMEPAGE CANDIDATES ERROR: ' . $e->getMessage());
}

try {
    $stmt = $pdo->query('
        SELECT cat.id, cat.name, cat.slug, cat.description,
               COUNT(c.id) AS candidate_count
        FROM categories cat
        LEFT JOIN candidates c ON c.category_id = cat.id AND c.status = 1
        WHERE cat.status = 1
        GROUP BY cat.id, cat.name, cat.slug, cat.description
        ORDER BY candidate_count DESC, cat.id ASC
        LIMIT 4
    ');
    $popularCategories = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('HOMEPAGE CATEGORIES ERROR: ' . $e->getMessage());
}

try {
    $stmt = $pdo->query("
        SELECT id, name, slug, end_date
        FROM voting_events
        WHERE status = 'active'
        ORDER BY end_date ASC
        LIMIT 1
    ");
    $activeEvent = $stmt->fetch() ?: null;
} catch (PDOException $e) {
    error_log('HOMEPAGE EVENT ERROR: ' . $e->getMessage());
}

function format_count($n) {
    if ($n >= 1000) return round($n / 1000, 1) . 'K+';
    return (string) $n;
}

?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Home | CultureVote</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<header class="header">
    <div class="container nav">
        <a class="logo" href="index.php">CULTURE<span>VOTE</span></a>
        <nav class="navlinks">
            <a class="active" href="index.php">Home</a>
            <a href="user-categories.php">Categories</a>
            <a href="user-results.php">Results</a>
            <a href="about.php">About</a>
            <a href="contact.php">Contact</a>
        </nav>
        <div class="actions">
            <a class="btn dark" href="login.php">Login</a>
            <a class="btn gold" href="register.php">Register</a>
            <button class="menu">☰</button>
        </div>
    </div>
</header>

<section class="hero">
    <div class="container hero-content">
        <div class="eyebrow">Our Culture • Our People • Our Voice</div>
        <h1>Celebrate Our Culture. Support Our Icons.</h1>
        <p>Discover inspiring cultural personalities, explore voting categories and support the people representing our heritage and communities.</p>
        <div class="buttons">
            <a class="btn gold" href="login.php">Vote Now →</a>
            <a class="btn dark" href="categories.php">Explore Categories</a>
        </div>

        <?php if ($activeEvent): ?>
        <?php
            $daysLeft = null;
            if (!empty($activeEvent['end_date'])) {
                $diff = strtotime($activeEvent['end_date']) - time();
                $daysLeft = $diff > 0 ? ceil($diff / 86400) : 0;
            }
        ?>
        <div style="margin-top:24px; display:inline-flex; align-items:center; gap:10px; background:rgba(255,255,255,0.15); border:1px solid rgba(255,255,255,0.3); padding:10px 18px; border-radius:999px; font-size:13px;">
            <span>🗳️ Voting is open: <strong><?php echo h($activeEvent['name']); ?></strong></span>
            <?php if ($daysLeft !== null): ?>
                <span>• <?php echo $daysLeft > 0 ? "$daysLeft day" . ($daysLeft == 1 ? '' : 's') . " left" : "Closing today"; ?></span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</section>

<div class="stats">
    <div class="stat"><strong><?php echo format_count($stats['categories']); ?></strong><span>Categories</span></div>
    <div class="stat"><strong><?php echo format_count($stats['candidates']); ?></strong><span>Candidates</span></div>
    <div class="stat"><strong><?php echo format_count($stats['votes']); ?></strong><span>Votes Cast</span></div>
    <div class="stat"><strong><?php echo format_count($stats['users']); ?></strong><span>Registered Voters</span></div>
</div>

<section class="section">
    <div class="container">
        <div class="head">
            <div><h2>Popular Categories</h2><p>Explore categories where your voice can make a difference.</p></div>
            <a class="btn dark" href="categories.php">View All</a>
        </div>
        <div class="grid4">
            <?php if (empty($popularCategories)): ?>
                <p class="muted">No categories yet — check back soon.</p>
            <?php else: ?>
                <?php foreach ($popularCategories as $cat): ?>
                <div class="category">
                    <div class="icon"><?php echo category_icon($cat['name']); ?></div>
                    <h3><?php echo h($cat['name']); ?></h3>
                    <p><?php echo h(truncate($cat['description'] ?: 'Explore this category and cast your vote.', 90)); ?></p>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="section dark-section">
    <div class="container">
        <div class="head">
            <div><h2>Featured Candidates</h2><p>The current top-voted nominees across all categories.</p></div>
            <a class="btn gold" href="login.php">All Candidates</a>
        </div>
        <div class="grid4">
            <?php if (empty($featuredCandidates)): ?>
                <p class="muted">No candidates yet — check back soon.</p>
            <?php else: ?>
                <?php foreach ($featuredCandidates as $candidate): ?>
                <div class="card">
                    <?php if (!empty($candidate['profile_image'])): ?>
                        <div class="photo" style="background-image:url('<?php echo h($candidate['profile_image']); ?>'); background-size:cover; background-position:center;"></div>
                    <?php else: ?>
                        <div class="photo"><?php echo h(initials($candidate['full_name'])); ?></div>
                    <?php endif; ?>
                    <div class="body">
                        <h3><?php echo h($candidate['full_name']); ?></h3>
                        <p class="muted"><?php echo h($candidate['category_name']); ?><?php echo $candidate['tribe'] ? ' • ' . h($candidate['tribe']) : ''; ?></p>
                        <p class="muted" style="font-size:12px;"><?php echo number_format((int)$candidate['votes_count']); ?> votes</p>
                        <div class="actions-row">
                            
<div class="actions-row">
    <?php if (empty($_SESSION['user_id'])): ?>

        <!-- User is not logged in -->
        <a class="btn dark"
           href="login.php">
            Profile
        </a>

        <a class="btn gold"
           href="login.php">
            Vote
        </a>

    <?php else: ?>

        <!-- User is logged in -->
        <a class="btn dark"
           href="candidate.php?slug=<?php echo urlencode($candidate['slug']); ?>">
            Profile
        </a>

        <a class="btn gold"
           href="candidate.php?slug=<?php echo urlencode($candidate['slug']); ?>">
            Vote
        </a>
    <?php endif; ?>
</div>

                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="section">
    <div class="container">
        <div class="cta">
            <h2>Your Voice Matters</h2>
            <p>Join the community and support the cultural personalities you believe deserve recognition.</p>
            <a class="btn gold" href="register.php">Create Your Account</a>
        </div>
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