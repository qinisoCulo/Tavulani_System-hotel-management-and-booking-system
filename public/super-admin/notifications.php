
<?php
require_once __DIR__ . '/_admin.php';

/*
|--------------------------------------------------------------------------
| Super Admin Notification Centre
|--------------------------------------------------------------------------
| Uses only:
|   super_admin_notifications
|   super_admin_notification_events
|
| Does not modify the shared notifications table.
|--------------------------------------------------------------------------
*/

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['sa_notifications_csrf'])) {
    $_SESSION['sa_notifications_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['sa_notifications_csrf'];
$errors = [];
$success = '';

function san_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function san_redirect(array $params = []): void
{
    $url = 'notifications.php';

    if ($params) {
        $url .= '?' . http_build_query($params);
    }

    header('Location: ' . $url);
    exit;
}

function san_valid_action_url(?string $url): ?string
{
    $url = trim((string)$url);

    if ($url === '') {
        return null;
    }

    // Only allow local dashboard paths, never javascript: or data: URLs.
    if (
        preg_match('/^(javascript|data|vbscript):/i', $url) ||
        str_contains($url, "\r") ||
        str_contains($url, "\n")
    ) {
        return null;
    }

    if (
        str_starts_with($url, '/') ||
        str_starts_with($url, './') ||
        str_starts_with($url, '../') ||
        preg_match('/^[a-zA-Z0-9_.-]+\.php(?:\?.*)?$/', $url)
    ) {
        return $url;
    }

    return null;
}

function san_category_label(string $category): string
{
    return ucwords(str_replace(['_', '-'], ' ', $category));
}

function san_severity_class(string $severity): string
{
    return match ($severity) {
        'success'  => 'success',
        'warning'  => 'warning',
        'critical' => 'danger',
        default    => 'info',
    };
}

$allowedSeverities = ['info', 'success', 'warning', 'critical'];
$allowedCategories = [
    'booking',
    'user',
    'accommodation',
    'payment',
    'subscription',
    'security',
    'system',
];

try {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $check = $pdo->query("
        SELECT COUNT(*)
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name = 'super_admin_notifications'
    ");

    if ((int)$check->fetchColumn() !== 1) {
        throw new RuntimeException(
            'The super_admin_notifications table was not found in the selected database.'
        );
    }
} catch (Throwable $e) {
    sa_render_header('Notifications', 'notifications');
    ?>
    <div class="alert alert-danger">
        <h5>Notification centre unavailable</h5>
        <p class="mb-0">
            <?= san_h($e->getMessage()) ?>
            Check that the new Super Admin notification tables were created
            in the <code>hotel_booking</code> database.
        </p>
    </div>
    <?php
    sa_render_footer();
    exit;
}

/*
|--------------------------------------------------------------------------
| Process actions
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string)($_POST['csrf_token'] ?? '');

    if (!hash_equals($csrfToken, $submittedToken)) {
        $errors[] = 'Your session token is invalid. Refresh the page and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

        try {
            switch ($action) {
                case 'mark_read':
                    if (!$id || $id < 1) {
                        throw new RuntimeException('Invalid notification ID.');
                    }

                    $stmt = $pdo->prepare("
                        UPDATE super_admin_notifications
                        SET is_read = 1,
                            read_at = COALESCE(read_at, NOW())
                        WHERE id = ?
                    ");
                    $stmt->execute([$id]);

                    $success = 'Notification marked as read.';
                    break;

                case 'mark_unread':
                    if (!$id || $id < 1) {
                        throw new RuntimeException('Invalid notification ID.');
                    }

                    $stmt = $pdo->prepare("
                        UPDATE super_admin_notifications
                        SET is_read = 0,
                            read_at = NULL
                        WHERE id = ?
                    ");
                    $stmt->execute([$id]);

                    $success = 'Notification marked as unread.';
                    break;

                case 'mark_all_read':
                    $pdo->exec("
                        UPDATE super_admin_notifications
                        SET is_read = 1,
                            read_at = COALESCE(read_at, NOW())
                        WHERE is_read = 0
                    ");

                    $success = 'All notifications marked as read.';
                    break;

                case 'delete':
                    if (!$id || $id < 1) {
                        throw new RuntimeException('Invalid notification ID.');
                    }

                    $stmt = $pdo->prepare("
                        DELETE FROM super_admin_notifications
                        WHERE id = ?
                    ");
                    $stmt->execute([$id]);

                    $success = 'Notification deleted.';
                    break;

                case 'delete_read':
                    $pdo->exec("
                        DELETE FROM super_admin_notifications
                        WHERE is_read = 1
                    ");

                    $success = 'Read notifications deleted.';
                    break;

                default:
                    throw new RuntimeException('Unknown notification action.');
            }
        } catch (Throwable $e) {
            $errors[] = 'Could not complete the action: ' . $e->getMessage();
        }
    }

    // Redirect after successful actions to prevent duplicate form submissions.
    if ($success !== '') {
        $_SESSION['sa_notifications_flash'] = $success;
        san_redirect();
    }
}

if (!empty($_SESSION['sa_notifications_flash'])) {
    $success = (string)$_SESSION['sa_notifications_flash'];
    unset($_SESSION['sa_notifications_flash']);
}

/*
|--------------------------------------------------------------------------
| Filters and search
|--------------------------------------------------------------------------
*/

$search = trim((string)($_GET['q'] ?? ''));
$readFilter = (string)($_GET['read'] ?? 'all');
$severityFilter = (string)($_GET['severity'] ?? 'all');
$categoryFilter = (string)($_GET['category'] ?? 'all');

if (!in_array($readFilter, ['all', 'unread', 'read'], true)) {
    $readFilter = 'all';
}

if (
    $severityFilter !== 'all' &&
    !in_array($severityFilter, $allowedSeverities, true)
) {
    $severityFilter = 'all';
}

if (
    $categoryFilter !== 'all' &&
    !in_array($categoryFilter, $allowedCategories, true)
) {
    $categoryFilter = 'all';
}

$where = [];
$params = [];

if ($search !== '') {
    $where[] = "(title LIKE ? OR message LIKE ? OR category LIKE ?
                 OR related_type LIKE ? OR CAST(related_id AS CHAR) LIKE ?)";
    $term = '%' . $search . '%';

    array_push($params, $term, $term, $term, $term, $term);
}

if ($readFilter === 'unread') {
    $where[] = 'is_read = 0';
} elseif ($readFilter === 'read') {
    $where[] = 'is_read = 1';
}

if ($severityFilter !== 'all') {
    $where[] = 'severity = ?';
    $params[] = $severityFilter;
}

if ($categoryFilter !== 'all') {
    $where[] = 'category = ?';
    $params[] = $categoryFilter;
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;

$stats = [
    'total' => 0,
    'unread' => 0,
    'critical' => 0,
    'today' => 0,
];

$notifications = [];
$totalFiltered = 0;
$totalPages = 1;
$eventStats = ['total' => 0, 'checked' => null];

try {
    $stats['total'] = (int)$pdo->query("
        SELECT COUNT(*) FROM super_admin_notifications
    ")->fetchColumn();

    $stats['unread'] = (int)$pdo->query("
        SELECT COUNT(*) FROM super_admin_notifications WHERE is_read = 0
    ")->fetchColumn();

    $stats['critical'] = (int)$pdo->query("
        SELECT COUNT(*) FROM super_admin_notifications
        WHERE severity = 'critical' AND is_read = 0
    ")->fetchColumn();

    $stats['today'] = (int)$pdo->query("
        SELECT COUNT(*) FROM super_admin_notifications
        WHERE created_at >= CURDATE()
          AND created_at < CURDATE() + INTERVAL 1 DAY
    ")->fetchColumn();

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM super_admin_notifications
        $whereSql
    ");
    $countStmt->execute($params);
    $totalFiltered = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare("
        SELECT id, title, message, category, severity,
               related_type, related_id, action_url,
               is_read, read_at, created_at
        FROM super_admin_notifications
        $whereSql
        ORDER BY is_read ASC,
                 CASE severity
                     WHEN 'critical' THEN 1
                     WHEN 'warning' THEN 2
                     WHEN 'info' THEN 3
                     WHEN 'success' THEN 4
                     ELSE 5
                 END ASC,
                 created_at DESC
        LIMIT $perPage OFFSET $offset
    ");
    $listStmt->execute($params);
    $notifications = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    $eventCheck = $pdo->query("
        SELECT COUNT(*) AS total, MAX(last_checked_at) AS last_checked
        FROM super_admin_notification_events
    ");

    $eventStats = $eventCheck->fetch(PDO::FETCH_ASSOC) ?: $eventStats;
} catch (Throwable $e) {
    $errors[] = 'Could not load notifications: ' . $e->getMessage();
}

sa_render_header('Notifications', 'notifications');
?>

<style>
.sa-notification-stat {
    border: 1px solid #e7eaf0;
    border-radius: 14px;
    padding: 20px;
    height: 100%;
    background: #fff;
}
.sa-notification-stat-label {
    font-size: 13px;
    color: #6b7280;
    margin-bottom: 8px;
}
.sa-notification-stat-value {
    font-size: 28px;
    font-weight: 750;
    line-height: 1.2;
}
.sa-notification-row {
    border: 1px solid #e9edf2;
    border-radius: 12px;
    padding: 16px;
    margin-bottom: 12px;
    background: #fff;
}
.sa-notification-row.unread {
    border-left: 4px solid #198754;
    background: #fbfefc;
}
.sa-notification-message {
    white-space: pre-line;
    overflow-wrap: anywhere;
    color: #5c6470;
    font-size: 14px;
}
.sa-notification-meta {
    font-size: 12px;
    color: #7b8490;
}
.sa-notification-dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #198754;
    margin-right: 6px;
}
</style>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <div class="sa-title">Super Admin Notifications</div>
        <div class="sa-subtitle">
            Monitor platform events, financial alerts and important system activity.
        </div>
    </div>

    <div class="d-flex flex-wrap gap-2">
        <?php if ($stats['unread'] > 0): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= san_h($csrfToken) ?>">
                <input type="hidden" name="action" value="mark_all_read">
                <button type="submit" class="btn btn-outline-success">
                    <i class="bi bi-check2-all"></i> Mark all read
                </button>
            </form>
        <?php endif; ?>

        <form method="post"
              onsubmit="return confirm('Delete all read Super Admin notifications? This cannot be undone.');">
            <input type="hidden" name="csrf_token" value="<?= san_h($csrfToken) ?>">
            <input type="hidden" name="action" value="delete_read">
            <button type="submit" class="btn btn-outline-danger">
                <i class="bi bi-trash"></i> Clear read
            </button>
        </form>
    </div>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-danger"><?= san_h($error) ?></div>
<?php endforeach; ?>

<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= san_h($success) ?></div>
<?php endif; ?>

<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="sa-notification-stat">
            <div class="sa-notification-stat-label">All notifications</div>
            <div class="sa-notification-stat-value"><?= number_format($stats['total']) ?></div>
        </div>
    </div>

    <div class="col-6 col-xl-3">
        <div class="sa-notification-stat">
            <div class="sa-notification-stat-label">Unread alerts</div>
            <div class="sa-notification-stat-value text-success">
                <?= number_format($stats['unread']) ?>
            </div>
        </div>
    </div>

    <div class="col-6 col-xl-3">
        <div class="sa-notification-stat">
            <div class="sa-notification-stat-label">Unread critical alerts</div>
            <div class="sa-notification-stat-value text-danger">
                <?= number_format($stats['critical']) ?>
            </div>
        </div>
    </div>

    <div class="col-6 col-xl-3">
        <div class="sa-notification-stat">
            <div class="sa-notification-stat-label">Created today</div>
            <div class="sa-notification-stat-value">
                <?= number_format($stats['today']) ?>
            </div>
        </div>
    </div>
</div>

<div class="sa-card p-3 mb-4">
    <div class="sa-section-title mb-3">Search and filters</div>

    <form method="get" class="row g-3 align-items-end">
        <div class="col-12 col-lg-4">
            <label class="form-label">Search notifications</label>
            <input type="search"
                   name="q"
                   class="form-control"
                   value="<?= san_h($search) ?>"
                   placeholder="Title, message, category or record ID">
        </div>

        <div class="col-6 col-lg-2">
            <label class="form-label">Read status</label>
            <select name="read" class="form-select">
                <option value="all" <?= $readFilter === 'all' ? 'selected' : '' ?>>All</option>
                <option value="unread" <?= $readFilter === 'unread' ? 'selected' : '' ?>>Unread</option>
                <option value="read" <?= $readFilter === 'read' ? 'selected' : '' ?>>Read</option>
            </select>
        </div>

        <div class="col-6 col-lg-3">
            <label class="form-label">Severity</label>
            <select name="severity" class="form-select">
                <option value="all">All severities</option>
                <?php foreach ($allowedSeverities as $severity): ?>
                    <option value="<?= san_h($severity) ?>"
                        <?= $severityFilter === $severity ? 'selected' : '' ?>>
                        <?= san_h(ucfirst($severity)) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-6 col-lg-2">
            <label class="form-label">Category</label>
            <select name="category" class="form-select">
                <option value="all">All categories</option>
                <?php foreach ($allowedCategories as $category): ?>
                    <option value="<?= san_h($category) ?>"
                        <?= $categoryFilter === $category ? 'selected' : '' ?>>
                        <?= san_h(san_category_label($category)) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-6 col-lg-1 d-grid">
            <button type="submit" class="btn btn-success">Apply</button>
        </div>

        <div class="col-12">
            <a href="notifications.php" class="small text-decoration-none">
                Reset filters
            </a>
        </div>
    </form>
</div>

<div class="sa-card p-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="sa-section-title">Notification feed</div>
        <span class="small text-secondary">
            <?= number_format($totalFiltered) ?> result(s)
        </span>
    </div>

    <?php if (!$notifications): ?>
        <div class="text-center py-5">
            <i class="bi bi-bell fs-1 text-secondary"></i>
            <h5 class="mt-3">No notifications found</h5>
            <p class="text-secondary mb-0">
                New Super Admin alerts will appear here when the notification engine records them.
            </p>
        </div>
    <?php else: ?>

        <?php foreach ($notifications as $notification): ?>
            <?php
                $severity = (string)$notification['severity'];
                $badgeClass = san_severity_class($severity);
                $actionUrl = san_valid_action_url($notification['action_url'] ?? null);
            ?>

            <div class="sa-notification-row <?= !(int)$notification['is_read'] ? 'unread' : '' ?>">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                    <div class="flex-grow-1">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                            <?php if (!(int)$notification['is_read']): ?>
                                <span class="sa-notification-dot"></span>
                                <span class="small fw-semibold text-success">NEW</span>
                            <?php endif; ?>

                            <span class="badge text-bg-<?= san_h($badgeClass) ?>">
                                <?= san_h(ucfirst($severity)) ?>
                            </span>

                            <span class="badge text-bg-light border text-dark">
                                <?= san_h(san_category_label((string)$notification['category'])) ?>
                            </span>
                        </div>

                        <h6 class="fw-bold mb-2"><?= san_h($notification['title']) ?></h6>

                        <div class="sa-notification-message">
                            <?= san_h($notification['message']) ?>
                        </div>

                        <div class="sa-notification-meta mt-3">
                            <i class="bi bi-clock"></i>
                            <?= san_h(date('d M Y, H:i', strtotime($notification['created_at']))) ?>

                            <?php if (!empty($notification['related_type'])): ?>
                                <span class="mx-1">·</span>
                                Related to <?= san_h($notification['related_type']) ?>

                                <?php if (!empty($notification['related_id'])): ?>
                                    #<?= (int)$notification['related_id'] ?>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if (!empty($notification['read_at'])): ?>
                                <span class="mx-1">·</span>
                                Read <?= san_h(date('d M Y, H:i', strtotime($notification['read_at']))) ?>
                            <?php endif; ?>
                        </div>

                        <?php if ($actionUrl): ?>
                            <div class="mt-3">
                                <a href="<?= san_h($actionUrl) ?>"
                                   class="btn btn-sm btn-outline-success">
                                    View related record <i class="bi bi-arrow-up-right"></i>
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="d-flex flex-wrap gap-2">
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= san_h($csrfToken) ?>">
                            <input type="hidden" name="id" value="<?= (int)$notification['id'] ?>">
                            <input type="hidden" name="action"
                                   value="<?= (int)$notification['is_read'] ? 'mark_unread' : 'mark_read' ?>">

                            <button type="submit" class="btn btn-sm btn-outline-secondary">
                                <?= (int)$notification['is_read']
                                    ? 'Mark unread'
                                    : 'Mark read' ?>
                            </button>
                        </form>

                        <form method="post"
                              onsubmit="return confirm('Delete this notification?');">
                            <input type="hidden" name="csrf_token" value="<?= san_h($csrfToken) ?>">
                            <input type="hidden" name="id" value="<?= (int)$notification['id'] ?>">
                            <input type="hidden" name="action" value="delete">

                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                    title="Delete notification">
                                <i class="bi bi-trash"></i>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>

        <?php if ($totalPages > 1): ?>
            <nav aria-label="Notification pages" class="mt-4">
                <ul class="pagination justify-content-center flex-wrap">
                    <?php
                    $queryParams = $_GET;
                    $queryParams['page'] = max(1, $page - 1);
                    ?>
                    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link"
                           href="?<?= san_h(http_build_query($queryParams)) ?>">Previous</a>
                    </li>

                    <?php
                    $startPage = max(1, $page - 2);
                    $endPage = min($totalPages, $page + 2);

                    for ($p = $startPage; $p <= $endPage; $p++):
                        $queryParams['page'] = $p;
                    ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link"
                               href="?<?= san_h(http_build_query($queryParams)) ?>">
                                <?= $p ?>
                            </a>
                        </li>
                    <?php endfor; ?>

                    <?php $queryParams['page'] = min($totalPages, $page + 1); ?>
                    <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                        <a class="page-link"
                           href="?<?= san_h(http_build_query($queryParams)) ?>">Next</a>
                    </li>
                </ul>
            </nav>
        <?php endif; ?>

    <?php endif; ?>
</div>

<div class="small text-secondary mt-3">
    Notification records are stored separately from customer and accommodation notifications.
    Event monitoring will be connected in the next step.
</div>

<?php sa_render_footer(); ?>
