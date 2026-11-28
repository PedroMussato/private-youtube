<?php
declare(strict_types=1);

const SETTING_DEFAULTS = [
    'retention_days'    => '15',
    'download_mode'     => 'videos',   // videos | shorts | both
    'max_quality'       => '0',        // 0 = best, else max height (e.g. 1080)
    'disk_limit_mb'     => '0',        // 0 = unlimited
    'max_per_run'       => '10',       // 0 = unlimited
    'max_runtime_sec'   => '1500',     // soft time budget for one run
    'max_attempts'      => '5',
    'cron_key'          => '',
    'yt_dlp_path'       => '',         // empty = auto-detect
    'ffmpeg_path'       => '',
    'last_cron_at'      => '',
    'run_lock'          => '',         // ISO timestamp of running run
    'log_keep_runs'     => '50',
    'log_keep_days'     => '30',
    'cron_interval_min' => '60',       // how often the owner scheduled cron (for the "next run" hint)
];

function setting(string $key): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = SETTING_DEFAULTS;
        foreach (db_all('SELECT key, value FROM settings') as $r) {
            $cache[$r['key']] = $r['value'];
        }
    }
    return $cache[$key] ?? (SETTING_DEFAULTS[$key] ?? '');
}

function setting_set(string $key, string $value): void
{
    db_exec('INSERT INTO settings(key, value) VALUES(?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value', [$key, $value]);
}

/** Read fresh from DB (used by the long-running collector so Settings edits apply). */
function setting_fresh(string $key): string
{
    $v = db_val('SELECT value FROM settings WHERE key = ?', [$key]);
    return $v === null ? (SETTING_DEFAULTS[$key] ?? '') : (string)$v;
}

function ensure_cron_key(): string
{
    $k = setting_fresh('cron_key');
    if ($k === '') {
        $k = bin2hex(random_bytes(24));
        setting_set('cron_key', $k);
    }
    return $k;
}

function channels_all(bool $onlyEnabled = false): array
{
    $sql = 'SELECT * FROM channels' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY position ASC, id ASC';
    return db_all($sql);
}
