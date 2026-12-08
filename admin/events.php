<?php
/**
 * CultureVote Admin - Voting Events (list)
 * Save as admin/events.php. Needs admin/admin-layout.php beside it.
 *
 * Actions on each row: Edit, one-click Open/Close/Reopen voting, Delete.
 *
 * Deleting an event removes, in one transaction:
 *   - the event, and (through the database's cascade rules) its candidates,
 *     their votes and the voters' per-event totals
 *   - the candidates' saved-favorites (that table has no cascade rule of its
 *     own, so without this they'd be left pointing at nobody)
 * Categories that were assigned to the event are KEPT but unassigned
 * (categories.event_id has no cascade rule either). Uploaded images for the
 * event and its candidates are deleted from disk after the commit.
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
        $id = (int) ($_POST['id'] ?? 0);

        $stmt = $pdo->prepare('SELECT id, name, status, image FROM voting_events WHERE id = ?');
        $stmt->execute([$id]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$event) {
            admin_fail('That event no longer exists. Refresh the page.');
        }

        if ($action === 'set_status') {
            $value = (string) ($_POST['value'] ?? '');
            if (!in_array($value, ['draft', 'upcoming', 'active', 'closed'], true)) {
                admin_fail('Invalid status.');
            }
            $pdo->prepare('UPDATE voting_events SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$value, $id]);
            admin_log($pdo, $admin['email'], 'Event Status Changed', "Event \"{$event['name']}\" (ID $id): {$event['status']} -> $value");
            admin_json(['success' => true, 'message' => "\"{$event['name']}\" is now " . ucfirst($value) . '.']);
        }

        if ($action === 'delete') {
            // Remember what to clean up before anything is removed.
            $files = [];
            if (!empty($event['image'])) $files[] = $event['image'];

            $stmt = $pdo->prepare("SELECT profile_image FROM candidates WHERE event_id = ? AND profile_image IS NOT NULL AND profile_image <> ''");
            $stmt->execute([$id]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $f) $files[] = $f;

            $stmt = $pdo->prepare('SELECT ci.image FROM candidate_images ci JOIN candidates c ON c.id = ci.candidate_id WHERE c.event_id = ?');
            $stmt->execute([$id]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $f) $files[] = $f;

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM candidates WHERE event_id = ?');
            $stmt->execute([$id]);
            $candidateCount = (int) $stmt->fetchColumn();
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM votes WHERE event_id = ?');
            $stmt->execute([$id]);
            $voteCount = (int) $stmt->fetchColumn();

            $pdo->beginTransaction();
            try {
                $pdo->prepare('DELETE FROM favorites WHERE candidate_id IN (SELECT id FROM candidates WHERE event_id = ?)')->execute([$id]);
            } catch (PDOException $e) {
                error_log('EVENT DELETE (favorites cleanup): ' . $e->getMessage());
            }
            $pdo->prepare('UPDATE categories SET event_id = NULL WHERE event_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM voting_events WHERE id = ?')->execute([$id]); // cascades candidates, votes, user_votes
            admin_log($pdo, $admin['email'], 'Event Deleted', "Event \"{$event['name']}\" (ID $id) deleted with $candidateCount candidate(s) and $voteCount vote(s)");
            $pdo->commit();

            foreach (array_unique($files) as $f) admin_delete_upload($f);

            admin_json(['success' => true, 'message' => "\"{$event['name']}\" was deleted ($candidateCount candidate(s) and $voteCount vote(s) removed)."]);
        }

        admin_fail('Unknown action.');
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('ADMIN EVENTS ACTION ERROR: ' . $e->getMessage());
        admin_fail('Something went wrong. Nothing was changed.', 500, admin_dev() ? ['debug' => $e->getMessage()] : []);
    }
}

// ============================================================================
// LIST (GET)
// ============================================================================
$search = admin_get('q');
$search = function_exists('mb_substr') ? mb_substr($search, 0, 100) : substr($search, 0, 100);
$statusFilter = admin_get('status');
if (!in_array($statusFilter, ['draft', 'upcoming', 'active', 'closed'], true)) $statusFilter = '';

$sortOptions = [
    'status'  => ['Status (active first)', "FIELD(e.status,'active','upcoming','draft','closed'), e.start_date DESC"],
    'newest'  => ['Newest first',          'e.created_at DESC'],
    'ending'  => ['Ending soonest',        'e.end_date ASC'],
    'name'    => ['Name A–Z',              'e.name ASC'],
    'votes'   => ['Most votes',            'vote_count DESC, e.name ASC'],
];
$sort = admin_get('sort');
if (!isset($sortOptions[$sort])) $sort = 'status';

$where = ['1=1'];
$params = [];
if ($statusFilter !== '') { $where[] = 'e.status = ?'; $params[] = $statusFilter; }
if ($search !== '') {
    $where[] = '(e.name LIKE ? OR e.slug LIKE ?)';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}
$whereSql = implode(' AND ', $where);

$select = "
    SELECT e.id, e.name, e.slug, e.image, e.start_date, e.end_date, e.status,
           (SELECT COUNT(*) FROM categories c WHERE c.event_id = e.id) AS category_count,
           (SELECT COUNT(*) FROM candidates c WHERE c.event_id = e.id) AS candidate_count,
           (SELECT COUNT(*) FROM votes v WHERE v.event_id = e.id) AS vote_count
    FROM voting_events e
    WHERE $whereSql
    ORDER BY {$sortOptions[$sort][1]}
";

$events = [];
$total = 0;
$perPage = 15;
$page = 1;
$pages = 1;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM voting_events e WHERE $whereSql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    // CSV export: every matching row, no paging
    if (admin_get('export') === 'csv') {
        $stmt = $pdo->prepare($select);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['id'], $r['name'], $r['slug'], $r['status'], $r['start_date'], $r['end_date'], $r['category_count'], $r['candidate_count'], $r['vote_count']];
        }
        admin_csv('events-' . date('Y-m-d') . '.csv', ['ID', 'Name', 'Slug', 'Status', 'Start', 'End', 'Categories', 'Candidates', 'Votes'], $rows);
    }

    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, (int) admin_get('page', '1')), $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare($select . " LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN EVENTS LIST ERROR: ' . $e->getMessage());
}

// Summary cards (not affected by the filters)
$stats = ['total' => 0, 'active' => 0, 'upcoming' => 0, 'closed' => 0, 'draft' => 0, 'votes' => 0];
try {
    $row = $pdo->query("
        SELECT COUNT(*) AS total,
               SUM(status = 'active') AS active, SUM(status = 'upcoming') AS upcoming,
               SUM(status = 'closed') AS closed, SUM(status = 'draft') AS draft
        FROM voting_events
    ")->fetch(PDO::FETCH_ASSOC);
    foreach (['total', 'active', 'upcoming', 'closed', 'draft'] as $k) $stats[$k] = (int) ($row[$k] ?? 0);
    $stats['votes'] = (int) $pdo->query('SELECT COUNT(*) FROM votes')->fetchColumn();
} catch (PDOException $e) {
    error_log('ADMIN EVENTS STATS ERROR: ' . $e->getMessage());
}

function event_status_badge($status) {
    switch ($status) {
        case 'active':   return '<span class="badge green">Active</span>';
        case 'upcoming': return '<span class="badge gold">Upcoming</span>';
        case 'closed':   return '<span class="badge">Closed</span>';
        default:         return '<span class="badge">Draft</span>';
    }
}

function format_date_range($start, $end) {
    $s = strtotime($start);
    $e = strtotime($end);
    if (!$s || !$e) return '—';
    if (date('Y-m', $s) === date('Y-m', $e)) return date('M d', $s) . '–' . date('d, Y', $e);
    return date('M d, Y', $s) . ' – ' . date('M d, Y', $e);
}

$exportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
$danger = 'color:#c0392b;border-color:#e6b0aa;';

admin_header('Voting Events', 'events', $admin);
?>
<div class="page-head">
    <div><h1>Voting Events</h1><p>Create and manage voting competitions.</p></div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn" href="<?php echo h($exportUrl); ?>">⭳ Export CSV</a>
        <a class="btn btn-primary" href="event-form.php">＋ Create Event</a>
    </div>
</div>

<?php if (isset($_GET['saved'])): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#efe;color:#2b7a2b;">Event saved successfully.</div>
<?php endif; ?>
<div id="adminFlash" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;"></div>

<div class="grid stats">
    <div class="card stat"><div><div class="label">TOTAL EVENTS</div><h3><?php echo $stats['total']; ?></h3><div class="change"><?php echo $stats['draft']; ?> draft · <?php echo $stats['closed']; ?> closed</div></div><div class="stat-icon">◉</div></div>
    <div class="card stat"><div><div class="label">VOTING OPEN</div><h3><?php echo $stats['active']; ?></h3><div class="change">active right now</div></div><div class="stat-icon">✓</div></div>
    <div class="card stat"><div><div class="label">UPCOMING</div><h3><?php echo $stats['upcoming']; ?></h3><div class="change">not started yet</div></div><div class="stat-icon">◷</div></div>
    <div class="card stat"><div><div class="label">VOTES CAST</div><h3><?php echo number_format($stats['votes']); ?></h3><div class="change">across all events</div></div><div class="stat-icon">★</div></div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="filters">
            <input class="input search" type="text" name="q" placeholder="Search events..." value="<?php echo h($search); ?>">
            <select class="select" name="status">
                <option value="">All Status</option>
                <option value="draft" <?php echo $statusFilter === 'draft' ? 'selected' : ''; ?>>Draft</option>
                <option value="upcoming" <?php echo $statusFilter === 'upcoming' ? 'selected' : ''; ?>>Upcoming</option>
                <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>Active</option>
                <option value="closed" <?php echo $statusFilter === 'closed' ? 'selected' : ''; ?>>Closed</option>
            </select>
            <select class="select" name="sort">
                <?php foreach ($sortOptions as $key => $opt): ?>
                    <option value="<?php echo h($key); ?>" <?php echo $sort === $key ? 'selected' : ''; ?>><?php echo h($opt[0]); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn">Filter</button>
            <?php if ($search !== '' || $statusFilter !== '' || $sort !== 'status'): ?>
                <a class="btn" href="events.php">Clear</a>
            <?php endif; ?>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>ID</th><th>Event</th><th>Dates</th><th>Status</th><th>Categories</th><th>Candidates</th><th>Votes</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($events)): ?>
                        <tr><td colspan="8" class="muted">No events found. <a href="event-form.php">Create the first one →</a></td></tr>
                    <?php else: ?>
                        <?php foreach ($events as $ev): ?>
                            <?php
                                if ($ev['status'] === 'active') {
                                    $qLabel = 'Close voting'; $qValue = 'closed';
                                    $qConfirm = 'Close voting for "' . $ev['name'] . '"? Voters will no longer be able to vote or change their votes.';
                                } elseif ($ev['status'] === 'closed') {
                                    $qLabel = 'Reopen'; $qValue = 'active';
                                    $qConfirm = 'Reopen voting for "' . $ev['name'] . '"? Voters will be able to vote and change votes again.';
                                } else {
                                    $qLabel = 'Open voting'; $qValue = 'active';
                                    $qConfirm = 'Open voting for "' . $ev['name'] . '" now?' . ((int) $ev['candidate_count'] === 0 ? "\n\nNote: it has no candidates yet, so there is nothing to vote on." : '');
                                }
                                $delConfirm = 'Delete the event "' . $ev['name'] . '"?' . "\n\n"
                                    . 'This also permanently deletes its ' . (int) $ev['candidate_count'] . ' candidate(s) and ' . (int) $ev['vote_count'] . " vote(s).\n"
                                    . 'Its ' . (int) $ev['category_count'] . " categor" . ((int) $ev['category_count'] === 1 ? 'y is' : 'ies are') . ' kept but unassigned.';
                            ?>
                            <tr>
                                <td>EVT-<?php echo str_pad((string) $ev['id'], 3, '0', STR_PAD_LEFT); ?></td>
                                <td>
                                    <div style="display:flex;align-items:center;gap:10px;">
                                        <?php if (!empty($ev['image'])): ?>
                                            <img src="<?php echo h(admin_media_url($ev['image'])); ?>" alt="" style="width:44px;height:44px;object-fit:cover;border-radius:8px;">
                                        <?php endif; ?>
                                        <div><b><?php echo h($ev['name']); ?></b><div class="muted" style="font-size:12px;"><?php echo h($ev['slug']); ?></div></div>
                                    </div>
                                </td>
                                <td><?php echo format_date_range($ev['start_date'], $ev['end_date']); ?></td>
                                <td><?php echo event_status_badge($ev['status']); ?></td>
                                <td><?php echo (int) $ev['category_count']; ?></td>
                                <td><?php echo (int) $ev['candidate_count']; ?></td>
                                <td><?php echo number_format((int) $ev['vote_count']); ?></td>
                                <td>
                                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                        <a class="btn btn-sm" href="event-form.php?id=<?php echo (int) $ev['id']; ?>">Edit</a>
                                        <button class="btn btn-sm" type="button" data-admin-action="set_status" data-id="<?php echo (int) $ev['id']; ?>" data-value="<?php echo h($qValue); ?>" data-confirm="<?php echo h($qConfirm); ?>"><?php echo h($qLabel); ?></button>
                                        <button class="btn btn-sm" type="button" style="<?php echo $danger; ?>" data-admin-action="delete" data-id="<?php echo (int) $ev['id']; ?>" data-confirm="<?php echo h($delConfirm); ?>" data-type-confirm="<?php echo (int) $ev['vote_count'] > 0 ? '1' : '0'; ?>">Delete</button>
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