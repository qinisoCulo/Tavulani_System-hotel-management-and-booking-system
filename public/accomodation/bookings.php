<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/includes/permissions.php';

if (empty($_SESSION['user_id']) || !in_array($_SESSION['user_role'] ?? '', ['accommodation_owner', 'accommodation_staff'], true)) {
    header('Location: ../customer/login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$userRole = (string) $_SESSION['user_role'];
if (empty($_SESSION['accommodation_csrf'])) {
    $_SESSION['accommodation_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['accommodation_csrf'];
$flash = $_SESSION['booking_flash'] ?? null;
unset($_SESSION['booking_flash']);

function bookingEscape(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function bookingStatusLabel(string $status): string
{
    return ucwords(str_replace('_', ' ', $status));
}

/* Load only accommodations assigned to this user. */
$propertyStmt = $pdo->prepare("
    SELECT a.id, a.name
    FROM accommodations a
    WHERE a.owner_user_id = :owner_id
       OR EXISTS (
            SELECT 1 FROM accommodation_staff ast
            WHERE ast.accommodation_id = a.id
              AND ast.user_id = :staff_id
              AND ast.status = 'active'
       )
    ORDER BY a.name
");
$propertyStmt->execute(['owner_id' => $userId, 'staff_id' => $userId]);
$properties = $propertyStmt->fetchAll(PDO::FETCH_ASSOC);

if (!$properties) {
    http_response_code(403);
    exit('No accommodation is linked to your account.');
}

$requestedPropertyId = (int)($_GET['property_id'] ?? $_POST['property_id'] ?? 0);
$propertyId = 0;
foreach ($properties as $property) {
    if ((int)$property['id'] === $requestedPropertyId) {
        $propertyId = (int)$property['id'];
        break;
    }
}
if ($propertyId < 1) {
    $propertyId = (int)$properties[0]['id'];
}

$access = accommodation_require_permission($pdo, $userId, $userRole, $propertyId, 'bookings.view');
$canManage = accommodation_can($access, 'bookings.manage');
$canCheckIn = accommodation_can($access, 'bookings.checkin');

/* Filters */
$statusFilter = trim((string)($_GET['status'] ?? ''));
$allowedStatuses = [
    'pending_accommodation_approval', 'awaiting_payment', 'confirmed',
    'rejected', 'cancelled', 'checked_in', 'completed', 'no_show', 'expired'
];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}
$search = trim((string)($_GET['q'] ?? ''));

$where = ['b.accommodation_id = :accommodation_id'];
$params = ['accommodation_id' => $propertyId];
if ($statusFilter !== '') {
    $where[] = 'b.status = :status_filter';
    $params['status_filter'] = $statusFilter;
}
if ($search !== '') {
    $where[] = '(b.booking_reference LIKE :search_ref OR u.full_name LIKE :search_name OR u.email LIKE :search_email)';
    $params['search_ref'] = '%' . $search . '%';
    $params['search_name'] = '%' . $search . '%';
    $params['search_email'] = '%' . $search . '%';
}

$sql = "
    SELECT b.id, b.booking_reference, b.customer_user_id, b.accommodation_id,
           b.check_in, b.check_out, b.adults, b.children, b.special_requests,
           b.status, b.payment_method, b.total_amount, b.currency, b.created_at,
           u.full_name AS customer_name, u.email AS customer_email, u.phone AS customer_phone,
           (SELECT p.status FROM payments p WHERE p.booking_id = b.id ORDER BY p.id DESC LIMIT 1) AS payment_status
    FROM bookings b
    INNER JOIN users u ON u.id = b.customer_user_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY
        CASE b.status
            WHEN 'pending_accommodation_approval' THEN 0
            WHEN 'awaiting_payment' THEN 1
            WHEN 'confirmed' THEN 2
            WHEN 'checked_in' THEN 3
            ELSE 4
        END,
        b.created_at DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

$itemsByBooking = [];
if ($bookings) {
    $bookingIds = array_map(static fn(array $b): int => (int)$b['id'], $bookings);
    $placeholders = implode(',', array_fill(0, count($bookingIds), '?'));
    $itemStmt = $pdo->prepare("
        SELECT bi.booking_id, bi.room_type_id, bi.room_quantity, bi.guests,
               bi.nightly_price, bi.nights, bi.line_total, rt.name AS room_name
        FROM booking_items bi
        INNER JOIN room_types rt ON rt.id = bi.room_type_id
        WHERE bi.booking_id IN ($placeholders)
        ORDER BY bi.id
    ");
    $itemStmt->execute($bookingIds);
    foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $itemsByBooking[(int)$item['booking_id']][] = $item;
    }
}

$countStmt = $pdo->prepare("
    SELECT
      COUNT(*) AS total,
      SUM(CASE WHEN status = 'pending_accommodation_approval' THEN 1 ELSE 0 END) AS pending,
      SUM(CASE WHEN status = 'awaiting_payment' THEN 1 ELSE 0 END) AS awaiting_payment,
      SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed,
      SUM(CASE WHEN status = 'checked_in' THEN 1 ELSE 0 END) AS checked_in
    FROM bookings WHERE accommodation_id = :accommodation_id
");
$countStmt->execute(['accommodation_id' => $propertyId]);
$stats = $countStmt->fetch(PDO::FETCH_ASSOC) ?: [];

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Bookings | StayManager</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        :root{--green:#198754;--green-dark:#146c43;--sidebar-width:260px;--page-bg:#f5f7f9}
        body{margin:0;background:var(--page-bg);color:#253238;font-family:"Segoe UI",sans-serif}
        .sidebar{position:fixed;inset:0 auto 0 0;width:var(--sidebar-width);padding:25px 16px;color:#fff;background:linear-gradient(180deg,#146c43,#103c32);overflow-y:auto}
        .brand{font-size:21px;font-weight:700;padding:0 12px 25px}
        .sidebar a{display:flex;gap:12px;align-items:center;padding:12px 14px;margin-bottom:5px;border-radius:8px;color:#e5f2eb;text-decoration:none}
        .sidebar a:hover,.sidebar a.active{color:#fff;background:rgba(255,255,255,.16)}
        .main{margin-left:var(--sidebar-width);padding:28px}
        .topbar,.panel,.booking-card,.stat-card{background:#fff;border:1px solid #e7ebee;border-radius:13px}
        .topbar{padding:18px 22px;margin-bottom:24px}.panel{padding:22px}.booking-card{padding:22px;margin-bottom:18px}.stat-card{padding:18px;height:100%}
        .muted{color:#738087}.stat-number{font-size:28px;font-weight:800}.status{font-size:12px;font-weight:700;border-radius:30px;padding:6px 10px;display:inline-block}
        .status-pending{background:#fff0c2;color:#795800}.status-awaiting{background:#e5efff;color:#174ea6}.status-confirmed{background:#d9f7e8;color:#146c43}.status-danger{background:#fde2e2;color:#9b1c1c}.status-neutral{background:#edf0f2;color:#49545b}
        @media(max-width:850px){.sidebar{position:static;width:100%;max-height:none}.main{margin-left:0;padding:16px}}
    
        /* Shared Tavulani sidebar styling, aligned with reports.php */
        .sidebar {
            position: fixed !important;
            inset: 0 auto 0 0 !important;
            width: 255px !important;
            overflow-y: auto !important;
            padding: 25px 16px !important;
            background: #153d35 !important;
            color: #fff !important;
            z-index: 1030 !important;
            border-radius: 0 !important;
            max-height: none !important;
        }
        .sidebar .brand {
            display: flex !important;
            gap: 11px !important;
            align-items: center !important;
            padding: 0 9px 27px !important;
            color: #fff !important;
            text-decoration: none !important;
            font-size: 21px !important;
            font-weight: 750 !important;
            margin: 0 !important;
        }
        .sidebar .brand-icon {
            display: grid !important;
            place-items: center !important;
            flex: 0 0 42px !important;
            width: 42px !important;
            height: 42px !important;
            border-radius: 12px !important;
            background: #ffffff1c !important;
            font-size: 22px !important;
        }
        .sidebar .sidebar-nav {
            display: block !important;
        }
        .sidebar .nav-heading {
            margin: 17px 10px 9px !important;
            color: #a8c1b8 !important;
            font-size: 10px !important;
            font-weight: 700 !important;
            letter-spacing: 1.3px !important;
            text-transform: uppercase !important;
        }
        .sidebar .side-link {
            display: flex !important;
            align-items: center !important;
            gap: 12px !important;
            margin: 3px 0 !important;
            padding: 11px 12px !important;
            border-radius: 9px !important;
            color: #d4e2dc !important;
            text-decoration: none !important;
            transition: .15s ease !important;
            font-size: 14px !important;
            font-weight: 400 !important;
            box-shadow: none;
        }
        .sidebar .side-link i {
            width: 19px !important;
            flex: 0 0 19px !important;
            font-size: 17px !important;
        }
        .sidebar .side-link:hover,
        .sidebar .side-link.active {
            background: #ffffff19 !important;
            color: #fff !important;
        }
        .sidebar .side-link.active {
            box-shadow: inset 3px 0 #75d3aa !important;
        }
        .sidebar-backdrop { display: none; }
        @media (max-width: 991px) {
            .sidebar {
                position: static !important;
                width: 100% !important;
                max-height: none !important;
                transform: none !important;
            }
            .sidebar .sidebar-nav {
                display: grid !important;
                grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
                gap: 2px 8px !important;
            }
            .sidebar .nav-heading { grid-column: 1 / -1 !important; }
        }
        @media (max-width: 575px) {
            .sidebar .sidebar-nav { grid-template-columns: 1fr !important; }
        }

    </style>
</head>
<body>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<aside class="sidebar" id="sidebar">
    <a class="brand" href="dashboard.php?property_id=<?= (int) $propertyId ?>">
        <span class="brand-icon"><i class="bi bi-buildings"></i></span>
        <span>Tavulani<small class="d-block fw-normal" style="font-size:11px;color:#b8d0c6">Property Management</small></span>
    </a>
    <nav class="sidebar-nav">
        <div class="nav-heading">Workspace</div>
        <a class="side-link" href="dashboard.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-grid-1x2"></i> Dashboard</a>
        <a class="side-link" href="accommodations.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-building"></i> Property Details</a>
        <a class="side-link" href="rooms.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-door-closed"></i> Rooms &amp; Room Types</a>
        <a class="side-link" href="availability.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-calendar3"></i> Availability Calendar</a>
        <div class="nav-heading">Reservations</div>
        <a class="side-link active" aria-current="page" href="bookings.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-calendar-check"></i> Manage Bookings</a>
        <a class="side-link" href="payments.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-credit-card"></i> Payments &amp; Revenue</a>
        <div class="nav-heading">Business</div>
        <a class="side-link" href="gallery.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-images"></i> Property Photos</a>
        <a class="side-link" href="staff.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-people"></i> Staff Management</a>
        <a class="side-link" href="reports.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-bar-chart"></i> Reports</a>
        <a class="side-link" href="settings.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-gear"></i> Settings</a>
        <div class="nav-heading">Account</div>
        <a class="side-link" href="../customer/logout.php"><i class="bi bi-box-arrow-left"></i> Sign Out</a>
    </nav>
</aside>

<main class="main">
    <div class="topbar d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div><h4 class="mb-1">Bookings</h4><div class="muted small">Review reservations, guest details and booking status.</div></div>
        <form method="get" class="d-flex flex-wrap align-items-center gap-2">
            <label for="property_id" class="small fw-semibold">Property</label>
            <select class="form-select" id="property_id" name="property_id" onchange="this.form.submit()">
                <?php foreach ($properties as $property): ?>
                    <option value="<?= (int)$property['id'] ?>" <?= (int)$property['id'] === $propertyId ? 'selected' : '' ?>><?= bookingEscape($property['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <?php if (is_array($flash)): ?>
        <div class="alert alert-<?= bookingEscape($flash['type'] ?? 'info') ?> alert-dismissible fade show" role="alert">
            <?= bookingEscape($flash['message'] ?? '') ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="mb-4"><h5 class="mb-1"><?= bookingEscape($access['accommodation_name']) ?></h5><div class="muted small">Your bookings are limited to this accommodation.</div></div>

    <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3"><div class="stat-card"><div class="muted small">Total bookings</div><div class="stat-number"><?= (int)($stats['total'] ?? 0) ?></div></div></div>
        <div class="col-6 col-xl-3"><div class="stat-card"><div class="muted small">Awaiting approval</div><div class="stat-number"><?= (int)($stats['pending'] ?? 0) ?></div></div></div>
        <div class="col-6 col-xl-3"><div class="stat-card"><div class="muted small">Awaiting payment</div><div class="stat-number"><?= (int)($stats['awaiting_payment'] ?? 0) ?></div></div></div>
        <div class="col-6 col-xl-3"><div class="stat-card"><div class="muted small">Confirmed / checked in</div><div class="stat-number"><?= (int)($stats['confirmed'] ?? 0) + (int)($stats['checked_in'] ?? 0) ?></div></div></div>
    </div>

    <section class="panel mb-4">
        <form method="get" class="row g-3 align-items-end">
            <input type="hidden" name="property_id" value="<?= $propertyId ?>">
            <div class="col-md-5"><label class="form-label" for="q">Search bookings</label><input class="form-control" id="q" name="q" value="<?= bookingEscape($search) ?>" placeholder="Booking reference, guest name or email"></div>
            <div class="col-md-4"><label class="form-label" for="status">Booking status</label><select class="form-select" id="status" name="status"><option value="">All statuses</option><?php foreach ($allowedStatuses as $s): ?><option value="<?= bookingEscape($s) ?>" <?= $statusFilter === $s ? 'selected' : '' ?>><?= bookingEscape(bookingStatusLabel($s)) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-3 d-flex gap-2"><button class="btn btn-success flex-grow-1" type="submit"><i class="bi bi-search me-1"></i>Search</button><a class="btn btn-outline-secondary" href="bookings.php?property_id=<?= $propertyId ?>">Reset</a></div>
        </form>
    </section>

    <?php if (!$bookings): ?>
        <section class="booking-card text-center py-5"><i class="bi bi-calendar2-x display-5 text-success"></i><h5 class="mt-3">No bookings found</h5><p class="muted mb-0">Reservations for this property will appear here.</p></section>
    <?php else: ?>
        <?php foreach ($bookings as $b): ?>
            <?php
                $status = (string)$b['status'];
                $statusClass = match ($status) {
                    'pending_accommodation_approval' => 'status-pending',
                    'awaiting_payment' => 'status-awaiting',
                    'confirmed', 'checked_in', 'completed' => 'status-confirmed',
                    'rejected', 'cancelled', 'expired', 'no_show' => 'status-danger',
                    default => 'status-neutral'
                };
                $checkIn = new DateTimeImmutable((string)$b['check_in']);
                $checkOut = new DateTimeImmutable((string)$b['check_out']);
                $nights = max(0, (int)$checkIn->diff($checkOut)->days);
            ?>
            <section class="booking-card">
                <div class="d-flex flex-wrap justify-content-between gap-3 border-bottom pb-3 mb-3">
                    <div><div class="muted small">Booking reference</div><div class="fw-bold fs-5"><?= bookingEscape($b['booking_reference']) ?></div><div class="muted small mt-1">Received <?= bookingEscape($b['created_at']) ?></div></div>
                    <div class="text-md-end"><span class="status <?= $statusClass ?>"><?= bookingEscape(bookingStatusLabel($status)) ?></span><div class="fs-5 fw-bold mt-2"><?= bookingEscape($b['currency']) ?> <?= number_format((float)$b['total_amount'], 2) ?></div><div class="muted small"><?= ($b['payment_method'] ?? '') === 'online' ? 'Online payment' : 'Pay at property' ?> · Payment: <?= bookingEscape($b['payment_status'] ?? 'not recorded') ?></div></div>
                </div>
                <div class="row g-4">
                    <div class="col-lg-4">
                        <h6 class="fw-bold">Guest details</h6><div><?= bookingEscape($b['customer_name']) ?></div><div class="muted small"><?= bookingEscape($b['customer_email']) ?></div><div class="muted small"><?= bookingEscape($b['customer_phone'] ?: 'No phone supplied') ?></div>
                        <hr><div class="small"><strong>Guests:</strong> <?= (int)$b['adults'] ?> adult(s), <?= (int)$b['children'] ?> child(ren)</div><div class="small"><strong>Check-in:</strong> <?= bookingEscape(date('d M Y', strtotime((string)$b['check_in']))) ?></div><div class="small"><strong>Check-out:</strong> <?= bookingEscape(date('d M Y', strtotime((string)$b['check_out']))) ?></div><div class="small"><strong>Length:</strong> <?= $nights ?> night(s)</div>
                    </div>
                    <div class="col-lg-5">
                        <h6 class="fw-bold">Rooms booked</h6>
                        <?php foreach (($itemsByBooking[(int)$b['id']] ?? []) as $item): ?><div class="d-flex justify-content-between gap-3 py-2 border-bottom"><div><div class="fw-semibold"><?= bookingEscape($item['room_name']) ?></div><div class="muted small"><?= (int)$item['room_quantity'] ?> room(s) · <?= (int)$item['guests'] ?> guest(s) · <?= (int)$item['nights'] ?> night(s)</div><div class="muted small"><?= bookingEscape($b['currency']) ?> <?= number_format((float)$item['nightly_price'], 2) ?> per night, per room</div></div><div class="text-nowrap fw-semibold"><?= bookingEscape($b['currency']) ?> <?= number_format((float)$item['line_total'], 2) ?></div></div><?php endforeach; ?>
                        <?php if (!empty($b['special_requests'])): ?><div class="mt-3 p-3 rounded bg-light"><div class="small fw-bold mb-1">Special requests</div><div class="small"><?= nl2br(bookingEscape($b['special_requests'])) ?></div></div><?php endif; ?>
                    </div>
                    <div class="col-lg-3">
                        <h6 class="fw-bold">Actions</h6>
                        <?php if ($canManage && $status === 'pending_accommodation_approval'): ?>
                            <form method="post" action="booking_action.php" class="mb-2"><input type="hidden" name="csrf_token" value="<?= bookingEscape($csrf) ?>"><input type="hidden" name="property_id" value="<?= $propertyId ?>"><input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>"><input type="hidden" name="action" value="approve"><button class="btn btn-success w-100" type="submit" onclick="return confirm('Approve this booking request?')"><i class="bi bi-check-circle me-1"></i>Approve booking</button></form>
                            <form method="post" action="booking_action.php"><input type="hidden" name="csrf_token" value="<?= bookingEscape($csrf) ?>"><input type="hidden" name="property_id" value="<?= $propertyId ?>"><input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>"><input type="hidden" name="action" value="reject"><button class="btn btn-outline-danger w-100" type="submit" onclick="return confirm('Reject this booking and release its held inventory?')"><i class="bi bi-x-circle me-1"></i>Reject booking</button></form>
                        <?php elseif ($canCheckIn && $status === 'confirmed'): ?>
                            <form method="post" action="booking_action.php"><input type="hidden" name="csrf_token" value="<?= bookingEscape($csrf) ?>"><input type="hidden" name="property_id" value="<?= $propertyId ?>"><input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>"><input type="hidden" name="action" value="check_in"><button class="btn btn-outline-success w-100" type="submit" onclick="return confirm('Mark this guest as checked in?')"><i class="bi bi-box-arrow-in-right me-1"></i>Check in guest</button></form>
                        <?php elseif ($canCheckIn && $status === 'checked_in'): ?>
                            <form method="post" action="booking_action.php"><input type="hidden" name="csrf_token" value="<?= bookingEscape($csrf) ?>"><input type="hidden" name="property_id" value="<?= $propertyId ?>"><input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>"><input type="hidden" name="action" value="check_out"><button class="btn btn-outline-primary w-100" type="submit" onclick="return confirm('Mark this guest as checked out and complete the stay?')"><i class="bi bi-box-arrow-right me-1"></i>Check out guest</button></form>
                        <?php elseif ($status === 'awaiting_payment'): ?><div class="alert alert-primary small mb-0">Waiting for online payment. The booking must not be treated as paid until the payment provider confirms it.</div>
                        <?php elseif ($status === 'confirmed'): ?><div class="alert alert-success small mb-0">Booking confirmed. Use Check in when the guest arrives.</div>
                        <?php else: ?><div class="muted small">No actions available for this status.</div><?php endif; ?>
                    </div>
                </div>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body>
</html>
