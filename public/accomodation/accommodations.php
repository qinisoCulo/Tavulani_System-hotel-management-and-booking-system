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

function ae(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$propertyId = filter_input(INPUT_GET, 'property_id', FILTER_VALIDATE_INT);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedId = filter_input(INPUT_POST, 'property_id', FILTER_VALIDATE_INT);
    if ($postedId !== false && $postedId !== null) {
        $propertyId = (int) $postedId;
    }
}

if (!$propertyId || $propertyId < 1) {
    http_response_code(400);
    exit('Invalid property selected. Please return to the dashboard.');
}

$access = accommodation_require_permission(
    $pdo,
    $userId,
    $userRole,
    (int) $propertyId,
    'property.view'
);
$canEdit = accommodation_can($access, 'property.edit');

/*
 * Load the property only after the shared permission helper confirms access.
 */
$stmt = $pdo->prepare("
    SELECT *
    FROM accommodations
    WHERE id = :property_id
    LIMIT 1
");
$stmt->execute(['property_id' => $propertyId]);
$property = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$property) {
    http_response_code(403);
    exit('You are not authorised to access this property.');
}

$message = '';
$messageType = 'success';

/*
 * Update property details.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string) ($_SESSION['accommodation_csrf'] ?? '');
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');

    if ($csrf === '' || !hash_equals($csrf, $submittedToken)) {
        http_response_code(419);
        exit('Your form session has expired. Refresh the page and try again.');
    }

    if (!$canEdit) {
        http_response_code(403);
        exit('Your staff role does not allow property edits.');
    }

    $name = trim((string) ($_POST['name'] ?? ''));
    $type = (string) ($_POST['accommodation_type'] ?? '');
    $description = trim((string) ($_POST['description'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $address = trim((string) ($_POST['address_line'] ?? ''));
    $city = trim((string) ($_POST['city'] ?? ''));
    $province = trim((string) ($_POST['province'] ?? ''));
    $country = trim((string) ($_POST['country'] ?? 'South Africa'));
    $postalCode = trim((string) ($_POST['postal_code'] ?? ''));
    $latitudeInput = trim((string) ($_POST['latitude'] ?? ''));
    $longitudeInput = trim((string) ($_POST['longitude'] ?? ''));
    $latitude = $latitudeInput === '' ? null : filter_var($latitudeInput, FILTER_VALIDATE_FLOAT);
    $longitude = $longitudeInput === '' ? null : filter_var($longitudeInput, FILTER_VALIDATE_FLOAT);
    $checkIn = trim((string) ($_POST['check_in_time'] ?? ''));
    $checkOut = trim((string) ($_POST['check_out_time'] ?? ''));
    $cancellation = trim((string) ($_POST['cancellation_policy'] ?? ''));

    $allowedTypes = [
        'hotel', 'bed_and_breakfast', 'guesthouse', 'lodge',
        'self_catering', 'hostel', 'resort', 'other'
    ];

    $errors = [];

    if ($name === '' || mb_strlen($name) > 180) {
        $errors[] = 'Enter a property name of up to 180 characters.';
    }

    if (!in_array($type, $allowedTypes, true)) {
        $errors[] = 'Select a valid accommodation type.';
    }

    if ($city === '' || mb_strlen($city) > 100) {
        $errors[] = 'Enter a city of up to 100 characters.';
    }

    if ($country === '' || mb_strlen($country) > 100) {
        $errors[] = 'Enter a country of up to 100 characters.';
    }

    if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190)) {
        $errors[] = 'Enter a valid email address.';
    }

    if (mb_strlen($phone) > 30 || mb_strlen($address) > 190 ||
        mb_strlen($postalCode) > 20 || mb_strlen($province) > 100) {
        $errors[] = 'One or more contact or address fields exceed their allowed length.';
    }

    if (($latitudeInput !== '' && ($latitude === false || $latitude < -90 || $latitude > 90)) ||
        ($longitudeInput !== '' && ($longitude === false || $longitude < -180 || $longitude > 180))) {
        $errors[] = 'Enter valid coordinates: latitude -90 to 90 and longitude -180 to 180.';
    }
    if (($latitudeInput === '') !== ($longitudeInput === '')) {
        $errors[] = 'Enter both latitude and longitude, or leave both blank.';
    }

    foreach (['check-in' => $checkIn, 'check-out' => $checkOut] as $label => $time) {
        if ($time !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
            $errors[] = 'Enter a valid ' . $label . ' time.';
        }
    }

    if (!$errors) {
        /*
         * Only editable property fields are updated.
         * Approval status, owner, and slug remain unchanged.
         */
        $update = $pdo->prepare("
            UPDATE accommodations
            SET name = :name,
                accommodation_type = :type,
                description = :description,
                email = :email,
                phone = :phone,
                address_line = :address,
                city = :city,
                province = :province,
                country = :country,
                postal_code = :postal_code,
                latitude = :latitude,
                longitude = :longitude,
                check_in_time = :check_in,
                check_out_time = :check_out,
                cancellation_policy = :cancellation
            WHERE id = :property_id
              AND (
                  owner_user_id = :owner_id
                  OR EXISTS (
                      SELECT 1
                      FROM accommodation_staff ast
                      WHERE ast.accommodation_id = accommodations.id
                        AND ast.user_id = :staff_id
                        AND ast.staff_role = 'manager'
                        AND ast.status = 'active'
                  )
              )
        ");

        $update->execute([
            'name' => $name,
            'type' => $type,
            'description' => $description !== '' ? $description : null,
            'email' => $email !== '' ? $email : null,
            'phone' => $phone !== '' ? $phone : null,
            'address' => $address !== '' ? $address : null,
            'city' => $city,
            'province' => $province !== '' ? $province : null,
            'country' => $country,
            'postal_code' => $postalCode !== '' ? $postalCode : null,
            'latitude' => $latitude === false ? null : $latitude,
            'longitude' => $longitude === false ? null : $longitude,
            'check_in' => $checkIn !== '' ? $checkIn : null,
            'check_out' => $checkOut !== '' ? $checkOut : null,
            'cancellation' => $cancellation !== '' ? $cancellation : null,
            'property_id' => $propertyId,
            'owner_id' => $userId,
            'staff_id' => $userId,
        ]);

        header('Location: accommodations.php?property_id=' . $propertyId . '&saved=1');
        exit;
    }

    $message = implode(' ', $errors);
    $messageType = 'danger';

    // Preserve submitted values so the user can correct validation errors.
    $property = array_merge($property, [
        'name' => $name,
        'accommodation_type' => $type,
        'description' => $description,
        'email' => $email,
        'phone' => $phone,
        'address_line' => $address,
        'city' => $city,
        'province' => $province,
        'country' => $country,
        'postal_code' => $postalCode,
        'latitude' => $latitudeInput,
        'longitude' => $longitudeInput,
        'check_in_time' => $checkIn,
        'check_out_time' => $checkOut,
        'cancellation_policy' => $cancellation,
    ]);
}

if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $message = 'Property details saved successfully.';
}

if (empty($_SESSION['accommodation_csrf'])) {
    $_SESSION['accommodation_csrf'] = bin2hex(random_bytes(32));
}

$types = [
    'hotel' => 'Hotel',
    'bed_and_breakfast' => 'Bed & Breakfast',
    'guesthouse' => 'Guesthouse',
    'lodge' => 'Lodge',
    'self_catering' => 'Self-catering',
    'hostel' => 'Hostel',
    'resort' => 'Resort',
    'other' => 'Other',
];

$firstName = explode(' ', trim((string) ($_SESSION['user_name'] ?? 'User')))[0];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Property Details | StayEase</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        :root {
            --green: #176b55;
            --sidebar: #153d35;
            --page: #f4f7f6;
            --border: #e5ebe8;
        }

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
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 11px;
            margin-bottom: 28px;
            padding: 0 8px;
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
        }

        .nav-heading {
            margin: 20px 10px 9px;
            color: #a8c1b8;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.3px;
            text-transform: uppercase;
        }

        .side-link {
            display: flex;
            gap: 12px;
            align-items: center;
            margin: 3px 0;
            padding: 11px 12px;
            border-radius: 9px;
            color: #d4e2dc;
            text-decoration: none;
        }

        .side-link i { width: 19px; font-size: 17px; }

        .side-link:hover, .side-link.active {
            background: #ffffff19;
            color: white;
        }

        .side-link.active { box-shadow: inset 3px 0 #75d3aa; }

        .main { margin-left: 255px; min-height: 100vh; }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            padding: 18px 30px;
            background: white;
            border-bottom: 1px solid var(--border);
        }

        .content { padding: 30px; }

        .panel {
            background: white;
            border: 1px solid var(--border);
            border-radius: 14px;
            box-shadow: 0 3px 14px #203a3010;
        }

        .panel-heading {
            padding: 20px 23px;
            border-bottom: 1px solid var(--border);
        }

        .panel-body { padding: 23px; }

        .form-label { font-weight: 600; }

        .form-control, .form-select {
            min-height: 43px;
            border-color: #dce5e0;
            border-radius: 8px;
        }

        textarea.form-control { min-height: 110px; }

        .form-control:focus, .form-select:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 .2rem #176b551a;
        }

        .btn-primary {
            background: var(--green);
            border-color: var(--green);
        }

        .btn-primary:hover {
            background: #105441;
            border-color: #105441;
        }

        .muted { color: #77847f; }

        @media(max-width: 991px) {
            .sidebar {
                position: static;
                width: 100%;
            }

            .main { margin-left: 0; }

            .sidebar nav {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 3px;
            }

            .nav-heading { grid-column: 1 / -1; }

            .topbar {
                align-items: flex-start;
                flex-direction: column;
                padding: 16px 20px;
            }

            .content { padding: 20px; }
        }

        @media(max-width: 575px) {
            .sidebar nav { grid-template-columns: 1fr; }
            .content { padding: 14px; }
            .panel-body, .panel-heading { padding: 17px; }
        }
    
        /* Shared StayEase sidebar styling, aligned with reports.php */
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
        <span>StayEase<small class="d-block fw-normal" style="font-size:11px;color:#b8d0c6">Property Management</small></span>
    </a>
    <nav class="sidebar-nav">
        <div class="nav-heading">Workspace</div>
        <a class="side-link" href="dashboard.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-grid-1x2"></i> Dashboard</a>
        <a class="side-link active" aria-current="page" href="accommodations.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-building"></i> Property Details</a>
        <a class="side-link" href="rooms.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-door-closed"></i> Rooms &amp; Room Types</a>
        <a class="side-link" href="availability.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-calendar3"></i> Availability Calendar</a>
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
            <div class="fw-bold">Property Details</div>
            <div class="muted small">Manage your property information</div>
        </div>
        <div class="text-end">
            <div class="fw-semibold"><?= ae($firstName) ?></div>
            <div class="muted small"><?= ae(ucwords(str_replace('_', ' ', $access['access_role']))) ?></div>
        </div>
    </header>

    <main class="content">
        <div class="mb-4">
            <a href="dashboard.php?property_id=<?= (int) $propertyId ?>"
               class="text-decoration-none muted">
                <i class="bi bi-arrow-left me-1"></i> Back to Dashboard
            </a>
            <h1 class="h3 fw-bold mt-3 mb-2"><?= ae($property['name']) ?></h1>
            <p class="muted mb-0">Keep your accommodation details accurate and up to date.</p>
        </div>

        <?php if ($message !== ''): ?>
            <div class="alert alert-<?= ae($messageType) ?>"><?= ae($message) ?></div>
        <?php endif; ?>

        <?php if (!$canEdit): ?>
            <div class="alert alert-info">
                Your current staff role allows you to view these details but not edit them.
            </div>
        <?php endif; ?>

        <form method="post" action="accommodations.php?property_id=<?= (int) $propertyId ?>">
            <input type="hidden" name="csrf_token" value="<?= ae($_SESSION['accommodation_csrf']) ?>">
            <input type="hidden" name="property_id" value="<?= (int) $propertyId ?>">

            <section class="panel mb-4">
                <div class="panel-heading">
                    <h2 class="h6 fw-bold mb-1">Basic Information</h2>
                    <div class="muted small">The details customers use to identify your property.</div>
                </div>

                <div class="panel-body">
                    <div class="row g-3">
                        <div class="col-md-7">
                            <label for="name" class="form-label">Property Name *</label>
                            <input class="form-control" id="name" name="name" required maxlength="180"
                                   value="<?= ae($property['name']) ?>" <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>

                        <div class="col-md-5">
                            <label for="accommodation_type" class="form-label">Accommodation Type *</label>
                            <select class="form-select" id="accommodation_type" name="accommodation_type"
                                    required <?= !$canEdit ? 'disabled' : '' ?>>
                                <?php foreach ($types as $value => $label): ?>
                                    <option value="<?= ae($value) ?>"
                                        <?= $property['accommodation_type'] === $value ? 'selected' : '' ?>>
                                        <?= ae($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-12">
                            <label for="description" class="form-label">Description</label>
                            <textarea class="form-control" id="description" name="description"
                                      rows="5" <?= !$canEdit ? 'disabled' : '' ?>><?= ae($property['description']) ?></textarea>
                            <div class="form-text">Describe your accommodation, facilities and guest experience.</div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel mb-4">
                <div class="panel-heading">
                    <h2 class="h6 fw-bold mb-1">Contact Information</h2>
                    <div class="muted small">How guests can contact your property.</div>
                </div>

                <div class="panel-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="email" class="form-label">Property Email</label>
                            <input type="email" class="form-control" id="email" name="email"
                                   maxlength="190" value="<?= ae($property['email']) ?>"
                                   <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>

                        <div class="col-md-6">
                            <label for="phone" class="form-label">Contact Number</label>
                            <input type="tel" class="form-control" id="phone" name="phone"
                                   maxlength="30" value="<?= ae($property['phone']) ?>"
                                   <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel mb-4">
                <div class="panel-heading">
                    <h2 class="h6 fw-bold mb-1">Property Address</h2>
                    <div class="muted small">The physical location of your accommodation.</div>
                </div>

                <div class="panel-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label for="address_line" class="form-label">Street Address</label>
                            <input class="form-control" id="address_line" name="address_line"
                                   maxlength="190" value="<?= ae($property['address_line']) ?>"
                                   <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>

                        <div class="col-md-6">
                            <label for="city" class="form-label">City *</label>
                            <input class="form-control" id="city" name="city" required maxlength="100"
                                   value="<?= ae($property['city']) ?>" <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>

                        <div class="col-md-6">
                            <label for="province" class="form-label">Province / State</label>
                            <input class="form-control" id="province" name="province" maxlength="100"
                                   value="<?= ae($property['province']) ?>" <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>

                        <div class="col-md-6">
                            <label for="country" class="form-label">Country *</label>
                            <input class="form-control" id="country" name="country" required maxlength="100"
                                   value="<?= ae($property['country']) ?>" <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>

                        <div class="col-md-6">
                            <label for="postal_code" class="form-label">Postal Code</label>
                            <input class="form-control" id="postal_code" name="postal_code" maxlength="20"
                                   value="<?= ae($property['postal_code']) ?>" <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>

                        <div class="col-md-6">
                            <label for="latitude" class="form-label">Map Latitude</label>
                            <input type="number" step="any" min="-90" max="90" class="form-control" id="latitude" name="latitude"
                                   value="<?= ae($property['latitude'] ?? '') ?>" placeholder="e.g. -28.1234567" <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>
                        <div class="col-md-6">
                            <label for="longitude" class="form-label">Map Longitude</label>
                            <input type="number" step="any" min="-180" max="180" class="form-control" id="longitude" name="longitude"
                                   value="<?= ae($property['longitude'] ?? '') ?>" placeholder="e.g. 31.1234567" <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>
                        <div class="col-12">
                            <div class="form-text">Enter the exact coordinates from Google Maps. Customers will see the map and Get Directions link when both coordinates are saved.</div>
                            <?php if (is_numeric($property['latitude'] ?? null) && is_numeric($property['longitude'] ?? null)): ?>
                                <a class="btn btn-sm btn-outline-primary mt-2" href="https://www.google.com/maps?q=<?= rawurlencode((string)$property['latitude'] . ',' . (string)$property['longitude']) ?>" target="_blank" rel="noopener noreferrer">Preview location on Google Maps</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel mb-4">
                <div class="panel-heading">
                    <h2 class="h6 fw-bold mb-1">Guest Policies</h2>
                    <div class="muted small">Set arrival, departure and cancellation expectations.</div>
                </div>

                <div class="panel-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="check_in_time" class="form-label">Check-in Time</label>
                            <input type="time" class="form-control" id="check_in_time" name="check_in_time"
                                   value="<?= ae($property['check_in_time'] ? substr((string) $property['check_in_time'], 0, 5) : '') ?>"
                                   <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>

                        <div class="col-md-6">
                            <label for="check_out_time" class="form-label">Check-out Time</label>
                            <input type="time" class="form-control" id="check_out_time" name="check_out_time"
                                   value="<?= ae($property['check_out_time'] ? substr((string) $property['check_out_time'], 0, 5) : '') ?>"
                                   <?= !$canEdit ? 'disabled' : '' ?>>
                        </div>

                        <div class="col-12">
                            <label for="cancellation_policy" class="form-label">Cancellation Policy</label>
                            <textarea class="form-control" id="cancellation_policy" name="cancellation_policy"
                                      rows="4" <?= !$canEdit ? 'disabled' : '' ?>><?= ae($property['cancellation_policy']) ?></textarea>
                        </div>
                    </div>
                </div>
            </section>

            <div class="d-flex justify-content-end gap-2 mb-5">
                <a href="dashboard.php?property_id=<?= (int) $propertyId ?>"
                   class="btn btn-outline-secondary">Cancel</a>

                <?php if ($canEdit): ?>
                    <button type="submit" class="btn btn-primary px-4">
                        <i class="bi bi-check2-circle me-1"></i> Save Changes
                    </button>
                <?php endif; ?>
            </div>
        </form>
    </main>
</div>
</body>
</html>
