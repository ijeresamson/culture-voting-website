<?php
/**
 * CultureVote Admin - Create/Edit Category
 * Lives in admin/ (saved here as admin-category-form.php).
 *
 * Additions beyond the original mockup, both tied to real columns that
 * would otherwise be unmanageable from the admin UI:
 *  - Status (Active/Inactive) toggle - categories.status exists and drives
 *    the "All Status / Active / Inactive" filter on the categories list, but
 *    the original form had no way to ever set it.
 *  - Voting Event now actually persists, via the new categories.event_id
 *    column (see add-category-event-id.sql) - the mockup had the dropdown
 *    but categories had nothing to save it to.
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
$categoryId = (int) ($_GET['id'] ?? 0);
$isEdit = $categoryId > 0;

// ============================================================================
// HANDLE SAVE
// ============================================================================

if ($isApiRequest) {
    ob_start();
    try {
        $name = sanitize($_POST['name'] ?? '');
        $slug = sanitize($_POST['slug'] ?? '');
        $eventId = $_POST['event_id'] !== '' ? (int) $_POST['event_id'] : null;
        $description = sanitize($_POST['description'] ?? '');
        $status = isset($_POST['status']) && $_POST['status'] === '1' ? 1 : 0;
        $editId = (int) ($_POST['id'] ?? 0);

        if (empty($slug)) $slug = slugify($name);
        else $slug = slugify($slug);

        $errors = [];
        if (empty($name) || strlen($name) < 2) $errors[] = 'Category name is required';
        if (empty($slug)) $errors[] = 'Could not generate a valid slug from that name';

        // Slug uniqueness (excluding this category if editing)
        if (empty($errors)) {
            $sql = 'SELECT id FROM categories WHERE slug = ?';
            $params = [$slug];
            if ($editId > 0) { $sql .= ' AND id != ?'; $params[] = $editId; }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            if ($stmt->fetch()) $errors[] = 'That slug is already in use. Try a different category name or slug.';
        }

        if (!empty($errors)) {
            $response = ['success' => false, 'errors' => $errors];
        } else {
            if ($editId > 0) {
                $pdo->prepare('
                    UPDATE categories SET name = ?, slug = ?, event_id = ?, description = ?, status = ?, updated_at = NOW()
                    WHERE id = ?
                ')->execute([$name, $slug, $eventId, $description, $status, $editId]);

                $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
                    ->execute(['Category Updated', "Category updated: $name (ID $editId)", $currentAdmin['email']]);

                $response = ['success' => true, 'message' => 'Category updated successfully.', 'id' => $editId];
            } else {
                $stmt = $pdo->prepare('
                    INSERT INTO categories (name, slug, event_id, description, status, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, NOW(), NOW())
                ');
                $stmt->execute([$name, $slug, $eventId, $description, $status]);
                $newId = $pdo->lastInsertId();

                $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
                    ->execute(['Category Created', "New category created: $name (ID $newId)", $currentAdmin['email']]);

                $response = ['success' => true, 'message' => 'Category created successfully.', 'id' => $newId];
            }
        }

        $buffered = ob_get_clean();
        if ($buffered !== '' && $buffered !== false) {
            error_log('STRAY OUTPUT during category save: ' . $buffered);
        }
        header('Content-Type: application/json');
        echo json_encode($response);
    } catch (Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        error_log('CATEGORY SAVE ERROR: ' . $e->getMessage());
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'errors' => ['Something went wrong. Please try again.']]);
    }
    exit;
}

// ============================================================================
// LOAD FOR DISPLAY
// ============================================================================

$category = ['id' => 0, 'name' => '', 'slug' => '', 'event_id' => null, 'description' => '', 'status' => 1];

if ($isEdit) {
    $stmt = $pdo->prepare('SELECT id, name, slug, event_id, description, status FROM categories WHERE id = ?');
    $stmt->execute([$categoryId]);
    $found = $stmt->fetch();
    if (!$found) {
        header('Location: categories.php');
        exit;
    }
    $category = $found;
}

$events = [];
try {
    $events = $pdo->query('SELECT id, name FROM voting_events ORDER BY FIELD(status, "active", "upcoming", "draft", "closed"), name ASC')->fetchAll();
} catch (PDOException $e) {
    error_log('CATEGORY FORM EVENTS ERROR: ' . $e->getMessage());
}

?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo $isEdit ? 'Edit Category' : 'Create Category'; ?> — CultureVote Admin</title>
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
        <a class="active" href="categories.php">▦ Categories</a>
        <a href="candidates.php">★ Candidates</a>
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
            <div><h1><?php echo $isEdit ? 'Edit Category' : 'Create Category'; ?></h1><p>Create or edit this item.</p></div>
            <a class="btn" href="categories.php">← Dashboard</a>
        </div>

        <div id="formMsg" style="display:none; margin-bottom:16px; padding:12px 16px; border-radius:6px; font-size:13px;"></div>

        <div class="card">
            <div class="card-body">
                <form id="categoryForm">
                    <input type="hidden" id="id" value="<?php echo (int) $category['id']; ?>">
                    <div class="form-grid">
                        <div class="field">
                            <label>Category Name</label>
                            <input class="input" type="text" id="name" value="<?php echo h($category['name']); ?>">
                        </div>
                        <div class="field">
                            <label>Slug</label>
                            <input class="input" type="text" id="slug" value="<?php echo h($category['slug']); ?>">
                        </div>
                        <div class="field">
                            <label>Voting Event</label>
                            <select class="select" id="event_id">
                                <option value="">Select option</option>
                                <?php foreach ($events as $ev): ?>
                                    <option value="<?php echo (int) $ev['id']; ?>" <?php echo ((int) $category['event_id'] === (int) $ev['id']) ? 'selected' : ''; ?>><?php echo h($ev['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label>Status</label>
                            <select class="select" id="status">
                                <option value="1" <?php echo (int) $category['status'] === 1 ? 'selected' : ''; ?>>Active</option>
                                <option value="0" <?php echo (int) $category['status'] === 0 ? 'selected' : ''; ?>>Inactive</option>
                            </select>
                        </div>
                        <div class="field full">
                            <label>Description</label>
                            <textarea class="textarea" id="description"><?php echo h($category['description']); ?></textarea>
                        </div>
                    </div>
                    <div class="form-actions">
                        <a class="btn" href="categories.php">Cancel</a>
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
// Auto-generate the slug from the name, unless the user has typed into the
// slug field directly (tracked so we don't clobber a manual edit).
let slugEdited = <?php echo $isEdit && !empty($category['slug']) ? 'true' : 'false'; ?>;
const nameInput = document.getElementById('name');
const slugInput = document.getElementById('slug');

function slugify(text) {
    return text.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
}

nameInput.addEventListener('input', () => {
    if (!slugEdited) slugInput.value = slugify(nameInput.value);
});
slugInput.addEventListener('input', () => { slugEdited = true; });

const form = document.getElementById('categoryForm');
const msgBox = document.getElementById('formMsg');

form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('saveBtn');
    btn.disabled = true;
    btn.textContent = 'Saving...';

    try {
        const body = new URLSearchParams({
            id: document.getElementById('id').value,
            name: nameInput.value.trim(),
            slug: slugInput.value.trim(),
            event_id: document.getElementById('event_id').value,
            status: document.getElementById('status').value,
            description: document.getElementById('description').value.trim()
        });
        const response = await fetch('category-form.php' + (document.getElementById('id').value ? '?id=' + document.getElementById('id').value : ''), {
            method: 'POST', body
        });
        const raw = await response.text();
        const data = JSON.parse(raw);

        msgBox.style.display = 'block';
        if (data.success) {
            msgBox.style.background = '#efe';
            msgBox.style.color = '#2b7a2b';
            msgBox.textContent = data.message;
            setTimeout(() => { window.location.href = 'categories.php?saved=1'; }, 900);
        } else {
            msgBox.style.background = '#fee';
            msgBox.style.color = '#c00';
            msgBox.textContent = (data.errors && data.errors[0]) || 'Failed to save category.';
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