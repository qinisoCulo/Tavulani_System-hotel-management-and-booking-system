
<?php
require_once __DIR__ . '/../../app/bootstrap.php';
if (($_SESSION['user_role'] ?? '') === 'customer' && empty($_SESSION['customer_csrf'])) { $_SESSION['customer_csrf'] = bin2hex(random_bytes(32)); }

function hotelEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Read and validate search filters.
$destination = trim((string) ($_GET['destination'] ?? ''));
$checkIn = trim((string) ($_GET['check_in'] ?? ''));
$checkOut = trim((string) ($_GET['check_out'] ?? ''));

$adults = filter_var(
    $_GET['adults'] ?? 2,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 10]]
);

$adults = $adults === false ? 2 : $adults;

$errors = [];
$hotels = [];
$databaseError = false;
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $page === false ? 1 : (int) $page;
$perPage = 24;
$totalHotels = 0;
$totalPages = 1;

$isValidDate = static function (string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

    return $parsed !== false && $parsed->format('Y-m-d') === $date;
};

if ($checkIn !== '' && !$isValidDate($checkIn)) {
    $errors[] = 'Please enter a valid check-in date.';
}

if ($checkOut !== '' && !$isValidDate($checkOut)) {
    $errors[] = 'Please enter a valid check-out date.';
}

if ($checkIn !== '' && $isValidDate($checkIn)) {
    if ($checkIn < date('Y-m-d')) {
        $errors[] = 'Check-in cannot be in the past.';
    }
}

if (
    $checkIn !== '' &&
    $checkOut !== '' &&
    $isValidDate($checkIn) &&
    $isValidDate($checkOut) &&
    $checkOut <= $checkIn
) {
    $errors[] = 'Check-out must be after check-in.';
}

try {
    if (empty($errors)) {
        $sql = "
            SELECT
                a.id,
                a.name,
                a.slug,
                a.accommodation_type,
                a.description,
                a.email,
                a.phone,
                a.address_line,
                a.city,
                a.province,
                a.country,
                a.postal_code,
                a.check_in_time,
                a.check_out_time,
                a.cancellation_policy,
                cover.image_path AS cover_image,
                prices.starting_price
            FROM accommodations a
            LEFT JOIN (
                SELECT accommodation_id, image_path
                FROM accommodation_images
                WHERE is_cover = 1
            ) cover ON cover.accommodation_id = a.id
            LEFT JOIN (
                SELECT accommodation_id, MIN(base_price) AS starting_price
                FROM room_types
                WHERE status = 'active'
                GROUP BY accommodation_id
            ) prices ON prices.accommodation_id = a.id
            WHERE a.approval_status = :approval_status
        ";

        $params = [
            'approval_status' => 'approved'
        ];

        if ($destination !== '') {
            $sql .= "
                AND (
                    a.city LIKE :city
                    OR a.province LIKE :province
                    OR a.country LIKE :country
                    OR a.name LIKE :hotel_name
                )
            ";

            $searchTerm = '%' . $destination . '%';

            $params['city'] = $searchTerm;
            $params['province'] = $searchTerm;
            $params['country'] = $searchTerm;
            $params['hotel_name'] = $searchTerm;
        }

        // Count results separately so the page can be paginated without loading
        // every accommodation into PHP memory.
        $countSql = "SELECT COUNT(*) FROM accommodations a WHERE a.approval_status = :approval_status";
        $countParams = ['approval_status' => 'approved'];
        if ($destination !== '') {
            $countSql .= " AND (a.city LIKE :city OR a.province LIKE :province OR a.country LIKE :country OR a.name LIKE :hotel_name)";
            $searchTerm = '%' . $destination . '%';
            $countParams += ['city' => $searchTerm, 'province' => $searchTerm, 'country' => $searchTerm, 'hotel_name' => $searchTerm];
        }
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($countParams);
        $totalHotels = (int) $countStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($totalHotels / $perPage));
        if ($page > $totalPages) $page = $totalPages;
        $offset = ($page - 1) * $perPage;
        $sql .= " ORDER BY a.name ASC LIMIT " . (int)$perPage . " OFFSET " . (int)$offset;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $hotels = $stmt->fetchAll();
    }
} catch (PDOException $e) {
    error_log('Hotel search database error: ' . $e->getMessage());
    $databaseError = true;
}

$searchQuery = [
    'destination' => $destination,
    'check_in' => $checkIn,
    'check_out' => $checkOut,
    'adults' => $adults
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Find Accommodation | Tavulani</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
        rel="stylesheet"
    >

    <style>
        :root {
            --primary: #2563eb;
            --primary-dark: #1d4ed8;
            --page-bg: #f5f7fb;
            --text-dark: #172033;
            --text-muted: #758096;
            --border: #e8edf5;
        }

        body {
            margin: 0;
            background: var(--page-bg);
            color: var(--text-dark);
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .navbar {
            background: #fff;
            border-bottom: 1px solid var(--border);
            padding: 17px 0;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 10px;
            color: var(--text-dark);
            font-size: 21px;
            font-weight: 800;
            text-decoration: none;
        }

        .brand-icon {
            width: 40px;
            height: 40px;
            display: grid;
            place-items: center;
            color: #fff;
            background: var(--primary);
            border-radius: 12px;
        }

        .nav-link {
            color: #647087;
            font-size: 13px;
            font-weight: 600;
        }

        .btn-primary-custom {
            background: var(--primary);
            border: 0;
            color: #fff;
            padding: 11px 17px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 700;
        }

        .btn-primary-custom:hover {
            background: var(--primary-dark);
            color: #fff;
        }

        .page-banner {
            background:
                linear-gradient(90deg, rgba(12, 29, 61, .94), rgba(12, 29, 61, .64)),
                url('https://images.unsplash.com/photo-1566073771259-6a8506099945?auto=format&fit=crop&w=1600&q=85')
                center 55% / cover;
            color: #fff;
            padding: 52px 0 65px;
        }

        .page-banner h1 {
            font-weight: 800;
            font-size: clamp(28px, 4vw, 42px);
            margin-bottom: 12px;
        }

        .page-banner p {
            color: #e2e8f0;
            font-size: 14px;
            margin: 0;
        }

        .search-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 22px;
            margin-top: -32px;
            position: relative;
            box-shadow: 0 8px 28px rgba(15, 23, 42, .06);
        }

        .form-label {
            font-size: 11px;
            font-weight: 700;
            color: #505b70;
        }

        .form-control,
        .form-select {
            min-height: 44px;
            border-color: #e0e6ef;
            border-radius: 8px;
            font-size: 12px;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #93b4fc;
            box-shadow: 0 0 0 .2rem rgba(37, 99, 235, .1);
        }

        .results-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            margin: 32px 0 18px;
        }

        .results-heading h2 {
            font-size: 21px;
            font-weight: 800;
            margin-bottom: 5px;
        }

        .results-heading p {
            color: var(--text-muted);
            font-size: 12px;
            margin: 0;
        }

        .hotel-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 22px;
        }

        .hotel-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 13px;
            overflow: hidden;
            transition: transform .2s, box-shadow .2s;
            min-width: 0;
        }

        .hotel-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 12px 28px rgba(15, 23, 42, .08);
        }

        .hotel-image {
            height: 190px;
            background:
                linear-gradient(0deg, rgba(15, 23, 42, .18), transparent),
                url('https://images.unsplash.com/photo-1566073771259-6a8506099945?auto=format&fit=crop&w=900&q=80')
                center / cover;
            position: relative;
        }

        .hotel-image .image-label {
            position: absolute;
            left: 14px;
            top: 14px;
            background: rgba(255, 255, 255, .95);
            color: #166534;
            padding: 6px 9px;
            border-radius: 6px;
            font-size: 10px;
            font-weight: 800;
        }

        .hotel-body {
            padding: 19px;
        }

        .hotel-body h3 {
            font-size: 17px;
            font-weight: 800;
            margin-bottom: 8px;
            overflow-wrap: anywhere;
        }

        .hotel-location {
            color: var(--text-muted);
            font-size: 12px;
            margin-bottom: 14px;
        }

        .hotel-description {
            color: #657087;
            font-size: 12px;
            line-height: 1.7;
            min-height: 42px;
            margin-bottom: 17px;
            overflow-wrap: anywhere;
        }

        .hotel-details {
            display: flex;
            gap: 14px;
            flex-wrap: wrap;
            border-top: 1px solid var(--border);
            border-bottom: 1px solid var(--border);
            padding: 13px 0;
            margin-bottom: 17px;
        }

        .hotel-details span {
            color: #647087;
            font-size: 11px;
        }

        .hotel-details i {
            color: var(--primary);
            margin-right: 5px;
        }

        .hotel-actions {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .hotel-actions small {
            display: block;
            color: var(--text-muted);
            font-size: 10px;
            margin-top: 3px;
        }

        .hotel-actions a {
            white-space: nowrap;
        }

        .empty-state {
            text-align: center;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 13px;
            padding: 60px 20px;
            margin-bottom: 40px;
        }

        .empty-state i {
            color: #a8b7d0;
            font-size: 43px;
        }

        .empty-state h3 {
            font-size: 18px;
            font-weight: 800;
            margin-top: 17px;
        }

        .empty-state p {
            color: var(--text-muted);
            font-size: 13px;
        }

        footer {
            margin-top: 50px;
            padding: 25px 0;
            background: #fff;
            border-top: 1px solid var(--border);
            color: var(--text-muted);
            font-size: 12px;
        }

        @media (max-width: 992px) {
            .hotel-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .hotel-grid {
                grid-template-columns: 1fr;
            }

            .page-banner {
                padding: 40px 0 55px;
            }

            .search-card {
                padding: 17px;
            }

            .results-heading {
                align-items: flex-start;
                flex-direction: column;
            }
        }
    </style>
</head>

<body>

<nav class="navbar navbar-expand-lg">
    <div class="container">
        <a href="dashboard.php" class="brand">
            <span class="brand-icon">
                <i class="bi bi-buildings"></i>
            </span>
            Tavulani
        </a>

        <button
            class="navbar-toggler"
            type="button"
            data-bs-toggle="collapse"
            data-bs-target="#mainNavigation"
            aria-label="Toggle navigation"
        >
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="mainNavigation">
            <div class="navbar-nav ms-auto align-items-lg-center gap-lg-3">
                <a href="dashboard.php" class="nav-link">Home</a>

                <a href="hotels.php" class="nav-link text-primary">
                    Find Hotels
                </a>

                <?php if (isset($_SESSION['user_id'])): ?>
                    <?php if (($_SESSION['user_role'] ?? '') === 'customer'): ?>
                        <a href="customer/dashboard.php" class="nav-link">
                            My Dashboard
                        </a>
                    <?php endif; ?>

                    <a href="../customer/logout.php" class="btn btn-primary-custom">
                        Sign Out
                    </a>
                <?php else: ?>
           
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>

<section class="page-banner">
    <div class="container">
        <h1>Find your perfect stay.</h1>
        <p>Explore approved hotels, guesthouses, lodges, B&Bs and more.</p>
    </div>
</section>

<main class="container">
    <?php if (!empty($_SESSION['customer_flash'])): $savedFlash = $_SESSION['customer_flash']; unset($_SESSION['customer_flash']); ?>
        <div class="alert alert-<?= hotelEscape($savedFlash['type'] ?? 'info') ?> mt-3" role="status"><?= hotelEscape($savedFlash['message'] ?? '') ?></div>
    <?php endif; ?>

    <section class="search-card">
        <form action="hotels.php" method="GET">
            <div class="row g-3 align-items-end">

                <div class="col-lg-4 col-md-6">
                    <label for="destination" class="form-label">
                        Destination
                    </label>

                    <input
                        type="text"
                        id="destination"
                        name="destination"
                        class="form-control"
                        placeholder="City, province or property"
                        value="<?= hotelEscape($destination) ?>"
                    >
                </div>

                <div class="col-lg-2 col-md-6">
                    <label for="check_in" class="form-label">
                        Check-in
                    </label>

                    <input
                        type="date"
                        id="check_in"
                        name="check_in"
                        class="form-control"
                        min="<?= date('Y-m-d') ?>"
                        value="<?= hotelEscape($checkIn) ?>"
                    >
                </div>

                <div class="col-lg-2 col-md-6">
                    <label for="check_out" class="form-label">
                        Check-out
                    </label>

                    <input
                        type="date"
                        id="check_out"
                        name="check_out"
                        class="form-control"
                        min="<?= date('Y-m-d', strtotime('+1 day')) ?>"
                        value="<?= hotelEscape($checkOut) ?>"
                    >
                </div>

                <div class="col-lg-2 col-md-6">
                    <label for="adults" class="form-label">
                        Adults
                    </label>

                    <select id="adults" name="adults" class="form-select">
                        <?php for ($i = 1; $i <= 10; $i++): ?>
                            <option
                                value="<?= $i ?>"
                                <?= $adults === $i ? 'selected' : '' ?>
                            >
                                <?= $i ?> <?= $i === 1 ? 'Adult' : 'Adults' ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>

                <div class="col-lg-2 col-md-12">
                    <button type="submit" class="btn btn-primary-custom w-100">
                        <i class="bi bi-search me-1"></i>
                        Search
                    </button>
                </div>

            </div>
        </form>
    </section>

    <section>
        <div class="results-heading">
            <div>
                <h2>
                    <?= $destination !== ''
                        ? 'Stays in ' . hotelEscape($destination)
                        : 'Explore Accommodation' ?>
                </h2>

                <p>
                    <?= count($hotels) ?>
                    <?= count($hotels) === 1 ? 'property' : 'properties' ?>
                    currently available in the listing.
                </p>
            </div>

            <?php if ($destination !== ''): ?>
                <a href="hotels.php" class="btn btn-outline-secondary btn-sm">
                    Clear Search
                </a>
            <?php endif; ?>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-warning">
                <strong>Please check your search:</strong>
                <ul class="mb-0 mt-2">
                    <?php foreach ($errors as $error): ?>
                        <li><?= hotelEscape($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($databaseError): ?>

            <div class="alert alert-danger">
                We couldn't load the hotel listings. Please try again later.
            </div>

        <?php elseif (empty($errors) && empty($hotels)): ?>

            <div class="empty-state">
                <i class="bi bi-buildings"></i>

                <h3>No approved accommodation found yet</h3>

                <p>
                    <?= $destination !== ''
                        ? 'Try another destination or clear your search.'
                        : 'Properties will appear here after the Super Admin approves them.' ?>
                </p>

                <?php if ($destination !== ''): ?>
                    <a href="hotels.php" class="btn btn-primary-custom mt-2">
                        View All Accommodation
                    </a>
                <?php endif; ?>
            </div>

        <?php elseif (empty($errors)): ?>

            <div class="hotel-grid">

                <?php foreach ($hotels as $hotel): ?>

                    <?php
                        $locationParts = array_filter([
                            $hotel['city'],
                            $hotel['province'],
                            $hotel['country']
                        ]);

                        $location = implode(', ', $locationParts);

                        $description = trim(
                            (string) ($hotel['description'] ?? '')
                        );

                        if ($description === '') {
                            $description = 'Discover this accommodation and contact the property for more information.';
                        }

                        if (strlen($description) > 150) {
                            $description = substr($description, 0, 147) . '...';
                        }
                    ?>

                    <article class="hotel-card">

                        <div class="hotel-image" style="<?= !empty($hotel['cover_image']) ? 'background-image: linear-gradient(0deg, rgba(15, 23, 42, .18), transparent), url(&quot;' . hotelEscape($hotel['cover_image']) . '&quot;); background-position:center; background-size:cover;' : '' ?>">
                            <span class="image-label">
                                <i class="bi bi-patch-check-fill me-1"></i>
                                Approved Property
                            </span>
                        </div>

                        <div class="hotel-body">

                            <h3><?= hotelEscape($hotel['name']) ?></h3>
                            <div class="text-capitalize small text-primary fw-semibold mb-2">
                                <?= hotelEscape(str_replace('_', ' ', $hotel['accommodation_type'] ?? 'accommodation')) ?>
                            </div>

                            <div class="hotel-location">
                                <i class="bi bi-geo-alt me-1"></i>
                                <?= hotelEscape($location ?: 'Location not provided') ?>
                            </div>

                            <p class="hotel-description">
                                <?= hotelEscape($description) ?>
                            </p>

                            <div class="hotel-details">
                                <?php if (!empty($hotel['check_in_time'])): ?>
                                    <span>
                                        <i class="bi bi-box-arrow-in-right"></i>
                                        Check-in:
                                        <?= hotelEscape($hotel['check_in_time']) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($hotel['check_out_time'])): ?>
                                    <span>
                                        <i class="bi bi-box-arrow-left"></i>
                                        Check-out:
                                        <?= hotelEscape($hotel['check_out_time']) ?>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <div class="mb-3">
                                <?php if ($hotel['starting_price'] !== null): ?>
                                    <strong class="fs-5">R<?= number_format((float) $hotel['starting_price'], 2) ?></strong>
                                    <span class="text-muted small"> / night, from</span>
                                <?php else: ?>
                                    <span class="text-muted small">Contact property for pricing</span>
                                <?php endif; ?>
                            </div>

                            <div class="hotel-actions">
                                <div>
                                    <strong class="small">View property</strong>
                                    <small>See hotel details</small>
                                </div>
                                <div class="d-flex gap-2">
                                    <?php if (($_SESSION['user_role'] ?? '') === 'customer'): ?>
                                    <form method="post" action="toggle_saved.php">
                                        <input type="hidden" name="csrf_token" value="<?= hotelEscape($_SESSION['customer_csrf'] ?? '') ?>">
                                        <input type="hidden" name="accommodation_id" value="<?= (int) $hotel['id'] ?>">
                                        <input type="hidden" name="return_to" value="hotels.php">
                                        <button type="submit" class="btn btn-outline-danger" aria-label="Save accommodation"><i class="bi bi-heart"></i></button>
                                    </form>
                                    <?php endif; ?>
                                    <a href="hotel.php?id=<?= (int) $hotel['id'] ?>" class="btn btn-primary-custom">View Details <i class="bi bi-arrow-right ms-1"></i></a>
                                </div>
                            </div>  

                        </div>
                    </article>

                <?php endforeach; ?>

            </div>
            <?php if ($totalPages > 1): ?>
                <nav class="mt-4" aria-label="Accommodation pages">
                    <ul class="pagination justify-content-center flex-wrap">
                        <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                            <?php $pageQuery = $searchQuery; $pageQuery['page'] = $p; ?>
                            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                                <a class="page-link" href="?<?= hotelEscape(http_build_query($pageQuery)) ?>" aria-label="Page <?= $p ?>"><?= $p ?></a>
                            </li>
                        <?php endfor; ?>
                    </ul>
                    <p class="text-center small text-muted">Showing page <?= $page ?> of <?= $totalPages ?> (<?= number_format($totalHotels) ?> properties)</p>
                </nav>
            <?php endif; ?>

        <?php endif; ?>
    </section>

</main>

<footer>
    <div class="container d-flex flex-wrap justify-content-between gap-2">
        <span>&copy; <?= date('Y') ?> Tavulani. All rights reserved.</span>
        <span>Find your next stay with confidence.</span>
    </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
    const checkIn = document.getElementById('check_in');
    const checkOut = document.getElementById('check_out');

    checkIn.addEventListener('change', function () {
        if (!checkIn.value) {
            checkOut.min = '<?= date('Y-m-d', strtotime('+1 day')) ?>';
            return;
        }

        const nextDay = new Date(checkIn.value + 'T00:00:00');
        nextDay.setDate(nextDay.getDate() + 1);

        const minimum =
            nextDay.getFullYear() + '-' +
            String(nextDay.getMonth() + 1).padStart(2, '0') + '-' +
            String(nextDay.getDate()).padStart(2, '0');

        checkOut.min = minimum;

        if (checkOut.value && checkOut.value < minimum) {
            checkOut.value = '';
        }
    });

    document.querySelector('form').addEventListener('submit', function (event) {
        if (checkIn.value && checkOut.value && checkOut.value <= checkIn.value) {
            event.preventDefault();
            alert('Check-out must be after check-in.');
            checkOut.focus();
        }
    });
</script>

<?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body>
</html>
