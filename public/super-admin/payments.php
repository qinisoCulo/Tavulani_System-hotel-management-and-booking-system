
<?php
require_once __DIR__ . '/_admin.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function pay_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function pay_money($value): string {
    return 'R ' . number_format((float)$value, 2);
}

function pay_csrf(): string {
    if (empty($_SESSION['super_admin_csrf'])) {
        $_SESSION['super_admin_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['super_admin_csrf'];
}

function pay_check_csrf(): void {
    $submitted = (string)($_POST['csrf_token'] ?? '');
    $stored = (string)($_SESSION['super_admin_csrf'] ?? '');

    if ($stored === '' || !hash_equals($stored, $submitted)) {
        throw new RuntimeException('Security token expired. Refresh the page and try again.');
    }
}

function pay_redirect(string $type, string $message): void {
    $_SESSION['payments_flash'] = ['type' => $type, 'message' => $message];
    header('Location: payments.php');
    exit;
}

function pay_positive_amount($value): float {
    if (!is_numeric($value) || (float)$value < 0) {
        throw new RuntimeException('Enter a valid non-negative amount.');
    }

    return round((float)$value, 2);
}

function pay_date_or_null(string $value): ?string {
    if (trim($value) === '') {
        return null;
    }

    $date = DateTime::createFromFormat('Y-m-d\TH:i', $value);

    if (!$date) {
        throw new RuntimeException('Enter a valid date and time.');
    }

    return $date->format('Y-m-d H:i:s');
}

function pay_datetime_input($value): string {
    if (!$value) return '';
    return date('Y-m-d\TH:i', strtotime($value));
}

$flash = $_SESSION['payments_flash'] ?? null;
unset($_SESSION['payments_flash']);

try {
    /*
     * All changes require a POST request and a valid CSRF token.
     */
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        pay_check_csrf();

        $action = (string)($_POST['action'] ?? '');
        $adminId = (int)($_SESSION['user_id'] ?? 0);

        /*
         * CUSTOMER BOOKING PAYMENTS
         */
        if ($action === 'save_booking_payment') {
            $id = (int)($_POST['id'] ?? 0);
            $bookingId = (int)($_POST['booking_id'] ?? 0);
            $amount = pay_positive_amount($_POST['amount'] ?? '');
            $method = (string)($_POST['payment_method'] ?? '');
            $status = (string)($_POST['status'] ?? 'pending');
            $provider = trim((string)($_POST['provider'] ?? ''));
            $reference = trim((string)($_POST['provider_reference'] ?? ''));
            $paidAt = pay_date_or_null((string)($_POST['paid_at'] ?? ''));

            if (!in_array($method, ['online', 'pay_at_property'], true)) {
                throw new RuntimeException('Invalid booking payment method.');
            }

            $validStatuses = [
                'pending', 'requires_action', 'paid', 'failed',
                'cancelled', 'partially_refunded', 'refunded'
            ];

            if (!in_array($status, $validStatuses, true)) {
                throw new RuntimeException('Invalid booking payment status.');
            }

            if ($status === 'paid' && !$paidAt) {
                $paidAt = date('Y-m-d H:i:s');
            }

            if ($status !== 'paid' && !$paidAt) {
                $paidAt = null;
            }

            if ($id > 0) {
                $stmt = $pdo->prepare(
                    "UPDATE payments
                     SET amount = ?, payment_method = ?, status = ?,
                         provider = ?, provider_reference = ?, paid_at = ?
                     WHERE id = ?"
                );

                $stmt->execute([
                    $amount, $method, $status,
                    $provider !== '' ? $provider : null,
                    $reference !== '' ? $reference : null,
                    $paidAt, $id
                ]);

                pay_redirect('success', 'Booking payment record updated.');
            }

            if ($bookingId < 1) {
                throw new RuntimeException('Select a valid booking.');
            }

            $stmt = $pdo->prepare(
                "SELECT id, currency FROM bookings WHERE id = ? LIMIT 1"
            );
            $stmt->execute([$bookingId]);
            $booking = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$booking) {
                throw new RuntimeException('The selected booking does not exist.');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO payments
                    (booking_id, provider, provider_reference, payment_method,
                     status, amount, currency, paid_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );

            $stmt->execute([
                $bookingId,
                $provider !== '' ? $provider : null,
                $reference !== '' ? $reference : null,
                $method, $status, $amount,
                $booking['currency'] ?: 'ZAR',
                $paidAt
            ]);

            pay_redirect('success', 'Booking payment record created.');
        }

        if ($action === 'delete_booking_payment') {
            $id = (int)($_POST['id'] ?? 0);

            $stmt = $pdo->prepare(
                "SELECT status FROM payments WHERE id = ? LIMIT 1"
            );
            $stmt->execute([$id]);
            $payment = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$payment) {
                throw new RuntimeException('Payment record not found.');
            }

            if (!in_array($payment['status'], ['pending', 'failed', 'cancelled'], true)) {
                throw new RuntimeException(
                    'Only pending, failed or cancelled booking payment records can be deleted.'
                );
            }

            $stmt = $pdo->prepare("DELETE FROM payments WHERE id = ?");
            $stmt->execute([$id]);

            pay_redirect('success', 'Eligible booking payment record deleted.');
        }

        /*
         * ACCOMMODATION SUBSCRIPTION PAYMENTS
         */
        if ($action === 'record_subscription_payment') {
            $subscriptionId = (int)($_POST['subscription_id'] ?? 0);
            $amount = pay_positive_amount($_POST['amount'] ?? '');
            $method = trim((string)($_POST['payment_method'] ?? 'bank_transfer'));
            $reference = trim((string)($_POST['payment_reference'] ?? ''));
            $status = (string)($_POST['status'] ?? 'pending');
            $paymentDate = pay_date_or_null((string)($_POST['payment_date'] ?? ''));
            $notes = trim((string)($_POST['notes'] ?? ''));

            if ($subscriptionId < 1) {
                throw new RuntimeException('Select an accommodation subscription.');
            }

            if ($method === '' || strlen($method) > 50) {
                throw new RuntimeException('Enter a valid payment method.');
            }

            if (!in_array($status, ['pending', 'paid', 'failed', 'cancelled', 'refunded'], true)) {
                throw new RuntimeException('Invalid subscription payment status.');
            }

            if ($status === 'paid' && !$paymentDate) {
                $paymentDate = date('Y-m-d H:i:s');
            }

            $stmt = $pdo->prepare(
                "SELECT s.id, s.billing_cycle, s.status, s.starts_at, s.ends_at,
                        s.accommodation_id, a.name AS accommodation_name,
                        p.name AS plan_name
                 FROM subscriptions s
                 JOIN accommodations a ON a.id = s.accommodation_id
                 JOIN subscription_plans p ON p.id = s.plan_id
                 WHERE s.id = ?
                 LIMIT 1"
            );
            $stmt->execute([$subscriptionId]);
            $subscription = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$subscription) {
                throw new RuntimeException('The selected subscription was not found.');
            }

            $pdo->beginTransaction();

            $periodStart = null;
            $periodEnd = null;

            if ($status === 'paid') {
                $now = new DateTimeImmutable();

                if (!empty($subscription['ends_at'])) {
                    $existingEnd = new DateTimeImmutable($subscription['ends_at']);
                    $base = $existingEnd > $now ? $existingEnd : $now;
                } else {
                    $base = $now;
                }

                $periodStart = $base->format('Y-m-d H:i:s');

                $periodEnd = $subscription['billing_cycle'] === 'yearly'
                    ? $base->modify('+1 year')->format('Y-m-d H:i:s')
                    : $base->modify('+1 month')->format('Y-m-d H:i:s');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO subscription_payments
                    (subscription_id, amount, currency, payment_method,
                     payment_reference, status, payment_date,
                     period_start, period_end, notes, recorded_by)
                 VALUES (?, ?, 'ZAR', ?, ?, ?, ?, ?, ?, ?, ?)"
            );

            $stmt->execute([
                $subscriptionId,
                $amount,
                $method,
                $reference !== '' ? $reference : null,
                $status,
                $paymentDate,
                $periodStart,
                $periodEnd,
                $notes !== '' ? $notes : null,
                $adminId ?: null
            ]);

            /*
             * Extend the subscription only when the newly recorded
             * payment is marked paid.
             */
            if ($status === 'paid') {
                $stmt = $pdo->prepare(
                    "UPDATE subscriptions
                     SET starts_at = COALESCE(starts_at, ?),
                         ends_at = ?,
                         status = 'active',
                         cancelled_at = NULL
                     WHERE id = ?"
                );

                $stmt->execute([
                    $periodStart,
                    $periodEnd,
                    $subscriptionId
                ]);
            }

            $pdo->commit();

            pay_redirect(
                'success',
                $status === 'paid'
                    ? 'Payment recorded and subscription period extended.'
                    : 'Subscription payment record created.'
            );
        }

        if ($action === 'edit_subscription_payment') {
            $id = (int)($_POST['id'] ?? 0);
            $amount = pay_positive_amount($_POST['amount'] ?? '');
            $method = trim((string)($_POST['payment_method'] ?? ''));
            $reference = trim((string)($_POST['payment_reference'] ?? ''));
            $status = (string)($_POST['status'] ?? '');
            $paymentDate = pay_date_or_null((string)($_POST['payment_date'] ?? ''));
            $notes = trim((string)($_POST['notes'] ?? ''));

            if ($id < 1 || $method === '' || strlen($method) > 50) {
                throw new RuntimeException('Enter valid subscription payment details.');
            }

            if (!in_array($status, ['pending', 'paid', 'failed', 'cancelled', 'refunded'], true)) {
                throw new RuntimeException('Invalid subscription payment status.');
            }

            $stmt = $pdo->prepare(
                "SELECT id, status FROM subscription_payments WHERE id = ?"
            );
            $stmt->execute([$id]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                throw new RuntimeException('Subscription payment not found.');
            }

            /*
             * Do not silently change an unpaid record to paid here:
             * use the Record Subscription Payment form to record a
             * new payment and extend the subscription period.
             */
            if ($existing['status'] !== 'paid' && $status === 'paid') {
                throw new RuntimeException(
                    'To register a received payment, create a new payment record with status Paid.'
                );
            }

            if ($existing['status'] === 'paid' && $status !== 'paid') {
                throw new RuntimeException(
                    'Paid financial records cannot be changed to an unpaid status.'
                );
            }

            $stmt = $pdo->prepare(
                "UPDATE subscription_payments
                 SET amount = ?, payment_method = ?, payment_reference = ?,
                     status = ?, payment_date = ?, notes = ?
                 WHERE id = ?"
            );

            $stmt->execute([
                $amount, $method,
                $reference !== '' ? $reference : null,
                $status, $paymentDate,
                $notes !== '' ? $notes : null,
                $id
            ]);

            pay_redirect('success', 'Subscription payment record updated.');
        }

        if ($action === 'delete_subscription_payment') {
            $id = (int)($_POST['id'] ?? 0);

            $stmt = $pdo->prepare(
                "SELECT status FROM subscription_payments WHERE id = ?"
            );
            $stmt->execute([$id]);
            $payment = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$payment) {
                throw new RuntimeException('Subscription payment not found.');
            }

            if ($payment['status'] === 'paid') {
                throw new RuntimeException(
                    'Paid subscription payment history cannot be deleted.'
                );
            }

            $stmt = $pdo->prepare(
                "DELETE FROM subscription_payments WHERE id = ?"
            );
            $stmt->execute([$id]);

            pay_redirect('success', 'Subscription payment record deleted.');
        }

        if ($action === 'toggle_subscription') {
            $subscriptionId = (int)($_POST['subscription_id'] ?? 0);
            $operation = (string)($_POST['operation'] ?? '');

            $stmt = $pdo->prepare(
                "SELECT id, status FROM subscriptions WHERE id = ? LIMIT 1"
            );
            $stmt->execute([$subscriptionId]);
            $subscription = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$subscription) {
                throw new RuntimeException('Subscription not found.');
            }

            if ($operation === 'suspend') {
                $stmt = $pdo->prepare(
                    "UPDATE subscriptions SET status = 'suspended' WHERE id = ?"
                );
                $stmt->execute([$subscriptionId]);
                pay_redirect('success', 'Subscription suspended.');
            }

            if ($operation === 'activate') {
                $stmt = $pdo->prepare(
                    "UPDATE subscriptions SET status = 'active' WHERE id = ?"
                );
                $stmt->execute([$subscriptionId]);
                pay_redirect('success', 'Subscription reactivated.');
            }

            throw new RuntimeException('Invalid subscription action.');
        }

        throw new RuntimeException('Unknown payment action.');
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $flash = [
        'type' => 'danger',
        'message' => $e instanceof PDOException
            ? 'Database error. Check that the required tables and columns exist.'
            : $e->getMessage()
    ];
}

/*
 * Load page data.
 */
$csrf = pay_csrf();

$bookingPayments = [];
$bookings = [];
$subscriptionPayments = [];
$subscriptions = [];
$stats = [
    'booking_count' => 0,
    'booking_paid' => 0,
    'subscription_paid' => 0,
    'overdue' => 0
];

try {
    $stats['booking_count'] = (int)$pdo->query(
        "SELECT COUNT(*) FROM payments"
    )->fetchColumn();

 $stats['booking_paid'] = (float)$pdo->query(
    "SELECT COALESCE(SUM(amount), 0)
     FROM payments
     WHERE status = 'paid'"
)->fetchColumn();

    $stats['subscription_paid'] = (float)$pdo->query(
        "SELECT COALESCE(SUM(amount), 0)
         FROM subscription_payments WHERE status = 'paid'"
    )->fetchColumn();

    $stmt = $pdo->query(
        "SELECT p.*, b.booking_reference, b.accommodation_id,
                b.customer_user_id, a.name AS accommodation_name,
                u.full_name AS customer_name, u.email AS customer_email
         FROM payments p
         JOIN bookings b ON b.id = p.booking_id
         JOIN accommodations a ON a.id = b.accommodation_id
         JOIN users u ON u.id = b.customer_user_id
         ORDER BY p.created_at DESC
         LIMIT 300"
    );
    $bookingPayments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->query(
        "SELECT b.id, b.booking_reference, a.name AS accommodation_name,
                u.full_name AS customer_name, b.total_amount, b.currency
         FROM bookings b
         JOIN accommodations a ON a.id = b.accommodation_id
         JOIN users u ON u.id = b.customer_user_id
         ORDER BY b.created_at DESC
         LIMIT 500"
    );
    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->query(
        "SELECT s.*, a.name AS accommodation_name, a.city,
                u.full_name AS owner_name, u.email AS owner_email,
                p.name AS plan_name,
                COALESCE(pp.total_paid, 0) AS total_paid
         FROM subscriptions s
         JOIN accommodations a ON a.id = s.accommodation_id
         JOIN users u ON u.id = a.owner_user_id
         JOIN subscription_plans p ON p.id = s.plan_id
         LEFT JOIN (
             SELECT subscription_id, SUM(amount) AS total_paid
             FROM subscription_payments
             WHERE status = 'paid'
             GROUP BY subscription_id
         ) pp ON pp.subscription_id = s.id
         ORDER BY s.created_at DESC"
    );
    $subscriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {    $stmt = $pdo->query(
        "SELECT sp.*, s.accommodation_id, a.name AS accommodation_name,
                p.name AS plan_name
         FROM subscription_payments sp
         JOIN subscriptions s ON s.id = sp.subscription_id
         JOIN accommodations a ON a.id = s.accommodation_id
         JOIN subscription_plans p ON p.id = s.plan_id
         ORDER BY sp.created_at DESC
         LIMIT 300"
    );
    $subscriptionPayments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($subscriptions as $subscription) {
        if (!empty($subscription['ends_at'])) {
            $end = new DateTimeImmutable($subscription['ends_at']);
            $now = new DateTimeImmutable();

            if ($end < $now && !in_array($subscription['status'], ['cancelled'], true)) {
                $stats['overdue']++;
            }
        }
    }
}  catch (Throwable $e) {
    error_log('Super Admin Payments error: ' . $e->getMessage());

    $flash = [
        'type' => 'danger',
        'message' => 'Payment loading error: ' . $e->getMessage()
    ];
}

sa_render_header('Payments', 'payments');
?>

<div class="mb-4">
    <div class="sa-title">Payments & Billing</div>
    <div class="sa-subtitle">
        Manage customer transactions, accommodation subscriptions and overdue accounts.
    </div>
</div>

<?php if ($flash): ?>
    <div class="alert alert-<?=pay_h($flash['type'])?> alert-dismissible fade show">
        <?=pay_h($flash['message'])?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<div class="row g-3 mb-4">
    <div class="col-12 col-md-6 col-xl-3">
        <div class="sa-card sa-stat">
            <div class="sa-stat-label">Booking payment records</div>
            <div class="sa-stat-value"><?=number_format($stats['booking_count'])?></div>
        </div>
    </div>
    <div class="col-12 col-md-6 col-xl-3">
        <div class="sa-card sa-stat">
            <div class="sa-stat-label">Confirmed booking payments</div>
            <div class="sa-stat-value fs-3"><?=pay_money($stats['booking_paid'])?></div>
            <div class="small text-secondary">Less recorded refunds</div>
        </div>
    </div>
    <div class="col-12 col-md-6 col-xl-3">
        <div class="sa-card sa-stat">
            <div class="sa-stat-label">Subscription payments received</div>
            <div class="sa-stat-value fs-3"><?=pay_money($stats['subscription_paid'])?></div>
        </div>
    </div>
    <div class="col-12 col-md-6 col-xl-3">
        <div class="sa-card sa-stat">
            <div class="sa-stat-label">Overdue subscriptions</div>
            <div class="sa-stat-value"><?=number_format($stats['overdue'])?></div>
            <div class="small text-secondary">Based on subscription end dates</div>
        </div>
    </div>
</div>

<ul class="nav nav-tabs mb-3" role="tablist">
    <li class="nav-item">
        <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#booking-payments" type="button">
            Customer Booking Payments
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#subscription-billing" type="button">
            Accommodation Subscriptions
        </button>
    </li>
</ul>

<div class="tab-content">

    <!-- CUSTOMER BOOKING PAYMENTS -->
    <div class="tab-pane fade show active" id="booking-payments">

        <div class="sa-card p-3 mb-4">
            <div class="sa-section-title mb-3">Record a customer booking payment</div>

            <form method="post" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?=pay_h($csrf)?>">
                <input type="hidden" name="action" value="save_booking_payment">

                <div class="col-12 col-lg-5">
                    <label class="form-label">Booking / Customer / Accommodation</label>
                    <select name="booking_id" class="form-select" required>
                        <option value="">Choose booking</option>
                        <?php foreach ($bookings as $b): ?>
                            <option value="<?=(int)$b['id']?>">
                                <?=pay_h($b['booking_reference'])?> —
                                <?=pay_h($b['customer_name'])?> —
                                <?=pay_h($b['accommodation_name'])?> —
                                <?=pay_money($b['total_amount'])?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-6 col-lg-2">
                    <label class="form-label">Amount (R)</label>
                    <input type="number" name="amount" class="form-control" min="0" step="0.01" required>
                </div>

                <div class="col-6 col-lg-2">
                    <label class="form-label">Payment method</label>
                    <select name="payment_method" class="form-select" required>
                        <option value="online">Online</option>
                        <option value="pay_at_property">Pay at property</option>
                    </select>
                </div>

                <div class="col-6 col-lg-3">
                    <label class="form-label">Status</label>
                    <select name="status" class="form-select">
                        <option value="pending">Pending</option>
                        <option value="paid">Paid</option>
                        <option value="requires_action">Requires action</option>
                        <option value="failed">Failed</option>
                        <option value="cancelled">Cancelled</option>
                    </select>
                </div>

                <div class="col-12 col-md-4">
                    <label class="form-label">Provider</label>
                    <input type="text" name="provider" class="form-control" placeholder="Bank transfer, gateway, cash...">
                </div>

                <div class="col-12 col-md-4">
                    <label class="form-label">Transaction reference</label>
                    <input type="text" name="provider_reference" class="form-control">
                </div>

                <div class="col-12 col-md-4">
                    <label class="form-label">Paid date/time (optional)</label>
                    <input type="datetime-local" name="paid_at" class="form-control">
                </div>

                <div class="col-12">
                    <button class="btn btn-primary">Record Booking Payment</button>
                </div>
            </form>
        </div>

        <div class="sa-card p-3">
            <div class="sa-section-title mb-3">Customer transaction history</div>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                    <tr>
                        <th>Transaction</th>
                        <th>Customer</th>
                        <th>Accommodation</th>
                        <th>Amount</th>
                        <th>Method / Reference</th>
                        <th>Status</th>
                        <th>Paid at</th>
                        <th>Manage</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($bookingPayments as $p): ?>
                        <tr>
                            <td>
                                <strong>#<?=(int)$p['id']?></strong><br>
                                <small><?=pay_h($p['booking_reference'])?></small>
                            </td>
                            <td>
                                <?=pay_h($p['customer_name'])?><br>
                                <small><?=pay_h($p['customer_email'])?></small>
                            </td>
                            <td><?=pay_h($p['accommodation_name'])?></td>
                            <td><?=pay_money($p['amount'])?> <?=pay_h($p['currency'])?></td>
                            <td>
                                <?=pay_h($p['provider'] ?: $p['payment_method'])?><br>
                                <small><?=pay_h($p['provider_reference'] ?: 'No reference')?></small>
                            </td>
                            <td><span class="badge text-bg-secondary"><?=pay_h($p['status'])?></span></td>
                            <td><?=pay_h($p['paid_at'] ?: '—')?></td>
                            <td style="min-width:280px">
                                <details>
                                    <summary class="btn btn-sm btn-outline-primary">Edit</summary>
                                    <form method="post" class="border rounded p-2 mt-2">
                                        <input type="hidden" name="csrf_token" value="<?=pay_h($csrf)?>">
                                        <input type="hidden" name="action" value="save_booking_payment">
                                        <input type="hidden" name="id" value="<?=(int)$p['id']?>">

                                        <label class="form-label small">Amount</label>
                                        <input type="number" name="amount" class="form-control form-control-sm mb-2"
                                               min="0" step="0.01" value="<?=pay_h($p['amount'])?>" required>

                                        <label class="form-label small">Method</label>
                                        <select name="payment_method" class="form-select form-select-sm mb-2">
                                            <option value="online" <?=$p['payment_method']==='online'?'selected':''?>>Online</option>
                                            <option value="pay_at_property" <?=$p['payment_method']==='pay_at_property'?'selected':''?>>Pay at property</option>
                                        </select>

                                        <label class="form-label small">Status</label>
                                        <select name="status" class="form-select form-select-sm mb-2">
                                            <?php foreach (['pending','requires_action','paid','failed','cancelled','partially_refunded','refunded'] as $st): ?>
                                                <option value="<?=pay_h($st)?>" <?=$p['status']===$st?'selected':''?>><?=pay_h($st)?></option>
                                            <?php endforeach; ?>
                                        </select>

                                        <label class="form-label small">Provider</label>
                                        <input name="provider" class="form-control form-control-sm mb-2" value="<?=pay_h($p['provider'])?>">

                                        <label class="form-label small">Reference</label>
                                        <input name="provider_reference" class="form-control form-control-sm mb-2" value="<?=pay_h($p['provider_reference'])?>">

                                        <label class="form-label small">Paid date/time</label>
                                        <input type="datetime-local" name="paid_at" class="form-control form-control-sm mb-2"
                                               value="<?=pay_h(pay_datetime_input($p['paid_at']))?>">

                                        <button class="btn btn-sm btn-primary">Save Changes</button>
                                    </form>
                                </details>

                                <?php if (in_array($p['status'], ['pending','failed','cancelled'], true)): ?>
                                    <form method="post" class="mt-2" onsubmit="return confirm('Delete this eligible payment record?');">
                                        <input type="hidden" name="csrf_token" value="<?=pay_h($csrf)?>">
                                        <input type="hidden" name="action" value="delete_booking_payment">
                                        <input type="hidden" name="id" value="<?=(int)$p['id']?>">
                                        <button class="btn btn-sm btn-outline-danger">Delete</button>
                                    </form>
                                <?php else: ?>
                                    <small class="text-secondary d-block mt-2">Protected financial record</small>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$bookingPayments): ?>
                        <tr><td colspan="8" class="text-center text-secondary py-4">No booking payment records found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ACCOMMODATION SUBSCRIPTIONS -->
    <div class="tab-pane fade" id="subscription-billing">

        <div class="sa-card p-3 mb-4">
            <div class="sa-section-title mb-3">Record an accommodation subscription payment</div>

            <form method="post" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?=pay_h($csrf)?>">
                <input type="hidden" name="action" value="record_subscription_payment">

                <div class="col-12 col-xl-5">
                    <label class="form-label">Accommodation / Plan</label>
                    <select name="subscription_id" class="form-select" required>
                        <option value="">Choose subscription</option>
                        <?php foreach ($subscriptions as $s): ?>
                            <option value="<?=(int)$s['id']?>">
                                <?=pay_h($s['accommodation_name'])?> —
                                <?=pay_h($s['plan_name'])?> —
                                <?=pay_h($s['billing_cycle'])?> —
                                <?=pay_h($s['status'])?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-6 col-xl-2">
                    <label class="form-label">Amount (R)</label>
                    <input type="number" name="amount" min="0" step="0.01" class="form-control" required>
                </div>

                <div class="col-6 col-xl-2">
                    <label class="form-label">Payment method</label>
                    <select name="payment_method" class="form-select">
                        <option value="bank_transfer">Bank transfer</option>
                        <option value="cash">Cash</option>
                        <option value="card">Card</option>
                        <option value="online">Online</option>
                        <option value="other">Other</option>
                    </select>
                </div>

                <div class="col-6 col-xl-3">
                    <label class="form-label">Status</label>
                    <select name="status" class="form-select">
                        <option value="paid">Paid</option>
                        <option value="pending">Pending</option>
                        <option value="failed">Failed</option>
                        <option value="cancelled">Cancelled</option>
                    </select>
                </div>

                <div class="col-12 col-md-4">
                    <label class="form-label">Payment date/time</label>
                    <input type="datetime-local" name="payment_date" class="form-control">
                    <small class="text-secondary">Defaults to now for paid records.</small>
                </div>

                <div class="col-12 col-md-4">
                    <label class="form-label">Reference</label>
                    <input name="payment_reference" class="form-control" placeholder="Bank or transaction reference">
                </div>

                <div class="col-12 col-md-4">
                    <label class="form-label">Notes</label>
                    <input name="notes" class="form-control" placeholder="Optional internal note">
                </div>

                <div class="col-12">
                    <button class="btn btn-primary">Record Subscription Payment</button>
                </div>
            </form>
        </div>

        <div class="sa-card p-3 mb-4">
            <div class="sa-section-title mb-3">Accommodation subscription status and overdue days</div>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                    <tr>
                        <th>Accommodation / Owner</th>
                        <th>Plan</th>
                        <th>Billing</th>
                        <th>Subscription</th>
                        <th>Period ends</th>
                        <th>Overdue</th>
                        <th>Paid total</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($subscriptions as $s):
                        $daysOverdue = 0;
                        if (!empty($s['ends_at'])) {
                            $end = new DateTimeImmutable($s['ends_at']);
                            $now = new DateTimeImmutable();
                            if ($end < $now && !in_array($s['status'], ['cancelled'], true)) {
                                $daysOverdue = (int)$end->diff($now)->days;
                            }
                        }
                    ?>
                        <tr>
                            <td>
                                <strong><?=pay_h($s['accommodation_name'])?></strong><br>
                                <small><?=pay_h($s['owner_name'])?> · <?=pay_h($s['owner_email'])?></small><br>
                                <small><?=pay_h($s['city'])?></small>
                            </td>
                            <td><?=pay_h($s['plan_name'])?></td>
                            <td><?=pay_h($s['billing_cycle'])?></td>
                            <td><span class="badge text-bg-<?=in_array($s['status'], ['active','trial'], true) ? 'success' : (in_array($s['status'], ['suspended','expired'], true) ? 'danger' : 'secondary')?>"><?=pay_h($s['status'])?></span></td>
                            <td><?=pay_h($s['ends_at'] ?: 'Not set')?></td>
                            <td>
                                <?php if ($daysOverdue > 0): ?>
                                    <span class="badge text-bg-danger"><?=$daysOverdue?> days</span>
                                <?php else: ?>
                                    <span class="text-secondary">Not overdue</span>
                                <?php endif; ?>
                            </td>
                            <td><?=pay_money($s['total_paid'])?></td>
                            <td style="min-width:150px">
                                <?php if ($s['status'] === 'suspended'): ?>
                                    <form method="post" onsubmit="return confirm('Reactivate this subscription?');">
                                        <input type="hidden" name="csrf_token" value="<?=pay_h($csrf)?>">
                                        <input type="hidden" name="action" value="toggle_subscription">
                                        <input type="hidden" name="subscription_id" value="<?=(int)$s['id']?>">
                                        <input type="hidden" name="operation" value="activate">
                                        <button class="btn btn-sm btn-success">Reactivate</button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" onsubmit="return confirm('Suspend this accommodation subscription?');">
                                        <input type="hidden" name="csrf_token" value="<?=pay_h($csrf)?>">
                                        <input type="hidden" name="action" value="toggle_subscription">
                                        <input type="hidden" name="subscription_id" value="<?=(int)$s['id']?>">
                                        <input type="hidden" name="operation" value="suspend">
                                        <button class="btn btn-sm btn-outline-danger">Suspend</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$subscriptions): ?>
                        <tr><td colspan="8" class="text-center text-secondary py-4">No subscriptions found. Create one from the Subscriptions page first.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="small text-secondary mt-2">
                Overdue days are calculated from the subscription end date. Suspension changes the subscription status;
                blocking login or removing a property from public search must also be enforced by the accommodation and public-page code.
            </div>
        </div>

        <div class="sa-card p-3">
            <div class="sa-section-title mb-3">Subscription payment history</div>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                    <tr>
                        <th>ID</th>
                        <th>Accommodation</th>
                        <th>Plan</th>
                        <th>Amount</th>
                        <th>Method / Reference</th>
                        <th>Status</th>
                        <th>Payment date</th>
                        <th>Manage</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($subscriptionPayments as $sp): ?>
                        <tr>
                            <td>#<?=(int)$sp['id']?></td>
                            <td><?=pay_h($sp['accommodation_name'])?></td>
                            <td><?=pay_h($sp['plan_name'])?></td>
                            <td><?=pay_money($sp['amount'])?></td>
                            <td>
                                <?=pay_h($sp['payment_method'])?><br>
                                <small><?=pay_h($sp['payment_reference'] ?: 'No reference')?></small>
                            </td>
                            <td><span class="badge text-bg-secondary"><?=pay_h($sp['status'])?></span></td>
                            <td><?=pay_h($sp['payment_date'] ?: '—')?></td>
                            <td style="min-width:270px">
                                <details>
                                    <summary class="btn btn-sm btn-outline-primary">Edit</summary>
                                    <form method="post" class="border rounded p-2 mt-2">
                                        <input type="hidden" name="csrf_token" value="<?=pay_h($csrf)?>">
                                        <input type="hidden" name="action" value="edit_subscription_payment">
                                        <input type="hidden" name="id" value="<?=(int)$sp['id']?>">

                                        <label class="form-label small">Amount</label>
                                        <input type="number" name="amount" min="0" step="0.01"
                                               class="form-control form-control-sm mb-2"
                                               value="<?=pay_h($sp['amount'])?>" required>

                                        <label class="form-label small">Method</label>
                                        <input name="payment_method" maxlength="50"
                                               class="form-control form-control-sm mb-2"
                                               value="<?=pay_h($sp['payment_method'])?>" required>

                                        <label class="form-label small">Reference</label>
                                        <input name="payment_reference"
                                               class="form-control form-control-sm mb-2"
                                               value="<?=pay_h($sp['payment_reference'])?>">

                                        <label class="form-label small">Status</label>
                                        <select name="status" class="form-select form-select-sm mb-2">
                                            <?php foreach (['pending','paid','failed','cancelled','refunded'] as $st): ?>
                                                <option value="<?=pay_h($st)?>" <?=$sp['status']===$st?'selected':''?>><?=pay_h($st)?></option>
                                            <?php endforeach; ?>
                                        </select>

                                        <label class="form-label small">Payment date/time</label>
                                        <input type="datetime-local" name="payment_date"
                                               class="form-control form-control-sm mb-2"
                                               value="<?=pay_h(pay_datetime_input($sp['payment_date']))?>">

                                        <label class="form-label small">Notes</label>
                                        <textarea name="notes" class="form-control form-control-sm mb-2" rows="2"><?=pay_h($sp['notes'])?></textarea>

                                        <button class="btn btn-sm btn-primary">Save Changes</button>
                                    </form>
                                </details>

                                <?php if ($sp['status'] !== 'paid'): ?>
                                    <form method="post" class="mt-2" onsubmit="return confirm('Delete this unpaid subscription payment record?');">
                                        <input type="hidden" name="csrf_token" value="<?=pay_h($csrf)?>">
                                        <input type="hidden" name="action" value="delete_subscription_payment">
                                        <input type="hidden" name="id" value="<?=(int)$sp['id']?>">
                                        <button class="btn btn-sm btn-outline-danger">Delete</button>
                                    </form>
                                <?php else: ?>
                                    <small class="text-secondary d-block mt-2">Paid history protected</small>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$subscriptionPayments): ?>
                        <tr><td colspan="8" class="text-center text-secondary py-4">No subscription payments recorded yet.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php sa_render_footer(); ?>
