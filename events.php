<?php
/**
 * CultureVote - Voting Events (voter portal)
 * Lives in fornt-end/ (needs portal-layout.php in the same folder).
 *
 * Fixes vs. the previous version:
 *  - The query never selected `image`, so the cover photo could never show.
 *  - Draft events (unpublished admin work) were listed to voters. Hidden now.
 *  - Image paths now get the "../" they need from inside this folder.
 *  - Each card sends you somewhere useful: active -> vote, closed -> results.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';
require_once __DIR__ . '/portal-layout.php';

$user = portal_current_user($pdo);
$userId = (int) $user['id'];

$search = trim($_GET['q'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
if (!in_array($statusFilter, ['active', 'upcoming', 'closed'], true)) $statusFilter = '';

$events = [];
try {
    $sql = "
        SELECT e.id, e.name, e.description, e.image, e.start_date, e.end_date, e.status,
               (SELECT COUNT(DISTINCT c.category_id) FROM candidates c WHERE c.event_id = e.id AND c.status = 1) AS category_count,
               (SELECT COUNT(*) FROM votes v WHERE v.event_id = e.id AND v.user_id = ?) AS my_votes
        FROM voting_events e
        WHERE e.status <> 'draft'
    ";
    $params = [$userId];
    if ($statusFilter !== '') {
        $sql .= ' AND e.status = ?';
        $params[] = $statusFilter;
    }
    if ($search !== '') {
        $sql .= ' AND e.name LIKE ?';
        $params[] = '%' . $search . '%';
    }
    $sql .= ' ORDER BY FIELD(e.status, "active", "upcoming", "closed"), e.end_date ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $events = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('EVENTS QUERY ERROR: ' . $e->getMessage());
}

function event_badge($status) {
    switch ($status) {
        case 'active':   return '<span class="badge green">Voting Open</span>';
        case 'upcoming': return '<span class="badge gold">Upcoming</span>';
        default:         return '<span class="badge">Closed</span>';
    }
}

portal_header('Voting Events', 'events', $user);
?>
<div class="head">
    <div><h1>Voting Events</h1><p>Explore current and upcoming CultureVote competitions.</p></div>
</div>

<form method="GET" class="filters">
    <div class="field">
        <input type="text" name="q" placeholder="Search events..." value="<?php echo h($search); ?>">
    </div>
    <div class="field">
        <select name="status" onchange="this.form.submit()">
            <option value="">All statuses</option>
            <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>Active</option>
            <option value="upcoming" <?php echo $statusFilter === 'upcoming' ? 'selected' : ''; ?>>Upcoming</option>
            <option value="closed" <?php echo $statusFilter === 'closed' ? 'selected' : ''; ?>>Closed</option>
        </select>
    </div>
</form>

<div class="grid three">
    <?php if (empty($events)): ?>
        <p class="muted">No events match your search.</p>
    <?php else: ?>
        <?php foreach ($events as $event): ?>
            <div class="card event">
                <div class="cover" <?php if (!empty($event['image'])): ?>style="background-image:url('<?php echo h(media_url($event['image'])); ?>'); background-size:cover; background-position:center;"<?php endif; ?>></div>
                <div class="eventbody">
                    <?php echo event_badge($event['status']); ?>
                    <h3><?php echo h($event['name']); ?></h3>
                    <p><?php echo h($event['description'] ?: 'No description yet.'); ?></p>
                    <div class="meta">
                        <span><?php echo (int) $event['category_count']; ?> categories</span>
                        <span>
                            <?php if ($event['status'] === 'upcoming'): ?>
                                Starts <?php echo date('M d', strtotime($event['start_date'])); ?>
                            <?php else: ?>
                                <?php echo $event['status'] === 'closed' ? 'Ended' : 'Ends'; ?> <?php echo date('M d', strtotime($event['end_date'])); ?>
                            <?php endif; ?>
                        </span>
                    </div>
                    <?php if ((int) $event['my_votes'] > 0): ?>
                        <p class="small muted">You voted in <?php echo (int) $event['my_votes']; ?> of <?php echo (int) $event['category_count']; ?> categories.</p>
                    <?php endif; ?>

                    <?php if ($event['status'] === 'active'): ?>
                        <a class="btn primary" href="vote-now.php?event=<?php echo (int) $event['id']; ?>"><?php echo (int) $event['my_votes'] > 0 ? 'Continue Voting' : 'Vote Now'; ?></a>
                    <?php elseif ($event['status'] === 'upcoming'): ?>
                        <a class="btn dark" href="categories.php?event_id=<?php echo (int) $event['id']; ?>">View Categories</a>
                    <?php else: ?>
                        <a class="btn dark" href="results.php?event=<?php echo (int) $event['id']; ?>">View Results</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php portal_footer(); ?>