<?php
/**
 * CultureVote Admin - FAQ (list)
 * Save as admin/faq.php. Needs admin/admin-layout.php beside it, the
 * migration in sql/faq-migration.sql, and admin/faq-form.php for add/edit.
 *
 * Display order is `sort_order`. Moving an item up or down renumbers the
 * whole list (10, 20, 30...) so the order always stays consistent.
 * Hidden items are kept in the database but not shown on the public site.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

const FAQ_CATEGORIES = ['General', 'Voting', 'Candidates', 'Account', 'Technical'];
const FAQ_STATUSES = ['active' => 'Visible', 'hidden' => 'Hidden'];

// ============================================================================
// ACTIONS (POST, JSON)
// ============================================================================
if ($isPost) {
    admin_api_guard();
    try {
        $action = (string) ($_POST['action'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);
        $value = (string) ($_POST['value'] ?? '');

        $stmt = $pdo->prepare('SELECT id, question, status FROM faqs WHERE id = ?');
        $stmt->execute([$id]);
        $faq = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$faq) {
            admin_fail('That FAQ no longer exists. Refresh the page.');
        }

        // ---- Show / hide ----
        if ($action === 'set_status') {
            if (!isset(FAQ_STATUSES[$value])) {
                admin_fail('Invalid status.');
            }
            $pdo->prepare('UPDATE faqs SET status = ? WHERE id = ?')->execute([$value, $id]);
            admin_log($pdo, $admin['email'], $value === 'active' ? 'FAQ Shown' : 'FAQ Hidden', "\"{$faq['question']}\" (ID $id)");
            admin_json(['success' => true, 'message' => $value === 'active' ? 'FAQ is now visible on the site.' : 'FAQ is now hidden from the site.']);
        }

        // ---- Move up / down (renumbers the whole list) ----
        if ($action === 'move') {
            if (!in_array($value, ['up', 'down'], true)) {
                admin_fail('Invalid direction.');
            }
            $pdo->beginTransaction();
            $ids = array_map('intval', $pdo->query('SELECT id FROM faqs ORDER BY sort_order ASC, id ASC FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN));
            $pos = array_search($id, $ids, true);
            $target = $value === 'up' ? $pos - 1 : $pos + 1;
            if ($pos === false) {
                $pdo->rollBack();
                admin_fail('That FAQ could not be found in the list. Refresh the page.');
            }
            if ($target >= 0 && $target < count($ids)) {
                [$ids[$pos], $ids[$target]] = [$ids[$target], $ids[$pos]];
                $renumber = $pdo->prepare('UPDATE faqs SET sort_order = ? WHERE id = ?');
                foreach ($ids as $i => $fid) {
                    $renumber->execute([($i + 1) * 10, $fid]);
                }
                admin_log($pdo, $admin['email'], 'FAQ Reordered', "\"{$faq['question']}\" moved $value (ID $id)");
            }
            $pdo->commit();
            admin_json(['success' => true, 'message' => 'Order updated.']);
        }

        // ---- Delete ----
        if ($action === 'delete') {
            $pdo->prepare('DELETE FROM faqs WHERE id = ?')->execute([$id]);
            admin_log($pdo, $admin['email'], 'FAQ Deleted', "\"{$faq['question']}\" (ID $id)");
            admin_json(['success' => true, 'message' => 'FAQ deleted.']);
        }

        admin_fail('Unknown action.');
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('ADMIN FAQ ACTION ERROR: ' . $e->getMessage());
        admin_fail('Something went wrong. Nothing was changed.', 500, admin_dev() ? ['debug' => $e->getMessage()] : []);
    }
}

// ============================================================================
// LIST (GET)
// ============================================================================
$search = admin_get('q');
$search = function_exists('mb_substr') ? mb_substr($search, 0, 100) : substr($search, 0, 100);
$categoryFilter = admin_get('category');
if (!in_array($categoryFilter, FAQ_CATEGORIES, true)) $categoryFilter = '';
$statusFilter = admin_get('status');
if (!isset(FAQ_STATUSES[$statusFilter])) $statusFilter = '';

$where = ['1=1'];
$params = [];
if ($categoryFilter !== '') {
    $where[] = 'f.category = ?';
    $params[] = $categoryFilter;
}
if ($statusFilter !== '') {
    $where[] = 'f.status = ?';
    $params[] = $statusFilter;
}
if ($search !== '') {
    $where[] = '(f.question LIKE ? OR f.answer LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like);
}
$whereSql = implode(' AND ', $where);
$filtersActive = ($search !== '' || $categoryFilter !== '' || $statusFilter !== '');

$select = "
    SELECT f.id, f.question, f.answer, f.category, f.sort_order, f.status, f.updated_at
    FROM faqs f
    WHERE $whereSql
    ORDER BY f.sort_order ASC, f.id ASC
";

$faqs = [];
$total = 0;
$perPage = 20;
$page = 1;
$pages = 1;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM faqs f WHERE $whereSql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    if (admin_get('export') === 'csv') {
        $stmt = $pdo->prepare($select);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['sort_order'], $r['question'], $r['answer'], $r['category'], FAQ_STATUSES[$r['status']], $r['updated_at']];
        }
        admin_csv('faqs-' . date('Y-m-d') . '.csv', ['Order', 'Question', 'Answer', 'Category', 'Visibility', 'Last Updated'], $rows);
    }

    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, (int) admin_get('page', '1')), $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare($select . " LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $faqs = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN FAQ LIST ERROR: ' . $e->getMessage());
}

// Summary cards (not affected by the filters)
$stats = ['total' => 0, 'visible' => 0, 'hidden' => 0, 'updatedAt' => null];
try {
    $row = $pdo->query("
        SELECT COUNT(*) AS total,
               COALESCE(SUM(status = 'active'), 0) AS visible,
               COALESCE(SUM(status = 'hidden'), 0) AS hidden,
               MAX(updated_at) AS updated_at
        FROM faqs
    ")->fetch(PDO::FETCH_ASSOC);
    $stats['total'] = (int) ($row['total'] ?? 0);
    $stats['visible'] = (int) ($row['visible'] ?? 0);
    $stats['hidden'] = (int) ($row['hidden'] ?? 0);
    $stats['updatedAt'] = $row['updated_at'] ?? null;
} catch (PDOException $e) {
    error_log('ADMIN FAQ STATS ERROR: ' . $e->getMessage());
}

$exportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
$danger = 'color:#c0392b;border-color:#e6b0aa;';

admin_header('FAQ', 'faq', $admin);
?>
<div class="page-head">
    <div><h1>FAQ</h1><p>Questions and answers shown on the public website.</p></div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn" href="<?php echo h($exportUrl); ?>">⭳ Export CSV</a>
        <a class="btn btn-primary" href="faq-form.php">＋ Add FAQ</a>
    </div>
</div>

<?php if (isset($_GET['saved'])): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#efe;color:#2b7a2b;">FAQ saved successfully.</div>
<?php endif; ?>
<div id="adminFlash" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;"></div>

<div class="grid stats">
    <div class="card stat"><div><div class="label">TOTAL FAQS</div><h3><?php echo number_format($stats['total']); ?></h3><div class="change">in the database</div></div><div class="stat-icon">?</div></div>
    <div class="card stat"><div><div class="label">VISIBLE</div><h3><?php echo number_format($stats['visible']); ?></h3><div class="change">shown on the site</div></div><div class="stat-icon">✓</div></div>
    <div class="card stat"><div><div class="label">HIDDEN</div><h3><?php echo number_format($stats['hidden']); ?></h3><div class="change">saved, not published</div></div><div class="stat-icon">◌</div></div>
    <div class="card stat"><div><div class="label">LAST UPDATED</div><h3 style="font-size:18px;"><?php echo $stats['updatedAt'] ? h(date('M j, Y', strtotime($stats['updatedAt']))) : '—'; ?></h3><div class="change"><?php echo $stats['updatedAt'] ? h(date('H:i', strtotime($stats['updatedAt']))) : 'no FAQs yet'; ?></div></div><div class="stat-icon">◷</div></div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="filters">
            <input class="input search" type="text" name="q" placeholder="Search question or answer..." value="<?php echo h($search); ?>">
            <select class="select" name="category">
                <option value="">All Categories</option>
                <?php foreach (FAQ_CATEGORIES as $cat): ?>
                    <option value="<?php echo h($cat); ?>" <?php echo $categoryFilter === $cat ? 'selected' : ''; ?>><?php echo h($cat); ?></option>
                <?php endforeach; ?>
            </select>
            <select class="select" name="status">
                <option value="">All Visibility</option>
                <?php foreach (FAQ_STATUSES as $key => $label): ?>
                    <option value="<?php echo h($key); ?>" <?php echo $statusFilter === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn">Filter</button>
            <?php if ($filtersActive): ?><a class="btn" href="faq.php">Clear</a><?php endif; ?>
        </form>

        <?php if ($filtersActive): ?>
            <p class="muted" style="font-size:12px;margin:0 0 10px;">Reordering is turned off while filters are on. Clear filters to change the order.</p>
        <?php endif; ?>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>Order</th><th>Question</th><th>Category</th><th>Visibility</th><th>Updated</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($faqs)): ?>
                        <tr><td colspan="6" class="muted">No FAQs found. <a href="faq-form.php">Add one →</a></td></tr>
                    <?php else: ?>
                        <?php foreach ($faqs as $i => $f): ?>
                            <?php
                                $id = (int) $f['id'];
                                $isVisible = $f['status'] === 'active';
                                $isFirst = $i === 0 && $page === 1;
                                $isLast = $i === count($faqs) - 1 && $page === $pages;
                                $canMove = !$filtersActive;
                                $delConfirm = 'Delete the FAQ "' . $f['question'] . '"?' . "\n\nThis cannot be undone.";
                                $excerpt = function_exists('mb_strimwidth') ? mb_strimwidth($f['answer'], 0, 110, '…') : substr($f['answer'], 0, 110);
                            ?>
                            <tr>
                                <td>
                                    <span class="muted"><?php echo (int) $f['sort_order']; ?></span>
                                </td>
                                <td style="max-width:460px;">
                                    <b><?php echo h($f['question']); ?></b>
                                    <div class="muted" style="font-size:12px;margin-top:2px;"><?php echo h($excerpt); ?></div>
                                </td>
                                <td><span class="badge"><?php echo h($f['category']); ?></span></td>
                                <td>
                                    <?php echo $isVisible ? '<span class="badge green">Visible</span>' : '<span class="badge">Hidden</span>'; ?>
                                </td>
                                <td>
                                    <?php echo h(date('M j, Y', strtotime($f['updated_at']))); ?>
                                </td>
                                <td>
                                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                        <?php if ($canMove): ?>
                                            <button class="btn btn-sm" type="button" data-admin-action="move" data-id="<?php echo $id; ?>" data-value="up" <?php echo $isFirst ? 'disabled' : ''; ?> title="Move up">↑</button>
                                            <button class="btn btn-sm" type="button" data-admin-action="move" data-id="<?php echo $id; ?>" data-value="down" <?php echo $isLast ? 'disabled' : ''; ?> title="Move down">↓</button>
                                        <?php endif; ?>
                                        <a class="btn btn-sm" href="faq-form.php?id=<?php echo $id; ?>">Edit</a>
                                        <button class="btn btn-sm" type="button" data-admin-action="set_status" data-id="<?php echo $id; ?>" data-value="<?php echo $isVisible ? 'hidden' : 'active'; ?>"
                                                data-confirm="<?php echo h($isVisible ? 'Hide this FAQ from the website? It stays saved here.' : 'Show this FAQ on the website?'); ?>">
                                            <?php echo $isVisible ? 'Hide' : 'Show'; ?>
                                        </button>
                                        <button class="btn btn-sm" type="button" style="<?php echo $danger; ?>" data-admin-action="delete" data-id="<?php echo $id; ?>" data-confirm="<?php echo h($delConfirm); ?>">Delete</button>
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