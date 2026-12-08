<?php
/**
 * CultureVote Admin - Notifications (list)
 * Save as admin/notifications.php. Needs admin/admin-layout.php beside it and
 * the migration in sql/notifications-migration.sql.
 *
 * Each row is one campaign (a notification_batches record). The read counts
 * come from the per-user copies in `notifications` that belong to it.
 *
 * Delete removes the campaign and every user's copy of it, in one transaction.
 * Users, votes and events are not touched.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

$typeLabels = [
    'general'      => 'General',
    'announcement' => 'Announcement',
    'reminder'     => 'Voting reminder',
    'results'      => 'Results',
];

// ============================================================================
// ACTIONS (POST, JSON)
// ============================================================================
if ($isPost) {
    admin_api_guard();
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action !== 'delete') {
            admin_fail('Unknown action.');
        }

        $id = (int) ($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT id, title, recipients_count FROM notification_batches WHERE id = ?');
        $stmt->execute([$id]);
        $batch = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$batch) {
            admin_fail('That notification no longer exists. Refresh the page.');
        }

        $pdo->beginTransaction();
        $del = $pdo->prepare('DELETE FROM notifications WHERE batch_id = ?');
        $del->execute([$id]);
        $removed = $del->rowCount();
        $pdo->prepare('DELETE FROM notification_batches WHERE id = ?')->execute([$id]);
        admin_log($pdo, $admin['email'], 'Notification Deleted', "\"{$batch['title']}\" (ID $id) removed from $removed inbox(es)");
        $pdo->commit();

        admin_json(['success' => true, 'message' => "\"{$batch['title']}\" was deleted from $removed inbox(es)."]);
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('ADMIN NOTIFICATIONS ACTION ERROR: ' . $e->getMessage());
        admin_fail('Something went wrong. Nothing was changed.', 500, admin_dev() ? ['debug' => $e->getMessage()] : []);
    }
}

// ============================================================================
// LIST (GET)
// ============================================================================
$search = admin_get('q');
$search = function_exists('mb_substr') ? mb_substr($search, 0, 100) : substr($search, 0, 100);
$typeFilter = admin_get('type');
$audienceFilter = admin_get('audience');
if (!isset($typeLabels[$typeFilter])) $typeFilter = '';
if (!in_array($audienceFilter, ['active', 'role', 'event'], true)) $audienceFilter = '';

$where = ['1=1'];
$params = [];
if ($typeFilter !== '') {
    $where[] = 'b.type = ?';
    $params[] = $typeFilter;
}
if ($audienceFilter !== '') {
    $where[] = 'b.audience = ?';
    $params[] = $audienceFilter;
}
if ($search !== '') {
    $where[] = '(b.title LIKE ? OR b.message LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like);
}
$whereSql = implode(' AND ', $where);
$filtersActive = ($search !== '' || $typeFilter !== '' || $audienceFilter !== '');

$select = "
    SELECT b.id, b.title, b.message, b.type, b.audience_label, b.recipients_count,
           b.created_by_email, b.created_at,
           (SELECT COUNT(*) FROM notifications n WHERE n.batch_id = b.id AND n.is_read = 1) AS read_count
    FROM notification_batches b
    WHERE $whereSql
    ORDER BY b.created_at DESC, b.id DESC
";

$notifications = [];
$total = 0;
$perPage = 15;
$page = 1;
$pages = 1;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notification_batches b WHERE $whereSql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    if (admin_get('export') === 'csv') {
        $stmt = $pdo->prepare($select);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                $r['id'], $r['title'], $typeLabels[$r['type']] ?? $r['type'], $r['audience_label'],
                $r['recipients_count'], $r['read_count'], $r['created_at'], $r['created_by_email'],
            ];
        }
        admin_csv('notifications-' . date('Y-m-d') . '.csv',
            ['ID', 'Title', 'Type', 'Audience', 'Recipients', 'Read', 'Sent At', 'Sent By'], $rows);
    }

    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, (int) admin_get('page', '1')), $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare($select . " LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN NOTIFICATIONS LIST ERROR: ' . $e->getMessage());
}

// Summary cards (not affected by the filters)
$stats = ['campaigns' => 0, 'recipients' => 0, 'readTotal' => 0, 'read' => 0, 'lastSent' => null];
try {
    $row = $pdo->query('SELECT COUNT(*) AS campaigns, COALESCE(SUM(recipients_count), 0) AS recipients, MAX(created_at) AS last_sent FROM notification_batches')
        ->fetch(PDO::FETCH_ASSOC);
    $stats['campaigns'] = (int) ($row['campaigns'] ?? 0);
    $stats['recipients'] = (int) ($row['recipients'] ?? 0);
    $stats['lastSent'] = $row['last_sent'] ?? null;

    $row = $pdo->query('SELECT COUNT(*) AS total, COALESCE(SUM(is_read), 0) AS read_count FROM notifications WHERE batch_id IS NOT NULL')
        ->fetch(PDO::FETCH_ASSOC);
    $stats['readTotal'] = (int) ($row['total'] ?? 0);
    $stats['read'] = (int) ($row['read_count'] ?? 0);
} catch (PDOException $e) {
    error_log('ADMIN NOTIFICATIONS STATS ERROR: ' . $e->getMessage());
}
$readRate = $stats['readTotal'] > 0 ? round($stats['read'] / $stats['readTotal'] * 100) : 0;

$exportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
$danger = 'color:#c0392b;border-color:#e6b0aa;';

admin_header('Notifications', 'notifications', $admin);
?>
<div class="page-head">
    <div><h1>Notifications</h1><p>Create and manage user notifications.</p></div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn" href="<?php echo h($exportUrl); ?>">⭳ Export CSV</a>
        <a class="btn btn-primary" href="notification-form.php">＋ Create Notification</a>
    </div>
</div>

<?php if (isset($_GET['sent'])): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#efe;color:#2b7a2b;">Notification sent to all matching users.</div>
<?php endif; ?>
<div id="adminFlash" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;"></div>

<div class="grid stats">
    <div class="card stat"><div><div class="label">CAMPAIGNS</div><h3><?php echo number_format($stats['campaigns']); ?></h3><div class="change">sent so far</div></div><div class="stat-icon">♢</div></div>
    <div class="card stat"><div><div class="label">RECIPIENTS</div><h3><?php echo number_format($stats['recipients']); ?></h3><div class="change">inbox copies delivered</div></div><div class="stat-icon">♙</div></div>
    <div class="card stat"><div><div class="label">READ RATE</div><h3><?php echo $readRate; ?>%</h3><div class="change"><?php echo number_format($stats['read']); ?> of <?php echo number_format($stats['readTotal']); ?> read</div></div><div class="stat-icon">✓</div></div>
    <div class="card stat"><div><div class="label">LAST SENT</div><h3 style="font-size:18px;"><?php echo $stats['lastSent'] ? h(date('M j, Y', strtotime($stats['lastSent']))) : '—'; ?></h3><div class="change"><?php echo $stats['lastSent'] ? h(date('H:i', strtotime($stats['lastSent']))) : 'nothing sent yet'; ?></div></div><div class="stat-icon">◷</div></div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="filters">
            <input class="input search" type="text" name="q" placeholder="Search title or message..." value="<?php echo h($search); ?>">
            <select class="select" name="type">
                <option value="">All Types</option>
                <?php foreach ($typeLabels as $key => $label): ?>
                    <option value="<?php echo h($key); ?>" <?php echo $typeFilter === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                <?php endforeach; ?>
            </select>
            <select class="select" name="audience">
                <option value="">All Audiences</option>
                <option value="active" <?php echo $audienceFilter === 'active' ? 'selected' : ''; ?>>All active users</option>
                <option value="role" <?php echo $audienceFilter === 'role' ? 'selected' : ''; ?>>Users with a role</option>
                <option value="event" <?php echo $audienceFilter === 'event' ? 'selected' : ''; ?>>Voters of an event</option>
            </select>
            <button type="submit" class="btn">Filter</button>
            <?php if ($filtersActive): ?><a class="btn" href="notifications.php">Clear</a><?php endif; ?>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>ID</th><th>Notification</th><th>Type</th><th>Audience</th><th>Recipients</th><th>Read</th><th>Sent</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($notifications)): ?>
                        <tr><td colspan="8" class="muted">No notifications found. <a href="notification-form.php">Create one →</a></td></tr>
                    <?php else: ?>
                        <?php foreach ($notifications as $n): ?>
                            <?php
                                $recipients = (int) $n['recipients_count'];
                                $readCount = (int) $n['read_count'];
                                $pct = $recipients > 0 ? (int) round($readCount / $recipients * 100) : 0;
                                $excerpt = function_exists('mb_strimwidth')
                                    ? mb_strimwidth($n['message'], 0, 90, '…')
                                    : substr($n['message'], 0, 90);
                                $delConfirm = 'Delete "' . $n['title'] . '"?' . "\n\n"
                                    . 'It will be removed from the inbox of all ' . $recipients . " recipient(s).\n"
                                    . 'This cannot be undone.';
                            ?>
                            <tr>
                                <td>NTF-<?php echo str_pad((string) $n['id'], 3, '0', STR_PAD_LEFT); ?></td>
                                <td>
                                    <b><?php echo h($n['title']); ?></b>
                                    <div class="muted" style="font-size:12px;max-width:380px;"><?php echo h($excerpt); ?></div>
                                </td>
                                <td><span class="badge"><?php echo h($typeLabels[$n['type']] ?? $n['type']); ?></span></td>
                                <td><?php echo h($n['audience_label']); ?></td>
                                <td><?php echo number_format($recipients); ?></td>
                                <td>
                                    <?php echo number_format($readCount); ?>
                                    <span class="muted" style="font-size:12px;">(<?php echo $pct; ?>%)</span>
                                </td>
                                <td>
                                    <?php echo h(date('M j, Y', strtotime($n['created_at']))); ?>
                                    <div class="muted" style="font-size:12px;"><?php echo h(date('H:i', strtotime($n['created_at']))); ?></div>
                                </td>
                                <td>
                                    <button class="btn btn-sm" type="button" style="<?php echo $danger; ?>"
                                            data-admin-action="delete" data-id="<?php echo (int) $n['id']; ?>"
                                            data-confirm="<?php echo h($delConfirm); ?>">Delete</button>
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