<?php
/**
 * CultureVote - Candidate profile and voting API.
 * Place in the project root beside login.php and candidates.php.
 */
$isApiRequest = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('display_errors', $isApiRequest ? '0' : '1');

require_once __DIR__ . '/config/db-config.php';

if (!function_exists('cv_h')) {
    function cv_h($value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('cv_initials')) {
    function cv_initials(string $name): string {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        return strtoupper(substr($parts[0] ?? '', 0, 1) . substr($parts[1] ?? '', 0, 1));
    }
}
function cv_json(array $payload, int $status = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function cv_vote_reference(): string {
    return 'CV-' . strtoupper(bin2hex(random_bytes(6)));
}
function cv_try_admin_log(PDO $pdo, int $userId, string $action, string $details): void {
    // Audit logging must not make a valid vote fail if the optional log table differs.
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO admin_logs (action, details, user_email, created_at)
             VALUES (?, ?, (SELECT email FROM users WHERE id = ?), NOW())'
        );
        $stmt->execute([$action, $details, $userId]);
    } catch (Throwable $e) {
        error_log('CULTUREVOTE OPTIONAL ADMIN LOG: ' . $e->getMessage());
    }
}
function cv_update_user_vote_summary(PDO $pdo, int $userId, int $eventId, int $delta): void {
    // Do not rely on a unique index for ON DUPLICATE KEY UPDATE.
    $stmt = $pdo->prepare('SELECT id, total_votes FROM user_votes WHERE user_id = ? AND event_id = ? ORDER BY id ASC LIMIT 1 FOR UPDATE');
    $stmt->execute([$userId, $eventId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        $newTotal = max(0, (int)$row['total_votes'] + $delta);
        $update = $pdo->prepare('UPDATE user_votes SET total_votes = ?, last_vote_at = NOW(), updated_at = NOW() WHERE id = ?');
        $update->execute([$newTotal, (int)$row['id']]);
        // Clean up duplicate summary rows if any exist from earlier versions.
        $pdo->prepare('DELETE FROM user_votes WHERE user_id = ? AND event_id = ? AND id <> ?')
            ->execute([$userId, $eventId, (int)$row['id']]);
    } elseif ($delta > 0) {
        $insert = $pdo->prepare('INSERT INTO user_votes (user_id, event_id, total_votes, last_vote_at, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW(), NOW())');
        $insert->execute([$userId, $eventId, $delta]);
    }
}

/* ------------------------- Vote API ------------------------- */
if ($isApiRequest) {
    // Prevent PHP notices or accidental output from corrupting JSON.
    ob_start();

    try {
        if (empty($_SESSION['user_id'])) {
            cv_json(['success' => false, 'login_required' => true, 'errors' => ['Please log in to vote.']], 401);
        }

        $userId = (int)$_SESSION['user_id'];
        $candidateId = filter_input(INPUT_POST, 'candidate_id', FILTER_VALIDATE_INT);
        $intent = strtolower(trim((string)($_POST['intent'] ?? 'vote')));
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $sessionToken = (string)($_SESSION['csrf_token'] ?? '');

        if (!$candidateId || $candidateId < 1) {
            cv_json(['success' => false, 'errors' => ['Please select a valid candidate.']], 422);
        }
        if (!in_array($intent, ['vote', 'unvote'], true)) {
            cv_json(['success' => false, 'errors' => ['Invalid voting action.']], 422);
        }
        if ($sessionToken === '' || $postedToken === '' || !hash_equals($sessionToken, $postedToken)) {
            cv_json(['success' => false, 'errors' => ['Your session token has expired. Refresh the page and try again.']], 419);
        }

        $stmt = $pdo->prepare('SELECT status FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $voter = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$voter || $voter['status'] !== 'active') {
            cv_json(['success' => false, 'errors' => ['Your account is not eligible to vote right now.']], 403);
        }

        $stmt = $pdo->prepare(
            'SELECT c.id, c.event_id, c.category_id, c.status AS candidate_status,
                    e.status AS event_status
             FROM candidates c
             INNER JOIN voting_events e ON e.id = c.event_id
             WHERE c.id = ? LIMIT 1'
        );
        $stmt->execute([$candidateId]);
        $candidate = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$candidate || (int)$candidate['candidate_status'] !== 1) {
            cv_json(['success' => false, 'errors' => ['This candidate is not available for voting.']], 404);
        }
        if ($candidate['event_status'] !== 'active') {
            cv_json(['success' => false, 'errors' => ['Voting is not currently open for this event.']], 403);
        }

        $eventId = (int)$candidate['event_id'];
        $categoryId = (int)$candidate['category_id'];
        $pdo->beginTransaction();

        // Lock the candidate row to reduce concurrent vote changes in the same category.
        $lock = $pdo->prepare('SELECT id FROM candidates WHERE id = ? FOR UPDATE');
        $lock->execute([$candidateId]);

        $stmt = $pdo->prepare(
            'SELECT id, candidate_id FROM votes
             WHERE user_id = ? AND event_id = ? AND category_id = ?
             ORDER BY id ASC LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$userId, $eventId, $categoryId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($intent === 'unvote') {
            if (!$existing || (int)$existing['candidate_id'] !== $candidateId) {
                $pdo->rollBack();
                cv_json(['success' => true, 'action' => 'unchanged', 'votes_count' => (int)$pdo->query('SELECT votes_count FROM candidates WHERE id = ' . (int)$candidateId)->fetchColumn()]);
            }

            $delete = $pdo->prepare('DELETE FROM votes WHERE id = ?');
            $delete->execute([(int)$existing['id']]);
            $pdo->prepare('UPDATE candidates SET votes_count = GREATEST(votes_count - 1, 0) WHERE id = ?')->execute([$candidateId]);
            cv_update_user_vote_summary($pdo, $userId, $eventId, -1);
            cv_try_admin_log($pdo, $userId, 'Vote Removed', "Vote removed for candidate ID {$candidateId}");
            $pdo->commit();

            $countStmt = $pdo->prepare('SELECT votes_count FROM candidates WHERE id = ?');
            $countStmt->execute([$candidateId]);
            cv_json(['success' => true, 'action' => 'unvoted', 'votes_count' => (int)$countStmt->fetchColumn()]);
        }

        if ($existing && (int)$existing['candidate_id'] === $candidateId) {
            $pdo->commit();
            $countStmt = $pdo->prepare('SELECT votes_count FROM candidates WHERE id = ?');
            $countStmt->execute([$candidateId]);
            cv_json(['success' => true, 'action' => 'unchanged', 'votes_count' => (int)$countStmt->fetchColumn()]);
        }

        $previousCandidateId = $existing ? (int)$existing['candidate_id'] : null;

        if ($existing) {
            $update = $pdo->prepare('UPDATE votes SET candidate_id = ? WHERE id = ?');
            $update->execute([$candidateId, (int)$existing['id']]);
            $pdo->prepare('UPDATE candidates SET votes_count = GREATEST(votes_count - 1, 0) WHERE id = ?')->execute([$previousCandidateId]);
            $pdo->prepare('UPDATE candidates SET votes_count = votes_count + 1 WHERE id = ?')->execute([$candidateId]);
            cv_try_admin_log($pdo, $userId, 'Vote Changed', "Vote switched from candidate ID {$previousCandidateId} to {$candidateId}");
            $action = 'switched';
        } else {
            $reference = cv_vote_reference();
            $insert = $pdo->prepare(
                'INSERT INTO votes
                 (user_id, event_id, category_id, candidate_id, vote_reference, ip_address, user_agent, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
            );
            $insert->execute([
                $userId, $eventId, $categoryId, $candidateId, $reference,
                substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
                substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000)
            ]);
            $pdo->prepare('UPDATE candidates SET votes_count = votes_count + 1 WHERE id = ?')->execute([$candidateId]);
            cv_update_user_vote_summary($pdo, $userId, $eventId, 1);
            cv_try_admin_log($pdo, $userId, 'Vote Cast', "Vote cast for candidate ID {$candidateId} (ref {$reference})");
            $action = 'voted';
        }

        $pdo->commit();

        $countStmt = $pdo->prepare('SELECT votes_count FROM candidates WHERE id = ?');
        $countStmt->execute([$candidateId]);
        $newCount = (int)$countStmt->fetchColumn();

        $response = [
            'success' => true,
            'action' => $action,
            'votes_count' => $newCount,
            'previous_candidate_id' => $previousCandidateId
        ];
        if ($previousCandidateId) {
            $oldCount = $pdo->prepare('SELECT votes_count FROM candidates WHERE id = ?');
            $oldCount->execute([$previousCandidateId]);
            $response['previous_votes_count'] = (int)$oldCount->fetchColumn();
        }
        cv_json($response);
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('CULTUREVOTE VOTE API ERROR: ' . $e->getMessage());
        cv_json(['success' => false, 'errors' => ['The vote could not be saved. Please try again.']], 500);
    }
}

/* ------------------------- Candidate profile page ------------------------- */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$slug = trim((string)($_GET['slug'] ?? ''));
if ($slug === '') {
    header('Location: candidates.php');
    exit;
}

$stmt = $pdo->prepare(
    'SELECT c.*, cat.name AS category_name, e.name AS event_name, e.status AS event_status
     FROM candidates c
     INNER JOIN categories cat ON cat.id = c.category_id
     INNER JOIN voting_events e ON e.id = c.event_id
     WHERE c.slug = ? AND c.status = 1 LIMIT 1'
);
$stmt->execute([$slug]);
$candidate = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$candidate) {
    header('Location: candidates.php');
    exit;
}

$isLoggedIn = !empty($_SESSION['user_id']);
$userVote = null;
if ($isLoggedIn) {
    $stmt = $pdo->prepare('SELECT candidate_id FROM votes WHERE user_id = ? AND event_id = ? AND category_id = ? ORDER BY id ASC LIMIT 1');
    $stmt->execute([(int)$_SESSION['user_id'], (int)$candidate['event_id'], (int)$candidate['category_id']]);
    $value = $stmt->fetchColumn();
    $userVote = $value === false ? null : (int)$value;
}
$hasVotedForThis = $userVote === (int)$candidate['id'];
$votedForSomeoneElse = $userVote !== null && !$hasVotedForThis;
$votingOpen = $candidate['event_status'] === 'active';
$firstName = explode(' ', trim((string)$candidate['full_name']))[0] ?? 'candidate';
$others = [];
try {
    $stmt = $pdo->prepare(
        'SELECT id, full_name, slug, tribe, profile_image, votes_count
         FROM candidates
         WHERE category_id = ? AND event_id = ? AND status = 1 AND id <> ?
         ORDER BY full_name ASC LIMIT 4'
    );
    $stmt->execute([(int)$candidate['category_id'], (int)$candidate['event_id'], (int)$candidate['id']]);
    $others = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('CULTUREVOTE OTHER CANDIDATES ERROR: ' . $e->getMessage());
}
$tagline = !empty($candidate['title']) ? $candidate['title'] : 'Representing ' . $candidate['category_name'] . '.';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo cv_h($candidate['full_name']); ?> | CultureVote</title>
<link rel="stylesheet" href="./front-end/assets/css/style.css">
</head>
<body>
<header class="header">
    <div class="container nav">
        <a class="logo" href="index.php">CULTURE<span>VOTE</span></a>
        <nav class="navlinks">
            <a href="index.php">Home</a><a href="categories.php">Categories</a>
            <a class="active" href="candidates.php">Candidates</a><a href="results.php">Results</a>
            <a href="about.php">About</a><a href="contact.php">Contact</a>
        </nav>
        <div class="actions">
            <?php if ($isLoggedIn): ?>
                <a class="btn dark" href="fornt-end/dashboard.php">Dashboard</a>
            <?php else: ?>
                <a class="btn dark" href="login.php">Login</a><a class="btn gold" href="register.php">Register</a>
            <?php endif; ?>
            <button class="menu" type="button" aria-label="Open menu">☰</button>
        </div>
    </div>
</header>

<section class="pagehero"><div class="container">
    <a href="candidates.php" style="color:#f5b91b">← Back to Candidates</a>
    <div class="eyebrow" style="margin-top:18px">Candidate Profile</div>
    <h1><?php echo cv_h($candidate['full_name']); ?></h1>
    <p><?php echo cv_h($candidate['category_name']); ?><?php echo !empty($candidate['tribe']) ? ' • ' . cv_h($candidate['tribe']) : ''; ?></p>
</div></section>

<section class="section"><div class="container about">
    <div class="about-box"><div>
        <?php if (!empty($candidate['profile_image'])): ?>
            <div class="photo" style="width:280px;height:350px;border-radius:14px;background-image:url('<?php echo cv_h($candidate['profile_image']); ?>');background-size:cover;background-position:center"></div>
        <?php else: ?>
            <div class="photo" style="width:280px;height:350px;border-radius:14px"><?php echo cv_h(cv_initials($candidate['full_name'])); ?></div>
        <?php endif; ?>
        <p style="color:#f5b91b;font-weight:900;margin-top:12px"><span id="voteCountDisplay"><?php echo number_format((int)$candidate['votes_count']); ?></span> Votes</p>
    </div></div>
    <div>
        <div class="eyebrow"><?php echo cv_h($candidate['category_name']); ?></div>
        <h2><?php echo cv_h($tagline); ?></h2>
        <?php if (!empty($candidate['biography'])): ?><p><?php echo nl2br(cv_h($candidate['biography'])); ?></p><?php endif; ?>
        <p>Use your vote to support your chosen candidate during the active voting period.</p>

        <?php if (!$votingOpen): ?>
            <p style="color:#f5b91b;font-weight:700">Voting is not currently open for <?php echo cv_h($candidate['event_name']); ?>.</p>
        <?php elseif (!$isLoggedIn): ?>
            <a class="btn gold" href="login.php?redirect=<?php echo urlencode('candidate.php?slug=' . $candidate['slug']); ?>">Login to Vote</a>
        <?php else: ?>
            <?php if ($votedForSomeoneElse): ?><p style="color:#f5b91b;font-weight:700">You've already voted for someone else in this category. Voting here will switch your vote.</p><?php endif; ?>
            <button class="btn <?php echo $hasVotedForThis ? 'dark' : 'gold'; ?>" id="voteBtn" type="button"
                data-candidate-id="<?php echo (int)$candidate['id']; ?>"
                data-csrf="<?php echo cv_h($_SESSION['csrf_token']); ?>"
                data-voted="<?php echo $hasVotedForThis ? '1' : '0'; ?>">
                <?php echo $hasVotedForThis ? '✓ Voted — Click to Unvote' : ($votedForSomeoneElse ? 'Switch Vote to ' . cv_h($firstName) : 'Vote for ' . cv_h($firstName)); ?>
            </button>
        <?php endif; ?>
        <p id="voteMsg" style="display:none;margin-top:12px;font-weight:700"></p>
    </div>
</div></section>

<?php if ($others): ?>
<section class="section dark-section"><div class="container">
    <div class="head"><div><h2>Other Nominees in <?php echo cv_h($candidate['category_name']); ?></h2><p>See who else is competing in this category.</p></div><a class="btn gold" href="candidates.php">All Candidates</a></div>
    <div class="grid4">
    <?php foreach ($others as $o): ?>
        <div class="card">
            <?php if (!empty($o['profile_image'])): ?>
                <div class="photo" style="background-image:url('<?php echo cv_h($o['profile_image']); ?>');background-size:cover;background-position:center"></div>
            <?php else: ?><div class="photo"><?php echo cv_h(cv_initials($o['full_name'])); ?></div><?php endif; ?>
            <div class="body"><h3><?php echo cv_h($o['full_name']); ?></h3>
                <p class="muted"><?php echo cv_h($candidate['category_name']); ?><?php echo !empty($o['tribe']) ? ' • ' . cv_h($o['tribe']) : ''; ?></p>
                <p class="muted" style="font-size:12px"><?php echo number_format((int)$o['votes_count']); ?> votes</p>
                <div class="actions-row"><a class="btn dark" href="candidate.php?slug=<?php echo urlencode($o['slug']); ?>">Profile</a></div>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
</div></section>
<?php endif; ?>

<footer class="footer"><div class="container">
    <div class="footergrid">
        <div><h3>CULTURE<span style="color:#f5b91b">VOTE</span></h3><p>Celebrating our culture, our people and our voice.</p></div>
        <div><h4>Explore</h4><a href="categories.php">Categories</a><a href="candidates.php">Candidates</a><a href="results.php">Results</a></div>
        <div><h4>Company</h4><a href="about.php">About</a><a href="contact.php">Contact</a></div>
        <div><h4>Account</h4><a href="login.php">Login</a><a href="register.php">Register</a></div>
    </div>
    <div class="copy">© 2026 CultureVote. All rights reserved.</div>
</div></footer>

<script>
(function () {
    const btn = document.getElementById('voteBtn');
    if (!btn) return;
    const msg = document.getElementById('voteMsg');
    let voted = btn.dataset.voted === '1';

    btn.addEventListener('click', async function () {
        if (btn.disabled) return;
        btn.disabled = true;
        msg.style.display = 'block';
        msg.style.color = '#555';
        msg.textContent = 'Saving your vote...';

        try {
            const body = new URLSearchParams({
                candidate_id: btn.dataset.candidateId,
                intent: voted ? 'unvote' : 'vote',
                csrf_token: btn.dataset.csrf
            });
            const response = await fetch('candidate.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Accept': 'application/json'},
                body: body
            });
            const raw = await response.text();
            let data;
            try { data = JSON.parse(raw); }
            catch (e) { throw new Error('The server did not return valid JSON. Check the PHP error log.'); }

            if (data.login_required) {
                window.location.href = 'login.php?redirect=' + encodeURIComponent('candidate.php' + window.location.search);
                return;
            }
            if (!response.ok || !data.success) {
                throw new Error((data.errors && data.errors[0]) || 'The vote could not be saved.');
            }

            document.getElementById('voteCountDisplay').textContent = Number(data.votes_count || 0).toLocaleString();
            msg.style.color = '#2b7a2b';
            msg.textContent = data.action === 'unvoted' ? 'Your vote has been removed.' :
                data.action === 'switched' ? 'Your vote has been switched.' :
                data.action === 'unchanged' ? 'You have already voted for this candidate.' : 'Your vote has been recorded.';
            setTimeout(function () { window.location.reload(); }, 800);
        } catch (error) {
            console.error('CultureVote vote error:', error);
            msg.style.color = '#c00';
            msg.textContent = error.message || 'Server error. Please try again.';
            btn.disabled = false;
        }
    });
})();
</script>
<script src="./fornt-end/assets/js/app.js"></script>
</body>
</html>
