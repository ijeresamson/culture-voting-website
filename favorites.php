<?php
/**
 * CultureVote - My Favorites (voter portal)
 * Lives in front-end/, alongside dashboard.php etc.
 *
 * Doubles as the toggle API (POST action=toggle) called from both this
 * page's own "Remove" buttons AND from candidates.php's "Save" buttons -
 * one endpoint, reused everywhere a favorite gets added or removed.
 *
 * Needs the `favorites` table from add-country-and-favorites.sql.
 */

$isApiRequest = ($_SERVER['REQUEST_METHOD'] === 'POST');

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', $isApiRequest ? 0 : 1);

require_once __DIR__ . '/config/db-config.php';

if (empty($_SESSION['user_id'])) {
    if ($isApiRequest) {
        header('Content-Type: application/json');
        http_response_code(401);
        echo json_encode(['success' => false, 'errors' => ['Please log in again.']]);
        exit;
    }
    header('Location: login.php');
    exit;
}

function h($str) { return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8'); }
function initials($name) {
    $parts = preg_split('/\s+/', trim($name));
    return strtoupper(($parts[0][0] ?? '') . ($parts[1][0] ?? ''));
}

$userId = (int) $_SESSION['user_id'];

// ============================================================================
// API: toggle a favorite on/off
// ============================================================================

if ($isApiRequest) {
    ob_start();
    try {
        $action = $_POST['action'] ?? $_GET['action'] ?? '';
        $candidateId = (int) ($_POST['candidate_id'] ?? 0);

        if ($action !== 'toggle' || $candidateId <= 0) {
            $response = ['success' => false, 'errors' => ['Invalid request']];
        } else {
            $stmt = $pdo->prepare('SELECT id FROM favorites WHERE user_id = ? AND candidate_id = ?');
            $stmt->execute([$userId, $candidateId]);
            $existing = $stmt->fetch();

            if ($existing) {
                $pdo->prepare('DELETE FROM favorites WHERE id = ?')->execute([$existing['id']]);
                $response = ['success' => true, 'favorited' => false];
            } else {
                $pdo->prepare('INSERT INTO favorites (user_id, candidate_id, created_at) VALUES (?, ?, NOW())')
                    ->execute([$userId, $candidateId]);
                $response = ['success' => true, 'favorited' => true];
            }
        }

        $buffered = ob_get_clean();
        if ($buffered !== '' && $buffered !== false) {
            error_log('STRAY OUTPUT during favorite toggle: ' . $buffered);
        }
        header('Content-Type: application/json');
        echo json_encode($response);
    } catch (Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        error_log('FAVORITE TOGGLE ERROR: ' . $e->getMessage());
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'errors' => ['Something went wrong. Please try again.']]);
    }
    exit;
}

// ============================================================================
// PAGE DISPLAY
// ============================================================================

$stmt = $pdo->prepare('SELECT id, full_name, status FROM users WHERE id = ?');
$stmt->execute([$userId]);
$currentUser = $stmt->fetch();

if (!$currentUser || $currentUser['status'] !== 'active') {
    session_unset();
    session_destroy();
    header('Location: login.php');
    exit;
}

$firstName = explode(' ', trim($currentUser['full_name']))[0];
$avatarInitial = strtoupper(substr(trim($currentUser['full_name']), 0, 1)) ?: 'U';

$favorites = [];
try {
    $stmt = $pdo->prepare('
        SELECT c.id, c.full_name, c.slug, c.profile_image, cat.name AS category_name
        FROM favorites f
        JOIN candidates c ON c.id = f.candidate_id
        JOIN categories cat ON cat.id = c.category_id
        WHERE f.user_id = ? AND c.status = 1
        ORDER BY f.created_at DESC
    ');
    $stmt->execute([$userId]);
    $favorites = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('FAVORITES QUERY ERROR: ' . $e->getMessage());
}

?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>My Favorites | CultureVote</title>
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
        <a href="results.php">🏆 &nbsp;Results</a>
        <div class="nav-title">MY VOTING</div>
        <a href="history.php">📋 &nbsp;Voting History</a>
        <a class="active" href="favorites.php">❤️ &nbsp;My Favorites</a>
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
            <div><div class="title">My Favorites</div><div class="sub">CultureVote voter portal</div></div>
        </div>
        <div class="user">
            <button class="bell" onclick="location.href='notifications.php'">🔔</button>
            <a href="profile.php"><div class="avatar"><?php echo h($avatarInitial); ?></div></a>
            <span><b><?php echo h($firstName); ?></b><br><small class="muted">Voter account</small></span>
        </div>
    </header>

    <section class="content">
        <div class="head">
            <div><h1>My Favorites</h1><p>Quickly return to candidates you have saved.</p></div>
        </div>

        <div class="grid three" id="favoritesGrid">
            <?php if (empty($favorites)): ?>
                <p class="muted">You haven't saved any candidates yet. <a href="../candidates.php">Browse candidates →</a></p>
            <?php else: ?>
                <?php foreach ($favorites as $fav): ?>
                    <div class="card candidate" data-candidate-id="<?php echo (int) $fav['id']; ?>">
                        <?php if (!empty($fav['profile_image'])): ?>
                            <div class="photo" style="background-image:url('<?php echo h('../' . $fav['profile_image']); ?>'); background-size:cover; background-position:center;"></div>
                        <?php else: ?>
                            <div class="photo"><?php echo h(initials($fav['full_name'])); ?></div>
                        <?php endif; ?>
                        <div class="candidatebody">
                            <h3><?php echo h($fav['full_name']); ?></h3>
                            <p><?php echo h($fav['category_name']); ?></p>
                            <a class="btn primary" href="../candidate.php?slug=<?php echo urlencode($fav['slug']); ?>">View Candidate</a>
                            <button class="btn light remove-fav-btn" data-id="<?php echo (int) $fav['id']; ?>">♥ Saved</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>
</main>
</body>
<script>
document.querySelectorAll('.remove-fav-btn').forEach(btn => {
    btn.addEventListener('click', async () => {
        const candidateId = btn.dataset.id;
        btn.disabled = true;
        try {
            const body = new URLSearchParams({ action: 'toggle', candidate_id: candidateId });
            const response = await fetch('favorites.php?action=toggle', { method: 'POST', body });
            const raw = await response.text();
            const data = JSON.parse(raw);
            if (data.success && !data.favorited) {
                btn.closest('.card').remove();
                if (!document.querySelector('#favoritesGrid .card')) {
                    document.getElementById('favoritesGrid').innerHTML = '<p class="muted">You haven\'t saved any candidates yet. <a href="../candidates.php">Browse candidates →</a></p>';
                }
            }
        } catch (e) {
            console.error(e);
            alert('Server error. Please try again.');
            btn.disabled = false;
        }
    });
});
</script>
<script src="./fornt-end/assets/js/app.js"></script>
</html>