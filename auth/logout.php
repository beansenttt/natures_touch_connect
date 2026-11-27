<?php declare(strict_types=1);

require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();

if (!empty($_SESSION['user_id'])) {
    logAuditEvent(
        'AUTH',
        'LOGOUT',
        sprintf("User @%s (%s) signed out of the Staff Portal.", $_SESSION['username'] ?? 'staff', $_SESSION['full_name'] ?? 'Staff Member'),
        'INFO',
        'User @' . ($_SESSION['username'] ?? 'staff')
    );
}

// Unset all session variables
$_SESSION = [];

// Delete the session cookie if it exists
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

// Destroy the session
session_destroy();

// Redirect to login page
header("Location: " . getBasePath() . "/auth/login.php?logged_out=1");
exit;
