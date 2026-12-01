<?php
declare(strict_types=1);

/*
 * Application configuration.
 * Values may be supplied through server environment variables.
 * APP_URL should match the deployed public URL.
 */
if (!defined('APP_NAME')) {
    define('APP_NAME', (string)(getenv('APP_NAME') ?: 'Tavulani'));
}
if (!defined('APP_URL')) {
    define('APP_URL', (string)(getenv('APP_URL') ?: 'http://localhost/hotel-booking/public'));
}
if (!defined('APP_ENV')) {
    define('APP_ENV', (string)(getenv('APP_ENV') ?: 'development'));
}

/*
 * Harden session handling before the session is started.
 * Secure cookies are enabled automatically when HTTPS is active.
 */
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');

    $https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    if (PHP_SAPI !== 'cli' && $https) {
        ini_set('session.cookie_secure', '1');
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => PHP_SAPI !== 'cli' && $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}
