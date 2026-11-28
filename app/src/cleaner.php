<?php
declare(strict_types=1);

/**
 * Work out which catalogue records are expired.
 * @return array{expired:array<int,array>,skipped:array<int,string>}
 */
function cleaner_plan(int $retentionDays): array
{
    $expired = [];
    $skipped = [];
    foreach (db_all('SELECT * FROM videos') as $v) {
        $pub = $v['published'];
        if ($pub === null || trim((string)$pub) === '') {
            $skipped[] = $v['video_id'] . ' (no publication date)';
            continue;
        }
        $old = video_age_exceeds($pub, $retentionDays);
        if ($old === null) {
            $skipped[] = $v['video_id'] . ' (unreadable date: ' . $pub . ')';
            continue;
        }
        if ($old) {
            $expired[] = $v;
        }
    }
    return ['expired' => $expired, 'skipped' => $skipped];
}

/** Count of videos that would be removed with a given retention (for the warning). */
function cleaner_preview_count(int $retentionDays): int
{
    return count(cleaner_plan($retentionDays)['expired']);
}

/** Delete one video's files and record. Missing files are ignored. */
function delete_video_files(array $v): int
{
    $n = 0;
    foreach ([$v['video_file'] ?? '', $v['thumb_file'] ?? ''] as $f) {
        $f = basename((string)$f);
        if ($f === '' || $f === '.' || $f === '..') {
            continue;
        }
        $p = STORAGE_DIR . '/' . $f;
        if (is_file($p) && @unlink($p)) {
            $n++;
        }
    }
    return $n;
}

function cleaner_run(RunLog $log, bool $dryRun): array
{
    $days = (int)setting_fresh('retention_days');
    if ($days < 0) {
        $log->error('Retention days is negative. Cleaning stopped.');
        return ['removed' => 0, 'files' => 0, 'skipped' => 0];
    }
    $total = (int)db_val('SELECT COUNT(*) FROM videos');
    if ($total === 0) {
        $log->info('Clean: nothing to clean');
        return ['removed' => 0, 'files' => 0, 'skipped' => 0];
    }

    $plan = cleaner_plan($days);
    foreach ($plan['skipped'] as $s) {
        $log->warn('Clean: skipped ' . $s);
    }

    $files = 0;
    $removed = 0;
    foreach ($plan['expired'] as $v) {
        if ($dryRun) {
            $log->info('Would delete: ' . $v['title'] . ' (' . $v['video_id'] . ')');
            continue;
        }
        $files += delete_video_files($v);
        // One statement per record; SQLite's journal keeps the catalogue consistent if we stop midway.
        db_exec('DELETE FROM videos WHERE video_id = ?', [$v['video_id']]);
        $removed++;
        $log->info('Deleted: ' . $v['video_id'] . ' | ' . $v['title']);
    }
    $log->deleted += $removed;
    $log->info(sprintf(
        'Clean: %s %d record(s), %d file(s), %d skipped, retention %d day(s)',
        $dryRun ? 'would remove' : 'removed', $dryRun ? count($plan['expired']) : $removed, $files, count($plan['skipped']), $days
    ));
    return ['removed' => $removed, 'files' => $files, 'skipped' => count($plan['skipped'])];
}
