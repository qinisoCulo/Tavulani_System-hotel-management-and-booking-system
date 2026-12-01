
<?php
require_once __DIR__ . '/_admin.php';

$csrfToken = (string)($_SESSION['super_admin_csrf'] ?? '');
$message = '';
$messageType = 'success';
$editPlan = null;

function sub_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function sub_csrf_check(): void
{
    $posted = (string)($_POST['csrf_token'] ?? '');
    $session = (string)($_SESSION['super_admin_csrf'] ?? '');

    if (
        $posted === ''
        || $session === ''
        || !hash_equals($session, $posted)
    ) {
        throw new RuntimeException(
            'Your security token expired. Refresh the page and try again.'
        );
    }
}

function sub_date(?string $date): string
{
    if (!$date) {
        return '—';
    }

    try {
        return (new DateTime($date))->format('d M Y');
    } catch (Throwable $e) {
        return '—';
    }
}

function sub_money($amount): string
{
    return 'R' . number_format((float)$amount, 2);
}

function sub_badge(string $status): string
{
    $classes = [
        'active' => 'success',
        'trial' => 'info',
        'pending' => 'warning',
        'expired' => 'secondary',
        'cancelled' => 'secondary',
        'suspended' => 'danger',
        'inactive' => 'secondary',
        'archived' => 'dark'
    ];

    $class = $classes[$status] ?? 'secondary';

    return '<span class="badge bg-' . $class . '">' .
        sub_h(ucfirst(str_replace('_', ' ', $status))) .
        '</span>';
}

/*
|--------------------------------------------------------------------------
| Handle subscription and plan actions
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        sub_csrf_check();

        $action = (string)($_POST['action'] ?? '');

        /*
         * CREATE OR EDIT PLAN
         */
        if ($action === 'save_plan') {
            $planId = (int)($_POST['plan_id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $monthlyPrice = $_POST['monthly_price'] ?? '';
            $yearlyPrice = $_POST['yearly_price'] ?? '';
            $trialDays = filter_var(
                $_POST['trial_days'] ?? 0,
                FILTER_VALIDATE_INT
            );
            $maxProperties = filter_var(
                $_POST['max_properties'] ?? 1,
                FILTER_VALIDATE_INT
            );
            $maxStaff = filter_var(
                $_POST['max_staff'] ?? 2,
                FILTER_VALIDATE_INT
            );
            $maxRooms = filter_var(
                $_POST['max_rooms'] ?? 10,
                FILTER_VALIDATE_INT
            );
            $features = trim((string)($_POST['features'] ?? ''));
            $status = (string)($_POST['status'] ?? 'active');

            if ($name === '' || strlen($name) > 100) {
                throw new RuntimeException(
                    'Enter a plan name of up to 100 characters.'
                );
            }

            if (
                !is_numeric($monthlyPrice)
                || !is_numeric($yearlyPrice)
                || (float)$monthlyPrice < 0
                || (float)$yearlyPrice < 0
                || (float)$monthlyPrice > 99999999
                || (float)$yearlyPrice > 99999999
            ) {
                throw new RuntimeException(
                    'Enter valid non-negative monthly and yearly prices.'
                );
            }

            if (
                $trialDays === false
                || $maxProperties === false
                || $maxStaff === false
                || $maxRooms === false
                || $trialDays < 0
                || $maxProperties < 0
                || $maxStaff < 0
                || $maxRooms < 0
                || $trialDays > 3650
            ) {
                throw new RuntimeException(
                    'Trial days and plan limits must be valid non-negative numbers.'
                );
            }

            if (!in_array($status, ['active', 'inactive', 'archived'], true)) {
                throw new RuntimeException('Invalid plan status.');
            }

            if (strlen($description) > 60000 || strlen($features) > 60000) {
                throw new RuntimeException(
                    'The description or feature list is too long.'
                );
            }

            if ($planId > 0) {
                $stmt = $pdo->prepare(
                    "UPDATE subscription_plans
                     SET name = :name,
                         description = :description,
                         monthly_price = :monthly_price,
                         yearly_price = :yearly_price,
                         trial_days = :trial_days,
                         max_properties = :max_properties,
                         max_staff = :max_staff,
                         max_rooms = :max_rooms,
                         features = :features,
                         status = :status
                     WHERE id = :id"
                );

                $stmt->execute([
                    'name' => $name,
                    'description' => $description !== '' ? $description : null,
                    'monthly_price' => number_format((float)$monthlyPrice, 2, '.', ''),
                    'yearly_price' => number_format((float)$yearlyPrice, 2, '.', ''),
                    'trial_days' => $trialDays,
                    'max_properties' => $maxProperties,
                    'max_staff' => $maxStaff,
                    'max_rooms' => $maxRooms,
                    'features' => $features !== '' ? $features : null,
                    'status' => $status,
                    'id' => $planId
                ]);

                $message = 'Subscription plan updated successfully.';
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO subscription_plans
                        (
                            name, description, monthly_price, yearly_price,
                            trial_days, max_properties, max_staff, max_rooms,
                            features, status
                        )
                     VALUES
                        (
                            :name, :description, :monthly_price, :yearly_price,
                            :trial_days, :max_properties, :max_staff, :max_rooms,
                            :features, :status
                        )"
                );

                $stmt->execute([
                    'name' => $name,
                    'description' => $description !== '' ? $description : null,
                    'monthly_price' => number_format((float)$monthlyPrice, 2, '.', ''),
                    'yearly_price' => number_format((float)$yearlyPrice, 2, '.', ''),
                    'trial_days' => $trialDays,
                    'max_properties' => $maxProperties,
                    'max_staff' => $maxStaff,
                    'max_rooms' => $maxRooms,
                    'features' => $features !== '' ? $features : null,
                    'status' => $status
                ]);

                $message = 'New subscription plan created successfully.';
            }
        }

        /*
         * CHANGE PLAN STATUS
         */
        elseif ($action === 'change_plan_status') {
            $planId = (int)($_POST['plan_id'] ?? 0);
            $status = (string)($_POST['status'] ?? '');

            if (
                $planId < 1
                || !in_array($status, ['active', 'inactive', 'archived'], true)
            ) {
                throw new RuntimeException('Invalid plan status request.');
            }

            $stmt = $pdo->prepare(
                "UPDATE subscription_plans SET status = :status WHERE id = :id"
            );
            $stmt->execute([
                'status' => $status,
                'id' => $planId
            ]);

            $message = 'Plan status updated successfully.';
        }

        /*
         * ASSIGN A PLAN TO AN ACCOMMODATION
         */
        elseif ($action === 'assign_subscription') {
            $accommodationId = (int)($_POST['accommodation_id'] ?? 0);
            $planId = (int)($_POST['plan_id'] ?? 0);
            $billingCycle = (string)($_POST['billing_cycle'] ?? 'monthly');

            if ($accommodationId < 1 || $planId < 1) {
                throw new RuntimeException(
                    'Select both an accommodation and a subscription plan.'
                );
            }

            if (!in_array($billingCycle, ['monthly', 'yearly'], true)) {
                throw new RuntimeException('Invalid billing cycle.');
            }

            $stmt = $pdo->prepare(
                "SELECT id, trial_days
                 FROM subscription_plans
                 WHERE id = :id AND status = 'active'
                 LIMIT 1"
            );
            $stmt->execute(['id' => $planId]);
            $plan = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$plan) {
                throw new RuntimeException(
                    'The selected plan does not exist or is not active.'
                );
            }

            $stmt = $pdo->prepare(
                "SELECT id FROM accommodations WHERE id = :id LIMIT 1"
            );
            $stmt->execute(['id' => $accommodationId]);

            if (!$stmt->fetchColumn()) {
                throw new RuntimeException(
                    'The selected accommodation could not be found.'
                );
            }

            $pdo->beginTransaction();

            /*
             * Preserve existing subscription records as history.
             * End the current subscription before creating its replacement.
             */
            $stmt = $pdo->prepare(
                "UPDATE subscriptions
                 SET status = 'cancelled',
                     cancelled_at = COALESCE(cancelled_at, NOW())
                 WHERE accommodation_id = :accommodation_id
                   AND status IN ('pending', 'trial', 'active')"
            );
            $stmt->execute([
                'accommodation_id' => $accommodationId
            ]);

            $startsAt = new DateTime();
            $trialDays = (int)$plan['trial_days'];

            $trialEndsAt = null;

            if ($trialDays > 0) {
                $trialEnd = clone $startsAt;
                $trialEnd->modify('+' . $trialDays . ' days');
                $trialEndsAt = $trialEnd->format('Y-m-d H:i:s');
            }

            $endsAt = clone $startsAt;

            if ($trialDays > 0) {
                $endsAt->modify('+' . $trialDays . ' days');
            }

            if ($billingCycle === 'yearly') {
                $endsAt->modify('+1 year');
            } else {
                $endsAt->modify('+1 month');
            }

            $newStatus = $trialDays > 0 ? 'trial' : 'active';

            $stmt = $pdo->prepare(
                "INSERT INTO subscriptions
                    (
                        accommodation_id, plan_id, billing_cycle, status,
                        starts_at, ends_at, trial_ends_at, created_by
                    )
                 VALUES
                    (
                        :accommodation_id, :plan_id, :billing_cycle, :status,
                        :starts_at, :ends_at, :trial_ends_at, :created_by
                    )"
            );

            $stmt->execute([
                'accommodation_id' => $accommodationId,
                'plan_id' => $planId,
                'billing_cycle' => $billingCycle,
                'status' => $newStatus,
                'starts_at' => $startsAt->format('Y-m-d H:i:s'),
                'ends_at' => $endsAt->format('Y-m-d H:i:s'),
                'trial_ends_at' => $trialEndsAt,
                'created_by' => isset($_SESSION['user_id'])
                    ? (int)$_SESSION['user_id']
                    : null
            ]);

            $pdo->commit();

            $message = 'Subscription assigned successfully. Status: ' .
                ucfirst($newStatus) . '.';
        }

        /*
         * EDIT SUBSCRIPTION STATUS AND END DATE
         */
        elseif ($action === 'update_subscription') {
            $subscriptionId = (int)($_POST['subscription_id'] ?? 0);
            $status = (string)($_POST['status'] ?? '');
            $endDate = trim((string)($_POST['ends_at'] ?? ''));

            $allowedStatuses = [
                'pending',
                'trial',
                'active',
                'expired',
                'cancelled',
                'suspended'
            ];

            if (
                $subscriptionId < 1
                || !in_array($status, $allowedStatuses, true)
            ) {
                throw new RuntimeException(
                    'Select a valid subscription and status.'
                );
            }

            $formattedEndDate = null;

            if ($endDate !== '') {
                $date = DateTime::createFromFormat('!Y-m-d', $endDate);
                $dateErrors = DateTime::getLastErrors();

                if (
                    !$date
                    || (
                        $dateErrors !== false
                        && (
                            $dateErrors['warning_count'] > 0
                            || $dateErrors['error_count'] > 0
                        )
                    )
                    || $date->format('Y-m-d') !== $endDate
                ) {
                    throw new RuntimeException(
                        'Enter a valid subscription end date.'
                    );
                }

                $formattedEndDate = $date->format('Y-m-d') . ' 23:59:59';
            }

            $stmt = $pdo->prepare(
                "UPDATE subscriptions
                 SET status = :status,
                     ends_at = :ends_at,
                     cancelled_at = CASE
                         WHEN :cancel_status = 'cancelled'
                         THEN COALESCE(cancelled_at, NOW())
                         ELSE NULL
                     END
                 WHERE id = :id"
            );

            $stmt->execute([
                'status' => $status,
                'ends_at' => $formattedEndDate,
                'cancel_status' => $status,
                'id' => $subscriptionId
            ]);

            $message = 'Subscription updated successfully.';
        }

        else {
            throw new RuntimeException('Unknown subscription action.');
        }

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($e instanceof RuntimeException) {
            $message = $e->getMessage();
        } elseif ($e instanceof PDOException && (string)$e->getCode() === '23000') {
            $message = 'This plan name already exists, or a database relationship prevented the operation.';
        } else {
            $message = 'The operation failed. Check the database configuration and try again.';
        }

        $messageType = 'danger';
    }
}

/*
|--------------------------------------------------------------------------
| Load plan for editing
|--------------------------------------------------------------------------
*/
$editId = (int)($_GET['edit_plan'] ?? 0);

if ($editId > 0) {
    $stmt = $pdo->prepare(
        "SELECT * FROM subscription_plans WHERE id = :id LIMIT 1"
    );
    $stmt->execute(['id' => $editId]);
    $editPlan = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/*
|--------------------------------------------------------------------------
| Load dashboard data
|--------------------------------------------------------------------------
*/
$plans = $pdo->query(
    "SELECT p.*,
        (SELECT COUNT(*)
         FROM subscriptions s
         WHERE s.plan_id = p.id
           AND s.status IN ('active', 'trial')) AS current_subscribers
     FROM subscription_plans p
     ORDER BY p.id DESC"
)->fetchAll(PDO::FETCH_ASSOC);

$accommodations = $pdo->query(
    "SELECT id, name, city
     FROM accommodations
     ORDER BY name ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$subscriptions = $pdo->query(
    "SELECT
        s.id,
        s.accommodation_id,
        s.plan_id,
        s.billing_cycle,
        s.status,
        s.starts_at,
        s.ends_at,
        s.trial_ends_at,
        s.created_at,
        a.name AS accommodation_name,
        a.city AS accommodation_city,
        p.name AS plan_name,
        p.monthly_price,
        p.yearly_price,
        u.full_name AS owner_name
     FROM subscriptions s
     INNER JOIN accommodations a
        ON a.id = s.accommodation_id
     INNER JOIN subscription_plans p
        ON p.id = s.plan_id
     LEFT JOIN users u
        ON u.id = a.owner_user_id
     ORDER BY s.id DESC
     LIMIT 300"
)->fetchAll(PDO::FETCH_ASSOC);

$activePlans = array_values(array_filter(
    $plans,
    static fn($plan) => $plan['status'] === 'active'
));

$activeCount = 0;
$trialCount = 0;
$expiredCount = 0;

foreach ($subscriptions as $subscription) {
    if ($subscription['status'] === 'active') {
        $activeCount++;
    } elseif ($subscription['status'] === 'trial') {
        $trialCount++;
    } elseif ($subscription['status'] === 'expired') {
        $expiredCount++;
    }
}

sa_render_header('Subscriptions', 'subscription');
?>

<div class="mb-4">
    <div class="sa-title">Subscription management</div>
    <div class="sa-subtitle">
        Create pricing plans, manage subscription limits and assign plans to accommodations.
    </div>
</div>

<?php if ($message !== ''): ?>
    <div class="alert alert-<?= sub_h($messageType) ?> alert-dismissible fade show">
        <?= sub_h($message) ?>
        <button type="button" class="btn-close"
                data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- OVERVIEW -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="sa-card p-3 h-100">
            <div class="text-secondary small">Available plans</div>
            <div class="fs-3 fw-bold"><?= count($activePlans) ?></div>
            <div class="small text-secondary">Active pricing plans</div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="sa-card p-3 h-100">
            <div class="text-secondary small">Active subscriptions</div>
            <div class="fs-3 fw-bold"><?= $activeCount ?></div>
            <div class="small text-secondary">Currently marked active</div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="sa-card p-3 h-100">
            <div class="text-secondary small">Trial subscriptions</div>
            <div class="fs-3 fw-bold"><?= $trialCount ?></div>
            <div class="small text-secondary">Currently in trial status</div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="sa-card p-3 h-100">
            <div class="text-secondary small">Expired subscriptions</div>
            <div class="fs-3 fw-bold"><?= $expiredCount ?></div>
            <div class="small text-secondary">Marked expired by admin</div>
        </div>
    </div>
</div>

<!-- CREATE / EDIT PLAN -->
<div class="sa-card p-4 mb-4" id="plan-form">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h5 class="mb-1">
                <?= $editPlan ? 'Edit subscription plan' : 'Create subscription plan' ?>
            </h5>
            <div class="text-secondary small">
                Configure plan pricing, trial periods, limits and features.
            </div>
        </div>

        <?php if ($editPlan): ?>
            <a class="btn btn-light border btn-sm" href="subscriptions.php">
                Cancel editing
            </a>
        <?php endif; ?>
    </div>

    <form method="post" action="subscriptions.php#plan-form">
        <input type="hidden" name="csrf_token" value="<?= sub_h($csrfToken) ?>">
        <input type="hidden" name="action" value="save_plan">
        <input type="hidden" name="plan_id"
               value="<?= (int)($editPlan['id'] ?? 0) ?>">

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label">Plan name *</label>
                <input class="form-control" name="name" maxlength="100" required
                       placeholder="e.g. Business"
                       value="<?= sub_h($editPlan['name'] ?? '') ?>">
            </div>

            <div class="col-md-6">
                <label class="form-label">Plan status *</label>
                <select class="form-select" name="status" required>
                    <?php foreach (['active', 'inactive', 'archived'] as $option): ?>
                        <option value="<?= sub_h($option) ?>"
                            <?= ($editPlan['status'] ?? 'active') === $option
                                ? 'selected' : '' ?>>
                            <?= sub_h(ucfirst($option)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-12">
                <label class="form-label">Description</label>
                <textarea class="form-control" name="description" rows="2"
                          placeholder="Explain who this plan is suitable for."><?= sub_h($editPlan['description'] ?? '') ?></textarea>
            </div>

            <div class="col-md-6">
                <label class="form-label">Monthly price (R) *</label>
                <input type="number" class="form-control" name="monthly_price"
                       min="0" max="99999999" step="0.01" required
                       value="<?= sub_h($editPlan['monthly_price'] ?? '299.00') ?>">
            </div>

            <div class="col-md-6">
                <label class="form-label">Yearly price (R) *</label>
                <input type="number" class="form-control" name="yearly_price"
                       min="0" max="99999999" step="0.01" required
                       value="<?= sub_h($editPlan['yearly_price'] ?? '2990.00') ?>">
            </div>

            <div class="col-md-3 col-sm-6">
                <label class="form-label">Trial days</label>
                <input type="number" class="form-control" name="trial_days"
                       min="0" max="3650" required
                       value="<?= sub_h($editPlan['trial_days'] ?? '0') ?>">
            </div>

            <div class="col-md-3 col-sm-6">
                <label class="form-label">Maximum properties</label>
                <input type="number" class="form-control" name="max_properties"
                       min="0" required
                       value="<?= sub_h($editPlan['max_properties'] ?? '1') ?>">
                <div class="form-text">Use 0 for unlimited, if your system supports it.</div>
            </div>

            <div class="col-md-3 col-sm-6">
                <label class="form-label">Maximum staff</label>
                <input type="number" class="form-control" name="max_staff"
                       min="0" required
                       value="<?= sub_h($editPlan['max_staff'] ?? '2') ?>">
            </div>

            <div class="col-md-3 col-sm-6">
                <label class="form-label">Maximum rooms</label>
                <input type="number" class="form-control" name="max_rooms"
                       min="0" required
                       value="<?= sub_h($editPlan['max_rooms'] ?? '10') ?>">
            </div>

            <div class="col-12">
                <label class="form-label">Included features</label>
                <textarea class="form-control" name="features" rows="4"
                          placeholder="One feature per line, e.g.&#10;Booking management&#10;Reports&#10;Staff management"><?= sub_h($editPlan['features'] ?? '') ?></textarea>
                <div class="form-text">
                    These features are stored with the plan. Actual access restrictions
                    must also be enforced by the relevant application pages.
                </div>
            </div>
        </div>

        <div class="mt-4 d-flex gap-2 flex-wrap">
            <button class="btn btn-primary" type="submit">
                <?= $editPlan ? 'Save plan changes' : 'Create plan' ?>
            </button>

            <?php if ($editPlan): ?>
                <a href="subscriptions.php" class="btn btn-light border">
                    Cancel
                </a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- PLAN LIST -->
<div class="sa-card p-3 mb-4">
    <div class="mb-3">
        <h5 class="mb-1">Pricing plans</h5>
        <div class="text-secondary small">
            Edit a plan or deactivate it to prevent new assignments.
        </div>
    </div>

    <?php if (!$plans): ?>
        <div class="text-center text-secondary py-4">
            No subscription plans yet. Create your first plan above.
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Plan</th>
                        <th>Monthly</th>
                        <th>Yearly</th>
                        <th>Limits</th>
                        <th>Trial</th>
                        <th>Subscribers</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($plans as $plan): ?>
                        <tr>
                            <td>
                                <strong><?= sub_h($plan['name']) ?></strong>
                                <?php if (!empty($plan['description'])): ?>
                                    <div class="small text-secondary">
                                        <?= sub_h(mb_strimwidth(
                                            (string)$plan['description'],
                                            0, 75, '...'
                                        )) ?>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <td><?= sub_h(sub_money($plan['monthly_price'])) ?></td>
                            <td><?= sub_h(sub_money($plan['yearly_price'])) ?></td>

                            <td class="small">
                                Properties: <?= (int)$plan['max_properties'] ?><br>
                                Staff: <?= (int)$plan['max_staff'] ?><br>
                                Rooms: <?= (int)$plan['max_rooms'] ?>
                            </td>

                            <td><?= (int)$plan['trial_days'] ?> days</td>
                            <td><?= (int)$plan['current_subscribers'] ?></td>
                            <td><?= sub_badge((string)$plan['status']) ?></td>

                            <td>
                                <div class="d-flex flex-wrap gap-2">
                                    <a class="btn btn-sm btn-outline-primary"
                                       href="subscriptions.php?edit_plan=<?= (int)$plan['id'] ?>#plan-form">
                                        Edit
                                    </a>

                                    <?php if ($plan['status'] !== 'archived'): ?>
                                        <form method="post">
                                            <input type="hidden" name="csrf_token"
                                                   value="<?= sub_h($csrfToken) ?>">
                                            <input type="hidden" name="action"
                                                   value="change_plan_status">
                                            <input type="hidden" name="plan_id"
                                                   value="<?= (int)$plan['id'] ?>">
                                            <input type="hidden" name="status"
                                                   value="<?= $plan['status'] === 'active'
                                                       ? 'inactive' : 'active' ?>">

                                            <button class="btn btn-sm btn-outline-secondary"
                                                onclick="return confirm('Change this plan status?')">
                                                <?= $plan['status'] === 'active'
                                                    ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<!-- ASSIGN SUBSCRIPTION -->
<div class="sa-card p-4 mb-4">
    <h5 class="mb-1">Assign subscription to accommodation</h5>
    <p class="text-secondary small mb-3">
        Assign an active plan to a property. Its previous active, trial or pending
        subscription will be marked cancelled and retained in the history.
    </p>

    <?php if (!$accommodations): ?>
        <div class="alert alert-warning mb-0">
            No accommodations have been registered yet. Register an accommodation first.
        </div>
    <?php elseif (!$activePlans): ?>
        <div class="alert alert-warning mb-0">
            No active plans are available. Create and activate a plan first.
        </div>
    <?php else: ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= sub_h($csrfToken) ?>">
            <input type="hidden" name="action" value="assign_subscription">

            <div class="row g-3">
                <div class="col-md-5">
                    <label class="form-label">Accommodation *</label>
                    <select class="form-select" name="accommodation_id" required>
                        <option value="">Select accommodation</option>
                        <?php foreach ($accommodations as $accommodation): ?>
                            <option value="<?= (int)$accommodation['id'] ?>">
                                <?= sub_h($accommodation['name']) ?>
                                — <?= sub_h($accommodation['city']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label class="form-label">Subscription plan *</label>
                    <select class="form-select" name="plan_id" required>
                        <option value="">Select plan</option>
                        <?php foreach ($activePlans as $plan): ?>
                            <option value="<?= (int)$plan['id'] ?>">
                                <?= sub_h($plan['name']) ?> —
                                <?= sub_h(sub_money($plan['monthly_price'])) ?>/month
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label">Billing cycle *</label>
                    <select class="form-select" name="billing_cycle" required>
                        <option value="monthly">Monthly</option>
                        <option value="yearly">Yearly</option>
                    </select>
                </div>
            </div>

            <button class="btn btn-primary mt-3"
                    onclick="return confirm('Assign this plan? Any current active, trial or pending subscription for this accommodation will be cancelled.')">
                Assign subscription
            </button>
        </form>
    <?php endif; ?>
</div>

<!-- SUBSCRIPTION LIST -->
<div class="sa-card p-3">
    <div class="mb-3">
        <h5 class="mb-1">Accommodation subscriptions</h5>
        <div class="text-secondary small">
            Update subscription status and expiry dates. The latest 300 records are shown.
        </div>
    </div>

    <?php if (!$subscriptions): ?>
        <div class="text-center text-secondary py-4">
            No subscriptions have been assigned yet.
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Accommodation</th>
                        <th>Owner</th>
                        <th>Plan</th>
                        <th>Billing</th>
                        <th>Status</th>
                        <th>Start date</th>
                        <th>Trial ends</th>
                        <th>End date</th>
                        <th>Manage</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($subscriptions as $subscription): ?>
                        <tr>
                            <td>
                                <strong><?= sub_h($subscription['accommodation_name']) ?></strong>
                                <div class="small text-secondary">
                                    <?= sub_h($subscription['accommodation_city']) ?>
                                </div>
                            </td>

                            <td><?= sub_h($subscription['owner_name'] ?: '—') ?></td>
                            <td><?= sub_h($subscription['plan_name']) ?></td>

                            <td>
                                <?= sub_h(ucfirst($subscription['billing_cycle'])) ?>
                                <div class="small text-secondary">
                                    <?= sub_h(sub_money(
                                        $subscription['billing_cycle'] === 'yearly'
                                            ? $subscription['yearly_price']
                                            : $subscription['monthly_price']
                                    )) ?>
                                </div>
                            </td>

                            <td><?= sub_badge((string)$subscription['status']) ?></td>
                            <td><?= sub_h(sub_date($subscription['starts_at'])) ?></td>
                            <td><?= sub_h(sub_date($subscription['trial_ends_at'])) ?></td>
                            <td><?= sub_h(sub_date($subscription['ends_at'])) ?></td>

                            <td style="min-width:235px">
                                <form method="post" class="d-grid gap-2">
                                    <input type="hidden" name="csrf_token"
                                           value="<?= sub_h($csrfToken) ?>">
                                    <input type="hidden" name="action"
                                           value="update_subscription">
                                    <input type="hidden" name="subscription_id"
                                           value="<?= (int)$subscription['id'] ?>">

                                    <select class="form-select form-select-sm"
                                            name="status" required>
                                        <?php foreach (
                                            [
                                                'pending',
                                                'trial',
                                                'active',
                                                'expired',
                                                'cancelled',
                                                'suspended'
                                            ] as $status
                                        ): ?>
                                            <option value="<?= sub_h($status) ?>"
                                                <?= $subscription['status'] === $status
                                                    ? 'selected' : '' ?>>
                                                <?= sub_h(ucfirst($status)) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>

                                    <input type="date" class="form-control form-control-sm"
                                           name="ends_at"
                                           value="<?= !empty($subscription['ends_at'])
                                               ? sub_h(date(
                                                   'Y-m-d',
                                                   strtotime($subscription['ends_at'])
                                               ))
                                               : '' ?>"
                                           aria-label="Subscription end date">

                                    <button class="btn btn-sm btn-outline-primary"
                                            onclick="return confirm('Save these subscription changes?')">
                                        Save changes
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="small text-secondary mt-3">
    Subscription management currently records plan assignments and statuses.
    It does not charge customers automatically or process renewals. Payment integration
    and automatic expiry enforcement will be added after we inspect the existing
    payments workflow.
</div>

<?php sa_render_footer(); ?>
