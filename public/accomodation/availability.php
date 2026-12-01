
<?php
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/includes/permissions.php';

/*
|--------------------------------------------------------------------------
| Authentication
|--------------------------------------------------------------------------
*/
if (
    !isset($_SESSION['user_id']) ||
    !in_array($_SESSION['user_role'] ?? '', [
        'accommodation_owner',
        'accommodation_staff'
    ], true)
) {
    header('Location: ../customer/login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$userRole = $_SESSION['user_role'] ?? '';

$errors = [];
$success = '';

/*
|--------------------------------------------------------------------------
| CSRF protection
|--------------------------------------------------------------------------
*/
if (empty($_SESSION['accommodation_csrf'])) {
    $_SESSION['accommodation_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['accommodation_csrf'];

/*
|--------------------------------------------------------------------------
| Load accommodations available to this user
|--------------------------------------------------------------------------
*/
$propertyStmt = $pdo->prepare("
    SELECT
        a.id,
        a.name,
        a.owner_user_id,
        CASE WHEN a.owner_user_id = :owner_id THEN 1 ELSE 0 END AS is_owner,
        (
            SELECT s.staff_role
            FROM accommodation_staff s
            WHERE s.accommodation_id = a.id
              AND s.user_id = :staff_id
              AND s.status = 'active'
            LIMIT 1
        ) AS staff_role
    FROM accommodations a
    WHERE a.owner_user_id = :owner_check
       OR EXISTS (
            SELECT 1
            FROM accommodation_staff s2
            WHERE s2.accommodation_id = a.id
              AND s2.user_id = :staff_check
              AND s2.status = 'active'
       )
    ORDER BY a.name
");

$propertyStmt->execute([
    'owner_id' => $userId,
    'staff_id' => $userId,
    'owner_check' => $userId,
    'staff_check' => $userId
]);

$properties = $propertyStmt->fetchAll(PDO::FETCH_ASSOC);

if (!$properties) {
    http_response_code(403);
    exit('No accommodation is linked to your account.');
}

$requestedPropertyId = (int) (
    $_GET['property_id'] ?? $_POST['property_id'] ?? 0
);

$currentProperty = null;

foreach ($properties as $item) {
    if ((int) $item['id'] === $requestedPropertyId) {
        $currentProperty = $item;
        break;
    }
}

if (!$currentProperty) {
    $currentProperty = $properties[0];
}

$propertyId = (int) $currentProperty['id'];

/*
|--------------------------------------------------------------------------
| Enforce page permission
|--------------------------------------------------------------------------
*/
$access = accommodation_require_permission(
    $pdo,
    $userId,
    $userRole,
    $propertyId,
    'availability.view'
);

$canManage = accommodation_can($access, 'availability.manage');

/*
|--------------------------------------------------------------------------
| Date range
|--------------------------------------------------------------------------
*/
$today = new DateTimeImmutable('today');
$startDate = $today->format('Y-m-d');
$endDate = $today->modify('+29 days')->format('Y-m-d');

$selectedDate = $_GET['date'] ?? $startDate;

$dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate);

if (
    !$dateObject ||
    $dateObject->format('Y-m-d') !== $selectedDate ||
    $selectedDate < $startDate ||
    $selectedDate > $endDate
) {
    $selectedDate = $startDate;
}

/*
|--------------------------------------------------------------------------
| Save availability
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrf, $submittedToken)) {
        $errors[] = 'Your session token is invalid. Refresh the page and try again.';
    } elseif (!$canManage) {
        http_response_code(403);
        exit('You do not have permission to manage availability.');
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'save_inventory') {
            $roomTypeId = (int) ($_POST['room_type_id'] ?? 0);
            $inventoryDate = trim($_POST['inventory_date'] ?? '');
            $totalRooms = filter_var(
                $_POST['total_rooms'] ?? null,
                FILTER_VALIDATE_INT
            );

            $priceInput = trim($_POST['price_override'] ?? '');
            $isClosed = isset($_POST['is_closed']) ? 1 : 0;

            $inventoryDateObject = DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $inventoryDate
            );

            if (
                !$inventoryDateObject ||
                $inventoryDateObject->format('Y-m-d') !== $inventoryDate ||
                $inventoryDate < $startDate ||
                $inventoryDate > $endDate
            ) {
                $errors[] = 'Select a date within the displayed 30-day calendar.';
            }

            if ($totalRooms === false || $totalRooms < 0) {
                $errors[] = 'Total rooms must be zero or greater.';
            }

            $priceOverride = null;

            if ($priceInput !== '') {
                if (!is_numeric($priceInput) || (float) $priceInput < 0) {
                    $errors[] = 'Enter a valid price override or leave it blank.';
                } else {
                    $priceOverride = (float) $priceInput;
                }
            }

            /*
             * Confirm that this room type belongs to the selected property.
             */
            $roomStmt = $pdo->prepare("
                SELECT id, total_rooms
                FROM room_types
                WHERE id = :room_type_id
                  AND accommodation_id = :accommodation_id
                  AND status = 'active'
                LIMIT 1
            ");

            $roomStmt->execute([
                'room_type_id' => $roomTypeId,
                'accommodation_id' => $propertyId
            ]);

            $roomType = $roomStmt->fetch(PDO::FETCH_ASSOC);

            if (!$roomType) {
                $errors[] = 'The selected room type was not found for this accommodation.';
            }

            if (!$errors) {
                /*
                 * Calculate reservations for this room type on this date.
                 * Different placeholders avoid PDO HY093 errors.
                 */
                $bookingCheck = $pdo->prepare("
                    SELECT COALESCE(SUM(bi.room_quantity), 0)
                    FROM booking_items bi
                    INNER JOIN bookings b
                        ON b.id = bi.booking_id
                    WHERE bi.room_type_id = :room_type_id
                      AND b.check_in <= :check_in_date
                      AND b.check_out > :check_out_date
                      AND b.status IN (
                          'pending_accommodation_approval',
                          'awaiting_payment',
                          'confirmed',
                          'checked_in'
                      )
                ");

                $bookingCheck->execute([
                    'room_type_id' => $roomTypeId,
                    'check_in_date' => $inventoryDate,
                    'check_out_date' => $inventoryDate
                ]);

                $bookedRooms = (int) $bookingCheck->fetchColumn();

                if ($totalRooms < $bookedRooms) {
                    $errors[] = "Total rooms cannot be less than the {$bookedRooms} rooms already reserved for this date.";
                }
            }

            if (!$errors) {
                /*
                 * Transaction protects the inventory update.
                 * ON DUPLICATE KEY UPDATE requires the existing
                 * unique key on (room_type_id, inventory_date).
                 */
                try {
                    $pdo->beginTransaction();

                    $inventoryStmt = $pdo->prepare("
                        INSERT INTO room_inventory (
                            room_type_id,
                            inventory_date,
                            total_rooms,
                            booked_rooms,
                            price_override,
                            is_closed
                        ) VALUES (
                            :room_type_id,
                            :inventory_date,
                            :total_rooms,
                            :booked_rooms,
                            :price_override,
                            :is_closed
                        )
                        ON DUPLICATE KEY UPDATE
                            total_rooms = VALUES(total_rooms),
                            price_override = VALUES(price_override),
                            is_closed = VALUES(is_closed)
                    ");

                    $inventoryStmt->execute([
                        'room_type_id' => $roomTypeId,
                        'inventory_date' => $inventoryDate,
                        'total_rooms' => $totalRooms,
                        'booked_rooms' => $bookedRooms,
                        'price_override' => $priceOverride,
                        'is_closed' => $isClosed
                    ]);

                    $pdo->commit();

                    header(
                        'Location: availability.php?property_id=' .
                        $propertyId .
                        '&date=' . urlencode($inventoryDate) .
                        '&saved=1'
                    );
                    exit;
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log('Availability save failed: ' . $e->getMessage());
                    $errors[] = 'Availability could not be saved. Please try again.';
                }
            }
        } else {
            $errors[] = 'Invalid request.';
        }
    }
}

/*
|--------------------------------------------------------------------------
| Load active room types
|--------------------------------------------------------------------------
*/
$roomStmt = $pdo->prepare("
    SELECT
        id,
        name,
        total_rooms,
        base_price,
        currency
    FROM room_types
    WHERE accommodation_id = :accommodation_id
      AND status = 'active'
    ORDER BY name
");

$roomStmt->execute([
    'accommodation_id' => $propertyId
]);

$roomTypes = $roomStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Load all inventory records in the next 30 days
|--------------------------------------------------------------------------
*/
/*
 * Build the calendar dates in PHP instead of relying on room_inventory rows.
 * Otherwise dates with no saved inventory record are missing from the SQL
 * result, and the fallback rows incorrectly show zero reservations.
 */
$dateSelects = [];
$dateParams = [
    'accommodation_id' => $propertyId
];

for ($i = 0; $i < 30; $i++) {
    $placeholder = 'calendar_date_' . $i;
    $dateValue = $today->modify("+{$i} days")->format('Y-m-d');
    $dateSelects[] = "SELECT :{$placeholder} AS inventory_date";
    $dateParams[$placeholder] = $dateValue;
}

$dateSql = implode("\nUNION ALL\n", $dateSelects);

$calendarSql = "
    SELECT
        rt.id AS room_type_id,
        rt.name AS room_name,
        rt.total_rooms AS default_total,
        rt.base_price,
        rt.currency,
        d.inventory_date,
        COALESCE(ri.total_rooms, rt.total_rooms) AS total_rooms,
        COALESCE(ri.booked_rooms, 0) AS booked_rooms,
        ri.price_override,
        COALESCE(ri.is_closed, 0) AS is_closed,
        COALESCE((
            SELECT SUM(bi.room_quantity)
            FROM booking_items bi
            INNER JOIN bookings b ON b.id = bi.booking_id
            WHERE bi.room_type_id = rt.id
              AND b.check_in <= d.inventory_date
              AND b.check_out > d.inventory_date
              AND b.status IN (
                  'pending_accommodation_approval',
                  'awaiting_payment',
                  'confirmed',
                  'checked_in'
              )
        ), 0) AS active_booking_rooms
    FROM room_types rt
    CROSS JOIN (
        {$dateSql}
    ) d
    LEFT JOIN room_inventory ri
        ON ri.room_type_id = rt.id
       AND ri.inventory_date = d.inventory_date
    WHERE rt.accommodation_id = :accommodation_id
      AND rt.status = 'active'
    ORDER BY d.inventory_date, rt.name
";

$calendarStmt = $pdo->prepare($calendarSql);
$calendarStmt->execute($dateParams);
$existingRows = $calendarStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Index existing rows and fill missing dates
|--------------------------------------------------------------------------
*/
$calendar = [];

foreach ($existingRows as $row) {
    $date = $row['inventory_date'];
    $roomId = (int) $row['room_type_id'];

    $calendar[$date][$roomId] = $row;
}

foreach ($roomTypes as $room) {
    $roomId = (int) $room['id'];

    for ($i = 0; $i < 30; $i++) {
        $date = $today->modify("+{$i} days")->format('Y-m-d');

        if (!isset($calendar[$date][$roomId])) {
            $calendar[$date][$roomId] = [
                'room_type_id' => $roomId,
                'room_name' => $room['name'],
                'default_total' => (int) $room['total_rooms'],
                'base_price' => $room['base_price'],
                'currency' => $room['currency'],
                'inventory_date' => $date,
                'total_rooms' => (int) $room['total_rooms'],
                'booked_rooms' => 0,
                'price_override' => null,
                'is_closed' => 0,
                'active_booking_rooms' => 0
            ];
        }
    }
}

/*
|--------------------------------------------------------------------------
| Ensure dates and room types are displayed in order
|--------------------------------------------------------------------------
*/
ksort($calendar);

foreach ($calendar as &$dateRows) {
    uasort($dateRows, function ($a, $b) {
        return strcasecmp($a['room_name'], $b['room_name']);
    });
}
unset($dateRows);

/*
|--------------------------------------------------------------------------
| Messages and escaping helper
|--------------------------------------------------------------------------
*/
if (isset($_GET['saved'])) {
    $success = 'Availability updated successfully.';
}

function availability_escape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$firstName = $_SESSION['first_name'] ?? 'Accommodation user';
$accessRole = $access['access_role'] ?? 'staff';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Availability Calendar | Tavulani</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css"
          rel="stylesheet">

    <style>
        :root {
            --green: #198754;
            --green-dark: #146c43;
            --sidebar: #10251e;
            --light: #f5f7f6;
            --border: #e4e9e6;
            --muted: #74817b;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            background: var(--light);
            color: #26352e;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: 255px;
            padding: 25px 16px;
            overflow-y: auto;
            background: var(--sidebar);
            color: white;
            z-index: 1000;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 0 12px 28px;
            font-size: 21px;
            font-weight: 800;
        }

        .brand-icon {
            display: grid;
            place-items: center;
            width: 40px;
            height: 40px;
            background: var(--green);
            border-radius: 12px;
        }

        .nav-heading {
            padding: 18px 12px 8px;
            color: #9eafa7;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .side-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 11px 12px;
            margin-bottom: 4px;
            border-radius: 9px;
            color: #d5e1da;
            text-decoration: none;
            font-size: 13px;
        }

        .side-link:hover,
        .side-link.active {
            background: #ffffff15;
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
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            flex-wrap: wrap;
            padding: 20px 30px;
            background: white;
            border-bottom: 1px solid var(--border);
        }

        .content {
            padding: 30px;
        }

        .muted { color: var(--muted); }

        .panel {
            background: white;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 22px;
            margin-bottom: 22px;
        }

        .stat-card {
            padding: 20px;
            height: 100%;
            background: white;
            border: 1px solid var(--border);
            border-radius: 14px;
        }

        .stat-icon {
            display: grid;
            place-items: center;
            width: 43px;
            height: 43px;
            border-radius: 12px;
            background: #e5f4eb;
            color: var(--green-dark);
            font-size: 20px;
        }

        .form-label {
            font-size: 13px;
            font-weight: 600;
        }

        .form-control,
        .form-select {
            min-height: 42px;
            border-color: #dce4df;
            border-radius: 8px;
        }

        .table-wrap {
            overflow-x: auto;
            border: 1px solid var(--border);
            border-radius: 12px;
        }

        .table {
            min-width: 850px;
            margin: 0;
            vertical-align: middle;
        }

        .table thead th {
            padding: 14px;
            background: #f6f8f7;
            color: #65746c;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: .5px;
            white-space: nowrap;
        }

        .table tbody td {
            padding: 13px 14px;
            font-size: 13px;
        }

        .badge-open {
            background: #e0f5e8;
            color: #167244;
        }

        .badge-closed {
            background: #fde8e7;
            color: #a82b2b;
        }

        .btn-success {
            background: var(--green);
            border-color: var(--green);
        }

        .btn-success:hover {
            background: var(--green-dark);
            border-color: var(--green-dark);
        }

        @media (max-width: 900px) {
            .sidebar {
                position: static;
                width: 100%;
                max-height: none;
            }

            .main { margin-left: 0; }
            .content { padding: 18px; }
            .topbar { padding: 18px; }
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
    <a class="brand" href="dashboard.php?property_id=<?= (int) $propertyId ?>">
        <span class="brand-icon"><i class="bi bi-buildings"></i></span>
        <span>Tavulani<small class="d-block fw-normal" style="font-size:11px;color:#b8d0c6">Property Management</small></span>
    </a>
    <nav class="sidebar-nav">
        <div class="nav-heading">Workspace</div>
        <a class="side-link" href="dashboard.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-grid-1x2"></i> Dashboard</a>
        <a class="side-link" href="accommodations.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-building"></i> Property Details</a>
        <a class="side-link" href="rooms.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-door-closed"></i> Rooms &amp; Room Types</a>
        <a class="side-link active" aria-current="page" href="availability.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-calendar3"></i> Availability Calendar</a>
        <div class="nav-heading">Reservations</div>
        <a class="side-link" href="bookings.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-calendar-check"></i> Manage Bookings</a>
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

<div class="main">

    <header class="topbar">
        <div>
            <h5 class="fw-bold mb-1">Availability Calendar</h5>
            <div class="muted small">
                Manage room inventory, daily prices and closed dates.
            </div>
        </div>

        <div class="d-flex align-items-center gap-3 flex-wrap">
            <form method="get" action="availability.php"
                  class="d-flex align-items-center gap-2">
                <label for="property_id" class="small fw-semibold">
                    Property
                </label>

                <select name="property_id"
                        id="property_id"
                        class="form-select"
                        onchange="this.form.submit()">
                    <?php foreach ($properties as $item): ?>
                        <option value="<?= (int) $item['id'] ?>"
                            <?= (int) $item['id'] === $propertyId ? 'selected' : '' ?>>
                            <?= availability_escape($item['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </header>

    <main class="content">

        <div class="mb-4">
            <h1 class="h3 fw-bold mb-2">Room Availability</h1>
            <p class="muted mb-0">
                <?= availability_escape($currentProperty['name']) ?>
                · <?= $today->format('d M Y') ?> – <?= $today->modify('+29 days')->format('d M Y') ?>
            </p>
        </div>

        <?php if ($success !== ''): ?>
            <div class="alert alert-success">
                <i class="bi bi-check-circle me-2"></i>
                <?= availability_escape($success) ?>
            </div>
        <?php endif; ?>

        <?php if ($errors): ?>
            <div class="alert alert-danger">
                <strong>Please check the following:</strong>
                <ul class="mb-0 mt-2">
                    <?php foreach ($errors as $error): ?>
                        <li><?= availability_escape($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php
        $totalRoomTypes = count($roomTypes);
        $totalRooms = 0;

        foreach ($roomTypes as $room) {
            $totalRooms += (int) $room['total_rooms'];
        }

        $closedDatesCount = 0;
        $reservedRoomNights = 0;

        foreach ($calendar as $dateRows) {
            foreach ($dateRows as $row) {
                if ((int) $row['is_closed'] === 1) {
                    $closedDatesCount++;
                }

                $reservedRoomNights += (int) $row['active_booking_rooms'];
            }
        }
        ?>

        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between">
                        <div>
                            <div class="muted small">Active room types</div>
                            <div class="fs-3 fw-bold mt-2">
                                <?= $totalRoomTypes ?>
                            </div>
                        </div>
                        <div class="stat-icon">
                            <i class="bi bi-door-closed"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between">
                        <div>
                            <div class="muted small">Default room inventory</div>
                            <div class="fs-3 fw-bold mt-2">
                                <?= $totalRooms ?>
                            </div>
                        </div>
                        <div class="stat-icon">
                            <i class="bi bi-buildings"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between">
                        <div>
                            <div class="muted small">Reserved room-nights</div>
                            <div class="fs-3 fw-bold mt-2">
                                <?= $reservedRoomNights ?>
                            </div>
                        </div>
                        <div class="stat-icon">
                            <i class="bi bi-calendar-check"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between">
                        <div>
                            <div class="muted small">Closed room-dates</div>
                            <div class="fs-3 fw-bold mt-2">
                                <?= $closedDatesCount ?>
                            </div>
                        </div>
                        <div class="stat-icon">
                            <i class="bi bi-calendar-x"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($canManage): ?>
            <section class="panel">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <div class="stat-icon">
                        <i class="bi bi-sliders"></i>
                    </div>
                    <div>
                        <h2 class="h5 fw-bold mb-1">Update Availability</h2>
                        <div class="small muted">
                            Set the room count, optional daily price and closure status.
                        </div>
                    </div>
                </div>

                <form method="post" class="mt-4">
                    <input type="hidden" name="csrf_token"
                           value="<?= availability_escape($csrf) ?>">

                    <input type="hidden" name="property_id"
                           value="<?= $propertyId ?>">

                    <input type="hidden" name="action"
                           value="save_inventory">

                    <div class="row g-3">
                        <div class="col-md-6 col-xl-3">
                            <label class="form-label" for="room_type_id">
                                Room type
                            </label>

                            <select name="room_type_id" id="room_type_id"
                                    class="form-select" required>
                                <option value="">Choose room type</option>
                                <?php foreach ($roomTypes as $room): ?>
                                    <option value="<?= (int) $room['id'] ?>">
                                        <?= availability_escape($room['name']) ?>
                                        (<?= (int) $room['total_rooms'] ?> default rooms)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6 col-xl-3">
                            <label class="form-label" for="inventory_date">
                                Date
                            </label>

                            <select name="inventory_date" id="inventory_date"
                                    class="form-select" required>
                                <?php for ($i = 0; $i < 30; $i++):
                                    $dateOption = $today->modify("+{$i} days");
                                    $dateValue = $dateOption->format('Y-m-d');
                                ?>
                                    <option value="<?= $dateValue ?>"
                                        <?= $dateValue === $selectedDate ? 'selected' : '' ?>>
                                        <?= $dateOption->format('D, d M Y') ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>

                        <div class="col-md-6 col-xl-2">
                            <label class="form-label" for="total_rooms">
                                Total rooms available
                            </label>

                            <input type="number" min="0" step="1"
                                   name="total_rooms" id="total_rooms"
                                   class="form-control" required>
                        </div>

                        <div class="col-md-6 col-xl-2">
                            <label class="form-label" for="price_override">
                                Daily price override
                            </label>

                            <input type="number" min="0" step="0.01"
                                   name="price_override" id="price_override"
                                   class="form-control"
                                   placeholder="Use base price">
                        </div>

                        <div class="col-md-6 col-xl-2 d-flex align-items-end">
                            <div class="form-check mb-2">
                                <input class="form-check-input"
                                       type="checkbox"
                                       name="is_closed"
                                       value="1"
                                       id="is_closed">

                                <label class="form-check-label fw-semibold"
                                       for="is_closed">
                                    Close this date
                                </label>
                            </div>
                        </div>

                        <div class="col-12">
                            <button type="submit" class="btn btn-success px-4">
                                <i class="bi bi-check2-circle me-1"></i>
                                Save Availability
                            </button>
                        </div>
                    </div>
                </form>
            </section>
        <?php else: ?>
            <div class="alert alert-info">
                <i class="bi bi-info-circle me-2"></i>
                You have read-only access to availability for this accommodation.
            </div>
        <?php endif; ?>

        <section class="panel">
            <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap mb-3">
                <div>
                    <h2 class="h5 fw-bold mb-1">30-Day Calendar</h2>
                    <p class="muted small mb-0">
                        Inventory and reservation counts for each room type and date.
                    </p>
                </div>

                <form method="get" class="d-flex align-items-center gap-2">
                    <input type="hidden" name="property_id"
                           value="<?= $propertyId ?>">

                    <label class="small fw-semibold" for="calendar_date">
                        View date
                    </label>

                    <select name="date" id="calendar_date"
                            class="form-select"
                            onchange="this.form.submit()">
                        <?php for ($i = 0; $i < 30; $i++):
                            $dateOption = $today->modify("+{$i} days");
                            $dateValue = $dateOption->format('Y-m-d');
                        ?>
                            <option value="<?= $dateValue ?>"
                                <?= $dateValue === $selectedDate ? 'selected' : '' ?>>
                                <?= $dateOption->format('d M Y') ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </form>
            </div>

            <?php if (!$roomTypes): ?>
                <div class="text-center py-5">
                    <i class="bi bi-door-closed fs-1 muted"></i>
                    <h3 class="h6 fw-bold mt-3">No active room types</h3>
                    <p class="muted small mb-0">
                        Add an active room type before managing availability.
                    </p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table table-hover">
                        <thead>
                        <tr>
                            <th>Date</th>
                            <th>Room type</th>
                            <th>Total rooms</th>
                            <th>Reserved</th>
                            <th>Remaining</th>
                            <th>Nightly price</th>
                            <th>Status</th>
                            <?php if ($canManage): ?>
                                <th>Action</th>
                            <?php endif; ?>
                        </tr>
                        </thead>

                        <tbody>
                        <?php foreach ($calendar as $date => $dateRows): ?>
                            <?php foreach ($dateRows as $roomId => $row): ?>
                                <?php
                                $reserved = (int) $row['active_booking_rooms'];
                                $inventoryTotal = (int) $row['total_rooms'];
                                $remaining = max(0, $inventoryTotal - $reserved);

                                $isClosed = (int) $row['is_closed'] === 1;
                                $price = $row['price_override'] !== null
                                    ? (float) $row['price_override']
                                    : (float) $row['base_price'];

                                $currency = $row['currency'] ?: 'ZAR';
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold">
                                            <?= date('D, d M Y', strtotime($date)) ?>
                                        </div>
                                    </td>

                                    <td class="fw-semibold">
                                        <?= availability_escape($row['room_name']) ?>
                                    </td>

                                    <td><?= $inventoryTotal ?></td>
                                    <td><?= $reserved ?></td>

                                    <td>
                                        <span class="fw-bold <?= $remaining === 0 ? 'text-danger' : 'text-success' ?>">
                                            <?= $remaining ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= availability_escape($currency) ?>
                                        <?= number_format($price, 2) ?>
                                        <?php if ($row['price_override'] !== null): ?>
                                            <div class="small muted">Custom price</div>
                                        <?php else: ?>
                                            <div class="small muted">Base price</div>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if ($isClosed): ?>
                                            <span class="badge badge-closed">Closed</span>
                                        <?php elseif ($remaining === 0): ?>
                                            <span class="badge text-bg-secondary">Fully booked</span>
                                        <?php else: ?>
                                            <span class="badge badge-open">Available</span>
                                        <?php endif; ?>
                                    </td>

                                    <?php if ($canManage): ?>
                                        <td>
                                            <button type="button"
                                                    class="btn btn-outline-success btn-sm"
                                                    onclick="editAvailability(
                                                        <?= (int) $roomId ?>,
                                                        '<?= availability_escape($date) ?>',
                                                        <?= $inventoryTotal ?>,
                                                        <?= $row['price_override'] !== null ? json_encode((float) $row['price_override']) : 'null' ?>,
                                                        <?= $isClosed ? 'true' : 'false' ?>
                                                    )">
                                                <i class="bi bi-pencil-square me-1"></i>
                                                Edit
                                            </button>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <div class="small muted">
            <i class="bi bi-shield-check me-1"></i>
            Availability changes are restricted by your accommodation permissions.
            Reserved rooms are calculated from active bookings.
        </div>

    </main>
</div>

<script>
function editAvailability(roomTypeId, date, totalRooms, priceOverride, isClosed) {
    const roomSelect = document.getElementById('room_type_id');
    const dateSelect = document.getElementById('inventory_date');
    const totalInput = document.getElementById('total_rooms');
    const priceInput = document.getElementById('price_override');
    const closedInput = document.getElementById('is_closed');

    if (!roomSelect || !dateSelect || !totalInput) {
        return;
    }

    roomSelect.value = roomTypeId;
    dateSelect.value = date;
    totalInput.value = totalRooms;
    priceInput.value = priceOverride === null ? '' : priceOverride;
    closedInput.checked = isClosed;

    document.getElementById('room_type_id').scrollIntoView({
        behavior: 'smooth',
        block: 'center'
    });

    roomSelect.focus();
}
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body>
</html>