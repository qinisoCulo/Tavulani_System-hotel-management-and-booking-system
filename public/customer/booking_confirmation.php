<?php
require_once __DIR__ . '/../../app/bootstrap.php';

function confirmationEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
$reference = trim((string)($_GET['reference'] ?? ''));
$booking = null;
$items = [];
$dbError = false;

if (!$userId || (($_SESSION['user_role'] ?? '') !== 'customer')) {
    header('Location: ../login.php');
    exit;
}
if ($reference === '' || strlen($reference) > 24) {
    http_response_code(404);
} else {
    try {
        $stmt = $pdo->prepare("SELECT b.id, b.booking_reference, b.check_in, b.check_out, b.adults, b.children, b.status, b.payment_method, b.subtotal, b.taxes, b.fees, b.total_amount, b.currency, b.created_at, a.name AS accommodation_name, a.city FROM bookings b JOIN accommodations a ON a.id = b.accommodation_id WHERE b.booking_reference = ? AND b.customer_user_id = ? LIMIT 1");
        $stmt->execute([$reference, $userId]);
        $booking = $stmt->fetch();
        if ($booking) {
            $itemStmt = $pdo->prepare('SELECT bi.room_quantity, bi.guests, bi.nightly_price, bi.nights, bi.line_total, rt.name AS room_name FROM booking_items bi JOIN room_types rt ON rt.id = bi.room_type_id WHERE bi.booking_id = ?');
            $itemStmt->execute([$booking['id']]);
            $items = $itemStmt->fetchAll();
        }
    } catch (PDOException $e) {
        error_log('Booking confirmation database error: ' . $e->getMessage());
        $dbError = true;
    }
}
$statusLabels = [
    'pending_accommodation_approval' => 'Awaiting property approval',
    'awaiting_payment' => 'Awaiting payment',
    'confirmed' => 'Confirmed', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled',
    'checked_in' => 'Checked in', 'completed' => 'Completed', 'no_show' => 'No-show', 'expired' => 'Expired'
];
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Booking Confirmation | Tavulani</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"><style>body{background:#f5f7fb;color:#172033;font-family:"Segoe UI",Arial,sans-serif}.card{border:1px solid #e8edf5;border-radius:15px}.brand{font-weight:800;text-decoration:none;color:#172033;font-size:21px}.brand i{color:#2563eb}</style></head>
<body><nav class="navbar bg-white border-bottom py-3"><div class="container"><a class="brand" href="../index.php"><i class="bi bi-buildings me-2"></i>Tavulani</a><a href="dashboard.php" class="btn btn-outline-primary btn-sm">My Dashboard</a></div></nav>
<main class="container py-5" style="max-width:850px">
<?php if ($dbError): ?><div class="alert alert-danger">We could not load your booking details. Please try again later.</div>
<?php elseif (!$booking): ?><div class="card bg-white p-4 text-center"><h1 class="h4">Booking not found</h1><p class="text-secondary">We couldn't find a booking matching this reference under your account.</p><a class="btn btn-primary" href="hotels.php">Browse accommodation</a></div>
<?php else: ?>
<div class="card bg-white p-4 p-md-5 mb-4"><div class="text-primary fs-1 mb-2"><i class="bi bi-check-circle"></i></div><h1 class="h3 fw-bold">Your booking request has been received</h1><p class="text-secondary">Keep your booking reference for your records. The booking status below explains what happens next.</p><div class="bg-light rounded p-3 mb-3"><div class="small text-secondary">Booking reference</div><div class="h4 fw-bold mb-0"><?= confirmationEscape($booking['booking_reference']) ?></div></div><div class="d-flex flex-wrap gap-2 align-items-center mb-4"><span class="badge text-bg-primary"><?= confirmationEscape($statusLabels[$booking['status']] ?? $booking['status']) ?></span><span class="badge text-bg-light border text-dark"><?= $booking['payment_method'] === 'online' ? 'Online payment selected' : 'Pay at property selected' ?></span></div><h2 class="h5 fw-bold">Stay details</h2><div class="row g-3 mb-4"><div class="col-md-6"><div class="text-secondary small">Accommodation</div><strong><?= confirmationEscape($booking['accommodation_name']) ?></strong><div class="text-secondary small"><?= confirmationEscape($booking['city']) ?></div></div><div class="col-md-6"><div class="text-secondary small">Guests</div><strong><?= (int)$booking['adults'] ?> adult(s), <?= (int)$booking['children'] ?> child(ren)</strong></div><div class="col-md-6"><div class="text-secondary small">Check-in</div><strong><?= confirmationEscape($booking['check_in']) ?></strong></div><div class="col-md-6"><div class="text-secondary small">Check-out</div><strong><?= confirmationEscape($booking['check_out']) ?></strong></div></div><h2 class="h5 fw-bold">Room summary</h2><?php foreach ($items as $item): ?><div class="d-flex justify-content-between gap-3 border-bottom py-2"><div><strong><?= confirmationEscape($item['room_name']) ?></strong><div class="text-secondary small"><?= (int)$item['room_quantity'] ?> room(s) · <?= (int)$item['nights'] ?> night(s) · <?= (int)$item['guests'] ?> guest(s)</div></div><strong><?= confirmationEscape($booking['currency']) ?> <?= number_format((float)$item['line_total'], 2) ?></strong></div><?php endforeach; ?><div class="d-flex justify-content-between fs-5 fw-bold pt-3"><span>Total</span><span><?= confirmationEscape($booking['currency']) ?> <?= number_format((float)$booking['total_amount'], 2) ?></span></div>
<?php if ($booking['payment_method'] === 'online'): ?><div class="alert alert-warning mt-4 mb-0">Online payment gateway integration is not connected yet. This booking is marked as awaiting payment; no payment has been taken.</div><?php else: ?><div class="alert alert-info mt-4 mb-0">Payment is due at the property. The accommodation still needs to review this booking request.</div><?php endif; ?></div><div class="d-flex flex-wrap gap-2"><a href="dashboard.php" class="btn btn-primary">View my bookings</a><a href="hotels.php" class="btn btn-outline-secondary">Find another stay</a></div>
<?php endif; ?></main></body></html>
