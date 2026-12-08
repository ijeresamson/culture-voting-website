<?php
/**
 * CultureVote Admin - About Page (content editor)
 * Save as admin/about-page.php. Needs admin/admin-layout.php beside it.
 *
 * Stores its text in the `settings` table under:
 *   about_title, about_content
 * Only these two keys are written. Other settings are left alone.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

const ABOUT_DEFAULTS = [
    'about_title'   => 'About CultureVote',
    'about_content' => 'CultureVote is a digital platform designed to celebrate culture, talent and community participation through transparent voting experiences.',
];
const ABOUT_MAX = ['about_title' => 150, 'about_content' => 5000];
const ABOUT_LABELS = ['about_title' => 'Page title', 'about_content' => 'Content'];

/** Returns [values keyed by setting_key, latest updated_at or null]. */
function about_load(PDO $pdo, array $keys): array
{
    $place = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $pdo->prepare("SELECT setting_key, setting_value, updated_at FROM settings WHERE setting_key IN ($place)");
    $stmt->execute($keys);
    $values = [];
    $updated = null;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $values[$r['setting_key']] = (string) $r['setting_value'];
        if ($updated === null || $r['updated_at'] > $updated) $updated = $r['updated_at'];
    }
    return [$values, $updated];
}

function about_save(PDO $pdo, array $pairs): void
{
    $stmt = $pdo->prepare('
        INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ');
    foreach ($pairs as $key => $value) {
        $stmt->execute([$key, $value]);
    }
}

function about_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
}

$errors = [];
$updatedAt = null;
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ============================================================================
// SAVE (POST)
// ============================================================================
if ($isPost) {
    $values = [
        'about_title'   => trim((string) ($_POST['about_title'] ?? '')),
        'about_content' => trim((string) ($_POST['about_content'] ?? '')),
    ];

    foreach ($values as $key => $value) {
        if ($value === '') {
            $errors[$key] = ABOUT_LABELS[$key] . ' is required.';
        } elseif (about_len($value) > ABOUT_MAX[$key]) {
            $errors[$key] = ABOUT_LABELS[$key] . ' must be ' . ABOUT_MAX[$key] . ' characters or fewer.';
        }
    }

    if (!$errors) {
        try {
            about_save($pdo, $values);
            admin_log($pdo, $admin['email'], 'About Page Updated', 'About page title and content changed');
            $_SESSION['flash'] = ['type' => 'success', 'text' => 'About page changes saved.'];
            header('Location: about-page.php');
            exit;
        } catch (PDOException $e) {
            error_log('ADMIN ABOUT SAVE ERROR: ' . $e->getMessage());
            $errors['form'] = 'Could not save your changes. Nothing was changed. Please try again.';
        }
    }
} else {
    $values = ABOUT_DEFAULTS;
    try {
        [$stored, $updatedAt] = about_load($pdo, array_keys(ABOUT_DEFAULTS));
        $values = array_merge(ABOUT_DEFAULTS, $stored);
    } catch (PDOException $e) {
        error_log('ADMIN ABOUT LOAD ERROR: ' . $e->getMessage());
    }
}

admin_header('About Page', 'about-page', $admin);
?>
<div class="page-head">
    <div><h1>About Page</h1><p>Manage public website content.</p></div>
    <?php if (!empty($updatedAt)): ?>
        <div class="muted" style="font-size:12px;">Last saved <?php echo h(date('M j, Y H:i', strtotime($updatedAt))); ?></div>
    <?php endif; ?>
</div>

<?php if ($flash): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#efe;color:#2b7a2b;"><?php echo h($flash['text']); ?></div>
<?php endif; ?>
<?php if (isset($errors['form'])): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#fdecea;color:#c0392b;"><?php echo h($errors['form']); ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="POST" action="about-page.php" novalidate>
            <div class="form-grid">
                <div class="field">
                    <label for="about_title">Page Title</label>
                    <input class="input" id="about_title" type="text" name="about_title" maxlength="150"
                           value="<?php echo h($values['about_title']); ?>" style="width:100%;">
                    <div style="display:flex;justify-content:space-between;">
                        <?php if (isset($errors['about_title'])): ?><span style="color:#c0392b;font-size:12px;"><?php echo h($errors['about_title']); ?></span><?php else: ?><span></span><?php endif; ?>
                        <span class="muted" id="about_title_count" style="font-size:12px;">0 / 150</span>
                    </div>
                </div>

                <div class="field">
                    <label for="about_content">Content</label>
                    <textarea class="textarea" id="about_content" name="about_content" rows="10" maxlength="5000"
                              data-count="about_content_count"><?php echo h($values['about_content']); ?></textarea>
                    <div style="display:flex;justify-content:space-between;">
                        <?php if (isset($errors['about_content'])): ?><span style="color:#c0392b;font-size:12px;"><?php echo h($errors['about_content']); ?></span><?php else: ?><span></span><?php endif; ?>
                        <span class="muted" id="about_content_count" style="font-size:12px;">0 / 5000</span>
                    </div>
                </div>
            </div>

            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    document.querySelectorAll('input[maxlength], textarea[data-count]').forEach(function (el) {
        var out = el.dataset.count ? document.getElementById(el.dataset.count)
                                   : document.getElementById(el.id + '_count');
        if (!out) return;
        var max = el.getAttribute('maxlength');
        function update() { out.textContent = el.value.length + ' / ' + max; }
        el.addEventListener('input', update);
        update();
    });
})();
</script>
<?php admin_footer(); ?>