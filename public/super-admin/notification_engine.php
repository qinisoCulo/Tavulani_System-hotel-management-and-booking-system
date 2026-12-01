
<?php
/**
 * Tavulani Super Admin Notification Engine
 *
 * Run through PHP CLI only.
 * Monitors existing database records and creates alerts in:
 *   - super_admin_notifications
 *   - super_admin_notification_events
 *   - super_admin_notification_state
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script can only run from the command line.\n");
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$createdCount = 0;
$checkedCount = 0;
$errors = [];

/* ---------------------------------------------------------
   DATABASE HELPERS
--------------------------------------------------------- */

function sae_identifier(string $name): string
{
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
        throw new RuntimeException('Invalid database identifier.');
    }

    return '`' . $name . '`';
}

function sae_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM INFORMATION_SCHEMA.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?"
    );
    $stmt->execute([$table]);

    return (int) $stmt->fetchColumn() > 0;
}

function sae_columns(PDO $pdo, string $table): array
{
    if (!sae_table_exists($pdo, $table)) {
        return [];
    }

    $stmt = $pdo->query(
        'SHOW COLUMNS FROM ' . sae_identifier($table)
    );

    $columns = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $columns[] = $column['Field'];
    }

    return $columns;
}

function sae_pick_column(array $columns, array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $columns, true)) {
            return $candidate;
        }
    }

    return null;
}

function sae_action_url(string $filename): ?string
{
    return is_file(__DIR__ . '/' . $filename)
        ? $filename
        : null;
}

/* ---------------------------------------------------------
   CREATE A DEDUPLICATED SUPER ADMIN NOTIFICATION
--------------------------------------------------------- */

function sae_notify(
    PDO $pdo,
    string $eventKey,
    string $eventType,
    string $title,
    string $message,
    string $category = 'system',
    string $severity = 'info',
    ?string $relatedType = null,
    ?int $relatedId = null,
    ?string $actionUrl = null,
    array $metadata = []
): bool {
    $pdo->beginTransaction();

    try {
        $eventStmt = $pdo->prepare(
            "INSERT IGNORE INTO super_admin_notification_events
                (event_key, event_type, first_seen_at, last_checked_at,
                 occurrence_count, metadata)
             VALUES (?, ?, NOW(), NOW(), 1, ?)"
        );

        $eventStmt->execute([
            $eventKey,
            $eventType,
            json_encode($metadata, JSON_UNESCAPED_UNICODE)
        ]);

        // The event already exists, so do not create another notification.
        if ($eventStmt->rowCount() === 0) {
            $checkStmt = $pdo->prepare(
                "UPDATE super_admin_notification_events
                 SET last_checked_at = NOW()
                 WHERE event_key = ?"
            );
            $checkStmt->execute([$eventKey]);

            $pdo->commit();
            return false;
        }

        $notificationStmt = $pdo->prepare(
            "INSERT INTO super_admin_notifications
                (title, message, category, severity, related_type,
                 related_id, action_url, is_read, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, NOW())"
        );

        $notificationStmt->execute([
            $title,
            $message,
            $category,
            $severity,
            $relatedType,
            $relatedId,
            $actionUrl
        ]);

        $notificationId = (int) $pdo->lastInsertId();

        $updateStmt = $pdo->prepare(
            "UPDATE super_admin_notification_events
             SET notification_id = ?
             WHERE event_key = ?"
        );
        $updateStmt->execute([$notificationId, $eventKey]);

        $pdo->commit();

        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

/* ---------------------------------------------------------
   RECORD NEW STATUS SNAPSHOTS AND DETECT CHANGES
--------------------------------------------------------- */

function sae_process_status(
    PDO $pdo,
    string $table,
    int $recordId,
    string $status,
    string $label,
    string $category,
    ?string $actionUrl,
    string $displayName
): void {
    $find = $pdo->prepare(
        "SELECT id, last_status
         FROM super_admin_notification_state
         WHERE entity_type = ? AND entity_id = ?
         LIMIT 1"
    );

    $find->execute([$table, $recordId]);
    $state = $find->fetch(PDO::FETCH_ASSOC);

    // First observation: save the current status without sending
    // a status-change notification.
    if (!$state) {
        $insert = $pdo->prepare(
            "INSERT IGNORE INTO super_admin_notification_state
                (entity_type, entity_id, last_status, last_seen_at)
             VALUES (?, ?, ?, NOW())"
        );

        $insert->execute([$table, $recordId, $status]);
        return;
    }

    $oldStatus = $state['last_status'];

    if ((string) $oldStatus === $status) {
        return;
    }

    $oldLabel = ($oldStatus === null || $oldStatus === '')
        ? 'empty'
        : (string) $oldStatus;

    $newLabel = ($status === '') ? 'empty' : $status;

    // Unique per transition, so the same transition can be reported
    // again if the record changes away and later returns to a status.
    $eventKey = 'status_change_' . $table . '_' . $recordId . '_'
        . substr(hash(
            'sha256',
            $oldLabel . '|' . $newLabel . '|' . microtime(true)
        ), 0, 20);

    $severity = 'info';

    if (in_array(strtolower($newLabel), [
        'suspended', 'disabled', 'rejected', 'failed', 'expired'
    ], true)) {
        $severity = 'warning';
    }

    if (in_array(strtolower($newLabel), [
        'critical', 'blocked'
    ], true)) {
        $severity = 'critical';
    }

    sae_notify(
        $pdo,
        $eventKey,
        'status_change',
        ucfirst($label) . ' status changed',
        $displayName . ' changed status from "' . $oldLabel
            . '" to "' . $newLabel . '".',
        $category,
        $severity,
        $table,
        $recordId,
        $actionUrl,
        [
            'table' => $table,
            'record_id' => $recordId,
            'previous_status' => $oldStatus,
            'current_status' => $status
        ]
    );

    // Save the latest status after processing the transition.
    $update = $pdo->prepare(
        "UPDATE super_admin_notification_state
         SET last_status = ?, last_seen_at = NOW()
         WHERE entity_type = ? AND entity_id = ?"
    );

    $update->execute([$status, $table, $recordId]);
}

/* ---------------------------------------------------------
   SCAN TABLES IN BATCHES
--------------------------------------------------------- */

function sae_scan_table(
    PDO $pdo,
    string $table,
    string $label,
    string $category,
    array $statusCandidates,
    array $displayCandidates,
    array $dateCandidates,
    ?string $actionUrl = null,
    ?string $roleFilter = null
): void {
    global $createdCount, $checkedCount, $errors;

    if (!sae_table_exists($pdo, $table)) {
        return;
    }

    $columns = sae_columns($pdo, $table);

    $primaryKey = sae_pick_column(
        $columns,
        ['id', 'user_id', 'booking_id', 'payment_id']
    );

    $statusColumn = sae_pick_column($columns, $statusCandidates);
    $displayColumn = sae_pick_column($columns, $displayCandidates);
    $dateColumn = sae_pick_column($columns, $dateCandidates);
    $roleColumn = in_array('role', $columns, true) ? 'role' : null;

    if (!$primaryKey) {
        $errors[] = $table . ': no supported primary key found.';
        return;
    }

    $lastId = 0;
    $batchSize = 500;

    do {
        try {
            $sql = 'SELECT * FROM ' . sae_identifier($table)
                . ' WHERE ' . sae_identifier($primaryKey) . ' > ?';

            $params = [$lastId];

            if ($roleFilter !== null && $roleColumn !== null) {
                $sql .= ' AND ' . sae_identifier($roleColumn) . ' = ?';
                $params[] = $roleFilter;
            }

            $sql .= ' ORDER BY ' . sae_identifier($primaryKey)
                . ' ASC LIMIT ' . $batchSize;

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $recordId = (int) $row[$primaryKey];

                if ($recordId <= 0) {
                    continue;
                }

                $lastId = $recordId;
                $checkedCount++;

                $displayName = $displayColumn && !empty($row[$displayColumn])
                    ? (string) $row[$displayColumn]
                    : ucfirst($label) . ' #' . $recordId;

                // New-record notifications are limited to records created
                // within the last seven days.
                if ($dateColumn && !empty($row[$dateColumn])) {
                    $createdTimestamp = strtotime((string) $row[$dateColumn]);

                    if ($createdTimestamp !== false
                        && $createdTimestamp >= strtotime('-7 days')) {

                        $eventKey = 'new_' . $table . '_' . $recordId;

                        $message = 'A new ' . $label . ' record was created: '
                            . $displayName . '.';

                        if ($statusColumn && isset($row[$statusColumn])) {
                            $message .= ' Current status: '
                                . $row[$statusColumn] . '.';
                        }

                        if (sae_notify(
                            $pdo,
                            $eventKey,
                            'new_record',
                            'New ' . ucfirst($label),
                            $message,
                            $category,
                            'info',
                            $table,
                            $recordId,
                            $actionUrl,
                            [
                                'table' => $table,
                                'record_id' => $recordId
                            ]
                        )) {
                            $createdCount++;
                        }
                    }
                }

                // Track status changes across old and new records.
                if ($statusColumn && array_key_exists($statusColumn, $row)) {
                    $currentStatus = $row[$statusColumn] === null
                        ? ''
                        : (string) $row[$statusColumn];

                    sae_process_status(
                        $pdo,
                        $table,
                        $recordId,
                        $currentStatus,
                        $label,
                        $category,
                        $actionUrl,
                        $displayName
                    );
                }
            }
        } catch (Throwable $e) {
            $errors[] = $table . ': ' . $e->getMessage();
            break;
        }
    } while (count($rows) === $batchSize);
}

/* ---------------------------------------------------------
   SUBSCRIPTION EXPIRY CHECKS
--------------------------------------------------------- */

function sae_scan_subscriptions(PDO $pdo): void
{
    global $createdCount, $errors;

    if (!sae_table_exists($pdo, 'subscriptions')) {
        return;
    }

    $columns = sae_columns($pdo, 'subscriptions');

    foreach (['id', 'status', 'ends_at'] as $required) {
        if (!in_array($required, $columns, true)) {
            return;
        }
    }

    $joinAvailable = sae_table_exists($pdo, 'accommodations')
        && in_array('accommodation_id', $columns, true);

    try {
        $sql = "SELECT s.*";

        if ($joinAvailable) {
            $sql .= ", a.name AS accommodation_name";
        }

        $sql .= " FROM subscriptions s";

        if ($joinAvailable) {
            $sql .= " LEFT JOIN accommodations a
                      ON a.id = s.accommodation_id";
        }

        $sql .= " WHERE s.ends_at IS NOT NULL
                  AND s.status IN ('active', 'trial', 'expired')
                  AND s.ends_at <= DATE_ADD(NOW(), INTERVAL 7 DAY)";

        $stmt = $pdo->query($sql);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $subscription) {
            $id = (int) $subscription['id'];
            $endTimestamp = strtotime((string) $subscription['ends_at']);

            if (!$endTimestamp) {
                continue;
            }

            $name = !empty($subscription['accommodation_name'])
                ? $subscription['accommodation_name']
                : 'Accommodation subscription #' . $id;

            $isExpired = $endTimestamp < time();

            if ($isExpired) {
                $eventKey = 'subscription_expired_' . $id . '_'
                    . date('Y-m-d', $endTimestamp);

                $title = 'Subscription expired';
                $message = $name . ' expired on '
                    . date('d M Y', $endTimestamp)
                    . '. Review the subscription and payment status.';
                $severity = 'critical';
            } else {
                $eventKey = 'subscription_renewal_due_' . $id . '_'
                    . date('Y-m-d', $endTimestamp);

                $title = 'Subscription renewal approaching';
                $message = $name . ' is due to expire on '
                    . date('d M Y', $endTimestamp) . '.';
                $severity = 'warning';
            }

            if (sae_notify(
                $pdo,
                $eventKey,
                'subscription_expiry',
                $title,
                $message,
                'subscription',
                $severity,
                'subscriptions',
                $id,
                sae_action_url('subscriptions.php'),
                [
                    'subscription_id' => $id,
                    'ends_at' => $subscription['ends_at']
                ]
            )) {
                $createdCount++;
            }
        }
    } catch (Throwable $e) {
        $errors[] = 'Subscription expiry scan: ' . $e->getMessage();
    }
}

/* ---------------------------------------------------------
   OVERDUE SUBSCRIPTION PAYMENTS
--------------------------------------------------------- */

function sae_scan_overdue_subscription_payments(PDO $pdo): void
{
    global $createdCount, $errors;

    if (!sae_table_exists($pdo, 'subscription_payments')) {
        return;
    }

    $columns = sae_columns($pdo, 'subscription_payments');

    foreach (['id', 'status', 'created_at'] as $required) {
        if (!in_array($required, $columns, true)) {
            return;
        }
    }

    try {
        $sql = "SELECT * FROM subscription_payments
                WHERE status = 'pending'
                  AND created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)
                ORDER BY id ASC
                LIMIT 1000";

        $stmt = $pdo->query($sql);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $payment) {
            $id = (int) $payment['id'];
            $amount = isset($payment['amount'])
                ? number_format((float) $payment['amount'], 2)
                : 'unknown';

            $currency = !empty($payment['currency'])
                ? $payment['currency']
                : 'ZAR';

            $message = 'Subscription payment #' . $id
                . ' for ' . $currency . ' ' . $amount
                . ' has been pending for more than seven days.';

            if (sae_notify(
                $pdo,
                'subscription_payment_overdue_' . $id,
                'subscription_payment_overdue',
                'Overdue subscription payment',
                $message,
                'payment',
                'critical',
                'subscription_payments',
                $id,
                sae_action_url('payments.php'),
                [
                    'payment_id' => $id,
                    'subscription_id' => $payment['subscription_id'] ?? null,
                    'amount' => $amount,
                    'currency' => $currency
                ]
            )) {
                $createdCount++;
            }
        }
    } catch (Throwable $e) {
        $errors[] = 'Overdue subscription payment scan: '
            . $e->getMessage();
    }
}

/* ---------------------------------------------------------
   RUN THE ENGINE
--------------------------------------------------------- */

try {
    // Users: scan each relevant role separately.
    if (sae_table_exists($pdo, 'users')) {
        $userColumns = sae_columns($pdo, 'users');

        if (in_array('role', $userColumns, true)) {
            foreach ([
                'customer',
                'accommodation_owner',
                'accommodation_staff'
            ] as $role) {
                sae_scan_table(
                    $pdo,
                    'users',
                    'user',
                    'user',
                    ['status'],
                    ['full_name', 'name', 'email'],
                    ['created_at', 'created_on', 'date_created'],
                    sae_action_url('users.php'),
                    $role
                );
            }
        } else {
            sae_scan_table(
                $pdo,
                'users',
                'user',
                'user',
                ['status'],
                ['full_name', 'name', 'email'],
                ['created_at', 'created_on', 'date_created'],
                sae_action_url('users.php')
            );
        }
    }

    sae_scan_table(
        $pdo,
        'accommodations',
        'accommodation',
        'accommodation',
        ['approval_status', 'status'],
        ['name', 'business_name'],
        ['created_at', 'created_on', 'date_created'],
        sae_action_url('accommodations.php')
    );

    // No Super Admin bookings.php page is required for this scan.
    // If that page does not exist, the notification simply has no link.
    sae_scan_table(
        $pdo,
        'bookings',
        'booking',
        'booking',
        ['status', 'booking_status'],
        ['booking_reference', 'reference', 'id'],
        ['created_at', 'created_on', 'date_created'],
        sae_action_url('bookings.php')
    );

    sae_scan_table(
        $pdo,
        'payments',
        'payment',
        'payment',
        ['status', 'payment_status'],
        ['provider_reference', 'transaction_reference', 'id'],
        ['created_at', 'created_on', 'date_created'],
        sae_action_url('payments.php')
    );

    sae_scan_table(
        $pdo,
        'subscription_payments',
        'subscription payment',
        'payment',
        ['status'],
        ['payment_reference', 'id'],
        ['created_at', 'created_on', 'date_created'],
        sae_action_url('payments.php')
    );

    sae_scan_table(
        $pdo,
        'subscriptions',
        'subscription',
        'subscription',
        ['status'],
        ['id'],
        ['created_at', 'created_on', 'date_created'],
        sae_action_url('subscriptions.php')
    );

    sae_scan_table(
        $pdo,
        'reviews',
        'review',
        'review',
        ['status', 'moderation_status'],
        ['id', 'title'],
        ['created_at', 'created_on', 'date_created'],
        null
    );

    sae_scan_subscriptions($pdo);
    sae_scan_overdue_subscription_payments($pdo);

} catch (Throwable $e) {
    $errors[] = $e->getMessage();
}

/* ---------------------------------------------------------
   COMMAND-LINE SUMMARY
--------------------------------------------------------- */

echo "Tavulani Super Admin notification engine completed.\n";
echo "Records checked: " . $checkedCount . "\n";
echo "New notifications created: " . $createdCount . "\n";

if ($errors) {
    echo "\nWarnings/errors:\n";

    foreach ($errors as $error) {
        echo "- " . $error . "\n";
    }
}

echo "\n";
