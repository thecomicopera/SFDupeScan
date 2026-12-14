<?php

declare(strict_types=1);

/**
 * Zero-dependency PSR-4 autoloader for SFDupeScan (PHP 8.2+).
 * Allows running the CLI and Web UI directly with `php`—no Composer,
 * no vendor/ directory, and no ext-openssl required for deployment.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'SfDupeScan\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';

    if (is_file($path)) {
        require $path;
    }
});
