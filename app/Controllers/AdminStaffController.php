<?php declare(strict_types=1);

/**
 * MVC Controller: Staff Accounts, RFID Card Binding & Self-Service Profile API
 */
class AdminStaffController
{
    public function index(): void
    {
        require_once NT_APP_DIR . '/Models/IoTModel.php';

        sendSecurityHeaders();
        initSession();
        requireAuth('admin');

        $db = Database::getInstance();
        ensureIotTables($db);

        $assignUidParam = normalizeRfidUid(isset($_GET['assign_uid']) ? (string)$_GET['assign_uid'] : null);

        $successMsg = '';
        $errorMsg = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!isset($_POST['csrf_token']) || !validateCsrfToken($_POST['csrf_token'])) {
                $errorMsg = "Invalid CSRF token.";
            } else {
                $action = $_POST['action'] ?? '';

                if ($action === 'add') {
                    $username = trim($_POST['username'] ?? '');
                    $fullName = trim($_POST['full_name'] ?? '');
                    $password = $_POST['password'] ?? '';
                    $role = $_POST['role'] ?? 'cashier';
                    $rfidRaw = trim((string)($_POST['rfid_uid'] ?? ''));
                    $rfidUid = $rfidRaw === '' ? null : normalizeRfidUid($rfidRaw);

                    if (!preg_match('/^[a-zA-Z0-9_]{3,50}$/', $username)) {
                        $errorMsg = "Username must be 3-50 alphanumeric characters.";
                    } elseif (strlen($password) < 8) {
                        $errorMsg = "Password must be at least 8 characters.";
                    } elseif (empty($fullName)) {
                        $errorMsg = "Full name is required.";
                    } elseif (!in_array($role, ['admin', 'cashier'])) {
                        $errorMsg = "Invalid role.";
                    } elseif ($rfidRaw !== '' && $rfidUid === null) {
                        $errorMsg = "Invalid RFID Card UID format. Use hex bytes like 33 50 70 21.";
                    } else {
                        // Check if username exists
                        $stmt = $db->prepare("SELECT id FROM users WHERE username = ?");
                        $stmt->execute([$username]);
                        if ($stmt->fetch()) {
                            $errorMsg = "Username already exists.";
                        } else {
                            if ($rfidUid !== null) {
                                $rfidCheck = $db->prepare("SELECT user_id FROM staff_rfid_cards WHERE rfid_uid = ?");
                                $rfidCheck->execute([$rfidUid]);
                                if ($rfidCheck->fetch()) {
                                    $errorMsg = "That RFID Card UID is already assigned to another staff member.";
                                }
                            }

                            if ($errorMsg === '') {
                                $hash = password_hash($password, PASSWORD_BCRYPT);
                                $stmt = $db->prepare("INSERT INTO users (username, password_hash, full_name, role) VALUES (?, ?, ?, ?)");
                                if ($stmt->execute([$username, $hash, $fullName, $role])) {
                                    $newStaffId = (int)$db->lastInsertId();
                                    if ($rfidUid !== null) {
                                        $cardIns = $db->prepare("INSERT INTO staff_rfid_cards (user_id, rfid_uid) VALUES (?, ?) ON DUPLICATE KEY UPDATE rfid_uid = VALUES(rfid_uid)");
                                        $cardIns->execute([$newStaffId, $rfidUid]);
                                    }
                                    logAuditEvent(
                                        'STAFF',
                                        'STAFF_CREATE',
                                        sprintf("Created new %s account @%s (%s).", strtoupper($role), $username, $fullName),
                                        'SUCCESS',
                                        "User @{$username}",
                                        ['staff_id' => $newStaffId, 'username' => $username, 'full_name' => $fullName, 'role' => $role, 'rfid_uid' => $rfidUid]
                                    );
                                    $successMsg = "Staff member added successfully.";
                                } else {
                                    $errorMsg = "Failed to add staff member.";
                                }
                            }
                        }
                    }
                } elseif ($action === 'edit') {
                    $id = (int)($_POST['user_id'] ?? 0);
                    $fullName = trim($_POST['full_name'] ?? '');
                    $password = $_POST['password'] ?? '';
                    $role = $_POST['role'] ?? 'cashier';
                    $hasRfidField = array_key_exists('rfid_uid', $_POST);
                    $rfidRaw = trim((string)($_POST['rfid_uid'] ?? ''));
                    $rfidUid = $rfidRaw === '' ? null : normalizeRfidUid($rfidRaw);

                    if (empty($fullName)) {
                        $errorMsg = "Full name is required.";
                    } elseif (!in_array($role, ['admin', 'cashier'])) {
                        $errorMsg = "Invalid role.";
                    } elseif ($id === (int)$_SESSION['user_id'] && $role !== 'admin') {
                        $errorMsg = "You cannot remove administrator privileges from your own account.";
                    } elseif ($hasRfidField && $rfidRaw !== '' && $rfidUid === null) {
                        $errorMsg = "Invalid RFID Card UID format. Use hex bytes like 33 50 70 21.";
                    } elseif ($id > 0) {
                        if ($hasRfidField && $rfidUid !== null) {
                            $rfidCheck = $db->prepare("SELECT user_id FROM staff_rfid_cards WHERE rfid_uid = ? AND user_id <> ?");
                            $rfidCheck->execute([$rfidUid, $id]);
                            if ($rfidCheck->fetch()) {
                                $errorMsg = "That RFID Card UID is already assigned to another staff member.";
                            }
                        }

                        if ($errorMsg === '') {
                            if (!empty($password)) {
                                if (strlen($password) < 8) {
                                    $errorMsg = "Password must be at least 8 characters.";
                                } else {
                                    $hash = password_hash($password, PASSWORD_BCRYPT);
                                    $stmt = $db->prepare("UPDATE users SET full_name = ?, role = ?, password_hash = ? WHERE id = ?");
                                    if ($stmt->execute([$fullName, $role, $hash, $id])) {
                                        if ($hasRfidField) {
                                            if ($rfidUid !== null) {
                                                $cardUp = $db->prepare("INSERT INTO staff_rfid_cards (user_id, rfid_uid) VALUES (?, ?) ON DUPLICATE KEY UPDATE rfid_uid = VALUES(rfid_uid)");
                                                $cardUp->execute([$id, $rfidUid]);
                                            } else {
                                                $cardDel = $db->prepare("DELETE FROM staff_rfid_cards WHERE user_id = ?");
                                                $cardDel->execute([$id]);
                                            }
                                        }
                                        logAuditEvent(
                                            'STAFF',
                                            'STAFF_UPDATE',
                                            sprintf("Updated staff account #%d (%s, role: %s) and reset password.", $id, $fullName, strtoupper($role)),
                                            'WARNING',
                                            "User #{$id}",
                                            ['staff_id' => $id, 'full_name' => $fullName, 'role' => $role, 'password_reset' => true, 'rfid_uid' => $rfidUid]
                                        );
                                        $successMsg = "Staff member updated successfully with new password.";
                                    } else {
                                        $errorMsg = "Failed to update staff member.";
                                    }
                                }
                            } else {
                                $stmt = $db->prepare("UPDATE users SET full_name = ?, role = ? WHERE id = ?");
                                if ($stmt->execute([$fullName, $role, $id])) {
                                    if ($hasRfidField) {
                                        if ($rfidUid !== null) {
                                            $cardUp = $db->prepare("INSERT INTO staff_rfid_cards (user_id, rfid_uid) VALUES (?, ?) ON DUPLICATE KEY UPDATE rfid_uid = VALUES(rfid_uid)");
                                            $cardUp->execute([$id, $rfidUid]);
                                        } else {
                                            $cardDel = $db->prepare("DELETE FROM staff_rfid_cards WHERE user_id = ?");
                                            $cardDel->execute([$id]);
                                        }
                                    }
                                    logAuditEvent(
                                        'STAFF',
                                        'STAFF_UPDATE',
                                        sprintf("Updated staff account #%d (%s, role: %s).", $id, $fullName, strtoupper($role)),
                                        'INFO',
                                        "User #{$id}",
                                        ['staff_id' => $id, 'full_name' => $fullName, 'role' => $role, 'password_reset' => false, 'rfid_uid' => $rfidUid]
                                    );
                                    $successMsg = "Staff member updated successfully.";
                                } else {
                                    $errorMsg = "Failed to update staff member.";
                                }
                            }
                        }
                    } else {
                        $errorMsg = "Invalid user ID.";
                    }
                } elseif ($action === 'toggle_status') {
                    $id = (int)($_POST['user_id'] ?? 0);

                    if ($id === (int)$_SESSION['user_id']) {
                        $errorMsg = "You cannot deactivate your own account.";
                    } elseif ($id > 0) {
                        $stmt = $db->prepare("UPDATE users SET is_active = NOT is_active WHERE id = ?");
                        if ($stmt->execute([$id])) {
                            $stStmt = $db->prepare("SELECT username, full_name, is_active FROM users WHERE id = ?");
                            $stStmt->execute([$id]);
                            $stRow = $stStmt->fetch(PDO::FETCH_ASSOC);
                            $isNowActive = (int)($stRow['is_active'] ?? 0) === 1;
                            $targetUser = (string)($stRow['username'] ?? "user#{$id}");
                            logAuditEvent(
                                'STAFF',
                                'STAFF_TOGGLE_STATUS',
                                sprintf("%s staff account @%s (%s).", $isNowActive ? 'Reactivated' : 'Deactivated', $targetUser, $stRow['full_name'] ?? ''),
                                $isNowActive ? 'SUCCESS' : 'DANGER',
                                "User @{$targetUser}",
                                ['staff_id' => $id, 'username' => $targetUser, 'is_active' => $isNowActive ? 1 : 0]
                            );
                            $successMsg = "Staff status updated successfully.";
                        } else {
                            $errorMsg = "Failed to update staff status.";
                        }
                    } else {
                        $errorMsg = "Invalid user ID.";
                    }
                }
            }
        }

        // Fetch all users with optional bound RFID UID
        $stmt = $db->query("
            SELECT u.*, c.rfid_uid
            FROM users u
            LEFT JOIN staff_rfid_cards c ON c.user_id = u.id
            ORDER BY u.role, u.username
        ");
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $pageTitle = "Manage Staff - Nature's Touch";
        View::render('admin/manage_staff', get_defined_vars());
    }

    public function updateProfileApi(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        sendSecurityHeaders();
        initSession();

        // Rate limiting: 25 attempts per minute per IP
        checkRateLimit('api_update_profile', 25, 60);

        // Authentication requirement (live DB role & active check)
        $liveUser = requireApiAuth(['admin', 'cashier']);
        $userId = (int)$liveUser['id'];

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
    }
}
