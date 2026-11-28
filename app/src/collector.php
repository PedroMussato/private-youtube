<?php
declare(strict_types=1);

const LOCK_STALE_SECONDS = 10800; // a run marker older than 3 h is considered abandoned

/* ---------- Run lock ---------- */

function run_lock_acquire(): bool
{
    db_exec("INSERT OR IGNORE INTO settings(key, value) VALUES('run_lock', '')");
    $stale = gmdate('Y-m-d\TH:i:s\Z', time() - LOCK_STALE_SECONDS);
    $n = db_exec("UPDATE settings SET value = ? WHERE key = 'run_lock' AND (value = '' OR value < ?)", [now_utc(), $stale]);
    return $n === 1;
}

function run_lock_release(): void
{
    db_exec("UPDATE settings SET value = '' WHERE key = 'run_lock'");
}

function run_in_progress(): ?string
{
    $v = setting_fresh('run_lock');
    if ($v === '') {
        return null;
    }
    $t = parse_iso($v);
    if (!$t || time() - $t->getTimestamp() > LOCK_STALE_SECONDS) {
        return null;
    }
    return $v;
}

/* ---------- Helpers ---------- */

function storage_used_bytes(): int
{
    return (int)db_val('SELECT COALESCE(SUM(video_size + thumb_size), 0) FROM videos');
}

function clean_tmp_partials(RunLog $log): void
{
    $n = 0;
    foreach (glob(TMP_DIR . '/*') ?: [] as $f) {
        if (is_file($f)) {
            @unlink($f);
            $n++;
        }
    }
    if ($n > 0) {
        $log->info("Removed {$n} leftover partial file(s) from an earlier run");
    }
}

function video_age_exceeds(?string $published, int $days): ?bool
{
    $d = parse_iso($published);
    if (!$d) {
        return null;
    }
    return (time() - $d->getTimestamp()) > $days * 86400;
}

function record_failure(array $v, string $error, int $maxAttempts): bool
{
    $row = db_one('SELECT attempts FROM failures WHERE video_id = ?', [$v['video_id']]);
    $attempts = ($row ? (int)$row['attempts'] : 0) + 1;
    $gaveUp = $attempts >= $maxAttempts ? 1 : 0;
    db_exec(
        'INSERT INTO failures(video_id, title, channel_name, link, attempts, last_error, given_up, last_attempt)
         VALUES(?,?,?,?,?,?,?,?)
         ON CONFLICT(video_id) DO UPDATE SET title=excluded.title, channel_name=excluded.channel_name, link=excluded.link,
            attempts=excluded.attempts, last_error=excluded.last_error, given_up=excluded.given_up, last_attempt=excluded.last_attempt',
        [$v['video_id'], $v['title'], $v['channel_name'], $v['link'], $attempts, mb_substr($error, 0, 500), $gaveUp, now_utc()]
    );
    return (bool)$gaveUp;
}

/* ---------- Main job: collect, then clean ---------- */

/**
 * @param array{max_videos?:int,collect?:bool,clean?:bool} $opts
 * @return array{ok:bool,message:string,run_id:?int}
 */
function run_job(string $trigger, array $opts = []): array
{
    @ignore_user_abort(true);
    @set_time_limit(0);

    if (!run_lock_acquire()) {
        $log = RunLog::start($trigger);
        $log->warn('Another run is still in progress. This run exits immediately.');
        $log->finish('skipped');
        return ['ok' => false, 'message' => 'A run is already in progress.', 'run_id' => $log->id];
    }

    $log = RunLog::start($trigger);
    register_shutdown_function(static function () use ($log): void {
        $row = db_one('SELECT status FROM runs WHERE id = ?', [$log->id]);
        if ($row && $row['status'] === 'running') {
            $err = error_get_last();
            if ($err) {
                $log->error('Run aborted: ' . $err['message']);
            }
            $log->finish('aborted');
            run_lock_release();
        }
    });

    $startedAt = time();
    $status = 'done';
    try {
        $log->info('Run started (' . $trigger . ')');
        clean_tmp_partials($log);

        if ($opts['collect'] ?? true) {
            collect_phase($log, $startedAt, (int)($opts['max_videos'] ?? -1));
        }
        if ($opts['clean'] ?? true) {
            cleaner_run($log, false);
        }
        $pruned = RunLog::prune();
        if ($pruned > 0) {
            $log->info("Removed {$pruned} old run record(s) from the history");
        }
        if ($trigger === 'cron') {
            setting_set('last_cron_at', now_utc());
        }
    } catch (Throwable $e) {
        $log->error('Run failed: ' . $e->getMessage());
        $status = 'error';
    }
    $log->info(sprintf(
        'Run finished: %d channel(s) checked, %d downloaded, %d skipped, %d failed, %d deleted',
        $log->channels, $log->downloaded, $log->skipped, $log->failed, $log->deleted
    ));
    $log->finish($status);
    run_lock_release();
    return ['ok' => $status === 'done', 'message' => 'Run finished.', 'run_id' => $log->id];
}

function collect_phase(RunLog $log, int $startedAt, int $maxVideosOverride): void
{
    // Settings are re-read now so edits made on the website apply to this run.
    $retention = max(0, (int)setting_fresh('retention_days'));
    $mode = setting_fresh('download_mode');
    if (!in_array($mode, ['videos', 'shorts', 'both'], true)) {
        $mode = 'videos';
    }
    $maxHeight = max(0, (int)setting_fresh('max_quality'));
    $diskLimit = max(0, (int)setting_fresh('disk_limit_mb')) * 1048576;
    $maxPerRun = $maxVideosOverride >= 0 ? $maxVideosOverride : max(0, (int)setting_fresh('max_per_run'));
    $budget = max(60, (int)setting_fresh('max_runtime_sec'));
    $maxAttempts = max(1, (int)setting_fresh('max_attempts'));

    $log->info("Settings: retention {$retention} day(s), mode '{$mode}', quality cap " . ($maxHeight ?: 'best')
        . ', disk limit ' . ($diskLimit ? fmt_bytes($diskLimit) : 'none') . ', max per run ' . ($maxPerRun ?: 'unlimited'));

    $channels = channels_all(true);
    if (!$channels) {
        $log->info('No enabled channels. Nothing to collect.');
        return;
    }

    $ytdlp = proc_available() ? find_binary('yt-dlp', setting_fresh('yt_dlp_path')) : null;
    $ffmpeg = find_binary('ffmpeg', setting_fresh('ffmpeg_path'));
    if (!proc_available()) {
        $log->error('This server does not allow running programs (proc_open is disabled). Videos cannot be downloaded here.');
    } elseif (!$ytdlp) {
        $log->error('yt-dlp was not found. Put the yt-dlp file in app/data/bin/ or set its path in Settings.');
    } elseif (!$ffmpeg) {
        $log->warn('ffmpeg was not found. Videos whose picture and sound come separately cannot be joined.');
    }

    $downloadedThisRun = 0;
    $stop = false;
    $stopReason = '';

    foreach ($channels as $ch) {
        if ($stop) {
            break;
        }
        if (time() - $startedAt > $budget) {
            $stop = true;
            $stopReason = 'Time budget reached, leaving the rest for the next run.';
            break;
        }

        $log->channels++;
        $feed = fetch_channel_feed($ch['channel_id'], 10);
        if (!$feed['ok']) {
            $log->error('Channel "' . $ch['name'] . '" (' . $ch['channel_id'] . ') could not be read: ' . $feed['error']);
            continue;
        }
        if (!$feed['videos']) {
            $log->info('Channel "' . $ch['name'] . '": no videos in the list');
            continue;
        }

        foreach ($feed['videos'] as $v) {
            if (time() - $startedAt > $budget) {
                $stop = true;
                $stopReason = 'Time budget reached, leaving the rest for the next run.';
                break;
            }

            $id = $v['video_id'];
            if ($id === '' || !valid_video_id($id)) {
                $log->warn('Link not found: ' . ($v['title'] ?: '(no title)'));
                $log->skipped++;
                continue;
            }
            // 1. Link found?
            if ($v['link'] === '') {
                $log->warn('Link not found: ' . $id);
                $log->skipped++;
                continue;
            }
            // 2. Type allowed?
            $isShort = link_is_short($v['link']);
            if ($isShort && $mode === 'videos') {
                $log->info('Skipping Short: ' . $v['link']);
                $log->skipped++;
                continue;
            }
            if (!$isShort && $mode === 'shorts') {
                $log->info('Skipping regular video: ' . $v['link']);
                $log->skipped++;
                continue;
            }
            // 3. Too old?
            $old = video_age_exceeds($v['published'], $retention);
            if ($old === null || $old === true) {
                continue; // silently (unreadable date counts as not usable)
            }
            // 4. Already saved?
            if (db_val('SELECT 1 FROM videos WHERE video_id = ?', [$id])) {
                continue;
            }
            $fail = db_one('SELECT attempts, given_up FROM failures WHERE video_id = ?', [$id]);
            if ($fail && (int)$fail['given_up'] === 1) {
                continue; // given up; owner can retry from the Activity page
            }

            // Feed links normally carry /shorts/ for Shorts. If the link is a plain watch
            // link, double-check with a cheap probe before deciding (only when it matters).
            if (!$isShort && $mode !== 'both') {
                $probe = probe_is_short($id);
                if ($probe === true) {
                    $log->info('Skipping Short: ' . $v['link']);
                    $log->skipped++;
                    continue;
                }
            } elseif (!$isShort && $mode === 'both') {
                $probe = probe_is_short($id);
                $isShort = $probe === true;
            }

            // 5. Limits
            if ($maxPerRun > 0 && $downloadedThisRun >= $maxPerRun) {
                $stop = true;
                $stopReason = "Maximum videos per run reached ({$maxPerRun}). The rest waits for the next run.";
                break;
            }
            if ($diskLimit > 0 && storage_used_bytes() >= $diskLimit) {
                $stop = true;
                $stopReason = 'Disk space limit reached (' . fmt_bytes($diskLimit) . '). Downloading stopped.';
                break;
            }
            if (!$ytdlp) {
                $log->error('Error downloading ' . $id . ': yt-dlp is not available');
                $log->failed++;
                continue;
            }

            // Download
            $log->info('Downloading: ' . $v['title'] . ' | ' . $v['link'] . ' | ' . ($isShort ? 'Short' : 'Video'));
            $remaining = max(120, $budget - (time() - $startedAt) + 300);
            $res = download_one($v, $isShort, $maxHeight, $remaining, $ytdlp, $ffmpeg ?: null, $ch);
            if ($res === null) {
                $downloadedThisRun++;
                $log->downloaded++;
                db_exec('DELETE FROM failures WHERE video_id = ?', [$id]);
                $log->info('Downloaded: ' . $v['title']);
            } else {
                $log->failed++;
                $gaveUp = record_failure($v, $res, $maxAttempts);
                $log->error('Error downloading ' . $id . ': ' . $res . ($gaveUp ? ' (given up after ' . $maxAttempts . ' attempts)' : ' (will retry on the next run)'));
            }
        }
    }

    if ($stopReason !== '') {
        $log->warn($stopReason);
    }
}

/** @return string|null null on success, otherwise the error text */
function download_one(array $v, bool $isShort, int $maxHeight, int $timeout, string $ytdlp, ?string $ffmpeg, array $channel): ?string
{
    $id = $v['video_id'];
    $tmpVideo = TMP_DIR . '/' . $id . '.mp4';
    $tmpThumb = TMP_DIR . '/' . $id . '.jpg';
    $finalVideo = STORAGE_DIR . '/' . $id . '.mp4';
    $finalThumb = STORAGE_DIR . '/' . $id . '.jpg';

    $cleanup = static function () use ($id): void {
        foreach (glob(TMP_DIR . '/' . $id . '*') ?: [] as $f) {
            @unlink($f);
        }
    };

    $err = download_video_file($id, $v['link'], $tmpVideo, $maxHeight, $timeout, $ytdlp, $ffmpeg);
    if ($err !== null) {
        $cleanup();
        return $err;
    }
    $err = download_thumbnail($v['thumbnail_url'], $tmpThumb, $id);
    if ($err !== null) {
        $cleanup(); // never leave an orphan video file behind
        return 'Thumbnail failed: ' . $err;
    }

    if (!@rename($tmpVideo, $finalVideo)) {
        if (!@copy($tmpVideo, $finalVideo)) {
            $cleanup();
            return 'Could not move the video into storage';
        }
    }
    if (!@rename($tmpThumb, $finalThumb)) {
        if (!@copy($tmpThumb, $finalThumb)) {
            @unlink($finalVideo);
            $cleanup();
            return 'Could not move the thumbnail into storage';
        }
    }
    $cleanup();

    try {
        db_exec(
            'INSERT INTO videos(video_id, title, channel_name, channel_id, published, link, thumbnail_url, is_short, video_file, thumb_file, video_size, thumb_size, saved_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $id, $v['title'], $v['channel_name'] ?: $channel['name'], $channel['channel_id'], $v['published'], $v['link'],
                $v['thumbnail_url'], $isShort ? 1 : 0, $id . '.mp4', $id . '.jpg',
                (int)@filesize($finalVideo), (int)@filesize($finalThumb), now_utc(),
            ]
        );
    } catch (Throwable $e) {
        @unlink($finalVideo);
        @unlink($finalThumb);
        return 'Could not record the video: ' . $e->getMessage();
    }
    return null;
}

/* ---------- Start a run from the browser without blocking the request ---------- */

function start_background_run(): array
{
    if (run_in_progress()) {
        return ['ok' => false, 'message' => 'A run is already in progress.'];
    }
    $php = PHP_BINARY && is_executable(PHP_BINARY) && !str_contains(PHP_BINARY, 'php-fpm') && !str_contains(PHP_BINARY, 'lsphp') ? PHP_BINARY : (find_binary('php') ?: '');
    $script = APP_DIR . '/cron/run.php';
    if ($php !== '' && proc_available() && is_file($script)) {
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg($script) . ' --trigger=web > /dev/null 2>&1 &';
        $p = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (is_resource($p)) {
            // Do not wait; the shell already put the job in the background.
            proc_close($p);
            return ['ok' => true, 'message' => 'Run started in the background. Reload the Activity page in a moment.'];
        }
    }
    // Fallback: limited inline run (checking plus at most 2 downloads).
    $r = run_job('web', ['max_videos' => 2]);
    return ['ok' => $r['ok'], 'message' => $r['ok'] ? 'Run finished (limited to 2 downloads because this server cannot start background jobs).' : $r['message']];
}
