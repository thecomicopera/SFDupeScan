<?php

declare(strict_types=1);

use SfDupeScan\Web\WebApplication;

// Allow PHP's built-in development server to serve static files directly
if (PHP_SAPI === 'cli-server') {
    $uriPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (is_string($uriPath) && $uriPath !== '/') {
        $candidate = __DIR__ . DIRECTORY_SEPARATOR . ltrim($uriPath, '/');
        if (is_file($candidate)) {
            return false;
        }
    }
}

$projectRoot = dirname(__DIR__);
require $projectRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$app = new WebApplication($projectRoot);
$app->handleRequest();
