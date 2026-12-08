<?php
/**
 * CultureVote - Vote Now (voter portal)
 * Lives in front-end/. Needs portal-layout.php, vote-lib.php and vote-api.php beside it.
 *
 * One page, three levels, chosen by the URL:
 *   vote-now.php                          -> active events
 *   vote-now.php?event=3                  -> that event's categories
 *   vote-now.php?event=3&category=slug    -> that category's candidates (vote here)
 *
 * Every vote, switch, removal and favourite is sent to vote-api.php with an
 * explicit intent (vote, unvote, favorite), so a page that's been open for a
 * while can never do the opposite of what its button says.
 *
 * Voting is open while the event's Status is 'active' (set by the admin).
 * The event dates are shown but not enforced.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/config/db-config.php';
require_once __DIR__ . '/portal-layout.php';
require_once __DIR__ . '/vote-lib.php';

$user = portal_current_user($pdo);
$userId = (int) $user['id'];
$csrf = csrf_token();

$eventId = (int) ($_GET['event'] ?? 0);
$categorySlug = trim((string) ($_GET['category'] ?? ''));

/**
 * Categories in an event that have at least one active candidate, with this
 * voter's current vote in each (if any).
 */
function fetch_event_categories(PDO $pdo, int $eventId, int $userId): array
{
    $stmt = $pdo->prepare('
        SELECT cat.id, cat.name, cat.slug, cat.description,
               (SELECT COUNT(*) FROM candidates c
                 WHERE c.category_id = cat.id AND c.event_id = ? AND c.status = 1) AS candidate_count,
               v.candidate_id AS voted_candidate_id,
               vc.full_name AS voted_candidate_name
        FROM categories cat
        LEFT JOIN votes v ON v.user_id = ? AND v.event_id = ? AND v.category_id = cat.id
        LEFT JOIN candidates vc ON vc.id = v.candidate_id
        WHERE cat.status = 1
          AND EXISTS (SELECT 1 FROM candidates c2 WHERE c2.category_id = cat.id AND c2.event_id = ? AND c2.status = 1)
        ORDER BY cat.name ASC
    ');
    $stmt->execute([$eventId, $userId, $eventId, $eventId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$view = 'events';
$event = null;
$activeEvents = [];
$categories = [];
$category = null;
$candidates = [];
$userVote = null;
$prevCategory = null;
$nextCategory = null;
$favoritedIds = [];

try {
    if ($eventId > 0) {
        $stmt = $pdo->prepare("SELECT id, name, description, status, end_date FROM voting_events WHERE id = ? AND status <> 'draft'");
        $stmt->execute([$eventId]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$event) {
            $view = 'notfound';
        } elseif ($event['status'] !== 'active') {
            $view = 'closed';
        } else {
            $categories = fetch_event_categories($pdo, $eventId, $userId);

            if ($categorySlug === '') {
                $view = 'categories';
            } else {
                $idx = null;
                foreach ($categories as $i => $c) {
                    if ($c['slug'] === $categorySlug) {
                        $idx = $i;
                        break;
                    }
                }

                if ($idx === null) {
                    $view = 'notfound';
                } else {
                    $view = 'candidates';
                    $category = $categories[$idx];
                    $prevCategory = $categories[$idx - 1] ?? null;
                    $nextCategory = $categories[$idx + 1] ?? null;
                    $userVote = !empty($category['voted_candidate_id']) ? (int) $category['voted_candidate_id'] : null;

                    // Alphabetical on purpose: ordering by votes would nudge people
                    // toward whoever is already ahead.
                    $stmt = $pdo->prepare('
                        SELECT id, full_name, slug, tribe, state, profile_image, votes_count
                        FROM candidates
                        WHERE event_id = ? AND category_id = ? AND status = 1
                        ORDER BY full_name ASC
                    ');
                    $stmt->execute([$eventId, $category['id']]);
                    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    if (!empty($candidates)) {
                        $ids = array_map('intval', array_column($candidates, 'id'));
                        $placeholders = implode(',', array_fill(0, count($ids), '?'));
                        $stmt = $pdo->prepare("SELECT candidate_id FROM favorites WHERE user_id = ? AND candidate_id IN ($placeholders)");
                        $stmt->execute(array_merge([$userId], $ids));
                        $favoritedIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
                    }
                }
            }
        }
    } else {
        $stmt = $pdo->prepare("
            SELECT e.id, e.name, e.description, e.end_date, e.image,
                   (SELECT COUNT(DISTINCT c.category_id) FROM candidates c WHERE c.event_id = e.id AND c.status = 1) AS category_count,
                   (SELECT COUNT(*) FROM votes v WHERE v.event_id = e.id AND v.user_id = ?) AS my_votes
            FROM voting_events e
            WHERE e.status = 'active'
            ORDER BY e.end_date ASC
        ");
        $stmt->execute([$userId]);
        $activeEvents = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    error_log('VOTE-NOW ERROR: ' . $e->getMessage());
    $view = 'error';
}

$votedCount = 0;
foreach ($categories as $c) {
    if (!empty($c['voted_candidate_id'])) {
        $votedCount++;
    }
}
$totalCategories = count($categories);
$progressPct = $totalCategories > 0 ? (int) round(($votedCount / $totalCategories) * 100) : 0;

portal_header('Vote Now', 'vote-now', $user);

// ============================================================================
// LEVEL 1 - active events
// ============================================================================
if ($view === 'events'): ?>
<div class="head">
    <div><h1>Vote Now</h1><p>Choose an active event and cast your vote.</p></div>
</div>

<div class="notice">You can vote once in each category. While an event is open you can switch or remove your vote at any time.</div>
<br>

<div class="grid three">
    <?php if (empty($activeEvents)): ?>
        <p class="muted">There are no active voting events right now. Check back soon.</p>
    <?php else: ?>
        <?php foreach ($activeEvents as $ev): ?>
            <div class="card event">
                <div class="cover" <?php if (!empty($ev['image'])): ?>style="background-image:url('<?php echo h(media_url($ev['image'])); ?>');background-size:cover;background-position:center;"<?php endif; ?>></div>
                <div class="eventbody">
                    <span class="badge green">Voting Open</span>
                    <h3><?php echo h($ev['name']); ?></h3>
                    <p><?php echo h($ev['description'] ?: 'No description yet.'); ?></p>
                    <div class="meta">
                        <span><?php echo (int) $ev['category_count']; ?> categories</span>
                        <span>Ends <?php echo h(date('M j', strtotime($ev['end_date']))); ?></span>
                    </div>
                    <?php if ((int) $ev['my_votes'] > 0): ?>
                        <p class="small muted">You've voted in <?php echo (int) $ev['my_votes']; ?> of <?php echo (int) $ev['category_count']; ?> categories.</p>
                    <?php endif; ?>
                    <a class="btn primary" href="vote-now.php?event=<?php echo (int) $ev['id']; ?>"><?php echo (int) $ev['my_votes'] > 0 ? 'Continue Voting' : 'Start Voting'; ?></a>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php
// ============================================================================
// LEVEL 2 - categories in an event
// ============================================================================
elseif ($view === 'categories'): ?>
<div class="head">
    <div><h1><?php echo h($event['name']); ?></h1><p>Pick a category to see its candidates and vote.</p></div>
    <a class="btn light" href="vote-now.php">← All events</a>
</div>

<div class="card">
    <div class="section">Your progress</div>
    <p class="small muted" style="margin-bottom:8px;">
        You've voted in <b><?php echo $votedCount; ?></b> of <b><?php echo $totalCategories; ?></b> categories ·
        voting ends <?php echo h(date('F j, Y', strtotime($event['end_date']))); ?>.
    </p>
    <div class="progress"><i style="width:<?php echo min(100, $progressPct); ?>%"></i></div>
</div>
<br>

<div class="grid three">
    <?php if (empty($categories)): ?>
        <p class="muted">This event doesn't have any categories with candidates yet.</p>
    <?php else: ?>
        <?php foreach ($categories as $cat): ?>
            <?php $voted = !empty($cat['voted_candidate_id']); ?>
            <div class="card">
                <?php if ($voted): ?>
                    <span class="badge green">✓ Voted</span>
                <?php else: ?>
                    <span class="badge gold">Not voted yet</span>
                <?php endif; ?>
                <h3><?php echo h($cat['name']); ?></h3>
                <p class="small muted"><?php echo (int) $cat['candidate_count']; ?> candidate<?php echo (int) $cat['candidate_count'] === 1 ? '' : 's'; ?></p>
                <?php if ($voted): ?>
                    <p class="small">Your vote: <b><?php echo h($cat['voted_candidate_name']); ?></b></p>
                <?php endif; ?>
                <a class="btn <?php echo $voted ? 'light' : 'primary'; ?>" href="vote-now.php?event=<?php echo (int) $event['id']; ?>&category=<?php echo urlencode($cat['slug']); ?>"><?php echo $voted ? 'Change vote' : 'Vote now'; ?></a>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php
// ============================================================================
// LEVEL 3 - candidates in a category (where the voting happens)
// ============================================================================
elseif ($view === 'candidates'): ?>
<div class="head">
    <div>
        <h1><?php echo h($category['name']); ?></h1>
        <p><?php echo h($event['name']); ?><?php echo !empty($category['description']) ? ' — ' . h($category['description']) : ''; ?></p>
    </div>
    <a class="btn light" href="vote-now.php?event=<?php echo (int) $event['id']; ?>">← All categories</a>
</div>

<div class="notice" id="voteStatus" role="status">&nbsp;</div>
<div id="voteMsg" role="status" style="display:none;margin:12px 0;padding:10px 14px;border-radius:8px;font-weight:600;"></div>

<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:14px 0;">
    <input type="search" id="candSearch" placeholder="Search candidates..."
           style="flex:1;min-width:220px;padding:10px;border-radius:6px;border:1px solid #ddd;font-family:inherit;">
    <span class="small muted"><?php echo count($candidates); ?> candidate<?php echo count($candidates) === 1 ? '' : 's'; ?></span>
</div>

<div class="grid three" id="candList">
    <?php foreach ($candidates as $c): ?>
        <?php
            $sub = implode(' • ', array_filter([$c['tribe'], $c['state']]));
            $first = explode(' ', trim($c['full_name']))[0];
            $isFav = in_array((int) $c['id'], $favoritedIds, true);
        ?>
        <div class="card candidate" data-candidate-id="<?php echo (int) $c['id']; ?>"
             data-name="<?php echo h($c['full_name']); ?>" data-first-name="<?php echo h($first); ?>"
             data-search="<?php echo h(strtolower($c['full_name'] . ' ' . $sub)); ?>">
            <?php if (!empty($c['profile_image'])): ?>
                <div class="photo" style="background-image:url('<?php echo h(media_url($c['profile_image'])); ?>');background-size:cover;background-position:center;"></div>
            <?php else: ?>
                <div class="photo"><?php echo h(initials($c['full_name'])); ?></div>
            <?php endif; ?>
            <div class="candidatebody">
                <h3><?php echo h($c['full_name']); ?></h3>
                <p><?php echo h($sub !== '' ? $sub : $category['name']); ?></p>
                <p class="small muted"><span class="count"><?php echo number_format((int) $c['votes_count']); ?></span> votes</p>
                <a class="btn light" href="candidate.php?id=<?php echo (int) $c['id']; ?>">Profile</a>
                <button class="btn primary vote-btn" type="button">Vote for <?php echo h($first); ?></button>
                <button class="btn light fav-btn" type="button" data-id="<?php echo (int) $c['id']; ?>" aria-pressed="<?php echo $isFav ? 'true' : 'false'; ?>">
                    <?php echo $isFav ? '♥ Saved' : '♡ Save'; ?>
                </button>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<p id="noMatch" class="muted" style="display:none;margin-top:14px;">No candidates match your search.</p>

<div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-top:22px;">
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn light" href="vote-now.php?event=<?php echo (int) $event['id']; ?>">All categories</a>
        <?php if ($prevCategory): ?>
            <a class="btn light" href="vote-now.php?event=<?php echo (int) $event['id']; ?>&category=<?php echo urlencode($prevCategory['slug']); ?>">← <?php echo h($prevCategory['name']); ?></a>
        <?php endif; ?>
    </div>
    <?php if ($nextCategory): ?>
        <a class="btn primary" href="vote-now.php?event=<?php echo (int) $event['id']; ?>&category=<?php echo urlencode($nextCategory['slug']); ?>">Next: <?php echo h($nextCategory['name']); ?> →</a>
    <?php endif; ?>
</div>

<script>
(function () {
    var CSRF = <?php echo json_encode($csrf); ?>;
    var LOGIN_URL = 'login.php?redirect=' + encodeURIComponent('vote-now.php' + window.location.search);
    var state = { votedId: <?php echo $userVote !== null ? (int) $userVote : 'null'; ?> };

    var cards = Array.prototype.slice.call(document.querySelectorAll('.card.candidate'));
    var msg = document.getElementById('voteMsg');
    var statusEl = document.getElementById('voteStatus');
    var search = document.getElementById('candSearch');
    var noMatch = document.getElementById('noMatch');

    function showMsg(ok, text) {
        msg.style.display = '';
        msg.style.background = ok ? '#efe' : '#fee';
        msg.style.color = ok ? '#2b7a2b' : '#c00';
        msg.textContent = text;
    }

    function cardById(id) {
        for (var i = 0; i < cards.length; i++) {
            if (parseInt(cards[i].dataset.candidateId, 10) === id) return cards[i];
        }
        return null;
    }

    function setCount(card, n) {
        if (card) card.querySelector('.count').textContent = Number(n).toLocaleString();
    }

    function setBusy(busy) {
        document.querySelectorAll('.vote-btn, .fav-btn').forEach(function (b) { b.disabled = busy; });
    }

    function render() {
        var votedName = '';
        cards.forEach(function (card) {
            var id = parseInt(card.dataset.candidateId, 10);
            var btn = card.querySelector('.vote-btn');
            var first = card.dataset.firstName;
            if (state.votedId === id) {
                btn.className = 'btn dark vote-btn';
                btn.textContent = '✓ Voted — remove';
                votedName = card.dataset.name;
            } else if (state.votedId) {
                btn.className = 'btn primary vote-btn';
                btn.textContent = 'Switch vote to ' + first;
            } else {
                btn.className = 'btn primary vote-btn';
                btn.textContent = 'Vote for ' + first;
            }
        });
        statusEl.textContent = state.votedId
            ? 'Your vote in this category: ' + votedName
            : "You haven't voted in this category yet.";
    }

    function send(params) {
        params.csrf_token = CSRF;
        return fetch('vote-api.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams(params)
        }).then(function (r) {
            return r.text().then(function (text) {
                try { return JSON.parse(text); }
                catch (e) { throw new Error('The server sent an unexpected reply (HTTP ' + r.status + '). Please refresh the page and try again.'); }
            });
        });
    }

    render();

    // Voting
    cards.forEach(function (card) {
        card.querySelector('.vote-btn').addEventListener('click', function () {
            var id = parseInt(card.dataset.candidateId, 10);
            var name = card.dataset.name;
            var removing = state.votedId === id;
            var switching = !removing && state.votedId !== null;
            var previousCard = switching ? cardById(state.votedId) : null;
            var previousName = previousCard ? previousCard.dataset.name : '';

            if (removing && !confirm('Remove your vote for ' + name + '? You can vote again while the event is open.')) return;
            if (switching && !confirm('Switch your vote from ' + previousName + ' to ' + name + '?')) return;

            setBusy(true);
            send({ intent: removing ? 'unvote' : 'vote', candidate_id: id }).then(function (d) {
                if (d.login_required) { window.location.href = LOGIN_URL; return; }
                if (!d.success) {
                    showMsg(false, (d.errors && d.errors[0]) || 'Your vote could not be recorded.');
                    return;
                }

                setCount(card, d.votes_count);
                if (d.action === 'switched' && d.previous_candidate_id) {
                    setCount(cardById(parseInt(d.previous_candidate_id, 10)), d.previous_votes_count);
                }

                if (d.action === 'unvoted') state.votedId = null;
                else if (d.action !== 'unchanged') state.votedId = id;
                render();

                var text = d.action === 'unvoted' ? 'Your vote was removed.'
                         : d.action === 'switched' ? 'Vote switched to ' + name + '.'
                         : d.action === 'voted' ? 'Vote recorded for ' + name + '.'
                         : 'Nothing changed.';
                showMsg(true, text);
            }).catch(function (err) {
                showMsg(false, err.message || 'Server error. Please try again.');
            }).finally(function () { setBusy(false); });
        });
    });

    // Favourites
    document.querySelectorAll('.fav-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            setBusy(true);
            send({ intent: 'favorite', candidate_id: parseInt(btn.dataset.id, 10) }).then(function (d) {
                if (d.login_required) { window.location.href = LOGIN_URL; return; }
                if (!d.success) { showMsg(false, (d.errors && d.errors[0]) || 'Could not update favourites.'); return; }
                btn.setAttribute('aria-pressed', d.favorited ? 'true' : 'false');
                btn.textContent = d.favorited ? '♥ Saved' : '♡ Save';
            }).catch(function (err) {
                showMsg(false, err.message || 'Server error. Please try again.');
            }).finally(function () { setBusy(false); });
        });
    });

    // Search within the category
    if (search) {
        search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            var shown = 0;
            cards.forEach(function (card) {
                var match = q === '' || card.dataset.search.indexOf(q) !== -1;
                card.style.display = match ? '' : 'none';
                if (match) shown++;
            });
            noMatch.style.display = shown === 0 ? '' : 'none';
        });
    }
})();
</script>

<?php
// ============================================================================
// Event not open / not found / error
// ============================================================================
elseif ($view === 'closed'): ?>
<div class="head">
    <div><h1><?php echo h($event['name']); ?></h1><p>Voting isn't open for this event.</p></div>
    <a class="btn light" href="vote-now.php">← Active events</a>
</div>
<div class="notice">
    <?php
        if ($event['status'] === 'upcoming') {
            echo 'This event has not opened for voting yet. Check back when it starts.';
        } elseif ($event['status'] === 'closed') {
            echo 'Voting for this event has closed. You can still see how it finished on the Results page.';
        } else {
            echo 'Voting is not available for this event right now.';
        }
    ?>
</div>
<br>
<a class="btn primary" href="results.php?event=<?php echo (int) $event['id']; ?>">View results</a>
<a class="btn light" href="vote-now.php">Active events</a>

<?php else: ?>
<div class="head">
    <div>
        <h1>Not found</h1>
        <p><?php echo $view === 'error' ? 'Something went wrong loading this page. Please try again.' : "We couldn't find that event or category."; ?></p>
    </div>
    <a class="btn light" href="vote-now.php">← Back to Vote Now</a>
</div>
<?php endif; ?>

<?php portal_footer(); ?>