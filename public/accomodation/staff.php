<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/includes/permissions.php';

if (
    empty($_SESSION['user_id']) ||
    !in_array($_SESSION['user_role'] ?? '', [
        'accommodation_owner',
        'accommodation_staff'
    ], true)
) {
    header('Location: ../customer/login.php');
    exit;
}

$userId   = (int) $_SESSION['user_id'];
$userRole = (string) $_SESSION['user_role'];

if (empty($_SESSION['accommodation_csrf'])) {
    $_SESSION['accommodation_csrf'] = bin2hex(random_bytes(32));
}

function staff_h(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$message = trim((string) ($_GET['message'] ?? ''));
$messageType = in_array(
    $_GET['type'] ?? '',
    ['success', 'danger', 'warning'],
    true
) ? (string) $_GET['type'] : 'success';

$propertyId = filter_input(INPUT_GET, 'property_id', FILTER_VALIDATE_INT);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedPropertyId = filter_input(INPUT_POST, 'property_id', FILTER_VALIDATE_INT);

    if ($postedPropertyId) {
        $propertyId = $postedPropertyId;
    }
}

/*
|--------------------------------------------------------------------------
| Load accommodations managed by this user
|--------------------------------------------------------------------------
*/
$propertiesStmt = $pdo->prepare("
    SELECT DISTINCT a.id, a.name
    FROM accommodations a
    WHERE a.owner_user_id = :owner_id
       OR EXISTS (
            SELECT 1
            FROM accommodation_staff s
            WHERE s.accommodation_id = a.id
              AND s.user_id = :staff_id
              AND s.staff_role = 'manager'
              AND s.status = 'active'
       )
    ORDER BY a.name ASC
");

$propertiesStmt->execute([
    'owner_id' => $userId,
    'staff_id' => $userId
]);

$properties = $propertiesStmt->fetchAll(PDO::FETCH_ASSOC);

$selectedProperty = null;
$staffMembers = [];
$counts = [
    'active' => 0,
    'invited' => 0,
    'disabled' => 0
];

/*
|--------------------------------------------------------------------------
| Validate selected accommodation and permission
|--------------------------------------------------------------------------
*/
if ($propertyId && $propertyId > 0) {
    foreach ($properties as $property) {
        if ((int) $property['id'] === (int) $propertyId) {
            $selectedProperty = $property;
            break;
        }
    }

    if (!$selectedProperty) {
        http_response_code(403);
        exit('You do not manage this accommodation.');
    }

    accommodation_require_permission(
        $pdo,
        $userId,
        $userRole,
        (int) $propertyId,
        'staff.manage'
    );

    $listStmt = $pdo->prepare("
        SELECT
            s.id AS assignment_id,
            s.staff_role,
            s.status AS assignment_status,
            s.created_at,
            u.id AS user_id,
            u.full_name,
            u.email,
            u.phone,
            u.status AS user_status,
            u.last_login_at
        FROM accommodation_staff s
        INNER JOIN users u ON u.id = s.user_id
        WHERE s.accommodation_id = :accommodation_id
        ORDER BY
            u.full_name ASC,
            s.id ASC
    ");

    $listStmt->execute([
        'accommodation_id' => (int) $propertyId
    ]);

    $staffMembers = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($staffMembers as $member) {
        $status = $member['assignment_status'];

        if (isset($counts[$status])) {
            $counts[$status]++;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Management | Accommodation Dashboard</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css"
          rel="stylesheet">

    <style>
        :root {
            --green: #198754;
            --green-dark: #146c43;
            --brown: #6f4e37;
            --page-bg: #f5f7f8;
            --border: #e5e9ec;
        }

        body {
            background: var(--page-bg);
            color: #25313b;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        * { box-sizing: border-box; }

        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: 255px;
            overflow-y: auto;
            padding: 25px 16px;
            background: #153d35;
            color: #fff;
            z-index: 1030;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 0 9px 27px;
            color: #fff;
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

        .side-link i { width: 19px; font-size: 17px; }
        .side-link:hover, .side-link.active { background: #ffffff19; color: #fff; }
        .side-link.active { box-shadow: inset 3px 0 #75d3aa; }

        .page-container {
            max-width: 1450px;
            margin: 0 auto 0 255px;
            padding: 30px 22px;
        }

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 25px;
        }

        .page-heading h1 {
            font-size: 27px;
            font-weight: 750;
            margin-bottom: 5px;
        }

        .muted {
            color: #74808a;
        }

        .panel {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 24px;
            margin-bottom: 24px;
            box-shadow: 0 3px 12px rgba(0,0,0,.025);
        }

        .panel-title {
            font-size: 18px;
            font-weight: 700;
            margin-bottom: 5px;
        }

        .form-label {
            font-weight: 600;
            font-size: 13px;
        }

        .form-control, .form-select {
            min-height: 44px;
            border-color: #dce2e6;
        }

        .btn-success {
            background: var(--green);
            border-color: var(--green);
        }

        .btn-success:hover {
            background: var(--green-dark);
            border-color: var(--green-dark);
        }

        .stat-card {
            background: white;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 18px;
            height: 100%;
        }

        .stat-number {
            font-size: 27px;
            font-weight: 750;
        }

        .stat-label {
            font-size: 13px;
            color: #74808a;
        }

        .table th {
            font-size: 12px;
            color: #66737d;
            text-transform: uppercase;
            white-space: nowrap;
            background: #f8fafb;
            padding: 14px;
        }

        .table td {
            padding: 14px;
            vertical-align: middle;
        }

        .table form {
            margin: 0;
        }

        .status-badge {
            display: inline-block;
            border-radius: 30px;
            padding: 5px 10px;
            font-size: 12px;
            font-weight: 650;
        }

        .status-active {
            background: #d9f3e4;
            color: #146c43;
        }

        .status-invited {
            background: #fff0c2;
            color: #795b00;
        }

        .status-disabled {
            background: #f8d7da;
            color: #842029;
        }

        .staff-name {
            font-weight: 650;
        }

        .small-note {
            font-size: 12px;
            color: #77838d;
        }

        @media (max-width: 768px) {
            .sidebar {
                position: relative;
                width: 100%;
                max-height: none;
                padding: 16px 12px;
            }

            .brand { padding: 0 8px 12px; }
            .sidebar-nav { display: flex; flex-wrap: wrap; gap: 4px; }
            .nav-heading { width: 100%; margin-top: 10px; }
            .side-link { padding: 9px 10px; margin: 0; }
            .page-container {
                margin-left: 0;
                padding: 18px 12px;
            }

            .panel {
                padding: 17px;
            }

            .page-heading h1 {
                font-size: 23px;
            }
        }
    </style>
</head>

<body>
<aside class="sidebar">
    <a class="brand" href="dashboard.php<?= $propertyId ? '?property_id=' . (int) $propertyId : '' ?>">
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
        <a class="side-link" href="bookings.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-calendar-check"></i> Manage Bookings</a>
        <a class="side-link" href="payments.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-credit-card"></i> Payments &amp; Revenue</a>
        <div class="nav-heading">Business</div>
        <a class="side-link" href="gallery.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-images"></i> Property Photos</a>
        <a class="side-link active" aria-current="page" href="staff.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-people"></i> Staff Management</a>
        <a class="side-link" href="reports.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-bar-chart"></i> Reports</a>
        <a class="side-link" href="settings.php?property_id=<?= (int) $propertyId ?>"><i class="bi bi-gear"></i> Settings</a>
        <div class="nav-heading">Account</div>
        <a class="side-link" href="../customer/logout.php"><i class="bi bi-box-arrow-left"></i> Sign Out</a>
    </nav>
</aside>
<div class="page-container">

    <div class="page-heading">
        <div>
            <h1><i class="bi bi-people me-2 text-success"></i>Staff Management</h1>
            <div class="muted">
                Create staff accounts and control access to your accommodation.
            </div>
        </div>

        <?php if ($selectedProperty): ?>
            <span class="badge text-bg-success p-2">
                <?= staff_h($selectedProperty['name']) ?>
            </span>
        <?php endif; ?>
    </div>

    <?php if ($message !== ''): ?>
        <div class="alert alert-<?= staff_h($messageType) ?> alert-dismissible fade show">
            <?= staff_h($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (!$selectedProperty): ?>

        <div class="panel">
            <h2 class="panel-title">Select an accommodation</h2>
            <p class="muted mb-4">
                Choose the accommodation whose staff you want to manage.
            </p>

            <?php if (!$properties): ?>
                <div class="alert alert-warning mb-0">
                    No accommodation managed by you was found.
                </div>
            <?php else: ?>
                <form method="GET">
                    <label for="property_id" class="form-label">Accommodation</label>
                    <div class="d-flex gap-2 flex-wrap">
                        <select name="property_id" id="property_id"
                                class="form-select" required style="max-width:500px">
                            <option value="">Choose accommodation</option>
                            <?php foreach ($properties as $property): ?>
                                <option value="<?= (int) $property['id'] ?>">
                                    <?= staff_h($property['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-success">
                            Continue
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

    <?php else: ?>

        <div class="row g-3 mb-4">
            <div class="col-12 col-md-4">
                <div class="stat-card">
                    <div class="stat-label">Active staff</div>
                    <div class="stat-number text-success"><?= $counts['active'] ?></div>
                </div>
            </div>
            <div class="col-12 col-md-4">
                <div class="stat-card">
                    <div class="stat-label">Invited staff</div>
                    <div class="stat-number text-warning"><?= $counts['invited'] ?></div>
                </div>
            </div>
            <div class="col-12 col-md-4">
                <div class="stat-card">
                    <div class="stat-label">Disabled assignments</div>
                    <div class="stat-number text-danger"><?= $counts['disabled'] ?></div>
                </div>
            </div>
        </div>

        <div class="panel">
            <h2 class="panel-title">
                <i class="bi bi-person-plus me-2 text-success"></i>Create staff account
            </h2>
            <p class="muted mb-4">
                Staff cannot register themselves. Create their account here and
                give them their login details securely.
            </p>

            <form method="POST" action="staff_action.php" autocomplete="off">
                <input type="hidden" name="csrf_token"
                       value="<?= staff_h($_SESSION['accommodation_csrf']) ?>">
                <input type="hidden" name="property_id"
                       value="<?= (int) $propertyId ?>">
                <input type="hidden" name="action" value="add">

                <div class="row g-3">
                    <div class="col-12 col-md-6">
                        <label class="form-label" for="full_name">Full name</label>
                        <input class="form-control" type="text" id="full_name"
                               name="full_name" maxlength="150" required>
                    </div>

                    <div class="col-12 col-md-6">
                        <label class="form-label" for="email">Email / username</label>
                        <input class="form-control" type="email" id="email"
                               name="email" maxlength="190" required
                               autocomplete="off">
                    </div>

                    <div class="col-12 col-md-6">
                        <label class="form-label" for="phone">Phone number</label>
                        <input class="form-control" type="tel" id="phone"
                               name="phone" maxlength="30">
                    </div>

                    <div class="col-12 col-md-6">
                        <label class="form-label" for="initial_password">
                            Temporary password
                        </label>
                        <input class="form-control" type="password"
                               id="initial_password" name="initial_password"
                               minlength="10" maxlength="128" required
                               autocomplete="new-password">
                        <div class="small-note mt-1">
                            Use at least 10 characters. Give the password to the
                            staff member privately.
                        </div>
                    </div>

                    <div class="col-12 col-md-6">
                        <label class="form-label" for="staff_role">Staff role</label>
                        <select class="form-select" id="staff_role"
                                name="staff_role" required>
                            <option value="reception">Reception</option>
                            <option value="manager">Manager</option>
                            <option value="read_only">Read only</option>
                        </select>
                    </div>

                    <div class="col-12">
                        <button type="submit" class="btn btn-success px-4">
                            <i class="bi bi-person-check me-1"></i>
                            Create staff account
                        </button>
                    </div>
                </div>
            </form>
        </div>

        <div class="panel">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div>
                    <h2 class="panel-title">Staff accounts</h2>
                    <p class="muted mb-0">Manage the roles and access of each staff member.</p>
                </div>
                <span class="badge text-bg-light">
                    <?= count($staffMembers) ?> staff member(s)
                </span>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                    <tr>
                        <th>Staff member</th>
                        <th>Role</th>
                        <th>Account</th>
                        <th>Last login</th>
                        <th>Change role</th>
                        <th>Access</th>
                    </tr>
                    </thead>

<tbody>
<?php if (empty($staffMembers)): ?>
    <tr>
        <td colspan="6" class="text-center py-4">
            No staff members have been added yet.
        </td>
    </tr>
<?php else: ?>
    <?php foreach ($staffMembers as $member): ?>
        <?php
        $assignmentId = (int) $member['assignment_id'];
        $assignmentStatus = (string) $member['assignment_status'];

        $roleLabels = [
            'manager' => 'Manager',
            'reception' => 'Reception',
            'read_only' => 'Read only'
        ];

        $staffName = (string) $member['full_name'];
        ?>
        <tr>
            <td>
                <strong><?= staff_h($staffName) ?></strong>
                <div class="small-note">
                    <?= staff_h($member['email']) ?>
                </div>
                <div class="small-note">
                    <?= staff_h($member['phone'] ?: 'No phone number') ?>
                </div>
            </td>

            <td>
                <?= staff_h($roleLabels[$member['staff_role']] ?? $member['staff_role']) ?>
            </td>

            <td>
                <span class="status-badge status-<?= staff_h($assignmentStatus) ?>">
                    <?= staff_h(ucfirst($assignmentStatus)) ?>
                </span>
            </td>

            <td>
                <?php if (!empty($member['last_login_at'])): ?>
                    <?= staff_h($member['last_login_at']) ?>
                <?php else: ?>
                    <span class="small-note">Never</span>
                <?php endif; ?>
            </td>

            <td>
                <form method="POST" action="staff_action.php"
                      class="d-flex gap-2 align-items-center">
                    <input type="hidden" name="csrf_token"
                           value="<?= staff_h($_SESSION['accommodation_csrf']) ?>">
                    <input type="hidden" name="property_id"
                           value="<?= (int) $propertyId ?>">
                    <input type="hidden" name="assignment_id"
                           value="<?= $assignmentId ?>">
                    <input type="hidden" name="action" value="update_role">

                    <select name="staff_role"
                            class="form-select form-select-sm"
                            aria-label="Role for <?= staff_h($staffName) ?>">
                        <option value="manager"
                            <?= $member['staff_role'] === 'manager' ? 'selected' : '' ?>>
                            Manager
                        </option>
                        <option value="reception"
                            <?= $member['staff_role'] === 'reception' ? 'selected' : '' ?>>
                            Reception
                        </option>
                        <option value="read_only"
                            <?= $member['staff_role'] === 'read_only' ? 'selected' : '' ?>>
                            Read only
                        </option>
                    </select>

                    <button type="submit" class="btn btn-sm btn-outline-success">
                        Save
                    </button>
                </form>
            </td>

            <td>
                <form method="POST" action="staff_action.php"
                      onsubmit="return confirm('<?= staff_h(
                          $assignmentStatus === 'disabled'
                              ? 'Enable access for ' . $staffName . '?'
                              : 'Disable access for ' . $staffName . '?'
                      ) ?>');">

                    <input type="hidden" name="csrf_token"
                           value="<?= staff_h($_SESSION['accommodation_csrf']) ?>">
                    <input type="hidden" name="property_id"
                           value="<?= (int) $propertyId ?>">
                    <input type="hidden" name="assignment_id"
                           value="<?= $assignmentId ?>">

                    <?php if ($assignmentStatus === 'disabled'): ?>
                        <input type="hidden" name="action" value="activate">
                        <button type="submit" class="btn btn-sm btn-success">
                            <i class="bi bi-check-circle me-1"></i>Enable
                        </button>
                    <?php else: ?>
                        <input type="hidden" name="action" value="disable">
                        <button type="submit" class="btn btn-sm btn-outline-danger">
                            <i class="bi bi-person-x me-1"></i>Disable
                        </button>
                    <?php endif; ?>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
<?php endif; ?>
</tbody>


                </table>
            </div>
        </div>

    <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body>
</html>
