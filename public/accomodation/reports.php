<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/includes/permissions.php';

if (
    empty($_SESSION['user_id']) ||
    !in_array($_SESSION['user_role'] ?? '', ['accommodation_owner', 'accommodation_staff'], true)
) {
    header('Location: ../customer/login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$userRole = (string) $_SESSION['user_role'];
$userName = (string) ($_SESSION['user_name'] ?? 'Accommodation User');

function reports_h(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function reports_money(mixed $amount, string $currency = 'ZAR'): string
{
    return reports_h($currency) . ' ' . number_format((float) $amount, 2);
}

function reports_status_class(string $status): string
{
    return match ($status) {
        'confirmed', 'checked_in', 'completed', 'paid', 'active' => 'success',
        'pending_accommodation_approval', 'awaiting_payment', 'pending' => 'warning',
        'cancelled', 'rejected', 'expired', 'no_show', 'failed' => 'danger',
        'refunded', 'partially_refunded' => 'info',
        default => 'secondary',
    };
}

/* Load properties this user owns or is actively assigned to. */
$propertyStmt = $pdo->prepare("
    SELECT DISTINCT a.id, a.name, a.city, a.province, a.country
    FROM accommodations a
    WHERE a.owner_user_id = :owner_id
       OR EXISTS (
            SELECT 1 FROM accommodation_staff s
            WHERE s.accommodation_id = a.id
              AND s.user_id = :staff_id
              AND s.status = 'active'
       )
    ORDER BY a.name ASC
");
$propertyStmt->execute(['owner_id' => $userId, 'staff_id' => $userId]);
$properties = $propertyStmt->fetchAll(PDO::FETCH_ASSOC);

if (!$properties) {
    http_response_code(403);
    exit('No accommodation is linked to your account.');
}

$allowedIds = array_map(static fn(array $p): int => (int) $p['id'], $properties);
$requestedPropertyId = filter_input(INPUT_GET, 'property_id', FILTER_VALIDATE_INT);
$propertyId = ($requestedPropertyId && in_array((int) $requestedPropertyId, $allowedIds, true))
    ? (int) $requestedPropertyId
    : $allowedIds[0];

$selectedProperty = null;
foreach ($properties as $property) {
    if ((int) $property['id'] === $propertyId) {
        $selectedProperty = $property;
        break;
    }
}
if (!$selectedProperty) {
    http_response_code(403);
    exit('You are not authorised to access this accommodation.');
}

accommodation_require_permission($pdo, $userId, $userRole, $propertyId, 'reports.view');

$today = new DateTimeImmutable('today');
$defaultStart = $today->modify('first day of this month')->format('Y-m-d');
$defaultEnd = $today->format('Y-m-d');
$startDate = (string) ($_GET['start_date'] ?? $defaultStart);
$endDate = (string) ($_GET['end_date'] ?? $defaultEnd);
$datePattern = '/^\d{4}-\d{2}-\d{2}$/';
if (!preg_match($datePattern, $startDate) || !DateTimeImmutable::createFromFormat('!Y-m-d', $startDate)) {
    $startDate = $defaultStart;
}
if (!preg_match($datePattern, $endDate) || !DateTimeImmutable::createFromFormat('!Y-m-d', $endDate)) {
    $endDate = $defaultEnd;
}
if ($startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}
$startDateTime = $startDate . ' 00:00:00';
$endExclusive = (new DateTimeImmutable($endDate))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

/* Booking KPIs for bookings created in the selected period. */
$statsStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_bookings,
        COALESCE(SUM(CASE WHEN status IN ('confirmed','checked_in') THEN 1 ELSE 0 END), 0) AS confirmed_bookings,
        COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) AS completed_bookings,
        COALESCE(SUM(CASE WHEN status IN ('cancelled','rejected','expired','no_show') THEN 1 ELSE 0 END), 0) AS cancelled_bookings,
        COALESCE(SUM(CASE WHEN status IN ('pending_accommodation_approval','awaiting_payment') THEN 1 ELSE 0 END), 0) AS pending_bookings,
        COALESCE(SUM(total_amount), 0) AS booking_value
    FROM bookings
    WHERE accommodation_id = :accommodation_id
      AND created_at >= :start_date
      AND created_at < :end_date
");
$statsStmt->execute([
    'accommodation_id' => $propertyId,
    'start_date' => $startDateTime,
    'end_date' => $endExclusive,
]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

/* Revenue is based on recorded successful payments for bookings created in this period. */
$revenueStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(p.amount - COALESCE(p.refunded_amount, 0)), 0) AS net_revenue,
        COUNT(*) AS successful_payment_count
    FROM payments p
    INNER JOIN bookings b ON b.id = p.booking_id
    WHERE b.accommodation_id = :accommodation_id
      AND b.created_at >= :start_date
      AND b.created_at < :end_date
      AND p.status IN ('paid', 'partially_refunded')
");
$revenueStmt->execute([
    'accommodation_id' => $propertyId,
    'start_date' => $startDateTime,
    'end_date' => $endExclusive,
]);
$revenue = $revenueStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$statusStmt = $pdo->prepare("
    SELECT status, COUNT(*) AS total
    FROM bookings
    WHERE accommodation_id = :accommodation_id
      AND created_at >= :start_date
      AND created_at < :end_date
    GROUP BY status
    ORDER BY total DESC, status ASC
");
$statusStmt->execute([
    'accommodation_id' => $propertyId,
    'start_date' => $startDateTime,
    'end_date' => $endExclusive,
]);
$statusRows = $statusStmt->fetchAll(PDO::FETCH_ASSOC);

$bookingStmt = $pdo->prepare("
    SELECT b.id, b.booking_reference, b.check_in, b.check_out,
           b.total_amount, b.currency, b.status, b.created_at,
           u.full_name AS customer_name,
           (SELECT p.status FROM payments p WHERE p.booking_id = b.id ORDER BY p.id DESC LIMIT 1) AS payment_status
    FROM bookings b
    INNER JOIN users u ON u.id = b.customer_user_id
    WHERE b.accommodation_id = :accommodation_id
      AND b.created_at >= :start_date
      AND b.created_at < :end_date
    ORDER BY b.created_at DESC
    LIMIT 200
");
$bookingStmt->execute([
    'accommodation_id' => $propertyId,
    'start_date' => $startDateTime,
    'end_date' => $endExclusive,
]);
$bookings = $bookingStmt->fetchAll(PDO::FETCH_ASSOC);

/* Export the filtered booking report as CSV. */
if (($_GET['export'] ?? '') === 'csv') {
    $filename = 'accommodation-report-' . $propertyId . '-' . $startDate . '-to-' . $endDate . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $output = fopen('php://output', 'w');
    if ($output !== false) {
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['Booking reference', 'Guest', 'Check-in', 'Check-out', 'Booking value', 'Currency', 'Booking status', 'Payment status', 'Created at']);
        foreach ($bookings as $booking) {
            fputcsv($output, [
                $booking['booking_reference'], $booking['customer_name'],
                $booking['check_in'], $booking['check_out'], $booking['total_amount'],
                $booking['currency'], $booking['status'], $booking['payment_status'] ?? 'Not recorded',
                $booking['created_at'],
            ]);
        }
        fclose($output);
    }
    exit;
}

$totalBookings = (int) ($stats['total_bookings'] ?? 0);
$maxStatusCount = 1;
foreach ($statusRows as $row) {
    $maxStatusCount = max($maxStatusCount, (int) $row['total']);
}
$propertyLocation = implode(', ', array_filter([
    $selectedProperty['city'] ?? '',
    $selectedProperty['province'] ?? '',
    $selectedProperty['country'] ?? '',
]));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reports | Tavulani Accommodation</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        :root{--primary:#176b55;--primary-dark:#105441;--sidebar:#153d35;--page:#f4f7f6;--border:#e5ebe8;--muted:#77847f}
        *{box-sizing:border-box}body{margin:0;background:var(--page);color:#263630;font-family:"Segoe UI",Arial,sans-serif}
        .sidebar{position:fixed;inset:0 auto 0 0;width:255px;overflow-y:auto;padding:25px 16px;background:var(--sidebar);color:#fff;z-index:1030}
        .brand{display:flex;gap:11px;align-items:center;padding:0 9px 27px;color:#fff;text-decoration:none;font-size:21px;font-weight:750}
        .brand-icon{display:grid;place-items:center;width:42px;height:42px;border-radius:12px;background:#ffffff1c;font-size:22px}
        .nav-heading{margin:17px 10px 9px;color:#a8c1b8;font-size:10px;font-weight:700;letter-spacing:1.3px;text-transform:uppercase}
        .side-link{display:flex;align-items:center;gap:12px;margin:3px 0;padding:11px 12px;border-radius:9px;color:#d4e2dc;text-decoration:none;transition:.15s ease}
        .side-link i{width:19px;font-size:17px}.side-link:hover,.side-link.active{background:#ffffff19;color:#fff}.side-link.active{box-shadow:inset 3px 0 #75d3aa}
        .main{min-height:100vh;margin-left:255px}.topbar{display:flex;justify-content:space-between;align-items:center;gap:18px;padding:17px 30px;background:#fff;border-bottom:1px solid var(--border)}
        .content{padding:30px}.muted{color:var(--muted)}.panel,.stat-card{background:#fff;border:1px solid var(--border);border-radius:14px;box-shadow:0 3px 14px #203a3010}
        .panel{padding:22px}.stat-card{height:100%;padding:20px}.stat-label{font-size:13px;color:var(--muted)}.stat-value{font-size:27px;font-weight:750;letter-spacing:-.5px;margin-top:6px}
        .stat-icon{display:grid;place-items:center;width:43px;height:43px;border-radius:12px;background:#e9f5ef;color:var(--primary);font-size:19px}
        .form-control,.form-select{min-height:42px;border-color:#dce5e0}.btn-primary-custom{background:var(--primary);border-color:var(--primary);color:#fff}.btn-primary-custom:hover{background:var(--primary-dark);border-color:var(--primary-dark);color:#fff}
        .section-title{font-size:17px;font-weight:750}.table thead th{font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:#687871;background:#f7faf8;white-space:nowrap;border-bottom:1px solid var(--border)}.table td,.table th{padding:13px 14px;vertical-align:middle}
        .status-pill{display:inline-block;padding:5px 9px;border-radius:30px;font-size:11px;font-weight:700;white-space:nowrap}.status-success{background:#dff5e8;color:#176b43}.status-warning{background:#fff0c2;color:#795b00}.status-danger{background:#f8d7da;color:#842029}.status-info{background:#d9eef9;color:#145a76}.status-secondary{background:#edf0ef;color:#59645f}
        .status-row{display:grid;grid-template-columns:minmax(120px,1fr) 2fr 38px;align-items:center;gap:12px;margin:17px 0}.status-bar{height:9px;background:#edf2ef;border-radius:30px;overflow:hidden}.status-bar span{display:block;height:100%;background:var(--primary);border-radius:30px}
        .mobile-menu-button{display:none;border:1px solid var(--border);background:#fff;border-radius:8px;padding:6px 10px;font-size:21px}.sidebar-backdrop{display:none}
        @media(max-width:991px){.sidebar{transform:translateX(-100%);transition:transform .2s}.sidebar.open{transform:translateX(0)}.main{margin-left:0}.mobile-menu-button{display:inline-flex}.topbar{padding:15px 18px}.content{padding:20px}.sidebar-backdrop.show{display:block;position:fixed;inset:0;background:#0008;z-index:1020}}
        @media(max-width:575px){.content{padding:14px}.panel{padding:16px}.stat-card{padding:15px}.stat-value{font-size:23px}.status-row{grid-template-columns:105px 1fr 30px;gap:8px}}
        @media print{.sidebar,.topbar,.filter-panel,.no-print{display:none!important}.main{margin:0}.content{padding:0}.panel,.stat-card{box-shadow:none;break-inside:avoid}body{background:#fff}}
    </style>
</head>
<body>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<aside class="sidebar" id="sidebar">
    <a class="brand" href="dashboard.php?property_id=<?= $propertyId ?>">
        <span class="brand-icon"><i class="bi bi-buildings"></i></span>
        <span>Tavulani<small class="d-block fw-normal" style="font-size:11px;color:#b8d0c6">Property Management</small></span>
    </a>
    <nav class="sidebar-nav">
        <div class="nav-heading">Workspace</div>
        <a class="side-link" href="dashboard.php?property_id=<?= $propertyId ?>"><i class="bi bi-grid-1x2"></i> Dashboard</a>
        <a class="side-link" href="accommodations.php?property_id=<?= $propertyId ?>"><i class="bi bi-building"></i> Property Details</a>
        <a class="side-link" href="rooms.php?property_id=<?= $propertyId ?>"><i class="bi bi-door-closed"></i> Rooms &amp; Room Types</a>
        <a class="side-link" href="availability.php?property_id=<?= $propertyId ?>"><i class="bi bi-calendar3"></i> Availability Calendar</a>
        <div class="nav-heading">Reservations</div>
        <a class="side-link" href="bookings.php?property_id=<?= $propertyId ?>"><i class="bi bi-calendar-check"></i> Manage Bookings</a>
        <a class="side-link" href="payments.php?property_id=<?= $propertyId ?>"><i class="bi bi-credit-card"></i> Payments &amp; Revenue</a>
        <div class="nav-heading">Business</div>
        <a class="side-link" href="gallery.php?property_id=<?= $propertyId ?>"><i class="bi bi-images"></i> Property Photos</a>
        <a class="side-link" href="staff.php?property_id=<?= $propertyId ?>"><i class="bi bi-people"></i> Staff Management</a>
        <a class="side-link active" aria-current="page" href="reports.php?property_id=<?= $propertyId ?>"><i class="bi bi-bar-chart"></i> Reports</a>
        <a class="side-link" href="settings.php?property_id=<?= $propertyId ?>"><i class="bi bi-gear"></i> Settings</a>
        <div class="nav-heading">Account</div>
        <a class="side-link" href="../customer/logout.php"><i class="bi bi-box-arrow-left"></i> Sign Out</a>
    </nav>
</aside>

<main class="main">
    <header class="topbar">
        <div class="d-flex align-items-center gap-3">
            <button type="button" class="mobile-menu-button" id="mobileMenuButton" aria-label="Open navigation"><i class="bi bi-list"></i></button>
            <div><div class="fw-bold">Reports &amp; Analytics</div><div class="small muted">Booking performance and recorded revenue</div></div>
        </div>
        <form method="get" action="reports.php" class="d-flex align-items-center gap-2">
            <label for="top_property_id" class="visually-hidden">Current accommodation</label>
            <select class="form-select form-select-sm" name="property_id" id="top_property_id" onchange="this.form.submit()" style="max-width:230px">
                <?php foreach ($properties as $item): ?><option value="<?= (int) $item['id'] ?>" <?= (int) $item['id'] === $propertyId ? 'selected' : '' ?>><?= reports_h($item['name']) ?></option><?php endforeach; ?>
            </select>
        </form>
    </header>

    <div class="content">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
            <div><div class="small text-uppercase fw-semibold muted mb-1" style="letter-spacing:1.2px">Accommodation overview</div><h1 class="h3 fw-bold mb-1">Reports</h1><div class="muted"><?= reports_h($selectedProperty['name']) ?><?= $propertyLocation !== '' ? ' · ' . reports_h($propertyLocation) : '' ?></div></div>
            <div class="d-flex flex-wrap gap-2 no-print"><button type="button" class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer me-1"></i> Print</button><a class="btn btn-primary-custom" href="reports.php?property_id=<?= $propertyId ?>&amp;start_date=<?= reports_h($startDate) ?>&amp;end_date=<?= reports_h($endDate) ?>&amp;export=csv"><i class="bi bi-download me-1"></i> Export CSV</a></div>
        </div>

        <section class="panel filter-panel mb-4">
            <form method="get" class="row g-3 align-items-end">
                <input type="hidden" name="property_id" value="<?= $propertyId ?>">
                <div class="col-12 col-md-4"><label class="form-label fw-semibold small" for="start_date">From date</label><input class="form-control" type="date" id="start_date" name="start_date" value="<?= reports_h($startDate) ?>" required></div>
                <div class="col-12 col-md-4"><label class="form-label fw-semibold small" for="end_date">To date</label><input class="form-control" type="date" id="end_date" name="end_date" value="<?= reports_h($endDate) ?>" required></div>
                <div class="col-12 col-md-4 d-flex gap-2"><button class="btn btn-primary-custom flex-grow-1" type="submit"><i class="bi bi-funnel me-1"></i> Apply filters</button><a class="btn btn-outline-secondary" href="reports.php?property_id=<?= $propertyId ?>" title="Reset dates"><i class="bi bi-arrow-counterclockwise"></i></a></div>
            </form>
            <div class="small muted mt-3"><i class="bi bi-info-circle me-1"></i>Bookings are grouped by the date they were created. Revenue reflects recorded paid or partially refunded payments linked to those bookings.</div>
        </section>

        <section class="row g-3 mb-4" aria-label="Report summary">
            <div class="col-12 col-sm-6 col-xl-3"><div class="stat-card"><div class="d-flex justify-content-between align-items-start"><div class="stat-label">Total bookings</div><span class="stat-icon"><i class="bi bi-calendar2-check"></i></span></div><div class="stat-value"><?= number_format($totalBookings) ?></div><div class="small muted mt-1">Created in selected period</div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="stat-card"><div class="d-flex justify-content-between align-items-start"><div class="stat-label">Recorded net revenue</div><span class="stat-icon"><i class="bi bi-cash-stack"></i></span></div><div class="stat-value" style="font-size:22px"><?= reports_money($revenue['net_revenue'] ?? 0) ?></div><div class="small muted mt-1"><?= (int) ($revenue['successful_payment_count'] ?? 0) ?> successful payment record(s)</div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="stat-card"><div class="d-flex justify-content-between align-items-start"><div class="stat-label">Confirmed / checked in</div><span class="stat-icon"><i class="bi bi-check2-circle"></i></span></div><div class="stat-value text-success"><?= number_format((int) ($stats['confirmed_bookings'] ?? 0)) ?></div><div class="small muted mt-1">Currently confirmed or checked in</div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="stat-card"><div class="d-flex justify-content-between align-items-start"><div class="stat-label">Pending bookings</div><span class="stat-icon"><i class="bi bi-hourglass-split"></i></span></div><div class="stat-value text-warning"><?= number_format((int) ($stats['pending_bookings'] ?? 0)) ?></div><div class="small muted mt-1">Awaiting approval or payment</div></div></div>
        </section>

        <section class="row g-4 mb-4">
            <div class="col-12 col-lg-5"><div class="panel h-100"><h2 class="section-title mb-1">Booking status breakdown</h2><p class="small muted mb-3">How bookings in this period are currently classified.</p>
                <?php if (!$statusRows): ?><div class="text-center py-5 muted"><i class="bi bi-bar-chart-line fs-2 d-block mb-2"></i>No booking data for this period.</div><?php else: ?>
                    <?php foreach ($statusRows as $row): $count = (int) $row['total']; $width = (int) round(($count / $maxStatusCount) * 100); ?>
                        <div class="status-row"><div class="small fw-semibold"><?= reports_h(ucwords(str_replace('_', ' ', (string) $row['status']))) ?></div><div class="status-bar"><span style="width:<?= $width ?>%"></span></div><div class="small fw-bold text-end"><?= $count ?></div></div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <hr><div class="d-flex justify-content-between small"><span class="muted">Completed bookings</span><strong><?= number_format((int) ($stats['completed_bookings'] ?? 0)) ?></strong></div><div class="d-flex justify-content-between small mt-2"><span class="muted">Cancelled / rejected / expired / no-show</span><strong><?= number_format((int) ($stats['cancelled_bookings'] ?? 0)) ?></strong></div>
            </div></div>
            <div class="col-12 col-lg-7"><div class="panel h-100"><div class="d-flex justify-content-between align-items-start gap-3 mb-3"><div><h2 class="section-title mb-1">Booking value</h2><p class="small muted mb-0">Total value of bookings created during the selected dates.</p></div><span class="badge text-bg-light">ZAR / booking currency mixed</span></div><div class="display-6 fw-bold mb-2"><?= reports_money($stats['booking_value'] ?? 0) ?></div><div class="muted small mb-4">This is the sum of booking totals and is not the same as money received.</div><div class="row g-3"><div class="col-6"><div class="rounded-3 p-3" style="background:#edf7f1"><div class="small muted">Bookings</div><div class="h4 fw-bold mb-0"><?= number_format($totalBookings) ?></div></div></div><div class="col-6"><div class="rounded-3 p-3" style="background:#f3f5f4"><div class="small muted">Average booking value</div><div class="h5 fw-bold mb-0"><?= reports_money($totalBookings > 0 ? ((float) ($stats['booking_value'] ?? 0) / $totalBookings) : 0) ?></div></div></div></div></div></div>
        </section>

        <section class="panel">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><div><h2 class="section-title mb-1">Booking report</h2><p class="small muted mb-0">Up to 200 bookings, newest first.</p></div><span class="badge text-bg-light"><?= count($bookings) ?> row(s)</span></div>
            <div class="table-responsive"><table class="table table-hover mb-0"><thead><tr><th>Reference</th><th>Guest</th><th>Stay dates</th><th>Booking value</th><th>Booking status</th><th>Payment</th><th>Created</th></tr></thead><tbody>
                <?php if (!$bookings): ?><tr><td colspan="7" class="text-center py-5"><i class="bi bi-calendar-x fs-2 d-block muted mb-2"></i><strong>No bookings found</strong><div class="small muted">Try a different date range.</div></td></tr><?php else: foreach ($bookings as $booking): $bookingStatus = (string) $booking['status']; $paymentStatus = (string) ($booking['payment_status'] ?? 'not_recorded'); ?>
                    <tr><td class="fw-semibold"><?= reports_h($booking['booking_reference']) ?></td><td><?= reports_h($booking['customer_name']) ?></td><td><div><?= reports_h(date('d M Y', strtotime((string) $booking['check_in']))) ?></div><div class="small muted">to <?= reports_h(date('d M Y', strtotime((string) $booking['check_out']))) ?></div></td><td class="fw-semibold"><?= reports_money($booking['total_amount'], (string) ($booking['currency'] ?? 'ZAR')) ?></td><td><span class="status-pill status-<?= reports_status_class($bookingStatus) ?>"><?= reports_h(ucwords(str_replace('_', ' ', $bookingStatus))) ?></span></td><td><span class="status-pill status-<?= reports_status_class($paymentStatus) ?>"><?= reports_h($paymentStatus === 'not_recorded' ? 'Not recorded' : ucwords(str_replace('_', ' ', $paymentStatus))) ?></span></td><td><div><?= reports_h(date('d M Y', strtotime((string) $booking['created_at']))) ?></div><div class="small muted"><?= reports_h(date('H:i', strtotime((string) $booking['created_at']))) ?></div></td></tr>
                <?php endforeach; endif; ?>
            </tbody></table></div>
            <div class="small muted mt-3"><i class="bi bi-shield-check me-1"></i>Report access is limited to accommodations you are authorised to manage.</div>
        </section>
    </div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const sidebar = document.getElementById('sidebar');
const backdrop = document.getElementById('sidebarBackdrop');
const menuButton = document.getElementById('mobileMenuButton');
function closeSidebar(){sidebar.classList.remove('open');backdrop.classList.remove('show');}
menuButton?.addEventListener('click',()=>{sidebar.classList.toggle('open');backdrop.classList.toggle('show');});
backdrop?.addEventListener('click',closeSidebar);
document.getElementById('start_date')?.addEventListener('change',function(){document.getElementById('end_date').min=this.value;});
document.getElementById('end_date')?.addEventListener('change',function(){document.getElementById('start_date').max=this.value;});
</script>
<?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body>
</html>
