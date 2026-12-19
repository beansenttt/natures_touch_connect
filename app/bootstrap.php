<?php declare(strict_types=1);

/**
 * Nature's Touch Connect — Central MVC Application Bootstrap
 *
 * Defines project path constants, loads Core services (Database, Security,
 * RateLimiter, View), and registers autoloading for app/Controllers and app/Models.
 */

if (!defined('NT_ROOT')) {
    define('NT_ROOT', dirname(__DIR__));
}
if (!defined('NT_APP_DIR')) {
    define('NT_APP_DIR', __DIR__);
}

require_once NT_APP_DIR . '/Core/Database.php';
require_once NT_APP_DIR . '/Core/Security.php';
require_once NT_APP_DIR . '/Core/RateLimiter.php';
require_once NT_APP_DIR . '/Core/View.php';

spl_autoload_register(static function (string $class): void {
    foreach (['Controllers', 'Models', 'Core'] as $layer) {
        $candidate = NT_APP_DIR . '/' . $layer . '/' . $class . '.php';
        if (is_file($candidate)) {
            require_once $candidate;
            return;
        }
    }
});
