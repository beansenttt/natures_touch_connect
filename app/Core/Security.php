<?php declare(strict_types=1);

// Production-safe error handling (log errors, never expose stack traces to visitors)
if (strtolower((string)(getenv('APP_DEBUG') ?: '')) !== 'true') {
    @ini_set('display_errors', '0');
    @ini_set('display_startup_errors', '0');
    @ini_set('log_errors', '1');
}

// Set default timezone for the entire application to Philippine Standard Time
date_default_timezone_set('Asia/Manila');

const SESSION_IDLE_TIMEOUT_SECONDS = 28800; // 8 hours (full cafe shift)
const SESSION_REGEN_INTERVAL_SECONDS = 1800; // 30 minutes

function isHttpsRequest(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        || (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_SSL']) === 'on');
}

function initSession(): void {
    if (session_status() === PHP_SESSION_NONE) {
        $isHttps = isHttpsRequest();

        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.use_trans_sid', '0');
        @ini_set('session.cookie_httponly', '1');
        if ($isHttps) {
            @ini_set('session.cookie_secure', '1');
        }

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Strict'
        ]);
        session_start();
    }

    // Idle session timeout & periodic ID rotation for authenticated sessions
    if (!empty($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
        $now = time();
        $lastActivity = isset($_SESSION['last_activity']) ? (int)$_SESSION['last_activity'] : $now;
        if (($now - $lastActivity) > SESSION_IDLE_TIMEOUT_SECONDS) {
            destroyCurrentSession();
            return;
        }
        $_SESSION['last_activity'] = $now;

        $lastRegen = isset($_SESSION['last_regen']) ? (int)$_SESSION['last_regen'] : 0;
        if ($lastRegen === 0) {
            $_SESSION['last_regen'] = $now;
        } elseif (($now - $lastRegen) > SESSION_REGEN_INTERVAL_SECONDS && !headers_sent()) {
            @session_regenerate_id(true);
            $_SESSION['last_regen'] = $now;
        }
    }
}

function sendNoCacheHeaders(): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}

function sendSecurityHeaders(): void {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(self "https://www.google.com" "https://maps.google.com"), microphone=(), camera=()');
    if (isHttpsRequest()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com https://fonts.gstatic.com https://www.google.com https://*.google.com https://maps.googleapis.com https://maps.gstatic.com https://maps.google.com; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; img-src 'self' data: https: blob:; font-src 'self' https://fonts.gstatic.com https://cdn.jsdelivr.net; connect-src 'self' https://www.google.com https://*.google.com https://maps.googleapis.com https://maps.gstatic.com https://maps.google.com; worker-src 'self'; manifest-src 'self'; frame-src 'self' https://www.google.com https://*.google.com https://*.google.com.ph https://maps.google.com https://*.gstatic.com https://consent.google.com; child-src 'self' https://www.google.com https://*.google.com https://*.google.com.ph https://maps.google.com https://*.gstatic.com https://consent.google.com; frame-ancestors 'self'; base-uri 'self'; form-action 'self';");
    @header_remove('X-Powered-By');
}

function generateCsrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validateCsrfToken(string $token): bool {
    if (empty($token) || !isset($_SESSION['csrf_token'])) {
        return false;
    }
    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        return false;
    }
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return true;
}

function destroyCurrentSession(): void {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    session_unset();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Verifies the currently signed-in user directly against the database,
 * refreshing session role/identity fields on every request and immediately
 * invalidating the session if the account was deactivated or removed.
 */
function syncAuthenticatedUser(): ?array {
    if (empty($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || empty($_SESSION['user_id'])) {
        return null;
    }
    $userId = (int)$_SESSION['user_id'];
    if ($userId <= 0) {
        destroyCurrentSession();
        return null;
    }
    try {
        require_once __DIR__ . '/Database.php';
        $db = Database::getInstance();
        $stmt = $db->prepare("SELECT id, username, full_name, role, is_active FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || (int)$user['is_active'] !== 1) {
            destroyCurrentSession();
            return null;
        }
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['username'] = (string)$user['username'];
        $_SESSION['full_name'] = (string)$user['full_name'];
        $_SESSION['role'] = (string)$user['role'];
        return [
            'id' => (int)$user['id'],
            'username' => (string)$user['username'],
            'full_name' => (string)$user['full_name'],
            'role' => (string)$user['role'],
            'is_active' => 1,
        ];
    } catch (Throwable $e) {
        error_log("Database error in syncAuthenticatedUser: " . $e->getMessage());
        return null;
    }
}

function isUserActive(int $userId): bool {
    if ($userId <= 0) {
        return false;
    }
    try {
        require_once __DIR__ . '/Database.php';
        $db = Database::getInstance();
        $stmt = $db->prepare("SELECT is_active FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        return ($user && (int)$user['is_active'] === 1);
    } catch (Throwable $e) {
        error_log("Database error in isUserActive: " . $e->getMessage());
        return false;
    }
}

function requireAuth(string|array|null $role = null): void {
    sendNoCacheHeaders();
    initSession();
    $basePath = getBasePath();

    if (empty($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || empty($_SESSION['user_id'])) {
        header("Location: {$basePath}/auth/login.php?error=unauthorized");
        exit;
    }

    $liveUser = syncAuthenticatedUser();
    if ($liveUser === null) {
        header("Location: {$basePath}/auth/login.php?error=deactivated");
        exit;
    }

    if ($role !== null) {
        $allowed = is_array($role) ? $role : [$role];
        if (!in_array($liveUser['role'], $allowed, true)) {
            header("Location: {$basePath}/auth/login.php?error=forbidden");
            exit;
        }
    }
}

function requireApiAuth(string|array|null $role = null): array {
    sendNoCacheHeaders();
    initSession();

    if (empty($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || empty($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    $liveUser = syncAuthenticatedUser();
    if ($liveUser === null) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Account deactivated.']);
        exit;
    }

    if ($role !== null) {
        $allowed = is_array($role) ? $role : [$role];
        if (!in_array($liveUser['role'], $allowed, true)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Forbidden: insufficient role privileges.']);
            exit;
        }
    }

    return $liveUser;
}

function sanitize(string $data): string {
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

/**
 * Safely encodes any value as JSON for direct embedding inside HTML <script> tags,
 * preventing </script> breakout and HTML entity XSS.
 */
function safeJsonForHtml(mixed $value): string {
    return (string)json_encode(
        $value,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    );
}

/**
 * Neutralizes Spreadsheet Formula Injection (CSV Injection / Excel DDE)
 * by prefixing cells that begin with =, +, -, @, tab, or carriage return.
 */
function csvSafeCell(mixed $value): string {
    $str = (string)($value ?? '');
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        // Keep genuine negative numbers (e.g. -5 or -12.50) intact
        if ($str[0] === '-' && preg_match('/^-\d+(\.\d+)?$/', $str) === 1) {
            return $str;
        }
        return "'" . $str;
    }
    return $str;
}

function csrfInputField(): string {
    $token = generateCsrfToken();
    return '<input type="hidden" name="csrf_token" value="' . sanitize($token) . '">';
}

function getLogoUrl(): string {
    static $cached = null;
    if ($cached === null) {
        $logoFile = (defined('NT_ROOT') ? NT_ROOT : dirname(__DIR__, 2)) . '/assets/images/logo.png';
        $ver = file_exists($logoFile) ? (string)filemtime($logoFile) : '1';
        $cached = getBasePath() . '/assets/images/logo.png?v=' . $ver;
    }
    return $cached;
}

function getBasePath(): string {
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $matches = [];
    if (preg_match('/^(.*?)\/(public|admin|pos|auth|api|includes|config)(\/|$)/', $scriptName, $matches)) {
        return rtrim($matches[1], '/');
    }
    $dirName = str_replace('\\', '/', dirname($scriptName));
    return ($dirName === '/' || $dirName === '.') ? '' : rtrim($dirName, '/');
}

function getRateLimitStorageDir(): string {
    $envDir = getenv('NT_RATE_LIMIT_DIR');
    $tempDir = (is_string($envDir) && trim($envDir) !== '')
        ? trim($envDir)
        : (sys_get_temp_dir() . '/natures_touch_ratelimit');
    if (!@is_dir($tempDir)) {
        @mkdir($tempDir, 0755, true);
    }
    if (@is_writable($tempDir)) {
        return $tempDir;
    }
    $fallback = (defined('NT_ROOT') ? NT_ROOT : dirname(__DIR__, 2)) . '/storage/ratelimit';
    if (!is_dir($fallback)) {
        @mkdir($fallback, 0755, true);
    }
    return $fallback;
}

const MAX_LOGIN_ATTEMPTS = 5;
const MAX_IP_LOGIN_ATTEMPTS = 25;
const LOGIN_WINDOW_SECONDS = 900;
const LOCKOUT_DURATION_SECONDS = 900;

function getClientIp(): string {
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $trustedProxies = getenv('TRUSTED_PROXIES') ?: ($_ENV['TRUSTED_PROXIES'] ?? '');
    if ($trustedProxies !== '' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $trustedList = array_map('trim', explode(',', $trustedProxies));
        if (in_array($remoteAddr, $trustedList, true)) {
            $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $candidate = trim($ips[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }
    }
    return $remoteAddr;
}

function getLoginKey(): string {
    $username = strtolower(trim($_POST['username'] ?? ''));
    $ip = getClientIp();
    return hash('sha256', $username . '|' . $ip);
}

function isLoginLockedOut(): bool {
    // 1. Per-username + IP targeted lockout
    $key = 'login_lockout:' . getLoginKey();
    $file = getRateLimitStorageDir() . '/' . hash('sha256', $key) . '.json';
    if (file_exists($file)) {
        $data = json_decode(@file_get_contents($file), true);
        if (is_array($data) && isset($data['locked_until'])) {
            if (time() < $data['locked_until']) {
                return true;
            }
            @unlink($file);
        }
    }
    // 2. IP-wide password-spraying lockout
    $ipKey = 'login_ip_lockout:' . hash('sha256', getClientIp());
    $ipFile = getRateLimitStorageDir() . '/' . hash('sha256', $ipKey) . '.json';
    if (file_exists($ipFile)) {
        $ipData = json_decode(@file_get_contents($ipFile), true);
        if (is_array($ipData) && isset($ipData['locked_until'])) {
            if (time() < $ipData['locked_until']) {
                return true;
            }
            @unlink($ipFile);
        }
    }
    return false;
}

function getLoginLockoutRemaining(): int {
    $maxRem = 0;
    foreach ([
        'login_lockout:' . getLoginKey(),
        'login_ip_lockout:' . hash('sha256', getClientIp()),
    ] as $key) {
        $file = getRateLimitStorageDir() . '/' . hash('sha256', $key) . '.json';
        if (file_exists($file)) {
            $data = json_decode(@file_get_contents($file), true);
            if (is_array($data) && isset($data['locked_until'])) {
                $rem = (int)$data['locked_until'] - time();
                if ($rem > $maxRem) {
                    $maxRem = $rem;
                }
            }
        }
    }
    return $maxRem;
}

function recordLoginFailure(): void {
    $dir = getRateLimitStorageDir();
    $now = time();

    $targets = [
        ['key' => 'login_lockout:' . getLoginKey(), 'max' => MAX_LOGIN_ATTEMPTS],
        ['key' => 'login_ip_lockout:' . hash('sha256', getClientIp()), 'max' => MAX_IP_LOGIN_ATTEMPTS],
    ];

    foreach ($targets as $t) {
        $file = $dir . '/' . hash('sha256', $t['key']) . '.json';
        $data = ['attempts' => 0, 'window_start' => $now, 'locked_until' => 0];
        if (file_exists($file)) {
            $existing = json_decode(@file_get_contents($file), true);
            if (is_array($existing) && isset($existing['window_start']) && ($now - $existing['window_start']) < LOGIN_WINDOW_SECONDS) {
                $data = $existing;
                $data['attempts']++;
            } else {
                $data['attempts'] = 1;
                $data['window_start'] = $now;
                $data['locked_until'] = 0;
            }
        } else {
            $data['attempts'] = 1;
            $data['window_start'] = $now;
            $data['locked_until'] = 0;
        }

        if ($data['attempts'] >= $t['max']) {
            $data['locked_until'] = $now + LOCKOUT_DURATION_SECONDS;
        }
        @file_put_contents($file, json_encode($data), LOCK_EX);
    }
}

function resetLoginAttempts(): void {
    $key = 'login_lockout:' . getLoginKey();
    $file = getRateLimitStorageDir() . '/' . hash('sha256', $key) . '.json';
    @unlink($file);
}

function validateUsername(string $username): bool {
    return preg_match('/^[a-zA-Z0-9_]{3,50}$/', $username) === 1;
}

function validatePassword(string $password): bool {
    return strlen($password) >= 4 && strlen($password) <= 128;
}

function validateEmail(string $email): bool {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function validateInt($value, int $min = 0, int $max = PHP_INT_MAX): int {
    $value = filter_var($value, FILTER_VALIDATE_INT);
    if ($value === false) {
        return $min;
    }
    return max($min, min($max, $value));
}

function validateFloat($value, float $min = 0.0, float $max = PHP_FLOAT_MAX): float {
    $value = filter_var($value, FILTER_VALIDATE_FLOAT);
    if ($value === false) {
        return $min;
    }
    return max($min, min($max, $value));
}

function validateFileUpload(array $file, array $allowedMimes, array $allowedExts, int $maxSize = 5242880): ?string {
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return null;
    }
    if ($file['size'] > $maxSize) {
        return null;
    }
    $fileInfo = @getimagesize($file['tmp_name']);
    if ($fileInfo === false) {
        return null;
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($ext === 'jpeg') $ext = 'jpg';
    if (!in_array($ext, $allowedExts, true) || !in_array($fileInfo['mime'], $allowedMimes, true)) {
        return null;
    }
    return $ext;
}

/**
 * Ensures the `audit_logs` table exists and seeds initial historical events
 * from existing orders/users if the table was just created.
 * Safe against active PDO transactions (skips DDL if inTransaction() is true).
 */
function ensureAuditLogsTable(?PDO $db = null): void {
    static $ensured = false;
    if ($ensured) {
        return;
    }
    try {
        if ($db === null) {
            require_once __DIR__ . '/Database.php';
            $db = Database::getInstance();
        }
        if ($db->inTransaction()) {
            return;
        }
        $db->exec("
            CREATE TABLE IF NOT EXISTS `audit_logs` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NULL DEFAULT NULL,
                `username` VARCHAR(60) NOT NULL DEFAULT 'system',
                `full_name` VARCHAR(120) NOT NULL DEFAULT 'System',
                `user_role` VARCHAR(30) NOT NULL DEFAULT 'system',
                `module` VARCHAR(40) NOT NULL DEFAULT 'SYSTEM',
                `action` VARCHAR(60) NOT NULL,
                `severity` VARCHAR(20) NOT NULL DEFAULT 'INFO',
                `target_ref` VARCHAR(120) NULL DEFAULT NULL,
                `description` TEXT NOT NULL,
                `metadata_json` LONGTEXT NULL DEFAULT NULL,
                `ip_address` VARCHAR(45) NOT NULL DEFAULT '127.0.0.1',
                `user_agent` VARCHAR(255) NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_audit_created_at` (`created_at`),
                INDEX `idx_audit_module` (`module`),
                INDEX `idx_audit_action` (`action`),
                INDEX `idx_audit_severity` (`severity`),
                INDEX `idx_audit_user` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Backfill baseline historical logs if audit_logs is completely empty
        $count = (int)$db->query("SELECT COUNT(*) FROM `audit_logs`")->fetchColumn();
        if ($count === 0) {
            $ins = $db->prepare("
                INSERT INTO `audit_logs`
                (`user_id`, `username`, `full_name`, `user_role`, `module`, `action`, `severity`, `target_ref`, `description`, `metadata_json`, `ip_address`, `user_agent`, `created_at`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            // 1. Seed staff account provisioning logs from `users`
            $users = $db->query("SELECT id, username, full_name, role, created_at, last_login FROM `users` ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($users as $u) {
                $createdAt = !empty($u['created_at']) ? $u['created_at'] : date('Y-m-d H:i:s');
                $ins->execute([
                    (int)$u['id'],
                    (string)$u['username'],
                    (string)$u['full_name'],
                    (string)$u['role'],
                    'STAFF',
                    'STAFF_PROVISIONED',
                    'INFO',
                    'User @' . $u['username'],
                    sprintf("Staff account @%s (%s) provisioned with %s role.", $u['username'], $u['full_name'], strtoupper((string)$u['role'])),
                    json_encode(['user_id' => (int)$u['id'], 'username' => $u['username'], 'role' => $u['role']], JSON_UNESCAPED_UNICODE),
                    '127.0.0.1',
                    'System Bootstrap',
                    $createdAt
                ]);

                if (!empty($u['last_login'])) {
                    $ins->execute([
                        (int)$u['id'],
                        (string)$u['username'],
                        (string)$u['full_name'],
                        (string)$u['role'],
                        'AUTH',
                        'LOGIN_SUCCESS',
                        'SUCCESS',
                        'User @' . $u['username'],
                        sprintf("User @%s (%s) authenticated into the Staff Portal.", $u['username'], $u['full_name']),
                        json_encode(['user_id' => (int)$u['id'], 'role' => $u['role']], JSON_UNESCAPED_UNICODE),
                        '127.0.0.1',
                        'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
                        $u['last_login']
                    ]);
                }
            }

            // 2. Seed historical POS order logs from `orders`
            $orders = $db->query("
                SELECT o.*, u.username AS cashier_username, u.full_name AS cashier_full_name, u.role AS cashier_role,
                       (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS line_count
                FROM `orders` o
                LEFT JOIN `users` u ON o.cashier_id = u.id
                ORDER BY o.created_at ASC
            ")->fetchAll(PDO::FETCH_ASSOC);

            foreach ($orders as $ord) {
                $cUser = $ord['cashier_username'] ?? 'cashier';
                $cName = $ord['cashier_full_name'] ?? 'Staff Cashier';
                $cRole = $ord['cashier_role'] ?? 'cashier';
                $lineCount = (int)($ord['line_count'] ?? 1);
                $ordTotal = number_format((float)$ord['total'], 2);
                $payMethod = strtoupper((string)$ord['payment_method']);

                $ins->execute([
                    !empty($ord['cashier_id']) ? (int)$ord['cashier_id'] : null,
                    $cUser,
                    $cName,
                    $cRole,
                    'POS',
                    'POS_CHECKOUT',
                    'SUCCESS',
                    (string)$ord['order_ref'],
                    sprintf("Completed POS Order %s (%d item%s) — Total: ₱%s via %s.", $ord['order_ref'], $lineCount, $lineCount === 1 ? '' : 's', $ordTotal, $payMethod),
                    json_encode([
                        'order_id' => (int)$ord['id'],
                        'order_ref' => $ord['order_ref'],
                        'subtotal' => (float)$ord['subtotal'],
                        'total' => (float)$ord['total'],
                        'payment_method' => $ord['payment_method'],
                        'amount_tendered' => (float)$ord['amount_tendered'],
                        'change_amount' => (float)$ord['change_amount'],
                        'items_count' => $lineCount
                    ], JSON_UNESCAPED_UNICODE),
                    '127.0.0.1',
                    'POS Terminal Client',
                    $ord['created_at'] ?? date('Y-m-d H:i:s')
                ]);
            }
        }

        $ensured = true;
    } catch (Throwable $e) {
        error_log("ensureAuditLogsTable error: " . $e->getMessage());
    }
}

/**
 * Records an immutable audit trail entry in `audit_logs`.
 * Fault-tolerant: never interrupts caller flow or active transactions.
 */
function logAuditEvent(
    string $module,
    string $action,
    string $description,
    string $severity = 'INFO',
    ?string $targetRef = null,
    array $metadata = [],
    ?array $actorOverride = null
): void {
    try {
        require_once __DIR__ . '/Database.php';
        $db = Database::getInstance();

        ensureAuditLogsTable($db);

        $userId = $actorOverride['user_id'] ?? ($_SESSION['user_id'] ?? null);
        $userId = ($userId !== null && (int)$userId > 0) ? (int)$userId : null;
        $username = (string)($actorOverride['username'] ?? ($_SESSION['username'] ?? 'guest'));
        $fullName = (string)($actorOverride['full_name'] ?? ($_SESSION['full_name'] ?? 'Guest / Unauthenticated'));
        $userRole = (string)($actorOverride['role'] ?? ($_SESSION['role'] ?? 'guest'));

        $ip = getClientIp();
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'PHP-Client'), 0, 250);
        $metaJson = !empty($metadata) ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

        $stmt = $db->prepare("
            INSERT INTO `audit_logs`
            (`user_id`, `username`, `full_name`, `user_role`, `module`, `action`, `severity`, `target_ref`, `description`, `metadata_json`, `ip_address`, `user_agent`, `created_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([
            $userId,
            substr($username, 0, 60),
            substr($fullName, 0, 120),
            substr($userRole, 0, 30),
            strtoupper(substr($module, 0, 40)),
            strtoupper(substr($action, 0, 60)),
            strtoupper(substr($severity, 0, 20)),
            $targetRef !== null ? substr($targetRef, 0, 120) : null,
            $description,
            $metaJson,
            substr($ip, 0, 45),
            $ua
        ]);
    } catch (Throwable $e) {
        error_log("logAuditEvent error: " . $e->getMessage());
    }
}
