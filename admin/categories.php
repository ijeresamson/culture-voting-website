<?php
/**
 * CultureVote Admin - Categories (list)
 * Save as admin/categories.php. Needs admin/admin-layout.php beside it.
 *
 * Status column: "Disabled" when the category's own switch is off, otherwise
 * the status of the event it belongs to (Active / Upcoming / Closed), or
 * "No Event" if it isn't assigned to one.
 *
 * Enable / Disable: a disabled category disappears from the voting pages
 * and can't receive votes (vote-api.php checks it), but nothing is deleted.
 *
 * Deleting a category removes, in one transaction:
 *   - the category and, through the database's cascade rules, ALL of its
 *     candidates, their photos' records and every vote cast in it
 *   - the candidates' saved-favorites (no cascade of its own)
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
        $id = (int) ($_POST['id'] ?? 0);

        $stmt = $pdo->prepare('SELECT id, name, status, image FROM categories WHERE id = ?');
        $stmt->execute([$id]);
        $category = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$category) {
            admin_fail('That category no longer exists. Refresh the page.');
        }

        if ($action === 'set_status') {
            $value = ((string) ($_POST['value'] ?? '') === '1') ? 1 : 0;
            $pdo->prepare('UPDATE categories SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$value, $id]);
            admin_log($pdo, $admin['email'], $value ? 'Category Enabled' : 'Category Disabled', "Category \"{$category['name']}\" (ID $id)");
            admin_json(['success' => true, 'message' => "\"{$category['name']}\" was " . ($value ? 'enabled.' : 'disabled.')]);
        }

        if ($action === 'delete') {
            $files = [];
            if (!empty($category['image'])) $files[] = $category['image'];

            $stmt = $pdo->prepare("SELECT profile_image FROM candidates WHERE category_id = ? AND profile_image IS NOT NULL AND profile_image <> ''");
            $stmt->execute([$id]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $f) $files[] = $f;

            $stmt = $pdo->prepare('SELECT ci.image FROM candidate_images ci JOIN candidates c ON c.id = ci.candidate_id WHERE c.category_id = ?');
            $stmt->execute([$id]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $f) $files[] = $f;

            $stmt = $pdo->prepare('SELECT DISTINCT event_id FROM candidates WHERE category_id = ?');
            $stmt->execute([$id]);
            $eventIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM candidates WHERE category_id = ?');
            $stmt->execute([$id]);
            $candidateCount = (int) $stmt->fetchColumn();
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM votes WHERE category_id = ?');
            $stmt->execute([$id]);
            $voteCount = (int) $stmt->fetchColumn();

            $pdo->beginTransaction();

            // Tell the people whose votes are about to disappear.
            try {
                $pdo->prepare("
                    INSERT INTO notifications (user_id, title, message, type, is_read, created_at)
                    SELECT DISTINCT v.user_id, 'Vote removed', ?, 'vote', 0, NOW()
                    FROM votes v WHERE v.category_id = ?
                ")->execute(['Your vote in "' . $category['name'] . '" was removed because the category was deleted.', $id]);
            } catch (PDOException $e) {
                error_log('CATEGORY DELETE (notify voters): ' . $e->getMessage());
            }
            try {
                $pdo->prepare('DELETE FROM favorites WHERE candidate_id IN (SELECT id FROM candidates WHERE category_id = ?)')->execute([$id]);
            } catch (PDOException $e) {
                error_log('CATEGORY DELETE (favorites cleanup): ' . $e->getMessage());
            }

            $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]); // cascades candidates, votes, candidate_images
            admin_recount_user_votes($pdo, $eventIds);
            admin_log($pdo, $admin['email'], 'Category Deleted', "Category \"{$category['name']}\" (ID $id) deleted with $candidateCount candidate(s) and $voteCount vote(s)");
            $pdo->commit();

            foreach (array_unique($files) as $f) admin_delete_upload($f);

            admin_json(['success' => true, 'message' => "\"{$category['name']}\" was deleted ($candidateCount candidate(s) and $voteCount vote(s) removed)."]);
        }

        admin_fail('Unknown action.');
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('ADMIN CATEGORIES ACTION ERROR: ' . $e->getMessage());
        admin_fail('Something went wrong. Nothing was changed.', 500, admin_dev() ? ['debug' => $e->getMessage()] : []);
    }
}

// ============================================================================
// LIST (GET)
// ============================================================================
$search = admin_get('q');
$search = function_exists('mb_substr') ? mb_substr($search, 0, 100) : substr($search, 0, 100);
$eventFilter = admin_get('event');          // '' = all, 'none' = unassigned, or an event id
$statusFilter = admin_get('status');        // '' / '1' / '0'
if (!in_array($statusFilter, ['1', '0'], true)) $statusFilter = '';

$sortOptions = [
    'newest'     => ['Newest first',   'cat.id DESC'],
    'name'       => ['Name A–Z',       'cat.name ASC'],
    'candidates' => ['Most nominees',  'candidate_count DESC, cat.name ASC'],
    'votes'      => ['Most votes',     'vote_count DESC, cat.name ASC'],
];
$sort = admin_get('sort');
if (!isset($sortOptions[$sort])) $sort = 'newest';

$events = [];
try {
    $events = $pdo->query("SELECT id, name FROM voting_events ORDER BY FIELD(status,'active','upcoming','draft','closed'), name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN CATEGORIES EVENTS ERROR: ' . $e->getMessage());
}

$where = ['1=1'];
$params = [];
if ($statusFilter !== '') { $where[] = 'cat.status = ?'; $params[] = (int) $statusFilter; }
if ($eventFilter === 'none') {
    $where[] = 'cat.event_id IS NULL';
} elseif ($eventFilter !== '' && ctype_digit($eventFilter)) {
    $where[] = 'cat.event_id = ?';
    $params[] = (int) $eventFilter;
} else {
    $eventFilter = '';
}
if ($search !== '') {
    $where[] = '(cat.name LIKE ? OR cat.slug LIKE ?)';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}
$whereSql = implode(' AND ', $where);

$select = "
    SELECT cat.id, cat.name, cat.slug, cat.image, cat.status, cat.event_id,
           e.name AS event_name, e.status AS event_status,
           (SELECT COUNT(*) FROM candidates c WHERE c.category_id = cat.id) AS candidate_count,
           (SELECT COUNT(*) FROM votes v WHERE v.category_id = cat.id) AS vote_count
    FROM categories cat
    LEFT JOIN voting_events e ON e.id = cat.event_id
    WHERE $whereSql
    ORDER BY {$sortOptions[$sort][1]}
";

$categories = [];
$total = 0;
$perPage = 15;
$page = 1;
$pages = 1;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM categories cat WHERE $whereSql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    if (admin_get('export') === 'csv') {
        $stmt = $pdo->prepare($select);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['id'], $r['name'], $r['slug'], $r['event_name'] ?? 'Unassigned', $r['status'] ? 'Enabled' : 'Disabled', $r['candidate_count'], $r['vote_count']];
        }
        admin_csv('categories-' . date('Y-m-d') . '.csv', ['ID', 'Name', 'Slug', 'Event', 'Status', 'Candidates', 'Votes'], $rows);
    }

    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, (int) admin_get('page', '1')), $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare($select . " LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN CATEGORIES LIST ERROR: ' . $e->getMessage());
}

$stats = ['total' => 0, 'enabled' => 0, 'unassigned' => 0, 'candidates' => 0];
try {
    $row = $pdo->query('SELECT COUNT(*) AS total, SUM(status = 1) AS enabled, SUM(event_id IS NULL) AS unassigned FROM categories')->fetch(PDO::FETCH_ASSOC);
    $stats['total'] = (int) ($row['total'] ?? 0);
    $stats['enabled'] = (int) ($row['enabled'] ?? 0);
    $stats['unassigned'] = (int) ($row['unassigned'] ?? 0);
    $stats['candidates'] = (int) $pdo->query('SELECT COUNT(*) FROM candidates')->fetchColumn();
} catch (PDOException $e) {
    error_log('ADMIN CATEGORIES STATS ERROR: ' . $e->getMessage());
}

function category_status_badge($catStatus, $eventStatus) {
    if ((int) $catStatus === 0) return '<span class="badge">Disabled</span>';
    switch ($eventStatus) {
        case 'active':   return '<span class="badge green">Active</span>';
        case 'upcoming': return '<span class="badge gold">Upcoming</span>';
        case 'closed':   return '<span class="badge">Closed</span>';
        default:         return '<span class="badge">No Event</span>';
    }
}

$exportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
$danger = 'color:#c0392b;border-color:#e6b0aa;';
$filtersActive = ($search !== '' || $statusFilter !== '' || $eventFilter !== '' || $sort !== 'newest');

admin_header('Categories', 'categories', $admin);
?>
<div class="page-head">
    <div><h1>Categories</h1><p>Organize candidates into voting categories.</p></div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn" href="<?php echo h($exportUrl); ?>">⭳ Export CSV</a>
        <a class="btn btn-primary" href="category-form.php">＋ Add Category</a>
    </div>
</div>

<?php if (isset($_GET['saved'])): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#efe;color:#2b7a2b;">Category saved successfully.</div>
<?php endif; ?>
<div id="adminFlash" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;"></div>

<div class="grid stats">
    <div class="card stat"><div><div class="label">TOTAL CATEGORIES</div><h3><?php echo $stats['total']; ?></h3><div class="change"><?php echo $stats['enabled']; ?> enabled</div></div><div class="stat-icon">▦</div></div>
    <div class="card stat"><div><div class="label">NOMINEES</div><h3><?php echo number_format($stats['candidates']); ?></h3><div class="change">across all categories</div></div><div class="stat-icon">★</div></div>
    <div class="card stat"><div><div class="label">NOT ASSIGNED</div><h3><?php echo $stats['unassigned']; ?></h3><div class="change">no event yet</div></div><div class="stat-icon">◉</div></div>
    <div class="card stat"><div><div class="label">DISABLED</div><h3><?php echo $stats['total'] - $stats['enabled']; ?></h3><div class="change">hidden from voters</div></div><div class="stat-icon">!</div></div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="filters">
            <input class="input search" type="text" name="q" placeholder="Search categories..." value="<?php echo h($search); ?>">
            <select class="select" name="event">
                <option value="">All Events</option>
                <option value="none" <?php echo $eventFilter === 'none' ? 'selected' : ''; ?>>Not assigned</option>
                <?php foreach ($events as $ev): ?>
                    <option value="<?php echo (int) $ev['id']; ?>" <?php echo $eventFilter === (string) $ev['id'] ? 'selected' : ''; ?>><?php echo h($ev['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <select class="select" name="status">
                <option value="">All Status</option>
                <option value="1" <?php echo $statusFilter === '1' ? 'selected' : ''; ?>>Enabled</option>
                <option value="0" <?php echo $statusFilter === '0' ? 'selected' : ''; ?>>Disabled</option>
            </select>
            <select class="select" name="sort">
                <?php foreach ($sortOptions as $key => $opt): ?>
                    <option value="<?php echo h($key); ?>" <?php echo $sort === $key ? 'selected' : ''; ?>><?php echo h($opt[0]); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn">Filter</button>
            <?php if ($filtersActive): ?><a class="btn" href="categories.php">Clear</a><?php endif; ?>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>ID</th><th>Category</th><th>Event</th><th>Nominees</th><th>Votes</th><th>Status</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($categories)): ?>
                        <tr><td colspan="7" class="muted">No categories found. <a href="category-form.php">Add one →</a></td></tr>
                    <?php else: ?>
                        <?php foreach ($categories as $cat): ?>
                            <?php
                                $enabled = (int) $cat['status'] === 1;
                                $toggleConfirm = $enabled
                                    ? 'Disable "' . $cat['name'] . '"? It will be hidden from the voting pages and can\'t receive votes. Nothing is deleted.'
                                    : 'Enable "' . $cat['name'] . '" again?';
                                $delConfirm = 'Delete the category "' . $cat['name'] . '"?' . "\n\n"
                                    . 'This also permanently deletes its ' . (int) $cat['candidate_count'] . ' candidate(s) and ' . (int) $cat['vote_count'] . " vote(s).\n"
                                    . 'Voters whose votes are removed will be notified.';
                            ?>
                            <tr>
                                <td>CAT-<?php echo str_pad((string) $cat['id'], 3, '0', STR_PAD_LEFT); ?></td>
                                <td>
                                    <div style="display:flex;align-items:center;gap:10px;">
                                        <?php if (!empty($cat['image'])): ?>
                                            <img src="<?php echo h(admin_media_url($cat['image'])); ?>" alt="" style="width:40px;height:40px;object-fit:cover;border-radius:8px;">
                                        <?php endif; ?>
                                        <div><b><?php echo h($cat['name']); ?></b><div class="muted" style="font-size:12px;"><?php echo h($cat['slug']); ?></div></div>
                                    </div>
                                </td>
                                <td><?php echo $cat['event_name'] ? h($cat['event_name']) : '<span class="muted">Unassigned</span>'; ?></td>
                                <td><?php echo (int) $cat['candidate_count']; ?></td>
                                <td><?php echo number_format((int) $cat['vote_count']); ?></td>
                                <td><?php echo category_status_badge($cat['status'], $cat['event_status']); ?></td>
                                <td>
                                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                        <a class="btn btn-sm" href="category-form.php?id=<?php echo (int) $cat['id']; ?>">Edit</a>
                                        <button class="btn btn-sm" type="button" data-admin-action="set_status" data-id="<?php echo (int) $cat['id']; ?>" data-value="<?php echo $enabled ? '0' : '1'; ?>" data-confirm="<?php echo h($toggleConfirm); ?>"><?php echo $enabled ? 'Disable' : 'Enable'; ?></button>
                                        <button class="btn btn-sm" type="button" style="<?php echo $danger; ?>" data-admin-action="delete" data-id="<?php echo (int) $cat['id']; ?>" data-confirm="<?php echo h($delConfirm); ?>" data-type-confirm="<?php echo ((int) $cat['vote_count'] > 0 || (int) $cat['candidate_count'] > 0) ? '1' : '0'; ?>">Delete</button>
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