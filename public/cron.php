<?php
declare(strict_types=1);

/**
 * Optional web entry for schedulers that can only call a URL.
 * Requires the secret key:  https://your-site/cron.php?key=SECRET
 */

require_once dirname(__DIR__) . '/app/src/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$key = ensure_cron_key();
$given = $_GET['key'] ?? '';
if (!is_string($given) || !hash_equals($key, $given)) {
    http_response_code(403);
    exit("Forbidden\n");
}

$r = run_job('cron');
echo $r['ok'] ? "OK\n" : ('ERROR: ' . $r['message'] . "\n");
