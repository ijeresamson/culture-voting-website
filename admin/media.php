<?php
/**
 * CultureVote Admin - Media Library
 * Save as admin/media.php. Needs admin/admin-layout.php beside it.
 *
 * There is no media table. The library lists image files on disk in
 * uploads/candidates, uploads/events and uploads/media, and works out where
 * each one is used from the database (candidate photos, candidate gallery
 * images, event images).
 *
 * A file that is in use cannot be deleted. Uploads go to uploads/media/.
 * PHP's upload_max_filesize and post_max_size also limit upload size.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

$projectRoot = dirname(__DIR__);
const MEDIA_FOLDERS = ['candidates', 'events', 'media'];
const MEDIA_MAX_BYTES = 5242880; // 5 MB
const MEDIA_MAX_FILES = 10;
const MEDIA_MIME_EXT = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/gif'  => 'gif',
    'image/webp' => 'webp',
];
const MEDIA_PATH_RE = '#^uploads/(candidates|events|media)/[A-Za-z0-9._-]+\.(jpe?g|png|gif|webp)$#i';

/** Map of stored path => list of human labels saying where the file is used. */
function media_usage(PDO $pdo): array
{
    $usage = [];
    $rows = $pdo->query("
        SELECT profile_image AS path, CONCAT('Candidate photo: ', full_name) AS label
        FROM candidates
        WHERE profile_image IS NOT NULL AND profile_image <> ''
        UNION ALL
        SELECT ci.image, CONCAT('Candidate gallery: ', c.full_name)
        FROM candidate_images ci JOIN candidates c ON c.id = ci.candidate_id
        UNION ALL
        SELECT image, CONCAT('Event image: ', name)
        FROM voting_events
        WHERE image IS NOT NULL AND image <> ''
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $usage[$r['path']][] = $r['label'];
    }
    return $usage;
}

/** Every image file in the media folders, with its usage. */
function media_scan(string $projectRoot, array $usage): array
{
    $out = [];
    foreach (MEDIA_FOLDERS as $folder) {
        foreach (glob($projectRoot . '/uploads/' . $folder . '/*') ?: [] as $abs) {
            $name = basename($abs);
            if (!is_file($abs) || !preg_match('/\.(jpe?g|png|gif|webp)$/i', $name)) {
                continue;
            }
            $path = 'uploads/' . $folder . '/' . $name;
            $out[] = [
                'path'   => $path,
                'folder' => $folder,
                'name'   => $name,
                'size'   => (int) filesize($abs),
                'mtime'  => (int) filemtime($abs),
                'uses'   => $usage[$path] ?? [],
            ];
        }
    }
    return $out;
}

function media_size_label(int $bytes): string
{
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 1) . ' MB';
    return max(1, (int) round($bytes / 1024)) . ' KB';
}

// ============================================================================
// ACTIONS
// ============================================================================
if ($isPost) {
    $action = (string) ($_POST['action'] ?? '');

    // ---- Upload (regular form POST, then redirect) ----
    if ($action === 'upload') {
        $problems = [];
        $saved = [];
        $files = $_FILES['files'] ?? null;

        if (!$files || !is_array($files['name']) || !array_filter($files['error'], fn($e) => $e !== UPLOAD_ERR_NO_FILE)) {
            $problems[] = 'Choose at least one image to upload.';
        } else {
            $targetDir = $projectRoot . '/uploads/media';
            if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) {
                $problems[] = 'The uploads folder could not be created. Check folder permissions.';
            }

            foreach ($files['name'] as $i => $origName) {
                $label = basename((string) $origName);
                if ($i >= MEDIA_MAX_FILES) {
                    $problems[] = 'Only ' . MEDIA_MAX_FILES . ' files can be uploaded at a time.';
                    break;
                }
                $err = (int) $files['error'][$i];
                if ($err === UPLOAD_ERR_NO_FILE) continue;
                if ($err !== UPLOAD_ERR_OK) {
                    $problems[] = "$label: upload failed (code $err).";
                    continue;
                }
                if ((int) $files['size'][$i] > MEDIA_MAX_BYTES) {
                    $problems[] = "$label: larger than 5 MB.";
                    continue;
                }

                $tmp = $files['tmp_name'][$i];
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = $finfo ? finfo_file($finfo, $tmp) : false;
                if ($finfo) finfo_close($finfo);
                $ext = MEDIA_MIME_EXT[$mime] ?? null;
                if ($ext === null || @getimagesize($tmp) === false) {
                    $problems[] = "$label: not a JPG, PNG, GIF or WebP image.";
                    continue;
                }

                $newName = 'media_' . bin2hex(random_bytes(8)) . '.' . $ext;
                if (!move_uploaded_file($tmp, $targetDir . '/' . $newName)) {
                    $problems[] = "$label: could not be saved.";
                    continue;
                }
                $saved[] = $label;
            }

            if ($saved) {
                admin_log($pdo, $admin['email'], 'Media Uploaded', count($saved) . ' file(s): ' . implode(', ', $saved));
            }
        }

        $_SESSION['flash'] = $saved
            ? ['type' => $problems ? 'warn' : 'success', 'text' => count($saved) . ' file(s) uploaded.' . ($problems ? ' Some files were skipped.' : ''), 'list' => $problems]
            : ['type' => 'error', 'text' => 'No files were uploaded.', 'list' => $problems];
        header('Location: media.php');
        exit;
    }

    // ---- Delete (JSON) ----
    admin_api_guard();
    try {
        if ($action !== 'delete') {
            admin_fail('Unknown action.');
        }

        $path = (string) ($_POST['path'] ?? $_POST['id'] ?? '');
        if (!preg_match(MEDIA_PATH_RE, $path)) {
            admin_fail('That file cannot be removed from here.');
        }
        if (!is_file($projectRoot . '/' . $path)) {
            admin_fail('That file no longer exists. Refresh the page.');
        }

        // Check usage fresh from the database. If the check fails, nothing is deleted.
        $usage = media_usage($pdo);
        if (!empty($usage[$path])) {
            admin_fail('This file is still in use (' . implode('; ', $usage[$path]) . '). Remove it from there first.');
        }

        admin_delete_upload($path);
        admin_log($pdo, $admin['email'], 'Media Deleted', "File $path deleted");
        admin_json(['success' => true, 'message' => basename($path) . ' was deleted.']);
    } catch (Throwable $e) {
        error_log('ADMIN MEDIA ACTION ERROR: ' . $e->getMessage());
        admin_fail('Something went wrong. Nothing was changed.', 500, admin_dev() ? ['debug' => $e->getMessage()] : []);
    }
}

// ============================================================================
// LIST (GET)
// ============================================================================
$q = admin_get('q');
$q = function_exists('mb_substr') ? mb_substr($q, 0, 100) : substr($q, 0, 100);
$folderFilter = admin_get('folder');
if (!in_array($folderFilter, array_merge([''], MEDIA_FOLDERS), true)) $folderFilter = '';
$usageFilter = admin_get('usage');
if (!in_array($usageFilter, ['', 'used', 'unused'], true)) $usageFilter = '';

$usage = [];
$usageOk = true;
try {
    $usage = media_usage($pdo);
} catch (PDOException $e) {
    $usageOk = false;
    error_log('ADMIN MEDIA USAGE ERROR: ' . $e->getMessage());
}

$all = media_scan($projectRoot, $usage);
$stats = [
    'total'   => count($all),
    'bytes'   => array_sum(array_column($all, 'size')),
    'used'    => count(array_filter($all, fn($f) => !empty($f['uses']))),
];
$stats['unused'] = $stats['total'] - $stats['used'];

$files = array_values(array_filter($all, function ($f) use ($q, $folderFilter, $usageFilter) {
    if ($folderFilter !== '' && $f['folder'] !== $folderFilter) return false;
    if ($usageFilter === 'used' && empty($f['uses'])) return false;
    if ($usageFilter === 'unused' && !empty($f['uses'])) return false;
    if ($q !== '' && stripos($f['name'], $q) === false) return false;
    return true;
}));
usort($files, fn($a, $b) => $b['mtime'] <=> $a['mtime']);

$filtersActive = ($q !== '' || $folderFilter !== '' || $usageFilter !== '');
$total = count($files);
$perPage = 24;
$pages = max(1, (int) ceil($total / $perPage));
$page = min(max(1, (int) admin_get('page', '1')), $pages);
$pageFiles = array_slice($files, ($page - 1) * $perPage, $perPage);

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

admin_header('Media Library', 'media', $admin);
?>
<div class="page-head">
    <div><h1>Media Library</h1><p>Manage images used across CultureVote.</p></div>
    <button class="btn btn-primary" type="button" onclick="document.getElementById('uploadPanel').style.display = document.getElementById('uploadPanel').style.display === 'none' ? '' : 'none';">＋ Upload Media</button>
</div>

<?php if ($flash): ?>
    <?php $fc = ['success' => '#efe;color:#2b7a2b', 'warn' => '#fff7e0;color:#8a6d00', 'error' => '#fdecea;color:#c0392b'][$flash['type']] ?? '#efe;color:#2b7a2b'; ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:<?php echo $fc; ?>;">
        <?php echo h($flash['text']); ?>
        <?php if (!empty($flash['list'])): ?>
            <ul style="margin:8px 0 0 18px;"><?php foreach ($flash['list'] as $p): ?><li><?php echo h($p); ?></li><?php endforeach; ?></ul>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php if (!$usageOk): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#fff7e0;color:#8a6d00;">⚠ Could not check where files are used, so deleting is turned off until this is fixed.</div>
<?php endif; ?>

<div id="uploadPanel" style="display:none;margin-bottom:20px;" class="card">
    <div class="card-body">
        <form method="POST" action="media.php" enctype="multipart/form-data" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
            <input type="hidden" name="action" value="upload">
            <input class="input" type="file" name="files[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple required>
            <button class="btn btn-primary" type="submit">Upload</button>
            <span class="muted" style="font-size:12px;">JPG, PNG, GIF or WebP · up to 5 MB each · max <?php echo MEDIA_MAX_FILES; ?> at a time</span>
        </form>
    </div>
</div>

<div class="grid stats">
    <div class="card stat"><div><div class="label">FILES</div><h3><?php echo number_format($stats['total']); ?></h3><div class="change">images on disk</div></div><div class="stat-icon">▣</div></div>
    <div class="card stat"><div><div class="label">IN USE</div><h3><?php echo number_format($stats['used']); ?></h3><div class="change">linked to a record</div></div><div class="stat-icon">✓</div></div>
    <div class="card stat"><div><div class="label">UNUSED</div><h3><?php echo number_format($stats['unused']); ?></h3><div class="change">safe to delete</div></div><div class="stat-icon">!</div></div>
    <div class="card stat"><div><div class="label">TOTAL SIZE</div><h3 style="font-size:20px;"><?php echo h(media_size_label($stats['bytes'])); ?></h3><div class="change">all files</div></div><div class="stat-icon">▥</div></div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="filters">
            <input class="input search" type="text" name="q" placeholder="Search file name..." value="<?php echo h($q); ?>">
            <select class="select" name="folder">
                <option value="">All Folders</option>
                <?php foreach (MEDIA_FOLDERS as $f): ?>
                    <option value="<?php echo h($f); ?>" <?php echo $folderFilter === $f ? 'selected' : ''; ?>><?php echo h(ucfirst($f)); ?></option>
                <?php endforeach; ?>
            </select>
            <select class="select" name="usage">
                <option value="">All Files</option>
                <option value="used" <?php echo $usageFilter === 'used' ? 'selected' : ''; ?>>In use</option>
                <option value="unused" <?php echo $usageFilter === 'unused' ? 'selected' : ''; ?>>Unused</option>
            </select>
            <button type="submit" class="btn">Filter</button>
            <?php if ($filtersActive): ?><a class="btn" href="media.php">Clear</a><?php endif; ?>
        </form>

        <?php if (empty($pageFiles)): ?>
            <p class="muted">No images found. <a href="#" onclick="document.getElementById('uploadPanel').style.display='';return false;">Upload one →</a></p>
        <?php else: ?>
            <div class="grid media-grid">
                <?php foreach ($pageFiles as $f): ?>
                    <?php
                        $url = admin_media_url($f['path']);
                        $inUse = !empty($f['uses']);
                        $delConfirm = 'Delete "' . $f['name'] . '"?' . "\n\nThis permanently removes the file from the server.";
                    ?>
                    <div class="card">
                        <div class="media-thumb" style="padding:0;overflow:hidden;">
                            <img src="<?php echo h($url); ?>" alt="" loading="lazy" style="width:100%;height:140px;object-fit:cover;display:block;">
                        </div>
                        <div class="media-info">
                            <strong title="<?php echo h($f['name']); ?>"><?php echo h(mb_strimwidth($f['name'], 0, 32, '…')); ?></strong>
                            <small><?php echo h(ucfirst($f['folder'])); ?> · <?php echo h(media_size_label($f['size'])); ?> · <?php echo h(date('M j, Y', $f['mtime'])); ?></small>
                            <small style="display:block;margin-top:4px;">
                                <?php if ($inUse): ?>
                                    <span class="badge green" style="font-size:11px;">In use</span>
                                    <span class="muted"><?php echo h(implode('; ', $f['uses'])); ?></span>
                                <?php else: ?>
                                    <span class="badge" style="font-size:11px;">Not used</span>
                                <?php endif; ?>
                            </small>
                            <div style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap;">
                                <a class="btn btn-sm" href="<?php echo h($url); ?>" target="_blank" rel="noopener">Open</a>
                                <button class="btn btn-sm" type="button" data-url="<?php echo h($url); ?>" onclick="copyMediaUrl(this)">Copy URL</button>
                                <button class="btn btn-sm" type="button" style="color:#c0392b;border-color:#e6b0aa;"
                                        data-admin-action="delete" data-id="<?php echo h($f['path']); ?>" data-path="<?php echo h($f['path']); ?>"
                                        data-confirm="<?php echo h($delConfirm); ?>"
                                        <?php echo ($inUse || !$usageOk) ? 'disabled title="' . h($inUse ? 'Remove it from its record first' : 'Check failed') . '"' : ''; ?>>Delete</button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php admin_pager($page, $pages, $total, $perPage); ?>
    </div>
</div>

<script>
function copyMediaUrl(btn) {
    var url = new URL(btn.dataset.url, window.location.href).href;
    if (navigator.clipboard) {
        navigator.clipboard.writeText(url).then(function () {
            var old = btn.textContent; btn.textContent = 'Copied!';
            setTimeout(function () { btn.textContent = old; }, 1500);
        });
    }
}
</script>
<?php admin_footer(); ?>