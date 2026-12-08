<?php
/**
 * CultureVote - shared voting rules (voter portal)
 * Lives in front-end/. Included by vote-api.php, vote-now.php and candidate.php.
 *
 * Policy:
 *   - One vote per category per event (enforced by a unique key on votes).
 *   - While the event's status is 'active', a voter can switch their vote to
 *     another candidate in the same category, or remove it.
 *   - Every change keeps candidates.votes_count and user_votes.total_votes
 *     correct, inside one transaction.
 *
 * Helpers are guarded with function_exists() so they never clash with
 * portal-layout.php. Include portal-layout.php first.
 */

if (!function_exists('h')) {
    function h($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('initials')) {
    function initials($name)
    {
        $parts = preg_split('/\s+/', trim((string) $name));
        return strtoupper(substr($parts[0] ?? '', 0, 1) . substr($parts[1] ?? '', 0, 1));
    }
}

if (!function_exists('media_url')) {
    /** Photos are stored as 'uploads/...' from the project root; this folder is one level down. */
    function media_url($path)
    {
        return $path ? '../' . ltrim((string) $path, '/') : '';
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token()
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
        }
        return $_SESSION['csrf_token'];
    }
}

/** True when the given token matches this session's token. */
function csrf_valid($given)
{
    return is_string($given) && $given !== '' && hash_equals(csrf_token(), $given);
}

/** Active candidate with their category (active) and event, or null. */
function cv_load_candidate(PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $stmt = $pdo->prepare('
        SELECT c.id, c.event_id, c.category_id, c.full_name, c.slug, c.title, c.tribe, c.state, c.country,
               c.biography, c.profile_image, c.votes_count,
               cat.name AS category_name, cat.slug AS category_slug,
               e.name AS event_name, e.status AS event_status
        FROM candidates c
        JOIN categories cat ON cat.id = c.category_id AND cat.status = 1
        JOIN voting_events e ON e.id = c.event_id
        WHERE c.id = ? AND c.status = 1
    ');
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The voter's vote in this category and event, or null. */
function cv_user_vote(PDO $pdo, int $userId, int $eventId, int $categoryId): ?array
{
    $stmt = $pdo->prepare('
        SELECT v.id, v.candidate_id, v.vote_reference, v.created_at, c.full_name
        FROM votes v JOIN candidates c ON c.id = v.candidate_id
        WHERE v.user_id = ? AND v.event_id = ? AND v.category_id = ?
        LIMIT 1
    ');
    $stmt->execute([$userId, $eventId, $categoryId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function cv_count(PDO $pdo, int $candidateId): int
{
    $stmt = $pdo->prepare('SELECT votes_count FROM candidates WHERE id = ?');
    $stmt->execute([$candidateId]);
    return (int) $stmt->fetchColumn();
}

/** Sets user_votes.total_votes from the real votes, so it can't drift. */
function cv_recount_user_votes(PDO $pdo, int $userId, int $eventId): void
{
    $pdo->prepare('
        INSERT INTO user_votes (user_id, event_id, total_votes, last_vote_at, created_at, updated_at)
        VALUES (?, ?, (SELECT COUNT(*) FROM votes WHERE user_id = ? AND event_id = ?), NULL, NOW(), NOW())
        ON DUPLICATE KEY UPDATE total_votes = VALUES(total_votes), updated_at = NOW()
    ')->execute([$userId, $eventId, $userId, $eventId]);
}

/**
 * Cast a vote, or switch it to this candidate.
 * Returns ['ok' => true, 'action' => voted|switched|unchanged, 'votes_count' => int,
 *          'previous_candidate_id' / 'previous_votes_count' when switched]
 * or ['ok' => false, 'error' => message].
 */
function cv_cast(PDO $pdo, int $userId, array $cand, string $ip, string $agent): array
{
    $existing = cv_user_vote($pdo, $userId, (int) $cand['event_id'], (int) $cand['category_id']);

    if ($existing && (int) $existing['candidate_id'] === (int) $cand['id']) {
        return ['ok' => true, 'action' => 'unchanged', 'votes_count' => cv_count($pdo, (int) $cand['id'])];
    }

    $previousId = null;
    try {
        $pdo->beginTransaction();

        if ($existing) {
            $previousId = (int) $existing['candidate_id'];
            $pdo->prepare('UPDATE votes SET candidate_id = ? WHERE id = ?')->execute([$cand['id'], $existing['id']]);
            $pdo->prepare('UPDATE candidates SET votes_count = GREATEST(votes_count - 1, 0) WHERE id = ?')->execute([$previousId]);
            $pdo->prepare('UPDATE candidates SET votes_count = votes_count + 1 WHERE id = ?')->execute([$cand['id']]);
            $action = 'switched';
            $title = 'Vote changed';
            $message = 'Your vote in ' . $cand['category_name'] . ' was changed from ' . $existing['full_name'] . ' to ' . $cand['full_name'] . '.';
        } else {
            $reference = 'CV-' . strtoupper(bin2hex(random_bytes(5)));
            $pdo->prepare('
                INSERT INTO votes (user_id, event_id, category_id, candidate_id, vote_reference, ip_address, user_agent, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ')->execute([$userId, $cand['event_id'], $cand['category_id'], $cand['id'], $reference, $ip, $agent]);
            $pdo->prepare('UPDATE candidates SET votes_count = votes_count + 1 WHERE id = ?')->execute([$cand['id']]);
            $action = 'voted';
            $title = 'Vote recorded';
            $message = 'Your vote for ' . $cand['full_name'] . ' in ' . $cand['category_name'] . ' was recorded. Reference: ' . $reference;
        }

        cv_recount_user_votes($pdo, $userId, (int) $cand['event_id']);
        $pdo->prepare('UPDATE user_votes SET last_vote_at = NOW() WHERE user_id = ? AND event_id = ?')
            ->execute([$userId, $cand['event_id']]);
        $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, is_read, created_at) VALUES (?, ?, ?, 'vote', 0, NOW())")
            ->execute([$userId, $title, $message]);

        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e->getCode() === '23000') {
            return ['ok' => false, 'error' => 'Your vote was already recorded. Refresh the page to see it.'];
        }
        throw $e;
    }

    $result = ['ok' => true, 'action' => $action, 'votes_count' => cv_count($pdo, (int) $cand['id'])];
    if ($previousId !== null) {
        $result['previous_candidate_id'] = $previousId;
        $result['previous_votes_count'] = cv_count($pdo, $previousId);
    }
    return $result;
}

/** Remove the voter's vote for this candidate. Does nothing if they didn't vote for them. */
function cv_remove(PDO $pdo, int $userId, array $cand): array
{
    $existing = cv_user_vote($pdo, $userId, (int) $cand['event_id'], (int) $cand['category_id']);
    if (!$existing || (int) $existing['candidate_id'] !== (int) $cand['id']) {
        return ['ok' => true, 'action' => 'unchanged', 'votes_count' => cv_count($pdo, (int) $cand['id'])];
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM votes WHERE id = ?')->execute([$existing['id']]);
        $pdo->prepare('UPDATE candidates SET votes_count = GREATEST(votes_count - 1, 0) WHERE id = ?')->execute([$cand['id']]);
        cv_recount_user_votes($pdo, $userId, (int) $cand['event_id']);
        $pdo->prepare("INSERT INTO notifications (user_id, title, message, type, is_read, created_at) VALUES (?, 'Vote removed', ?, 'vote', 0, NOW())")
            ->execute([
                $userId,
                'Your vote for ' . $cand['full_name'] . ' in ' . $cand['category_name'] . ' was removed. You can vote again while the event is open.',
            ]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['ok' => true, 'action' => 'unvoted', 'votes_count' => cv_count($pdo, (int) $cand['id'])];
}

/** Adds or removes the candidate from the voter's favourites. Returns true when saved. */
function cv_toggle_favorite(PDO $pdo, int $userId, int $candidateId): bool
{
    $stmt = $pdo->prepare('SELECT id FROM favorites WHERE user_id = ? AND candidate_id = ?');
    $stmt->execute([$userId, $candidateId]);
    if ($stmt->fetch()) {
        $pdo->prepare('DELETE FROM favorites WHERE user_id = ? AND candidate_id = ?')->execute([$userId, $candidateId]);
        return false;
    }
    try {
        $pdo->prepare('INSERT INTO favorites (user_id, candidate_id, created_at) VALUES (?, ?, NOW())')
            ->execute([$userId, $candidateId]);
    } catch (PDOException $e) {
        if ($e->getCode() !== '23000') {
            throw $e; // a duplicate from a double click is fine: it is saved
        }
    }
    return true;
}