<?php
/**
 * CultureVote - Vote API (JSON only)
 * Save at the PROJECT ROOT, in the same folder as login.php and candidate.php.
 *
 * Every vote action in the site goes through here:
 *   POST  candidate_id, intent (vote | unvote | toggle), csrf_token
 *
 *   intent=vote   -> cast a vote, or switch if you'd voted for someone else
 *                    in the same category
 *   intent=unvote -> remove your vote for that candidate (never casts one)
 *
 * Why this is its own file: a page that is also the vote handler can fail in
 * ways that return HTML (a PHP error page, the wrong file, a redirect), which
 * the browser then can't read as JSON. This file ALWAYS answers in JSON:
 *  - output is buffered from the first line, so nothing can leak in front
 *  - a fatal PHP error is caught at shutdown and turned into JSON too
 *  - in development (APP_ENV in config/db-config.php) the real reason is
 *    included as "debug" and shown on screen, instead of a vague message
 *
 * Quick health check (development only), open in your browser:
 *   http://localhost/<your-project>/vote-api.php?ping=1
 *
 * Counts: candidates.votes_count is +1 on a vote, -1 on an unvote, and the
 * old candidate -1 / new candidate +1 on a switch - all inside ONE database
 * transaction, so it can never drift out of step with the rows in `votes`.
 */

ob_start();

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

function cv_api_dev() {
    return defined('APP_ENV') && APP_ENV === 'development';
}

function cv_api_json($payload, $status = 200) {
    while (ob_get_level() > 0) ob_end_clean();
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        http_response_code($status);
    }
    echo json_encode($payload);
    exit;
}

function cv_api_fail($message, $status = 200, $extra = []) {
    cv_api_json(array_merge(['success' => false, 'errors' => [$message]], $extra), $status);
}

function cv_api_reference() {
    return 'CV-' . strtoupper(bin2hex(random_bytes(4)));
}

// A fatal PHP error would normally produce a blank page or HTML. Turn it into JSON.
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        $payload = ['success' => false, 'errors' => ['The server hit an error while saving your vote.']];
        if (cv_api_dev()) {
            $payload['debug'] = $err['message'] . ' (' . basename($err['file']) . ':' . $err['line'] . ')';
        }
        while (ob_get_level() > 0) ob_end_clean();
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(500);
        }
        echo json_encode($payload);
    }
});

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

try {
    require_once __DIR__ . '/config/db-config.php';
} catch (Throwable $e) {
    error_log('VOTE API CONFIG ERROR: ' . $e->getMessage());
    cv_api_fail('Could not connect to the database.', 500, cv_api_dev() ? ['debug' => $e->getMessage()] : []);
}

// ----------------------------------------------------------------------------
// GET: only the development health check is allowed
// ----------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (isset($_GET['ping']) && cv_api_dev()) {
        $checks = [
            'php_version' => PHP_VERSION,
            'logged_in' => !empty($_SESSION['user_id']),
            'csrf_token_in_session' => !empty($_SESSION['csrf_token']),
        ];
        foreach (['votes', 'candidates', 'user_votes', 'notifications', 'admin_logs', 'settings'] as $table) {
            try {
                $pdo->query("SELECT 1 FROM `$table` LIMIT 1");
                $checks['table_' . $table] = 'ok';
            } catch (Throwable $e) {
                $checks['table_' . $table] = 'PROBLEM: ' . $e->getMessage();
            }
        }
        cv_api_json(['ok' => true, 'message' => 'vote-api.php is reachable and answering in JSON.', 'checks' => $checks]);
    }
    cv_api_fail('This address only accepts vote requests.', 405);
}

// ----------------------------------------------------------------------------
// POST: a vote action
// ----------------------------------------------------------------------------
$userId = (int) ($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    cv_api_fail('Please log in to vote.', 401, ['login_required' => true]);
}

// CSRF: the token is embedded in the page and must come back with the
// request, so another website can't submit votes from a logged-in browser.
$sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
$sentToken = (string) ($_POST['csrf_token'] ?? '');
if ($sessionToken === '' || !hash_equals($sessionToken, $sentToken)) {
    cv_api_fail('Your session expired. Please refresh the page and try again.', 403);
}

$candidateId = (int) ($_POST['candidate_id'] ?? 0);
if ($candidateId <= 0) {
    cv_api_fail('No candidate was selected.');
}

$intent = (string) ($_POST['intent'] ?? 'toggle');
if (!in_array($intent, ['vote', 'unvote', 'toggle'], true)) {
    $intent = 'toggle';
}

try {
    // Global on/off switch from the admin settings table (voting_enabled = 0 turns voting off).
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'voting_enabled' LIMIT 1");
        $stmt->execute();
        $flag = $stmt->fetchColumn();
        if ($flag !== false && trim((string) $flag) === '0') {
            cv_api_fail('Voting is currently switched off by the administrator.');
        }
    } catch (PDOException $e) {
        error_log('VOTE API SETTINGS LOOKUP: ' . $e->getMessage());
    }

    $stmt = $pdo->prepare('
        SELECT c.id, c.full_name AS candidate_name, c.event_id, c.category_id, c.status AS candidate_status,
               cat.name AS category_name, cat.status AS category_status, e.status AS event_status
        FROM candidates c
        JOIN voting_events e ON e.id = c.event_id
        JOIN categories cat ON cat.id = c.category_id
        WHERE c.id = ?
    ');
    $stmt->execute([$candidateId]);
    $candidate = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare('SELECT status FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $voter = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$voter || $voter['status'] !== 'active') {
        cv_api_fail('Your account is not eligible to vote right now.');
    }
    if (!$candidate || (int) $candidate['candidate_status'] !== 1) {
        cv_api_fail('This candidate is not available for voting.');
    }
    if ((int) $candidate['category_status'] !== 1) {
        cv_api_fail('This category is not open for voting.');
    }
    if ($candidate['event_status'] !== 'active') {
        cv_api_fail('Voting is not currently open for this event.');
    }

    $eventId = (int) $candidate['event_id'];
    $categoryId = (int) $candidate['category_id'];
    $candidateName = $candidate['candidate_name'];
    $categoryName = $candidate['category_name'];

    // Notifications and the audit log are secondary: if either fails it must
    // never take the vote itself down with it.
    $notify = function ($title, $message) use ($pdo, $userId) {
        try {
            $pdo->prepare('INSERT INTO notifications (user_id, title, message, type, is_read, created_at) VALUES (?, ?, ?, ?, 0, NOW())')
                ->execute([$userId, $title, $message, 'vote']);
        } catch (Throwable $e) {
            error_log('VOTE NOTIFICATION ERROR: ' . $e->getMessage());
        }
    };
    $audit = function ($action, $details) use ($pdo, $userId) {
        try {
            $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, (SELECT email FROM users WHERE id = ?), NOW())')
                ->execute([$action, $details, $userId]);
        } catch (Throwable $e) {
            error_log('VOTE AUDIT ERROR: ' . $e->getMessage());
        }
    };

    $pdo->beginTransaction();

    $stmt = $pdo->prepare('SELECT id, candidate_id FROM votes WHERE user_id = ? AND event_id = ? AND category_id = ? FOR UPDATE');
    $stmt->execute([$userId, $eventId, $categoryId]);
    $existingVote = $stmt->fetch(PDO::FETCH_ASSOC);

    $action = null;
    $previousCandidateId = null;

    if (!$existingVote) {
        if ($intent === 'unvote') {
            $pdo->rollBack();
            cv_api_fail('You have no vote to remove here.');
        }

        // New vote in this category.
        $reference = cv_api_reference();
        $pdo->prepare('
            INSERT INTO votes (user_id, event_id, category_id, candidate_id, vote_reference, ip_address, user_agent, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ')->execute([
            $userId, $eventId, $categoryId, $candidateId, $reference,
            $_SERVER['REMOTE_ADDR'] ?? null, substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250)
        ]);
        $pdo->prepare('UPDATE candidates SET votes_count = votes_count + 1 WHERE id = ?')->execute([$candidateId]);
        $pdo->prepare('
            INSERT INTO user_votes (user_id, event_id, total_votes, last_vote_at, created_at, updated_at)
            VALUES (?, ?, 1, NOW(), NOW(), NOW())
            ON DUPLICATE KEY UPDATE total_votes = total_votes + 1, last_vote_at = NOW(), updated_at = NOW()
        ')->execute([$userId, $eventId]);

        $audit('Vote Cast', "Vote cast for candidate ID $candidateId (ref $reference)");
        $notify('Vote recorded', "Your vote for $candidateName in $categoryName was recorded.");
        $action = 'voted';

    } elseif ((int) $existingVote['candidate_id'] === $candidateId) {
        if ($intent === 'vote') {
            // Already voted for this candidate - nothing to change.
            $action = 'unchanged';
        } else {
            // Unvote. (These columns are UNSIGNED, so "x - 1" on a 0 would be an
            // out-of-range error; CASE keeps it at 0 instead.)
            $pdo->prepare('DELETE FROM votes WHERE id = ?')->execute([$existingVote['id']]);
            $pdo->prepare('UPDATE candidates SET votes_count = CASE WHEN votes_count > 0 THEN votes_count - 1 ELSE 0 END WHERE id = ?')->execute([$candidateId]);
            $pdo->prepare('UPDATE user_votes SET total_votes = CASE WHEN total_votes > 0 THEN total_votes - 1 ELSE 0 END, updated_at = NOW() WHERE user_id = ? AND event_id = ?')
                ->execute([$userId, $eventId]);

            $audit('Vote Removed', "Vote removed for candidate ID $candidateId");
            $notify('Vote removed', "Your vote for $candidateName in $categoryName was removed.");
            $action = 'unvoted';
        }

    } else {
        if ($intent === 'unvote') {
            $pdo->rollBack();
            cv_api_fail('You have not voted for this candidate.');
        }

        // Switch to a different candidate in the same category.
        $previousCandidateId = (int) $existingVote['candidate_id'];
        $pdo->prepare('UPDATE votes SET candidate_id = ? WHERE id = ?')->execute([$candidateId, $existingVote['id']]);
        $pdo->prepare('UPDATE candidates SET votes_count = CASE WHEN votes_count > 0 THEN votes_count - 1 ELSE 0 END WHERE id = ?')->execute([$previousCandidateId]);
        $pdo->prepare('UPDATE candidates SET votes_count = votes_count + 1 WHERE id = ?')->execute([$candidateId]);
        $pdo->prepare('UPDATE user_votes SET last_vote_at = NOW(), updated_at = NOW() WHERE user_id = ? AND event_id = ?')
            ->execute([$userId, $eventId]);

        $audit('Vote Changed', "Vote switched from candidate ID $previousCandidateId to $candidateId");
        $notify('Vote changed', "You switched your vote in $categoryName to $candidateName.");
        $action = 'switched';
    }

    $pdo->commit();

    $stmt = $pdo->prepare('SELECT votes_count FROM candidates WHERE id = ?');
    $stmt->execute([$candidateId]);
    $response = ['success' => true, 'action' => $action, 'votes_count' => (int) $stmt->fetchColumn()];

    if ($action === 'switched') {
        $stmt->execute([$previousCandidateId]);
        $response['previous_candidate_id'] = $previousCandidateId;
        $response['previous_votes_count'] = (int) $stmt->fetchColumn();
    }

    cv_api_json($response);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('VOTE API DB ERROR: ' . $e->getMessage());
    if ((string) $e->getCode() === '23000') {
        cv_api_fail('Your vote was just changed from another tab. Please refresh the page.');
    }
    cv_api_fail('The vote could not be saved right now. Please try again.', 500, cv_api_dev() ? ['debug' => $e->getMessage()] : []);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('VOTE API ERROR: ' . $e->getMessage());
    cv_api_fail('Something went wrong. Please try again.', 500, cv_api_dev() ? ['debug' => $e->getMessage()] : []);
}