<?php
/**
 * CultureVote - Help & FAQ (voter portal)
 * Lives in front-end/ (needs portal-layout.php in the same folder).
 *
 * - FAQ items come from the `faqs` table (managed in the admin FAQ page).
 *   Only visible items are shown, in display order, grouped by category.
 * - "Contact Support" saves to `contact_messages`. Name and email come from
 *   the logged-in account, never from the form.
 *
 * Messages are stored as plain text. Output is escaped with h() where shown,
 * so the admin Messages page (which also escapes) displays them correctly.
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

const SUPPORT_TOPICS = ['Voting', 'Account', 'Technical', 'Other'];
const SUPPORT_MIN_CHARS = 10;
const SUPPORT_MAX_CHARS = 2000;
const SUPPORT_MAX_PER_HOUR = 3;

function support_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
}

function support_cut(string $s, int $max): string
{
    return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
}

/** Plain text for storage: no tags, no control characters, trimmed. */
function support_text(string $s): string
{
    $s = strip_tags($s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
    return trim((string) $s);
}

// ============================================================================
// API (POST): submit a support message
// ============================================================================
if ($isApi) {
    ob_start();
    $response = ['success' => false, 'errors' => ['Invalid request']];
    try {
        $stmt = $pdo->prepare('SELECT full_name, email FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);

        $topic = trim((string) ($_POST['topic'] ?? ''));
        $subject = support_cut(support_text((string) ($_POST['subject'] ?? '')), 150);
        $message = support_text((string) ($_POST['message'] ?? ''));

        $errors = [];
        if (!$account) {
            $errors[] = 'Could not identify your account. Please log in again.';
        }
        if (!in_array($topic, SUPPORT_TOPICS, true)) {
            $errors[] = 'Choose a topic.';
        }
        if (support_len($message) < SUPPORT_MIN_CHARS) {
            $errors[] = 'Please describe your issue in at least ' . SUPPORT_MIN_CHARS . ' characters.';
        } elseif (support_len($message) > SUPPORT_MAX_CHARS) {
            $errors[] = 'Please keep your message under ' . SUPPORT_MAX_CHARS . ' characters.';
        }

        // Basic spam protection: limit how often one account can send.
        if (!$errors) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM contact_messages WHERE email = ? AND created_at >= NOW() - INTERVAL 1 HOUR');
            $stmt->execute([$account['email']]);
            if ((int) $stmt->fetchColumn() >= SUPPORT_MAX_PER_HOUR) {
                $errors[] = 'You have sent several messages recently. Please wait a while before sending another.';
            }
        }

        if (!$errors) {
            $fullSubject = support_cut('[' . $topic . '] ' . ($subject !== '' ? $subject : 'Support request'), 200);
            $pdo->prepare("
                INSERT INTO contact_messages (name, email, subject, message, status, created_at)
                VALUES (?, ?, ?, ?, 'unread', NOW())
            ")->execute([
                support_cut($account['full_name'], 150),
                support_cut($account['email'], 150),
                $fullSubject,
                $message,
            ]);
            $response = ['success' => true, 'message' => 'Your message has been sent. Our team will reply to your email address.'];
        } else {
            $response = ['success' => false, 'errors' => $errors];
        }
    } catch (Throwable $e) {
        error_log('SUPPORT SUBMIT ERROR: ' . $e->getMessage());
        $response = ['success' => false, 'errors' => ['Something went wrong. Please try again.']];
    }

    $stray = ob_get_clean();
    if ($stray !== '' && $stray !== false) {
        error_log('STRAY OUTPUT during support submit: ' . $stray);
    }
    header('Content-Type: application/json');
    echo json_encode($response);
    exit;
}

// ============================================================================
// PAGE (GET)
// ============================================================================
$account = ['full_name' => '', 'email' => ''];
try {
    $stmt = $pdo->prepare('SELECT full_name, email FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC) ?: $account;
} catch (PDOException $e) {
    error_log('HELP ACCOUNT ERROR: ' . $e->getMessage());
}

// Visible FAQs, grouped by category in display order
$faqGroups = [];
try {
    $rows = $pdo->query("
        SELECT question, answer, category FROM faqs
        WHERE status = 'active'
        ORDER BY sort_order ASC, id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $faqGroups[$r['category']][] = $r;
    }
} catch (PDOException $e) {
    error_log('HELP FAQ ERROR: ' . $e->getMessage());
}

// The signed-in voter's recent requests (matched by account email)
$recent = [];
try {
    $stmt = $pdo->prepare('
        SELECT subject, status, created_at FROM contact_messages
        WHERE email = ? ORDER BY created_at DESC LIMIT 5
    ');
    $stmt->execute([$account['email']]);
    $recent = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('HELP RECENT ERROR: ' . $e->getMessage());
}

$statusText = ['unread' => 'Received', 'read' => 'In review', 'replied' => 'Answered'];

portal_header('Help & FAQ', 'help', $user);
?>
<div class="head">
    <div><h1>Help & FAQ</h1><p>Find answers about voting and your account.</p></div>
</div>

<div class="grid two">
    <div class="card">
        <div class="section">Frequently Asked Questions</div>

        <input type="search" id="faqSearch" placeholder="Search questions..."
               style="width:100%;padding:10px;border-radius:6px;border:1px solid #ddd;font-family:inherit;margin-bottom:12px;">

        <div id="faqList">
            <?php if (empty($faqGroups)): ?>
                <p class="small muted">No FAQs have been published yet. Use the form to contact support.</p>
            <?php else: ?>
                <?php foreach ($faqGroups as $category => $items): ?>
                    <div class="faq-group" style="margin-bottom:14px;">
                        <div class="small muted" style="text-transform:uppercase;letter-spacing:.04em;margin:8px 0 4px;"><?php echo h($category); ?></div>
                        <?php foreach ($items as $f): ?>
                            <details class="row faq-item" style="display:block;">
                                <summary style="cursor:pointer;"><b><?php echo h($f['question']); ?></b></summary>
                                <p class="small muted" style="white-space:pre-wrap;margin:8px 0 0;"><?php echo h($f['answer']); ?></p>
                            </details>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                <p class="small muted" id="faqNoMatch" style="display:none;">No questions match your search. Try other words, or contact support below.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="section">Need more help?</div>
        <p class="small muted">Contact CultureVote support. Include your vote reference where it applies.</p>

        <div id="supportMsg" style="display:none;margin:12px 0;padding:10px 14px;border-radius:6px;font-size:13px;"></div>

        <button class="btn primary" id="openSupportBtn" type="button">Contact Support</button>

        <form id="supportForm" style="display:none;margin-top:16px;" novalidate>
            <p class="small muted" style="margin:0 0 12px;">
                Sending as <b><?php echo h($account['full_name']); ?></b> (<?php echo h($account['email']); ?>)
            </p>

            <div class="field">
                <label for="topic">Topic</label>
                <select id="topic" name="topic" style="width:100%;padding:10px;border-radius:6px;border:1px solid #ddd;font-family:inherit;">
                    <?php foreach (SUPPORT_TOPICS as $t): ?>
                        <option value="<?php echo h($t); ?>"><?php echo h($t); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="subject">Subject <span class="muted">(optional)</span></label>
                <input type="text" id="subject" name="subject" maxlength="150" placeholder="What's this about?" style="width:100%;">
            </div>

            <div class="field">
                <label for="message">Message</label>
                <textarea id="message" name="message" rows="5" maxlength="<?php echo SUPPORT_MAX_CHARS; ?>"
                          placeholder="Describe your issue..." style="width:100%;padding:10px;border-radius:6px;border:1px solid #ddd;font-family:inherit;"></textarea>
                <div class="small muted" id="messageCount" style="text-align:right;">0 / <?php echo SUPPORT_MAX_CHARS; ?></div>
            </div>

            <button type="submit" class="btn primary" id="sendSupportBtn">Send Message</button>
        </form>

        <?php if (!empty($recent)): ?>
            <div class="section" style="margin-top:20px;">Your recent requests</div>
            <?php foreach ($recent as $r): ?>
                <div class="row">
                    <div style="min-width:0;">
                        <b><?php echo h($r['subject'] ?: 'Support request'); ?></b>
                        <div class="small muted"><?php echo h(date('M j, Y', strtotime($r['created_at']))); ?></div>
                    </div>
                    <span class="badge <?php echo $r['status'] === 'replied' ? 'green' : ''; ?>"><?php echo h($statusText[$r['status']] ?? $r['status']); ?></span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var openBtn = document.getElementById('openSupportBtn');
    var form = document.getElementById('supportForm');
    var msgBox = document.getElementById('supportMsg');
    var sendBtn = document.getElementById('sendSupportBtn');
    var message = document.getElementById('message');
    var counter = document.getElementById('messageCount');
    var max = <?php echo SUPPORT_MAX_CHARS; ?>;

    function showMessage(ok, text) {
        msgBox.style.display = 'block';
        msgBox.style.background = ok ? '#efe' : '#fee';
        msgBox.style.color = ok ? '#2b7a2b' : '#c00';
        msgBox.textContent = text;
    }

    openBtn.addEventListener('click', function () {
        form.style.display = form.style.display === 'none' ? 'block' : 'none';
    });

    message.addEventListener('input', function () {
        counter.textContent = message.value.length + ' / ' + max;
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var body = new URLSearchParams({
            topic: document.getElementById('topic').value,
            subject: document.getElementById('subject').value.trim(),
            message: message.value.trim()
        });

        sendBtn.disabled = true;
        sendBtn.textContent = 'Sending...';

        fetch('help.php', { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.text(); })
            .then(function (text) {
                var data;
                try { data = JSON.parse(text); } catch (err) { throw new Error('bad'); }
                if (data.success) {
                    showMessage(true, data.message);
                    form.reset();
                    counter.textContent = '0 / ' + max;
                    form.style.display = 'none';
                } else {
                    showMessage(false, (data.errors && data.errors[0]) || 'Failed to send message.');
                }
            })
            .catch(function () {
                showMessage(false, 'Server error. Please try again.');
            })
            .finally(function () {
                sendBtn.disabled = false;
                sendBtn.textContent = 'Send Message';
            });
    });

    var search = document.getElementById('faqSearch');
    var noMatch = document.getElementById('faqNoMatch');
    if (search) {
        search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            var anyVisible = false;
            document.querySelectorAll('.faq-group').forEach(function (group) {
                var groupVisible = false;
                group.querySelectorAll('.faq-item').forEach(function (item) {
                    var show = q === '' || item.textContent.toLowerCase().indexOf(q) !== -1;
                    item.style.display = show ? '' : 'none';
                    if (show) groupVisible = true;
                });
                group.style.display = groupVisible ? '' : 'none';
                if (groupVisible) anyVisible = true;
            });
            if (noMatch) noMatch.style.display = anyVisible ? 'none' : '';
        });
    }
})();
</script>
<?php portal_footer(); ?>