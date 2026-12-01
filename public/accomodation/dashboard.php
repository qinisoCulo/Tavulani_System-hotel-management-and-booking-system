<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/includes/permissions.php';

/*
|--------------------------------------------------------------------------
| Authentication and authorization
|--------------------------------------------------------------------------
*/
if (
    empty($_SESSION['user_id']) ||
    !in_array(
        $_SESSION['user_role'] ?? '',
        ['accommodation_owner', 'accommodation_staff'],
        true
    )
) {
    header('Location: ../customer/login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$userRole = (string) $_SESSION['user_role'];
$userName = (string) ($_SESSION['user_name'] ?? 'Accommodation User');

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money(mixed $amount, string $currency = 'ZAR'): string
{
    return e($currency) . ' ' . number_format((float) $amount, 2);
}

function statusClass(string $status): string
{
    return match ($status) {
        'confirmed', 'checked_in', 'paid', 'active', 'approved'
            => 'success',
        'pending_accommodation_approval', 'awaiting_payment',
        'pending', 'pending_review'
            => 'warning',
        'rejected', 'cancelled', 'failed', 'suspended'
            => 'danger',
        'completed', 'refunded'
            => 'info',
        default => 'secondary',
    };
}

/*
|--------------------------------------------------------------------------
| Load properties the current user is allowed to manage
|--------------------------------------------------------------------------
*/
$propertySql = "
    SELECT a.id, a.name, a.city, a.province, a.country,
           a.approval_status, a.owner_user_id
    FROM accommodations a
    WHERE
        a.owner_user_id = :owner_id
        OR EXISTS (
            SELECT 1
            FROM accommodation_staff ast
            WHERE ast.accommodation_id = a.id
              AND ast.user_id = :staff_id
              AND ast.status = 'active'
        )
    ORDER BY a.name ASC
";

$stmt = $pdo->prepare($propertySql);
$stmt->execute([
    'owner_id' => $userId,
    'staff_id' => $userId,
]);
$properties = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$properties) {
    $pageTitle = 'Accommodation Dashboard';
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= e($pageTitle) ?> | Tavulani</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
              rel="stylesheet">
    </head>
    <body class="bg-light">
        <main class="container py-5">
            <div class="card border-0 shadow-sm mx-auto p-4"
                 style="max-width:650px">
                <h2>No accommodation assigned yet</h2>
                <p class="text-secondary">
                    Your account does not currently have an accommodation
                    that you own or are authorised to manage.
                </p>
                <p>
                    If you are a staff member, ask the property owner to
                    assign your account and activate your staff access.
                </p>
                <a href="../customer/logout.php"
                   class="btn btn-outline-secondary align-self-start">
                    Sign out
                </a>
            </div>
        </main>
    <?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body>
    </html>
    <?php
    exit;
}

/*
|--------------------------------------------------------------------------
| Select a property and validate access before querying its data
|--------------------------------------------------------------------------
*/
$allowedIds = array_map(
    static fn(array $property): int => (int) $property['id'],
    $properties
);

$requestedId = filter_input(INPUT_GET, 'property_id', FILTER_VALIDATE_INT);

$selectedId = (
    $requestedId !== false &&
    $requestedId !== null &&
    in_array((int) $requestedId, $allowedIds, true)
)
    ? (int) $requestedId
    : $allowedIds[0];

$property = null;

foreach ($properties as $item) {
    if ((int) $item['id'] === $selectedId) {
        $property = $item;
        break;
    }
}

if (!$property) {
    http_response_code(403);
    exit('You are not authorised to access this property.');
}

$access = accommodation_require_permission(
    $pdo,
    $userId,
    $userRole,
    $selectedId,
    'dashboard.view'
);
$canViewProperty = accommodation_can($access, 'property.view');
$canEditProperty = accommodation_can($access, 'property.edit');
$canViewRooms = accommodation_can($access, 'rooms.view');
$canManageRooms = accommodation_can($access, 'rooms.manage');
$canViewAvailability = accommodation_can($access, 'availability.view');
$canManageAvailability = accommodation_can($access, 'availability.manage');
$canViewBookings = accommodation_can($access, 'bookings.view');
$canViewPayments = accommodation_can($access, 'payments.view');
$canViewStaff = accommodation_can($access, 'staff.view');
$canManageStaff = accommodation_can($access, 'staff.manage');
$canViewReports = accommodation_can($access, 'reports.view');
$canViewSettings = accommodation_can($access, 'settings.view');

/*
|--------------------------------------------------------------------------
| Dashboard statistics
|--------------------------------------------------------------------------
*/
$statsSql = "
    SELECT
        COUNT(*) AS total_bookings,
        COALESCE(SUM(
            CASE WHEN status = 'pending_accommodation_approval'
                 THEN 1 ELSE 0 END
        ), 0) AS pending_bookings,
        COALESCE(SUM(
            CASE WHEN status IN ('confirmed', 'checked_in')
                 THEN 1 ELSE 0 END
        ), 0) AS active_bookings,
        COALESCE(SUM(
            CASE WHEN check_in = CURDATE()
                 AND status IN ('confirmed', 'checked_in')
                 THEN 1 ELSE 0 END
        ), 0) AS arrivals_today,
        COALESCE(SUM(
            CASE WHEN check_out = CURDATE()
                 AND status = 'checked_in'
                 THEN 1 ELSE 0 END
        ), 0) AS departures_today
    FROM bookings
    WHERE accommodation_id = :accommodation_id
      AND status <> 'expired'
";

$stmt = $pdo->prepare($statsSql);
$stmt->execute(['accommodation_id' => $selectedId]);
$stats = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

$roomSql = "
    SELECT
        COUNT(*) AS room_types,
        COALESCE(SUM(
            CASE WHEN status = 'active' THEN total_rooms ELSE 0 END
        ), 0) AS total_rooms
    FROM room_types
    WHERE accommodation_id = :accommodation_id
";

$stmt = $pdo->prepare($roomSql);
$stmt->execute(['accommodation_id' => $selectedId]);
$roomStats = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

/*
|--------------------------------------------------------------------------
| Today's inventory availability
|--------------------------------------------------------------------------
*/
$inventorySql = "
    SELECT
        COUNT(*) AS inventory_records,
        COALESCE(SUM(
            CASE WHEN ri.is_closed = 0
                 THEN GREATEST(ri.total_rooms - ri.booked_rooms, 0)
                 ELSE 0 END
        ), 0) AS available_rooms
    FROM room_inventory ri
    INNER JOIN room_types rt ON rt.id = ri.room_type_id
    WHERE rt.accommodation_id = :accommodation_id
      AND rt.status = 'active'
      AND ri.inventory_date = CURDATE()
";

$stmt = $pdo->prepare($inventorySql);
$stmt->execute(['accommodation_id' => $selectedId]);
$inventory = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

/*
|--------------------------------------------------------------------------
| Recorded paid payments (not a substitute for payout accounting)
|--------------------------------------------------------------------------
*/
$revenueSql = "
    SELECT
        COALESCE(SUM(p.amount - p.refunded_amount), 0) AS revenue
    FROM payments p
    INNER JOIN bookings b ON b.id = p.booking_id
    WHERE b.accommodation_id = :accommodation_id
      AND p.status IN ('paid', 'partially_refunded')
";

$stmt = $pdo->prepare($revenueSql);
$stmt->execute(['accommodation_id' => $selectedId]);
$revenue = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

/*
|--------------------------------------------------------------------------
| Recent bookings
|--------------------------------------------------------------------------
*/
$recentSql = "
    SELECT
        b.id, b.booking_reference, b.check_in, b.check_out,
        b.total_amount, b.currency, b.status, b.created_at,
        u.full_name AS customer_name
    FROM bookings b
    INNER JOIN users u ON u.id = b.customer_user_id
    WHERE b.accommodation_id = :accommodation_id
    ORDER BY b.created_at DESC
    LIMIT 7
";

$stmt = $pdo->prepare($recentSql);
$stmt->execute(['accommodation_id' => $selectedId]);
$recentBookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Upcoming arrivals
|--------------------------------------------------------------------------
*/
$arrivalsSql = "
    SELECT
        b.booking_reference, b.check_in, b.check_out,
        b.adults, b.children, b.status,
        u.full_name AS customer_name
    FROM bookings b
    INNER JOIN users u ON u.id = b.customer_user_id
    WHERE b.accommodation_id = :accommodation_id
      AND b.check_in >= CURDATE()
      AND b.check_in < DATE_ADD(CURDATE(), INTERVAL 7 DAY)
      AND b.status IN ('confirmed', 'checked_in')
    ORDER BY b.check_in ASC
    LIMIT 5
";

$stmt = $pdo->prepare($arrivalsSql);
$stmt->execute(['accommodation_id' => $selectedId]);
$upcomingArrivals = $stmt->fetchAll(PDO::FETCH_ASSOC);

$firstName = explode(' ', trim($userName))[0] ?: 'there';
$location = implode(', ', array_filter([
    $property['city'] ?? '',
    $property['province'] ?? '',
    $property['country'] ?? '',
]));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Accommodation Dashboard | Tavulani</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css"
          rel="stylesheet">

    <style>
        :root {
            --primary: #176b55;
            --primary-dark: #105441;
            --sidebar: #153d35;
            --page: #f4f7f6;
            --border: #e5ebe8;
            --muted: #77847f;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            background: var(--page);
            color: #263630;
            font-family: "Segoe UI", Arial, sans-serif;
            font-size: 14px;
        }

        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: 255px;
            overflow-y: auto;
            padding: 25px 16px;
            background: var(--sidebar);
            color: white;
            z-index: 1030;
        }

        .brand {
            display: flex;
            gap: 11px;
            align-items: center;
            padding: 0 9px 27px;
            color: white;
            text-decoration: none;
            font-size: 21px;
            font-weight: 750;
        }

        .brand-icon {
            display: grid;
            place-items: center;
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: #ffffff1c;
            font-size: 22px;
        }

        .nav-heading {
            margin: 17px 10px 9px;
            color: #a8c1b8;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.3px;
            text-transform: uppercase;
        }

        .side-link {
            display: flex;
            align-items: center;
            gap: 12px;
            margin: 3px 0;
            padding: 11px 12px;
            border-radius: 9px;
            color: #d4e2dc;
            text-decoration: none;
            transition: .15s ease;
        }

        .side-link i {
            width: 19px;
            font-size: 17px;
        }

        .side-link:hover,
        .side-link.active {
            background: #ffffff19;
            color: white;
        }

        .side-link.active {
            box-shadow: inset 3px 0 #75d3aa;
        }

        .main {
            min-height: 100vh;
            margin-left: 255px;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 18px;
            padding: 17px 30px;
            background: white;
            border-bottom: 1px solid var(--border);
        }

        .property-select {
            width: min(100%, 350px);
            border: 1px solid var(--border);
            border-radius: 9px;
            padding: 9px 12px;
            background: white;
            color: #263630;
        }

        .content { padding: 30px; }

        .muted { color: var(--muted); }

        .panel, .stat-card {
            background: white;
            border: 1px solid var(--border);
            border-radius: 14px;
            box-shadow: 0 3px 14px #203a3010;
        }

        .stat-card {
            display: flex;
            align-items: flex-start;
            gap: 14px;
            height: 100%;
            padding: 20px;
        }

        .stat-icon {
            display: grid;
            place-items: center;
            flex-shrink: 0;
            width: 44px;
            height: 44px;
            border-radius: 12px;
            background: #e9f5ef;
            color: var(--primary);
            font-size: 21px;
        }

        .stat-number {
            margin: 5px 0;
            font-size: 27px;
            font-weight: 750;
            line-height: 1.2;
        }

        .panel-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 19px 21px;
            border-bottom: 1px solid var(--border);
        }

        .panel-body { padding: 20px; }

        .table { margin-bottom: 0; }

        .table thead th {
            padding: 13px 17px;
            background: #f9fbfa;
            border-bottom: 1px solid var(--border);
            color: #68776f;
            font-size: 11px;
            letter-spacing: .4px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .table tbody td {
            padding: 15px 17px;
            vertical-align: middle;
            border-color: #edf1ef;
        }

        .badge-status {
            display: inline-block;
            max-width: 210px;
            padding: 6px 9px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 650;
            text-transform: capitalize;
        }

        .quick-action {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 13px 14px;
            border: 1px solid var(--border);
            border-radius: 10px;
            color: #263630;
            text-decoration: none;
            transition: .15s ease;
        }

        .quick-action:hover {
            border-color: #9fc9b8;
            background: #f7fbf8;
        }

        .quick-action i {
            color: var(--primary);
            font-size: 20px;
        }

        .btn-primary {
            background: var(--primary);
            border-color: var(--primary);
        }

        .btn-primary:hover {
            background: var(--primary-dark);
            border-color: var(--primary-dark);
        }

        .property-status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 7px;
            font-size: 11px;
            font-weight: 650;
            text-transform: capitalize;
        }

        @media (max-width: 991px) {
            .sidebar {
                position: static;
                width: 100%;
                max-height: none;
            }

            .main { margin-left: 0; }

            .sidebar-nav {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 2px 8px;
            }

            .nav-heading { grid-column: 1 / -1; }

            .topbar {
                align-items: flex-start;
                flex-direction: column;
                padding: 16px 20px;
            }

            .content { padding: 20px; }
        }

        @media (max-width: 575px) {
            .sidebar-nav { grid-template-columns: 1fr; }
            .content { padding: 14px; }
            .stat-number { font-size: 23px; }
        }
    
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
    <a class="brand" href="dashboard.php?property_id=<?= (int) $selectedId ?>">
        <span class="brand-icon"><i class="bi bi-buildings"></i></span>
        <span>Tavulani<small class="d-block fw-normal" style="font-size:11px;color:#b8d0c6">Property Management</small></span>
    </a>
    <nav class="sidebar-nav">
        <div class="nav-heading">Workspace</div>
        <a class="side-link active" aria-current="page" href="dashboard.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-grid-1x2"></i> Dashboard</a>
        <a class="side-link" href="accommodations.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-building"></i> Property Details</a>
        <a class="side-link" href="rooms.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-door-closed"></i> Rooms &amp; Room Types</a>
        <a class="side-link" href="availability.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-calendar3"></i> Availability Calendar</a>
        <div class="nav-heading">Reservations</div>
        <a class="side-link" href="bookings.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-calendar-check"></i> Manage Bookings</a>
        <a class="side-link" href="payments.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-credit-card"></i> Payments &amp; Revenue</a>
        <div class="nav-heading">Business</div>
        <a class="side-link" href="gallery.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-images"></i> Property Photos</a>
        <a class="side-link" href="staff.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-people"></i> Staff Management</a>
        <a class="side-link" href="operations.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-clipboard2-check"></i> Housekeeping & Tasks</a>
        <a class="side-link" href="verification.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-patch-check"></i> Property Verification</a>
        <a class="side-link" href="reports.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-bar-chart"></i> Reports</a>
        <a class="side-link" href="settings.php?property_id=<?= (int) $selectedId ?>"><i class="bi bi-gear"></i> Settings</a>
        <div class="nav-heading">Account</div>
        <a class="side-link" href="../customer/logout.php"><i class="bi bi-box-arrow-left"></i> Sign Out</a>
    </nav>
</aside>

<div class="main">

    <header class="topbar">
        <div>
            <div class="fw-bold">Accommodation Management</div>
            <div class="muted small">Manage your property and guest experience</div>
        </div>

        <div class="d-flex align-items-center gap-3 flex-wrap">
            <form method="get" action="dashboard.php">
                <label for="property_id" class="form-label small muted mb-1">
                    Current property
                </label>
                <select name="property_id" id="property_id"
                        class="property-select"
                        onchange="this.form.submit()">
                    <?php foreach ($properties as $item): ?>
                        <option value="<?= (int) $item['id'] ?>"
                            <?= (int) $item['id'] === $selectedId ? 'selected' : '' ?>>
                            <?= e($item['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>

            <div class="text-end">
                <div class="fw-semibold"><?= e($firstName) ?></div>
                <div class="muted small">
                    <?= $userRole === 'accommodation_owner' ? 'Property Owner' : 'Accommodation Staff' ?>
                </div>
            </div>
        </div>
    </header>

    <main class="content">

        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4">
            <div>
                <p class="muted mb-1">PROPERTY OVERVIEW</p>
                <h1 class="h3 fw-bold mb-2"><?= e($property['name']) ?></h1>
                <div class="muted">
                    <i class="bi bi-geo-alt me-1"></i><?= e($location) ?>
                </div>
            </div>

            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="property-status bg-<?= e(statusClass((string) $property['approval_status'])) ?>-subtle text-<?= e(statusClass((string) $property['approval_status'])) ?>">
                    <?= e(str_replace('_', ' ', $property['approval_status'])) ?>
                </span>
                <a href="bookings.php?property_id=<?= $selectedId ?>"
                   class="btn btn-primary">
                    <i class="bi bi-calendar-plus me-1"></i> View Bookings
                </a>
            </div>
        </div>

        <?php if ($property['approval_status'] !== 'approved'): ?>
            <div class="alert alert-warning border-0">
                <i class="bi bi-info-circle me-2"></i>
                This property is currently
                <strong><?= e(str_replace('_', ' ', $property['approval_status'])) ?></strong>.
                Its public listing may not be visible to customers until approved.
            </div>
        <?php endif; ?>

        <div class="row g-3 mb-4">

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-icon"><i class="bi bi-calendar2-check"></i></div>
                    <div>
                        <div class="muted">Total Bookings</div>
                        <div class="stat-number"><?= (int) ($stats['total_bookings'] ?? 0) ?></div>
                        <div class="muted small">All recorded reservations</div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:#fff2dc;color:#a96c13">
                        <i class="bi bi-hourglass-split"></i>
                    </div>
                    <div>
                        <div class="muted">Awaiting Approval</div>
                        <div class="stat-number"><?= (int) ($stats['pending_bookings'] ?? 0) ?></div>
                        <a class="small text-decoration-none"
                           href="bookings.php?property_id=<?= $selectedId ?>&status=pending_accommodation_approval">
                            Review requests
                        </a>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:#e8efff;color:#3d62b5">
                        <i class="bi bi-door-open"></i>
                    </div>
                    <div>
                        <div class="muted">Active Reservations</div>
                        <div class="stat-number"><?= (int) ($stats['active_bookings'] ?? 0) ?></div>
                        <div class="muted small">Confirmed or checked in</div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:#f0e9ff;color:#7951ad">
                        <i class="bi bi-cash-stack"></i>
                    </div>
                    <div>
                        <div class="muted">Recorded Net Payments</div>
                        <div class="stat-number" style="font-size:21px">
                            <?= money($revenue['revenue'] ?? 0) ?>
                        </div>
                        <div class="muted small">Paid payment records less refunds</div>
                    </div>
                </div>
            </div>

        </div>

        <div class="row g-3 mb-4">

            <div class="col-12 col-md-4">
                <div class="panel p-3 h-100">
                    <div class="muted mb-2">
                        <i class="bi bi-house-door me-1"></i> Active Room Types
                    </div>
                    <div class="h3 fw-bold mb-1">
                        <?= (int) ($roomStats['room_types'] ?? 0) ?>
                    </div>
                    <div class="muted small">Different room categories</div>
                </div>
            </div>

            <div class="col-12 col-md-4">
                <div class="panel p-3 h-100">
                    <div class="muted mb-2">
                        <i class="bi bi-key me-1"></i> Listed Room Capacity
                    </div>
                    <div class="h3 fw-bold mb-1">
                        <?= (int) ($roomStats['total_rooms'] ?? 0) ?>
                    </div>
                    <div class="muted small">Total rooms across active room types</div>
                </div>
            </div>

            <div class="col-12 col-md-4">
                <div class="panel p-3 h-100">
                    <div class="muted mb-2">
                        <i class="bi bi-calendar-day me-1"></i> Available Today
                    </div>

                    <?php if ((int) ($inventory['inventory_records'] ?? 0) > 0): ?>
                        <div class="h3 fw-bold mb-1">
                            <?= (int) ($inventory['available_rooms'] ?? 0) ?>
                        </div>
                        <div class="muted small">
                            Based on today's room inventory records
                        </div>
                    <?php else: ?>
                        <div class="h5 fw-bold mb-1">Not configured</div>
                        <div class="muted small">
                            Today's inventory has not been set up yet
                        </div>
                    <?php endif; ?>
                </div>
            </div>

        </div>

        <div class="row g-3 mb-4">

            <div class="col-12 col-lg-7">
                <section class="panel h-100">
                    <div class="panel-heading">
                        <div>
                            <h2 class="h6 fw-bold mb-1">Recent Bookings</h2>
                            <div class="muted small">The latest reservations for this property</div>
                        </div>
                        <a href="bookings.php?property_id=<?= $selectedId ?>"
                           class="small text-decoration-none">View all</a>
                    </div>

                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                            <tr>
                                <th>Booking</th>
                                <th>Guest</th>
                                <th>Dates</th>
                                <th>Status</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (!$recentBookings): ?>
                                <tr>
                                    <td colspan="4" class="text-center py-5">
                                        <i class="bi bi-calendar2-x fs-3 d-block mb-2 muted"></i>
                                        <div class="fw-semibold">No bookings yet</div>
                                        <div class="muted small">New reservations will appear here.</div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($recentBookings as $booking): ?>
                                    <tr>
                                        <td>
                                            <div class="fw-semibold">
                                                <?= e($booking['booking_reference']) ?>
                                            </div>
                                            <div class="muted small">
                                                <?= money($booking['total_amount'], $booking['currency']) ?>
                                            </div>
                                        </td>
                                        <td><?= e($booking['customer_name']) ?></td>
                                        <td>
                                            <div><?= e(date('d M Y', strtotime($booking['check_in']))) ?></div>
                                            <div class="muted small">
                                                to <?= e(date('d M Y', strtotime($booking['check_out']))) ?>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="badge-status bg-<?= e(statusClass($booking['status'])) ?>-subtle text-<?= e(statusClass($booking['status'])) ?>">
                                                <?= e(str_replace('_', ' ', $booking['status'])) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <div class="col-12 col-lg-5">
                <section class="panel h-100">
                    <div class="panel-heading">
                        <div>
                            <h2 class="h6 fw-bold mb-1">Today's Operations</h2>
                            <div class="muted small"><?= e(date('l, d F Y')) ?></div>
                        </div>
                        <i class="bi bi-calendar2-week fs-4 muted"></i>
                    </div>

                    <div class="panel-body">
                        <div class="d-flex justify-content-between align-items-center py-3 border-bottom">
                            <div>
                                <div class="fw-semibold">Expected arrivals today</div>
                                <div class="muted small">Confirmed bookings checking in</div>
                            </div>
                            <div class="h3 fw-bold mb-0">
                                <?= (int) ($stats['arrivals_today'] ?? 0) ?>
                            </div>
                        </div>

                        <div class="d-flex justify-content-between align-items-center py-3">
                            <div>
                                <div class="fw-semibold">Expected departures today</div>
                                <div class="muted small">Guests currently checked in</div>
                            </div>
                            <div class="h3 fw-bold mb-0">
                                <?= (int) ($stats['departures_today'] ?? 0) ?>
                            </div>
                        </div>

                        <a href="bookings.php?property_id=<?= $selectedId ?>"
                           class="btn btn-outline-success w-100 mt-2">
                            <i class="bi bi-list-check me-1"></i> Manage Reservations
                        </a>
                    </div>
                </section>
            </div>

        </div>

        <div class="row g-3">

            <div class="col-12 col-lg-6">
                <section class="panel h-100">
                    <div class="panel-heading">
                        <div>
                            <h2 class="h6 fw-bold mb-1">Quick Actions</h2>
                            <div class="muted small">Shortcuts for daily management</div>
                        </div>
                    </div>

                    <div class="panel-body">
                        <div class="row g-2">
                            <?php if ($canEditProperty): ?>
                            <div class="col-12 col-sm-6">
                                <a class="quick-action"
                                   href="accommodations.php?property_id=<?= $selectedId ?>">
                                    <i class="bi bi-building"></i>
                                    <span>Update Property</span>
                                </a>
                            </div>
                            <?php endif; ?>
                            <?php if ($canManageRooms): ?>
                            <div class="col-12 col-sm-6">
                                <a class="quick-action"
                                   href="rooms.php?property_id=<?= $selectedId ?>">
                                    <i class="bi bi-door-open"></i>
                                    <span>Manage Rooms</span>
                                </a>
                            </div>
                            <?php endif; ?>
                            <?php if ($canManageAvailability): ?>
                            <div class="col-12 col-sm-6">
                                <a class="quick-action"
                                   href="availability.php?property_id=<?= $selectedId ?>">
                                    <i class="bi bi-calendar3"></i>
                                    <span>Update Availability</span>
                                </a>
                            </div>
                            <?php endif; ?>
                            <div class="col-12 col-sm-6">
                                <a class="quick-action"
                                   href="gallery.php?property_id=<?= $selectedId ?>">
                                    <i class="bi bi-images"></i>
                                    <span>Manage Photos</span>
                                </a>
                            </div>
                        </div>
                    </div>
                </section>
            </div>

            <div class="col-12 col-lg-6">
                <section class="panel h-100">
                    <div class="panel-heading">
                        <div>
                            <h2 class="h6 fw-bold mb-1">Upcoming Arrivals</h2>
                            <div class="muted small">Confirmed arrivals over the next 7 days</div>
                        </div>
                    </div>

                    <div class="panel-body">
                        <?php if (!$upcomingArrivals): ?>
                            <div class="text-center py-4">
                                <i class="bi bi-calendar-check fs-2 d-block mb-2 muted"></i>
                                <div class="fw-semibold">No upcoming arrivals</div>
                                <div class="muted small">Confirmed check-ins will appear here.</div>
                            </div>
                        <?php else: ?>
                            <?php foreach ($upcomingArrivals as $arrival): ?>
                                <div class="d-flex align-items-center gap-3 py-3 border-bottom">
                                    <div class="stat-icon">
                                        <i class="bi bi-person-check"></i>
                                    </div>
                                    <div class="flex-grow-1">
                                        <div class="fw-semibold"><?= e($arrival['customer_name']) ?></div>
                                        <div class="muted small">
                                            <?= e($arrival['booking_reference']) ?>
                                            · <?= (int) $arrival['adults'] ?> adult(s)
                                            <?php if ((int) $arrival['children'] > 0): ?>
                                                · <?= (int) $arrival['children'] ?> child(ren)
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="text-end">
                                        <div class="fw-semibold">
                                            <?= e(date('d M', strtotime($arrival['check_in']))) ?>
                                        </div>
                                        <div class="muted small">Check-in</div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>
            </div>

        </div>

        <footer class="text-center muted small py-4">
            Tavulani Accommodation Management · <?= date('Y') ?>
        </footer>

    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body>
</html>
