<?php
/**
 * CultureVote - My Profile (voter portal)
 * Lives in fornt-end/ (needs portal-layout.php in the same folder).
 *
 * What can be edited: full name, phone, country.
 * What can't, and why:
 *  - Email: it's the login and the thing that was verified; changing it needs
 *    its own re-verification flow, so it's shown read-only.
 *  - Profile photo: the users table has no column to store one, so the
 *    avatar is the first letter of the name.
 *
 * Saved text is stored as plain text (tags stripped) and escaped when shown.
 * Names saved by the older registration form were stored HTML-escaped
 * (an apostrophe became &#039;), so they're decoded for display here and
 * come out clean the next time the profile is saved.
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
$csrf = csrf_token();

$countries = [
    'Nigeria', 'Ghana', 'South Africa', 'Kenya', 'Cameroon', 'Senegal', "Côte d'Ivoire", 'Tanzania', 'Uganda',
    'Ethiopia', 'Egypt', 'Morocco', 'Rwanda', 'Zimbabwe', 'Zambia', 'United Kingdom', 'United States', 'Canada',
    'Ireland', 'Germany', 'France', 'Netherlands', 'Italy', 'Spain', 'United Arab Emirates', 'India', 'China',
    'Brazil', 'Jamaica', 'Other',
];

function plain_text($value) {
    return html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
}

function profile_json($payload, $status = 200) {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

// ============================================================================
// SAVE (POST, JSON)
// ============================================================================
if ($isApi) {
    ob_start();
    try {
        $sent = (string) ($_POST['csrf_token'] ?? '');
        if ($csrf === '' || !hash_equals($csrf, $sent)) {
            profile_json(['success' => false, 'errors' => ['Your session expired. Refresh the page and try again.']], 403);
        }

        $clean = function ($value) {
            return trim(preg_replace('/\s+/', ' ', strip_tags((string) $value)));
        };
        $fullName = $clean($_POST['full_name'] ?? '');
        $phone = $clean($_POST['phone'] ?? '');
        $country = $clean($_POST['country'] ?? '');

        $stmt = $pdo->prepare('SELECT country FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $currentCountry = (string) $stmt->fetchColumn();

        $errors = [];

        $nameLength = function_exists('mb_strlen') ? mb_strlen($fullName) : strlen($fullName);
        if ($nameLength < 3 || $nameLength > 150) {
            $errors[] = 'Your full name must be between 3 and 150 characters.';
        }

        if ($phone !== '') {
            $digits = preg_replace('/\D/', '', $phone);
            if (!preg_match('/^[0-9+\-\s()]{7,25}$/', $phone) || strlen($digits) < 10 || strlen($digits) > 15) {
                $errors[] = 'Enter a valid phone number (10 to 15 digits).';
            } else {
                $stmt = $pdo->prepare('SELECT id FROM users WHERE phone = ? AND id <> ? LIMIT 1');
                $stmt->execute([$phone, $userId]);
                if ($stmt->fetch()) {
                    $errors[] = 'That phone number is already used by another account.';
                }
            }
        }

        // Only a country from the list, or the one already saved (so an old value isn't forced to change).
        if ($country !== '' && !in_array($country, $countries, true) && $country !== $currentCountry) {
            $errors[] = 'Please choose your country from the list.';
        }

        if (!empty($errors)) {
            profile_json(['success' => false, 'errors' => $errors]);
        }

        $pdo->prepare('UPDATE users SET full_name = ?, phone = ?, country = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$fullName, $phone !== '' ? $phone : null, $country !== '' ? $country : null, $userId]);
        $_SESSION['user_name'] = $fullName;

        try {
            $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
                ->execute(['Profile Updated', 'Voter updated their profile', $user['email']]);
        } catch (Throwable $e) {
            error_log('PROFILE AUDIT ERROR: ' . $e->getMessage());
        }

        $initial = function_exists('mb_substr') ? mb_strtoupper(mb_substr($fullName, 0, 1)) : strtoupper(substr($fullName, 0, 1));
        profile_json(['success' => true, 'message' => 'Your profile was updated.', 'full_name' => $fullName, 'initial' => $initial]);

    } catch (Throwable $e) {
        error_log('PROFILE SAVE ERROR: ' . $e->getMessage());
        $payload = ['success' => false, 'errors' => ['Something went wrong. Please try again.']];
        if (defined('APP_ENV') && APP_ENV === 'development') $payload['debug'] = $e->getMessage();
        profile_json($payload, 500);
    }
}

// ============================================================================
// PAGE
// ============================================================================
$profile = ['full_name' => $user['full_name'], 'email' => $user['email'], 'phone' => '', 'country' => '', 'email_verified_at' => null, 'created_at' => null];
try {
    $stmt = $pdo->prepare('SELECT full_name, email, phone, country, email_verified_at, created_at FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $profile = $stmt->fetch(PDO::FETCH_ASSOC) ?: $profile;
} catch (PDOException $e) {
    error_log('PROFILE LOAD ERROR: ' . $e->getMessage());
}

$voteCount = 0;
$eventsJoined = 0;
$lastVote = null;
$favoriteCount = null;
try {
    $stmt = $pdo->prepare('SELECT COUNT(*), COUNT(DISTINCT event_id), MAX(created_at) FROM votes WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_NUM);
    $voteCount = (int) ($row[0] ?? 0);
    $eventsJoined = (int) ($row[1] ?? 0);
    $lastVote = $row[2] ?? null;
} catch (PDOException $e) {
    error_log('PROFILE VOTES ERROR: ' . $e->getMessage());
}
try {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM favorites WHERE user_id = ?');
    $stmt->execute([$userId]);
    $favoriteCount = (int) $stmt->fetchColumn();
} catch (PDOException $e) {
    error_log('PROFILE FAVORITES ERROR: ' . $e->getMessage());
}

$displayName = plain_text($profile['full_name']);
$avatarLetter = function_exists('mb_substr') ? mb_strtoupper(mb_substr($displayName, 0, 1)) : strtoupper(substr($displayName, 0, 1));
$isVerified = !empty($profile['email_verified_at']);
$memberSince = !empty($profile['created_at']) ? date('M Y', strtotime($profile['created_at'])) : '—';
$currentCountry = (string) ($profile['country'] ?? '');
$countryChoices = $countries;
if ($currentCountry !== '' && !in_array($currentCountry, $countryChoices, true)) {
    array_unshift($countryChoices, $currentCountry); // keep an old value selectable
}

portal_header('My Profile', 'profile', $user);
?>
<div class="head">
    <div><h1>My Profile</h1><p>Manage your personal CultureVote information.</p></div>
    <button class="btn primary" id="saveBtn" type="button">Save Changes</button>
</div>

<div id="profileMsg" style="display:none;margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;"></div>

<div class="grid four">
    <div class="card stat"><span class="label">Votes Cast</span><div class="value"><?php echo $voteCount; ?></div><span class="icon">✓</span></div>
    <div class="card stat"><span class="label">Events Joined</span><div class="value"><?php echo $eventsJoined; ?></div><span class="icon">🗳️</span></div>
    <div class="card stat"><span class="label">Favorites</span><div class="value"><?php echo $favoriteCount === null ? '—' : $favoriteCount; ?></div><span class="icon">♥</span></div>
    <div class="card stat"><span class="label">Member Since</span><div class="value" style="font-size:20px;"><?php echo h($memberSince); ?></div><span class="icon">📅</span></div>
</div>
<br>

<div class="card" style="padding:0;overflow:hidden">
    <div class="profilecover"></div>
    <div class="profilemain">
        <div class="bigavatar" id="bigAvatar"><?php echo h($avatarLetter); ?></div>
        <h2 id="profileName" style="margin:8px 0 3px"><?php echo h($displayName); ?></h2>
        <p class="small muted">
            <?php echo h($profile['email']); ?> ·
            <?php echo $isVerified ? 'Verified account' : 'Email not verified'; ?>
        </p>

        <form id="profileForm" novalidate>
            <div class="grid two">
                <div class="field">
                    <label for="full_name">Full Name</label>
                    <input type="text" id="full_name" name="full_name" value="<?php echo h($displayName); ?>" maxlength="150" autocomplete="name">
                </div>
                <div class="field">
                    <label for="email">Email Address</label>
                    <input type="email" id="email" value="<?php echo h($profile['email']); ?>" disabled title="Your email is your login and can't be changed here. Contact support if you need to change it.">
                </div>
                <div class="field">
                    <label for="phone">Phone Number</label>
                    <input type="tel" id="phone" name="phone" value="<?php echo h($profile['phone']); ?>" maxlength="25" placeholder="e.g. 08012345678" autocomplete="tel">
                </div>
                <div class="field">
                    <label for="country">Country</label>
                    <select id="country" name="country">
                        <option value="">Select your country</option>
                        <?php foreach ($countryChoices as $c): ?>
                            <option value="<?php echo h($c); ?>" <?php echo $currentCountry === $c ? 'selected' : ''; ?>><?php echo h($c); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </form>
    </div>
</div>
<br>

<div class="grid two">
    <div class="card">
        <div class="section">Account</div>
        <div class="row"><div><b>Status</b><div class="small muted">Your account is in good standing</div></div><span class="badge green">Active</span></div>
        <div class="row"><div><b>Email</b><div class="small muted"><?php echo $isVerified ? 'Verified on ' . h(date('M j, Y', strtotime($profile['email_verified_at']))) : 'Not verified yet'; ?></div></div><span class="badge <?php echo $isVerified ? 'green' : 'gold'; ?>"><?php echo $isVerified ? 'Verified' : 'Pending'; ?></span></div>
        <div class="row"><div><b>Last vote</b><div class="small muted"><?php echo $lastVote ? h(date('M j, Y', strtotime($lastVote))) : 'You haven\'t voted yet'; ?></div></div><a class="btn light" href="history.php">History</a></div>
    </div>

    <div class="card">
        <div class="section">Security</div>
        <p class="small muted">Use a strong password you don't use anywhere else. You can change it at any time.</p>
        <br>
        <a class="btn dark" href="security.php">🔐 Change password</a>
    </div>
</div>

<script>
(function () {
    var CSRF = <?php echo json_encode($csrf); ?>;
    var btn = document.getElementById('saveBtn');
    var form = document.getElementById('profileForm');
    var msg = document.getElementById('profileMsg');

    function showMsg(text, ok) {
        msg.style.display = 'block';
        msg.style.background = ok ? '#efe' : '#fee';
        msg.style.color = ok ? '#2b7a2b' : '#c00';
        msg.textContent = text;
        msg.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    async function save() {
        btn.disabled = true;
        btn.textContent = 'Saving...';
        try {
            var body = new URLSearchParams({
                csrf_token: CSRF,
                full_name: document.getElementById('full_name').value,
                phone: document.getElementById('phone').value,
                country: document.getElementById('country').value
            });
            var response = await fetch('profile.php', { method: 'POST', credentials: 'same-origin', body: body });
            var raw = await response.text();
            var data;
            try {
                data = JSON.parse(raw);
            } catch (parseError) {
                console.error('Profile response was not JSON (HTTP ' + response.status + '):', raw);
                throw new Error('The server sent an unexpected reply (HTTP ' + response.status + '). Check the PHP error log.');
            }

            if (data.success) {
                showMsg(data.message, true);
                document.getElementById('full_name').value = data.full_name;
                document.getElementById('profileName').textContent = data.full_name;
                document.getElementById('bigAvatar').textContent = data.initial;
                var topAvatar = document.querySelector('.top .avatar');
                if (topAvatar) topAvatar.textContent = data.initial;
                var topName = document.querySelector('.top .user b');
                if (topName) topName.textContent = data.full_name.split(' ')[0];
            } else {
                showMsg(((data.errors && data.errors.join(' ')) || 'Could not save your changes.') + (data.debug ? ' [' + data.debug + ']' : ''), false);
            }
        } catch (err) {
            console.error(err);
            showMsg(err.message || 'Server error. Please try again.', false);
        }
        btn.disabled = false;
        btn.textContent = 'Save Changes';
    }

    btn.addEventListener('click', save);
    form.addEventListener('submit', function (e) { e.preventDefault(); save(); });
})();
</script>
<?php portal_footer(); ?>