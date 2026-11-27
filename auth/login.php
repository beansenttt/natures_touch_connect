<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();

// Redirect if already logged in (unless switching accounts or handling error)
if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true && !isset($_GET['error']) && !isset($_GET['switch'])) {
    if ($_SESSION['role'] === 'admin') {
        header("Location: " . getBasePath() . "/admin/dashboard.php");
        exit;
    } else {
        header("Location: " . getBasePath() . "/pos/terminal.php");
        exit;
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
require_once __DIR__ . '/../includes/header.php';
?>
<style>
    body {
        background: url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" width="100%" height="100%"><rect width="100%" height="100%" fill="%23FAF8F5"/><circle cx="10%" cy="90%" r="20%" fill="%2387A96B" opacity="0.2"/><circle cx="90%" cy="10%" r="30%" fill="%232D5A27" opacity="0.1"/></svg>') no-repeat center center fixed;
        background-size: cover;
        min-height: 100vh;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    .login-container {
        width: 100%;
        max-width: 450px;
        padding: 15px;
    }
    .login-card {
        background: var(--nt-white);
        border: none;
        border-radius: 16px;
        box-shadow: 0 10px 30px rgba(45, 90, 39, 0.1);
        padding: 40px;
        text-align: center;
    }
    .login-card .bi-leaf {
        font-size: 3rem;
        color: var(--nt-primary);
        margin-bottom: 15px;
        display: inline-block;
    }
    .login-card h2 {
        color: var(--nt-dark);
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
        font-weight: 700;
        margin-bottom: 5px;
    }
    .login-logo-img {
        width: 90px;
        height: 90px;
        border-radius: 50%;
        object-fit: cover;
        border: 3px solid var(--nt-secondary);
        box-shadow: 0 6px 18px rgba(45, 90, 39, 0.2);
        background: #ffffff;
    }
    .login-card p {
        color: var(--nt-slate);
        margin-bottom: 25px;
        font-size: 0.9rem;
    }
    .input-group-text {
        background: transparent;
        border-right: none;
        color: var(--nt-secondary);
    }
    .form-control {
        border-left: none;
    }
    .form-control:focus {
        box-shadow: none;
        border-color: #dee2e6;
    }
    .input-group:focus-within {
        box-shadow: 0 0 0 0.25rem rgba(45, 90, 39, 0.25);
        border-radius: 0.375rem;
    }
    .btn-garden {
        background-color: var(--nt-primary);
        color: white;
        border: none;
        padding: 12px;
        font-weight: 600;
        border-radius: 8px;
        transition: background-color 0.3s;
    }
    .btn-garden:hover {
        background-color: var(--nt-dark);
        color: white;
    }
</style>

<div class="login-container">
    <div class="login-card">
        <img src="<?= sanitize($basePath) ?>/assets/images/logo.png" alt="Nature's Touch" width="90" height="90" class="login-logo-img mb-3" style="width: 90px !important; height: 90px !important; max-width: 90px !important; max-height: 90px !important; border-radius: 50% !important; object-fit: cover !important;">
        <h2>Staff Portal</h2>
        <p>Nature's Touch Garden Food &amp; Cafe</p>

        <?php if (!empty($_SESSION['logged_in'])): ?>
            <div class="alert alert-info py-2 small mb-3 text-start">
                <i class="bi bi-info-circle me-1"></i> Currently signed in as <strong><?= sanitize($_SESSION['username'] ?? '') ?></strong> (<?= sanitize($_SESSION['role'] ?? '') ?>).
                <div class="mt-1">
                    <a href="<?= sanitize($basePath) ?>/auth/logout.php" class="btn btn-sm btn-outline-danger py-0 px-2">Sign Out</a>
                    <span class="text-muted ms-1">or log in below to switch</span>
                </div>
            </div>
        <?php endif; ?>

        <form action="<?= sanitize($basePath) ?>/auth/login.php" method="POST">
            <?= csrfInputField() ?>
            
            <div class="input-group mb-3">
                <span class="input-group-text"><i class="bi bi-person"></i></span>
                <input type="text" class="form-control" name="username" placeholder="Username (e.g. admin)" required autofocus>
            </div>
            
            <div class="input-group mb-3">
                <span class="input-group-text"><i class="bi bi-lock"></i></span>
                <input type="password" class="form-control" name="password" placeholder="Password" required>
            </div>
            
            <button type="submit" class="btn btn-garden w-100 mb-3">Sign In</button>

            <div class="p-2 mb-3 rounded bg-light border text-start small text-muted">
                <div class="fw-bold text-dark mb-1"><i class="bi bi-key-fill text-nt-primary me-1"></i>Staff Credentials:</div>
                <div>&bull; <strong>Admin:</strong> <code>admin</code> &bull; Pass: <code>admin123</code></div>
                <div>&bull; <strong>Cashier:</strong> <code>cashier1</code> &bull; Pass: <code>cashier123</code></div>
            </div>

            <a href="<?= sanitize($basePath) ?>/public/index.php" class="text-decoration-none" style="color: var(--nt-secondary);">
                <i class="bi bi-arrow-left"></i> Back to Home
            </a>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<?php if ($error): ?>
<script>
    Swal.fire({
        icon: 'error',
        title: 'Login Failed',
        text: <?= json_encode($error) ?>,
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 3000,
        timerProgressBar: true
    });
</script>
<?php endif; ?>
<?php if (isset($_GET['logged_out'])): ?>
<script>
    Swal.fire({
        icon: 'success',
        title: 'Logged Out',
        text: 'You have been successfully logged out.',
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 3000,
        timerProgressBar: true
    });
</script>
<?php endif; ?>
<?php if (isset($_GET['error']) && $_GET['error'] === 'unauthorized'): ?>
<script>
    Swal.fire({
        icon: 'warning',
        title: 'Access Denied',
        text: 'Please log in to access that page.',
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 4000,
        timerProgressBar: true
    });
</script>
<?php endif; ?>
<?php if (isset($_GET['error']) && $_GET['error'] === 'forbidden'): ?>
<script>
    Swal.fire({
        icon: 'error',
        title: 'Access Forbidden',
        text: 'You do not have permission to access that page.',
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 4000,
        timerProgressBar: true
    });
</script>
<?php endif; ?>
<?php if (isset($_GET['error']) && $_GET['error'] === 'deactivated'): ?>
<script>
    Swal.fire({
        icon: 'error',
        title: 'Account Deactivated',
        text: 'Your account has been deactivated. Please contact an administrator.',
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 4000,
        timerProgressBar: true
    });
</script>
<?php endif; ?>
</body>
</html>
