
<?php
require_once __DIR__ . '/_admin.php';

/**
 * Tavulani - Super Admin Reports & Analytics
 * Uses the existing database and discovers available columns dynamically.
 * PDF export uses the browser's Print > Save as PDF feature.
 */

function rep_table_exists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
        ");
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

function rep_columns(PDO $pdo, string $table): array
{
    if (!rep_table_exists($pdo, $table)) {
        return [];
    }

    try {
        $stmt = $pdo->prepare("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
        ");
        $stmt->execute([$table]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return [];
    }
}

function rep_has_column(PDO $pdo, string $table, string $column): bool
{
    return in_array($column, rep_columns($pdo, $table), true);
}

function rep_pick_column(PDO $pdo, string $table, array $candidates): ?string
{
    $columns = rep_columns($pdo, $table);

    foreach ($candidates as $candidate) {
        if (in_array($candidate, $columns, true)) {
            return $candidate;
        }
    }

    return null;
}

function rep_identifier(string $identifier): string
{
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $identifier)) {
        throw new RuntimeException('Invalid database identifier.');
    }

    return '`' . $identifier . '`';
}

function rep_count(PDO $pdo, string $table, ?string $column = null, $value = null): int
{
    if (!rep_table_exists($pdo, $table)) {
        return 0;
    }

    try {
        $sql = 'SELECT COUNT(*) FROM ' . rep_identifier($table);
        $params = [];

        if ($column !== null && rep_has_column($pdo, $table, $column)) {
            if ($value === null) {
                $sql .= ' WHERE ' . rep_identifier($column) . ' IS NULL';
            } else {
                $sql .= ' WHERE ' . rep_identifier($column) . ' = ?';
                $params[] = $value;
            }
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function rep_sum(PDO $pdo, string $table, string $amountColumn, ?string $statusColumn = null, ?string $statusValue = null): float
{
    if (
        !rep_table_exists($pdo, $table) ||
        !rep_has_column($pdo, $table, $amountColumn)
    ) {
        return 0;
    }

    try {
        $sql = 'SELECT COALESCE(SUM(' . rep_identifier($amountColumn) . '), 0)
                FROM ' . rep_identifier($table);
        $params = [];

        if (
            $statusColumn !== null &&
            $statusValue !== null &&
            rep_has_column($pdo, $table, $statusColumn)
        ) {
            $sql .= ' WHERE ' . rep_identifier($statusColumn) . ' = ?';
            $params[] = $statusValue;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return (float)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function rep_money(float $amount): string
{
    return 'R ' . number_format($amount, 2);
}

function rep_status_breakdown(PDO $pdo, string $table, array $candidates): array
{
    $column = rep_pick_column($pdo, $table, $candidates);

    if (!$column) {
        return [];
    }

    try {
        $sql = 'SELECT ' . rep_identifier($column) . ' AS status_value,
                       COUNT(*) AS total
                FROM ' . rep_identifier($table) . '
                GROUP BY ' . rep_identifier($column) . '
                ORDER BY total DESC';

        $stmt = $pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

function rep_monthly_trend(PDO $pdo, string $table): array
{
    $dateColumn = rep_pick_column(
        $pdo,
        $table,
        ['created_at', 'booking_date', 'payment_date', 'paid_at', 'created_on']
    );

    if (!$dateColumn || !rep_table_exists($pdo, $table)) {
        return [];
    }

    try {
        $sql = 'SELECT DATE_FORMAT(' . rep_identifier($dateColumn) . ", '%Y-%m') AS month_key,
                       COUNT(*) AS total
                FROM " . rep_identifier($table) . '
                WHERE ' . rep_identifier($dateColumn) . ' >=
                      DATE_SUB(CURDATE(), INTERVAL 11 MONTH)
                GROUP BY month_key
                ORDER BY month_key';

        $stmt = $pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

function rep_latest_records(PDO $pdo, string $table, int $limit = 10): array
{
    if (!rep_table_exists($pdo, $table)) {
        return [];
    }

    $columns = rep_columns($pdo, $table);

    if (!$columns) {
        return [];
    }

    $dateColumn = rep_pick_column(
        $pdo,
        $table,
        ['created_at', 'updated_at', 'booking_date', 'payment_date']
    );

    $idColumn = rep_pick_column($pdo, $table, ['id']);

    $orderColumn = $dateColumn ?: $idColumn;

    try {
        $sql = 'SELECT * FROM ' . rep_identifier($table);

        if ($orderColumn) {
            $sql .= ' ORDER BY ' . rep_identifier($orderColumn) . ' DESC';
        }

        $sql .= ' LIMIT ' . max(1, min(50, $limit));

        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

function rep_display_value($value): string
{
    if ($value === null || $value === '') {
        return '—';
    }

    if (is_bool($value)) {
        return $value ? 'Yes' : 'No';
    }

    return (string)$value;
}

/* -------------------------------------------------------
   SYSTEM-WIDE METRICS
------------------------------------------------------- */

$tables = [
    'users'                    => 'Users',
    'accommodations'           => 'Accommodations',
    'room_types'               => 'Room types',
    'room_inventory'           => 'Room inventory records',
    'bookings'                 => 'Bookings',
    'booking_items'            => 'Booking items',
    'payments'                 => 'Booking payments',
    'subscription_plans'       => 'Subscription plans',
    'subscriptions'            => 'Subscriptions',
    'subscription_payments'    => 'Subscription payments',
    'reviews'                  => 'Reviews',
    'notifications'            => 'Notifications',
    'audit_logs'               => 'Audit logs',
    'accommodation_staff'      => 'Accommodation staff',
    'accommodation_images'     => 'Accommodation images',
    'accommodation_photos'     => 'Accommodation photos',
    'accommodation_payment_settings' => 'Accommodation payment settings',
    'accommodation_payment_gateways' => 'Accommodation payment gateways',
];

$tableCounts = [];
$totalRecords = 0;

foreach ($tables as $table => $label) {
    if (rep_table_exists($pdo, $table)) {
        $count = rep_count($pdo, $table);
        $tableCounts[$table] = [
            'label' => $label,
            'count' => $count
        ];
        $totalRecords += $count;
    }
}

$userTotal = rep_count($pdo, 'users');
$customerTotal = rep_count($pdo, 'users', 'role', 'customer');
$ownerTotal = rep_count($pdo, 'users', 'role', 'accommodation_owner');
$staffTotal = rep_count($pdo, 'users', 'role', 'accommodation_staff');
$adminTotal = rep_count($pdo, 'users', 'role', 'super_admin');

$activeUsers = rep_count($pdo, 'users', 'status', 'active');
$pendingUsers = rep_count($pdo, 'users', 'status', 'pending');
$suspendedUsers = rep_count($pdo, 'users', 'status', 'suspended');
$disabledUsers = rep_count($pdo, 'users', 'status', 'disabled');

$accommodationTotal = rep_count($pdo, 'accommodations');
$approvedAccommodations = rep_count($pdo, 'accommodations', 'approval_status', 'approved');
$pendingAccommodations = rep_count($pdo, 'accommodations', 'approval_status', 'pending_review');
$rejectedAccommodations = rep_count($pdo, 'accommodations', 'approval_status', 'rejected');
$draftAccommodations = rep_count($pdo, 'accommodations', 'approval_status', 'draft');

$bookingTotal = rep_count($pdo, 'bookings');
$bookingStatuses = rep_status_breakdown($pdo, 'bookings', ['status', 'booking_status']);

$paymentTotal = rep_count($pdo, 'payments');
$paidPaymentCount = rep_count($pdo, 'payments', 'status', 'paid');
$pendingPaymentCount = rep_count($pdo, 'payments', 'status', 'pending');
$failedPaymentCount = rep_count($pdo, 'payments', 'status', 'failed');
$bookingRevenue = rep_sum($pdo, 'payments', 'amount', 'status', 'paid');

$planTotal = rep_count($pdo, 'subscription_plans');
$activePlans = rep_count($pdo, 'subscription_plans', 'status', 'active');
$subscriptionTotal = rep_count($pdo, 'subscriptions');
$activeSubscriptions = rep_count($pdo, 'subscriptions', 'status', 'active');
$trialSubscriptions = rep_count($pdo, 'subscriptions', 'status', 'trial');
$pendingSubscriptions = rep_count($pdo, 'subscriptions', 'status', 'pending');
$expiredSubscriptions = rep_count($pdo, 'subscriptions', 'status', 'expired');
$cancelledSubscriptions = rep_count($pdo, 'subscriptions', 'status', 'cancelled');
$suspendedSubscriptions = rep_count($pdo, 'subscriptions', 'status', 'suspended');

$subscriptionPaymentTotal = rep_count($pdo, 'subscription_payments');
$subscriptionPaidCount = rep_count($pdo, 'subscription_payments', 'status', 'paid');
$subscriptionPendingCount = rep_count($pdo, 'subscription_payments', 'status', 'pending');
$subscriptionFailedCount = rep_count($pdo, 'subscription_payments', 'status', 'failed');
$subscriptionRevenue = rep_sum(
    $pdo,
    'subscription_payments',
    'amount',
    'status',
    'paid'
);

$overdueSubscriptions = 0;

if (
    rep_table_exists($pdo, 'subscriptions') &&
    rep_has_column($pdo, 'subscriptions', 'ends_at') &&
    rep_has_column($pdo, 'subscriptions', 'status')
) {
    try {
        $stmt = $pdo->query("
            SELECT COUNT(*)
            FROM subscriptions
            WHERE ends_at IS NOT NULL
              AND ends_at < NOW()
              AND status NOT IN ('cancelled', 'suspended')
        ");
        $overdueSubscriptions = (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        $overdueSubscriptions = 0;
    }
}

$reviewTotal = rep_count($pdo, 'reviews');
$notificationTotal = rep_count($pdo, 'notifications');
$auditTotal = rep_count($pdo, 'audit_logs');

$userStatuses = rep_status_breakdown($pdo, 'users', ['status']);
$accommodationStatuses = rep_status_breakdown($pdo, 'accommodations', ['approval_status', 'status']);
$paymentStatuses = rep_status_breakdown($pdo, 'payments', ['status']);
$subscriptionStatuses = rep_status_breakdown($pdo, 'subscriptions', ['status']);

$monthlyUsers = rep_monthly_trend($pdo, 'users');
$monthlyAccommodations = rep_monthly_trend($pdo, 'accommodations');
$monthlyBookings = rep_monthly_trend($pdo, 'bookings');
$monthlyPayments = rep_monthly_trend($pdo, 'payments');

$latestBookings = rep_latest_records($pdo, 'bookings', 10);
$latestPayments = rep_latest_records($pdo, 'payments', 10);
$latestSubscriptionPayments = rep_latest_records($pdo, 'subscription_payments', 10);

$generatedAt = date('d M Y, H:i');

sa_render_header('Reports & Analytics', 'reports');
?>

<style>
.rep-wrap { color: var(--bs-body-color); }
.rep-heading { font-size: 1.65rem; font-weight: 750; letter-spacing: -.4px; }
.rep-muted { color: var(--bs-secondary-color); }
.rep-card {
    background: var(--bs-body-bg);
    border: 1px solid var(--bs-border-color);
    border-radius: 15px;
    padding: 20px;
    height: 100%;
}
.rep-card-label { font-size: .88rem; color: var(--bs-secondary-color); }
.rep-card-value { font-size: 1.75rem; font-weight: 750; margin-top: 8px; }
.rep-card-note { font-size: .8rem; color: var(--bs-secondary-color); margin-top: 5px; }
.rep-section-title { font-size: 1.08rem; font-weight: 750; margin-bottom: 16px; }
.rep-section { margin-bottom: 24px; }
.rep-table-wrap { overflow-x: auto; }
.rep-table { width: 100%; border-collapse: collapse; font-size: .9rem; }
.rep-table th, .rep-table td {
    padding: 11px 12px;
    border-bottom: 1px solid var(--bs-border-color);
    text-align: left;
    vertical-align: top;
}
.rep-table th { font-weight: 700; background: var(--bs-tertiary-bg); }
.rep-pill {
    display: inline-block;
    padding: 4px 9px;
    border-radius: 20px;
    background: var(--bs-tertiary-bg);
    font-size: .78rem;
}
.rep-bar-row {
    display: grid;
    grid-template-columns: minmax(110px, 150px) 1fr 55px;
    gap: 12px;
    align-items: center;
    margin-bottom: 13px;
    font-size: .86rem;
}
.rep-bar-track {
    background: var(--bs-tertiary-bg);
    height: 10px;
    border-radius: 20px;
    overflow: hidden;
}
.rep-bar {
    height: 100%;
    background: #198754;
    border-radius: 20px;
}
.rep-actions { display:flex; gap:10px; flex-wrap:wrap; }
.rep-actions .btn { border-radius:9px; }
.rep-print-only { display:none; }

@media print {
    @page { size: A4 portrait; margin: 12mm; }
    body { background:#fff !important; color:#111 !important; font-size:10pt; }
    body * { visibility:hidden !important; }
    #report-print-area, #report-print-area * { visibility:visible !important; }
    #report-print-area {
        position:absolute !important;
        left:0 !important;
        top:0 !important;
        width:100% !important;
        margin:0 !important;
        padding:0 !important;
    }
    .rep-no-print, .rep-no-print * { display:none !important; }
    .rep-print-only { display:block !important; }
    .rep-card, .sa-card {
        background:#fff !important;
        color:#111 !important;
        border:1px solid #ccc !important;
        box-shadow:none !important;
        break-inside:avoid;
        padding:12px !important;
    }
    .rep-card-value { font-size:17pt !important; }
    .rep-table th { background:#eee !important; color:#111 !important; }
    .rep-table th, .rep-table td { padding:6px !important; }
    .rep-section { break-inside:avoid; margin-bottom:15px !important; }
    .rep-bar-track { border:1px solid #bbb; }
    .rep-bar { background:#777 !important; }
    a { color:#111 !important; text-decoration:none !important; }
}
</style>

<div class="rep-wrap" id="report-print-area">

    <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4">
        <div>
            <div class="rep-heading">Reports &amp; Analytics</div>
            <div class="rep-muted">Tavulani platform performance, bookings, payments and subscriptions.</div>
            <div class="rep-muted small mt-1">Generated: <?=sa_h($generatedAt)?></div>
        </div>

        <div class="rep-actions rep-no-print">
            <button type="button" class="btn btn-success" onclick="window.print()">
                <i class="bi bi-file-earmark-pdf me-1"></i> Export / Save as PDF
            </button>
            <button type="button" class="btn btn-outline-secondary" onclick="window.location.reload()">
                <i class="bi bi-arrow-clockwise me-1"></i> Refresh
            </button>
        </div>
    </div>

    <div class="rep-print-only mb-3">
        <h2>Tavulani Platform Report</h2>
        <p>Generated: <?=sa_h($generatedAt)?></p>
    </div>

    <!-- OVERALL PLATFORM -->
    <section class="rep-section">
        <div class="rep-section-title">Platform overview</div>
        <div class="row g-3">
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="rep-card">
                    <div class="rep-card-label">Registered users</div>
                    <div class="rep-card-value"><?=number_format($userTotal)?></div>
                    <div class="rep-card-note"><?=number_format($activeUsers)?> active accounts</div>
                </div>
            </div>
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="rep-card">
                    <div class="rep-card-label">Accommodations</div>
                    <div class="rep-card-value"><?=number_format($accommodationTotal)?></div>
                    <div class="rep-card-note"><?=number_format($approvedAccommodations)?> approved</div>
                </div>
            </div>
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="rep-card">
                    <div class="rep-card-label">Total bookings</div>
                    <div class="rep-card-value"><?=number_format($bookingTotal)?></div>
                    <div class="rep-card-note">All recorded bookings</div>
                </div>
            </div>
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="rep-card">
                    <div class="rep-card-label">Total reviews</div>
                    <div class="rep-card-value"><?=number_format($reviewTotal)?></div>
                    <div class="rep-card-note">Reviews recorded on the platform</div>
                </div>
            </div>
        </div>
    </section>

    <!-- FINANCIAL SUMMARY -->
    <section class="rep-section">
        <div class="rep-section-title">Financial summary</div>
        <div class="row g-3">
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="rep-card">
                    <div class="rep-card-label">Booking payment revenue</div>
                    <div class="rep-card-value"><?=sa_h(rep_money($bookingRevenue))?></div>
                    <div class="rep-card-note">Sum of booking payments marked paid</div>
                </div>
            </div>
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="rep-card">
                    <div class="rep-card-label">Subscription revenue</div>
                    <div class="rep-card-value"><?=sa_h(rep_money($subscriptionRevenue))?></div>
                    <div class="rep-card-note">Sum of subscription payments marked paid</div>
                </div>
            </div>
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="rep-card">
                    <div class="rep-card-label">Paid booking transactions</div>
                    <div class="rep-card-value"><?=number_format($paidPaymentCount)?></div>
                    <div class="rep-card-note">Payment records with paid status</div>
                </div>
            </div>
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="rep-card">
                    <div class="rep-card-label">Paid subscription transactions</div>
                    <div class="rep-card-value"><?=number_format($subscriptionPaidCount)?></div>
                    <div class="rep-card-note">Subscription payment records marked paid</div>
                </div>
            </div>
        </div>
        <p class="small rep-muted mt-2 mb-0">
            These are recorded payment totals, not necessarily the platform's profit or commission.
            Refunds and gateway fees are not deducted here.
        </p>
    </section>

    <!-- USERS -->
    <section class="rep-section">
        <div class="rep-section-title">User accounts</div>
        <div class="row g-3">
            <div class="col-12 col-lg-6">
                <div class="rep-card">
                    <div class="rep-section-title">Users by role</div>
                    <?php
                    $roleStats = [
                        'Customers' => $customerTotal,
                        'Accommodation owners' => $ownerTotal,
                        'Accommodation staff' => $staffTotal,
                        'Super admins' => $adminTotal
                    ];
                    $roleMax = max(1, max($roleStats));
                    foreach ($roleStats as $label => $value):
                    ?>
                        <div class="rep-bar-row">
                            <span><?=sa_h($label)?></span>
                            <div class="rep-bar-track">
                                <div class="rep-bar" style="width:<?=min(100, ($value / $roleMax) * 100)?>%"></div>
                            </div>
                            <strong><?=number_format($value)?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="col-12 col-lg-6">
                <div class="rep-card">
                    <div class="rep-section-title">Users by account status</div>
                    <?php
                    $userStatList = [
                        'Active' => $activeUsers,
                        'Pending' => $pendingUsers,
                        'Suspended' => $suspendedUsers,
                        'Disabled' => $disabledUsers
                    ];
                    $userStatusMax = max(1, max($userStatList));
                    foreach ($userStatList as $label => $value):
                    ?>
                        <div class="rep-bar-row">
                            <span><?=sa_h($label)?></span>
                            <div class="rep-bar-track">
                                <div class="rep-bar" style="width:<?=min(100, ($value / $userStatusMax) * 100)?>%"></div>
                            </div>
                            <strong><?=number_format($value)?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- ACCOMMODATIONS -->
    <section class="rep-section">
        <div class="rep-section-title">Accommodation management</div>
        <div class="row g-3">
            <?php
            $accommodationStats = [
                ['Total accommodations', $accommodationTotal],
                ['Approved', $approvedAccommodations],
                ['Pending review', $pendingAccommodations],
                ['Rejected', $rejectedAccommodations],
                ['Draft', $draftAccommodations],
                ['Room types', rep_count($pdo, 'room_types')],
                ['Room inventory records', rep_count($pdo, 'room_inventory')],
                ['Accommodation staff', rep_count($pdo, 'accommodation_staff')]
            ];
            foreach ($accommodationStats as [$label, $value]):
            ?>
                <div class="col-6 col-md-4 col-xl-3">
                    <div class="rep-card">
                        <div class="rep-card-label"><?=sa_h($label)?></div>
                        <div class="rep-card-value"><?=number_format($value)?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- BOOKINGS -->
    <section class="rep-section">
        <div class="rep-section-title">Booking statistics</div>
        <div class="rep-card">
            <?php if ($bookingStatuses): ?>
                <div class="rep-table-wrap">
                    <table class="rep-table">
                        <thead>
                            <tr><th>Booking status</th><th>Total</th><th>Share of all listed statuses</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($bookingStatuses as $item):
                                $statusTotal = (int)$item['total'];
                                $share = $bookingTotal > 0 ? ($statusTotal / $bookingTotal) * 100 : 0;
                            ?>
                                <tr>
                                    <td><span class="rep-pill"><?=sa_h(ucwords(str_replace('_', ' ', (string)($item['status_value'] ?? 'Unknown'))))?></span></td>
                                    <td><?=number_format($statusTotal)?></td>
                                    <td><?=number_format($share, 1)?>%</td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="rep-muted mb-0">Booking status information is not available in the current database schema.</p>
            <?php endif; ?>
        </div>
    </section>

    <!-- PAYMENTS -->
    <section class="rep-section">
        <div class="rep-section-title">Booking payments</div>
        <div class="row g-3 mb-3">
            <div class="col-6 col-xl-3"><div class="rep-card"><div class="rep-card-label">Payment records</div><div class="rep-card-value"><?=number_format($paymentTotal)?></div></div></div>
            <div class="col-6 col-xl-3"><div class="rep-card"><div class="rep-card-label">Paid</div><div class="rep-card-value"><?=number_format($paidPaymentCount)?></div></div></div>
            <div class="col-6 col-xl-3"><div class="rep-card"><div class="rep-card-label">Pending</div><div class="rep-card-value"><?=number_format($pendingPaymentCount)?></div></div></div>
            <div class="col-6 col-xl-3"><div class="rep-card"><div class="rep-card-label">Failed</div><div class="rep-card-value"><?=number_format($failedPaymentCount)?></div></div></div>
        </div>

        <div class="rep-card">
            <div class="rep-section-title">Payment status breakdown</div>
            <?php if ($paymentStatuses): ?>
                <div class="rep-table-wrap">
                    <table class="rep-table">
                        <thead><tr><th>Status</th><th>Number of records</th></tr></thead>
                        <tbody>
                        <?php foreach ($paymentStatuses as $item): ?>
                            <tr>
                                <td><?=sa_h(ucwords(str_replace('_', ' ', (string)($item['status_value'] ?? 'Unknown'))))?></td>
                                <td><?=number_format((int)$item['total'])?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="rep-muted mb-0">Payment status data is not available.</p>
            <?php endif; ?>
        </div>
    </section>

    <!-- SUBSCRIPTIONS -->
    <section class="rep-section">
        <div class="rep-section-title">Subscription management</div>
        <div class="row g-3 mb-3">
            <?php
            $subscriptionStats = [
                ['Available plans', $planTotal],
                ['Active plans', $activePlans],
                ['Total subscriptions', $subscriptionTotal],
                ['Active subscriptions', $activeSubscriptions],
                ['Trial subscriptions', $trialSubscriptions],
                ['Pending subscriptions', $pendingSubscriptions],
                ['Expired subscriptions', $expiredSubscriptions],
                ['Cancelled subscriptions', $cancelledSubscriptions],
                ['Suspended subscriptions', $suspendedSubscriptions],
                ['Overdue end dates', $overdueSubscriptions]
            ];
            foreach ($subscriptionStats as [$label, $value]):
            ?>
                <div class="col-6 col-md-4 col-xl-3">
                    <div class="rep-card">
                        <div class="rep-card-label"><?=sa_h($label)?></div>
                        <div class="rep-card-value"><?=number_format($value)?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="row g-3">
            <div class="col-12 col-lg-6">
                <div class="rep-card">
                    <div class="rep-section-title">Subscription payment records</div>
                    <div class="rep-table-wrap">
                        <table class="rep-table">
                            <tbody>
                                <tr><th>Total records</th><td><?=number_format($subscriptionPaymentTotal)?></td></tr>
                                <tr><th>Paid</th><td><?=number_format($subscriptionPaidCount)?></td></tr>
                                <tr><th>Pending</th><td><?=number_format($subscriptionPendingCount)?></td></tr>
                                <tr><th>Failed</th><td><?=number_format($subscriptionFailedCount)?></td></tr>
                                <tr><th>Recorded subscription revenue</th><td><?=sa_h(rep_money($subscriptionRevenue))?></td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-6">
                <div class="rep-card">
                    <div class="rep-section-title">Subscription status breakdown</div>
                    <?php if ($subscriptionStatuses): ?>
                        <div class="rep-table-wrap">
                            <table class="rep-table">
                                <thead><tr><th>Status</th><th>Total</th></tr></thead>
                                <tbody>
                                <?php foreach ($subscriptionStatuses as $item): ?>
                                    <tr>
                                        <td><?=sa_h(ucwords(str_replace('_', ' ', (string)($item['status_value'] ?? 'Unknown'))))?></td>
                                        <td><?=number_format((int)$item['total'])?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <p class="rep-muted mb-0">Subscription status data is not available.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- OTHER SYSTEM RECORDS -->
    <section class="rep-section">
        <div class="rep-section-title">Other system activity</div>
        <div class="row g-3">
            <?php
            $otherStats = [
                ['Reviews', $reviewTotal],
                ['Notifications', $notificationTotal],
                ['Audit log entries', $auditTotal],
                ['Booking line items', rep_count($pdo, 'booking_items')],
                ['Accommodation images', rep_count($pdo, 'accommodation_images')],
                ['Accommodation photos', rep_count($pdo, 'accommodation_photos')]
            ];
            foreach ($otherStats as [$label, $value]):
            ?>
                <div class="col-6 col-md-4 col-xl-2">
                    <div class="rep-card">
                        <div class="rep-card-label"><?=sa_h($label)?></div>
                        <div class="rep-card-value"><?=number_format($value)?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- MONTHLY TRENDS -->
    <section class="rep-section">
        <div class="rep-section-title">Monthly activity — last 12 months</div>
        <div class="row g-3">
            <?php
            $trendSets = [
                ['New users', $monthlyUsers],
                ['New accommodations', $monthlyAccommodations],
                ['Bookings created', $monthlyBookings],
                ['Payment records created', $monthlyPayments]
            ];
            foreach ($trendSets as [$title, $trend]):
            ?>
                <div class="col-12 col-lg-6">
                    <div class="rep-card">
                        <div class="rep-section-title"><?=sa_h($title)?></div>
                        <?php if ($trend):
                            $trendMax = 1;
                            foreach ($trend as $trendItem) {
                                $trendMax = max($trendMax, (int)$trendItem['total']);
                            }
                        ?>
                            <?php foreach ($trend as $trendItem):
                                $monthLabel = date('M Y', strtotime($trendItem['month_key'] . '-01'));
                                $trendCount = (int)$trendItem['total'];
                            ?>
                                <div class="rep-bar-row">
                                    <span><?=sa_h($monthLabel)?></span>
                                    <div class="rep-bar-track">
                                        <div class="rep-bar" style="width:<?=min(100, ($trendCount / $trendMax) * 100)?>%"></div>
                                    </div>
                                    <strong><?=number_format($trendCount)?></strong>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p class="rep-muted mb-0">No compatible date column or records were found for this trend.</p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- DATABASE TABLE COUNTS -->
    <section class="rep-section">
        <div class="rep-section-title">Database table statistics</div>
        <div class="rep-card">
            <div class="d-flex justify-content-between flex-wrap gap-2 mb-3">
                <div class="rep-muted">Counts of records in available system tables.</div>
                <div><strong><?=number_format($totalRecords)?></strong> total records across listed tables</div>
            </div>
            <div class="rep-table-wrap">
                <table class="rep-table">
                    <thead><tr><th>Database table</th><th>Description</th><th>Record count</th></tr></thead>
                    <tbody>
                    <?php if ($tableCounts): ?>
                        <?php foreach ($tableCounts as $table => $details): ?>
                            <tr>
                                <td><code><?=sa_h($table)?></code></td>
                                <td><?=sa_h($details['label'])?></td>
                                <td><?=number_format((int)$details['count'])?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="3">No known tables were found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="small rep-muted mt-3 mb-0">
                The combined record count adds rows from different tables, so related records are counted separately.
                It is not a count of unique people or businesses.
            </p>
        </div>
    </section>

    <!-- LATEST BOOKINGS -->
    <section class="rep-section">
        <div class="rep-section-title">Latest booking records</div>
        <div class="rep-card">
            <?php if ($latestBookings): ?>
                <div class="rep-table-wrap">
                    <table class="rep-table">
                        <thead><tr>
                            <?php
                            $bookingColumns = array_keys($latestBookings[0]);
                            $preferredBookingColumns = [
                                'id', 'booking_reference', 'accommodation_id',
                                'customer_user_id', 'status', 'total_amount',
                                'currency', 'created_at'
                            ];
                            $shownBookingColumns = array_values(array_intersect($preferredBookingColumns, $bookingColumns));
                            if (!$shownBookingColumns) {
                                $shownBookingColumns = array_slice($bookingColumns, 0, 6);
                            }
                            foreach ($shownBookingColumns as $column):
                            ?>
                                <th><?=sa_h(ucwords(str_replace('_', ' ', $column)))?></th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($latestBookings as $booking): ?>
                            <tr>
                                <?php foreach ($shownBookingColumns as $column): ?>
                                    <td><?=sa_h(rep_display_value($booking[$column] ?? null))?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="rep-muted mb-0">No booking records are available.</p>
            <?php endif; ?>
        </div>
    </section>

    <!-- LATEST BOOKING PAYMENTS -->
    <section class="rep-section">
        <div class="rep-section-title">Latest booking payment records</div>
        <div class="rep-card">
            <?php if ($latestPayments): ?>
                <div class="rep-table-wrap">
                    <table class="rep-table">
                        <thead><tr>
                            <?php
                            $paymentColumns = array_keys($latestPayments[0]);
                            $preferredPaymentColumns = [
                                'id', 'booking_id', 'provider', 'payment_method',
                                'amount', 'currency', 'status', 'paid_at', 'created_at'
                            ];
                            $shownPaymentColumns = array_values(array_intersect($preferredPaymentColumns, $paymentColumns));
                            if (!$shownPaymentColumns) {
                                $shownPaymentColumns = array_slice($paymentColumns, 0, 6);
                            }
                            foreach ($shownPaymentColumns as $column):
                            ?>
                                <th><?=sa_h(ucwords(str_replace('_', ' ', $column)))?></th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($latestPayments as $payment): ?>
                            <tr>
                                <?php foreach ($shownPaymentColumns as $column): ?>
                                    <td><?=sa_h(rep_display_value($payment[$column] ?? null))?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="rep-muted mb-0">No booking payment records are available.</p>
            <?php endif; ?>
        </div>
    </section>

    <!-- LATEST SUBSCRIPTION PAYMENTS -->
    <section class="rep-section">
        <div class="rep-section-title">Latest subscription payment records</div>
        <div class="rep-card">
            <?php if ($latestSubscriptionPayments): ?>
                <div class="rep-table-wrap">
                    <table class="rep-table">
                        <thead><tr>
                            <?php
                            $subPaymentColumns = array_keys($latestSubscriptionPayments[0]);
                            $preferredSubPaymentColumns = [
                                'id', 'subscription_id', 'amount', 'currency',
                                'payment_method', 'payment_reference', 'status',
                                'payment_date', 'period_start', 'period_end', 'created_at'
                            ];
                            $shownSubPaymentColumns = array_values(array_intersect($preferredSubPaymentColumns, $subPaymentColumns));
                            if (!$shownSubPaymentColumns) {
                                $shownSubPaymentColumns = array_slice($subPaymentColumns, 0, 6);
                            }
                            foreach ($shownSubPaymentColumns as $column):
                            ?>
                                <th><?=sa_h(ucwords(str_replace('_', ' ', $column)))?></th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($latestSubscriptionPayments as $payment): ?>
                            <tr>
                                <?php foreach ($shownSubPaymentColumns as $column): ?>
                                    <td><?=sa_h(rep_display_value($payment[$column] ?? null))?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="rep-muted mb-0">No subscription payment records are available.</p>
            <?php endif; ?>
        </div>
    </section>

    <div class="rep-print-only small mt-4">
        <hr>
        <p>Tavulani platform report. Figures are calculated from records currently stored in the database.</p>
    </div>

</div>

<script>
window.addEventListener('beforeprint', function () {
    document.title = 'Tavulani - Platform Reports';
});
</script>

<?php sa_render_footer(); ?>
