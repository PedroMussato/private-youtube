<?php
declare(strict_types=1);

/**
 * THE scheduled script: collects new videos, then deletes old ones.
 *
 *   php /path/to/app/cron/run.php
 *
 * Options: --trigger=cron|web   --max=N (limit downloads)   --no-clean   --no-collect
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

$trigger = 'cron';
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--trigger=(cron|web)$/', $a, $m)) {
        $trigger = $m[1];
    } elseif (preg_match('/^--max=(\d+)$/', $a, $m)) {
        $opts['max_videos'] = (int)$m[1];
    } elseif ($a === '--no-clean') {
        $opts['clean'] = false;
    } elseif ($a === '--no-collect') {
        $opts['collect'] = false;
    }
}

$r = run_job($trigger, $opts);
exit($r['ok'] ? 0 : 1);
