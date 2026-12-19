<?php declare(strict_types=1);

/**
 * MVC Controller: Staff & Administrator Authentication (Login & Logout)
 */
class AuthController
{
    public function login(): void
    {
        sendSecurityHeaders();
        initSession();

        // Redirect if already logged in (verifying live DB status & role first)
        if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
            $liveSessionUser = syncAuthenticatedUser();
            if ($liveSessionUser !== null && !isset($_GET['error']) && !isset($_GET['switch'])) {
                if ($liveSessionUser['role'] === 'admin') {
                    header("Location: " . getBasePath() . "/admin/dashboard.php");
                    exit;
                } else {
                    header("Location: " . getBasePath() . "/pos/terminal.php");
                    exit;
                }
            }
        }

        $error = null;

        if (isLoginLockedOut()) {
            $remaining = getLoginLockoutRemaining();
            $mins = floor($remaining / 60);
            $secs = $remaining % 60;
            $error = sprintf("Too many failed login attempts. Please wait %d minutes %d seconds before trying again.", $mins, $secs);
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $token = $_POST['csrf_token'] ?? '';
            if (!validateCsrfToken($token)) {
                $error = "Invalid security token. Please try again.";
            } else {
                $username = trim($_POST['username'] ?? '');
                $password = (string)($_POST['password'] ?? '');

                if ($username === '' || $password === '') {
                    $error = "Please enter both username and password.";
                } elseif (!validateUsername($username) || !validatePassword($password)) {
                    recordLoginFailure();
                    $lockedNow = isLoginLockedOut();
                    logAuditEvent(
                        'SECURITY',
                        $lockedNow ? 'LOGIN_LOCKOUT' : 'LOGIN_FAILED',
                        $lockedNow
                            ? "Rate-limit lockout triggered after repeated failed sign-in attempts for '{$username}'."
                            : "Failed sign-in attempt (invalid credential format) for '{$username}'.",
                        $lockedNow ? 'DANGER' : 'WARNING',
                        $username !== '' ? "User @{$username}" : 'Unknown User',
                        ['attempted_username' => $username, 'locked_out' => $lockedNow],
                        ['user_id' => null, 'username' => $username ?: 'guest', 'full_name' => 'Unauthenticated Visitor', 'role' => 'guest']
                    );
                    $error = "Invalid username or password.";
                } else {
                    $db = Database::getInstance();
                    $stmt = $db->prepare("SELECT id, username, password_hash, full_name, role FROM users WHERE LOWER(username) = LOWER(?) AND is_active = 1");
                    $stmt->execute([$username]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);

                    $authenticated = false;
                    if ($user && password_verify($password, $user['password_hash'])) {
                        $authenticated = true;
                    }

                    if ($user && $authenticated) {
                        resetLoginAttempts();
                        session_regenerate_id(true);
                        $_SESSION['user_id'] = (int)$user['id'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['full_name'] = $user['full_name'];
                        $_SESSION['role'] = $user['role'];
                        $_SESSION['logged_in'] = true;

                        $updateStmt = $db->prepare("UPDATE users SET last_login = CURRENT_TIMESTAMP WHERE id = ?");
                        $updateStmt->execute([$user['id']]);

                        logAuditEvent(
                            'AUTH',
                            'LOGIN_SUCCESS',
                            sprintf("User @%s (%s) signed in to the %s.", $user['username'], $user['full_name'], $user['role'] === 'admin' ? 'Admin Suite' : 'POS Cashier Portal'),
                            'SUCCESS',
                            'User @' . $user['username'],
                            ['user_id' => (int)$user['id'], 'role' => $user['role']]
                        );

                        if ($user['role'] === 'admin') {
                            header("Location: " . getBasePath() . "/admin/dashboard.php");
                        } else {
                            header("Location: " . getBasePath() . "/pos/terminal.php");
                        }
                        exit;
                    } else {
                        recordLoginFailure();
                        $lockedNow = isLoginLockedOut();
                        logAuditEvent(
                            'SECURITY',
                            $lockedNow ? 'LOGIN_LOCKOUT' : 'LOGIN_FAILED',
                            $lockedNow
                                ? "Rate-limit lockout triggered after repeated failed sign-in attempts for '{$username}'."
                                : "Failed sign-in attempt (invalid password or inactive account) for '{$username}'.",
                            $lockedNow ? 'DANGER' : 'WARNING',
                            $username !== '' ? "User @{$username}" : 'Unknown User',
                            ['attempted_username' => $username, 'locked_out' => $lockedNow],
                            ['user_id' => null, 'username' => $username ?: 'guest', 'full_name' => 'Unauthenticated Visitor', 'role' => 'guest']
                        );
                        $error = "Invalid username or password.";
                    }
                }
            }
        }

        $pageTitle = 'Staff Login - Nature\'s Touch';
        View::render('auth/login', get_defined_vars());
    }

    public function logout(): void
    {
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
    }
}
