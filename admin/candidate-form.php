<?php
/**
 * CultureVote Admin - Create/Edit Candidate
 * Lives in admin/ (saved here as admin-candidate-form.php).
 *
 * Fixes vs. the original mockup:
 *  - "Category" and "Voting Event" fields both listed event names as their
 *    options (copy-paste duplication). Category now lists real categories
 *    (filtered client-side to the chosen event), Voting Event lists real
 *    events.
 *  - "State / Country" was a single input, but candidates has two separate
 *    columns (state, country). Split into two real fields.
 *  - Added Tribe - a real column used throughout the public site
 *    ("Category • Tribe"), but had no field to set it anywhere.
 *  - Added Status (Active/Inactive) - the list page shows it, but the
 *    original form had no way to ever set it.
 *  - Profile Image now actually uploads and saves a usable path.
 */

$isApiRequest = ($_SERVER['REQUEST_METHOD'] === 'POST');

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', $isApiRequest ? 0 : 1);

require_once __DIR__ . '/../config/db-config.php';

if (empty($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

function h($str) { return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8'); }
function sanitize($data) { return htmlspecialchars(strip_tags(trim($data)), ENT_QUOTES, 'UTF-8'); }
function initials($name) {
    $parts = preg_split('/\s+/', trim($name));
    return strtoupper(($parts[0][0] ?? '') . ($parts[1][0] ?? ''));
}
function slugify($text) {
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-');
}

$stmt = $pdo->prepare('SELECT id, full_name, email, role, status FROM users WHERE id = ?');
$stmt->execute([$_SESSION['user_id']]);
$currentAdmin = $stmt->fetch();

if (!$currentAdmin || $currentAdmin['status'] !== 'active') {
    session_unset();
    session_destroy();
    header('Location: ../login.php');
    exit;
}
if ($currentAdmin['role'] !== 'admin') {
    header('Location: ../front-end/dashboard.php');
    exit;
}

$adminInitials = initials($currentAdmin['full_name']);
$candidateId = (int) ($_GET['id'] ?? 0);
$isEdit = $candidateId > 0;

// ============================================================================
// HANDLE SAVE
// ============================================================================

if ($isApiRequest) {
    ob_start();
    try {
        $fullName = sanitize($_POST['full_name'] ?? '');
        $eventId = (int) ($_POST['event_id'] ?? 0);
        $categoryId = (int) ($_POST['category_id'] ?? 0);
        $title = sanitize($_POST['title'] ?? '');
        $tribe = sanitize($_POST['tribe'] ?? '');
        $state = sanitize($_POST['state'] ?? '');
        $country = sanitize($_POST['country'] ?? '');
        $biography = sanitize($_POST['biography'] ?? '');
        $status = isset($_POST['status']) && $_POST['status'] === '1' ? 1 : 0;
        $editId = (int) ($_POST['id'] ?? 0);

        $errors = [];
        if (empty($fullName) || strlen($fullName) < 2) $errors[] = 'Full name is required';
        if ($eventId <= 0) $errors[] = 'Please select a voting event';
        if ($categoryId <= 0) $errors[] = 'Please select a category';

        if ($eventId > 0 && $categoryId > 0) {
            $stmt = $pdo->prepare('SELECT id FROM categories WHERE id = ? AND (event_id = ? OR event_id IS NULL)');
            $stmt->execute([$categoryId, $eventId]);
            if (!$stmt->fetch()) $errors[] = 'That category is not assigned to the selected event.';
        }

        $slug = slugify($fullName) . '-' . substr(md5($fullName . microtime()), 0, 5);
        if ($editId > 0) {
            // Keep the existing slug on edit unless the name changed enough to need a new one check.
            $stmt = $pdo->prepare('SELECT slug FROM candidates WHERE id = ?');
            $stmt->execute([$editId]);
            $existingSlug = $stmt->fetchColumn();
            if ($existingSlug) $slug = $existingSlug;
        }

        // Handle profile image upload (optional)
        $imagePath = null;
        if (empty($errors) && !empty($_FILES['profile_image']['name'])) {
            $file = $_FILES['profile_image'];
            $allowedTypes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

            if ($file['error'] !== UPLOAD_ERR_OK) {
                $errors[] = 'Image upload failed. Please try again.';
            } elseif ($file['size'] > 2 * 1024 * 1024) {
                $errors[] = 'Image must be smaller than 2MB.';
            } else {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_file($finfo, $file['tmp_name']);
                finfo_close($finfo);

                if (!isset($allowedTypes[$mime])) {
                    $errors[] = 'Image must be a JPG, PNG, or WEBP file.';
                } else {
                    $uploadDir = __DIR__ . '/../uploads/candidates/';
                    if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

                    $filename = uniqid('candidate_') . '.' . $allowedTypes[$mime];
                    if (move_uploaded_file($file['tmp_name'], $uploadDir . $filename)) {
                        $imagePath = 'uploads/candidates/' . $filename;
                    } else {
                        $errors[] = 'Could not save the uploaded image.';
                    }
                }
            }
        }

        if (!empty($errors)) {
            $response = ['success' => false, 'errors' => $errors];
        } else {
            if ($editId > 0) {
                if ($imagePath) {
                    $pdo->prepare('
                        UPDATE candidates SET event_id=?, category_id=?, full_name=?, slug=?, title=?, tribe=?, state=?, country=?, biography=?, profile_image=?, status=?, updated_at=NOW()
                        WHERE id = ?
                    ')->execute([$eventId, $categoryId, $fullName, $slug, $title, $tribe, $state, $country, $biography, $imagePath, $status, $editId]);
                } else {
                    $pdo->prepare('
                        UPDATE candidates SET event_id=?, category_id=?, full_name=?, slug=?, title=?, tribe=?, state=?, country=?, biography=?, status=?, updated_at=NOW()
                        WHERE id = ?
                    ')->execute([$eventId, $categoryId, $fullName, $slug, $title, $tribe, $state, $country, $biography, $status, $editId]);
                }

                $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
                    ->execute(['Candidate Updated', "Candidate updated: $fullName (ID $editId)", $currentAdmin['email']]);

                $response = ['success' => true, 'message' => 'Candidate updated successfully.', 'id' => $editId];
            } else {
                $stmt = $pdo->prepare('
                    INSERT INTO candidates (event_id, category_id, full_name, slug, title, tribe, state, country, biography, profile_image, votes_count, status, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, NOW(), NOW())
                ');
                $stmt->execute([$eventId, $categoryId, $fullName, $slug, $title, $tribe, $state, $country, $biography, $imagePath, $status]);
                $newId = $pdo->lastInsertId();

                $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
                    ->execute(['Candidate Created', "New candidate created: $fullName (ID $newId)", $currentAdmin['email']]);

                $response = ['success' => true, 'message' => 'Candidate created successfully.', 'id' => $newId];
            }
        }

        $buffered = ob_get_clean();
        if ($buffered !== '' && $buffered !== false) {
            error_log('STRAY OUTPUT during candidate save: ' . $buffered);
        }
        header('Content-Type: application/json');
        echo json_encode($response);
    } catch (Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        error_log('CANDIDATE SAVE ERROR: ' . $e->getMessage());
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'errors' => ['Something went wrong. Please try again.']]);
    }
    exit;
}

// ============================================================================
// LOAD FOR DISPLAY
// ============================================================================

$candidate = [
    'id' => 0, 'event_id' => null, 'category_id' => null, 'full_name' => '', 'title' => '',
    'tribe' => '', 'state' => '', 'country' => '', 'biography' => '', 'profile_image' => null, 'status' => 1
];

if ($isEdit) {
    $stmt = $pdo->prepare('SELECT * FROM candidates WHERE id = ?');
    $stmt->execute([$candidateId]);
    $found = $stmt->fetch();
    if (!$found) {
        header('Location: candidates.php');
        exit;
    }
    $candidate = $found;
}

$events = [];
$categories = [];
try {
    $events = $pdo->query('SELECT id, name FROM voting_events ORDER BY FIELD(status, "active", "upcoming", "draft", "closed"), name ASC')->fetchAll();
    $categories = $pdo->query('SELECT id, name, event_id FROM categories WHERE status = 1 ORDER BY name ASC')->fetchAll();
} catch (PDOException $e) {
    error_log('CANDIDATE FORM LOOKUPS ERROR: ' . $e->getMessage());
}

?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo $isEdit ? 'Edit Candidate' : 'Create Candidate'; ?> — CultureVote Admin</title>
<link rel="stylesheet" href="assets/css/admin.css">
</head>
<body>
<div class="app">
<aside class="sidebar">
    <div class="brand"><div class="logo">CV</div><strong>CULTURE<span>VOTE</span></strong></div>
    <nav class="nav">
        <div class="nav-title">Main</div>
        <a href="dashboard.php">⌂ Dashboard</a>
        <div class="nav-title">Voting Management</div>
        <a href="events.php">◉ Voting Events</a>
        <a href="categories.php">▦ Categories</a>
        <a class="active" href="candidates.php">★ Candidates</a>
        <a href="votes.php">✓ Votes</a>
        <a href="results.php">▥ Results</a>
        <div class="nav-title">User Management</div>
        <a href="users.php">♙ Users / Voters</a>
        <a href="admins.php">♚ Admins</a>
        <a href="roles.php">⚿ Roles & Permissions</a>
        <a href="login-activity.php">◷ Login Activity</a>
        <div class="nav-title">Communication</div>
        <a href="notifications.php">♢ Notifications</a>
        <a href="messages.php">✉ Contact Messages</a>
        <a href="announcements.php">! Announcements</a>
        <div class="nav-title">Content Management</div>
        <a href="media.php">▣ Media Library</a>
        <a href="homepage.php">⌂ Homepage</a>
        <a href="about-page.php">i About Page</a>
        <a href="faq.php">? FAQ</a>
        <a href="site-content.php">≡ Site Content</a>
        <div class="nav-title">Reports</div>
        <a href="reports.php">▤ Reports</a>
        <div class="nav-title">System</div>
        <a href="settings.php">⚙ Settings</a>
        <a href="security.php">⌾ Security</a>
        <a href="admin-logs.php">☷ Admin Logs</a>
        <a href="backup.php">↥ Backup</a>
        <div class="sidebar-bottom"><a href="logout.php">↪ Logout</a></div>
    </nav>
</aside>
<main class="main">
    <header class="topbar">
        <button class="menu-btn">☰</button>
        <span class="muted">Admin Control Center</span>
        <div class="top-actions">
            <button class="icon-btn">♢</button>
            <div class="admin">
                <div class="avatar"><?php echo h($adminInitials); ?></div>
                <div><b><?php echo h($currentAdmin['full_name']); ?></b><small>Administrator</small></div>
            </div>
        </div>
    </header>

    <section class="content">
        <div class="page-head">
            <div><h1><?php echo $isEdit ? 'Edit Candidate' : 'Create Candidate'; ?></h1><p>Create or edit this item.</p></div>
            <a class="btn" href="candidates.php">← Dashboard</a>
        </div>

        <div id="formMsg" style="display:none; margin-bottom:16px; padding:12px 16px; border-radius:6px; font-size:13px;"></div>

        <div class="card">
            <div class="card-body">
                <form id="candidateForm">
                    <input type="hidden" id="id" value="<?php echo (int) $candidate['id']; ?>">
                    <div class="form-grid">
                        <div class="field">
                            <label>Full Name</label>
                            <input class="input" type="text" id="full_name" value="<?php echo h($candidate['full_name']); ?>">
                        </div>
                        <div class="field">
                            <label>Voting Event</label>
                            <select class="select" id="event_id">
                                <option value="">Select option</option>
                                <?php foreach ($events as $ev): ?>
                                    <option value="<?php echo (int) $ev['id']; ?>" <?php echo ((int) $candidate['event_id'] === (int) $ev['id']) ? 'selected' : ''; ?>><?php echo h($ev['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label>Category</label>
                            <select class="select" id="category_id">
                                <option value="">Select option</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo (int) $cat['id']; ?>" data-event-id="<?php echo (int) $cat['event_id']; ?>" <?php echo ((int) $candidate['category_id'] === (int) $cat['id']) ? 'selected' : ''; ?>><?php echo h($cat['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label>Title</label>
                            <input class="input" type="text" id="title" value="<?php echo h($candidate['title']); ?>" placeholder="e.g. Miss Culture Nigeria">
                        </div>
                        <div class="field">
                            <label>Tribe</label>
                            <input class="input" type="text" id="tribe" value="<?php echo h($candidate['tribe']); ?>">
                        </div>
                        <div class="field">
                            <label>State</label>
                            <input class="input" type="text" id="state" value="<?php echo h($candidate['state']); ?>">
                        </div>
                        <div class="field">
                            <label>Country</label>
                            <input class="input" type="text" id="country" value="<?php echo h($candidate['country']); ?>">
                        </div>
                        <div class="field">
                            <label>Status</label>
                            <select class="select" id="status">
                                <option value="1" <?php echo (int) $candidate['status'] === 1 ? 'selected' : ''; ?>>Active</option>
                                <option value="0" <?php echo (int) $candidate['status'] === 0 ? 'selected' : ''; ?>>Inactive</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Profile Image <?php echo $isEdit && $candidate['profile_image'] ? '(leave blank to keep current)' : '(optional)'; ?></label>
                            <input class="input" type="file" id="profile_image" accept="image/jpeg,image/png,image/webp">
                            <?php if ($isEdit && $candidate['profile_image']): ?>
                                <img src="../<?php echo h($candidate['profile_image']); ?>" alt="" style="max-width:100px; margin-top:8px; border-radius:6px; display:block;">
                            <?php endif; ?>
                        </div>
                        <div class="field full">
                            <label>Biography</label>
                            <textarea class="textarea" id="biography"><?php echo h($candidate['biography']); ?></textarea>
                        </div>
                    </div>
                    <div class="form-actions">
                        <a class="btn" href="candidates.php">Cancel</a>
                        <button type="submit" class="btn btn-primary" id="saveBtn">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </section>
    <footer class="footer">© 2026 CultureVote Admin</footer>
</main>
</div>
<script>
// Filter the Category dropdown to only categories belonging to the chosen
// event (categories with no event_id are always shown, since they're
// unassigned and could apply anywhere).
const eventSelect = document.getElementById('event_id');
const categorySelect = document.getElementById('category_id');
const allCategoryOptions = Array.from(categorySelect.options);

function filterCategories() {
    const eventId = eventSelect.value;
    const currentValue = categorySelect.value;
    categorySelect.innerHTML = '';
    allCategoryOptions.forEach(opt => {
        const optEventId = opt.dataset.eventId;
        if (opt.value === '' || !eventId || !optEventId || optEventId === eventId) {
            categorySelect.appendChild(opt.cloneNode(true));
        }
    });
    if ([...categorySelect.options].some(o => o.value === currentValue)) {
        categorySelect.value = currentValue;
    }
}
eventSelect.addEventListener('change', filterCategories);
filterCategories();

const form = document.getElementById('candidateForm');
const msgBox = document.getElementById('formMsg');

form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('saveBtn');
    btn.disabled = true;
    btn.textContent = 'Saving...';

    try {
        const formData = new FormData();
        formData.append('id', document.getElementById('id').value);
        formData.append('full_name', document.getElementById('full_name').value.trim());
        formData.append('event_id', eventSelect.value);
        formData.append('category_id', categorySelect.value);
        formData.append('title', document.getElementById('title').value.trim());
        formData.append('tribe', document.getElementById('tribe').value.trim());
        formData.append('state', document.getElementById('state').value.trim());
        formData.append('country', document.getElementById('country').value.trim());
        formData.append('status', document.getElementById('status').value);
        formData.append('biography', document.getElementById('biography').value.trim());
        const imageFile = document.getElementById('profile_image').files[0];
        if (imageFile) formData.append('profile_image', imageFile);

        const response = await fetch('candidate-form.php' + (document.getElementById('id').value ? '?id=' + document.getElementById('id').value : ''), {
            method: 'POST', body: formData
        });
        const raw = await response.text();
        const data = JSON.parse(raw);

        msgBox.style.display = 'block';
        if (data.success) {
            msgBox.style.background = '#efe';
            msgBox.style.color = '#2b7a2b';
            msgBox.textContent = data.message;
            setTimeout(() => { window.location.href = 'candidates.php?saved=1'; }, 900);
        } else {
            msgBox.style.background = '#fee';
            msgBox.style.color = '#c00';
            msgBox.textContent = (data.errors && data.errors[0]) || 'Failed to save candidate.';
            btn.disabled = false;
            btn.textContent = 'Save Changes';
        }
    } catch (err) {
        console.error(err);
        msgBox.style.display = 'block';
        msgBox.style.background = '#fee';
        msgBox.style.color = '#c00';
        msgBox.textContent = 'Server error. Please try again.';
        btn.disabled = false;
        btn.textContent = 'Save Changes';
    }
});
</script>
<script src="assets/js/admin.js"></script>
</body>
</html>