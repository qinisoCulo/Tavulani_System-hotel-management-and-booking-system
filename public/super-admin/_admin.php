<?php
declare(strict_types=1);

/*
 * Shared Super Admin helpers.
 * Existing app/bootstrap.php must provide $pdo and the app's session.
 */
require_once __DIR__ . '/../../app/bootstrap.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (
    empty($_SESSION['user_id']) ||
    ($_SESSION['user_role'] ?? '') !== 'super_admin'
) {
    header('Location: ../customer/login.php');
    exit;
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection is unavailable. Check app/bootstrap.php.');
}

if (empty($_SESSION['super_admin_csrf'])) {
    $_SESSION['super_admin_csrf'] = bin2hex(random_bytes(32));
}

function sa_h(mixed $value): string {
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function sa_db_name(PDO $pdo): string {
    return (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
}

function sa_tables(PDO $pdo): array {
    $stmt = $pdo->query('SHOW TABLES');
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function sa_table_exists(PDO $pdo, string $table): bool {
    return in_array($table, sa_tables($pdo), true);
}

function sa_columns(PDO $pdo, string $table): array {
    if (
        !preg_match('/^[A-Za-z0-9_]+$/', $table) ||
        !sa_table_exists($pdo, $table)
    ) {
        return [];
    }

    $stmt = $pdo->query('SHOW COLUMNS FROM `' . $table . '`');
    $columns = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $columns[$row['Field']] = $row;
    }

    return $columns;
}

function sa_primary_key(PDO $pdo, string $table): ?string {
    foreach (sa_columns($pdo, $table) as $name => $column) {
        if (($column['Key'] ?? '') === 'PRI') {
            return $name;
        }
    }

    return null;
}

function sa_pick_column(
    PDO $pdo,
    string $table,
    array $candidates
): ?string {
    $columns = sa_columns($pdo, $table);

    foreach ($candidates as $candidate) {
        if (isset($columns[$candidate])) {
            return $candidate;
        }
    }

    return null;
}

function sa_count(
    PDO $pdo,
    string $table,
    ?string $whereColumn = null,
    ?string $whereValue = null
): int {
    if (!sa_table_exists($pdo, $table)) {
        return 0;
    }

    $sql = 'SELECT COUNT(*) FROM `' . $table . '`';

    if (
        $whereColumn !== null &&
        isset(sa_columns($pdo, $table)[$whereColumn])
    ) {
        $sql .= ' WHERE `' . $whereColumn . '` = :value';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['value' => $whereValue]);

        return (int)$stmt->fetchColumn();
    }

    return (int)$pdo->query($sql)->fetchColumn();
}

function sa_money_total(PDO $pdo, string $table): ?float {
    if (!sa_table_exists($pdo, $table)) {
        return null;
    }

    $amount = sa_pick_column(
        $pdo,
        $table,
        ['amount', 'total_amount', 'total', 'price', 'paid_amount']
    );

    if (!$amount) {
        return null;
    }

    try {
        return (float)$pdo->query(
            'SELECT COALESCE(SUM(`' . $amount . '`),0) FROM `' . $table . '`'
        )->fetchColumn();
    } catch (Throwable $e) {
        return null;
    }
}

function sa_flash(string $type, string $message): void {
    $_SESSION['sa_flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

function sa_handle_status_action(PDO $pdo): void {
    if (
        $_SERVER['REQUEST_METHOD'] !== 'POST' ||
        ($_POST['action'] ?? '') !== 'change_status'
    ) {
        return;
    }

    $token = (string)($_POST['csrf_token'] ?? '');

    if (!hash_equals((string)$_SESSION['super_admin_csrf'], $token)) {
        sa_flash(
            'danger',
            'Security token expired. Refresh the page and try again.'
        );

        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    }

    $table = (string)($_POST['table'] ?? '');
    $id = filter_input(INPUT_POST, 'record_id', FILTER_VALIDATE_INT);
    $status = trim((string)($_POST['status'] ?? ''));

    $allowedTables = ['users', 'accommodations'];

    if (!in_array($table, $allowedTables, true) || !$id || $status === '') {
        sa_flash('danger', 'Invalid status update request.');
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    }

    $pk = sa_primary_key($pdo, $table);
    $statusCol = sa_pick_column(
        $pdo,
        $table,
        ['status', 'account_status', 'approval_status']
    );

    if (!$pk || !$statusCol) {
        sa_flash(
            'warning',
            'This table does not have a supported primary key/status column.'
        );

        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    }

    $columns = sa_columns($pdo, $table);
    $type = (string)($columns[$statusCol]['Type'] ?? '');

    preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $type, $matches);
    $enumValues = array_map(
        static fn($v) => stripcslashes($v),
        $matches[1] ?? []
    );

    if ($enumValues && !in_array($status, $enumValues, true)) {
        sa_flash(
            'danger',
            'That status is not allowed by the database schema.'
        );

        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    }

    try {
        $stmt = $pdo->prepare(
            "UPDATE `$table`
             SET `$statusCol` = :status
             WHERE `$pk` = :id"
        );

        $stmt->execute([
            'status' => $status,
            'id' => $id
        ]);

        sa_flash('success', 'Status updated successfully.');
    } catch (Throwable $e) {
        error_log(
            'Super Admin status update failed: ' . $e->getMessage()
        );

        sa_flash(
            'danger',
            'Could not update the status. Check the available status values and database constraints.'
        );
    }

    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

/*
 * Return the current number of unread Super Admin notifications.
 * This uses the dedicated Super Admin notification table.
 */
function sa_unread_notification_count(PDO $pdo): int {
    try {
        if (!sa_table_exists($pdo, 'super_admin_notifications')) {
            return 0;
        }

        return (int)$pdo->query(
            'SELECT COUNT(*)
             FROM `super_admin_notifications`
             WHERE `is_read` = 0'
        )->fetchColumn();
    } catch (Throwable $e) {
        error_log(
            'Super Admin notification count failed: ' . $e->getMessage()
        );

        return 0;
    }
}

function sa_render_header(string $title, string $active): void {
    global $pdo;

    $name = $_SESSION['user_name'] ?? 'Super Admin';
    $flash = $_SESSION['sa_flash'] ?? null;
    unset($_SESSION['sa_flash']);

    $unreadNotifications = sa_unread_notification_count($pdo);

    $links = [
        'dashboard' => [
            'Dashboard',
            'dashboard.php',
            'bi-grid-1x2'
        ],
        'accommodations' => [
            'Accommodations',
            'accommodations.php',
            'bi-buildings'
        ],
        'users' => [
            'Users',
            'users.php',
            'bi-people'
        ],
        'subscriptions' => [
            'Subscriptions & Plans',
            'subscriptions.php',
            'bi-credit-card'
        ],
        'payments' => [
            'Payments',
            'payments.php',
            'bi-wallet2'
        ],
        'reports' => [
            'Reports',
            'reports.php',
            'bi-bar-chart'
        ],
        'support' => [
            'Support Desk',
            'support.php',
            'bi-life-preserver'
        ],
        'verification' => [
            'Property Verification',
            'verification.php',
            'bi-patch-check'
        ],
        'health' => [
            'Platform Health',
            'health.php',
            'bi-heart-pulse'
        ],
        'features' => [
            'Feature Flags',
            'feature-flags.php',
            'bi-toggles'
        ],
        'notifications' => [
            'Notifications',
            'notifications.php',
            'bi-bell'
        ],
        'audit' => [
            'Audit Logs',
            'audit-logs.php',
            'bi-shield-check'
        ],
        'settings' => [
            'System Settings',
            'settings.php',
            'bi-gear'
        ],
    ];
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= sa_h($title) ?> | Tavulani Admin</title>

<link
    href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
    rel="stylesheet"
>
<link
    href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
    rel="stylesheet"
>

<style>
:root {
    --navy: #102a56;
    --blue: #2563eb;
    --bg: #f4f7fb;
    --text: #172b4d;
    --muted: #718096;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: var(--bg);
    font-family: "Segoe UI", Arial, sans-serif;
    color: var(--text);
}

.sa-sidebar {
    position: fixed;
    inset: 0 auto 0 0;
    width: 250px;
    background: linear-gradient(180deg, #102a56, #153f79);
    color: #fff;
    padding: 22px 15px;
    overflow-y: auto;
    z-index: 1030;
}

.sa-brand {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 5px 10px 25px;
    color: white;
    text-decoration: none;
    font-size: 20px;
    font-weight: 800;
}

.sa-brand-icon {
    width: 40px;
    height: 40px;
    display: grid;
    place-items: center;
    background: #ffffff20;
    border-radius: 12px;
    font-size: 20px;
}

.sa-nav-label {
    padding: 12px 12px 7px;
    color: #a9c1e3;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;
}

.sa-nav a {
    display: flex;
    align-items: center;
    gap: 12px;
    color: #dbeafe;
    text-decoration: none;
    padding: 11px 12px;
    border-radius: 10px;
    margin: 3px 0;
    font-size: 13px;
    font-weight: 600;
}

.sa-nav a:hover,
.sa-nav a.active {
    background: #ffffff1c;
    color: #fff;
}

.sa-nav a.active {
    box-shadow: inset 3px 0 #60a5fa;
}

/* Unread notification badge */
.sa-notification-count {
    display: inline-flex;
    flex-shrink: 0;
    align-items: center;
    justify-content: center;
    min-width: 21px;
    height: 21px;
    padding: 0 6px;
    margin-left: auto;
    border-radius: 999px;
    background: #ef4444;
    color: #fff;
    font-size: 11px;
    font-weight: 800;
    line-height: 1;
}

.sa-notification-count[hidden] {
    display: none !important;
}

.sa-main {
    margin-left: 250px;
    min-height: 100vh;
}

.sa-topbar {
    height: 76px;
    background: #fff;
    border-bottom: 1px solid #e6ebf2;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 30px;
    position: sticky;
    top: 0;
    z-index: 1000;
}

.sa-content {
    padding: 28px 30px;
}

.sa-title {
    font-size: 25px;
    font-weight: 800;
    letter-spacing: -.5px;
}

.sa-subtitle {
    color: var(--muted);
    font-size: 13px;
}

.sa-card {
    border: 1px solid #e8edf4;
    border-radius: 15px;
    background: white;
    box-shadow: 0 5px 18px #1e3a5f08;
}

.sa-stat {
    padding: 20px;
}

.sa-stat-icon {
    width: 45px;
    height: 45px;
    display: grid;
    place-items: center;
    border-radius: 13px;
    background: #eaf2ff;
    color: #2563eb;
    font-size: 20px;
}

.sa-stat-label {
    color: var(--muted);
    font-size: 12px;
    font-weight: 600;
}

.sa-stat-value {
    font-size: 27px;
    font-weight: 800;
    margin-top: 8px;
}

.sa-section-title {
    font-size: 15px;
    font-weight: 800;
}

.table {
    font-size: 13px;
}

.table th {
    color: #64748b;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: .4px;
    white-space: nowrap;
}

.table td {
    vertical-align: middle;
}

.btn {
    border-radius: 9px;
    font-size: 13px;
}

.form-control,
.form-select {
    border-radius: 9px;
    font-size: 13px;
    padding: 10px 12px;
}

.badge {
    font-weight: 600;
}

@media (max-width: 900px) {
    .sa-sidebar {
        width: 75px;
        padding: 18px 9px;
    }

    .sa-brand {
        justify-content: center;
        padding: 5px 0 22px;
    }

    .sa-brand-text,
    .sa-nav-label,
    .sa-nav a span:not(.sa-notification-count) {
        display: none;
    }

    .sa-nav a {
        position: relative;
        justify-content: center;
        padding: 13px 5px;
    }

    .sa-nav a .sa-notification-count {
        display: inline-flex;
        position: absolute;
        top: 2px;
        right: 0;
        min-width: 18px;
        height: 18px;
        padding: 0 4px;
        margin-left: 0;
        font-size: 10px;
    }

    .sa-nav a .sa-notification-count[hidden] {
        display: none !important;
    }

    .sa-main {
        margin-left: 75px;
    }

    .sa-topbar {
        padding: 0 18px;
    }

    .sa-content {
        padding: 20px 16px;
    }
}

@media (max-width: 575px) {
    .sa-title {
        font-size: 21px;
    }

    .sa-topbar {
        height: 65px;
    }

    .sa-content {
        padding: 16px 11px;
    }
}
</style>
</head>

<body>

<aside class="sa-sidebar">
    <a class="sa-brand" href="dashboard.php">
        <span class="sa-brand-icon">
            <i class="bi bi-buildings-fill"></i>
        </span>
        <span class="sa-brand-text">
            Stay<span style="color:#93c5fd">Ease</span>
        </span>
    </a>

    <div class="sa-nav-label">Platform</div>

    <nav class="sa-nav">
        <?php foreach ($links as $key => $link): ?>
            <a
                href="<?= sa_h($link[1]) ?>"
                class="sa-menu-link <?= $active === $key ? 'active' : '' ?>"
                title="<?= sa_h($link[0]) ?>"
                <?= $key === 'notifications'
                    ? 'id="saNotificationsMenuLink"'
                    : '' ?>
            >
                <i class="bi <?= sa_h($link[2]) ?>"></i>

                <span><?= sa_h($link[0]) ?></span>

                <?php if ($key === 'notifications'): ?>
                    <span
                        id="saUnreadNotificationBadge"
                        class="sa-notification-count"
                        aria-label="<?= $unreadNotifications ?> unread notifications"
                        <?= $unreadNotifications === 0 ? 'hidden' : '' ?>
                    ><?= $unreadNotifications > 99
                        ? '99+'
                        : $unreadNotifications ?></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="sa-nav-label mt-4">Account</div>

    <nav class="sa-nav">
        <a href="../customer/logout.php" title="Sign out">
            <i class="bi bi-box-arrow-right"></i>
            <span>Sign out</span>
        </a>
    </nav>
</aside>

<div class="sa-main">

    <header class="sa-topbar">
        <div>
            <div class="fw-bold"><?= sa_h($title) ?></div>
            <div class="small text-secondary">
                Tavulani platform administration
            </div>
        </div>

        <div class="d-flex align-items-center gap-2">
            <span class="d-none d-sm-inline small text-secondary">
                <?= sa_h($name) ?>
            </span>

            <span
                class="rounded-circle bg-primary-subtle text-primary"
                style="width:38px;height:38px;display:grid;place-items:center"
            >
                <i class="bi bi-person-gear"></i>
            </span>
        </div>
    </header>

    <main class="sa-content">

        <?php if ($flash): ?>
            <div
                class="alert alert-<?= sa_h($flash['type']) ?> alert-dismissible fade show"
                role="alert"
            >
                <?= sa_h($flash['message']) ?>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="alert"
                    aria-label="Close"
                ></button>
            </div>
        <?php endif; ?>

<?php
}

function sa_render_footer(): void {
    ?>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
(() => {
    const badge = document.getElementById('saUnreadNotificationBadge');

    if (!badge) {
        return;
    }

    async function refreshUnreadNotificationCount() {
        try {
            const response = await fetch('notification_count.php', {
                method: 'GET',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json'
                }
            });

            if (!response.ok) {
                return;
            }

            const data = await response.json();

            if (
                data.success !== true ||
                !Number.isInteger(data.count) ||
                data.count < 0
            ) {
                return;
            }

            const count = data.count;

            badge.textContent = count > 99 ? '99+' : String(count);
            badge.hidden = count === 0;
            badge.setAttribute(
                'aria-label',
                count + ' unread notifications'
            );
        } catch (error) {
            // Keep the last successfully displayed count if the request fails.
        }
    }

    refreshUnreadNotificationCount();
    window.setInterval(refreshUnreadNotificationCount, 15000);
})();
</script>
<script src="<?= sa_h(rtrim(APP_URL, '/')) ?>/ai/assistant-widget.js" data-endpoint="<?= sa_h(rtrim(APP_URL, '/')) ?>/ai/assistant.php" defer></script>

</body>
</html>
<?php
}

function sa_format_date(mixed $value): string {
    if (!$value) {
        return '—';
    }

    $time = strtotime((string)$value);

    return $time
        ? date('d M Y, H:i', $time)
        : (string)$value;
}

function sa_status_badge(mixed $status): string {
    $s = strtolower((string)$status);

    $class = in_array(
        $s,
        ['active', 'approved', 'paid', 'confirmed', 'completed'],
        true
    ) ? 'success'
        : (in_array(
            $s,
            ['pending', 'invited', 'processing'],
            true
        ) ? 'warning'
        : (in_array(
            $s,
            ['suspended', 'disabled', 'cancelled', 'failed', 'rejected'],
            true
        ) ? 'danger' : 'secondary'));

    return '<span class="badge text-bg-' . $class . '">'
        . sa_h($status ?: 'Unknown')
        . '</span>';
}

function sa_render_table(PDO $pdo, string $table, int $limit = 100): void {
    if (!sa_table_exists($pdo, $table)) {
        echo '<div class="alert alert-warning mb-0">The <code>'
            . sa_h($table)
            . '</code> table was not found.</div>';
        return;
    }

    $columns = sa_columns($pdo, $table);
    $pk = sa_primary_key($pdo, $table);

    $display = array_values(array_filter(
        array_keys($columns),
        static function ($c) {
            return !in_array(
                strtolower($c),
                ['password_hash', 'password', 'reset_token', 'csrf_token'],
                true
            );
        }
    ));

    $display = array_slice($display, 0, 8);

    if (!$display) {
        echo '<p class="text-secondary">No displayable columns.</p>';
        return;
    }

    $order = $pk ? " ORDER BY `$pk` DESC" : '';

    $stmt = $pdo->query(
        "SELECT * FROM `$table`"
        . $order
        . ' LIMIT '
        . max(1, min(250, $limit))
    );

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$rows) {
        echo '<div class="text-center text-secondary py-5">No records found.</div>';
        return;
    }

    echo '<div class="table-responsive">';
    echo '<table class="table table-hover align-middle mb-0">';
    echo '<thead><tr>';

    foreach ($display as $col) {
        echo '<th>' . sa_h(str_replace('_', ' ', $col)) . '</th>';
    }

    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        echo '<tr>';

        foreach ($display as $col) {
            $val = $row[$col] ?? '';

            if (
                strtolower($col) === 'status' ||
                str_ends_with(strtolower($col), '_status')
            ) {
                echo '<td>' . sa_status_badge($val) . '</td>';
            } else {
                $value = is_scalar($val) ? (string)$val : '';

                if (strlen($value) > 80) {
                    $value = substr($value, 0, 77) . '...';
                }

                echo '<td>'
                    . sa_h($value === '' ? '—' : $value)
                    . '</td>';
            }
        }

        echo '</tr>';
    }

    echo '</tbody></table></div>';
}
