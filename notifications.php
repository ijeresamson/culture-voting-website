<?php
/**
 * CultureVote - Notifications (voter portal)
 * Lives in front-end/ (needs portal-layout.php in the same folder).
 *
 * Lists the signed-in voter's notifications. Vote actions write rows to
 * `notifications` (see candidate.php), and admin broadcasts from the
 * Notifications admin page add a row per recipient, so this list fills up
 * on its own.
 *
 * POST requests are the page's own JSON API:
 *   mark_read (id), mark_all_read, delete (id), clear_read
 * Every action only touches rows that belong to the signed-in user.
 */

$isApi = ($_SERVER['REQUEST_METHOD'] === 'POST');

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';
require_once __DIR__ . '/portal-layout.php';

$user = portal_current_user($pdo, $isApi);
$userId = (int) $user['id'];

const NOTIF_PER_PAGE = 15;

// Filter key => [label, SQL condition (no user binding; user_id is always bound)]
const NOTIF_FILTERS = [
    'all'      => ['All', ''],
    'unread'   => ['Unread', 'is_read = 0'],
    'vote'     => ['Votes', "type = 'vote'"],
    'results'  => ['Results', "type = 'results'"],
    'reminder' => ['Reminders', "type = 'reminder'"],
    'general'  => ['General', "type IN ('general', 'announcement')"],
];

if (!function_exists('notif_icon')) {
    function notif_icon($type)
    {
        $type = strtolower((string) $type);
        if (strpos($type, 'vote') !== false) return '✓';
        if (strpos($type, 'result') !== false) return '🏆';
        if (strpos($type, 'reminder') !== false) return '⏰';
        if (strpos($type, 'announcement') !== false) return '📣';
        return '🔔';
    }
}

if (!function_exists('age_label')) {
    function age_label($seconds)
    {
        $s = max(0, (int) $seconds);
        if ($s < 60) return 'Just now';
        if ($s < 3600) return floor($s / 60) . ' min ago';
        if ($s < 86400) return floor($s / 3600) . ' h ago';
        if ($s < 604800) return floor($s / 86400) . ' d ago';
        return date('M j, Y', time() - $s);
    }
}

/** Counts for the signed-in user: all, unread, read. */
function notif_counts(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('
        SELECT COUNT(*) AS total,
               COALESCE(SUM(is_read = 0), 0) AS unread,
               COALESCE(SUM(is_read = 1), 0) AS read_count
        FROM notifications WHERE user_id = ?
    ');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return [
        'total'  => (int) ($row['total'] ?? 0),
        'unread' => (int) ($row['unread'] ?? 0),
        'read'   => (int) ($row['read_count'] ?? 0),
    ];
}

// ============================================================================
// API (POST)
// ============================================================================
if ($isApi) {
    ob_start();
    $response = ['success' => false, 'errors' => ['Invalid request']];
    try {
        $action = (string) ($_POST['action'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);

        if ($action === 'mark_all_read') {
            $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0')->execute([$userId]);
            $response = ['success' => true];
        } elseif ($action === 'clear_read') {
            $pdo->prepare('DELETE FROM notifications WHERE user_id = ? AND is_read = 1')->execute([$userId]);
            $response = ['success' => true];
        } elseif ($action === 'mark_read' && $id > 0) {
            $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
            $response = ['success' => true];
        } elseif ($action === 'delete' && $id > 0) {
            $pdo->prepare('DELETE FROM notifications WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
            $response = ['success' => true];
        }

        if ($response['success']) {
            $counts = notif_counts($pdo, $userId);
            $response['unread'] = $counts['unread'];
            $response['read'] = $counts['read'];
            $response['total'] = $counts['total'];
            unset($response['errors']);
        }
    } catch (Throwable $e) {
        error_log('NOTIFICATIONS ACTION ERROR: ' . $e->getMessage());
        $response = ['success' => false, 'errors' => ['Something went wrong. Please try again.']];
    }

    $stray = ob_get_clean();
    if ($stray !== '' && $stray !== false) {
        error_log('STRAY OUTPUT during notifications action: ' . $stray);
    }
    header('Content-Type: application/json');
    echo json_encode($response);
    exit;
}

// ============================================================================
// PAGE (GET)
// ============================================================================
$filter = (string) ($_GET['filter'] ?? 'all');
if (!isset(NOTIF_FILTERS[$filter])) $filter = 'all';
$whereSql = 'user_id = ?';
if (NOTIF_FILTERS[$filter][1] !== '') {
    $whereSql .= ' AND ' . NOTIF_FILTERS[$filter][1];
}

$counts = ['total' => 0, 'unread' => 0, 'read' => 0];
$notifications = [];
$filteredTotal = 0;
$perPage = NOTIF_PER_PAGE;
$pages = 1;
$page = 1;
try {
    $counts = notif_counts($pdo, $userId);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE $whereSql");
    $stmt->execute([$userId]);
    $filteredTotal = (int) $stmt->fetchColumn();

    $pages = max(1, (int) ceil($filteredTotal / $perPage));
    $page = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare("
        SELECT id, title, message, type, is_read,
               TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age
        FROM notifications
        WHERE $whereSql
        ORDER BY created_at DESC, id DESC
        LIMIT $perPage OFFSET $offset
    ");
    $stmt->execute([$userId]);
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('NOTIFICATIONS QUERY ERROR: ' . $e->getMessage());
}

$pageLink = function (int $p) use ($filter) {
    return '?' . http_build_query(['filter' => $filter, 'page' => $p]);
};

portal_header('Notifications', 'notifications', $user);
?>
<div class="head">
    <div>
        <h1>Notifications</h1>
        <p>
            Updates about your votes and account.
            <span id="unreadTotal" class="small muted"><?php echo $counts['unread'] > 0 ? '· ' . $counts['unread'] . ' unread' : ''; ?></span>
        </p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button class="btn light" id="markAllBtn" type="button" <?php echo $counts['unread'] > 0 ? '' : 'style="display:none;"'; ?>>Mark all as read</button>
        <button class="btn light" id="clearReadBtn" type="button" <?php echo $counts['read'] > 0 ? '' : 'style="display:none;"'; ?>>Clear read</button>
    </div>
</div>

<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;">
    <?php foreach (NOTIF_FILTERS as $key => $meta): ?>
        <?php $active = $filter === $key; ?>
        <a class="btn light" href="?filter=<?php echo h($key); ?>"
           style="<?php echo $active ? 'font-weight:700;border-color:currentColor;' : 'opacity:.8;'; ?>">
            <?php echo h($meta[0]); ?>
            <?php if ($key === 'unread' && $counts['unread'] > 0): ?>
                <span class="badge gold" style="margin-left:4px;"><?php echo (int) $counts['unread']; ?></span>
            <?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>

<div id="notifError" class="small" style="display:none;margin-bottom:12px;color:#c0392b;"></div>

<div class="card" id="notifList">
    <?php if (empty($notifications)): ?>
        <p class="small muted" id="notifEmpty">
            <?php if ($filter === 'unread'): ?>
                You're all caught up. No unread notifications.
            <?php elseif ($filter !== 'all'): ?>
                No notifications in this category.
            <?php else: ?>
                No notifications yet. They'll appear here when you vote or when there's news about an event.
            <?php endif; ?>
        </p>
    <?php else: ?>
        <?php foreach ($notifications as $n): ?>
            <?php $isRead = (int) $n['is_read'] === 1; ?>
            <div class="row notif" data-id="<?php echo (int) $n['id']; ?>" data-read="<?php echo $isRead ? '1' : '0'; ?>">
                <div style="min-width:0;">
                    <b><?php echo notif_icon($n['type']); ?> <?php echo h($n['title']); ?></b>
                    <?php if (!$isRead): ?><span class="badge gold notif-new">New</span><?php endif; ?>
                    <p class="small muted" style="white-space:pre-wrap;"><?php echo h($n['message']); ?></p>
                    <div class="small muted"><?php echo h(age_label($n['age'])); ?></div>
                </div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:flex-start;">
                    <?php if (!$isRead): ?>
                        <button class="btn light mark-read-btn" type="button">Mark read</button>
                    <?php endif; ?>
                    <button class="btn light delete-btn" type="button" title="Delete notification" aria-label="Delete notification">✕</button>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php if ($pages > 1): ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-top:14px;">
        <?php if ($page > 1): ?><a class="btn light" href="<?php echo h($pageLink($page - 1)); ?>">← Newer</a><?php else: ?><span></span><?php endif; ?>
        <span class="small muted">Page <?php echo $page; ?> of <?php echo $pages; ?></span>
        <?php if ($page < $pages): ?><a class="btn light" href="<?php echo h($pageLink($page + 1)); ?>">Older →</a><?php else: ?><span></span><?php endif; ?>
    </div>
<?php endif; ?>

<script>
(function () {
    var list = document.getElementById('notifList');
    var unreadTotal = document.getElementById('unreadTotal');
    var markAllBtn = document.getElementById('markAllBtn');
    var clearReadBtn = document.getElementById('clearReadBtn');
    var errorBox = document.getElementById('notifError');

    function post(params) {
        return fetch('notifications.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams(params)
        }).then(function (r) { return r.text(); }).then(function (text) {
            try { return JSON.parse(text); } catch (e) { throw new Error('Unexpected response.'); }
        });
    }

    function fail(message) {
        errorBox.textContent = message || 'Something went wrong. Please try again.';
        errorBox.style.display = '';
    }

    function syncCounts(data) {
        var unread = data.unread;
        unreadTotal.textContent = unread > 0 ? '· ' + unread + ' unread' : '';
        markAllBtn.style.display = unread > 0 ? '' : 'none';
        clearReadBtn.style.display = data.read > 0 ? '' : 'none';
        var badge = document.querySelector('a[href="?filter=unread"] .badge');
        if (unread > 0) {
            if (badge) badge.textContent = unread;
        } else if (badge) {
            badge.remove();
        }
    }

    function withButton(btn, work) {
        btn.disabled = true;
        return work().finally(function () { btn.disabled = false; });
    }

    list.addEventListener('click', function (e) {
        var readBtn = e.target.closest('.mark-read-btn');
        var delBtn = e.target.closest('.delete-btn');
        var row = e.target.closest('.notif');
        if (!row) return;
        var id = row.dataset.id;

        if (readBtn) {
            withButton(readBtn, function () {
                return post({ action: 'mark_read', id: id }).then(function (data) {
                    if (!data.success) return fail(data.errors && data.errors[0]);
                    row.dataset.read = '1';
                    row.querySelectorAll('.notif-new').forEach(function (el) { el.remove(); });
                    readBtn.remove();
                    syncCounts(data);
                });
            }).catch(function () { fail(); });
        }

        if (delBtn) {
            if (!confirm('Delete this notification?')) return;
            withButton(delBtn, function () {
                return post({ action: 'delete', id: id }).then(function (data) {
                    if (!data.success) return fail(data.errors && data.errors[0]);
                    row.remove();
                    syncCounts(data);
                    if (!list.querySelector('.notif')) window.location.reload();
                });
            }).catch(function () { fail(); });
        }
    });

    if (markAllBtn) {
        markAllBtn.addEventListener('click', function () {
            withButton(markAllBtn, function () {
                return post({ action: 'mark_all_read' }).then(function (data) {
                    if (!data.success) return fail(data.errors && data.errors[0]);
                    window.location.reload();
                });
            }).catch(function () { fail(); });
        });
    }

    if (clearReadBtn) {
        clearReadBtn.addEventListener('click', function () {
            if (!confirm('Delete all notifications you have already read? This cannot be undone.')) return;
            withButton(clearReadBtn, function () {
                return post({ action: 'clear_read' }).then(function (data) {
                    if (!data.success) return fail(data.errors && data.errors[0]);
                    window.location.reload();
                });
            }).catch(function () { fail(); });
        });
    }
})();
</script>
<?php portal_footer(); ?>