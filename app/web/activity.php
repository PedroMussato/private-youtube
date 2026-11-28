<?php
declare(strict_types=1);

function page_activity(string $method): void
{
    if ($method === 'POST') {
        csrf_check();
        switch ((string)($_POST['action'] ?? '')) {
            case 'run_now':
                $r = start_background_run();
                flash($r['ok'] ? 'ok' : 'err', $r['message']);
                break;
            case 'retry':
                $id = (string)($_POST['video_id'] ?? '');
                if (valid_video_id($id)) {
                    db_exec('UPDATE failures SET attempts = 0, given_up = 0 WHERE video_id = ?', [$id]);
                    flash('ok', 'Marked for retry on the next run.');
                }
                break;
            case 'forget':
                $id = (string)($_POST['video_id'] ?? '');
                if (valid_video_id($id)) {
                    db_exec('DELETE FROM failures WHERE video_id = ?', [$id]);
                    flash('ok', 'Removed from the failed list.');
                }
                break;
        }
        redirect('/activity');
    }

    $last = db_one("SELECT * FROM runs WHERE status != 'skipped' ORDER BY id DESC LIMIT 1");
    $runs = db_all('SELECT * FROM runs ORDER BY id DESC LIMIT 50');
    $failures = db_all('SELECT * FROM failures ORDER BY given_up DESC, last_attempt DESC');
    $running = run_in_progress();

    page_start('Activity', 'activity');
    ?>
<h1>Activity</h1>

<section class="card">
  <div class="status-row">
    <div>
      <h2>Current status</h2>
      <?php if ($running): ?>
        <p><span class="dot run"></span> A run is in progress (started <?= e(fmt_dt($running)) ?>).</p>
      <?php else: ?>
        <p><span class="dot idle"></span> No run in progress.</p>
      <?php endif; ?>
    </div>
    <form method="post" action="/activity">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="run_now">
      <button type="submit" class="btn primary" <?= $running ? 'disabled' : '' ?>>Run now</button>
    </form>
  </div>
  <p class="hint">Runs the same job as the scheduler: collect, then clean.</p>
</section>

<section class="card">
  <h2>Last run</h2>
  <?php if (!$last): ?>
    <p class="muted">No runs yet.</p>
  <?php else:
      $dur = $last['finished_at'] ? max(0, (parse_iso($last['finished_at'])?->getTimestamp() ?? 0) - (parse_iso($last['started_at'])?->getTimestamp() ?? 0)) : null; ?>
    <dl class="stats">
      <div><dt>Started</dt><dd><?= e(fmt_dt($last['started_at'])) ?></dd></div>
      <div><dt>Finished</dt><dd><?= e(fmt_dt($last['finished_at'])) ?></dd></div>
      <div><dt>Duration</dt><dd><?= $dur === null ? '—' : e(fmt_duration($dur)) ?></dd></div>
      <div><dt>Channels checked</dt><dd><?= (int)$last['channels_checked'] ?></dd></div>
      <div><dt>Downloaded</dt><dd><?= (int)$last['downloaded'] ?></dd></div>
      <div><dt>Skipped</dt><dd><?= (int)$last['skipped'] ?></dd></div>
      <div><dt>Failed</dt><dd><?= (int)$last['failed'] ?></dd></div>
      <div><dt>Deleted</dt><dd><?= (int)$last['deleted'] ?></dd></div>
    </dl>
  <?php endif; ?>
</section>

<section class="card">
  <h2>Failed videos</h2>
  <?php if (!$failures): ?>
    <p class="muted">No failed videos.</p>
  <?php else: ?>
    <div class="table-wrap"><table class="tbl">
      <thead><tr><th>Video</th><th>Attempts</th><th>Last error</th><th>State</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($failures as $f): ?>
        <tr>
          <td><?= e($f['title'] ?: $f['video_id']) ?><br><span class="muted"><?= e($f['channel_name']) ?></span></td>
          <td><?= (int)$f['attempts'] ?></td>
          <td class="err-cell"><?= e($f['last_error']) ?></td>
          <td><?= (int)$f['given_up'] ? '<span class="pill err">Given up</span>' : '<span class="pill warn">Will retry</span>' ?></td>
          <td class="nowrap">
            <form method="post" action="/activity" class="inline">
              <?= csrf_field() ?><input type="hidden" name="action" value="retry"><input type="hidden" name="video_id" value="<?= e($f['video_id']) ?>">
              <button class="btn small" type="submit">Retry</button>
            </form>
            <form method="post" action="/activity" class="inline" data-confirm="Forget this failure? It may be downloaded again if it is still new.">
              <?= csrf_field() ?><input type="hidden" name="action" value="forget"><input type="hidden" name="video_id" value="<?= e($f['video_id']) ?>">
              <button class="btn small" type="submit">Forget</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>

<section class="card">
  <h2>Run history</h2>
  <?php if (!$runs): ?>
    <p class="muted">Nothing yet.</p>
  <?php else: foreach ($runs as $r): ?>
    <details class="run" data-run="<?= (int)$r['id'] ?>">
      <summary>
        <span class="pill <?= e(match ($r['status']) { 'done' => 'ok', 'running' => 'warn', 'skipped' => 'muted', default => 'err' }) ?>"><?= e($r['status']) ?></span>
        <?= e(fmt_dt($r['started_at'])) ?> <span class="muted">· <?= e($r['trigger_src']) ?></span>
        <span class="muted">· ↓<?= (int)$r['downloaded'] ?> · skipped <?= (int)$r['skipped'] ?> · failed <?= (int)$r['failed'] ?> · deleted <?= (int)$r['deleted'] ?></span>
      </summary>
      <div class="lines" data-loaded="0"><p class="muted">Loading…</p></div>
    </details>
  <?php endforeach; endif; ?>
</section>
<?php
    page_end();
}

/** HTML fragment with the detail lines of one run (loaded when a run is expanded). */
function activity_lines_fragment(): void
{
    security_headers();
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $id = (int)($_GET['id'] ?? 0);
    $lines = db_all('SELECT at, level, message FROM run_lines WHERE run_id = ? ORDER BY id ASC LIMIT 2000', [$id]);
    if (!$lines) {
        echo '<p class="muted">No detail lines.</p>';
        return;
    }
    echo '<ul class="log">';
    foreach ($lines as $l) {
        $t = substr((string)$l['at'], 11, 8);
        echo '<li class="' . e($l['level']) . '"><time>' . e($t) . '</time> ' . e($l['message']) . '</li>';
    }
    echo '</ul>';
}
