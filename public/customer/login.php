<?php
require_once __DIR__ . '/../../app/bootstrap.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$errors = [];
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $csrf_token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $errors[] = 'Your session has expired. Please refresh the page and try again.';
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }

    if ($password === '') {
        $errors[] = 'Please enter your password.';
    }

    if (empty($errors)) {
        try {
            $stmt = $pdo->prepare(
                'SELECT id, full_name, email, password_hash, role, status
                 FROM users
                 WHERE email = :email
                 LIMIT 1'
            );

            $stmt->execute(['email' => $email]);
            $user = $stmt->fetch();

            if (
                !$user ||
                !password_verify($password, $user['password_hash'])
            ) {
                $errors[] = 'Incorrect email address or password.';
            } elseif ($user['status'] !== 'active') {
                $errors[] = 'Your account is not currently active. Please contact support.';
            } else {
                // Prevent session fixation after successful login.
                session_regenerate_id(true);

                // Store the authenticated user's details.
                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['user_name'] = $user['full_name'];
                $_SESSION['user_email'] = $user['email'];
                $_SESSION['user_role'] = $user['role'];

                // Rotate the CSRF token.
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                // Send the user to the appropriate portal.
             
                // Send the user to the appropriate portal.
                if ($user['role'] === 'super_admin') {
                    header('Location: ../super-admin/dashboard.php');
                } elseif (
                    $user['role'] === 'accommodation_owner' ||
                    $user['role'] === 'accommodation_staff'
                ) {
                    header('Location: ../accomodation/dashboard.php');
                } elseif ($user['role'] === 'customer') {
                    header('Location: dashboard.php');
                } else {
                    session_destroy();
                    header('Location: login.php');
                }

                exit;

            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
            $errors[] = 'We could not sign you in right now. Please try again later.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Sign In | Tavulani</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet">

    <link
        rel="stylesheet"
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <style>
        :root {
            --blue: #2563eb;
            --navy: #102a56;
            --muted: #718096;
        }

        * {
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            margin: 0;
            display: flex;
            flex-direction: column;
            font-family: "Segoe UI", Arial, sans-serif;
            color: #172b4d;
            background:
                radial-gradient(circle at 10% 10%,
                    rgba(96, 165, 250, .35), transparent 30%),
                radial-gradient(circle at 90% 90%,
                    rgba(37, 99, 235, .22), transparent 32%),
                linear-gradient(135deg, #eaf2ff, #f8fbff 55%, #dbeafe);
        }

        .navbar-custom {
            padding: 20px 6%;
        }

        .brand {
            display: inline-flex;
            align-items: center;
            gap: 12px;
            color: var(--navy);
            text-decoration: none;
            font-size: 21px;
            font-weight: 800;
        }

        .brand-icon {
            width: 45px;
            height: 45px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 14px;
            color: white;
            background: linear-gradient(135deg, #3b82f6, #1d4ed8);
            box-shadow: 0 8px 20px rgba(37, 99, 235, .25);
            font-size: 23px;
        }

        .top-link {
            color: #475569;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
        }

        .top-link:hover {
            color: var(--blue);
        }

        .main-area {
            flex: 1;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 30px 20px 55px;
        }

        .login-wrapper {
            width: 100%;
            max-width: 980px;
            display: grid;
            grid-template-columns: .95fr 1.05fr;
            overflow: hidden;
            background: white;
            border: 1px solid rgba(255,255,255,.8);
            border-radius: 25px;
            box-shadow: 0 25px 80px rgba(30,64,175,.15);
        }

        .welcome-panel {
            position: relative;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 52px 40px;
            color: white;
            background: linear-gradient(145deg, #102a56, #174ea6 58%, #3b82f6);
        }

        .welcome-panel::before,
        .welcome-panel::after {
            content: "";
            position: absolute;
            border: 1px solid rgba(255,255,255,.15);
            border-radius: 50%;
            pointer-events: none;
        }

        .welcome-panel::before {
            width: 290px;
            height: 290px;
            right: -130px;
            top: 60px;
        }

        .welcome-panel::after {
            width: 420px;
            height: 420px;
            right: -190px;
            top: 0;
        }

        .welcome-content,
        .welcome-bottom {
            position: relative;
            z-index: 1;
        }

        .welcome-badge {
            display: inline-flex;
            gap: 8px;
            align-items: center;
            padding: 9px 13px;
            margin-bottom: 28px;
            border: 1px solid rgba(255,255,255,.22);
            border-radius: 30px;
            background: rgba(255,255,255,.10);
            font-size: 12px;
            font-weight: 600;
        }

        .welcome-panel h1 {
            margin-bottom: 20px;
            font-size: clamp(30px, 3vw, 41px);
            line-height: 1.2;
            font-weight: 800;
            letter-spacing: -1px;
        }

        .welcome-panel p {
            color: #dbeafe;
            font-size: 15px;
            line-height: 1.8;
        }

        .feature-list {
            display: grid;
            gap: 19px;
            margin-top: 34px;
        }

        .feature {
            display: flex;
            align-items: center;
            gap: 13px;
            color: #eff6ff;
            font-size: 14px;
        }

        .feature-icon {
            width: 40px;
            height: 40px;
            flex-shrink: 0;
            display: flex;
            justify-content: center;
            align-items: center;
            border-radius: 12px;
            background: rgba(255,255,255,.13);
            font-size: 18px;
        }

        .welcome-bottom {
            padding-top: 30px;
            color: #dbeafe;
            font-size: 12px;
        }

        .form-panel {
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding: 52px;
        }

        .eyebrow {
            margin-bottom: 12px;
            color: var(--blue);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2px;
            text-transform: uppercase;
        }

        .form-heading {
            margin-bottom: 30px;
        }

        .form-heading h2 {
            margin-bottom: 9px;
            font-size: 30px;
            font-weight: 800;
            letter-spacing: -.7px;
        }

        .form-heading p {
            margin: 0;
            color: var(--muted);
            font-size: 14px;
        }

        .form-label {
            margin-bottom: 8px;
            color: #334155;
            font-size: 13px;
            font-weight: 700;
        }

        .input-wrap {
            position: relative;
            margin-bottom: 21px;
        }

        .input-wrap > i {
            position: absolute;
            z-index: 2;
            top: 50%;
            left: 15px;
            transform: translateY(-50%);
            color: #94a3b8;
            font-size: 17px;
        }

        .form-control {
            min-height: 50px;
            padding: 12px 45px 12px 44px;
            border: 1px solid #dbe4f0;
            border-radius: 11px;
            background: #f8fafc;
            font-size: 14px;
        }

        .form-control:focus {
            border-color: var(--blue);
            background: white;
            box-shadow: 0 0 0 4px rgba(37,99,235,.10);
        }

        .password-toggle {
            position: absolute;
            z-index: 3;
            top: 50%;
            right: 13px;
            transform: translateY(-50%);
            border: 0;
            background: transparent;
            color: #64748b;
            cursor: pointer;
        }

        .forgot-row {
            margin-top: -7px;
            margin-bottom: 23px;
            text-align: right;
            font-size: 12px;
        }

        .forgot-row a,
        .login-footer a {
            color: var(--blue);
            font-weight: 700;
            text-decoration: none;
        }

        .forgot-row a:hover,
        .login-footer a:hover {
            text-decoration: underline;
        }

        .btn-login {
            width: 100%;
            min-height: 51px;
            border: 0;
            border-radius: 11px;
            color: white;
            background: linear-gradient(100deg, #2563eb, #1d4ed8);
            box-shadow: 0 9px 20px rgba(37,99,235,.20);
            font-size: 15px;
            font-weight: 700;
            transition: .2s ease;
        }

        .btn-login:hover {
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 12px 25px rgba(37,99,235,.30);
        }

        .login-footer {
            margin-top: 24px;
            color: #64748b;
            font-size: 13px;
            text-align: center;
        }

        .secure-note {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 7px;
            margin-top: 27px;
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
            color: #64748b;
            font-size: 12px;
            text-align: center;
        }

        @media (max-width: 800px) {
            .login-wrapper {
                max-width: 540px;
                grid-template-columns: 1fr;
            }

            .welcome-panel {
                padding: 35px 30px;
            }

            .welcome-panel h1 {
                font-size: 31px;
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

            .top-link {
                font-size: 12px;
            }

            .main-area {
                padding: 15px 12px 35px;
            }

            .welcome-panel {
                padding: 28px 23px;
            }

            .form-panel {
                padding: 32px 22px;
            }

            .form-heading h2 {
                font-size: 26px;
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
        <span>Tavu<span class="text-primary">Lani</span></span>
    </a>

    <a href="register.php" class="top-link">
        New here? <span class="text-primary">Create account</span>
    </a>
</nav>

<main class="main-area">
    <div class="login-wrapper">

        <section class="welcome-panel">
            <div class="welcome-content">
                <div class="welcome-badge">
                    <i class="bi bi-stars"></i>
                    Welcome back to Tavulani
                </div>

                <h1>Your next great stay is just a click away.</h1>

                <p>
                    Sign in to discover destinations, manage your reservations
                    and keep your travel plans organised.
                </p>

                <div class="feature-list">
                    <div class="feature">
                        <span class="feature-icon">
                            <i class="bi bi-buildings"></i>
                        </span>
                        <span>Explore places to stay</span>
                    </div>

                    <div class="feature">
                        <span class="feature-icon">
                            <i class="bi bi-calendar-check"></i>
                        </span>
                        <span>Keep track of your bookings</span>
                    </div>

                    <div class="feature">
                        <span class="feature-icon">
                            <i class="bi bi-shield-check"></i>
                        </span>
                        <span>Access your account securely</span>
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
                <div class="eyebrow">Member access</div>
                <h2>Welcome back!</h2>
                <p>Enter your details to access your account.</p>
            </div>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
                    <strong>Unable to sign in:</strong>
                    <ul class="mb-0 mt-2">
                        <?php foreach ($errors as $error): ?>
                            <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="login.php">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

                <label for="email" class="form-label">Email address</label>
                <div class="input-wrap">
                    <i class="bi bi-envelope"></i>
                    <input
                        type="email"
                        class="form-control"
                        id="email"
                        name="email"
                        placeholder="you@example.com"
                        value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                        autocomplete="username"
                        maxlength="254"
                        required>
                </div>

                <label for="password" class="form-label">Password</label>
                <div class="input-wrap">
                    <i class="bi bi-lock"></i>
                    <input
                        type="password"
                        class="form-control"
                        id="password"
                        name="password"
                        placeholder="Enter your password"
                        autocomplete="current-password"
                        required>

                    <button
                        type="button"
                        class="password-toggle"
                        onclick="togglePassword()"
                        aria-label="Show or hide password">
                        <i class="bi bi-eye" id="password-eye"></i>
                    </button>
                </div>

                <div class="forgot-row">
                    <a href="forgot-password.php">Forgot password?</a>
                </div>

                <button type="submit" class="btn btn-login">
                    Sign in to your account
                    <i class="bi bi-arrow-right ms-2"></i>
                </button>

                <div class="login-footer">
                    Don't have an account?
                    <a href="register.php">Create one now</a>
                </div>

                <div class="secure-note">
                    <i class="bi bi-shield-lock-fill"></i>
                    Your account is protected.
                </div>
            </form>
        </section>

    </div>
</main>

<footer>
    &copy; <?= date('Y') ?> Tavulani. All rights reserved.
</footer>

<script>
    function togglePassword() {
        const input = document.getElementById('password');
        const icon = document.getElementById('password-eye');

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
