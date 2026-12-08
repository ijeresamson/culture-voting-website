<?php
/**
 * CultureVote - Public About page
 * Save as about.php in the project root, beside index.php and contact.php.
 *
 * The hero title and the "Why We Exist" body come from the `settings` table
 * (keys about_title and about_content), so edits in the admin About Page
 * show here straight away. If a value is empty or the database can't be
 * read, the original text is used.
 *
 * Body text: separate paragraphs with a blank line.
 */

error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';

function h($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

$heroTitle = 'Our Culture. Our People. Our Voice.';
$bodyText = "CultureVote brings cultural competitions and community recognition into one accessible platform.\n\n"
    . "Our goal is to make discovering nominees, participating in voting and following results simple and transparent.";

try {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('about_title', 'about_content')");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $value = trim((string) $r['setting_value']);
        if ($value === '') continue;
        if ($r['setting_key'] === 'about_title') $heroTitle = $value;
        if ($r['setting_key'] === 'about_content') $bodyText = $value;
    }
} catch (PDOException $e) {
    error_log('ABOUT PAGE SETTINGS ERROR: ' . $e->getMessage());
}

$paragraphs = array_values(array_filter(
    array_map('trim', preg_split('/\R{2,}/', $bodyText)),
    'strlen'
));
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>About | CultureVote</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<header class="header">
    <div class="container nav">
        <a class="logo" href="index.php">CULTURE<span>VOTE</span></a>
        <nav class="navlinks">
            <a href="index.php">Home</a>
            <a href="user-categories.php">Categories</a>
            <a href="user-results.php">Results</a>
            <a class="active" href="about.php">About</a>
            <a href="contact.php">Contact</a>
        </nav>
        <div class="actions">
            <a class="btn dark" href="login.php">Login</a>
            <a class="btn gold" href="register.php">Register</a>
            <button class="menu">☰</button>
        </div>
    </div>
</header>

<section class="pagehero">
    <div class="container">
        <div class="eyebrow">About CultureVote</div>
        <h1><?php echo h($heroTitle); ?></h1>
        <p>A platform designed to celebrate cultural identity and give communities a simple way to support their nominees.</p>
    </div>
</section>

<section class="section">
    <div class="container about">
        <div>
            <div class="eyebrow">Why We Exist</div>
            <h2>Celebrating the people who keep culture alive.</h2>
            <?php foreach ($paragraphs as $p): ?>
                <p><?php echo nl2br(h($p)); ?></p>
            <?php endforeach; ?>
        </div>
        <div class="about-box">
            <div>
                <div style="font-size:70px;color:#f5b91b">◉</div>
                <h2>Culture • Community • Recognition</h2>
                <p style="color:#a8b0b5">Built for modern cultural awards.</p>
            </div>
        </div>
    </div>
</section>

<section class="section">
    <div class="container">
        <div class="head">
            <div><h2>What We Value</h2><p>The principles behind the platform.</p></div>
        </div>
        <div class="grid3">
            <div class="feature">
                <div class="icon">✓</div>
                <h3>Transparency</h3>
                <p>Clear categories, nominees and results help voters understand the competition.</p>
            </div>
            <div class="feature">
                <div class="icon">◉</div>
                <h3>Community</h3>
                <p>A space where people can support culture and the people representing it.</p>
            </div>
            <div class="feature">
                <div class="icon">♛</div>
                <h3>Recognition</h3>
                <p>Great cultural contributions deserve a platform where communities can celebrate them.</p>
            </div>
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