<?php
/**
 * CultureVote Admin - Create Notification (form)
 * Save as admin/notification-form.php. Needs admin/admin-layout.php beside it
 * and the migration in sql/notifications-migration.sql.
 *
 * Sending creates one notification_batches row (the campaign) and one
 * notifications row per matching active user, all in one transaction, so a
 * failure part-way leaves nothing half-sent.
 *
 * Audiences:
 *   active  - every active user
 *   role    - active users with a chosen role
 *   event   - active users who have voted in a chosen event
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

$typeOptions = [
    'general'      => 'General',
    'announcement' => 'Announcement',
    'reminder'     => 'Voting reminder',
    'results'      => 'Results',
];
$roleOptions = ['user' => 'Users', 'moderator' => 'Moderators', 'admin' => 'Admins'];
$audienceOptions = [
    'active' => 'All active users',
    'role'   => 'Active users with a role',
    'event'  => 'Voters of an event',
];

$events = [];
try {
    $events = $pdo->query('SELECT id, name FROM voting_events ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('ADMIN NOTIFICATION FORM LOOKUPS ERROR: ' . $e->getMessage());
}
$eventNames = [];
foreach ($events as $ev) {
    $eventNames[(int) $ev['id']] = $ev['name'];
}

/**
 * Returns [select SQL that yields user ids, its bound params, human label].
 * Only ever called with values that passed validation.
 */
function notification_audience(array $v, array $eventNames, array $roleOptions): array
{
    if ($v['audience'] === 'event') {
        $eventId = (int) $v['event_id'];
        return [
            "SELECT DISTINCT u.id FROM users u
               JOIN votes vo ON vo.user_id = u.id
              WHERE u.status = 'active' AND vo.event_id = ?",
            [$eventId],
            'Voters of ' . $eventNames[$eventId],
        ];
    }
    if ($v['audience'] === 'role') {
        return [
            "SELECT u.id FROM users u WHERE u.status = 'active' AND u.role = ?",
            [$v['role']],
            'Active ' . strtolower($roleOptions[$v['role']]),
        ];
    }
    return ["SELECT u.id FROM users u WHERE u.status = 'active'", [], 'All active users'];
}

function ntf_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
}

function ntf_error(array $errors, string $key): string
{
    return isset($errors[$key])
        ? '<div style="color:#c0392b;font-size:12px;margin-top:4px;">' . h($errors[$key]) . '</div>'
        : '';
}

$values = ['title' => '', 'message' => '', 'type' => 'general', 'audience' => 'active', 'role' => 'user', 'event_id' => ''];
$errors = [];

// ============================================================================
// SEND (POST)
// ============================================================================
if ($isPost) {
    foreach (array_keys($values) as $key) {
        $values[$key] = trim((string) ($_POST[$key] ?? ''));
    }

    if ($values['title'] === '') {
        $errors['title'] = 'Enter a title.';
    } elseif (ntf_len($values['title']) > 200) {
        $errors['title'] = 'Keep the title under 200 characters.';
    }

    if ($values['message'] === '') {
        $errors['message'] = 'Write the message.';
    } elseif (ntf_len($values['message']) > 1000) {
        $errors['message'] = 'Keep the message under 1000 characters.';
    }

    if (!isset($typeOptions[$values['type']])) {
        $errors['type'] = 'Choose a type.';
    }
    if (!isset($audienceOptions[$values['audience']])) {
        $errors['audience'] = 'Choose who should receive it.';
    }
    if ($values['audience'] === 'role' && !isset($roleOptions[$values['role']])) {
        $errors['role'] = 'Choose a role.';
    }
    if ($values['audience'] === 'event' && !isset($eventNames[(int) $values['event_id']])) {
        $errors['event_id'] = 'Choose an event.';
    }

    if (!$errors) {
        [$audienceSql, $audienceParams, $audienceLabel] = notification_audience($values, $eventNames, $roleOptions);

        try {
            $countStmt = $pdo->prepare("SELECT COUNT(*) FROM ($audienceSql) t");
            $countStmt->execute($audienceParams);
            $recipients = (int) $countStmt->fetchColumn();

            if ($recipients === 0) {
                $errors['audience'] = 'No users match that audience yet, so nothing was sent.';
            } else {
                $pdo->beginTransaction();

                $pdo->prepare('
                    INSERT INTO notification_batches
                        (title, message, type, audience, audience_label, recipients_count, created_by_email, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                ')->execute([
                    $values['title'], $values['message'], $values['type'],
                    $values['audience'], $audienceLabel, $recipients, $admin['email'],
                ]);
                $batchId = (int) $pdo->lastInsertId();

                $pdo->prepare("
                    INSERT INTO notifications (user_id, title, message, type, is_read, created_at, batch_id)
                    SELECT t.id, ?, ?, ?, 0, NOW(), ? FROM ($audienceSql) t
                ")->execute(array_merge(
                    [$values['title'], $values['message'], $values['type'], $batchId],
                    $audienceParams
                ));

                admin_log($pdo, $admin['email'], 'Notification Sent',
                    "\"{$values['title']}\" to $recipients user(s): $audienceLabel");
                $pdo->commit();

                header('Location: notifications.php?sent=1');
                exit;
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('ADMIN NOTIFICATION SEND ERROR: ' . $e->getMessage());
            $errors['form'] = 'Something went wrong and nothing was sent. Please try again.';
        }
    }
}

admin_header('Create Notification', 'notifications', $admin);
?>
<div class="page-head">
    <div><h1>Create Notification</h1><p>Send a message to users' notification inbox.</p></div>
    <a class="btn" href="notifications.php">← Back to Notifications</a>
</div>

<?php if (isset($errors['form'])): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#fdecea;color:#c0392b;"><?php echo h($errors['form']); ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="POST" action="notification-form.php" novalidate
              onsubmit="return confirm('Send this notification now? It will appear in each recipient\'s inbox right away.');"
              style="display:grid;gap:18px;max-width:720px;">

            <div>
                <label style="display:block;font-weight:600;margin-bottom:6px;" for="ntfTitle">Title</label>
                <input class="input" id="ntfTitle" type="text" name="title" maxlength="200"
                       placeholder="e.g. Voting closes Friday" value="<?php echo h($values['title']); ?>" style="width:100%;">
                <?php echo ntf_error($errors, 'title'); ?>
            </div>

            <div>
                <label style="display:block;font-weight:600;margin-bottom:6px;" for="ntfMessage">Message</label>
                <textarea class="input" id="ntfMessage" name="message" rows="5" maxlength="1000"
                          placeholder="What should users know?" style="width:100%;resize:vertical;"><?php echo h($values['message']); ?></textarea>
                <div style="display:flex;justify-content:space-between;">
                    <?php echo ntf_error($errors, 'message'); ?>
                    <span class="muted" id="ntfCount" style="font-size:12px;margin-left:auto;">0 / 1000</span>
                </div>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:18px;">
                <div>
                    <label style="display:block;font-weight:600;margin-bottom:6px;" for="ntfType">Type</label>
                    <select class="select" id="ntfType" name="type" style="width:100%;">
                        <?php foreach ($typeOptions as $key => $label): ?>
                            <option value="<?php echo h($key); ?>" <?php echo $values['type'] === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php echo ntf_error($errors, 'type'); ?>
                </div>

                <div>
                    <label style="display:block;font-weight:600;margin-bottom:6px;" for="ntfAudience">Audience</label>
                    <select class="select" id="ntfAudience" name="audience" style="width:100%;">
                        <?php foreach ($audienceOptions as $key => $label): ?>
                            <option value="<?php echo h($key); ?>" <?php echo $values['audience'] === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php echo ntf_error($errors, 'audience'); ?>
                </div>
            </div>

            <div id="ntfRoleWrap" style="display:none;">
                <label style="display:block;font-weight:600;margin-bottom:6px;" for="ntfRole">Role</label>
                <select class="select" id="ntfRole" name="role" style="width:100%;max-width:360px;">
                    <?php foreach ($roleOptions as $key => $label): ?>
                        <option value="<?php echo h($key); ?>" <?php echo $values['role'] === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php echo ntf_error($errors, 'role'); ?>
            </div>

            <div id="ntfEventWrap" style="display:none;">
                <label style="display:block;font-weight:600;margin-bottom:6px;" for="ntfEvent">Event</label>
                <?php if (empty($events)): ?>
                    <div class="muted">No voting events yet. <a href="events.php">Create one first →</a></div>
                <?php else: ?>
                    <select class="select" id="ntfEvent" name="event_id" style="width:100%;max-width:360px;">
                        <option value="">Choose an event</option>
                        <?php foreach ($events as $ev): ?>
                            <option value="<?php echo (int) $ev['id']; ?>" <?php echo $values['event_id'] === (string) $ev['id'] ? 'selected' : ''; ?>><?php echo h($ev['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <?php echo ntf_error($errors, 'event_id'); ?>
            </div>

            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <button class="btn btn-primary" type="submit">Send notification</button>
                <a class="btn" href="notifications.php">Cancel</a>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var audience = document.getElementById('ntfAudience');
    var roleWrap = document.getElementById('ntfRoleWrap');
    var eventWrap = document.getElementById('ntfEventWrap');
    function syncAudience() {
        roleWrap.style.display = audience.value === 'role' ? '' : 'none';
        eventWrap.style.display = audience.value === 'event' ? '' : 'none';
    }
    audience.addEventListener('change', syncAudience);
    syncAudience();

    var msg = document.getElementById('ntfMessage');
    var count = document.getElementById('ntfCount');
    function updateCount() { count.textContent = msg.value.length + ' / 1000'; }
    msg.addEventListener('input', updateCount);
    updateCount();
})();
</script>
<?php admin_footer(); ?>