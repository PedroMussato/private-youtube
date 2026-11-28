<?php
declare(strict_types=1);

function page_library(): void
{
    $filter = trim((string)($_GET['channel'] ?? ''));
    $channels = db_all('SELECT DISTINCT channel_name FROM videos ORDER BY channel_name COLLATE NOCASE');

    $sql = 'SELECT video_id, title, channel_name, published, is_short FROM videos';
    $params = [];
    if ($filter !== '') {
        $sql .= ' WHERE channel_name = ?';
        $params[] = $filter;
    }
    $sql .= ' ORDER BY julianday(published) DESC, saved_at DESC';
    $videos = db_all($sql, $params);
    $total = (int)db_val('SELECT COUNT(*) FROM videos');

    page_start('Library', 'library');
    ?>
<?php if ($total > 0): ?>
<div class="toolbar">
  <form method="get" action="/" class="inline">
    <label for="chf" class="muted">Channel</label>
    <select id="chf" name="channel" data-autosubmit>
      <option value="">All channels</option>
      <?php foreach ($channels as $c): ?>
        <option value="<?= e($c['channel_name']) ?>" <?= $c['channel_name'] === $filter ? 'selected' : '' ?>><?= e($c['channel_name']) ?></option>
      <?php endforeach; ?>
    </select>
    <noscript><button class="btn" type="submit">Filter</button></noscript>
  </form>
  <span class="muted"><?= count($videos) ?> video<?= count($videos) === 1 ? '' : 's' ?></span>
</div>
<?php endif; ?>

<?php if (!$videos): ?>
  <div class="empty card">
    <?php if ($total === 0): ?>
      <h2>No videos saved yet</h2>
      <p>Add the channels you want to follow in <a href="/settings">Settings</a>. New videos are collected automatically.</p>
      <p class="muted"><?= e(next_run_hint()) ?></p>
    <?php else: ?>
      <h2>No videos for this channel</h2>
      <p><a href="/">Show all channels</a></p>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="grid">
    <?php foreach ($videos as $v): ?>
      <article class="card-video" data-id="<?= e($v['video_id']) ?>" data-title="<?= e($v['title']) ?>" tabindex="0" role="button" aria-label="Play <?= e($v['title']) ?>">
        <div class="thumb">
          <img src="/media/thumb/<?= e($v['video_id']) ?>" alt="" loading="lazy">
          <?php if ((int)$v['is_short'] === 1): ?><span class="tag">Short</span><?php endif; ?>
        </div>
        <h3><?= e($v['title']) ?></h3>
        <p class="ch"><?= e($v['channel_name']) ?></p>
        <p class="dt"><?= e(substr((string)$v['published'], 0, 10)) ?></p>
        <form method="post" action="/video/delete" class="del" data-confirm="Delete this video now? The file and thumbnail will be removed.">
          <?= csrf_field() ?>
          <input type="hidden" name="video_id" value="<?= e($v['video_id']) ?>">
          <input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI'] ?? '/') ?>">
          <button type="submit" class="link danger">Delete now</button>
        </form>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<div id="player-overlay" class="overlay" hidden>
  <button type="button" class="close" id="player-close" aria-label="Close">&times;</button>
  <video id="player" controls playsinline preload="metadata"></video>
</div>
<?php
    page_end();
}

function next_run_hint(): string
{
    $last = parse_iso(setting_fresh('last_cron_at'));
    $int = max(1, (int)setting_fresh('cron_interval_min'));
    if (!$last) {
        return 'The scheduled script has not run yet. See Settings → Scheduled run for the command to add to your hosting scheduler.';
    }
    $next = $last->getTimestamp() + $int * 60;
    if ($next <= time()) {
        return 'The next automatic run is due any moment (last run: ' . fmt_dt($last->format('c')) . ').';
    }
    return 'The next automatic run is expected around ' . fmt_dt(gmdate('c', $next)) . '.';
}

function action_delete_video(): void
{
    require_post();
    $id = (string)($_POST['video_id'] ?? '');
    $back = safe_local_path($_POST['back'] ?? '/', '/');
    if (valid_video_id($id)) {
        $v = db_one('SELECT * FROM videos WHERE video_id = ?', [$id]);
        if ($v) {
            delete_video_files($v);
            db_exec('DELETE FROM videos WHERE video_id = ?', [$id]);
            flash('ok', 'Deleted: ' . $v['title']);
        }
    }
    redirect($back);
}
