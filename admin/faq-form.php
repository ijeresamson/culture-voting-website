<?php
/**
 * CultureVote Admin - FAQ Add / Edit (form)
 * Save as admin/faq-form.php. Needs admin/admin-layout.php beside it and
 * the migration in sql/faq-migration.sql.
 *
 * No id in the URL = add. ?id=N = edit.
 * A new FAQ goes to the end of the list unless a display order is given.
 */

session_start();
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db-config.php';
require_once __DIR__ . '/admin-layout.php';

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$admin = admin_require($pdo, $isPost);

const FAQ_FORM_CATEGORIES = ['General', 'Voting', 'Candidates', 'Account', 'Technical'];
const FAQ_FORM_STATUSES = ['active' => 'Visible on the site', 'hidden' => 'Hidden (saved only)'];

$editId = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$isEdit = $editId > 0;
$errors = [];

// Load the existing FAQ when editing
$existing = null;
if ($isEdit) {
    try {
        $stmt = $pdo->prepare('SELECT id, question, answer, category, sort_order, status FROM faqs WHERE id = ?');
        $stmt->execute([$editId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('ADMIN FAQ FORM LOAD ERROR: ' . $e->getMessage());
    }
    if (!$existing) {
        $_SESSION['flash'] = ['type' => 'error', 'text' => 'That FAQ no longer exists.'];
        header('Location: faq.php');
        exit;
    }
}

$values = $existing
    ? ['question' => $existing['question'], 'answer' => $existing['answer'], 'category' => $existing['category'],
       'sort_order' => (string) $existing['sort_order'], 'status' => $existing['status']]
    : ['question' => '', 'answer' => '', 'category' => 'General', 'sort_order' => '', 'status' => 'active'];

// ============================================================================
// SAVE (POST)
// ============================================================================
if ($isPost) {
    $values = [
        'question'   => trim((string) ($_POST['question'] ?? '')),
        'answer'     => trim((string) ($_POST['answer'] ?? '')),
        'category'   => (string) ($_POST['category'] ?? ''),
        'sort_order' => trim((string) ($_POST['sort_order'] ?? '')),
        'status'     => (string) ($_POST['status'] ?? ''),
    ];

    $len = function (string $s): int {
        return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
    };

    if ($values['question'] === '') {
        $errors['question'] = 'Enter the question.';
    } elseif ($len($values['question']) > 255) {
        $errors['question'] = 'Keep the question under 255 characters.';
    }

    if ($values['answer'] === '') {
        $errors['answer'] = 'Write the answer.';
    } elseif ($len($values['answer']) > 5000) {
        $errors['answer'] = 'Keep the answer under 5000 characters.';
    }

    if (!in_array($values['category'], FAQ_FORM_CATEGORIES, true)) {
        $errors['category'] = 'Choose a category.';
    }
    if (!isset(FAQ_FORM_STATUSES[$values['status']])) {
        $errors['status'] = 'Choose whether the FAQ is visible.';
    }

    $sortOrder = null;
    if ($values['sort_order'] !== '') {
        if (!preg_match('/^\d{1,6}$/', $values['sort_order'])) {
            $errors['sort_order'] = 'Display order must be a whole number (0 or more).';
        } else {
            $sortOrder = (int) $values['sort_order'];
        }
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            if ($isEdit) {
                $pdo->prepare('
                    UPDATE faqs SET question = ?, answer = ?, category = ?, sort_order = ?, status = ?
                    WHERE id = ?
                ')->execute([
                    $values['question'], $values['answer'], $values['category'],
                    $sortOrder ?? (int) $existing['sort_order'], $values['status'], $editId,
                ]);
                admin_log($pdo, $admin['email'], 'FAQ Updated', "\"{$values['question']}\" (ID $editId)");
            } else {
                if ($sortOrder === null) {
                    $sortOrder = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM faqs')->fetchColumn();
                }
                $pdo->prepare('
                    INSERT INTO faqs (question, answer, category, sort_order, status, created_by)
                    VALUES (?, ?, ?, ?, ?, ?)
                ')->execute([
                    $values['question'], $values['answer'], $values['category'],
                    $sortOrder, $values['status'], $admin['email'],
                ]);
                $newId = (int) $pdo->lastInsertId();
                admin_log($pdo, $admin['email'], 'FAQ Created', "\"{$values['question']}\" (ID $newId)");
            }

            $pdo->commit();
            header('Location: faq.php?saved=1');
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('ADMIN FAQ SAVE ERROR: ' . $e->getMessage());
            $errors['form'] = 'Could not save the FAQ. Nothing was changed. Please try again.';
        }
    }
}

$pageTitle = $isEdit ? 'Edit FAQ' : 'Add FAQ';
admin_header($pageTitle, 'faq', $admin);
?>
<div class="page-head">
    <div><h1><?php echo h($pageTitle); ?></h1><p>Questions appear on the public FAQ in display order.</p></div>
    <a class="btn" href="faq.php">← Back to FAQ</a>
</div>

<?php if (isset($errors['form'])): ?>
    <div style="margin-bottom:16px;padding:12px 16px;border-radius:6px;font-size:13px;background:#fdecea;color:#c0392b;"><?php echo h($errors['form']); ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="POST" action="faq-form.php<?php echo $isEdit ? '?id=' . $editId : ''; ?>" novalidate
              style="display:grid;gap:18px;max-width:760px;">
            <?php if ($isEdit): ?><input type="hidden" name="id" value="<?php echo $editId; ?>"><?php endif; ?>

            <div>
                <label for="question" style="display:block;font-weight:600;margin-bottom:6px;">Question</label>
                <input class="input" id="question" type="text" name="question" maxlength="255"
                       placeholder="e.g. How do I vote?" value="<?php echo h($values['question']); ?>" style="width:100%;">
                <?php if (isset($errors['question'])): ?><div style="color:#c0392b;font-size:12px;margin-top:4px;"><?php echo h($errors['question']); ?></div><?php endif; ?>
            </div>

            <div>
                <label for="answer" style="display:block;font-weight:600;margin-bottom:6px;">Answer</label>
                <textarea class="textarea" id="answer" name="answer" rows="6" maxlength="5000"
                          placeholder="Write a clear, short answer." style="width:100%;resize:vertical;"><?php echo h($values['answer']); ?></textarea>
                <div style="display:flex;justify-content:space-between;">
                    <?php if (isset($errors['answer'])): ?><span style="color:#c0392b;font-size:12px;"><?php echo h($errors['answer']); ?></span><?php else: ?><span></span><?php endif; ?>
                    <span class="muted" id="answerCount" style="font-size:12px;">0 / 5000</span>
                </div>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:18px;">
                <div>
                    <label for="category" style="display:block;font-weight:600;margin-bottom:6px;">Category</label>
                    <select class="select" id="category" name="category" style="width:100%;">
                        <?php foreach (FAQ_FORM_CATEGORIES as $cat): ?>
                            <option value="<?php echo h($cat); ?>" <?php echo $values['category'] === $cat ? 'selected' : ''; ?>><?php echo h($cat); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (isset($errors['category'])): ?><div style="color:#c0392b;font-size:12px;margin-top:4px;"><?php echo h($errors['category']); ?></div><?php endif; ?>
                </div>

                <div>
                    <label for="status" style="display:block;font-weight:600;margin-bottom:6px;">Visibility</label>
                    <select class="select" id="status" name="status" style="width:100%;">
                        <?php foreach (FAQ_FORM_STATUSES as $key => $label): ?>
                            <option value="<?php echo h($key); ?>" <?php echo $values['status'] === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (isset($errors['status'])): ?><div style="color:#c0392b;font-size:12px;margin-top:4px;"><?php echo h($errors['status']); ?></div><?php endif; ?>
                </div>

                <div>
                    <label for="sort_order" style="display:block;font-weight:600;margin-bottom:6px;">Display order</label>
                    <input class="input" id="sort_order" type="number" name="sort_order" min="0" max="999999" step="1"
                           placeholder="<?php echo $isEdit ? '' : 'Last'; ?>" value="<?php echo h($values['sort_order']); ?>" style="width:100%;">
                    <div class="muted" style="font-size:12px;margin-top:4px;">Lower numbers appear first. Leave blank to add at the end.</div>
                    <?php if (isset($errors['sort_order'])): ?><div style="color:#c0392b;font-size:12px;margin-top:4px;"><?php echo h($errors['sort_order']); ?></div><?php endif; ?>
                </div>
            </div>

            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <button class="btn btn-primary" type="submit"><?php echo $isEdit ? 'Save Changes' : 'Add FAQ'; ?></button>
                <a class="btn" href="faq.php">Cancel</a>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var ta = document.getElementById('answer');
    var out = document.getElementById('answerCount');
    function update() { out.textContent = ta.value.length + ' / 5000'; }
    ta.addEventListener('input', update);
    update();
})();
</script>
<?php admin_footer(); ?>