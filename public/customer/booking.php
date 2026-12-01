<?php
require_once __DIR__ . '/../../app/bootstrap.php';

function bookingEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function bookingFail(string $message, int $status = 400): void
{
    http_response_code($status);
    $safe = bookingEscape($message);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Booking | Tavulani</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head><body class="bg-light"><main class="container py-5"><div class="card border-0 shadow-sm mx-auto p-4" style="max-width:650px"><h1 class="h4">We could not complete your booking</h1><p>' . $safe . '</p><a class="btn btn-primary" href="javascript:history.back()">Go back</a> <a class="btn btn-outline-secondary" href="hotels.php">Browse accommodation</a></div></main></body></html>';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: hotels.php');
    exit;
}

$postedCsrf = (string)($_POST['csrf_token'] ?? '');
$sessionCsrf = (string)($_SESSION['booking_csrf'] ?? '');
if ($sessionCsrf === '' || !hash_equals($sessionCsrf, $postedCsrf)) {
    bookingFail('Your booking form expired. Please refresh the property page and try again.', 419);
}

$userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
if (!$userId || (($_SESSION['user_role'] ?? '') !== 'customer')) {
    $_SESSION['booking_notice'] = 'Please sign in with a customer account before making a booking.';
    header('Location: ../login.php');
    exit;
}

$accommodationId = filter_input(INPUT_POST, 'accommodation_id', FILTER_VALIDATE_INT);
$roomTypeId = filter_input(INPUT_POST, 'room_type_id', FILTER_VALIDATE_INT);
$adults = filter_input(INPUT_POST, 'adults', FILTER_VALIDATE_INT);
$children = filter_input(INPUT_POST, 'children', FILTER_VALIDATE_INT);
$quantity = filter_input(INPUT_POST, 'room_quantity', FILTER_VALIDATE_INT);
$checkIn = trim((string)($_POST['check_in'] ?? ''));
$checkOut = trim((string)($_POST['check_out'] ?? ''));
$paymentMethod = (string)($_POST['payment_method'] ?? '');
$specialRequests = trim((string)($_POST['special_requests'] ?? ''));
$isDate = static function (string $value): bool {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
};

if (!$accommodationId || !$roomTypeId || !$adults || $adults < 1 || $adults > 10 || $children === false || $children < 0 || $children > 10 || !$quantity || $quantity < 1 || $quantity > 10) {
    bookingFail('Please check the room, guest and quantity details you selected.');
}
if (!$isDate($checkIn) || !$isDate($checkOut) || $checkIn < date('Y-m-d') || $checkOut <= $checkIn) {
    bookingFail('Please choose valid check-in and check-out dates. Check-out must be after check-in.');
}
if (!in_array($paymentMethod, ['online', 'pay_at_property'], true)) {
    bookingFail('Please select a valid payment method.');
}
if (strlen($specialRequests) > 2000) {
    bookingFail('Special requests must be 2,000 characters or fewer.');
}

try {
    $pdo->beginTransaction();

    $propertyStmt = $pdo->prepare("SELECT id, name FROM accommodations WHERE id = ? AND approval_status = 'approved' LIMIT 1");
    $propertyStmt->execute([$accommodationId]);
    $property = $propertyStmt->fetch();
    if (!$property) {
        $pdo->rollBack();
        bookingFail('This accommodation is unavailable or has not been approved.');
    }

    $roomStmt = $pdo->prepare("SELECT id, name, max_guests, base_price, currency, total_rooms FROM room_types WHERE id = ? AND accommodation_id = ? AND status = 'active' LIMIT 1 FOR UPDATE");
    $roomStmt->execute([$roomTypeId, $accommodationId]);
    $room = $roomStmt->fetch();
    if (!$room) {
        $pdo->rollBack();
        bookingFail('The selected room type is not available at this property.');
    }
    if (($adults + $children) > ((int)$room['max_guests'] * $quantity)) {
        $pdo->rollBack();
        bookingFail('The selected number of guests exceeds the capacity of the rooms selected. Please choose more rooms or a different room type.');
    }

    $start = new DateTimeImmutable($checkIn);
    $end = new DateTimeImmutable($checkOut);
    $nights = (int)$start->diff($end)->days;
    $dateList = [];
    for ($date = $start; $date < $end; $date = $date->modify('+1 day')) {
        $dateList[] = $date->format('Y-m-d');
    }

    // Lock each night's inventory row to prevent simultaneous bookings exceeding stock.
    $inventoryStmt = $pdo->prepare('SELECT id, total_rooms, booked_rooms, is_closed, price_override FROM room_inventory WHERE room_type_id = ? AND inventory_date = ? FOR UPDATE');
    $inventoryRows = [];
    $nightlyPrices = [];
    foreach ($dateList as $date) {
        $inventoryStmt->execute([$roomTypeId, $date]);
        $inventory = $inventoryStmt->fetch();
        if (!$inventory) {
            $pdo->rollBack();
            bookingFail('Availability has not been configured for ' . $date . '. Please choose dates within the published availability period or contact the property.');
        }
        if ((int)$inventory['is_closed'] === 1 || ((int)$inventory['total_rooms'] - (int)$inventory['booked_rooms']) < $quantity) {
            $pdo->rollBack();
            bookingFail('There are not enough rooms available for every night of your selected stay. Please change your dates or room quantity.');
        }
        $inventoryRows[] = $inventory;
        $nightlyPrices[] = $inventory['price_override'] !== null ? (float)$inventory['price_override'] : (float)$room['base_price'];
    }

    $subtotal = 0.0;
    foreach ($nightlyPrices as $price) {
        $subtotal += $price * $quantity;
    }
    $status = $paymentMethod === 'online' ? 'awaiting_payment' : 'pending_accommodation_approval';
    $reference = 'STY-' . strtoupper(bin2hex(random_bytes(5)));

    $bookingStmt = $pdo->prepare("INSERT INTO bookings (booking_reference, customer_user_id, accommodation_id, check_in, check_out, adults, children, special_requests, status, payment_method, subtotal, taxes, fees, total_amount, currency) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, 0.00, ?, ?)");
    $bookingStmt->execute([$reference, $userId, $accommodationId, $checkIn, $checkOut, $adults, $children, $specialRequests !== '' ? $specialRequests : null, $status, $paymentMethod, $subtotal, $subtotal, $room['currency']]);
    $bookingId = (int)$pdo->lastInsertId();

    $itemStmt = $pdo->prepare('INSERT INTO booking_items (booking_id, room_type_id, room_quantity, guests, nightly_price, nights, line_total) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $averageNightly = $subtotal / max(1, $nights * $quantity);
    $itemStmt->execute([$bookingId, $roomTypeId, $quantity, $adults + $children, $averageNightly, $nights, $subtotal]);

    $paymentStatus = $paymentMethod === 'online' ? 'pending' : 'pending';
    $paymentStmt = $pdo->prepare('INSERT INTO payments (booking_id, provider, provider_reference, payment_method, status, amount, currency) VALUES (?, ?, NULL, ?, ?, ?, ?)');
    $paymentStmt->execute([$bookingId, $paymentMethod === 'online' ? 'gateway_pending_setup' : null, $paymentMethod, $paymentStatus, $subtotal, $room['currency']]);

    // Hold inventory for this booking while it awaits the next step.
    $updateInventory = $pdo->prepare('UPDATE room_inventory SET booked_rooms = booked_rooms + ? WHERE id = ?');
    foreach ($inventoryRows as $inventory) {
        $updateInventory->execute([$quantity, $inventory['id']]);
    }

    $notify = $pdo->prepare("INSERT INTO notifications (user_id, accommodation_id, notification_type, title, message, related_type, related_id) SELECT owner_user_id, ?, 'new_booking', 'New booking request', ?, 'booking', ? FROM accommodations WHERE id = ?");
    $notify->execute([$accommodationId, 'Booking ' . $reference . ' has been submitted for ' . $property['name'] . '.', $bookingId, $accommodationId]);

    $pdo->commit();
    header('Location: booking_confirmation.php?reference=' . urlencode($reference));
    exit;
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Booking creation error: ' . $e->getMessage());
    bookingFail('A database error prevented the booking from being created. Please try again. If this continues, check the PHP error log.', 500);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Booking processing error: ' . $e->getMessage());
    bookingFail('Something went wrong while processing your booking. Please try again.', 500);
}
