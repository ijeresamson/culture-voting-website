<?php
/**
 * CultureVote - Voting History (voter portal)
 * Lives in fornt-end/ (needs portal-layout.php in the same folder).
 *
 * Shows the votes you currently have standing. A vote you remove is
 * deleted, so it disappears from this list - the Remove button is only
 * offered while the event is still open for voting.
 *
 * Removing goes through ../candidate.php with intent=unvote, which only
 * ever REMOVES - it can't cast a new vote if this page is out of date.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';
require_once __DIR__ . '/portal-layout.php';

$user = portal_current_user($pdo);
$userId = (int) $user['id'];
$csrf = csrf_token();

$search = trim($_GET['q'] ?? '');
$eventFilter = $_GET['event_id'] ?? '';

// Events this user has actually voted in (for the filter dropdown)
$votedEvents = [];
try {
    $stmt = $pdo->prepare('
        SELECT DISTINCT e.id, e.name
        FROM votes v
        JOIN voting_events e ON e.id = v.event_id
        WHERE v.user_id = ?
        ORDER BY e.name ASC
    ');
    $stmt->execute([$userId]);
    $votedEvents = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('HISTORY EVENTS ERROR: ' . $e->getMessage());
}

$history = [];
try {
    $sql = '
        SELECT v.vote_reference, v.candidate_id, v.created_at,
               e.name AS event_name, e.status AS event_status,
               cat.name AS category_name, c.full_name AS candidate_name
        FROM votes v
        JOIN voting_events e ON e.id = v.event_id
        JOIN categories cat ON cat.id = v.category_id
        JOIN candidates c ON c.id = v.candidate_id
        WHERE v.user_id = ?
    ';
    $params = [$userId];

    if ($eventFilter !== '') {
        $sql .= ' AND v.event_id = ?';
        $params[] = $eventFilter;
    }
    if ($search !== '') {
        $sql .= ' AND (v.vote_reference LIKE ? OR c.full_name LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    $sql .= ' ORDER BY v.created_at DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $history = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('HISTORY QUERY ERROR: ' . $e->getMessage());
}

portal_header('Voting History', 'history', $user);
?>
<div class="head">
    <div><h1>Voting History</h1><p>Track your votes and references. While an event is open you can remove a vote.</p></div>
</div>

<div id="historyMsg" style="display:none;margin-bottom:14px;font-weight:700;"></div>

<div class="card">
    <form method="GET" class="filters">
        <div class="field">
            <input type="text" name="q" placeholder="Search vote reference or candidate..." value="<?php echo h($search); ?>">
        </div>
        <div class="field">
            <select name="event_id" onchange="this.form.submit()">
                <option value="">All events</option>
                <?php foreach ($votedEvents as $ev): ?>
                    <option value="<?php echo (int) $ev['id']; ?>" <?php echo ((string) $eventFilter === (string) $ev['id']) ? 'selected' : ''; ?>><?php echo h($ev['name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </form>

    <div class="tablewrap">
        <table class="table">
            <thead>
                <tr><th>Reference</th><th>Event</th><th>Category</th><th>Candidate</th><th>Date</th><th>Status</th><th></th></tr>
            </thead>
            <tbody id="historyBody">
                <?php if (empty($history)): ?>
                    <tr class="empty-row"><td colspan="7" class="muted">No votes found. <a href="vote-now.php">Start voting →</a></td></tr>
                <?php else: ?>
                    <?php foreach ($history as $row): ?>
                        <tr>
                            <td><b><?php echo h($row['vote_reference']); ?></b></td>
                            <td><?php echo h($row['event_name']); ?></td>
                            <td><?php echo h($row['category_name']); ?></td>
                            <td><?php echo h($row['candidate_name']); ?></td>
                            <td><?php echo date('M j, Y', strtotime($row['created_at'])); ?></td>
                            <td><span class="badge green"><?php echo $row['event_status'] === 'active' ? 'Counted' : 'Final'; ?></span></td>
                            <td>
                                <?php if ($row['event_status'] === 'active'): ?>
                                    <button class="btn light unvote-btn" type="button" data-candidate-id="<?php echo (int) $row['candidate_id']; ?>">Remove vote</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
    var CSRF = <?php echo json_encode($csrf); ?>;
    var body = document.getElementById('historyBody');
    var msg = document.getElementById('historyMsg');

    function showMsg(text, ok) {
        msg.style.display = 'block';
        msg.style.color = ok ? '#2b7a2b' : '#c00';
        msg.textContent = text;
    }

    body.addEventListener('click', async function (e) {
        var btn = e.target.closest('.unvote-btn');
        if (!btn) return;
        if (!confirm('Remove this vote? You can vote again while the event is still open.')) return;

        btn.disabled = true;
        try {
            var params = new URLSearchParams({ candidate_id: btn.dataset.candidateId, intent: 'unvote', csrf_token: CSRF });
            var response = await fetch('../vote-api.php', { method: 'POST', body: params });
            var raw = await response.text();
            var data;
            try {
                data = JSON.parse(raw);
            } catch (parseError) {
                console.error('Vote response was not JSON (HTTP ' + response.status + '):', raw);
                throw new Error('The server sent an unexpected reply (HTTP ' + response.status + '). Open vote-api.php?ping=1 in your browser to see what is wrong.');
            }

            if (data.success && data.action === 'unvoted') {
                btn.closest('tr').remove();
                showMsg('Your vote was removed.', true);
                if (!body.querySelector('tr')) {
                    body.innerHTML = '<tr class="empty-row"><td colspan="7" class="muted">No votes found. <a href="vote-now.php">Start voting →</a></td></tr>';
                }
            } else {
                showMsg(((data.errors && data.errors[0]) || 'Could not remove that vote.') + (data.debug ? ' [' + data.debug + ']' : ''), false);
                btn.disabled = false;
            }
        } catch (err) {
            console.error(err);
            showMsg(err.message || 'Server error. Please try again.', false);
            btn.disabled = false;
        }
    });
})();
</script>
<?php portal_footer(); ?>