<?php
declare(strict_types=1);

function page_setup(string $method): void
{
    // Permanently closed once an account exists.
    if (account_exists()) {
        redirect('/login');
    }
    $username = '';
    $error = null;

    if ($method === 'POST') {
        csrf_check();
        $username = trim((string)($_POST['username'] ?? ''));
        $pw = (string)($_POST['password'] ?? '');
        $pw2 = (string)($_POST['password2'] ?? '');
        $error = validate_username($username) ?? validate_new_password($pw, $pw2);
        if ($error === null) {
            try {
                db()->beginTransaction();
                // Re-check inside the transaction so two simultaneous requests can't both create an account.
                if (account_exists()) {
                    db()->rollBack();
                    redirect('/login');
                }
                $uid = create_account($username, $pw);
                db()->commit();
            } catch (Throwable $e) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                $uid = 0;
                $error = 'Could not create the account. Check that the app/data folder is writable.';
            }
            if ($error === null) {
                ensure_cron_key();
                login_session($uid, false);
                flash('ok', 'Account created. Welcome!');
                redirect('/settings');
            }
        }
    }

    page_start('Create your account', '', false);
    ?>
<h1>Create your account</h1>
<p class="muted">This is a private library. Create the single owner account now. This page closes permanently once the account exists.</p>
<?php if ($error): ?><div class="msg err"><?= e($error) ?></div><?php endif; ?>
<form method="post" action="/setup" class="card form" autocomplete="off">
  <?= csrf_field() ?>
  <label>Username
    <input type="text" name="username" value="<?= e($username) ?>" maxlength="64" required autofocus autocomplete="username">
  </label>
  <label>Password <span class="muted">(at least <?= MIN_PASSWORD_LEN ?> characters)</span>
    <input type="password" name="password" required autocomplete="new-password">
  </label>
  <label>Repeat password
    <input type="password" name="password2" required autocomplete="new-password">
  </label>
  <button type="submit" class="btn primary">Create account</button>
</form>
<?php
    page_end();
}

function page_login(string $method): void
{
    if (!account_exists()) {
        redirect('/setup');
    }
    if (current_user()) {
        redirect(safe_local_path($_GET['next'] ?? '/', '/'));
    }
    $next = safe_local_path($_GET['next'] ?? ($_POST['next'] ?? '/'), '/');
    $error = null;
    $username = '';
    $ip = client_ip();

    if ($method === 'POST') {
        csrf_check();
        $username = trim((string)($_POST['username'] ?? ''));
        $pw = (string)($_POST['password'] ?? '');
        $wait = login_blocked_seconds($ip);
        if ($wait > 0) {
            $error = 'Too many failed attempts. Try again in about ' . max(1, (int)ceil($wait / 60)) . ' minute(s).';
        } else {
            $u = db_one('SELECT * FROM users WHERE username = ?', [$username]);
            // Always verify against a hash so timing doesn't reveal whether the username exists.
            $hash = $u['password_hash'] ?? password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
            $ok = password_verify($pw, $hash) && $u;
            if ($ok) {
                login_clear_failures($ip);
                if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                    db_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
                }
                login_session((int)$u['id'], !empty($_POST['remember']));
                redirect($next);
            }
            login_record_failure($ip);
            $error = login_blocked_seconds($ip) > 0
                ? 'Too many failed attempts. Try again in about ' . (int)ceil(LOCKOUT_SECONDS / 60) . ' minute(s).'
                : 'Invalid username or password.';
        }
    }

    page_start('Log in', '', false);
    ?>
<h1>Log in</h1>
<?php if ($error): ?><div class="msg err"><?= e($error) ?></div><?php endif; ?>
<form method="post" action="/login" class="card form">
  <?= csrf_field() ?>
  <input type="hidden" name="next" value="<?= e($next) ?>">
  <label>Username
    <input type="text" name="username" value="<?= e($username) ?>" required autofocus autocomplete="username">
  </label>
  <label>Password
    <input type="password" name="password" required autocomplete="current-password">
  </label>
  <label class="check"><input type="checkbox" name="remember" value="1"> Remember me for 30 days</label>
  <button type="submit" class="btn primary">Log in</button>
</form>
<?php
    page_end();
}
