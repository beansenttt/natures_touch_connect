<?php declare(strict_types=1);

/**
 * Lightweight authenticated endpoint for the Offline-Capable POS PWA.
 * Used as an online heartbeat and to refresh CSRF tokens before syncing
 * queued offline orders (both from the POS tab and Service Worker Background Sync).
 */

require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

requireApiAuth(['admin', 'cashier']);
checkRateLimit('pos_csrf_refresh', 90, 60);

echo json_encode([
    'success'     => true,
    'csrf_token'  => generateCsrfToken(),
    'cashier_id'  => (int)($_SESSION['user_id'] ?? 0),
    'role'        => (string)($_SESSION['role'] ?? 'cashier'),
    'server_time' => date('c'),
]);
