<?php
declare(strict_types=1);

function page_settings(string $method, array $user): void
{
    $preview = null;
    if ($method === 'POST') {
        csrf_check();
        $action = (string)($_POST['action'] ?? '');
        switch ($action) {
            case 'save_rules':
                if (settings_save_rules()) {
                    return; // rendered a confirmation page
                }
                redirect('/settings#rules');
            case 'save_rules_confirmed':
                settings_apply_rules($_POST);
                flash('ok', 'Download rules saved.');
                redirect('/settings#rules');
            case 'save_tools':
                setting_set('yt_dlp_path', trim((string)($_POST['yt_dlp_path'] ?? '')));
                setting_set('ffmpeg_path', trim((string)($_POST['ffmpeg_path'] ?? '')));
                setting_set('cron_interval_min', (string)max(1, (int)($_POST['cron_interval_min'] ?? 60)));
                flash('ok', 'Tool paths and schedule hint saved.');
                redirect('/settings#cron');
            case 'preview':
                $preview = cleaner_plan(max(0, (int)setting_fresh('retention_days')));
                break;
            case 'channel_add':
                channel_add();
                redirect('/settings#channels');
            case 'channel_edit':
                channel_edit();
                redirect('/settings#channels');
            case 'channel_toggle':
                db_exec('UPDATE channels SET enabled = 1 - enabled WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
                redirect('/settings#channels');
            case 'channel_move':
                channel_move((int)($_POST['id'] ?? 0), (string)($_POST['dir'] ?? ''));
                redirect('/settings#channels');
            case 'channel_sort':
                db()->beginTransaction();
                $i = 0;
                foreach (db_all('SELECT id FROM channels ORDER BY name COLLATE NOCASE') as $r) {
                    db_exec('UPDATE channels SET position = ? WHERE id = ?', [++$i, $r['id']]);
                }
                db()->commit();
                flash('ok', 'Channels sorted alphabetically.');
                redirect('/settings#channels');
            case 'channel_remove_ask':
                channel_remove_confirm_page((int)($_POST['id'] ?? 0));
                return;
            case 'channel_remove':
                channel_remove();
                redirect('/settings#channels');
            case 'change_username':
                account_change_username($user);
                redirect('/settings#account');
            case 'change_password':
                account_change_password($user);
                redirect('/settings#account');
            case 'regen_key':
                setting_set('cron_key', bin2hex(random_bytes(24)));
                flash('ok', 'A new secret key was generated. Update your scheduler if it uses the web address.');
                redirect('/settings#cron');
            case 'import_settings':
                import_settings_action();
                redirect('/settings#import');
            case 'import_catalogue':
                import_catalogue_action();
                redirect('/settings#import');
            default:
                flash('err', 'Unknown action.');
                redirect('/settings');
        }
    }

    render_settings($user, $preview);
}

/* ---------- Download rules ---------- */

/** @return bool true when a confirmation page was rendered instead */
function settings_save_rules(): bool
{
    $err = settings_validate_rules($_POST);
    if ($err !== null) {
        flash('err', $err);
        return false;
    }
    $new = (int)$_POST['retention_days'];
    $cur = max(0, (int)setting_fresh('retention_days'));
    if ($new < $cur) {
        $affected = cleaner_preview_count($new);
        if ($affected > 0) {
            page_start('Confirm lower retention', 'settings');
            ?>
<h1>Lower retention days?</h1>
<div class="msg warn">
  Changing retention from <strong><?= $cur ?></strong> to <strong><?= $new ?></strong> day(s) means the next run will
  <strong>delete <?= $affected ?> saved video<?= $affected === 1 ? '' : 's' ?></strong>. This cannot be undone.
</div>
<form method="post" action="/settings" class="inline-actions">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_rules_confirmed">
  <?php foreach (['retention_days', 'download_mode', 'max_quality', 'disk_limit_mb', 'max_per_run'] as $k): ?>
    <input type="hidden" name="<?= e($k) ?>" value="<?= e((string)($_POST[$k] ?? '')) ?>">
  <?php endforeach; ?>
  <button type="submit" class="btn danger">Yes, save and allow deletion</button>
  <a class="btn" href="/settings#rules">Cancel</a>
</form>
<?php
            page_end();
            return true;
        }
    }
    settings_apply_rules($_POST);
    flash('ok', 'Download rules saved.');
    return false;
}

function settings_validate_rules(array $in): ?string
{
    $days = $in['retention_days'] ?? '';
    if (!is_string($days) || !preg_match('/^\d+$/', trim($days))) {
        return 'Retention days must be a whole number, zero or more.';
    }
    if (!in_array($in['download_mode'] ?? '', ['videos', 'shorts', 'both'], true)) {
        return 'Choose what to download.';
    }
    foreach (['max_quality' => 'Maximum quality', 'disk_limit_mb' => 'Disk limit', 'max_per_run' => 'Maximum videos per run'] as $k => $label) {
        $v = $in[$k] ?? '';
        if (!is_string($v) || !preg_match('/^\d+$/', trim($v))) {
            return $label . ' must be a whole number (0 means no limit).';
        }
    }
    return null;
}

function settings_apply_rules(array $in): void
{
    if (settings_validate_rules($in) !== null) {
        return;
    }
    setting_set('retention_days', (string)(int)$in['retention_days']);
    setting_set('download_mode', (string)$in['download_mode']);
    setting_set('max_quality', (string)(int)$in['max_quality']);
    setting_set('disk_limit_mb', (string)(int)$in['disk_limit_mb']);
    setting_set('max_per_run', (string)(int)$in['max_per_run']);
}

/* ---------- Channels ---------- */

function channel_add(): void
{
    $input = trim((string)($_POST['channel_input'] ?? ''));
    $name = trim((string)($_POST['name'] ?? ''));
    if ($input === '') {
        flash('err', 'Enter a channel identifier, link or @handle.');
        return;
    }
    $r = resolve_channel_input($input);
    if ($r['id'] === null) {
        flash('err', (string)$r['error']);
        return;
    }
    $cid = $r['id'];
    if (!valid_channel_id($cid)) {
        flash('err', 'That does not look like a valid channel identifier (it starts with UC and has 24 characters).');
        return;
    }
    if (db_val('SELECT 1 FROM channels WHERE channel_id = ?', [$cid])) {
        flash('err', 'That channel is already in the list.');
        return;
    }
    [$exists, $feedName] = check_channel_exists($cid);
    if ($name === '') {
        $name = (string)($r['name'] ?: $feedName ?: '');
    }
    if ($name === '') {
        flash('err', 'Give the channel a display name.');
        return;
    }
    $pos = (int)db_val('SELECT COALESCE(MAX(position), 0) + 1 FROM channels');
    db_exec('INSERT INTO channels(name, channel_id, enabled, position) VALUES(?,?,1,?)', [mb_substr($name, 0, 120), $cid, $pos]);
    if ($exists === false) {
        flash('warn', 'Added "' . $name . '", but YouTube does not recognize this channel identifier. Double-check it.');
    } elseif ($exists === null) {
        flash('ok', 'Added "' . $name . '". (YouTube could not be reached to verify it right now.)');
    } else {
        flash('ok', 'Added "' . $name . '".');
    }
}

function channel_edit(): void
{
    $id = (int)($_POST['id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    $cid = trim((string)($_POST['channel_id'] ?? ''));
    if ($name === '' || $cid === '') {
        flash('err', 'Both the name and the identifier are required.');
        return;
    }
    if (!valid_channel_id($cid)) {
        flash('err', 'That does not look like a valid channel identifier.');
        return;
    }
    if (db_val('SELECT 1 FROM channels WHERE channel_id = ? AND id != ?', [$cid, $id])) {
        flash('err', 'Another channel already uses that identifier.');
        return;
    }
    db_exec('UPDATE channels SET name = ?, channel_id = ? WHERE id = ?', [mb_substr($name, 0, 120), $cid, $id]);
    flash('ok', 'Channel updated.');
}

function channel_move(int $id, string $dir): void
{
    $rows = channels_all();
    $ids = array_map(static fn($r) => (int)$r['id'], $rows);
    $i = array_search($id, $ids, true);
    if ($i === false) {
        return;
    }
    $j = $dir === 'up' ? $i - 1 : $i + 1;
    if ($j < 0 || $j >= count($ids)) {
        return;
    }
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    db()->beginTransaction();
    foreach ($ids as $pos => $cid) {
        db_exec('UPDATE channels SET position = ? WHERE id = ?', [$pos + 1, $cid]);
    }
    db()->commit();
}

function channel_remove_confirm_page(int $id): void
{
    $ch = db_one('SELECT * FROM channels WHERE id = ?', [$id]);
    if (!$ch) {
        flash('err', 'Channel not found.');
        redirect('/settings#channels');
    }
    $count = (int)db_val('SELECT COUNT(*) FROM videos WHERE channel_id = ? OR channel_name = ?', [$ch['channel_id'], $ch['name']]);
    page_start('Remove channel', 'settings');
    ?>
<h1>Remove "<?= e($ch['name']) ?>"?</h1>
<p>No new videos will be downloaded from this channel.</p>
<form method="post" action="/settings" class="card form">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="channel_remove">
  <input type="hidden" name="id" value="<?= (int)$ch['id'] ?>">
  <label class="check">
    <input type="checkbox" name="delete_videos" value="1">
    Also delete the <?= $count ?> video<?= $count === 1 ? '' : 's' ?> already saved from this channel
  </label>
  <p class="muted">If left unticked, saved videos stay until the cleaner removes them by age.</p>
  <div class="inline-actions">
    <button type="submit" class="btn danger">Remove channel</button>
    <a class="btn" href="/settings#channels">Cancel</a>
  </div>
</form>
<?php
    page_end();
}

function channel_remove(): void
{
    $ch = db_one('SELECT * FROM channels WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
    if (!$ch) {
        return;
    }
    $deleted = 0;
    if (!empty($_POST['delete_videos'])) {
        foreach (db_all('SELECT * FROM videos WHERE channel_id = ? OR channel_name = ?', [$ch['channel_id'], $ch['name']]) as $v) {
            delete_video_files($v);
            db_exec('DELETE FROM videos WHERE video_id = ?', [$v['video_id']]);
            $deleted++;
        }
    }
    db_exec('DELETE FROM channels WHERE id = ?', [$ch['id']]);
    flash('ok', 'Removed "' . $ch['name'] . '"' . ($deleted ? " and {$deleted} saved video(s)." : '.'));
}

/* ---------- Account ---------- */

function account_change_username(array $user): void
{
    $new = trim((string)($_POST['new_username'] ?? ''));
    $pw = (string)($_POST['current_password'] ?? '');
    $row = db_one('SELECT * FROM users WHERE id = ?', [$user['id']]);
    if (!$row || !password_verify($pw, $row['password_hash'])) {
        flash('err', 'The current password is not correct.');
        return;
    }
    if ($e = validate_username($new)) {
        flash('err', $e);
        return;
    }
    db_exec('UPDATE users SET username = ? WHERE id = ?', [$new, $user['id']]);
    flash('ok', 'Username changed.');
}

function account_change_password(array $user): void
{
    $cur = (string)($_POST['current_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    $conf = (string)($_POST['new_password2'] ?? '');
    $row = db_one('SELECT * FROM users WHERE id = ?', [$user['id']]);
    if (!$row || !password_verify($cur, $row['password_hash'])) {
        flash('err', 'The current password is not correct.');
        return;
    }
    if ($e = validate_new_password($new, $conf)) {
        flash('err', $e);
        return;
    }
    db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $user['id']]);
    session_regenerate_id(true);
    flash('ok', 'Password changed.');
}

/* ---------- Import ---------- */

function read_import_input(string $textField, string $fileField): ?string
{
    if (!empty($_FILES[$fileField]['tmp_name']) && is_uploaded_file($_FILES[$fileField]['tmp_name'])) {
        if ((int)$_FILES[$fileField]['size'] > 20 * 1048576) {
            flash('err', 'That file is too large.');
            return null;
        }
        return (string)file_get_contents($_FILES[$fileField]['tmp_name']);
    }
    $t = trim((string)($_POST[$textField] ?? ''));
    if ($t === '') {
        flash('err', 'Paste the file contents or choose a file.');
        return null;
    }
    return $t;
}

function import_settings_action(): void
{
    $raw = read_import_input('settings_text', 'settings_file');
    if ($raw === null) {
        return;
    }
    $r = import_old_settings($raw);
    flash($r['ok'] ? 'ok' : 'err', $r['message']);
}

function import_catalogue_action(): void
{
    $raw = read_import_input('catalogue_text', 'catalogue_file');
    if ($raw === null) {
        return;
    }
    $r = import_old_catalogue($raw);
    flash($r['ok'] ? 'ok' : 'err', $r['message']);
}

/* ---------- Rendering ---------- */

function render_settings(array $user, ?array $preview): void
{
    $mode = setting_fresh('download_mode');
    $channels = channels_all();
    $key = ensure_cron_key();
    $host = $_SERVER['HTTP_HOST'] ?? 'your-site.example';
    $scheme = is_https() ? 'https' : 'https';
    $cliCmd = '/usr/bin/php ' . APP_DIR . '/cron/run.php';
    $webUrl = $scheme . '://' . $host . '/cron.php?key=' . $key;
    $ytdlp = proc_available() ? find_binary('yt-dlp', setting_fresh('yt_dlp_path')) : null;
    $ffmpeg = find_binary('ffmpeg', setting_fresh('ffmpeg_path'));
    $lastCron = setting_fresh('last_cron_at');
    $used = storage_used_bytes();

    page_start('Settings', 'settings');
    ?>
<h1>Settings</h1>

<?php if ($preview !== null): ?>
<section class="card" id="preview">
  <h2>Cleanup preview</h2>
  <?php if (!$preview['expired']): ?>
    <p>Nothing would be deleted with <?= (int)setting_fresh('retention_days') ?> retention day(s).</p>
  <?php else: ?>
    <p><strong><?= count($preview['expired']) ?></strong> video(s) would be deleted with <?= (int)setting_fresh('retention_days') ?> retention day(s). Nothing was changed.</p>
    <ul class="plain">
      <?php foreach ($preview['expired'] as $v): ?>
        <li><?= e($v['title']) ?> <span class="muted">· <?= e($v['channel_name']) ?> · <?= e(substr((string)$v['published'], 0, 10)) ?></span></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php foreach ($preview['skipped'] as $s): ?><p class="muted">Skipped: <?= e($s) ?></p><?php endforeach; ?>
</section>
<?php endif; ?>

<section class="card" id="rules">
  <h2>Download rules</h2>
  <form method="post" action="/settings" class="form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_rules">
    <label>Retention days
      <input type="number" name="retention_days" min="0" step="1" value="<?= e(setting_fresh('retention_days')) ?>" required>
      <span class="hint">Videos older than this are not downloaded and are deleted by the cleaner. 0 = only brand-new videos.</span>
    </label>
    <fieldset>
      <legend>What to download</legend>
      <label class="check"><input type="radio" name="download_mode" value="videos" <?= $mode === 'videos' ? 'checked' : '' ?>> Only regular videos</label>
      <label class="check"><input type="radio" name="download_mode" value="shorts" <?= $mode === 'shorts' ? 'checked' : '' ?>> Only Shorts</label>
      <label class="check"><input type="radio" name="download_mode" value="both" <?= $mode === 'both' ? 'checked' : '' ?>> Both videos and Shorts</label>
    </fieldset>
    <label>Maximum picture quality
      <select name="max_quality">
        <?php foreach ([0 => 'Best available', 2160 => '2160p', 1440 => '1440p', 1080 => '1080p', 720 => '720p', 480 => '480p', 360 => '360p'] as $h => $label): ?>
          <option value="<?= $h ?>" <?= (int)setting_fresh('max_quality') === $h ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Disk space limit (MB)
      <input type="number" name="disk_limit_mb" min="0" step="1" value="<?= e(setting_fresh('disk_limit_mb')) ?>">
      <span class="hint">0 = no limit. Used now: <?= e(fmt_bytes($used)) ?>.</span>
    </label>
    <label>Maximum videos per run
      <input type="number" name="max_per_run" min="0" step="1" value="<?= e(setting_fresh('max_per_run')) ?>">
      <span class="hint">0 = no limit. Keeps one run within the hosting's time limits.</span>
    </label>
    <div class="inline-actions"><button type="submit" class="btn primary">Save</button></div>
  </form>
  <form method="post" action="/settings" class="inline-actions top-gap">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="preview">
    <button type="submit" class="btn">Preview cleanup</button>
    <span class="hint">Lists what the cleaner would delete now, without deleting.</span>
  </form>
</section>

<section class="card" id="channels">
  <h2>Channels</h2>
  <?php if (!$channels): ?>
    <p class="muted">No channels yet. Add one below or import your old list.</p>
  <?php else: ?>
  <div class="table-wrap">
  <table class="tbl">
    <thead><tr><th>Name</th><th>Channel identifier</th><th>On</th><th>Order</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($channels as $i => $c): ?>
      <tr class="<?= (int)$c['enabled'] ? '' : 'paused' ?>">
        <td colspan="2">
          <form method="post" action="/settings" class="row-edit">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="channel_edit">
            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <input type="text" name="name" value="<?= e($c['name']) ?>" aria-label="Name" required>
            <input type="text" name="channel_id" value="<?= e($c['channel_id']) ?>" aria-label="Channel identifier" required class="mono">
            <button type="submit" class="btn small">Save</button>
          </form>
        </td>
        <td>
          <form method="post" action="/settings">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="channel_toggle">
            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button type="submit" class="btn small"><?= (int)$c['enabled'] ? 'Pause' : 'Resume' ?></button>
          </form>
        </td>
        <td class="nowrap">
          <?php foreach (['up' => '↑', 'down' => '↓'] as $dir => $sym): ?>
            <form method="post" action="/settings" class="inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="channel_move">
              <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
              <input type="hidden" name="dir" value="<?= $dir ?>">
              <button type="submit" class="btn small" aria-label="Move <?= $dir ?>" <?= ($dir === 'up' && $i === 0) || ($dir === 'down' && $i === count($channels) - 1) ? 'disabled' : '' ?>><?= $sym ?></button>
            </form>
          <?php endforeach; ?>
        </td>
        <td>
          <form method="post" action="/settings">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="channel_remove_ask">
            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button type="submit" class="btn small danger">Remove</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <form method="post" action="/settings" class="inline-actions">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="channel_sort">
    <button type="submit" class="btn small">Sort alphabetically</button>
    <span class="hint"><?= count($channels) ?> channel(s). They are processed in this order.</span>
  </form>
  <?php endif; ?>

  <h3>Add a channel</h3>
  <form method="post" action="/settings" class="form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="channel_add">
    <label>Channel link, @handle or identifier
      <input type="text" name="channel_input" placeholder="https://www.youtube.com/@name  or  UCxxxxxxxxxxxxxxxxxxxxxx" required>
    </label>
    <label>Display name <span class="muted">(optional when the link is recognised)</span>
      <input type="text" name="name" maxlength="120">
    </label>
    <div class="inline-actions"><button type="submit" class="btn primary">Add channel</button></div>
  </form>
</section>

<section class="card" id="account">
  <h2>Account</h2>
  <p class="muted">Signed in as <strong><?= e($user['username']) ?></strong>.</p>
  <form method="post" action="/settings" class="form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="change_username">
    <label>New username <input type="text" name="new_username" maxlength="64" required autocomplete="username"></label>
    <label>Current password <input type="password" name="current_password" required autocomplete="current-password"></label>
    <div class="inline-actions"><button type="submit" class="btn">Change username</button></div>
  </form>
  <form method="post" action="/settings" class="form top-gap">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="change_password">
    <label>Current password <input type="password" name="current_password" required autocomplete="current-password"></label>
    <label>New password <span class="muted">(at least <?= MIN_PASSWORD_LEN ?> characters)</span> <input type="password" name="new_password" required autocomplete="new-password"></label>
    <label>Repeat new password <input type="password" name="new_password2" required autocomplete="new-password"></label>
    <div class="inline-actions"><button type="submit" class="btn">Change password</button></div>
  </form>
</section>

<section class="card" id="cron">
  <h2>Scheduled run</h2>
  <p>Add <strong>one</strong> job to your hosting's scheduler (cron). It downloads new videos and then deletes old ones.</p>
  <h3>Command (recommended)</h3>
  <pre class="code"><?= e($cliCmd) ?></pre>
  <h3>Or, if the scheduler can only call a web address</h3>
  <pre class="code"><?= e($webUrl) ?></pre>
  <form method="post" action="/settings" class="inline-actions" data-confirm="Generate a new secret key? The old web address will stop working.">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="regen_key">
    <button type="submit" class="btn small">Generate a new secret key</button>
  </form>
  <p class="top-gap">Last scheduled run: <strong><?= e(fmt_dt($lastCron ?: null)) ?></strong></p>
  <h3>Tools on this server</h3>
  <ul class="plain">
    <li>Running programs from PHP: <strong class="<?= proc_available() ? 'okc' : 'errc' ?>"><?= proc_available() ? 'allowed' : 'blocked (downloads will not work)' ?></strong></li>
    <li>yt-dlp: <strong class="<?= $ytdlp ? 'okc' : 'errc' ?>"><?= $ytdlp ? e($ytdlp) : 'not found' ?></strong></li>
    <li>ffmpeg: <strong class="<?= $ffmpeg ? 'okc' : 'errc' ?>"><?= $ffmpeg ? e($ffmpeg) : 'not found' ?></strong></li>
  </ul>
  <form method="post" action="/settings" class="form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_tools">
    <label>yt-dlp path <span class="muted">(blank = auto-detect, also looks in app/data/bin)</span>
      <input type="text" name="yt_dlp_path" value="<?= e(setting_fresh('yt_dlp_path')) ?>" class="mono">
    </label>
    <label>ffmpeg path <span class="muted">(blank = auto-detect)</span>
      <input type="text" name="ffmpeg_path" value="<?= e(setting_fresh('ffmpeg_path')) ?>" class="mono">
    </label>
    <label>How often your scheduler runs the job (minutes)
      <input type="number" name="cron_interval_min" min="1" value="<?= e(setting_fresh('cron_interval_min')) ?>">
      <span class="hint">Only used to show "next run" on the empty Library page.</span>
    </label>
    <div class="inline-actions"><button type="submit" class="btn">Save</button></div>
  </form>
</section>

<section class="card" id="import">
  <h2>Import from the old app</h2>
  <p class="muted">One-time helpers. Paste the contents or upload the old files.</p>
  <h3>settings.json (channels, retention days, Shorts)</h3>
  <form method="post" action="/settings" enctype="multipart/form-data" class="form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="import_settings">
    <textarea name="settings_text" rows="5" placeholder="Paste settings.json here"></textarea>
    <input type="file" name="settings_file" accept=".json,application/json,text/plain">
    <div class="inline-actions"><button type="submit" class="btn">Import settings and channels</button></div>
  </form>
  <h3>data.json (catalogue of already downloaded videos)</h3>
  <p class="hint">First copy the old video and thumbnail files into <code>app/data/storage/</code>, then import the catalogue so they appear in the Library.</p>
  <form method="post" action="/settings" enctype="multipart/form-data" class="form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="import_catalogue">
    <textarea name="catalogue_text" rows="5" placeholder="Paste data.json here"></textarea>
    <input type="file" name="catalogue_file" accept=".json,application/json,text/plain">
    <div class="inline-actions"><button type="submit" class="btn">Import catalogue</button></div>
  </form>
</section>
<?php
    page_end();
}
