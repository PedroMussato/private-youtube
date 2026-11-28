<?php
declare(strict_types=1);

/**
 * Bootstrap: constants, autoload of helper files, DB connection, schema.
 * Everything under /app must live OUTSIDE the web root (see README).
 */

define('APP_DIR', dirname(__DIR__));
define('DATA_DIR', APP_DIR . '/data');
define('STORAGE_DIR', DATA_DIR . '/storage');
define('TMP_DIR', DATA_DIR . '/tmp');
define('BIN_DIR', DATA_DIR . '/bin');
define('DB_FILE', DATA_DIR . '/library.sqlite');

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

foreach ([DATA_DIR, STORAGE_DIR, TMP_DIR, BIN_DIR] as $d) {
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/runlog.php';
require_once __DIR__ . '/youtube.php';
require_once __DIR__ . '/collector.php';
require_once __DIR__ . '/cleaner.php';

db_migrate();
