<?php
declare(strict_types=1);

/**
 * Front controller. The "app" folder must sit next to this "public" folder
 * (or adjust APP_PATH below) and must NOT be inside the web root.
 */

$appPath = getenv('YTLIB_APP_PATH') ?: dirname(__DIR__) . '/app';
require_once $appPath . '/src/web.php';

try {
    web_dispatch();
} catch (Throwable $e) {
    error_log('[ytlib] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo "Something went wrong. Check the server error log.\n";
}
