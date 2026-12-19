<?php declare(strict_types=1);

/**
 * Nature's Touch Connect — MVC View Renderer
 *
 * Renders pure presentation templates from app/Views/{template}.view.php
 * with controller data cleanly extracted into template scope.
 */
final class View
{
    public static function render(string $template, array $data = []): void
    {
        $safe = ltrim(str_replace(['..', '\\'], ['', '/'], $template), '/');
        $path = NT_APP_DIR . '/Views/' . $safe . '.view.php';
        if (!is_file($path)) {
            throw new RuntimeException("MVC View template not found: {$safe}");
        }
        extract($data, EXTR_SKIP);
        require $path;
    }
}
