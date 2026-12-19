<?php declare(strict_types=1);
// MVC compatibility shim -> real implementation lives in app/Core/RateLimiter.php
require_once __DIR__ . '/../app/bootstrap.php';
require_once NT_ROOT . '/app/Core/RateLimiter.php';
