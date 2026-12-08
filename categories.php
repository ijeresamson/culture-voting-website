
<?php
/**
 * CultureVote - Categories (Voter Portal)
 */

session_start();

error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('display_errors', '0');

require_once __DIR__ . '/config/db-config.php';

// --------------------------------------------------
// 1. Authentication
// --------------------------------------------------

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// HTML escaping helper
function h($value)
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

try {
    // --------------------------------------------------
    // 2. Get current user
    // --------------------------------------------------

    $stmt = $pdo->prepare(
        'SELECT id, full_name, status
         FROM users
         WHERE id = ?
         LIMIT 1'
    );

    $stmt->execute([(int) $_SESSION['user_id']]);

    $currentUser = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$currentUser ||
        $currentUser['status'] !== 'active'
    ) {
        session_unset();
        session_destroy();

        header('Location: login.php');
        exit;
    }

    $userId = (int) $currentUser['id'];

    $fullName = trim($currentUser['full_name'] ?? '');
    $firstName = explode(' ', $fullName)[0] ?: 'User';
    $avatarInitial = strtoupper(substr($fullName, 0, 1));

    if ($avatarInitial === '') {
        $avatarInitial = 'U';
    }

    // --------------------------------------------------
    // 3. Read search and event filter
    // --------------------------------------------------

    $search = trim((string) ($_GET['q'] ?? ''));
    $eventFilter = '';

    if (isset($_GET['event_id']) && $_GET['event_id'] !== '') {
        $validatedEventId = filter_var(
            $_GET['event_id'],
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($validatedEventId !== false) {
            $eventFilter = (int) $validatedEventId;
        }
    }

    // --------------------------------------------------
    // 4. Get active and upcoming events
    // --------------------------------------------------

    $eventsStmt = $pdo->query(
        "SELECT id, name, status, start_date, end_date
         FROM voting_events
         WHERE status IN ('active', 'upcoming')
         ORDER BY start_date DESC"
    );

    $events = $eventsStmt->fetchAll(PDO::FETCH_ASSOC);

    // --------------------------------------------------
    // 5. Get categories and candidate counts
    // --------------------------------------------------

    $sql = "
        SELECT
            cat.id,
            cat.name,
            cat.slug,
            COUNT(DISTINCT c.id) AS candidate_count
        FROM categories cat
        LEFT JOIN candidates c
            ON c.category_id = cat.id
            AND c.status = 1
    ";

    $params = [];

    // Filter candidates by selected event.
    // Keeping this condition in the JOIN preserves categories
    // that have zero candidates in the selected event.
    if ($eventFilter !== '') {
        $sql .= " AND c.event_id = ?";
        $params[] = $eventFilter;
    }

    $sql .= "
        WHERE cat.status = 1
    ";

    if ($search !== '') {
        $sql .= " AND cat.name LIKE ?";
        $params[] = '%' . $search . '%';
    }

    $sql .= "
        GROUP BY cat.id, cat.name, cat.slug
        ORDER BY cat.name ASC
    ";

    $categoriesStmt = $pdo->prepare($sql);
    $categoriesStmt->execute($params);

    $categories = $categoriesStmt->fetchAll(PDO::FETCH_ASSOC);

    // --------------------------------------------------
    // 6. Find the relevant event for each category
    // --------------------------------------------------

    $eventSql = "
        SELECT
            e.id,
            e.name,
            e.status,
            e.start_date,
            e.end_date
        FROM candidates c
        INNER JOIN voting_events e
            ON e.id = c.event_id
        WHERE c.category_id = ?
          AND c.status = 1
          AND e.status IN ('active', 'upcoming')
    ";

    if ($eventFilter !== '') {
        $eventSql .= " AND e.id = ?";
    }

    $eventSql .= "
        ORDER BY
            FIELD(e.status, 'active', 'upcoming'),
            e.end_date ASC
        LIMIT 1
    ";

    $eventStmt = $pdo->prepare($eventSql);

    foreach ($categories as &$category) {
        $eventParams = [(int) $category['id']];

        if ($eventFilter !== '') {
            $eventParams[] = $eventFilter;
        }

        $eventStmt->execute($eventParams);

        $category['event'] =
            $eventStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    unset($category);

    // --------------------------------------------------
    // 7. Get categories/events the user has voted in
    // --------------------------------------------------

    $votedPairs = [];

    $votesStmt = $pdo->prepare(
        'SELECT event_id, category_id
         FROM votes
         WHERE user_id = ?'
    );

    $votesStmt->execute([$userId]);

    foreach ($votesStmt->fetchAll(PDO::FETCH_ASSOC) as $vote) {
        $key = (int) $vote['event_id']
             . ':'
             . (int) $vote['category_id'];

        $votedPairs[$key] = true;
    }

} catch (PDOException $e) {
    error_log('CULTUREVOTE CATEGORIES ERROR: ' . $e->getMessage());

    http_response_code(500);

    $pageError = 'We could not load the categories right now. Please try again later.';

    // Safe defaults so the page can render an error message.
    $events = $events ?? [];
    $categories = [];
    $votedPairs = [];
    $firstName = $firstName ?? 'User';
    $avatarInitial = $avatarInitial ?? 'U';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Categories | CultureVote</title>

<link rel="stylesheet" href="./front-end/assets/css/style.css">
</head>

<body>

<aside class="sidebar">
    <div class="brand">
        <div class="mark">CV</div>
        CULTURE<b>VOTE</b>
    </div>

    <div class="nav">
        <div class="nav-title">MAIN</div>

        <a href="dashboard.php">🏠 &nbsp;Dashboard</a>
        <a href="vote-now.php">🗳️ &nbsp;Vote Now</a>
        <a href="events.php">📅 &nbsp;Voting Events</a>
        <a class="active" href="categories.php">📂 &nbsp;Categories</a>
        <a href="results.php">🏆 &nbsp;Results</a>

        <div class="nav-title">MY VOTING</div>

        <a href="history.php">📋 &nbsp;Voting History</a>
        <a href="favorites.php">❤️ &nbsp;My Favorites</a>

        <div class="nav-title">ACCOUNT</div>

        <a href="notifications.php">🔔 &nbsp;Notifications</a>
        <a href="profile.php">👤 &nbsp;My Profile</a>
        <a href="security.php">🔐 &nbsp;Security</a>

        <div class="nav-title">SUPPORT</div>

        <a href="help.php">❓ &nbsp;Help &amp; FAQ</a>

        <div class="nav-title">SESSION</div>

        <a href="logout.php"
           data-confirm="Are you sure you want to logout?">
            🚪 &nbsp;Logout
        </a>
    </div>
</aside>

<main class="main">

    <header class="top">
        <div style="display:flex;align-items:center;gap:10px">
            <button
                type="button"
                class="bell mobile"
                style="display:none"
                aria-label="Open menu"
            >☰</button>

            <div>
                <div class="title">Categories</div>
                <div class="sub">CultureVote voter portal</div>
            </div>
        </div>

        <div class="user">
            <button
                type="button"
                class="bell"
                onclick="location.href='notifications.php'"
                aria-label="Notifications"
            >🔔</button>

            <a href="profile.php">
                <div class="avatar">
                    <?php echo h($avatarInitial); ?>
                </div>
            </a>

            <span>
                <b><?php echo h($firstName); ?></b><br>
                <small class="muted">Voter account</small>
            </span>
        </div>
    </header>

    <section class="content">

        <div class="head">
            <div>
                <h1>Voting Categories</h1>
                <p>Select a category to view nominees and vote.</p>
            </div>
        </div>

        <?php if (!empty($pageError)): ?>

            <div class="card">
                <p><?php echo h($pageError); ?></p>
            </div>

        <?php else: ?>

            <!-- Search and event filter -->
            <form method="GET" action="categories.php" class="filters">

                <div class="field">
                    <input
                        type="search"
                        name="q"
                        placeholder="Search category..."
                        value="<?php echo h($search); ?>"
                    >
                </div>

                <div class="field">
                    <select
                        name="event_id"
                        onchange="this.form.submit()"
                    >
                        <option value="">All events</option>

                        <?php foreach ($events as $eventOption): ?>
                            <option
                                value="<?php echo (int) $eventOption['id']; ?>"
                                <?php
                                echo (
                                    (string) $eventFilter ===
                                    (string) $eventOption['id']
                                ) ? 'selected' : '';
                                ?>
                            >
                                <?php echo h($eventOption['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <noscript>
                    <button type="submit" class="btn primary">
                        Search
                    </button>
                </noscript>

            </form>

            <!-- Category cards -->
            <div class="grid three">

                <?php if (empty($categories)): ?>

                    <div class="card">
                        <h3>No categories found</h3>
                        <p class="muted">
                            No active categories match your search.
                            Try another search or select a different event.
                        </p>

                        <a href="categories.php" class="btn light">
                            Clear Filters
                        </a>
                    </div>

                <?php else: ?>

                    <?php foreach ($categories as $category): ?>

                        <?php
                        $event = $category['event'];

                        $isOpen = (
                            $event &&
                            $event['status'] === 'active'
                        );

                        $isUpcoming = (
                            $event &&
                            $event['status'] === 'upcoming'
                        );

                        $voteKey = $event
                            ? ((int) $event['id'] . ':' . (int) $category['id'])
                            : '';

                        $hasVoted = (
                            $voteKey !== '' &&
                            isset($votedPairs[$voteKey])
                        );
                        ?>

                        <div class="card">

                            <?php if ($isOpen): ?>

                                <span class="badge green">Open</span>

                            <?php elseif ($isUpcoming): ?>

                                <span class="badge gold">Upcoming</span>

                            <?php else: ?>

                                <span class="badge">No active event</span>

                            <?php endif; ?>

                            <?php if ($hasVoted): ?>
                                <span class="badge green">
                                    ✓ You voted
                                </span>
                            <?php endif; ?>

                            <h3><?php echo h($category['name']); ?></h3>

                            <p class="small muted">
                                <?php
                                echo $event
                                    ? h($event['name'])
                                    : 'Not tied to a current event';
                                ?>
                            </p>

                            <p class="small">
                                <?php echo (int) $category['candidate_count']; ?>
                                candidates competing.
                            </p>

                            <?php if ($isOpen): ?>

                                <a
                                    class="btn <?php echo $hasVoted ? 'light' : 'primary'; ?>"
                                    href="vote-now.php?event=<?php echo (int) $event['id']; ?>&amp;category=<?php echo rawurlencode($category['slug']); ?>"
                                >
                                    <?php echo $hasVoted ? 'View Voting Page' : 'Vote Now'; ?>
                                </a>

                            <?php elseif ($isUpcoming): ?>

                                <a
                                    class="btn light"
                                    href="events.php?event=<?php echo (int) $event['id']; ?>"
                                >
                                    View Event
                                </a>

                            <?php else: ?>

                                <button
                                    type="button"
                                    class="btn light"
                                    disabled
                                >
                                    No Voting Available
                                </button>

                            <?php endif; ?>

                        </div>

                    <?php endforeach; ?>

                <?php endif; ?>

            </div>

        <?php endif; ?>

    </section>
</main>

<script src="./front-end/assets/js/app.js"></script>

</body>
</html>
