<?php
declare(strict_types=1);

require_once __DIR__ . '/_admin.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    $count = sa_unread_notification_count($pdo);

    echo json_encode([
        'success' => true,
        'count' => $count
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('Notification count endpoint failed: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'count' => 0
    ]);
}
