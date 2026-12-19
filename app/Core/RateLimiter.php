<?php
declare(strict_types=1);

class RateLimiter {
    private static string $dataDir;
    private static ?self $instance = null;

    private function __construct() {
        $envDir = getenv('NT_RATE_LIMIT_DIR');
        $tempDir = (is_string($envDir) && trim($envDir) !== '')
            ? trim($envDir)
            : (sys_get_temp_dir() . '/natures_touch_ratelimit');
        if (!@is_dir($tempDir)) {
            @mkdir($tempDir, 0755, true);
        }
        if (@is_writable($tempDir)) {
            self::$dataDir = $tempDir;
        } else {
            $fallback = (defined('NT_ROOT') ? NT_ROOT : dirname(__DIR__, 2)) . '/storage/ratelimit';
            if (!is_dir($fallback)) {
                @mkdir($fallback, 0755, true);
            }
            self::$dataDir = $fallback;
        }
    }

    public static function getInstance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function getClientKey(): string {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $trustedProxies = getenv('TRUSTED_PROXIES') ?: ($_ENV['TRUSTED_PROXIES'] ?? '');
        if ($trustedProxies !== '' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $trustedList = array_map('trim', explode(',', $trustedProxies));
            if (in_array($ip, $trustedList, true)) {
                $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
                $candidate = trim($ips[0]);
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    $ip = $candidate;
                }
            }
        }
        return hash('sha256', $ip);
    }

    private function getFilename(string $key): string {
        return self::$dataDir . '/' . hash('sha256', $key) . '.json';
    }

    private function cleanup(): void {
        $now = time();
        foreach (glob(self::$dataDir . '/*.json') as $file) {
            $data = json_decode(@file_get_contents($file), true);
            if (is_array($data) && isset($data['expires']) && $data['expires'] < $now) {
                @unlink($file);
            }
        }
    }

    private function maybeCleanup(): void {
        if (mt_rand(1, 100) === 1) {
            $this->cleanup();
        }
    }

    public function checkAndHit(string $action, int $maxAttempts, int $windowSeconds = 60): bool {
        $this->maybeCleanup();
        $client = $this->getClientKey();
        $key = $action . ':' . $client;
        $filename = $this->getFilename($key);

        $now = time();
        $attempts = 0;
        $windowStart = $now;

        if (file_exists($filename)) {
            $existing = json_decode(@file_get_contents($filename), true);
            if (is_array($existing) && isset($existing['window_start']) && ($now - $existing['window_start']) < $windowSeconds) {
                $attempts = $existing['attempts'] ?? 0;
                $windowStart = $existing['window_start'];
            }
        }

        if ($attempts >= $maxAttempts) {
            return false;
        }

        $attempts++;
        $data = [
            'attempts' => $attempts,
            'window_start' => $windowStart,
            'expires' => $windowStart + $windowSeconds
        ];
        @file_put_contents($filename, json_encode($data), LOCK_EX);
        return true;
    }

    public function getRetryAfter(string $action, int $maxAttempts, int $windowSeconds = 60): int {
        $this->maybeCleanup();
        $client = $this->getClientKey();
        $key = $action . ':' . $client;
        $filename = $this->getFilename($key);

        if (!file_exists($filename)) {
            return 0;
        }

        $data = json_decode(@file_get_contents($filename), true);
        if (!is_array($data) || !isset($data['window_start'])) {
            return 0;
        }

        $remaining = ($data['window_start'] + $windowSeconds) - time();
        return $remaining > 0 ? $remaining : 0;
    }

    public function isRateLimited(string $action, int $maxAttempts = 100, int $windowSeconds = 60): bool {
        $this->maybeCleanup();
        $client = $this->getClientKey();
        $key = $action . ':' . $client;
        $filename = $this->getFilename($key);

        if (!file_exists($filename)) {
            return false;
        }

        $existing = json_decode(@file_get_contents($filename), true);
        if (!is_array($existing) || !isset($existing['window_start']) || (time() - $existing['window_start']) >= $windowSeconds) {
            return false;
        }

        return ($existing['attempts'] ?? 0) >= $maxAttempts;
    }

    public function hit(string $action, int $maxAttempts = 100, int $windowSeconds = 60): bool {
        return $this->checkAndHit($action, $maxAttempts, $windowSeconds);
    }

    public function reset(string $action): void {
        $client = $this->getClientKey();
        $key = $action . ':' . $client;
        $filename = $this->getFilename($key);
        @unlink($filename);
    }
}

function checkRateLimit(string $action, int $maxAttempts, int $windowSeconds = 60): void {
    $limiter = RateLimiter::getInstance();
    if (!$limiter->checkAndHit($action, $maxAttempts, $windowSeconds)) {
        $retryAfter = $limiter->getRetryAfter($action, $maxAttempts, $windowSeconds);
        http_response_code(429);
        header('Retry-After: ' . max(1, $retryAfter));
        header('Content-Type: application/json');
        echo json_encode([
            'error' => 'Rate limit exceeded',
            'message' => 'Too many requests. Please try again later.',
            'retry_after' => max(1, $retryAfter)
        ]);
        exit;
    }
}
