<?php
/**
 * CultureVote Admin - Contact Messages (list)
 * Save as admin/messages.php. Needs admin/admin-layout.php beside it.
 *
 * Status flow: unread -> read -> replied. "Mark replied" is used after the
 * admin answers from their own mail client (the Reply button opens it with
 * the sender's address and subject filled in). Nothing is sent by this page.
 *
 * Delete removes the enquiry permanently. Nothing else is affected.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

$statusLabels = [
    'unread'  => 'Unread',
    'read'    => 'Read',
    'replied' => 'Replied',
];

// ============================================================================
// ACTIONS (POST, JSON)
// ============================================================================
if ($isPost) {
    admin_api_guard();
    try {
        $action = (string) ($_POST['action'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);

        $stmt = $pdo->prepare('SELECT id, name, email, status FROM contact_messages WHERE id = ?');
        $stmt->execute([$id]);
        $msg = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$msg) {
            admin_fail('That message no longer exists. Refresh the page.');
        }

        if ($action === 'set_status') {
            $value = (string) ($_POST['value'] ?? '');
            if (!isset($statusLabels[$value]) || $value === 'unread') {
                admin_fail('Invalid status.');
            }
            $pdo->prepare('UPDATE contact_messages SET status = ? WHERE id = ?')->execute([$value, $id]);
            admin_log($pdo, $admin['email'], 'Message ' . ucfirst($value), "Message from \"{$msg['name']}\" <{$msg['email']}> (ID $id) marked $value");
            admin_json(['success' => true, 'message' => "Message from {$msg['name']} marked as {$statusLabels[$value]}."]);
        }

        if ($action === 'delete') {
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM contact_messages WHERE id = ?')->execute([$id]);
            admin_log($pdo, $admin['email'], 'Message Deleted', "Message from \"{$msg['name']}\" <{$msg['email']}> (ID $id) deleted");
            $pdo->commit();
            admin_json(['success' => true, 'message' => "Message from {$msg['name']} was deleted."]);
        }

        admin_fail('Unknown action.');
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('ADMIN MESSAGES ACTION ERROR: ' . $e->getMessage());
        admin_fail('Something went wrong. Nothing was changed.', 500, admin_dev() ? ['debug' => $e->getMessage()] : []);
    }
}

// ============================================================================
// LIST (GET)
// ============================================================================
$search = admin_get('q');
$search = function_exists('mb_substr') ? mb_substr($search, 0, 100) : substr($search, 0, 100);
$statusFilter = admin_get('status');
if (!isset($statusLabels[$statusFilter])) $statusFilter = '';

$where = ['1=1'];
$params = [];
if ($statusFilter !== '') {
    $where[] = 'm.status = ?';
    $params[] = $statusFilter;
}
if ($search !== '') {
    $where[] = '(m.name LIKE ? OR m.email LIKE ? OR m.subject LIKE ? OR m.message LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
$whereSql = implode(' AND ', $where);
$filtersActive = ($search !== '' || $statusFilter !== '');

$select = "
    SELECT m.id, m.name, m.email, m.subject, m.message, m.status, m.created_at
    FROM contact_messages m
    WHERE $whereSql
    ORDER BY m.created_at DESC, m.id DESC
";

$messages = [];
$total = 0;
$perPage = 15;
$page = 1;
$pages = 1;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM contact_messages m WHERE $whereSql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    if (admin_get('export') === 'csv') {
        $stmt = $pdo->prepare($select);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [$r['id'], $r['name'], $r['email'], $r['subject'], $r['message'], $statusLabels[$r['status']] ?? $r['status'], $r['created_at']];
        }
        admin_csv('messages-' . date('Y-m-d') . '.csv',
            ['ID', 'Name', 'Email', 'Subject', 'Message', 'Status', 'Received At'], $rows);
    }

    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, (int) admin_get('page', '1')), $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare($select . " LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN MESSAGES LIST ERROR: ' . $e->getMessage());
}

// Summary cards (not affected by the filters)
$stats = ['total' => 0, 'unread' => 0, 'replied' => 0, 'lastAt' => null];
try {
    $row = $pdo->query("
        SELECT COUNT(*) AS total,
               COALESCE(SUM(status = 'unread'), 0) AS unread,
               COALESCE(SUM(status = 'replied'), 0) AS replied,
               MAX(created_at) AS last_at
        FROM contact_messages
    ")->fetch(PDO::FETCH_ASSOC);
    $stats['total'] = (int) ($row['total'] ?? 0);
    $stats['unread'] = (int) ($row['unread'] ?? 0);
    $stats['replied'] = (int) ($row['replied'] ?? 0);
    $stats['lastAt'] = $row['last_at'] ?? null;
} catch (PDOException $e) {
    error_log('ADMIN MESSAGES STATS ERROR: ' . $e->getMessage());
}

$exportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
$danger = 'color:#c0392b;border-color:#e6b0aa;';
$unreadStyle = 'background:#fff7e0;color:#8a6d00;';

admin_header('Contact Messages', 'messages', $admin);
?>
<div class="page-head">
    <div><h1>Contact Messages</h1><p>Read and manage website enquiries.</p></div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn" href="<?php echo h($exportUrl); ?>">⭳ Export CSV</a>
    </div>
</div>

<div id="adminFlash" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;"></div>

<div class="grid stats">
    <div class="card stat"><div><div class="label">TOTAL MESSAGES</div><h3><?php echo number_format($stats['total']); ?></h3><div class="change">all enquiries received</div></div><div class="stat-icon">✉</div></div>
    <div class="card stat"><div><div class="label">UNREAD</div><h3><?php echo number_format($stats['unread']); ?></h3><div class="change">need attention</div></div><div class="stat-icon">!</div></div>
    <div class="card stat"><div><div class="label">REPLIED</div><h3><?php echo number_format($stats['replied']); ?></h3><div class="change">marked as answered</div></div><div class="stat-icon">✓</div></div>
    <div class="card stat"><div><div class="label">LAST RECEIVED</div><h3 style="font-size:18px;"><?php echo $stats['lastAt'] ? h(date('M j, Y', strtotime($stats['lastAt']))) : '—'; ?></h3><div class="change"><?php echo $stats['lastAt'] ? h(date('H:i', strtotime($stats['lastAt']))) : 'no messages yet'; ?></div></div><div class="stat-icon">◷</div></div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="filters">
            <input class="input search" type="text" name="q" placeholder="Search name, email, subject, message..." value="<?php echo h($search); ?>">
            <select class="select" name="status">
                <option value="">All Status</option>
                <?php foreach ($statusLabels as $key => $label): ?>
                    <option value="<?php echo h($key); ?>" <?php echo $statusFilter === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn">Filter</button>
            <?php if ($filtersActive): ?><a class="btn" href="messages.php">Clear</a><?php endif; ?>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr><th>ID</th><th>Sender</th><th>Email</th><th>Subject</th><th>Received</th><th>Status</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($messages)): ?>
                        <tr><td colspan="7" class="muted">No messages found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($messages as $m): ?>
                            <?php
                                $id = (int) $m['id'];
                                $status = $m['status'];
                                $validEmail = filter_var($m['email'], FILTER_VALIDATE_EMAIL) !== false;
                                $replySubject = 'Re: ' . ($m['subject'] !== null && $m['subject'] !== '' ? $m['subject'] : 'Your enquiry');
                                $mailto = 'mailto:' . $m['email'] . '?subject=' . rawurlencode($replySubject);
                                $delConfirm = 'Delete the message from "' . $m['name'] . '"?' . "\n\nThis cannot be undone.";
                            ?>
                            <tr>
                                <td>MSG-<?php echo str_pad((string) $id, 4, '0', STR_PAD_LEFT); ?></td>
                                <td><b><?php echo h($m['name']); ?></b></td>
                                <td><?php echo h($m['email']); ?></td>
                                <td>
                                    <?php echo $m['subject'] !== null && $m['subject'] !== '' ? h($m['subject']) : '<span class="muted">(no subject)</span>'; ?>
                                </td>
                                <td>
                                    <?php echo h(date('M j, Y', strtotime($m['created_at']))); ?>
                                    <div class="muted" style="font-size:12px;"><?php echo h(date('H:i', strtotime($m['created_at']))); ?></div>
                                </td>
                                <td>
                                    <?php if ($status === 'unread'): ?>
                                        <span class="badge" style="<?php echo $unreadStyle; ?>">Unread</span>
                                    <?php elseif ($status === 'replied'): ?>
                                        <span class="badge green">Replied</span>
                                    <?php else: ?>
                                        <span class="badge">Read</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                        <button class="btn btn-sm" type="button" onclick="toggleMessage(<?php echo $id; ?>)">View</button>
                                        <?php if ($validEmail): ?>
                                            <a class="btn btn-sm" href="<?php echo h($mailto); ?>">Reply</a>
                                        <?php endif; ?>
                                        <?php if ($status === 'unread'): ?>
                                            <button class="btn btn-sm" type="button" data-admin-action="set_status" data-id="<?php echo $id; ?>" data-value="read">Mark read</button>
                                        <?php endif; ?>
                                        <?php if ($status !== 'replied'): ?>
                                            <button class="btn btn-sm" type="button" data-admin-action="set_status" data-id="<?php echo $id; ?>" data-value="replied">Mark replied</button>
                                        <?php endif; ?>
                                        <button class="btn btn-sm" type="button" style="<?php echo $danger; ?>" data-admin-action="delete" data-id="<?php echo $id; ?>" data-confirm="<?php echo h($delConfirm); ?>">Delete</button>
                                    </div>
                                </td>
                            </tr>
                            <tr id="msg-<?php echo $id; ?>" style="display:none;">
                                <td colspan="7" style="background:#fafafa;">
                                    <div style="padding:8px 4px;">
                                        <div class="muted" style="font-size:12px;margin-bottom:8px;">
                                            From <?php echo h($m['name']); ?> &lt;<?php echo h($m['email']); ?>&gt; ·
                                            <?php echo h(date('M j, Y H:i', strtotime($m['created_at']))); ?>
                                        </div>
                                        <div style="white-space:normal;line-height:1.6;"><?php echo nl2br(h($m['message'])); ?></div>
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

<script>
function toggleMessage(id) {
    var row = document.getElementById('msg-' + id);
    if (row) row.style.display = row.style.display === 'none' ? '' : 'none';
}
</script>
<?php admin_footer(); ?>