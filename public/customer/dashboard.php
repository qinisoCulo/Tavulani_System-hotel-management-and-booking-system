<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

require_once __DIR__ . '/../../app/bootstrap.php';

if (
    empty($_SESSION['user_id']) ||
    ($_SESSION['user_role'] ?? '') !== 'customer'
) {
    header('Location: /hotel-booking/public/customer/login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$userName = $_SESSION['user_name'] ?? 'Customer';

function dashboardEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$bookingStats = [
    'total' => 0,
    'upcoming' => 0,
    'completed' => 0,
    'cancelled' => 0
];

$recentBookings = [];
$dashboardError = false;

try {
    // Booking statistics for the currently logged-in customer.
    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            COALESCE(SUM(
                CASE
                    WHEN status IN ('pending_accommodation_approval', 'awaiting_payment', 'confirmed')
                     AND check_in >= CURDATE()
                    THEN 1 ELSE 0
                END
            ), 0) AS upcoming,
            COALESCE(SUM(
                CASE
                    WHEN status = 'completed'
                    THEN 1 ELSE 0
                END
            ), 0) AS completed,
            COALESCE(SUM(
                CASE
                    WHEN status = 'cancelled'
                    THEN 1 ELSE 0
                END
            ), 0) AS cancelled
        FROM bookings
        WHERE customer_user_id = :customer_user_id
    ");

    $stmt->execute([
        'customer_user_id' => $userId
    ]);

    $stats = $stmt->fetch();

    if ($stats) {
        $bookingStats = [
            'total' => (int) $stats['total'],
            'upcoming' => (int) $stats['upcoming'],
            'completed' => (int) $stats['completed'],
            'cancelled' => (int) $stats['cancelled']
        ];
    }

    // Latest bookings belonging to the logged-in customer.
    $stmt = $pdo->prepare("
        SELECT
            b.id,
            b.booking_reference,
            b.check_in,
            b.check_out,
            b.adults,
            b.children,
            b.status,
            b.payment_method,
            b.total_amount,
            b.currency,
            b.created_at,
            h.name AS hotel_name,
            h.city,
            h.province,
            (
                SELECT GROUP_CONCAT(
                    CONCAT(rt.name, ' × ', bi.room_quantity)
                    ORDER BY bi.id SEPARATOR ', '
                )
                FROM booking_items bi
                INNER JOIN room_types rt ON rt.id = bi.room_type_id
                WHERE bi.booking_id = b.id
            ) AS room_details,
            (
                SELECT p.status
                FROM payments p
                WHERE p.booking_id = b.id
                ORDER BY p.id DESC
                LIMIT 1
            ) AS payment_status
        FROM bookings b
        INNER JOIN accommodations h ON h.id = b.accommodation_id
        WHERE b.customer_user_id = :customer_user_id
        ORDER BY b.created_at DESC
        LIMIT 5
    ");

    $stmt->execute([
        'customer_user_id' => $userId
    ]);

    $recentBookings = $stmt->fetchAll();

} catch (PDOException $e) {
    // Log technical details privately; do not expose database errors to customers.
    error_log('Customer dashboard database error: ' . $e->getMessage());
    $dashboardError = true;
}

$firstName = explode(' ', trim($userName))[0] ?: 'Customer';
$today = date('l, d F Y');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Customer Dashboard | Tavulani</title>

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
            --primary-light: #eff6ff;
            --sidebar-width: 260px;
            --page-bg: #f5f7fb;
            --text-dark: #172033;
            --text-muted: #758096;
            --border: #e8edf5;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--page-bg);
            color: var(--text-dark);
            font-family: "Segoe UI", Arial, sans-serif;
        }

        a {
            text-decoration: none;
        }

        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: var(--sidebar-width);
            background: #fff;
            border-right: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            z-index: 1050;
            transition: transform .25s ease;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 25px 22px;
            border-bottom: 1px solid var(--border);
        }

        .brand-icon {
            width: 43px;
            height: 43px;
            border-radius: 13px;
            display: grid;
            place-items: center;
            background: var(--primary);
            color: white;
            font-size: 23px;
        }

        .brand h5 {
            font-size: 19px;
            font-weight: 800;
            margin: 0;
            letter-spacing: -.5px;
        }

        .brand small {
            color: var(--text-muted);
            font-size: 11px;
        }

        .sidebar-label {
            padding: 24px 24px 10px;
            color: #a0a8b8;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .sidebar-nav {
            padding: 0 13px;
        }

        .sidebar-link {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 12px 14px;
            margin-bottom: 5px;
            border-radius: 9px;
            color: #647087;
            font-size: 13px;
            font-weight: 600;
            transition: .2s;
        }

        .sidebar-link i {
            font-size: 18px;
        }

        .sidebar-link:hover,
        .sidebar-link.active {
            color: var(--primary);
            background: var(--primary-light);
        }

        .sidebar-bottom {
            margin-top: auto;
            padding: 16px 13px;
            border-top: 1px solid var(--border);
        }

        .sidebar-user {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 9px;
        }

        .avatar {
            width: 39px;
            height: 39px;
            border-radius: 50%;
            background: #dbeafe;
            color: var(--primary-dark);
            display: grid;
            place-items: center;
            font-weight: 800;
        }

        .sidebar-user strong {
            display: block;
            font-size: 12px;
            overflow-wrap: anywhere;
        }

        .sidebar-user small {
            color: var(--text-muted);
            font-size: 11px;
        }

        .main {
            margin-left: var(--sidebar-width);
            min-height: 100vh;
        }

        .topbar {
            min-height: 79px;
            padding: 17px 32px;
            background: #fff;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
        }

        .topbar h6 {
            font-weight: 800;
            margin: 0 0 4px;
        }

        .topbar small {
            color: var(--text-muted);
        }

        .content {
            padding: 30px 32px;
            max-width: 1700px;
            margin: 0 auto;
        }

        .welcome-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 25px;
        }

        .welcome-row h2 {
            font-size: 25px;
            font-weight: 800;
            margin-bottom: 7px;
            letter-spacing: -.7px;
        }

        .welcome-row p {
            color: var(--text-muted);
            margin: 0;
            font-size: 13px;
        }

        .btn-primary-custom {
            background: var(--primary);
            color: #fff;
            border: 0;
            border-radius: 8px;
            padding: 11px 17px;
            font-size: 13px;
            font-weight: 700;
        }

        .btn-primary-custom:hover {
            background: var(--primary-dark);
            color: #fff;
        }

        .hero {
            position: relative;
            min-height: 235px;
            overflow: hidden;
            border-radius: 17px;
            padding: 32px;
            margin-bottom: 25px;
            display: flex;
            align-items: center;
            color: #fff;
            background:
                linear-gradient(90deg, rgba(12, 29, 61, .94), rgba(12, 29, 61, .56)),
                url('https://images.unsplash.com/photo-1566073771259-6a8506099945?auto=format&fit=crop&w=1600&q=85')
                center 55% / cover;
        }

        .hero-content {
            max-width: 570px;
            position: relative;
            z-index: 1;
        }

        .hero .eyebrow {
            display: inline-block;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.6px;
            text-transform: uppercase;
            background: rgba(255,255,255,.16);
            padding: 7px 10px;
            border-radius: 5px;
            margin-bottom: 14px;
        }

        .hero h2 {
            font-size: clamp(24px, 3vw, 34px);
            line-height: 1.2;
            font-weight: 800;
            margin-bottom: 11px;
        }

        .hero p {
            color: #e4eaf5;
            font-size: 13px;
            line-height: 1.7;
            margin-bottom: 20px;
        }

        .hero .btn {
            font-size: 12px;
            font-weight: 700;
            padding: 11px 16px;
        }

        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: 28px 0 16px;
        }

        .section-heading h5 {
            font-size: 16px;
            font-weight: 800;
            margin: 0 0 5px;
        }

        .section-heading p {
            color: var(--text-muted);
            font-size: 12px;
            margin: 0;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 17px;
            margin-bottom: 28px;
        }

        .stat-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 13px;
            padding: 21px;
            min-width: 0;
        }

        .stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 19px;
        }

        .stat-icon {
            width: 42px;
            height: 42px;
            border-radius: 11px;
            display: grid;
            place-items: center;
            font-size: 20px;
        }

        .icon-blue {
            color: #2563eb;
            background: #eff6ff;
        }

        .icon-orange {
            color: #d97706;
            background: #fffbeb;
        }

        .icon-green {
            color: #059669;
            background: #ecfdf5;
        }

        .icon-red {
            color: #dc2626;
            background: #fef2f2;
        }

        .stat-label {
            color: var(--text-muted);
            font-size: 12px;
            font-weight: 600;
        }

        .stat-number {
            font-size: 29px;
            font-weight: 800;
            letter-spacing: -.7px;
        }

        .panel {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 13px;
            overflow: hidden;
            min-width: 0;
        }

        .panel-header {
            padding: 20px 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            border-bottom: 1px solid var(--border);
        }

        .panel-header h5 {
            font-size: 15px;
            font-weight: 800;
            margin: 0 0 5px;
        }

        .panel-header p {
            font-size: 11px;
            color: var(--text-muted);
            margin: 0;
        }

        .panel-body {
            padding: 22px;
        }

        .search-panel {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 13px;
            padding: 22px;
            margin-bottom: 26px;
        }

        .search-panel h5 {
            font-size: 15px;
            font-weight: 800;
            margin-bottom: 6px;
        }

        .search-panel > p {
            color: var(--text-muted);
            font-size: 12px;
            margin-bottom: 20px;
        }

        .form-label {
            font-size: 11px;
            font-weight: 700;
            color: #505b70;
        }

        .form-control,
        .form-select {
            min-height: 43px;
            border-color: #e0e6ef;
            border-radius: 8px;
            font-size: 12px;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #93b4fc;
            box-shadow: 0 0 0 .2rem rgba(37,99,235,.1);
        }

        .table {
            margin-bottom: 0;
            vertical-align: middle;
        }

        .table thead th {
            background: #fafbfd;
            color: #8993a6;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .6px;
            text-transform: uppercase;
            padding: 15px 17px;
            border-bottom: 1px solid var(--border);
            white-space: nowrap;
        }

        .table tbody td {
            padding: 16px 17px;
            font-size: 12px;
            border-color: #f0f2f7;
            white-space: nowrap;
        }

        .hotel-name {
            font-weight: 800;
            color: var(--text-dark);
            font-size: 12px;
        }

        .hotel-location {
            display: block;
            color: var(--text-muted);
            font-size: 10px;
            margin-top: 5px;
        }

        .booking-reference {
            display: block;
            color: var(--text-muted);
            font-size: 10px;
            margin-top: 4px;
        }

        .status-badge {
            display: inline-block;
            padding: 6px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            text-transform: capitalize;
        }

        .status-pending {
            color: #a16207;
            background: #fef9c3;
        }

        .status-confirmed {
            color: #166534;
            background: #dcfce7;
        }

        .status-completed {
            color: #1d4ed8;
            background: #dbeafe;
        }

        .status-cancelled,
        .status-rejected {
            color: #b91c1c;
            background: #fee2e2;
        }

        .status-default {
            color: #475569;
            background: #f1f5f9;
        }

        .empty-state {
            text-align: center;
            padding: 45px 20px;
        }

        .empty-state i {
            font-size: 37px;
            color: #a8b7d0;
        }

        .empty-state h6 {
            font-size: 14px;
            font-weight: 800;
            margin-top: 15px;
        }

        .empty-state p {
            color: var(--text-muted);
            font-size: 12px;
        }

        .quick-actions {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 13px;
        }

        .quick-action {
            display: flex;
            align-items: center;
            gap: 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 15px;
            color: var(--text-dark);
            transition: .2s;
        }

        .quick-action:hover {
            border-color: #b7cdfd;
            background: #f8faff;
            transform: translateY(-2px);
        }

        .quick-action i {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: var(--primary-light);
            color: var(--primary);
            display: grid;
            place-items: center;
            font-size: 18px;
            flex-shrink: 0;
        }

        .quick-action strong {
            display: block;
            font-size: 12px;
            margin-bottom: 4px;
        }

        .quick-action small {
            color: var(--text-muted);
            font-size: 10px;
        }

        .mobile-menu-button {
            display: none;
            border: 0;
            background: transparent;
            font-size: 23px;
        }

        .sidebar-overlay {
            display: none;
        }

        @media (max-width: 1200px) {
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .quick-actions {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .content {
                padding: 25px 22px;
            }
        }

        @media (max-width: 768px) {
            .sidebar {
                transform: translateX(-100%);
            }

            .sidebar.show {
                transform: translateX(0);
            }

            .sidebar-overlay.show {
                display: block;
                position: fixed;
                inset: 0;
                background: rgba(15,23,42,.45);
                z-index: 1040;
            }

            .main {
                margin-left: 0;
            }

            .topbar {
                padding: 14px 17px;
            }

            .mobile-menu-button {
                display: inline-block;
            }

            .content {
                padding: 22px 15px;
            }

            .welcome-row {
                align-items: flex-start;
                flex-direction: column;
            }

            .welcome-row h2 {
                font-size: 22px;
            }

            .hero {
                padding: 25px 21px;
                min-height: 255px;
            }

            .stats-grid {
                gap: 12px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-number {
                font-size: 25px;
            }

            .panel-header,
            .panel-body {
                padding: 16px;
            }

            .quick-actions {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 400px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- Sidebar -->
<aside class="sidebar" id="sidebar">

    <a href="dashboard.php" class="brand text-dark">
        <div class="brand-icon">
            <i class="bi bi-buildings"></i>
        </div>

        <div>
            <h5>Tavulani</h5>
            <small>Hotel Booking Platform</small>
        </div>
    </a>

    <div class="sidebar-label">Main Menu</div>

    <nav class="sidebar-nav">
        <a href="dashboard.php" class="sidebar-link active">
            <i class="bi bi-grid-1x2"></i>
            Dashboard
        </a>

        <a href="../customer/hotels.php" class="sidebar-link">
            <i class="bi bi-search"></i>
            Find accomodation
        </a>

        <a href="bookings.php" class="sidebar-link">
            <i class="bi bi-calendar2-check"></i>
            My Bookings
        </a>

        <a href="payments.php" class="sidebar-link">
            <i class="bi bi-credit-card"></i>
            Payments
        </a>

        <a href="reviews.php" class="sidebar-link">
            <i class="bi bi-star"></i>
            My Reviews
        </a>
    </nav>

    <div class="sidebar-label">Account</div>

    <nav class="sidebar-nav">
        <a href="profile.php" class="sidebar-link">
            <i class="bi bi-person-circle"></i>
            My Profile
        </a>

        <a href="notifications.php" class="sidebar-link">
            <i class="bi bi-bell"></i>
            Notifications
        </a>

        <a href="support.php" class="sidebar-link">
            <i class="bi bi-headset"></i>
            Help & Support
        </a>

        <a href="settings.php" class="sidebar-link">
            <i class="bi bi-gear"></i>
            Settings
        </a>
    </nav>

    <div class="sidebar-bottom">
        <div class="sidebar-user">
            <div class="avatar">
                <?= dashboardEscape(strtoupper(substr($firstName, 0, 1))) ?>
            </div>

            <div class="flex-grow-1">
                <strong><?= dashboardEscape($userName) ?></strong>
                <small>Customer account</small>
            </div>
        </div>

        <a href="../customer/logout.php" class="sidebar-link text-danger mb-0">
            <i class="bi bi-box-arrow-left"></i>
            Sign Out
        </a>
    </div>

</aside>

<!-- Main content -->
<main class="main">

    <header class="topbar">
        <div class="d-flex align-items-center gap-3">
            <button
                type="button"
                class="mobile-menu-button"
                id="mobileMenuButton"
                aria-label="Open navigation menu"
            >
                <i class="bi bi-list"></i>
            </button>

            <div>
                <h6>Customer Dashboard</h6>
                <small><?= dashboardEscape($today) ?></small>
            </div>
        </div>

        <div class="d-flex align-items-center gap-3">
            <a
                href="notifications.php"
                class="text-secondary fs-5"
                aria-label="Notifications"
            >
                <i class="bi bi-bell"></i>
            </a>

            <div class="avatar">
                <?= dashboardEscape(strtoupper(substr($firstName, 0, 1))) ?>
            </div>
        </div>
    </header>

    <div class="content">

        <?php if ($dashboardError): ?>
            <div class="alert alert-danger" role="alert">
                We could not load your dashboard data. Please refresh the
                page or try again later.
            </div>
        <?php endif; ?>

        <!-- Welcome -->
        <section class="welcome-row">
            <div>
                <h2>Welcome back, <?= dashboardEscape($firstName) ?>!</h2>
                <p>Manage your accommodation bookings and plan your next trip.</p>
            </div>

            <a href="../customer/hotels.php" class="btn btn-primary-custom">
                <i class="bi bi-plus-lg me-1"></i>
                Book Accommodation
            </a>
        </section>

        <!-- Hero -->
        <section class="hero">
            <div class="hero-content">
                <span class="eyebrow">Your next adventure starts here</span>

                <h2>Find your perfect stay.</h2>

                <p>
                    Discover comfortable stays, compare accommodation and manage
                    your reservations all in one place.
                </p>

                <a href="../customer/hotels.php" class="btn btn-light">
                    Explore Accommodation
                    <i class="bi bi-arrow-right ms-2"></i>
                </a>
            </div>
        </section>

        <!-- Statistics -->
        <div class="section-heading">
            <div>
                <h5>Booking Overview</h5>
                <p>A summary of your reservations.</p>
            </div>
        </div>

        <section class="stats-grid">

            <div class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Total Bookings</span>
                    <div class="stat-icon icon-blue">
                        <i class="bi bi-calendar2-week"></i>
                    </div>
                </div>

                <div class="stat-number">
                    <?= $bookingStats['total'] ?>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Upcoming Stays</span>
                    <div class="stat-icon icon-orange">
                        <i class="bi bi-calendar-check"></i>
                    </div>
                </div>

                <div class="stat-number">
                    <?= $bookingStats['upcoming'] ?>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Completed Stays</span>
                    <div class="stat-icon icon-green">
                        <i class="bi bi-check-circle"></i>
                    </div>
                </div>

                <div class="stat-number">
                    <?= $bookingStats['completed'] ?>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Cancelled Bookings</span>
                    <div class="stat-icon icon-red">
                        <i class="bi bi-calendar-x"></i>
                    </div>
                </div>

                <div class="stat-number">
                    <?= $bookingStats['cancelled'] ?>
                </div>
            </div>

        </section>

        <!-- Hotel search -->
        <section class="search-panel">
            <h5>
                <i class="bi bi-search text-primary me-2"></i>
                Find Your Next Stay
            </h5>

            <p>Search for accommodation that suits your travel plans.</p>

            <form action="../customer/hotels.php" method="GET" id="hotelSearchForm">
                <div class="row g-3 align-items-end">

                    <div class="col-lg-4 col-md-6">
                        <label for="destination" class="form-label">
                            Destination
                        </label>

                        <input
                            type="text"
                            name="destination"
                            id="destination"
                            class="form-control"
                            placeholder="City or destination"
                        >
                    </div>

                    <div class="col-lg-2 col-md-6">
                        <label for="check_in" class="form-label">
                            Check-in
                        </label>

                        <input
                            type="date"
                            name="check_in"
                            id="check_in"
                            class="form-control"
                            min="<?= date('Y-m-d') ?>"
                        >
                    </div>

                    <div class="col-lg-2 col-md-6">
                        <label for="check_out" class="form-label">
                            Check-out
                        </label>

                        <input
                            type="date"
                            name="check_out"
                            id="check_out"
                            class="form-control"
                            min="<?= date('Y-m-d', strtotime('+1 day')) ?>"
                        >
                    </div>

                    <div class="col-lg-2 col-md-6">
                        <label for="adults" class="form-label">
                            Adults
                        </label>

                        <select name="adults" id="adults" class="form-select">
                            <?php for ($i = 1; $i <= 10; $i++): ?>
                                <option value="<?= $i ?>" <?= $i === 2 ? 'selected' : '' ?>>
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

        <!-- Recent bookings -->
        <section class="panel mb-4">

            <div class="panel-header">
                <div>
                    <h5>Recent Bookings</h5>
                    <p>Your five most recent reservations.</p>
                </div>

                <a href="bookings.php" class="small fw-bold">
                    View All <i class="bi bi-arrow-right"></i>
                </a>
            </div>

            <?php if (!$dashboardError && !empty($recentBookings)): ?>

                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Accommodation</th>
                                <th>Check-in</th>
                                <th>Check-out</th>
                                <th>Guests</th>
                                <th>Total</th>
                                <th>Payment</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($recentBookings as $booking): ?>
                                <?php
                                    $status = strtolower(
                                        trim((string) ($booking['status'] ?? ''))
                                    );

                                    $statusClass = match ($status) {
                                        'pending', 'pending_accommodation_approval', 'awaiting_payment' => 'status-pending',
                                        'confirmed', 'checked_in' => 'status-confirmed',
                                        'completed' => 'status-completed',
                                        'cancelled', 'rejected' => 'status-cancelled',
                                        default => 'status-default'
                                    };

                                    $guestCount =
                                        (int) ($booking['adults'] ?? 0)
                                        + (int) ($booking['children'] ?? 0);

                                    $currency = $booking['currency'] ?: 'ZAR';
                                ?>

                                <tr>
                                    <td>
                                        <span class="hotel-name">
                                            <?= dashboardEscape($booking['hotel_name']) ?>
                                        </span>

                                        <span class="hotel-location">
                                            <i class="bi bi-geo-alt me-1"></i>
                                            <?= dashboardEscape($booking['city']) ?>
                                            <?php if (!empty($booking['province'])): ?>
                                                , <?= dashboardEscape($booking['province']) ?>
                                            <?php endif; ?>
                                        </span>

                                        <?php if (!empty($booking['room_details'])): ?>
                                            <span class="hotel-location">
                                                <?= dashboardEscape($booking['room_details']) ?>
                                            </span>
                                        <?php endif; ?>
                                        <span class="booking-reference">
                                            Ref:
                                            <?= dashboardEscape($booking['booking_reference']) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= dashboardEscape(
                                            date('d M Y', strtotime($booking['check_in']))
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= dashboardEscape(
                                            date('d M Y', strtotime($booking['check_out']))
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= $guestCount ?>
                                        <?= $guestCount === 1 ? 'guest' : 'guests' ?>
                                    </td>

                                    <td class="fw-bold">
                                        <?= dashboardEscape($currency) ?>
                                        <?= number_format(
                                            (float) $booking['total_amount'],
                                            2
                                        ) ?>
                                    </td>

                                    <td>
                                        <?php
                                            $paymentStatus = strtolower((string) ($booking['payment_status'] ?? 'not_recorded'));
                                            $paymentClass = in_array($paymentStatus, ['paid'], true)
                                                ? 'status-confirmed'
                                                : (in_array($paymentStatus, ['failed', 'cancelled', 'refunded'], true)
                                                    ? 'status-cancelled'
                                                    : 'status-default');
                                        ?>
                                        <span class="status-badge <?= $paymentClass ?>">
                                            <?= dashboardEscape(str_replace('_', ' ', $paymentStatus)) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="status-badge <?= $statusClass ?>">
                                            <?= dashboardEscape(
                                                str_replace('_', ' ', $status ?: 'unknown')
                                            ) ?>
                                        </span>
                                    </td>
                                </tr>

                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

            <?php elseif (!$dashboardError): ?>

                <div class="empty-state">
                    <i class="bi bi-calendar2-plus"></i>

                    <h6>No bookings yet</h6>

                    <p>
                        You haven't made a reservation yet.
                        Find a hotel to start planning your next trip.
                    </p>

                    <a href="../hotels.php" class="btn btn-primary-custom mt-2">
                        Explore Accommodation
                    </a>
                </div>

            <?php else: ?>

                <div class="empty-state">
                    <i class="bi bi-exclamation-circle"></i>
                    <h6>Bookings unavailable</h6>
                    <p>Your booking information could not be loaded.</p>
                </div>

            <?php endif; ?>

        </section>

        <!-- Quick actions -->
        <section class="mb-4">

            <div class="section-heading">
                <div>
                    <h5>Quick Actions</h5>
                    <p>Access your account and booking tools.</p>
                </div>
            </div>

            <div class="quick-actions">

                <a href="hotels.php" class="quick-action">
                    <i class="bi bi-buildings"></i>
                    <span>
                        <strong>Browse Accommodation</strong>
                        <small>Explore available accommodation</small>
                    </span>
                </a>

                <a href="bookings.php" class="quick-action">
                    <i class="bi bi-journal-check"></i>
                    <span>
                        <strong>Manage Bookings</strong>
                        <small>Review your reservations</small>
                    </span>
                </a>

                <a href="profile.php" class="quick-action">
                    <i class="bi bi-person-gear"></i>
                    <span>
                        <strong>Update Profile</strong>
                        <small>Manage your personal details</small>
                    </span>
                </a>

            </div>
        </section>

        <footer class="text-center py-3">
            <small class="text-secondary">
                &copy; <?= date('Y') ?> Tavulani. All rights reserved.
            </small>
        </footer>

    </div>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
    // Mobile sidebar
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    const menuButton = document.getElementById('mobileMenuButton');

    function closeSidebar() {
        sidebar.classList.remove('show');
        overlay.classList.remove('show');
    }

    menuButton.addEventListener('click', function () {
        sidebar.classList.toggle('show');
        overlay.classList.toggle('show');
    });

    overlay.addEventListener('click', closeSidebar);

    // Keep checkout later than check-in.
    const checkIn = document.getElementById('check_in');
    const checkOut = document.getElementById('check_out');

    checkIn.addEventListener('change', function () {
        if (!checkIn.value) {
            checkOut.min = '<?= date('Y-m-d', strtotime('+1 day')) ?>';
            return;
        }

        const nextDay = new Date(checkIn.value + 'T00:00:00');
        nextDay.setDate(nextDay.getDate() + 1);

        const minCheckout =
            nextDay.getFullYear() + '-' +
            String(nextDay.getMonth() + 1).padStart(2, '0') + '-' +
            String(nextDay.getDate()).padStart(2, '0');

        checkOut.min = minCheckout;

        if (checkOut.value && checkOut.value < minCheckout) {
            checkOut.value = '';
        }
    });

    // Validate dates before submitting the search.
    document.getElementById('hotelSearchForm').addEventListener('submit', function (event) {
        if (checkIn.value && checkOut.value && checkOut.value <= checkIn.value) {
            event.preventDefault();
            alert('Check-out must be at least one day after check-in.');
            checkOut.focus();
        }
    });
</script>

</body>
</html>
