
<?php
/**
 * Shared accommodation permission system.
 *
 * Requires:
 *   - An active session
 *   - The application's PDO connection
 *
 * Supported staff roles:
 *   manager, reception, read_only
 */

if (!function_exists('accommodation_get_access')) {
    /**
     * Get the user's access level for a specific accommodation.
     */
    function accommodation_get_access(
        PDO $pdo,
        int $userId,
        string $userRole,
        int $accommodationId
    ): ?array {
        if ($userId < 1 || $accommodationId < 1) {
            return null;
        }

        $stmt = $pdo->prepare("
            SELECT id, name, owner_user_id
            FROM accommodations
            WHERE id = :accommodation_id
            LIMIT 1
        ");

        $stmt->execute(['accommodation_id' => $accommodationId]);
        $accommodation = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$accommodation) {
            return null;
        }

        // Owners have full access only to properties they own.
        if (
            $userRole === 'accommodation_owner' &&
            (int) $accommodation['owner_user_id'] === $userId
        ) {
            return [
                'accommodation_id' => (int) $accommodation['id'],
                'accommodation_name' => $accommodation['name'],
                'access_role' => 'owner',
                'is_owner' => true,
            ];
        }

        // Staff must have an active assignment to this property.
        if ($userRole === 'accommodation_staff') {
            $stmt = $pdo->prepare("
                SELECT staff_role
                FROM accommodation_staff
                WHERE accommodation_id = :accommodation_id
                  AND user_id = :user_id
                  AND status = 'active'
                LIMIT 1
            ");

            $stmt->execute([
                'accommodation_id' => $accommodationId,
                'user_id' => $userId,
            ]);

            $staff = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($staff) {
                $allowedRoles = ['manager', 'reception', 'read_only'];

                if (in_array($staff['staff_role'], $allowedRoles, true)) {
                    return [
                        'accommodation_id' => (int) $accommodation['id'],
                        'accommodation_name' => $accommodation['name'],
                        'access_role' => $staff['staff_role'],
                        'is_owner' => false,
                    ];
                }
            }
        }

        return null;
    }
}

if (!function_exists('accommodation_can')) {
    /**
     * Check whether a user may perform an action on a property.
     */
    function accommodation_can(array $access, string $action): bool
    {
        $role = $access['access_role'] ?? '';

        // Owners can perform all actions defined by this system.
        if ($role === 'owner') {
            return true;
        }

        $permissions = [
            'manager' => [
                'dashboard.view',
                'property.view',
                'property.edit',
                'tasks.view',
                'tasks.manage',
                'rooms.view',
                'rooms.manage',
                'availability.view',
                'availability.manage',
                'bookings.view',
                'bookings.manage',
                'bookings.checkin',
                'payments.view',
                'payments.manage',
                'payments.record',
                'staff.view',
                'staff.manage',
                'reports.view',
                'settings.view',
                'settings.manage',
            ],

            'reception' => [
                'dashboard.view',
                'property.view',
                'tasks.view',
                'rooms.view',
                'availability.view',
                'bookings.view',
                'bookings.manage',
                'bookings.checkin',
                'payments.view',
                'payments.record',
                'reports.view',
                'settings.view',
            ],

            'read_only' => [
                'dashboard.view',
                'property.view',
                'tasks.view',
                'rooms.view',
                'availability.view',
                'bookings.view',
                'payments.view',
                'reports.view',
                'settings.view',
            ],
        ];

        return in_array(
            $action,
            $permissions[$role] ?? [],
            true
        );
    }
}

if (!function_exists('accommodation_require_permission')) {
    /**
     * Stop a request when the user lacks access.
     */
    function accommodation_require_permission(
        PDO $pdo,
        int $userId,
        string $userRole,
        int $accommodationId,
        string $action
    ): array {
        $access = accommodation_get_access(
            $pdo,
            $userId,
            $userRole,
            $accommodationId
        );

        if (!$access) {
            http_response_code(403);
            exit('Access denied: you do not have access to this accommodation.');
        }

        if (!accommodation_can($access, $action)) {
            http_response_code(403);
            exit('Access denied: you do not have permission to perform this action.');
        }

        return $access;
    }
}
