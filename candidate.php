<?php
/**
 * CultureVote - Candidate profile (voter portal)
 * Lives in front-end/. Needs portal-layout.php, vote-lib.php and vote-api.php beside it.
 *
 * candidate.php?id=N shows the profile. The vote and favourite buttons send
 * their request to vote-api.php, which applies the same rules as Vote Now:
 * one vote per category per event, switching or removing it while the event
 * is active, and counts kept in sync.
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

$candidateId = (int) ($_GET['id'] ?? 0);
$cand = cv_load_candidate($pdo, $candidateId);

$images = [];
$myVote = null;
$isFavorite = false;
$rank = 1;
$inCategory = 0;
$others = [];

if ($cand) {
    try {
        $stmt = $pdo->prepare('SELECT image FROM candidate_images WHERE candidate_id = ? ORDER BY is_primary DESC, id ASC');
        $stmt->execute([$candidateId]);
        $images = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($cand['profile_image'])) {
            array_unshift($images, $cand['profile_image']);
        }
        $images = array_values(array_unique(array_filter($images)));

        $myVote = cv_user_vote($pdo, $userId, (int) $cand['event_id'], (int) $cand['category_id']);

        $stmt = $pdo->prepare('SELECT 1 FROM favorites WHERE user_id = ? AND candidate_id = ?');
        $stmt->execute([$userId, $candidateId]);
        $isFavorite = (bool) $stmt->fetchColumn();

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM candidates WHERE category_id = ? AND event_id = ? AND status = 1 AND votes_count > ?');
        $stmt->execute([$cand['category_id'], $cand['event_id'], $cand['votes_count']]);
        $rank = (int) $stmt->fetchColumn() + 1;

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM candidates WHERE category_id = ? AND event_id = ? AND status = 1');
        $stmt->execute([$cand['category_id'], $cand['event_id']]);
        $inCategory = (int) $stmt->fetchColumn();

        $stmt = $pdo->prepare('
            SELECT id, full_name, profile_image, votes_count FROM candidates
            WHERE category_id = ? AND event_id = ? AND status = 1 AND id <> ?
            ORDER BY votes_count DESC, full_name ASC LIMIT 6
        ');
        $stmt->execute([$cand['category_id'], $cand['event_id'], $candidateId]);
        $others = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('CANDIDATE PAGE ERROR: ' . $e->getMessage());
    }
}

portal_header($cand ? $cand['full_name'] : 'Candidate', 'vote-now', $user);

if (!$cand): ?>
    <div class="head"><div><h1>Candidate not found</h1><p>This candidate may have been removed or is not available.</p></div></div>
    <div class="card">
        <p class="small muted">Browse the other candidates to find someone to vote for.</p>
        <a class="btn primary" href="vote-now.php">Back to Vote Now</a>
    </div>
<?php
    portal_footer();
    exit;
endif;

$details = array_filter([$cand['title'], $cand['tribe'], $cand['state'], $cand['country']]);
$eventOpen = $cand['event_status'] === 'active';
$votedThis = $myVote && (int) $myVote['candidate_id'] === (int) $cand['id'];
$votedOther = $myVote && !$votedThis;
?>
<div class="head">
    <div>
        <h1><?php echo h($cand['full_name']); ?></h1>
        <p><?php echo h($cand['category_name']); ?> · <?php echo h($cand['event_name']); ?></p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button class="btn light" id="favBtn" type="button" aria-pressed="<?php echo $isFavorite ? 'true' : 'false'; ?>">
            <?php echo $isFavorite ? '♥ Saved' : '♡ Save to favorites'; ?>
        </button>
        <a class="btn light" href="vote-now.php?event=<?php echo (int) $cand['event_id']; ?>&category=<?php echo urlencode($cand['category_slug']); ?>">← Back to category</a>
    </div>
</div>

<div id="pageMsg" role="status" class="small" style="display:none;margin-bottom:14px;padding:12px 16px;border-radius:8px;"></div>

<div class="grid two">
    <div class="card">
        <div style="border-radius:10px;overflow:hidden;background:#f2f2f2;aspect-ratio:4/3;display:flex;align-items:center;justify-content:center;">
            <?php if (!empty($images)): ?>
                <img id="mainPhoto" src="<?php echo h(media_url($images[0])); ?>" alt="Photo of <?php echo h($cand['full_name']); ?>" style="width:100%;height:100%;object-fit:cover;">
            <?php else: ?>
                <span style="font-size:72px;font-weight:700;color:#667eea;"><?php echo h(initials($cand['full_name'])); ?></span>
            <?php endif; ?>
        </div>
        <?php if (count($images) > 1): ?>
            <div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap;">
                <?php foreach ($images as $i => $img): ?>
                    <button type="button" class="thumb" data-src="<?php echo h(media_url($img)); ?>"
                            style="width:64px;height:64px;padding:0;border:2px solid <?php echo $i === 0 ? '#667eea' : 'transparent'; ?>;border-radius:8px;overflow:hidden;cursor:pointer;background:none;">
                        <img src="<?php echo h(media_url($img)); ?>" alt="" style="width:100%;height:100%;object-fit:cover;">
                    </button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div>
        <div class="card">
            <?php if (!empty($details)): ?>
                <p class="small muted" style="margin:0 0 10px;"><?php echo h(implode(' • ', $details)); ?></p>
            <?php endif; ?>

            <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:16px;text-align:center;">
                <div class="card" style="margin:0;padding:12px;">
                    <div class="small muted">Votes</div>
                    <div style="font-size:22px;font-weight:700;"><?php echo number_format((int) $cand['votes_count']); ?></div>
                </div>
                <div class="card" style="margin:0;padding:12px;">
                    <div class="small muted">Rank</div>
                    <div style="font-size:22px;font-weight:700;">#<?php echo (int) $rank; ?></div>
                    <div class="small muted">of <?php echo (int) $inCategory; ?></div>
                </div>
                <div class="card" style="margin:0;padding:12px;">
                    <div class="small muted">Voting</div>
                    <div><span class="badge <?php echo $eventOpen ? 'green' : ''; ?>"><?php echo $eventOpen ? 'Open' : 'Closed'; ?></span></div>
                </div>
            </div>

            <div class="section">Your vote</div>
            <div id="voteArea">
                <?php if (!$eventOpen): ?>
                    <p class="small muted" style="margin:0;">
                        <?php if ($votedThis): ?>
                            Voting has closed. You voted for this candidate.
                        <?php elseif ($votedOther): ?>
                            Voting has closed. Your vote was for <?php echo h($myVote['full_name']); ?>.
                        <?php else: ?>
                            Voting is closed for this event.
                        <?php endif; ?>
                    </p>
                <?php elseif ($votedThis): ?>
                    <p class="small" style="margin:0 0 4px;">✓ You voted for <b><?php echo h($cand['full_name']); ?></b>.</p>
                    <p class="small muted" style="margin:0 0 10px;">Reference: <?php echo h($myVote['vote_reference']); ?></p>
                    <button class="btn light vote-action" type="button" data-intent="unvote"
                            data-confirm="Remove your vote for <?php echo h($cand['full_name']); ?>? You can vote again while the event is open."
                            style="width:100%;">Remove my vote</button>
                <?php elseif ($votedOther): ?>
                    <p class="small" style="margin:0 0 10px;">You have voted for <b><?php echo h($myVote['full_name']); ?></b> in this category.</p>
                    <button class="btn primary vote-action" type="button" data-intent="vote"
                            data-confirm="Switch your vote from <?php echo h($myVote['full_name']); ?> to <?php echo h($cand['full_name']); ?>?"
                            style="width:100%;">Switch my vote to <?php echo h($cand['full_name']); ?></button>
                <?php else: ?>
                    <p class="small muted" style="margin:0 0 10px;">You can vote once in each category, and you can change or remove your vote while voting is open.</p>
                    <button class="btn primary vote-action" type="button" data-intent="vote" style="width:100%;">Vote for <?php echo h($cand['full_name']); ?></button>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="section">About</div>
            <?php if (( $cand['biography']) !== ''): ?>
                <p style="white-space:pre-wrap;margin:0;"><?php echo h($cand['biography']); ?></p>
            <?php else: ?>
                <p class="small muted" style="margin:0;">No biography has been added yet.</p>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (!empty($others)): ?>
    <div class="card" style="margin-top:18px;">
        <div class="section">Others in <?php echo h($cand['category_name']); ?></div>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px;">
            <?php foreach ($others as $o): ?>
                <a class="row" href="candidate.php?id=<?php echo (int) $o['id']; ?>" style="display:flex;align-items:center;gap:10px;text-decoration:none;color:inherit;">
                    <div style="width:44px;height:44px;border-radius:50%;overflow:hidden;background:#667eea;color:#fff;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                        <?php if (!empty($o['profile_image'])): ?>
                            <img src="<?php echo h(media_url($o['profile_image'])); ?>" alt="" style="width:100%;height:100%;object-fit:cover;">
                        <?php else: ?>
                            <b><?php echo h(initials($o['full_name'])); ?></b>
                        <?php endif; ?>
                    </div>
                    <div style="min-width:0;">
                        <b><?php echo h($o['full_name']); ?></b>
                        <div class="small muted"><?php echo number_format((int) $o['votes_count']); ?> votes</div>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<script>
(function () {
    var CSRF = <?php echo json_encode($csrf); ?>;
    var CANDIDATE_ID = <?php echo (int) $cand['id']; ?>;
    var CANDIDATE_NAME = <?php echo json_encode($cand['full_name']); ?>;
    var msg = document.getElementById('pageMsg');

    function showMsg(ok, text) {
        msg.style.display = '';
        msg.style.background = ok ? '#efe' : '#fee';
        msg.style.color = ok ? '#2b7a2b' : '#c00';
        msg.textContent = text;
    }

    function setBusy(busy) {
        document.querySelectorAll('.vote-action, #favBtn').forEach(function (b) { b.disabled = busy; });
    }

    function send(intent) {
        return fetch('vote-api.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams({ intent: intent, candidate_id: CANDIDATE_ID, csrf_token: CSRF })
        }).then(function (r) {
            return r.text().then(function (text) {
                try { return JSON.parse(text); }
                catch (e) { throw new Error('The server sent an unexpected reply (HTTP ' + r.status + '). Please refresh the page and try again.'); }
            });
        });
    }

    // Photo thumbnails
    document.querySelectorAll('.thumb').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var main = document.getElementById('mainPhoto');
            if (main) main.src = btn.dataset.src;
            document.querySelectorAll('.thumb').forEach(function (t) { t.style.borderColor = 'transparent'; });
            btn.style.borderColor = '#667eea';
        });
    });

    // Vote, switch or remove
    document.querySelectorAll('.vote-action').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (btn.dataset.confirm && !confirm(btn.dataset.confirm)) return;
            setBusy(true);
            send(btn.dataset.intent).then(function (d) {
                if (d.login_required) {
                    window.location.href = 'login.php?redirect=' + encodeURIComponent(window.location.pathname + window.location.search);
                    return;
                }
                if (!d.success) {
                    showMsg(false, (d.errors && d.errors[0]) || 'Your vote could not be recorded.');
                    setBusy(false);
                    return;
                }
                var text = d.action === 'unvoted' ? 'Your vote was removed.'
                         : d.action === 'switched' ? 'Your vote was switched to ' + CANDIDATE_NAME + '.'
                         : d.action === 'voted' ? 'Your vote for ' + CANDIDATE_NAME + ' was recorded.'
                         : 'Nothing changed.';
                showMsg(true, text);
                setTimeout(function () { window.location.reload(); }, 900);
            }).catch(function (err) {
                showMsg(false, err.message || 'Server error. Please try again.');
                setBusy(false);
            });
        });
    });

    // Favourite
    var favBtn = document.getElementById('favBtn');
    favBtn.addEventListener('click', function () {
        setBusy(true);
        send('favorite').then(function (d) {
            if (!d.success) {
                showMsg(false, (d.errors && d.errors[0]) || 'Could not update favourites.');
                return;
            }
            favBtn.setAttribute('aria-pressed', d.favorited ? 'true' : 'false');
            favBtn.textContent = d.favorited ? '♥ Saved' : '♡ Save to favorites';
        }).catch(function (err) {
            showMsg(false, err.message || 'Server error. Please try again.');
        }).finally(function () { setBusy(false); });
    });
})();
</script>
<?php portal_footer(); ?>