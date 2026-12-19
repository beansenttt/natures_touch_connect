<?php declare(strict_types=1);

/**
 * Route Entrypoint: POS Cashier Terminal
 * Delegates cleanly to MVC Controller PosController::terminal()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new PosController())->terminal();
