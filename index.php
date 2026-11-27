<?php
declare(strict_types=1);

/**
 * Nature's Touch Connect - Root Router & Redirector
 * Directs visitors to the public landing page.
 */

require_once __DIR__ . '/config/security.php';

$basePath = getBasePath();
header("Location: {$basePath}/public/index.php", true, 302);
exit;
