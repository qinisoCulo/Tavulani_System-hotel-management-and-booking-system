<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/includes/permissions.php';

/*
|--------------------------------------------------------------------------
| Redirect helper
|--------------------------------------------------------------------------
*/
function staff_action_redirect(
    int $propertyId,
    string $message,
    string $type = 'success'
): void {
    header(
        'Location: staff.php?property_id=' . $propertyId
        . '&message=' . rawurlencode($message)
        . '&type=' . rawurlencode($type)
    );
    exit;
}

/*
|--------------------------------------------------------------------------
| Audit log helper
|--------------------------------------------------------------------------
| A logging failure must not leave the staff operation half-completed.
*/
function staff_action_audit(
    PDO $pdo,
    int $actorId,
    int $propertyId,
    string $action,
    int $entityId,
    array $metadata = []
): void {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO audit_logs
                (actor_user_id, accommodation_id, action,
                 entity_type, entity_id, ip_address, metadata)
            VALUES
                (:actor_id, :property_id, :action,
                 'accommodation_staff', :entity_id, :ip_address, :metadata)
        ");

        $stmt->execute([
            'actor_id' => $actorId,
            'property_id' => $propertyId,
            'action' => $action,
            'entity_id' => $entityId,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'metadata' => json_encode(
                $metadata,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            )
        ]);
    } catch (Throwable $e) {
        error_log('Staff audit log error: ' . $e->getMessage());
    }
}

/*
|--------------------------------------------------------------------------
| Request and session checks
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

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

$userId = (int) $_SESSION['user_id'];
$userRole = (string) $_SESSION['user_role'];

$propertyId = filter_input(INPUT_POST, 'property_id', FILTER_VALIDATE_INT);
$action = trim((string) ($_POST['action'] ?? ''));

if (!$propertyId || $propertyId < 1) {
    http_response_code(400);
    exit('Invalid accommodation.');
}

/*
|--------------------------------------------------------------------------
| CSRF protection
|--------------------------------------------------------------------------
*/
$sessionToken = (string) ($_SESSION['accommodation_csrf'] ?? '');
$postedToken = (string) ($_POST['csrf_token'] ?? '');

if (
    $sessionToken === '' ||
    $postedToken === '' ||
    !hash_equals($sessionToken, $postedToken)
) {
    staff_action_redirect(
        (int) $propertyId,
        'Your session token is invalid or expired. Please try again.',
        'danger'
    );
}

/*
|--------------------------------------------------------------------------
| Permission check
|--------------------------------------------------------------------------
*/
accommodation_require_permission(
    $pdo,
    $userId,
    $userRole,
    (int) $propertyId,
    'staff.manage'
);

$allowedRoles = ['manager', 'reception', 'read_only'];

try {

    /*
    |--------------------------------------------------------------------------
    | ADD STAFF: create a brand-new login account
    |--------------------------------------------------------------------------
    */
    if ($action === 'add') {
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $password = (string) ($_POST['initial_password'] ?? '');
        $staffRole = trim((string) ($_POST['staff_role'] ?? 'reception'));

        if ($fullName === '' || strlen($fullName) > 150) {
            staff_action_redirect(
                (int) $propertyId,
                'Enter a valid staff member name.',
                'danger'
            );
        }

        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            strlen($email) > 190
        ) {
            staff_action_redirect(
                (int) $propertyId,
                'Enter a valid email address.',
                'danger'
            );
        }

        if ($phone !== '' && strlen($phone) > 30) {
            staff_action_redirect(
                (int) $propertyId,
                'The phone number must not exceed 30 characters.',
                'danger'
            );
        }

        if (strlen($password) < 10 || strlen($password) > 128) {
            staff_action_redirect(
                (int) $propertyId,
                'The temporary password must contain between 10 and 128 characters.',
                'danger'
            );
        }

        if (!in_array($staffRole, $allowedRoles, true)) {
            staff_action_redirect(
                (int) $propertyId,
                'Select a valid staff role.',
                'danger'
            );
        }

        /*
         * Do not reuse an existing account.
         * The manager must create a new account with a unique email.
         */
        $duplicateStmt = $pdo->prepare("
            SELECT id
            FROM users
            WHERE email = :email
            LIMIT 1
        ");

        $duplicateStmt->execute(['email' => $email]);

        if ($duplicateStmt->fetchColumn()) {
            staff_action_redirect(
                (int) $propertyId,
                'That email address already belongs to an account. Use a different email address.',
                'danger'
            );
        }

        $pdo->beginTransaction();

        /*
         * Create the login account first.
         * The global role is accommodation_staff, not customer.
         */
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        if ($passwordHash === false) {
            throw new RuntimeException('Could not secure the password.');
        }

        $userStmt = $pdo->prepare("
            INSERT INTO users
                (full_name, email, phone, password_hash, role, status)
            VALUES
                (:full_name, :email, :phone, :password_hash,
                 'accommodation_staff', 'active')
        ");

        $userStmt->execute([
            'full_name' => $fullName,
            'email' => $email,
            'phone' => $phone !== '' ? $phone : null,
            'password_hash' => $passwordHash
        ]);

        $newUserId = (int) $pdo->lastInsertId();

        /*
         * Link the new account to this accommodation.
         * Staff accounts can be assigned to different accommodations
         * without changing the database table names.
         */
        $assignmentStmt = $pdo->prepare("
            INSERT INTO accommodation_staff
                (accommodation_id, user_id, staff_role, status)
            VALUES
                (:accommodation_id, :user_id, :staff_role, 'active')
        ");

        $assignmentStmt->execute([
            'accommodation_id' => (int) $propertyId,
            'user_id' => $newUserId,
            'staff_role' => $staffRole
        ]);

        $assignmentId = (int) $pdo->lastInsertId();

        staff_action_audit(
            $pdo,
            $userId,
            (int) $propertyId,
            'staff_account_created',
            $assignmentId,
            [
                'staff_user_id' => $newUserId,
                'email' => $email,
                'staff_role' => $staffRole
            ]
        );

        $pdo->commit();

        staff_action_redirect(
            (int) $propertyId,
            'Staff account created successfully. Give the staff member their login details privately.',
            'success'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Validate the exact staff assignment for other actions
    |--------------------------------------------------------------------------
    */
    $assignmentId = filter_input(
        INPUT_POST,
        'assignment_id',
        FILTER_VALIDATE_INT
    );

    if (!$assignmentId || $assignmentId < 1) {
        staff_action_redirect(
            (int) $propertyId,
            'Invalid staff assignment.',
            'danger'
        );
    }

    $assignmentStmt = $pdo->prepare("
        SELECT
            s.id,
            s.user_id,
            s.staff_role,
            s.status,
            u.full_name
        FROM accommodation_staff s
        INNER JOIN users u ON u.id = s.user_id
        WHERE s.id = :assignment_id
          AND s.accommodation_id = :accommodation_id
        LIMIT 1
    ");

    $assignmentStmt->execute([
        'assignment_id' => (int) $assignmentId,
        'accommodation_id' => (int) $propertyId
    ]);

    $assignment = $assignmentStmt->fetch(PDO::FETCH_ASSOC);

    if (!$assignment) {
        staff_action_redirect(
            (int) $propertyId,
            'The selected staff member was not found for this accommodation.',
            'danger'
        );
    }

    /*
     * Prevent managers from changing or disabling their own assignment
     * through this staff-management screen.
     */
    if ((int) $assignment['user_id'] === $userId) {
        staff_action_redirect(
            (int) $propertyId,
            'You cannot change your own staff access from this page.',
            'warning'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE STAFF ROLE
    |--------------------------------------------------------------------------
    */
    if ($action === 'update_role') {
        $newRole = trim((string) ($_POST['staff_role'] ?? ''));

        if (!in_array($newRole, $allowedRoles, true)) {
            staff_action_redirect(
                (int) $propertyId,
                'Select a valid staff role.',
                'danger'
            );
        }

        if ($assignment['staff_role'] === $newRole) {
            staff_action_redirect(
                (int) $propertyId,
                'The staff member already has that role.',
                'warning'
            );
        }

        $updateStmt = $pdo->prepare("
            UPDATE accommodation_staff
            SET staff_role = :staff_role
            WHERE id = :assignment_id
              AND accommodation_id = :accommodation_id
        ");

        $updateStmt->execute([
            'staff_role' => $newRole,
            'assignment_id' => (int) $assignmentId,
            'accommodation_id' => (int) $propertyId
        ]);

        staff_action_audit(
            $pdo,
            $userId,
            (int) $propertyId,
            'staff_role_updated',
            (int) $assignmentId,
            [
                'previous_role' => $assignment['staff_role'],
                'new_role' => $newRole
            ]
        );

        staff_action_redirect(
            (int) $propertyId,
            'Staff role updated successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | DISABLE STAFF ACCESS FOR THIS ACCOMMODATION
    |--------------------------------------------------------------------------
    */
    if ($action === 'disable') {
        if ($assignment['status'] === 'disabled') {
            staff_action_redirect(
                (int) $propertyId,
                'This staff assignment is already disabled.',
                'warning'
            );
        }

        $disableStmt = $pdo->prepare("
            UPDATE accommodation_staff
            SET status = 'disabled'
            WHERE id = :assignment_id
              AND accommodation_id = :accommodation_id
        ");

        $disableStmt->execute([
            'assignment_id' => (int) $assignmentId,
            'accommodation_id' => (int) $propertyId
        ]);

        staff_action_audit(
            $pdo,
            $userId,
            (int) $propertyId,
            'staff_access_disabled',
            (int) $assignmentId,
            ['staff_user_id' => (int) $assignment['user_id']]
        );

        staff_action_redirect(
            (int) $propertyId,
            'Staff access disabled for this accommodation.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | RE-ENABLE STAFF ACCESS FOR THIS ACCOMMODATION
    |--------------------------------------------------------------------------
    */
    if ($action === 'activate') {
        if ($assignment['status'] === 'active') {
            staff_action_redirect(
                (int) $propertyId,
                'This staff assignment is already active.',
                'warning'
            );
        }

        $activateStmt = $pdo->prepare("
            UPDATE accommodation_staff
            SET status = 'active'
            WHERE id = :assignment_id
              AND accommodation_id = :accommodation_id
        ");

        $activateStmt->execute([
            'assignment_id' => (int) $assignmentId,
            'accommodation_id' => (int) $propertyId
        ]);

        staff_action_audit(
            $pdo,
            $userId,
            (int) $propertyId,
            'staff_access_activated',
            (int) $assignmentId,
            ['staff_user_id' => (int) $assignment['user_id']]
        );

        staff_action_redirect(
            (int) $propertyId,
            'Staff access enabled successfully.'
        );
    }

    staff_action_redirect(
        (int) $propertyId,
        'Unknown staff action.',
        'danger'
    );

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Accommodation staff database error: ' . $e->getMessage());

    if ($e->getCode() === '23000') {
        staff_action_redirect(
            (int) $propertyId,
            'This email or staff assignment already exists. Check the details and try again.',
            'danger'
        );
    }

    staff_action_redirect(
        (int) $propertyId,
        'A database error occurred. Check your PHP error log for details.',
        'danger'
    );

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Accommodation staff action error: ' . $e->getMessage());

    staff_action_redirect(
        (int) $propertyId,
        'The staff operation could not be completed. Check your PHP error log.',
        'danger'
    );
}
