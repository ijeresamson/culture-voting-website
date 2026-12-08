<?php
/**
 * CultureVote Admin - Candidates (list)
 * Save as admin/candidates.php. Needs admin/admin-layout.php beside it.
 *
 * The Votes column is counted from the real rows in `votes`. If a
 * candidate's stored counter (candidates.votes_count, which the public
 * pages read) ever disagrees, a warning shows and "Recalculate counts"
 * puts every counter back in line with the real votes.
 *
 * Enable / Disable: a disabled candidate is hidden from voters and can't
 * receive votes, but nothing is deleted.
 *
 * Deleting a candidate removes, in one transaction:
 *   - the candidate, and (through the database's cascade rules) their votes
 *     and photo records
 *   - their saved-favorites (no cascade of its own)
 *   - voters get a notification that their vote was removed, and their
 *     per-event vote totals are recounted
 * Uploaded images are deleted from disk after the commit.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

// ============================================================================
// ACTIONS (POST, JSON)
// ============================================================================
if ($isPost) {
    admin_api_guard();
    try {
        $action = (string) ($_POST['action'] ?? '');

        // ---- Put every stored counter back in line with the real votes ----
        if ($action === 'resync') {
            $mismatched = (int) $pdo->query('
                SELECT COUNT(*) FROM candidates c
                WHERE c.votes_count <> (SELECT COUNT(*) FROM votes v WHERE v.candidate_id = c.id)
            ')->fetchColumn();

            $pdo->beginTransaction();
            $pdo->exec('UPDATE candidates c SET c.votes_count = (SELECT COUNT(*) FROM votes v WHERE v.candidate_id = c.id)');
            $pdo->exec('
                INSERT IGNORE INTO user_votes (user_id, event_id, total_votes, last_vote_at, created_at, updated_at)
                SELECT v.user_id, v.event_id, COUNT(*), MAX(v.created_at), NOW(), NOW()
                FROM votes v GROUP BY v.user_id, v.event_id
            ');
            $pdo->exec('
                UPDATE user_votes uv
                SET uv.total_votes = (SELECT COUNT(*) FROM votes v WHERE v.user_id = uv.user_id AND v.event_id = uv.event_id)
            ');
            admin_log($pdo, $admin['email'], 'Vote Counts Recalculated', "$mismatched candidate counter(s) corrected");
            $pdo->commit();

            admin_json(['success' => true, 'message' => $mismatched > 0
                ? "Done. $mismatched candidate counter(s) were corrected."
                : 'Everything already matched. No changes were needed.']);
        }

        $id = (int) ($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT id, full_name, event_id, status, profile_image FROM candidates WHERE id = ?');
        $stmt->execute([$id]);
        $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$candidate) {
            admin_fail('That candidate no longer exists. Refresh the page.');
        }

        if ($action === 'set_status') {
            $value = ((string) ($_POST['value'] ?? '') === '1') ? 1 : 0;
            $pdo->prepare('UPDATE candidates SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$value, $id]);
            admin_log($pdo, $admin['email'], $value ? 'Candidate Enabled' : 'Candidate Disabled', "Candidate \"{$candidate['full_name']}\" (ID $id)");
            admin_json(['success' => true, 'message' => "\"{$candidate['full_name']}\" was " . ($value ? 'enabled.' : 'disabled.')]);
        }

        if ($action === 'delete') {
            $files = [];
            if (!empty($candidate['profile_image'])) $files[] = $candidate['profile_image'];

            $stmt = $pdo->prepare('SELECT image FROM candidate_images WHERE candidate_id = ?');
            $stmt->execute([$id]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $f) $files[] = $f;

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM votes WHERE candidate_id = ?');
            $stmt->execute([$id]);
            $voteCount = (int) $stmt->fetchColumn();

            $pdo->beginTransaction();

            try {
                $pdo->prepare("
                    INSERT INTO notifications (user_id, title, message, type, is_read, created_at)
                    SELECT DISTINCT v.user_id, 'Vote removed', ?, 'vote', 0, NOW()
                    FROM votes v WHERE v.candidate_id = ?
                ")->execute(['Your vote for "' . $candidate['full_name'] . '" was removed because the candidate was removed. You can vote again while the event is open.', $id]);
            } catch (PDOException $e) {
                error_log('CANDIDATE DELETE (notify voters): ' . $e->getMessage());
            }
            try {
                $pdo->prepare('DELETE FROM favorites WHERE candidate_id = ?')->execute([$id]);
            } catch (PDOException $e) {
                error_log('CANDIDATE DELETE (favorites cleanup): ' . $e->getMessage());
            }

            $pdo->prepare('DELETE FROM candidates WHERE id = ?')->execute([$id]); // cascades votes, candidate_images
            admin_recount_user_votes($pdo, [(int) $candidate['event_id']]);
            admin_log($pdo, $admin['email'], 'Candidate Deleted', "Candidate \"{$candidate['full_name']}\" (ID $id) deleted with $voteCount vote(s)");
            $pdo->commit();

            foreach (array_unique($files) as $f) admin_delete_upload($f);

            admin_json(['success' => true, 'message' => "\"{$candidate['full_name']}\" was deleted ($voteCount vote(s) removed)."]);
        }

        admin_fail('Unknown action.');
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('ADMIN CANDIDATES ACTION ERROR: ' . $e->getMessage());
        admin_fail('Something went wrong. Nothing was changed.', 500, admin_dev() ? ['debug' => $e->getMessage()] : []);
    }
}

// ============================================================================
// LIST (GET)
// ============================================================================
$search = admin_get('q');
$search = function_exists('mb_substr') ? mb_substr($search, 0, 100) : substr($search, 0, 100);
$eventFilter = admin_get('event_id');
$categoryFilter = admin_get('category_id');
$statusFilter = admin_get('status');
if (!ctype_digit($eventFilter)) $eventFilter = '';
if (!ctype_digit($categoryFilter)) $categoryFilter = '';
if (!in_array($statusFilter, ['1', '0'], true)) $statusFilter = '';

$sortOptions = [
    'votes'    => ['Most votes',      'real_votes DESC, c.full_name ASC'],
    'newest'   => ['Newest first',    'c.id DESC'],
    'name'     => ['Name A–Z',        'c.full_name ASC'],
    'category' => ['By category',     'cat.name ASC, real_votes DESC'],
];
$sort = admin_get('sort');
if (!isset($sortOptions[$sort])) $sort = 'votes';

$events = [];
$categoryOptions = [];
try {
    $events = $pdo->query("SELECT id, name FROM voting_events ORDER BY FIELD(status,'active','upcoming','draft','closed'), name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $categoryOptions = $pdo->query('
        SELECT cat.id, cat.name, e.name AS event_name
        FROM categories cat LEFT JOIN voting_events e ON e.id = cat.event_id
        ORDER BY cat.name ASC
    ')->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN CANDIDATES LOOKUPS ERROR: ' . $e->getMessage());
}

$where = ['1=1'];
$params = [];
if ($statusFilter !== '')   { $where[] = 'c.status = ?';      $params[] = (int) $statusFilter; }
if ($eventFilter !== '')    { $where[] = 'c.event_id = ?';    $params[] = (int) $eventFilter; }
if ($categoryFilter !== '') { $where[] = 'c.category_id = ?'; $params[] = (int) $categoryFilter; }
if ($search !== '') {
    $where[] = '(c.full_name LIKE ? OR c.tribe LIKE ? OR c.state LIKE ? OR c.slug LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
$whereSql = implode(' AND ', $where);

$select = "
    SELECT c.id, c.full_name, c.slug, c.tribe, c.state, c.profile_image, c.status, c.votes_count,
           (SELECT COUNT(*) FROM votes v WHERE v.candidate_id = c.id) AS real_votes,
           cat.name AS category_name, e.name AS event_name
    FROM candidates c
    JOIN categories cat ON cat.id = c.category_id
    JOIN voting_events e ON e.id = c.event_id
    WHERE $whereSql
    ORDER BY {$sortOptions[$sort][1]}
";

$candidates = [];
$total = 0;
$perPage = 15;
$page = 1;
$pages = 1;
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM candidates c
        JOIN categories cat ON cat.id = c.category_id
        JOIN voting_events e ON e.id = c.event_id
        WHERE $whereSql
    ");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    if (admin_get('export') === 'csv') {
        $stmt = $pdo->prepare($select);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['id'], $r['full_name'], $r['tribe'], $r['state'], $r['category_name'], $r['event_name'], $r['real_votes'], $r['status'] ? 'Active' : 'Inactive'];
        }
        admin_csv('candidates-' . date('Y-m-d') . '.csv', ['ID', 'Name', 'Tribe', 'State', 'Category', 'Event', 'Votes', 'Status'], $rows);
    }

    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, (int) admin_get('page', '1')), $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare($select . " LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN CANDIDATES LIST ERROR: ' . $e->getMessage());
}

// Summary cards and the out-of-sync warning (not affected by the filters)
$stats = ['total' => 0, 'active' => 0, 'votes' => 0, 'topName' => null, 'topVotes' => 0, 'outOfSync' => 0];
try {
    $row = $pdo->query('SELECT COUNT(*) AS total, SUM(status = 1) AS active FROM candidates')->fetch(PDO::FETCH_ASSOC);
    $stats['total'] = (int) ($row['total'] ?? 0);
    $stats['active'] = (int) ($row['active'] ?? 0);
    $stats['votes'] = (int) $pdo->query('SELECT COUNT(*) FROM votes')->fetchColumn();

    $top = $pdo->query('
        SELECT c.full_name, COUNT(v.id) AS n
        FROM candidates c LEFT JOIN votes v ON v.candidate_id = c.id
        GROUP BY c.id, c.full_name ORDER BY n DESC, c.full_name ASC LIMIT 1
    ')->fetch(PDO::FETCH_ASSOC);
    if ($top && (int) $top['n'] > 0) { $stats['topName'] = $top['full_name']; $stats['topVotes'] = (int) $top['n']; }

    $stats['outOfSync'] = (int) $pdo->query('
        SELECT COUNT(*) FROM candidates c
        WHERE c.votes_count <> (SELECT COUNT(*) FROM votes v WHERE v.candidate_id = c.id)
    ')->fetchColumn();
} catch (PDOException $e) {
    error_log('ADMIN CANDIDATES STATS ERROR: ' . $e->getMessage());
}

$exportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
$danger = 'color:#c0392b;border-color:#e6b0aa;';
$filtersActive = ($search !== '' || $statusFilter !== '' || $eventFilter !== '' || $categoryFilter !== '' || $sort !== 'votes');

admin_header('Candidates', 'candidates', $admin);
?>
<div class="page-head">
    <div><h1>Candidates</h1><p>Manage candidate profiles and voting status.</p></div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn" href="<?php echo h($exportUrl); ?>">⭳ Export CSV</a>
        <button class="btn" type="button" data-admin-action="resync" data-confirm="Recalculate every candidate's vote count from the real votes?&#10;&#10;This is safe to run any time. It only corrects counters that are out of step.">↻ Recalculate counts</button>
        <a class="btn btn-primary" href="candidate-form.php">＋ Add Candidate</a>
    </div>
</div>

<?php if (isset($_GET['saved'])): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#efe;color:#2b7a2b;">Candidate saved successfully.</div>
<?php endif; ?>
<?php if ($stats['outOfSync'] > 0): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#fff7e0;color:#8a6d00;">
        ⚠ <?php echo (int) $stats['outOfSync']; ?> candidate(s) have a stored vote counter that doesn't match their real votes. Click <b>Recalculate counts</b> to fix it.
    </div>
<?php endif; ?>
<div id="adminFlash" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;"></div>

<div class="grid stats">
    <div class="card stat"><div><div class="label">CANDIDATES</div><h3><?php echo number_format($stats['total']); ?></h3><div class="change"><?php echo number_format($stats['active']); ?> active</div></div><div class="stat-icon">★</div></div>
    <div class="card stat"><div><div class="label">VOTES CAST</div><h3><?php echo number_format($stats['votes']); ?></h3><div class="change">across all candidates</div></div><div class="stat-icon">✓</div></div>
    <div class="card stat"><div><div class="label">LEADING NOW</div><h3 style="font-size:20px;"><?php echo $stats['topName'] !== null ? h($stats['topName']) : '—'; ?></h3><div class="change"><?php echo $stats['topName'] !== null ? number_format($stats['topVotes']) . ' votes' : 'no votes yet'; ?></div></div><div class="stat-icon">▥</div></div>
    <div class="card stat"><div><div class="label">INACTIVE</div><h3><?php echo number_format($stats['total'] - $stats['active']); ?></h3><div class="change">hidden from voters</div></div><div class="stat-icon">!</div></div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="filters">
            <input class="input search" type="text" name="q" placeholder="Search name, tribe, state..." value="<?php echo h($search); ?>">
            <select class="select" name="event_id">
                <option value="">All Events</option>
                <?php foreach ($events as $ev): ?>
                    <option value="<?php echo (int) $ev['id']; ?>" <?php echo $eventFilter === (string) $ev['id'] ? 'selected' : ''; ?>><?php echo h($ev['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <select class="select" name="category_id">
                <option value="">All Categories</option>
                <?php foreach ($categoryOptions as $co): ?>
                    <option value="<?php echo (int) $co['id']; ?>" <?php echo $categoryFilter === (string) $co['id'] ? 'selected' : ''; ?>><?php echo h($co['name'] . ($co['event_name'] ? ' — ' . $co['event_name'] : '')); ?></option>
                <?php endforeach; ?>
            </select>
            <select class="select" name="status">
                <option value="">All Status</option>
                <option value="1" <?php echo $statusFilter === '1' ? 'selected' : ''; ?>>Active</option>
                <option value="0" <?php echo $statusFilter === '0' ? 'selected' : ''; ?>>Inactive</option>
            </select>
            <select class="select" name="sort">
                <?php foreach ($sortOptions as $key => $opt): ?>
                    <option value="<?php echo h($key); ?>" <?php echo $sort === $key ? 'selected' : ''; ?>><?php echo h($opt[0]); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn">Filter</button>
            <?php if ($filtersActive): ?><a class="btn" href="candidates.php">Clear</a><?php endif; ?>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>ID</th><th>Candidate</th><th>Category</th><th>Event</th><th>Votes</th><th>Status</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($candidates)): ?>
                        <tr><td colspan="7" class="muted">No candidates found. <a href="candidate-form.php">Add one →</a></td></tr>
                    <?php else: ?>
                        <?php foreach ($candidates as $c): ?>
                            <?php
                                $active = (int) $c['status'] === 1;
                                $sub = implode(' • ', array_filter([$c['tribe'], $c['state']]));
                                $inSync = (int) $c['real_votes'] === (int) $c['votes_count'];
                                $toggleConfirm = $active
                                    ? 'Disable "' . $c['full_name'] . '"? They will be hidden from voters and can\'t receive votes. Nothing is deleted.'
                                    : 'Enable "' . $c['full_name'] . '" again?';
                                $delConfirm = 'Delete the candidate "' . $c['full_name'] . '"?' . "\n\n"
                                    . 'This permanently removes their profile, photo and ' . (int) $c['real_votes'] . " vote(s).\n"
                                    . 'Voters whose votes are removed will be notified and can vote again.';
                            ?>
                            <tr>
                                <td>CAN-<?php echo str_pad((string) $c['id'], 3, '0', STR_PAD_LEFT); ?></td>
                                <td>
                                    <div style="display:flex;align-items:center;gap:10px;">
                                        <?php if (!empty($c['profile_image'])): ?>
                                            <img src="<?php echo h(admin_media_url($c['profile_image'])); ?>" alt="" style="width:40px;height:40px;object-fit:cover;border-radius:50%;">
                                        <?php else: ?>
                                            <div style="width:40px;height:40px;border-radius:50%;background:#667eea;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:13px;"><?php echo h(initials($c['full_name'])); ?></div>
                                        <?php endif; ?>
                                        <div><b><?php echo h($c['full_name']); ?></b><?php if ($sub !== ''): ?><div class="muted" style="font-size:12px;"><?php echo h($sub); ?></div><?php endif; ?></div>
                                    </div>
                                </td>
                                <td><?php echo h($c['category_name']); ?></td>
                                <td><?php echo h($c['event_name']); ?></td>
                                <td>
                                    <?php echo number_format((int) $c['real_votes']); ?>
                                    <?php if (!$inSync): ?><span title="Stored counter says <?php echo (int) $c['votes_count']; ?>. Click Recalculate counts." style="color:#8a6d00;cursor:help;">⚠</span><?php endif; ?>
                                </td>
                                <td><?php echo $active ? '<span class="badge green">Active</span>' : '<span class="badge">Inactive</span>'; ?></td>
                                <td>
                                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                        <a class="btn btn-sm" href="candidate-form.php?id=<?php echo (int) $c['id']; ?>">Edit</a>
            
                                        <button class="btn btn-sm" type="button" data-admin-action="set_status" data-id="<?php echo (int) $c['id']; ?>" data-value="<?php echo $active ? '0' : '1'; ?>" data-confirm="<?php echo h($toggleConfirm); ?>"><?php echo $active ? 'Disable' : 'Enable'; ?></button>
                                        <button class="btn btn-sm" type="button" style="<?php echo $danger; ?>" data-admin-action="delete" data-id="<?php echo (int) $c['id']; ?>" data-confirm="<?php echo h($delConfirm); ?>" data-type-confirm="<?php echo (int) $c['real_votes'] > 0 ? '1' : '0'; ?>">Delete</button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php admin_pager($page, $pages, $total, $perPage); ?>
    </div>
</div>
<?php admin_footer(); ?>