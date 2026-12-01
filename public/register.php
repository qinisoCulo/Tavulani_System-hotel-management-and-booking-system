
<?php
require_once __DIR__ . '/../app/bootstrap.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$errors = [];
$full_name = '';
$email = '';
$phone = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    $csrf_token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $errors[] = 'Your session has expired. Please refresh the page and try again.';
    }

    if ($full_name === '') {
        $errors[] = 'Please enter your full name.';
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }

    if ($phone === '') {
        $errors[] = 'Please enter your phone number.';
    }

    if (strlen($password) < 8) {
        $errors[] = 'Your password must contain at least 8 characters.';
    }

    if ($password !== $confirm_password) {
        $errors[] = 'Your passwords do not match.';
    }

    if (empty($errors)) {
        try {
            $check = $pdo->prepare(
                'SELECT id FROM users WHERE email = :email LIMIT 1'
            );
            $check->execute(['email' => $email]);

            if ($check->fetch()) {
                $errors[] = 'An account with this email already exists.';
            } else {
                $password_hash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                $stmt = $pdo->prepare(
                    'INSERT INTO users
                    (full_name, email, phone, password_hash, role, status)
                    VALUES
                    (:full_name, :email, :phone, :password_hash, :role, :status)'
                );

                $stmt->execute([
                    'full_name' => $full_name,
                    'email' => $email,
                    'phone' => $phone,
                    'password_hash' => $password_hash,
                    'role' => 'customer',
                    'status' => 'active'
                ]);

                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                header('Location: register.php?success=1');
                exit;
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
            $errors[] = 'We could not create your account right now. Please try again.';
        }
    }
}

$success = isset($_GET['success']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Create Account | Tavulani</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet">

    <link
        rel="stylesheet"
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <style>
        :root {
            --blue: #2563eb;
            --blue-dark: #102a56;
            --blue-light: #eff6ff;
            --text-dark: #172b4d;
            --text-muted: #718096;
        }

        * {
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            margin: 0;
            font-family: "Segoe UI", Arial, sans-serif;
            color: var(--text-dark);
            background:
                radial-gradient(circle at 10% 10%,
                    rgba(96, 165, 250, .35), transparent 30%),
                radial-gradient(circle at 90% 90%,
                    rgba(37, 99, 235, .22), transparent 32%),
                linear-gradient(135deg, #eaf2ff, #f8fbff 55%, #dbeafe);
            display: flex;
            flex-direction: column;
        }

        .navbar-custom {
            padding: 20px 6%;
        }

        .brand {
            display: inline-flex;
            align-items: center;
            gap: 12px;
            color: var(--blue-dark);
            text-decoration: none;
            font-size: 21px;
            font-weight: 800;
            letter-spacing: -.5px;
        }

        .brand-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 45px;
            height: 45px;
            border-radius: 14px;
            color: white;
            background: linear-gradient(135deg, #3b82f6, #1d4ed8);
            box-shadow: 0 8px 20px rgba(37, 99, 235, .25);
            font-size: 23px;
        }

        .navbar-link {
            color: #475569;
            text-decoration: none;
            font-size: 14px;
            font-weight: 600;
        }

        .navbar-link:hover {
            color: var(--blue);
        }

        .main-area {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 30px 20px 55px;
        }

        .register-wrapper {
            width: 100%;
            max-width: 1040px;
            background: #fff;
            border-radius: 25px;
            overflow: hidden;
            display: grid;
            grid-template-columns: .9fr 1.1fr;
            box-shadow: 0 25px 80px rgba(30, 64, 175, .15);
            border: 1px solid rgba(255, 255, 255, .8);
        }

        .welcome-panel {
            position: relative;
            overflow: hidden;
            padding: 55px 42px;
            color: white;
            background: linear-gradient(145deg, #102a56, #174ea6 58%, #3b82f6);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 650px;
        }

        .welcome-panel::before,
        .welcome-panel::after {
            content: "";
            position: absolute;
            border-radius: 50%;
            border: 1px solid rgba(255, 255, 255, .14);
            pointer-events: none;
        }

        .welcome-panel::before {
            width: 300px;
            height: 300px;
            right: -130px;
            top: 70px;
        }

        .welcome-panel::after {
            width: 420px;
            height: 420px;
            right: -180px;
            top: 10px;
        }

        .welcome-content,
        .welcome-bottom {
            position: relative;
            z-index: 1;
        }

        .welcome-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 9px 13px;
            margin-bottom: 28px;
            border: 1px solid rgba(255, 255, 255, .22);
            border-radius: 30px;
            background: rgba(255, 255, 255, .10);
            font-size: 12px;
            font-weight: 600;
        }

        .welcome-panel h1 {
            font-size: clamp(30px, 3vw, 42px);
            font-weight: 800;
            line-height: 1.2;
            letter-spacing: -1.2px;
            margin-bottom: 20px;
        }

        .welcome-panel .description {
            color: #dbeafe;
            line-height: 1.8;
            font-size: 15px;
        }

        .feature-list {
            margin-top: 34px;
            display: grid;
            gap: 20px;
        }

        .feature-item {
            display: flex;
            gap: 13px;
            align-items: center;
            color: #eff6ff;
            font-size: 14px;
        }

        .feature-icon {
            width: 39px;
            height: 39px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            border-radius: 12px;
            background: rgba(255, 255, 255, .13);
            font-size: 17px;
        }

        .welcome-bottom {
            padding-top: 30px;
            color: #dbeafe;
            font-size: 12px;
        }

        .form-panel {
            padding: 48px 52px;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .form-heading {
            margin-bottom: 28px;
        }

        .form-heading .eyebrow {
            color: var(--blue);
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: 2px;
            font-weight: 800;
            margin-bottom: 12px;
        }

        .form-heading h2 {
            font-size: 29px;
            font-weight: 800;
            letter-spacing: -.7px;
            margin-bottom: 9px;
        }

        .form-heading p {
            color: var(--text-muted);
            font-size: 14px;
            margin-bottom: 0;
        }

        .form-label {
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 8px;
            color: #334155;
        }

        .input-group-custom {
            position: relative;
            margin-bottom: 19px;
        }

        .input-group-custom > i {
            position: absolute;
            left: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            z-index: 2;
            font-size: 17px;
        }

        .input-group-custom .form-control {
            min-height: 49px;
            padding: 12px 15px 12px 44px;
            border: 1px solid #dbe4f0;
            border-radius: 11px !important;
            background: #f8fafc;
            font-size: 14px;
            transition: .2s ease;
        }

        .input-group-custom .form-control:focus {
            background: white;
            border-color: var(--blue);
            box-shadow: 0 0 0 4px rgba(37, 99, 235, .10);
        }

        .input-group-custom .password-input {
            padding-right: 45px;
        }

        .password-toggle {
            position: absolute;
            right: 13px;
            top: 50%;
            transform: translateY(-50%);
            z-index: 3;
            border: 0;
            background: transparent;
            color: #64748b;
            cursor: pointer;
        }

        .btn-register {
            width: 100%;
            min-height: 51px;
            border: 0;
            border-radius: 11px;
            color: white;
            font-size: 15px;
            font-weight: 700;
            background: linear-gradient(100deg, #2563eb, #1d4ed8);
            box-shadow: 0 9px 20px rgba(37, 99, 235, .20);
            transition: transform .2s, box-shadow .2s;
        }

        .btn-register:hover {
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 12px 25px rgba(37, 99, 235, .30);
        }

        .terms {
            color: #64748b;
            font-size: 12px;
            line-height: 1.7;
            margin: 18px 0;
        }

        .terms a,
        .login-link a {
            color: var(--blue);
            text-decoration: none;
            font-weight: 700;
        }

        .terms a:hover,
        .login-link a:hover {
            text-decoration: underline;
        }

        .login-link {
            text-align: center;
            color: #64748b;
            font-size: 13px;
            margin-top: 12px;
        }

        .secure-note {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 7px;
            margin-top: 23px;
            color: #64748b;
            font-size: 12px;
        }

        .secure-note i {
            color: #16a34a;
        }

        .alert {
            border-radius: 11px;
            font-size: 13px;
        }

        footer {
            padding: 0 20px 22px;
            text-align: center;
            color: #64748b;
            font-size: 12px;
        }

        @media (max-width: 850px) {
            .register-wrapper {
                max-width: 560px;
                grid-template-columns: 1fr;
            }

            .welcome-panel {
                min-height: auto;
                padding: 35px 30px;
            }

            .welcome-panel h1 {
                font-size: 31px;
            }

            .feature-list {
                grid-template-columns: 1fr 1fr;
                gap: 14px;
            }

            .welcome-bottom {
                padding-top: 25px;
            }

            .form-panel {
                padding: 38px 30px;
            }
        }

        @media (max-width: 480px) {
            .navbar-custom {
                padding: 16px 20px;
            }

            .brand {
                font-size: 17px;
            }

            .brand-icon {
                width: 39px;
                height: 39px;
            }

            .main-area {
                padding: 15px 12px 35px;
            }

            .welcome-panel {
                padding: 28px 23px;
            }

            .feature-list {
                grid-template-columns: 1fr;
            }

            .form-panel {
                padding: 32px 22px;
            }

            .form-heading h2 {
                font-size: 25px;
            }
        }
    </style>
</head>

<body>

<nav class="navbar-custom d-flex justify-content-between align-items-center">
    <a href="index.php" class="brand">
        <span class="brand-icon">
            <i class="bi bi-buildings-fill"></i>
        </span>
        <span>Stay<span class="text-primary">Ease</span></span>
    </a>

    <a href="login.php" class="navbar-link">
        Already a member? <span class="text-primary">Sign in</span>
    </a>
</nav>

<main class="main-area">
    <div class="register-wrapper">

        <section class="welcome-panel">
            <div class="welcome-content">
                <div class="welcome-badge">
                    <i class="bi bi-stars"></i>
                    Your next stay starts here
                </div>

                <h1>Discover places worth staying for.</h1>

                <p class="description">
                    Create your account and discover comfortable stays,
                    explore destinations and manage your bookings in one place.
                </p>

                <div class="feature-list">
                    <div class="feature-item">
                        <span class="feature-icon">
                            <i class="bi bi-search"></i>
                        </span>
                        <span>Discover places to stay</span>
                    </div>

                    <div class="feature-item">
                        <span class="feature-icon">
                            <i class="bi bi-calendar-check"></i>
                        </span>
                        <span>Manage your reservations</span>
                    </div>

                    <div class="feature-item">
                        <span class="feature-icon">
                            <i class="bi bi-shield-check"></i>
                        </span>
                        <span>Enjoy a secure booking experience</span>
                    </div>
                </div>
            </div>

            <div class="welcome-bottom">
                <i class="bi bi-globe2 me-2"></i>
                Your journey. Your destination. Your stay.
            </div>
        </section>

        <section class="form-panel">
            <div class="form-heading">
                <div class="eyebrow">Create your account</div>
                <h2>Join Tavulani</h2>
                <p>Enter your details to get started with your next booking.</p>
            </div>

            <?php if ($success): ?>
                <div class="alert alert-success">
                    <i class="bi bi-check-circle-fill me-2"></i>
                    Your account has been created successfully.
                    You can now sign in.
                </div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
                    <strong>Please check the following:</strong>
                    <ul class="mb-0 mt-2">
                        <?php foreach ($errors as $error): ?>
                            <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="register.php">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

                <label for="full_name" class="form-label">Full name</label>
                <div class="input-group-custom">
                    <i class="bi bi-person"></i>
                    <input
                        type="text"
                        class="form-control"
                        id="full_name"
                        name="full_name"
                        placeholder="Enter your full name"
                        value="<?= htmlspecialchars($full_name, ENT_QUOTES, 'UTF-8') ?>"
                        autocomplete="name"
                        maxlength="150"
                        required>
                </div>

                <label for="email" class="form-label">Email address</label>
                <div class="input-group-custom">
                    <i class="bi bi-envelope"></i>
                    <input
                        type="email"
                        class="form-control"
                        id="email"
                        name="email"
                        placeholder="you@example.com"
                        value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                        autocomplete="email"
                        maxlength="254"
                        required>
                </div>

                <label for="phone" class="form-label">Phone number</label>
                <div class="input-group-custom">
                    <i class="bi bi-telephone"></i>
                    <input
                        type="tel"
                        class="form-control"
                        id="phone"
                        name="phone"
                        placeholder="Enter your phone number"
                        value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>"
                        autocomplete="tel"
                        maxlength="30"
                        required>
                </div>

                <label for="password" class="form-label">Password</label>
                <div class="input-group-custom">
                    <i class="bi bi-lock"></i>
                    <input
                        type="password"
                        class="form-control password-input"
                        id="password"
                        name="password"
                        placeholder="At least 8 characters"
                        minlength="8"
                        autocomplete="new-password"
                        required>

                    <button
                        type="button"
                        class="password-toggle"
                        onclick="togglePassword('password', 'eye1')"
                        aria-label="Show or hide password">
                        <i class="bi bi-eye" id="eye1"></i>
                    </button>
                </div>

                <label for="confirm_password" class="form-label">Confirm password</label>
                <div class="input-group-custom">
                    <i class="bi bi-shield-lock"></i>
                    <input
                        type="password"
                        class="form-control password-input"
                        id="confirm_password"
                        name="confirm_password"
                        placeholder="Enter your password again"
                        minlength="8"
                        autocomplete="new-password"
                        required>

                    <button
                        type="button"
                        class="password-toggle"
                        onclick="togglePassword('confirm_password', 'eye2')"
                        aria-label="Show or hide confirmation password">
                        <i class="bi bi-eye" id="eye2"></i>
                    </button>
                </div>

                <div class="terms">
                    By creating an account, you agree to our
                    <a href="terms.php">Terms of Service</a>
                    and
                    <a href="privacy.php">Privacy Policy</a>.
                </div>

                <button type="submit" class="btn btn-register">
                    Create my account
                    <i class="bi bi-arrow-right ms-2"></i>
                </button>

                <div class="login-link">
                    Already have an account?
                    <a href="login.php">Sign in here</a>
                </div>

                <div class="secure-note">
                    <i class="bi bi-shield-lock-fill"></i>
                    Your information is protected.
                </div>
            </form>
        </section>

    </div>
</main>

<footer>
    &copy; <?= date('Y') ?> Tavulani. All rights reserved.
</footer>

<script>
    function togglePassword(inputId, iconId) {
        const input = document.getElementById(inputId);
        const icon = document.getElementById(iconId);

        if (input.type === 'password') {
            input.type = 'text';
            icon.classList.replace('bi-eye', 'bi-eye-slash');
        } else {
            input.type = 'password';
            icon.classList.replace('bi-eye-slash', 'bi-eye');
        }
    }
</script>

<?php if (defined('APP_URL')): ?><script src="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant-widget.js" data-endpoint="<?= htmlspecialchars(rtrim(APP_URL, '/'), ENT_QUOTES, 'UTF-8') ?>/ai/assistant.php" defer></script><?php endif; ?>
</body>
</html>
