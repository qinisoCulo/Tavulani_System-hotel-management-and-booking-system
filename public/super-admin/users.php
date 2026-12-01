
<?php
require_once __DIR__ . '/_admin.php';

sa_handle_status_action($pdo);

$table = 'users';
$columns = sa_columns($pdo, $table);
$pk = sa_primary_key($pdo, $table);
$statusCol = sa_pick_column($pdo, $table, ['status', 'account_status']);

$search = trim((string)($_GET['q'] ?? ''));
$rows = [];
$accommodations = [];
$message = '';
$messageType = 'success';

/*
|--------------------------------------------------------------------------
| Load accommodations for account assignment
|--------------------------------------------------------------------------
*/
if (sa_table_exists($pdo, 'accommodations')) {
    $stmt = $pdo->query(
        "SELECT id, name, city, owner_user_id
         FROM accommodations
         ORDER BY name ASC"
    );
    $accommodations = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/*
|--------------------------------------------------------------------------
| Create user account
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'create_user') {

    try {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $sessionToken = (string)($_SESSION['super_admin_csrf'] ?? '');

        if (
            $sessionToken === ''
            || $postedToken === ''
            || !hash_equals($sessionToken, $postedToken)
        ) {
            throw new RuntimeException(
                'Your security token expired. Refresh the page and try again.'
            );
        }

        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $role = trim((string)($_POST['role'] ?? 'customer'));
        $accountStatus = trim((string)($_POST['status'] ?? 'active'));
        $accommodationId = (int)($_POST['accommodation_id'] ?? 0);
        $staffRole = trim((string)($_POST['staff_role'] ?? 'manager'));

        $allowedRoles = [
            'customer',
            'accommodation_owner',
            'accommodation_staff',
            'super_admin'
        ];

        $allowedStatuses = [
            'active',
            'pending',
            'suspended',
            'disabled'
        ];

        $allowedStaffRoles = [
            'manager',
            'reception',
            'read_only'
        ];

        if ($fullName === '' || strlen($fullName) < 2) {
            throw new RuntimeException(
                'Enter the user’s full name.'
            );
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException(
                'Enter a valid email address.'
            );
        }

        if (strlen($password) < 8) {
            throw new RuntimeException(
                'The password must contain at least 8 characters.'
            );
        }

        if (!in_array($role, $allowedRoles, true)) {
            throw new RuntimeException('Select a valid account role.');
        }

        if (!in_array($accountStatus, $allowedStatuses, true)) {
            throw new RuntimeException('Select a valid account status.');
        }

        if (!sa_table_exists($pdo, 'users')) {
            throw new RuntimeException('The users table was not found.');
        }

        if (!isset($columns['full_name'], $columns['email'], $columns['password_hash'], $columns['role'])) {
            throw new RuntimeException(
                'The users table does not contain the expected account columns.'
            );
        }

        if (!empty($columns['phone']) && strlen($phone) > 30) {
            throw new RuntimeException(
                'The phone number is too long.'
            );
        }

        /*
         * Accommodation staff must be assigned to an accommodation.
         * Owner accounts may be created before a property is registered.
         */
        if ($role === 'accommodation_staff') {
            if ($accommodationId < 1) {
                throw new RuntimeException(
                    'Select an accommodation for this staff account.'
                );
            }

            if (!in_array($staffRole, $allowedStaffRoles, true)) {
                throw new RuntimeException(
                    'Select a valid accommodation staff position.'
                );
            }
        }

        if ($accommodationId > 0 && !sa_table_exists($pdo, 'accommodations')) {
            throw new RuntimeException(
                'The accommodations table was not found.'
            );
        }

        if (
            $role === 'accommodation_owner'
            && $accommodationId > 0
            && !isset($columns['id'])
        ) {
            throw new RuntimeException(
                'The users table is missing its account ID.'
            );
        }

        /*
         * Verify the requested accommodation exists before creating
         * an account that is meant to be assigned to it.
         */
        $selectedAccommodation = null;

        if ($accommodationId > 0) {
            $stmt = $pdo->prepare(
                "SELECT id, name, owner_user_id
                 FROM accommodations
                 WHERE id = :id
                 LIMIT 1"
            );
            $stmt->execute(['id' => $accommodationId]);
            $selectedAccommodation = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$selectedAccommodation) {
                throw new RuntimeException(
                    'The selected accommodation could not be found.'
                );
            }
        }

        /*
         * Do not silently replace an existing accommodation owner.
         */
        if (
            $role === 'accommodation_owner'
            && $selectedAccommodation
            && !empty($selectedAccommodation['owner_user_id'])
        ) {
            throw new RuntimeException(
                'This accommodation already has an owner. Choose an unassigned accommodation.'
            );
        }

        /*
         * Check for an existing email address.
         */
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM users WHERE email = :email"
        );
        $stmt->execute(['email' => $email]);

        if ((int)$stmt->fetchColumn() > 0) {
            throw new RuntimeException(
                'An account with this email address already exists.'
            );
        }

        $pdo->beginTransaction();

        /*
         * Insert only fields that exist in the current users table.
         */
        $userData = [
            'full_name' => $fullName,
            'email' => $email,
            'phone' => $phone !== '' ? $phone : null,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
            'status' => $accountStatus
        ];

        $insertData = [];

        foreach ($userData as $field => $value) {
            if (isset($columns[$field])) {
                $insertData[$field] = $value;
            }
        }

        if (
            !isset($insertData['full_name'])
            || !isset($insertData['email'])
            || !isset($insertData['password_hash'])
            || !isset($insertData['role'])
        ) {
            throw new RuntimeException(
                'Required user account fields are missing.'
            );
        }

        $fieldNames = array_keys($insertData);
        $quotedFields = array_map(
            static fn($field) => '`' . $field . '`',
            $fieldNames
        );

        $placeholders = array_map(
            static fn($field) => ':' . $field,
            $fieldNames
        );

        $sql = 'INSERT INTO `users` (' .
            implode(', ', $quotedFields) .
            ') VALUES (' .
            implode(', ', $placeholders) .
            ')';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($insertData);

        $newUserId = (int)$pdo->lastInsertId();

        if ($newUserId < 1) {
            throw new RuntimeException(
                'The account was created, but its ID could not be retrieved.'
            );
        }

        /*
         * Link accommodation owners through accommodations.owner_user_id.
         */
        if ($role === 'accommodation_owner' && $accommodationId > 0) {
            $stmt = $pdo->prepare(
                "UPDATE accommodations
                 SET owner_user_id = :user_id
                 WHERE id = :accommodation_id
                   AND owner_user_id IS NULL"
            );

            $stmt->execute([
                'user_id' => $newUserId,
                'accommodation_id' => $accommodationId
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException(
                    'The accommodation could not be assigned. It may already have an owner.'
                );
            }
        }

        /*
         * Link accommodation managers and other staff through
         * the existing accommodation_staff relationship table.
         */
        if ($role === 'accommodation_staff') {
            if (!sa_table_exists($pdo, 'accommodation_staff')) {
                throw new RuntimeException(
                    'The accommodation_staff table was not found.'
                );
            }

            $staffColumns = sa_columns($pdo, 'accommodation_staff');

            foreach (
                ['accommodation_id', 'user_id', 'staff_role', 'status']
                as $requiredField
            ) {
                if (!isset($staffColumns[$requiredField])) {
                    throw new RuntimeException(
                        'The accommodation_staff table is missing the ' .
                        $requiredField . ' column.'
                    );
                }
            }

            $staffStatus = $accountStatus === 'active'
                ? 'active'
                : (
                    in_array($accountStatus, ['disabled', 'suspended'], true)
                        ? 'disabled'
                        : 'invited'
                );

            $stmt = $pdo->prepare(
                "INSERT INTO accommodation_staff
                    (accommodation_id, user_id, staff_role, status)
                 VALUES
                    (:accommodation_id, :user_id, :staff_role, :status)"
            );

            $stmt->execute([
                'accommodation_id' => $accommodationId,
                'user_id' => $newUserId,
                'staff_role' => $staffRole,
                'status' => $staffStatus
            ]);
        }

        $pdo->commit();

        $message = 'User account created successfully.';

        if ($role === 'accommodation_owner' && $accommodationId > 0) {
            $message .= ' The accommodation has been assigned to the owner.';
        } elseif ($role === 'accommodation_staff') {
            $message .= ' The account has been linked to the accommodation as ' .
                $staffRole . '.';
        }

        $messageType = 'success';

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'The account could not be created. Check the database configuration and try again.';

        $messageType = 'danger';
    }
}

/*
|--------------------------------------------------------------------------
| Search and list user accounts
|--------------------------------------------------------------------------
*/
if (sa_table_exists($pdo, $table)) {
    $emailCol = sa_pick_column($pdo, $table, ['email']);
    $nameCol = sa_pick_column($pdo, $table, ['full_name', 'name']);

    $sql = 'SELECT * FROM `users`';
    $parts = [];
    $params = [];

    if ($search !== '') {
        if ($emailCol) {
            $parts[] = "`$emailCol` LIKE :email";
            $params['email'] = '%' . $search . '%';
        }

        if ($nameCol) {
            $parts[] = "`$nameCol` LIKE :name";
            $params['name'] = '%' . $search . '%';
        }
    }

    if ($parts) {
        $sql .= ' WHERE (' . implode(' OR ', $parts) . ')';
    }

    if ($pk) {
        $sql .= " ORDER BY `$pk` DESC";
    }

    $sql .= ' LIMIT 250';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

sa_render_header('Users', 'users');
?>

<div class="mb-4">
    <div class="sa-title">User management</div>
    <div class="sa-subtitle">
        Create accounts, assign accommodation access and manage account status.
    </div>
</div>

<?php if ($message !== ''): ?>
    <div class="alert alert-<?= sa_h($messageType) ?> alert-dismissible fade show" role="alert">
        <?= sa_h($message) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- CREATE USER -->
<div class="sa-card p-4 mb-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h5 class="mb-1">Create user account</h5>
            <div class="text-secondary small">
                Register customers, property owners, accommodation managers and staff.
            </div>
        </div>
    </div>

    <form method="post" action="users.php<?= $search !== '' ? '?q=' . urlencode($search) : '' ?>">
        <input type="hidden" name="csrf_token"
               value="<?= sa_h($_SESSION['super_admin_csrf'] ?? '') ?>">
        <input type="hidden" name="action" value="create_user">

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label">Full name *</label>
                <input type="text" name="full_name" class="form-control"
                       minlength="2" maxlength="180" required
                       value="<?= sa_h($_POST['full_name'] ?? '') ?>"
                       autocomplete="name">
            </div>

            <div class="col-md-6">
                <label class="form-label">Email address *</label>
                <input type="email" name="email" class="form-control"
                       maxlength="190" required
                       value="<?= sa_h($_POST['email'] ?? '') ?>"
                       autocomplete="email">
            </div>

            <div class="col-md-6">
                <label class="form-label">Phone number</label>
                <input type="tel" name="phone" class="form-control"
                       maxlength="30"
                       value="<?= sa_h($_POST['phone'] ?? '') ?>"
                       autocomplete="tel">
            </div>

            <div class="col-md-6">
                <label class="form-label">Temporary password *</label>
                <input type="password" name="password" class="form-control"
                       minlength="8" required autocomplete="new-password">
                <div class="form-text">Minimum 8 characters. The password is stored as a secure hash.</div>
            </div>

            <div class="col-md-6">
                <label class="form-label">Account role *</label>
                <select name="role" id="accountRole" class="form-select" required>
                    <option value="customer"
                        <?= ($_POST['role'] ?? 'customer') === 'customer' ? 'selected' : '' ?>>
                        Customer
                    </option>
                    <option value="accommodation_owner"
                        <?= ($_POST['role'] ?? '') === 'accommodation_owner' ? 'selected' : '' ?>>
                        Accommodation Owner
                    </option>
                    <option value="accommodation_staff"
                        <?= ($_POST['role'] ?? '') === 'accommodation_staff' ? 'selected' : '' ?>>
                        Accommodation Manager / Staff
                    </option>
                    <option value="super_admin"
                        <?= ($_POST['role'] ?? '') === 'super_admin' ? 'selected' : '' ?>>
                        Super Admin
                    </option>
                </select>
                <div class="form-text">
                    Only grant Super Admin access to trusted platform administrators.
                </div>
            </div>

            <div class="col-md-6">
                <label class="form-label">Account status *</label>
                <select name="status" class="form-select" required>
                    <?php
                    $statusOptions = ['active', 'pending', 'suspended', 'disabled'];
                    $selectedStatus = $_POST['status'] ?? 'active';

                    foreach ($statusOptions as $option):
                    ?>
                        <option value="<?= sa_h($option) ?>"
                            <?= $selectedStatus === $option ? 'selected' : '' ?>>
                            <?= sa_h(ucfirst($option)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-md-6" id="accommodationField">
                <label class="form-label">Assign accommodation</label>
                <select name="accommodation_id" id="accommodationId" class="form-select">
                    <option value="0">No accommodation assignment</option>

                    <?php foreach ($accommodations as $accommodation): ?>
                        <?php
                        $ownerAssigned = !empty($accommodation['owner_user_id']);
                        $selectedAccommodationId = (int)($_POST['accommodation_id'] ?? 0);
                        ?>
                        <option
                            value="<?= (int)$accommodation['id'] ?>"
                            data-owner-assigned="<?= $ownerAssigned ? '1' : '0' ?>"
                            <?= $selectedAccommodationId === (int)$accommodation['id'] ? 'selected' : '' ?>>
                            <?= sa_h($accommodation['name']) ?>
                            — <?= sa_h($accommodation['city']) ?>
                            <?= $ownerAssigned ? '(Owner assigned)' : '(No owner)' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text" id="accommodationHelp">
                    Optional for owners. Required for accommodation managers and staff.
                </div>
            </div>

            <div class="col-md-6" id="staffRoleField" style="display:none;">
                <label class="form-label">Accommodation staff position *</label>
                <select name="staff_role" id="staffRole" class="form-select">
                    <option value="manager"
                        <?= ($_POST['staff_role'] ?? 'manager') === 'manager' ? 'selected' : '' ?>>
                        Manager
                    </option>
                    <option value="reception"
                        <?= ($_POST['staff_role'] ?? '') === 'reception' ? 'selected' : '' ?>>
                        Reception
                    </option>
                    <option value="read_only"
                        <?= ($_POST['staff_role'] ?? '') === 'read_only' ? 'selected' : '' ?>>
                        Read-only staff
                    </option>
                </select>
            </div>
        </div>

        <div class="mt-4">
            <button type="submit" class="btn btn-primary"
                    onclick="return confirm('Create this user account?')">
                Create account
            </button>
            <button type="reset" class="btn btn-light border ms-2" id="resetUserForm">
                Clear form
            </button>
        </div>
    </form>
</div>

<!-- SEARCH -->
<div class="sa-card p-3 mb-3">
    <form class="row g-2" method="get" action="users.php">
        <div class="col">
            <input class="form-control" name="q"
                   value="<?= sa_h($search) ?>"
                   placeholder="Search name or email">
        </div>
        <div class="col-auto">
            <button class="btn btn-primary">Search</button>
        </div>
        <div class="col-auto">
            <a class="btn btn-light border" href="users.php">Reset</a>
        </div>
    </form>
</div>

<!-- USER LIST -->
<div class="sa-card p-3">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h5 class="mb-0">Registered users</h5>
        <span class="small text-secondary">
            <?= count($rows) ?> record(s) displayed
        </span>
    </div>

    <?php if (!$rows): ?>
        <div class="text-center text-secondary py-5">
            No user records found.
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <?php
                        $showCols = array_slice(
                            array_values(array_filter(
                                array_keys($columns),
                                fn($c) => !in_array(
                                    strtolower($c),
                                    [
                                        'password_hash',
                                        'password',
                                        'reset_token',
                                        'csrf_token'
                                    ],
                                    true
                                )
                            )),
                            0,
                            7
                        );

                        foreach ($showCols as $c):
                        ?>
                            <th><?= sa_h(ucwords(str_replace('_', ' ', $c))) ?></th>
                        <?php endforeach; ?>

                        <?php if ($pk && $statusCol): ?>
                            <th>Admin action</th>
                        <?php endif; ?>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <?php foreach ($showCols as $c): ?>
                                <td>
                                    <?php
                                    $v = $row[$c] ?? '';

                                    if (
                                        strtolower($c) === strtolower((string)$statusCol)
                                        || str_ends_with(strtolower($c), '_status')
                                    ) {
                                        echo sa_status_badge($v);
                                    } else {
                                        $v = is_scalar($v) ? (string)$v : '';

                                        echo sa_h(
                                            strlen($v) > 65
                                                ? substr($v, 0, 62) . '...'
                                                : ($v === '' ? '—' : $v)
                                        );
                                    }
                                    ?>
                                </td>
                            <?php endforeach; ?>

                            <?php if ($pk && $statusCol): ?>
                                <td>
                                    <form method="post" class="d-flex gap-2">
                                        <input type="hidden" name="csrf_token"
                                               value="<?= sa_h($_SESSION['super_admin_csrf'] ?? '') ?>">
                                        <input type="hidden" name="action" value="change_status">
                                        <input type="hidden" name="table" value="users">
                                        <input type="hidden" name="record_id"
                                               value="<?= sa_h($row[$pk]) ?>">

                                        <select name="status"
                                                class="form-select form-select-sm"
                                                required style="min-width:125px">
                                            <option value="">Change status…</option>

                                            <?php
                                            $type = (string)($columns[$statusCol]['Type'] ?? '');
                                            preg_match_all(
                                                "/'((?:[^'\\\\\\\\]|\\\\\\\\.)*)'/",
                                                $type,
                                                $matches
                                            );

                                            $options = $matches[1] ?? [];

                                            if (!$options) {
                                                $options = [
                                                    'active',
                                                    'pending',
                                                    'suspended',
                                                    'disabled'
                                                ];
                                            }

                                            foreach ($options as $option):
                                                $option = stripcslashes($option);
                                            ?>
                                                <option value="<?= sa_h($option) ?>"
                                                    <?= (string)($row[$statusCol] ?? '') === $option
                                                        ? 'selected' : '' ?>>
                                                    <?= sa_h(ucfirst($option)) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>

                                        <button class="btn btn-sm btn-outline-primary"
                                                onclick="return confirm('Update this user status?')">
                                            Save
                                        </button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="small text-secondary mt-3">
    Passwords and password hashes are never displayed. Account deletion is not enabled.
    Accommodation owners are linked through <code>accommodations.owner_user_id</code>;
    managers and other accommodation staff are linked through
    <code>accommodation_staff</code>.
</div>

<script>
(function () {
    const roleSelect = document.getElementById('accountRole');
    const accommodationSelect = document.getElementById('accommodationId');
    const accommodationField = document.getElementById('accommodationField');
    const accommodationHelp = document.getElementById('accommodationHelp');
    const staffRoleField = document.getElementById('staffRoleField');
    const staffRoleSelect = document.getElementById('staffRole');
    const form = roleSelect ? roleSelect.closest('form') : null;

    function updateAssignmentFields() {
        if (!roleSelect) return;

        const role = roleSelect.value;
        const isStaff = role === 'accommodation_staff';
        const isOwner = role === 'accommodation_owner';

        staffRoleField.style.display = isStaff ? '' : 'none';
        staffRoleSelect.required = isStaff;

        accommodationField.style.display =
            (isStaff || isOwner) ? '' : 'none';

        accommodationSelect.required = isStaff;

        accommodationHelp.textContent = isStaff
            ? 'Choose the accommodation this manager or staff member will access.'
            : 'Optional for owners. Choose an unassigned accommodation to link it to this owner.';
    }

    function updateOwnerOptions() {
        if (!accommodationSelect || !roleSelect) return;

        const role = roleSelect.value;

        Array.from(accommodationSelect.options).forEach(function (option) {
            if (option.value === '0') {
                option.hidden = role === 'accommodation_staff';
                return;
            }

            const assigned = option.dataset.ownerAssigned === '1';

            // An accommodation already owned cannot be assigned to another owner.
            // Staff can still be assigned to an accommodation with an owner.
            option.disabled = role === 'accommodation_owner' && assigned;
        });

        if (
            role === 'accommodation_owner'
            && accommodationSelect.selectedOptions[0]
            && accommodationSelect.selectedOptions[0].disabled
        ) {
            accommodationSelect.value = '0';
        }
    }

    if (roleSelect) {
        roleSelect.addEventListener('change', function () {
            updateAssignmentFields();
            updateOwnerOptions();
        });

        updateAssignmentFields();
        updateOwnerOptions();
    }

    if (form) {
        form.addEventListener('reset', function () {
            setTimeout(function () {
                updateAssignmentFields();
                updateOwnerOptions();
            }, 0);
        });
    }
})();
</script>

<?php sa_render_footer(); ?>
