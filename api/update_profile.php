<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();

// Rate limiting: 25 attempts per minute per IP
checkRateLimit('api_update_profile', 25, 60);

// Authentication requirement
if (empty($_SESSION['logged_in']) || empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access. Please log in again.']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
if (!isUserActive($userId)) {
    session_unset();
    session_destroy();
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Account deactivated.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$input = $_POST;
if (empty($input)) {
    $rawInput = file_get_contents('php://input');
    if (!empty($rawInput)) {
        $decoded = json_decode($rawInput, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }
}

$csrfToken = (string)($input['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!validateCsrfToken($csrfToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Security token invalid or expired. Please refresh the page.', 'new_csrf_token' => generateCsrfToken()]);
    exit;
}

$action = trim((string)($input['action'] ?? ''));
$pdo = Database::getInstance();

try {
    if ($action === 'update_name') {
        $fullName = trim((string)($input['full_name'] ?? ''));
        
        if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 100) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Full name must be between 2 and 100 characters.', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }
        
        $stmt = $pdo->prepare("UPDATE users SET full_name = ? WHERE id = ?");
        $stmt->execute([$fullName, $userId]);
        
        $_SESSION['full_name'] = $fullName;

        logAuditEvent(
            'PROFILE',
            'PROFILE_UPDATE_NAME',
            sprintf("User @%s updated their display name to '%s'.", $_SESSION['username'] ?? 'user', $fullName),
            'INFO',
            'User @' . ($_SESSION['username'] ?? 'user'),
            ['user_id' => $userId, 'new_full_name' => $fullName]
        );
        
        // Calculate initials for frontend avatar
        $words = explode(' ', $fullName);
        $initials = '';
        foreach ($words as $w) {
            if (!empty($w)) $initials .= mb_substr($w, 0, 1);
            if (mb_strlen($initials) >= 2) break;
        }
        $initials = strtoupper($initials ?: 'U');
        
        echo json_encode([
            'success' => true,
            'message' => 'Profile name updated successfully.',
            'full_name' => $fullName,
            'initials' => $initials,
            'new_csrf_token' => generateCsrfToken()
        ]);
        exit;
    }

    if ($action === 'change_password') {
        $currentPassword = (string)($input['current_password'] ?? '');
        $newPassword = (string)($input['new_password'] ?? '');
        $confirmPassword = (string)($input['confirm_password'] ?? '');

        if ($currentPassword === '' || $newPassword === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Please provide current and new passwords.', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }

        if (strlen($newPassword) < 8) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'New password must be at least 8 characters long.', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }

        if ($newPassword !== $confirmPassword) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'New password confirmation does not match.', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($currentPassword, (string)$user['password_hash'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Current password is incorrect.', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }

        $newHash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
        $updateStmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
        $updateStmt->execute([$newHash, $userId]);

        logAuditEvent(
            'SECURITY',
            'PROFILE_CHANGE_PASSWORD',
            sprintf("User @%s changed their account password.", $_SESSION['username'] ?? 'user'),
            'WARNING',
            'User @' . ($_SESSION['username'] ?? 'user'),
            ['user_id' => $userId]
        );

        echo json_encode([
            'success' => true,
            'message' => 'Your password has been changed securely.',
            'new_csrf_token' => generateCsrfToken()
        ]);
        exit;
    }

    if ($action === 'get_profile') {
        $stmt = $pdo->prepare("SELECT id, username, full_name, role, created_at, last_login FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'User not found.', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'profile' => [
                'id' => (int)$user['id'],
                'username' => (string)$user['username'],
                'full_name' => (string)$user['full_name'],
                'role' => (string)$user['role'],
                'created_at' => (string)$user['created_at'],
                'last_login' => (string)($user['last_login'] ?? 'N/A')
            ],
            'new_csrf_token' => generateCsrfToken()
        ]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unrecognized profile action.', 'new_csrf_token' => generateCsrfToken()]);
} catch (\Throwable $e) {
    error_log('Profile update error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'An error occurred while updating profile. Please try again.', 'new_csrf_token' => generateCsrfToken()]);
}
