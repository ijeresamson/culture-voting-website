<?php
/**
 * CultureVote Admin - Create/Edit Voting Event
 * Lives in admin/ (saved here as admin-event-form.php).
 *
 * Fixes the mockup's "Status" field, which listed event names as its
 * options (copy-pasted from the category form) instead of a real status.
 * Replaced with a proper Draft/Upcoming/Active/Closed dropdown matching
 * voting_events.status.
 *
 * Added a real image upload, since voting_events.image already exists and
 * the voter portal already renders it as the event's cover photo on
 * events.php and vote-now.php.
 *
 * Uploaded files are stored at project-root/uploads/events/, so the same
 * relative path works whether read from admin/ or from the public/voter
 * pages at the project root.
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
$eventId = (int) ($_GET['id'] ?? 0);
$isEdit = $eventId > 0;

// ============================================================================
// HANDLE SAVE
// ============================================================================

if ($isApiRequest) {
    ob_start();
    try {
        $name = sanitize($_POST['name'] ?? '');
        $slug = sanitize($_POST['slug'] ?? '');
        $startDate = $_POST['start_date'] ?? '';
        $endDate = $_POST['end_date'] ?? '';
        $status = $_POST['status'] ?? '';
        $description = sanitize($_POST['description'] ?? '');
        $editId = (int) ($_POST['id'] ?? 0);

        $allowedStatus = ['draft', 'upcoming', 'active', 'closed'];
        if (empty($slug)) $slug = slugify($name);
        else $slug = slugify($slug);

        $errors = [];
        if (empty($name) || strlen($name) < 2) $errors[] = 'Event name is required';
        if (empty($slug)) $errors[] = 'Could not generate a valid slug from that name';
        if (empty($startDate)) $errors[] = 'Start date is required';
        if (empty($endDate)) $errors[] = 'End date is required';
        if (!empty($startDate) && !empty($endDate) && strtotime($endDate) < strtotime($startDate)) {
            $errors[] = 'End date must be on or after the start date';
        }
        if (!in_array($status, $allowedStatus, true)) $errors[] = 'Please select a valid status';

        if (empty($errors)) {
            $sql = 'SELECT id FROM voting_events WHERE slug = ?';
            $params = [$slug];
            if ($editId > 0) { $sql .= ' AND id != ?'; $params[] = $editId; }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            if ($stmt->fetch()) $errors[] = 'That slug is already in use. Try a different event name or slug.';
        }

        // Handle image upload (optional)
        $imagePath = null;
        if (empty($errors) && !empty($_FILES['image']['name'])) {
            $file = $_FILES['image'];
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
                    $uploadDir = __DIR__ . '/../uploads/events/';
                    if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

                    $filename = uniqid('event_') . '.' . $allowedTypes[$mime];
                    if (move_uploaded_file($file['tmp_name'], $uploadDir . $filename)) {
                        $imagePath = 'uploads/events/' . $filename;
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
                        UPDATE voting_events SET name = ?, slug = ?, description = ?, start_date = ?, end_date = ?, status = ?, image = ?, updated_at = NOW()
                        WHERE id = ?
                    ')->execute([$name, $slug, $description, $startDate, $endDate, $status, $imagePath, $editId]);
                } else {
                    $pdo->prepare('
                        UPDATE voting_events SET name = ?, slug = ?, description = ?, start_date = ?, end_date = ?, status = ?, updated_at = NOW()
                        WHERE id = ?
                    ')->execute([$name, $slug, $description, $startDate, $endDate, $status, $editId]);
                }

                $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
                    ->execute(['Event Updated', "Event updated: $name (ID $editId)", $currentAdmin['email']]);

                $response = ['success' => true, 'message' => 'Event updated successfully.', 'id' => $editId];
            } else {
                $stmt = $pdo->prepare('
                    INSERT INTO voting_events (name, slug, description, start_date, end_date, status, image, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                ');
                $stmt->execute([$name, $slug, $description, $startDate, $endDate, $status, $imagePath]);
                $newId = $pdo->lastInsertId();

                $pdo->prepare('INSERT INTO admin_logs (action, details, user_email, created_at) VALUES (?, ?, ?, NOW())')
                    ->execute(['Event Created', "New event created: $name (ID $newId)", $currentAdmin['email']]);

                $response = ['success' => true, 'message' => 'Event created successfully.', 'id' => $newId];
            }
        }

        $buffered = ob_get_clean();
        if ($buffered !== '' && $buffered !== false) {
            error_log('STRAY OUTPUT during event save: ' . $buffered);
        }
        header('Content-Type: application/json');
        echo json_encode($response);
    } catch (Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        error_log('EVENT SAVE ERROR: ' . $e->getMessage());
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'errors' => ['Something went wrong. Please try again.']]);
    }
    exit;
}

// ============================================================================
// LOAD FOR DISPLAY
// ============================================================================

$event = ['id' => 0, 'name' => '', 'slug' => '', 'description' => '', 'start_date' => '', 'end_date' => '', 'status' => 'draft', 'image' => null];

if ($isEdit) {
    $stmt = $pdo->prepare('SELECT * FROM voting_events WHERE id = ?');
    $stmt->execute([$eventId]);
    $found = $stmt->fetch();
    if (!$found) {
        header('Location: events.php');
        exit;
    }
    $event = $found;
}

?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo $isEdit ? 'Edit Voting Event' : 'Create Voting Event'; ?> — CultureVote Admin</title>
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
        <a class="active" href="events.php">◉ Voting Events</a>
        <a href="categories.php">▦ Categories</a>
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
            <div><h1><?php echo $isEdit ? 'Edit Voting Event' : 'Create Voting Event'; ?></h1><p>Create or edit this item.</p></div>
            <a class="btn" href="events.php">← Dashboard</a>
        </div>

        <div id="formMsg" style="display:none; margin-bottom:16px; padding:12px 16px; border-radius:6px; font-size:13px;"></div>

        <div class="card">
            <div class="card-body">
                <form id="eventForm">
                    <input type="hidden" id="id" value="<?php echo (int) $event['id']; ?>">
                    <div class="form-grid">
                        <div class="field">
                            <label>Event Name</label>
                            <input class="input" type="text" id="name" value="<?php echo h($event['name']); ?>">
                        </div>
                        <div class="field">
                            <label>Slug</label>
                            <input class="input" type="text" id="slug" value="<?php echo h($event['slug']); ?>">
                        </div>
                        <div class="field">
                            <label>Start Date</label>
                            <input class="input" type="date" id="start_date" value="<?php echo $event['start_date'] ? date('Y-m-d', strtotime($event['start_date'])) : ''; ?>">
                        </div>
                        <div class="field">
                            <label>End Date</label>
                            <input class="input" type="date" id="end_date" value="<?php echo $event['end_date'] ? date('Y-m-d', strtotime($event['end_date'])) : ''; ?>">
                        </div>
                        <div class="field">
                            <label>Status</label>
                            <select class="select" id="status">
                                <option value="draft" <?php echo $event['status'] === 'draft' ? 'selected' : ''; ?>>Draft</option>
                                <option value="upcoming" <?php echo $event['status'] === 'upcoming' ? 'selected' : ''; ?>>Upcoming</option>
                                <option value="active" <?php echo $event['status'] === 'active' ? 'selected' : ''; ?>>Active</option>
                                <option value="closed" <?php echo $event['status'] === 'closed' ? 'selected' : ''; ?>>Closed</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Cover Image <?php echo $isEdit && $event['image'] ? '(leave blank to keep current)' : '(optional)'; ?></label>
                            <input class="input" type="file" id="image" accept="image/jpeg,image/png,image/webp">
                            <?php if ($isEdit && $event['image']): ?>
                                <img src="../<?php echo h($event['image']); ?>" alt="" style="max-width:120px; margin-top:8px; border-radius:6px; display:block;">
                            <?php endif; ?>
                        </div>
                        <div class="field full">
                            <label>Description</label>
                            <textarea class="textarea" id="description"><?php echo h($event['description']); ?></textarea>
                        </div>
                    </div>
                    <div class="form-actions">
                        <a class="btn" href="events.php">Cancel</a>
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
let slugEdited = <?php echo $isEdit && !empty($event['slug']) ? 'true' : 'false'; ?>;
const nameInput = document.getElementById('name');
const slugInput = document.getElementById('slug');

function slugify(text) {
    return text.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
}
nameInput.addEventListener('input', () => { if (!slugEdited) slugInput.value = slugify(nameInput.value); });
slugInput.addEventListener('input', () => { slugEdited = true; });

const form = document.getElementById('eventForm');
const msgBox = document.getElementById('formMsg');

form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('saveBtn');
    btn.disabled = true;
    btn.textContent = 'Saving...';

    try {
        const formData = new FormData();
        formData.append('id', document.getElementById('id').value);
        formData.append('name', nameInput.value.trim());
        formData.append('slug', slugInput.value.trim());
        formData.append('start_date', document.getElementById('start_date').value);
        formData.append('end_date', document.getElementById('end_date').value);
        formData.append('status', document.getElementById('status').value);
        formData.append('description', document.getElementById('description').value.trim());
        const imageFile = document.getElementById('image').files[0];
        if (imageFile) formData.append('image', imageFile);

        const response = await fetch('event-form.php' + (document.getElementById('id').value ? '?id=' + document.getElementById('id').value : ''), {
            method: 'POST', body: formData
        });
        const raw = await response.text();
        const data = JSON.parse(raw);

        msgBox.style.display = 'block';
        if (data.success) {
            msgBox.style.background = '#efe';
            msgBox.style.color = '#2b7a2b';
            msgBox.textContent = data.message;
            setTimeout(() => { window.location.href = 'events.php?saved=1'; }, 900);
        } else {
            msgBox.style.background = '#fee';
            msgBox.style.color = '#c00';
            msgBox.textContent = (data.errors && data.errors[0]) || 'Failed to save event.';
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