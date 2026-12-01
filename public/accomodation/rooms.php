<?php
require_once __DIR__ . '/../../app/bootstrap.php';


require_once __DIR__ . '/includes/permissions.php';

$userId = (int) $_SESSION['user_id'];
$userRole = $_SESSION['user_role'] ?? '';

$propertyId = (int) ($_GET['property_id'] ?? 0);

$access = accommodation_require_permission(
    $pdo,
    $userId,
    $userRole,
    $propertyId,
    'rooms.view'
);

$canManageRooms = accommodation_can($access, 'rooms.manage');

if (
    !isset($_SESSION['user_id']) ||
    !in_array($_SESSION['user_role'] ?? '', ['accommodation_owner', 'accommodation_staff'], true)
) {
    header('Location: ../customer/login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$role = $_SESSION['user_role'];

$userId = (int) $_SESSION['user_id'];
$role = $_SESSION['user_role'] ?? '';
$errors = [];
$success = '';

if (empty($_SESSION['accommodation_csrf'])) {
    $_SESSION['accommodation_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['accommodation_csrf'];

/*
|--------------------------------------------------------------------------
| Load accommodations the user can access
|--------------------------------------------------------------------------
*/
$sql = "
    SELECT a.id, a.name, a.total_rooms,
           CASE
               WHEN a.owner_user_id = :owner_id THEN 1
               ELSE 0
           END AS is_owner,
           (
               SELECT s.staff_role
               FROM accommodation_staff s
               WHERE s.accommodation_id = a.id
                 AND s.user_id = :staff_user_id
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
";

$stmt = $pdo->prepare($sql);
$stmt->execute([
    'owner_id' => $userId,
    'staff_user_id' => $userId,
    'owner_check' => $userId,
    'staff_check' => $userId
]);
$accommodations = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$accommodations) {
    exit('No accommodation is linked to your account.');
}

$requestedPropertyId = (int) ($_GET['property_id'] ?? $_POST['property_id'] ?? 0);
$currentProperty = null;

foreach ($accommodations as $property) {
    if ((int) $property['id'] === $requestedPropertyId) {
        $currentProperty = $property;
        break;
    }
}

if (!$currentProperty) {
    $currentProperty = $accommodations[0];
}

$propertyId = (int) $currentProperty['id'];

$canManage = $role === 'accommodation_owner'
    ? (int) $currentProperty['is_owner'] === 1
    : in_array($currentProperty['staff_role'], ['manager'], true);

/*
|--------------------------------------------------------------------------
| Handle room type forms
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrf, $submittedToken)) {
        $errors[] = 'Your session token is invalid. Refresh the page and try again.';
    } elseif (!$canManage) {
        $errors[] = 'You do not have permission to manage room types for this accommodation.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'set_property_total') {
            $propertyTotal = filter_var($_POST['property_total_rooms'] ?? null, FILTER_VALIDATE_INT);
            if ($propertyTotal === false || $propertyTotal < 1 || $propertyTotal > 5000) {
                $errors[] = 'Enter a valid total number of physical rooms (1–5000).';
            } else {
                $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(total_rooms),0) FROM room_types WHERE accommodation_id = :id AND status = 'active'");
                $sumStmt->execute(['id' => $propertyId]);
                $configured = (int) $sumStmt->fetchColumn();
                if ($propertyTotal < $configured) {
                    $errors[] = 'The property total cannot be lower than the rooms already allocated to active room types (' . $configured . ').';
                } else {
                    $setStmt = $pdo->prepare('UPDATE accommodations SET total_rooms = :total WHERE id = :id');
                    $setStmt->execute(['total' => $propertyTotal, 'id' => $propertyId]);
                    header('Location: rooms.php?property_id=' . $propertyId . '&saved=1');
                    exit;
                }
            }
        } elseif ($action === 'save') {
            $roomTypeId = (int) ($_POST['room_type_id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $maxGuests = (int) ($_POST['max_guests'] ?? 1);
            $bedDetails = trim($_POST['bed_details'] ?? '');
            $basePrice = $_POST['base_price'] ?? '';
            $currency = strtoupper(trim($_POST['currency'] ?? 'ZAR'));
            $totalRooms = (int) ($_POST['total_rooms'] ?? 1);
            $amenities = trim($_POST['amenities'] ?? '');
            $status = $_POST['status'] ?? 'active';

            if ($name === '') {
                $errors[] = 'Room type name is required.';
            }

            if ($maxGuests < 1) {
                $errors[] = 'Maximum guests must be at least 1.';
            }

            if (!is_numeric($basePrice) || (float) $basePrice < 0) {
                $errors[] = 'Enter a valid room price.';
            }

            if ($totalRooms < 1 || $totalRooms > 5000) {
                $errors[] = 'Each room type must contain between 1 and 5000 rooms.';
            }

            if (!preg_match('/^[A-Z]{3}$/', $currency)) {
                $errors[] = 'Enter a valid three-letter currency code, such as ZAR.';
            }

            if (!in_array($status, ['active', 'inactive'], true)) {
                $errors[] = 'Invalid room type status.';
            }

            if (!$errors && $status === 'active') {
                $sumSql = "SELECT COALESCE(SUM(total_rooms),0) FROM room_types WHERE accommodation_id = :id AND status = 'active' AND id <> :room_id";
                $sumStmt = $pdo->prepare($sumSql);
                $sumStmt->execute(['id' => $propertyId, 'room_id' => $roomTypeId]);
                $otherRooms = (int) $sumStmt->fetchColumn();
                $propertyTotal = (int) ($currentProperty['total_rooms'] ?? 0);
                if ($propertyTotal < 1) {
                    $errors[] = 'Set the property total number of rooms before adding room types.';
                } elseif (($otherRooms + $totalRooms) > $propertyTotal) {
                    $errors[] = 'This would allocate ' . ($otherRooms + $totalRooms) . ' rooms across active room types, exceeding the property total of ' . $propertyTotal . '. Increase the property total first or reduce the room type quantities.';
                }
            }

            if (!$errors && $roomTypeId > 0) {
                $reservedStmt = $pdo->prepare('SELECT COALESCE(MAX(booked_rooms),0) FROM room_inventory WHERE room_type_id = :room_id');
                $reservedStmt->execute(['room_id' => $roomTypeId]);
                $maximumReserved = (int)$reservedStmt->fetchColumn();
                if ($totalRooms < $maximumReserved) {
                    $errors[] = 'You cannot set this room type below ' . $maximumReserved . ' rooms because that many rooms are already reserved on at least one date.';
                }
            }

            if (!$errors) {
                $data = [
                    'name' => $name,
                    'description' => $description,
                    'max_guests' => $maxGuests,
                    'bed_details' => $bedDetails,
                    'base_price' => (float) $basePrice,
                    'currency' => $currency,
                    'total_rooms' => $totalRooms,
                    'amenities' => $amenities,
                    'status' => $status
                ];

                if ($roomTypeId > 0) {
                    $check = $pdo->prepare(
                        'SELECT id FROM room_types
                         WHERE id = :id AND accommodation_id = :accommodation_id'
                    );
                    $check->execute([
                        'id' => $roomTypeId,
                        'accommodation_id' => $propertyId
                    ]);

                    if (!$check->fetch()) {
                        $errors[] = 'The selected room type was not found.';
                    } else {
                        $update = $pdo->prepare("
                            UPDATE room_types
                            SET name = :name,
                                description = :description,
                                max_guests = :max_guests,
                                bed_details = :bed_details,
                                base_price = :base_price,
                                currency = :currency,
                                total_rooms = :total_rooms,
                                amenities = :amenities,
                                status = :status,
                                updated_at = CURRENT_TIMESTAMP
                            WHERE id = :id
                              AND accommodation_id = :accommodation_id
                        ");

                        $data['id'] = $roomTypeId;
                        $data['accommodation_id'] = $propertyId;
                        $update->execute($data);
                        $syncInventory = $pdo->prepare('UPDATE room_inventory SET total_rooms = :total WHERE room_type_id = :room_id AND booked_rooms <= :total');
                        $syncInventory->execute(['total' => $totalRooms, 'room_id' => $roomTypeId]);

                        header('Location: rooms.php?property_id=' . $propertyId . '&saved=1');
                        exit;
                    }
                } else {
                    $insert = $pdo->prepare("
                        INSERT INTO room_types (
                            accommodation_id, name, description, max_guests,
                            bed_details, base_price, currency, total_rooms,
                            amenities, status, created_at, updated_at
                        ) VALUES (
                            :accommodation_id, :name, :description, :max_guests,
                            :bed_details, :base_price, :currency, :total_rooms,
                            :amenities, :status, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
                        )
                    ");

                    $data['accommodation_id'] = $propertyId;
                    $insert->execute($data);
                    $newRoomTypeId = (int)$pdo->lastInsertId();
                    $seedInventory = $pdo->prepare('INSERT INTO room_inventory (room_type_id, inventory_date, total_rooms, booked_rooms, is_closed) VALUES (:room_id, :inventory_date, :total_rooms, 0, 0) ON DUPLICATE KEY UPDATE total_rooms = VALUES(total_rooms)');
                    $startDate = new DateTimeImmutable('today');
                    for ($day = 0; $day < 365; $day++) {
                        $seedInventory->execute([
                            'room_id' => $newRoomTypeId,
                            'inventory_date' => $startDate->modify('+' . $day . ' days')->format('Y-m-d'),
                            'total_rooms' => $totalRooms
                        ]);
                    }

                    header('Location: rooms.php?property_id=' . $propertyId . '&saved=1');
                    exit;
                }
            }
        } elseif ($action === 'change_status') {
            $roomTypeId = (int) ($_POST['room_type_id'] ?? 0);
            $newStatus = $_POST['new_status'] ?? '';

            if (!in_array($newStatus, ['active', 'inactive'], true)) {
                $errors[] = 'Invalid room type status.';
            } elseif ($newStatus === 'active') {
                $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(total_rooms),0) FROM room_types WHERE accommodation_id = :id AND status = 'active' AND id <> :room_id");
                $sumStmt->execute(['id' => $propertyId, 'room_id' => $roomTypeId]);
                $otherRooms = (int) $sumStmt->fetchColumn();
                $roomStmt = $pdo->prepare('SELECT total_rooms FROM room_types WHERE id = :id AND accommodation_id = :accommodation_id');
                $roomStmt->execute(['id' => $roomTypeId, 'accommodation_id' => $propertyId]);
                $target = $roomStmt->fetchColumn();
                if ($target === false || $otherRooms + (int)$target > (int)($currentProperty['total_rooms'] ?? 0)) {
                    $errors[] = 'Cannot activate this room type because its quantity would exceed the property total.';
                }
            }
            if (!$errors) {
                $update = $pdo->prepare("
                    UPDATE room_types
                    SET status = :status,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id
                      AND accommodation_id = :accommodation_id
                ");

                $update->execute([
                    'status' => $newStatus,
                    'id' => $roomTypeId,
                    'accommodation_id' => $propertyId
                ]);

                header('Location: rooms.php?property_id=' . $propertyId . '&saved=1');
                exit;
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Load room types for the selected accommodation
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT id, name, description, max_guests, bed_details,
           base_price, currency, total_rooms, amenities, status
    FROM room_types
    WHERE accommodation_id = :accommodation_id
    ORDER BY created_at DESC
");
$stmt->execute(['accommodation_id' => $propertyId]);
$roomTypes = $stmt->fetchAll(PDO::FETCH_ASSOC);

$editRoom = null;
$editId = (int) ($_GET['edit'] ?? 0);

if ($editId > 0) {
    foreach ($roomTypes as $room) {
        if ((int) $room['id'] === $editId) {
            $editRoom = $room;
            break;
        }
    }
}

if (isset($_GET['saved'])) {
    $success = 'Room type changes saved successfully.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Room Types | Accommodation Portal</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">

    <style>
        :root {
            --green: #198754;
            --green-dark: #146c43;
            --sidebar-width: 255px;
            --page-bg: #f5f7f9;
        }

        body {
            margin: 0;
            background: var(--page-bg);
            color: #253238;
            font-family: "Segoe UI", sans-serif;
        }

        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            z-index: 1000;
            width: var(--sidebar-width);
            padding: 25px 16px;
            color: white;
            background: #153d35;
            overflow-y: auto;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 21px;
            font-weight: 700;
            padding: 0 12px 25px;
            color: #fff;
        }

        .sidebar-section {
            padding: 12px 12px 7px;
            color: #a9c6bb;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .sidebar a {
            display: flex;
            gap: 12px;
            align-items: center;
            padding: 11px 14px;
            margin-bottom: 4px;
            border-radius: 8px;
            border-left: 3px solid transparent;
            color: #e5f2eb;
            text-decoration: none;
            font-size: 14px;
            transition: background .15s ease, color .15s ease;
        }

        .sidebar a i { font-size: 17px; }

        .sidebar a:hover {
            color: white;
            background: rgba(255,255,255,.09);
        }

        .sidebar a.active {
            color: white;
            background: rgba(255,255,255,.13);
            border-left-color: #63d6a1;
            font-weight: 600;
        }

        .main {
            margin-left: var(--sidebar-width);
            padding: 30px;
            min-width: 0;
        }

        .topbar, .panel, .room-card {
            background: white;
            border: 1px solid #e7ebee;
            border-radius: 13px;
        }

        .topbar {
            padding: 18px 22px;
            margin-bottom: 25px;
        }

        .panel {
            padding: 24px;
            margin-bottom: 24px;
        }

        .room-card {
            padding: 22px;
            height: 100%;
        }

        .room-icon {
            width: 48px;
            height: 48px;
            display: grid;
            place-items: center;
            border-radius: 12px;
            background: #e5f4eb;
            color: var(--green-dark);
            font-size: 23px;
        }

        .muted { color: #738087; }
        .btn-success { background: var(--green); }
        .form-label { font-weight: 600; font-size: 14px; }

        @media (max-width: 991px) {
            .sidebar {
                position: relative;
                width: 100%;
                max-height: none;
                padding: 18px;
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 3px 8px;
            }
            .brand, .sidebar-section, .sidebar hr { grid-column: 1 / -1; }
            .brand { padding-bottom: 10px; }
            .sidebar-section { padding-top: 8px; }
            .sidebar a { margin-bottom: 2px; }
            .main { margin-left: 0; padding: 18px; }
        }
        @media (max-width: 575px) {
            .sidebar { grid-template-columns: 1fr; }
            .brand, .sidebar-section, .sidebar hr { grid-column: 1; }
        }
    </style>
</head>
<body>

<aside class="sidebar">
    <div class="brand"><i class="bi bi-buildings"></i><span>StayEase</span></div>

    <div class="sidebar-section">Workspace</div>
    <a href="dashboard.php?property_id=<?= $propertyId ?>">
        <i class="bi bi-grid"></i> Dashboard
    </a>
    <a href="accommodations.php?property_id=<?= $propertyId ?>">
        <i class="bi bi-building"></i> Property Details
    </a>
    <a class="active" href="rooms.php?property_id=<?= $propertyId ?>">
        <i class="bi bi-door-open"></i> Rooms
    </a>
    <a href="availability.php?property_id=<?= $propertyId ?>">
        <i class="bi bi-calendar-check"></i> Availability
    </a>

    <div class="sidebar-section">Reservations</div>
    <a href="bookings.php?property_id=<?= $propertyId ?>">
        <i class="bi bi-journal-check"></i> Bookings
    </a>
    <a href="payments.php?property_id=<?= $propertyId ?>">
        <i class="bi bi-credit-card"></i> Payments
    </a>

    <div class="sidebar-section">Business</div>
    <a href="photos.php?property_id=<?= $propertyId ?>">
        <i class="bi bi-images"></i> Photos
    </a>
    <a href="staff.php?property_id=<?= $propertyId ?>">
        <i class="bi bi-people"></i> Staff
    </a>
    <a href="reports.php?property_id=<?= $propertyId ?>">
        <i class="bi bi-bar-chart"></i> Reports
    </a>

    <div class="sidebar-section">Account</div>
    <a href="settings.php?property_id=<?= $propertyId ?>">
        <i class="bi bi-gear"></i> Settings
    </a>
    <hr class="border-light opacity-25">
    <a href="../customer/logout.php">
        <i class="bi bi-box-arrow-right"></i> Sign Out
    </a>
</aside>

<main class="main">
    <div class="topbar d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h4 class="mb-1">Room Types</h4>
            <div class="muted small">Manage the rooms and accommodation options you offer.</div>
        </div>

        <form method="GET" class="d-flex align-items-center gap-2">
            <label for="property_id" class="small fw-semibold">Property</label>
            <select name="property_id" id="property_id" class="form-select"
                    onchange="this.form.submit()">
                <?php foreach ($accommodations as $property): ?>
                    <option value="<?= (int) $property['id'] ?>"
                        <?= (int) $property['id'] === $propertyId ? 'selected' : '' ?>>
                        <?= htmlspecialchars($property['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success">
            <i class="bi bi-check-circle me-2"></i><?= htmlspecialchars($success) ?>
        </div>
    <?php endif; ?>

    <?php foreach ($errors as $error): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
    <?php endforeach; ?>

    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h5 class="mb-1"><?= htmlspecialchars($currentProperty['name']) ?></h5>
            <div class="muted small"><?= count($roomTypes) ?> room type(s) configured</div>
        </div>

        <?php if ($canManage): ?>
            <a href="rooms.php?property_id=<?= $propertyId ?>#room-form"
               class="btn btn-success">
                <i class="bi bi-plus-lg me-1"></i> Add Room Type
            </a>
        <?php endif; ?>
    </div>

    <section class="panel mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div><h5 class="mb-1">Property room capacity</h5><div class="muted small">Total physical rooms across all room types: <strong><?= (int)($currentProperty['total_rooms'] ?? 0) ?></strong>. Active room types currently allocate <strong><?= (int)array_sum(array_map(static fn($r) => $r['status'] === 'active' ? (int)$r['total_rooms'] : 0, $roomTypes)) ?></strong>.</div></div>
            <?php if ($canManage): ?><form method="post" class="d-flex flex-wrap gap-2 align-items-end" action="rooms.php?property_id=<?= $propertyId ?>">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>"><input type="hidden" name="action" value="set_property_total"><input type="hidden" name="property_id" value="<?= $propertyId ?>">
                <div><label class="form-label small mb-1">Total physical rooms</label><input class="form-control" type="number" name="property_total_rooms" min="1" max="5000" required value="<?= (int)($currentProperty['total_rooms'] ?? 0) ?>"></div><button class="btn btn-outline-primary" type="submit">Save total</button>
            </form><?php endif; ?>
        </div>
    </section>

    <?php if ($canManage): ?>
    <section class="panel" id="room-form">
        <h5 class="mb-1"><?= $editRoom ? 'Edit Room Type' : 'Add a Room Type' ?></h5>
        <p class="muted small mb-4">
            Set the room details, nightly price, capacity and number of rooms.
        </p>

        <form method="POST" action="rooms.php?property_id=<?= $propertyId ?>#room-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="property_id" value="<?= $propertyId ?>">
            <input type="hidden" name="room_type_id"
                   value="<?= (int) ($editRoom['id'] ?? 0) ?>">

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">Room Type Name *</label>
                    <input type="text" name="name" class="form-control" required
                           maxlength="150"
                           placeholder="e.g. Standard Double Room"
                           value="<?= htmlspecialchars($editRoom['name'] ?? '') ?>">
                </div>

                <div class="col-md-3">
                    <label class="form-label">Maximum Guests *</label>
                    <input type="number" name="max_guests" class="form-control"
                           min="1" required
                           value="<?= (int) ($editRoom['max_guests'] ?? 2) ?>">
                </div>

                <div class="col-md-3">
                    <label class="form-label">Total Rooms *</label>
                    <input type="number" name="total_rooms" class="form-control"
                           min="0" required
                           value="<?= (int) ($editRoom['total_rooms'] ?? 1) ?>">
                </div>

                <div class="col-md-8">
                    <label class="form-label">Description</label>
                    <textarea name="description" class="form-control" rows="3"
                              placeholder="Describe this room type"><?= htmlspecialchars($editRoom['description'] ?? '') ?></textarea>
                </div>

                <div class="col-md-4">
                    <label class="form-label">Bed Details</label>
                    <input type="text" name="bed_details" class="form-control"
                           placeholder="e.g. 1 double bed"
                           value="<?= htmlspecialchars($editRoom['bed_details'] ?? '') ?>">
                </div>

                <div class="col-md-4">
                    <label class="form-label">Nightly Base Price *</label>
                    <input type="number" name="base_price" class="form-control"
                           min="0" step="0.01" required
                           value="<?= htmlspecialchars((string) ($editRoom['base_price'] ?? '')) ?>">
                </div>

                <div class="col-md-4">
                    <label class="form-label">Currency</label>
                    <input type="text" name="currency" class="form-control"
                           maxlength="3" required
                           value="<?= htmlspecialchars($editRoom['currency'] ?? 'ZAR') ?>">
                    <div class="form-text">Use a currency code, e.g. ZAR.</div>
                </div>

                <div class="col-md-4">
                    <label class="form-label">Status</label>
                    <select name="status" class="form-select">
                        <option value="active"
                            <?= ($editRoom['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>
                            Active
                        </option>
                        <option value="inactive"
                            <?= ($editRoom['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>
                            Inactive
                        </option>
                    </select>
                </div>

                <div class="col-12">
                    <label class="form-label">Amenities</label>
                    <textarea name="amenities" class="form-control" rows="2"
                              placeholder="e.g. Wi-Fi, air conditioning, TV, private bathroom"><?= htmlspecialchars($editRoom['amenities'] ?? '') ?></textarea>
                    <div class="form-text">Separate amenities with commas.</div>
                </div>

                <div class="col-12 d-flex gap-2">
                    <button type="submit" class="btn btn-success">
                        <i class="bi bi-check-lg me-1"></i>
                        <?= $editRoom ? 'Save Changes' : 'Create Room Type' ?>
                    </button>

                    <?php if ($editRoom): ?>
                        <a class="btn btn-outline-secondary"
                           href="rooms.php?property_id=<?= $propertyId ?>">
                            Cancel
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </section>
    <?php else: ?>
        <div class="alert alert-info">
            You have view-only access to this accommodation's room types.
        </div>
    <?php endif; ?>

    <h5 class="mb-3">Configured Room Types</h5>

    <?php if (!$roomTypes): ?>
        <div class="panel text-center py-5">
            <i class="bi bi-door-open display-4 text-secondary"></i>
            <h5 class="mt-3">No room types yet</h5>
            <p class="muted mb-0">Add your first room type using the form above.</p>
        </div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach ($roomTypes as $room): ?>
                <div class="col-xl-6">
                    <div class="room-card">
                        <div class="d-flex justify-content-between gap-3">
                            <div class="d-flex gap-3">
                                <div class="room-icon">
                                    <i class="bi bi-door-closed"></i>
                                </div>
                                <div>
                                    <h5 class="mb-1"><?= htmlspecialchars($room['name']) ?></h5>
                                    <div class="muted small">
                                        <?= htmlspecialchars($room['bed_details'] ?: 'Bed details not specified') ?>
                                    </div>
                                </div>
                            </div>

                            <span class="badge <?= $room['status'] === 'active' ? 'text-bg-success' : 'text-bg-secondary' ?> align-self-start">
                                <?= htmlspecialchars(ucfirst($room['status'])) ?>
                            </span>
                        </div>

                        <p class="muted mt-3 mb-3">
                            <?= htmlspecialchars($room['description'] ?: 'No description added yet.') ?>
                        </p>

                        <div class="row g-3 mb-3">
                            <div class="col-4">
                                <div class="muted small">Nightly price</div>
                                <strong>
                                    <?= htmlspecialchars($room['currency']) ?>
                                    <?= number_format((float) $room['base_price'], 2) ?>
                                </strong>
                            </div>
                            <div class="col-4">
                                <div class="muted small">Max guests</div>
                                <strong><i class="bi bi-people me-1"></i><?= (int) $room['max_guests'] ?></strong>
                            </div>
                            <div class="col-4">
                                <div class="muted small">Total rooms</div>
                                <strong><?= (int) $room['total_rooms'] ?></strong>
                            </div>
                        </div>

                        <?php if (!empty($room['amenities'])): ?>
                            <div class="small mb-3">
                                <strong>Amenities:</strong>
                                <?= htmlspecialchars($room['amenities']) ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($canManage): ?>
                            <div class="d-flex flex-wrap gap-2 border-top pt-3">
                                <a class="btn btn-sm btn-outline-success"
                                   href="rooms.php?property_id=<?= $propertyId ?>&edit=<?= (int) $room['id'] ?>#room-form">
                                    <i class="bi bi-pencil me-1"></i>Edit
                                </a>

                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                                    <input type="hidden" name="action" value="change_status">
                                    <input type="hidden" name="property_id" value="<?= $propertyId ?>">
                                    <input type="hidden" name="room_type_id" value="<?= (int) $room['id'] ?>">
                                    <input type="hidden" name="new_status"
                                           value="<?= $room['status'] === 'active' ? 'inactive' : 'active' ?>">

                                    <button type="submit" class="btn btn-sm btn-outline-secondary">
                                        <?= $room['status'] === 'active' ? 'Deactivate' : 'Activate' ?>
                                    </button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
