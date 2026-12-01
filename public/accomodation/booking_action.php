<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/includes/permissions.php';

/*
 * Tavulani accommodation booking actions.
 * Expected POST fields from bookings.php:
 * csrf_token, property_id, booking_id, action
 * Supported actions: approve, reject, check_in, check_out.
 */

function tavulaniBookingActionRedirect(int $propertyId, string $type, string $message): void
{
    $_SESSION['booking_flash'] = [
        'type' => $type,
        'message' => $message,
    ];

    header('Location: bookings.php?property_id=' . $propertyId);
    exit;
}

function tavulaniReleaseBookingInventory(PDO $pdo, int $bookingId, string $checkIn, string $checkOut): void
{
    $itemsStmt = $pdo->prepare(
        'SELECT room_type_id, room_quantity
         FROM booking_items
         WHERE booking_id = :booking_id
         ORDER BY room_type_id'
    );
    $itemsStmt->execute(['booking_id' => $bookingId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$items) {
        throw new RuntimeException('The booking has no room items; inventory was not changed.');
    }

    $start = new DateTimeImmutable($checkIn);
    $end = new DateTimeImmutable($checkOut);
    $dates = [];

    for ($date = $start; $date < $end; $date = $date->modify('+1 day')) {
        $dates[] = $date->format('Y-m-d');
    }

    $releaseStmt = $pdo->prepare(
        'UPDATE room_inventory
         SET booked_rooms = CASE
             WHEN booked_rooms >= :quantity THEN booked_rooms - :quantity_check
             ELSE 0
         END
         WHERE room_type_id = :room_type_id
           AND inventory_date = :inventory_date'
    );

    foreach ($items as $item) {
        $roomTypeId = (int) $item['room_type_id'];
        $quantity = (int) $item['room_quantity'];

        foreach ($dates as $date) {
            $releaseStmt->execute([
                'quantity' => $quantity,
                'quantity_check' => $quantity,
                'room_type_id' => $roomTypeId,
                'inventory_date' => $date,
            ]);
        }
    }
}

if (empty($_SESSION['user_id']) || !in_array($_SESSION['user_role'] ?? '', ['accommodation_owner', 'accommodation_staff'], true)) {
    header('Location: ../customer/login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

$userId = (int) $_SESSION['user_id'];
$userRole = (string) $_SESSION['user_role'];
$propertyId = filter_var($_POST['property_id'] ?? null, FILTER_VALIDATE_INT);
$bookingId = filter_var($_POST['booking_id'] ?? null, FILTER_VALIDATE_INT);
$action = trim((string) ($_POST['action'] ?? ''));
$submittedCsrf = (string) ($_POST['csrf_token'] ?? '');

if (!$propertyId || $propertyId < 1 || !$bookingId || $bookingId < 1) {
    http_response_code(400);
    exit('Invalid property or booking.');
}

if (empty($_SESSION['accommodation_csrf']) || !hash_equals((string) $_SESSION['accommodation_csrf'], $submittedCsrf)) {
    tavulaniBookingActionRedirect((int) $propertyId, 'danger', 'Your security token expired or is invalid. Refresh the bookings page and try again.');
}

$validActions = ['approve', 'reject', 'check_in', 'check_out'];
if (!in_array($action, $validActions, true)) {
    tavulaniBookingActionRedirect((int) $propertyId, 'danger', 'That booking action is not supported.');
}

try {
    // This checks both property assignment and the permission needed for this action.
    $permission = in_array($action, ['approve', 'reject'], true)
        ? 'bookings.manage'
        : 'bookings.checkin';

    accommodation_require_permission($pdo, $userId, $userRole, (int) $propertyId, $permission);

    $pdo->beginTransaction();

    // Lock the booking row so double-clicks/concurrent requests cannot apply the transition twice.
    $bookingStmt = $pdo->prepare(
        'SELECT id, booking_reference, customer_user_id, accommodation_id,
                check_in, check_out, payment_method, status
         FROM bookings
         WHERE id = :booking_id
           AND accommodation_id = :accommodation_id
         LIMIT 1
         FOR UPDATE'
    );
    $bookingStmt->execute([
        'booking_id' => (int) $bookingId,
        'accommodation_id' => (int) $propertyId,
    ]);
    $booking = $bookingStmt->fetch(PDO::FETCH_ASSOC);

    if (!$booking) {
        throw new DomainException('This booking was not found for the selected accommodation.');
    }

    $oldStatus = (string) $booking['status'];
    $newStatus = '';
    $auditAction = '';
    $notificationTitle = '';
    $notificationMessage = '';
    $releaseInventory = false;

    switch ($action) {
        case 'approve':
            if ($oldStatus !== 'pending_accommodation_approval') {
                throw new DomainException('Only bookings awaiting accommodation approval can be approved.');
            }
            // Online checkout is not integrated yet. Never treat an unpaid online booking as confirmed.
            if ((string) $booking['payment_method'] !== 'pay_at_property') {
                throw new DomainException('This booking is not eligible for approval. Online payment must be verified by the payment provider first.');
            }
            $newStatus = 'confirmed';
            $auditAction = 'booking_approved';
            $notificationTitle = 'Booking approved';
            $notificationMessage = 'Your booking ' . $booking['booking_reference'] . ' has been approved and confirmed. Payment is due at the property according to its terms.';
            $update = $pdo->prepare(
                "UPDATE bookings
                 SET status = 'confirmed', accepted_at = NOW(), confirmed_at = NOW()
                 WHERE id = :booking_id AND status = 'pending_accommodation_approval'"
            );
            $update->execute(['booking_id' => (int) $bookingId]);
            break;

        case 'reject':
            if ($oldStatus !== 'pending_accommodation_approval') {
                throw new DomainException('Only bookings awaiting accommodation approval can be rejected from this page.');
            }
            $newStatus = 'rejected';
            $auditAction = 'booking_rejected';
            $notificationTitle = 'Booking request declined';
            $notificationMessage = 'Your booking request ' . $booking['booking_reference'] . ' was declined by the accommodation. Please choose another property or contact support if you need help.';
            $releaseInventory = true;
            $update = $pdo->prepare(
                "UPDATE bookings
                 SET status = 'rejected', cancelled_at = NOW(), cancellation_reason = 'Rejected by accommodation'
                 WHERE id = :booking_id AND status = 'pending_accommodation_approval'"
            );
            $update->execute(['booking_id' => (int) $bookingId]);
            break;

        case 'check_in':
            if ($oldStatus !== 'confirmed') {
                throw new DomainException('Only confirmed bookings can be checked in.');
            }
            $newStatus = 'checked_in';
            $auditAction = 'booking_checked_in';
            $notificationTitle = 'Guest checked in';
            $notificationMessage = 'Your booking ' . $booking['booking_reference'] . ' has been marked as checked in by the accommodation.';
            $update = $pdo->prepare(
                "UPDATE bookings SET status = 'checked_in'
                 WHERE id = :booking_id AND status = 'confirmed'"
            );
            $update->execute(['booking_id' => (int) $bookingId]);
            break;

        case 'check_out':
            if ($oldStatus !== 'checked_in') {
                throw new DomainException('Only checked-in bookings can be checked out.');
            }
            if ((string) $booking['check_out'] > date('Y-m-d')) {
                throw new DomainException('The scheduled check-out date has not arrived. For an early departure, use the agreed property procedure and update the booking safely.');
            }
            $newStatus = 'completed';
            $auditAction = 'booking_checked_out';
            $notificationTitle = 'Stay completed';
            $notificationMessage = 'Your booking ' . $booking['booking_reference'] . ' has been marked as completed.';
            $releaseInventory = true;
            $update = $pdo->prepare(
                "UPDATE bookings SET status = 'completed'
                 WHERE id = :booking_id AND status = 'checked_in'"
            );
            $update->execute(['booking_id' => (int) $bookingId]);
            break;
    }

    if ($update->rowCount() !== 1) {
        throw new DomainException('The booking status changed before this action could be completed. Refresh and try again.');
    }

    if ($releaseInventory) {
        tavulaniReleaseBookingInventory(
            $pdo,
            (int) $bookingId,
            (string) $booking['check_in'],
            (string) $booking['check_out']
        );
    }

    $notifyStmt = $pdo->prepare(
        'INSERT INTO notifications
            (user_id, accommodation_id, notification_type, title, message, related_type, related_id)
         VALUES
            (:user_id, :accommodation_id, :notification_type, :title, :message, :related_type, :related_id)'
    );
    $notifyStmt->execute([
        'user_id' => (int) $booking['customer_user_id'],
        'accommodation_id' => (int) $booking['accommodation_id'],
        'notification_type' => 'booking_update',
        'title' => $notificationTitle,
        'message' => $notificationMessage,
        'related_type' => 'booking',
        'related_id' => (int) $bookingId,
    ]);

    $metadata = json_encode([
        'booking_reference' => (string) $booking['booking_reference'],
        'action' => $action,
        'old_status' => $oldStatus,
        'new_status' => $newStatus,
        'inventory_released' => $releaseInventory,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $auditStmt = $pdo->prepare(
        'INSERT INTO audit_logs
            (actor_user_id, accommodation_id, action, entity_type, entity_id, ip_address, metadata)
         VALUES
            (:actor_user_id, :accommodation_id, :action, :entity_type, :entity_id, :ip_address, :metadata)'
    );
    $auditStmt->execute([
        'actor_user_id' => $userId,
        'accommodation_id' => (int) $booking['accommodation_id'],
        'action' => $auditAction,
        'entity_type' => 'booking',
        'entity_id' => (int) $bookingId,
        'ip_address' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
        'metadata' => $metadata ?: '{}',
    ]);

    $pdo->commit();

    $successMessages = [
        'approve' => 'Booking approved and confirmed.',
        'reject' => 'Booking rejected and its held inventory released.',
        'check_in' => 'Guest checked in successfully.',
        'check_out' => 'Stay completed and inventory hold released.',
    ];
    tavulaniBookingActionRedirect((int) $propertyId, 'success', $successMessages[$action]);
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    tavulaniBookingActionRedirect((int) $propertyId, 'danger', $e->getMessage());
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Tavulani booking action failed: ' . $e->getMessage());
    tavulaniBookingActionRedirect((int) $propertyId, 'danger', 'The booking action could not be completed. No changes were saved. Check the PHP error log if the problem continues.');
}
