<?php
declare(strict_types=1);

/** Records one run and its detail lines for the Activity page. */
final class RunLog
{
    public int $id;
    public int $downloaded = 0;
    public int $skipped = 0;
    public int $failed = 0;
    public int $deleted = 0;
    public int $channels = 0;

    private function __construct(int $id)
    {
        $this->id = $id;
    }

    public static function start(string $trigger): self
    {
        db_exec('INSERT INTO runs(trigger_src, started_at, status) VALUES(?, ?, ?)', [$trigger, now_utc(), 'running']);
        return new self((int)db()->lastInsertId());
    }

    public function line(string $level, string $msg): void
    {
        $msg = mb_substr($msg, 0, 2000);
        db_exec('INSERT INTO run_lines(run_id, at, level, message) VALUES(?, ?, ?, ?)', [$this->id, now_utc(), $level, $msg]);
        log_line('[' . strtoupper($level) . '] ' . $msg);
    }

    public function info(string $m): void
    {
        $this->line('info', $m);
    }

    public function warn(string $m): void
    {
        $this->line('warn', $m);
    }

    public function error(string $m): void
    {
        $this->line('error', $m);
    }

    public function finish(string $status = 'done'): void
    {
        db_exec(
            'UPDATE runs SET finished_at = ?, status = ?, channels_checked = ?, downloaded = ?, skipped = ?, failed = ?, deleted = ? WHERE id = ?',
            [now_utc(), $status, $this->channels, $this->downloaded, $this->skipped, $this->failed, $this->deleted, $this->id]
        );
    }

    /** Keep the history bounded: last N runs and last D days. */
    public static function prune(): int
    {
        $keepRuns = max(1, (int)setting_fresh('log_keep_runs'));
        $keepDays = max(1, (int)setting_fresh('log_keep_days'));
        $cut = gmdate('Y-m-d\TH:i:s\Z', time() - $keepDays * 86400);
        $n = db_exec('DELETE FROM runs WHERE started_at < ? AND status != ?', [$cut, 'running']);
        $n += db_exec(
            'DELETE FROM runs WHERE status != ? AND id NOT IN (SELECT id FROM runs ORDER BY id DESC LIMIT ' . $keepRuns . ')',
            ['running']
        );
        return $n;
    }
}
