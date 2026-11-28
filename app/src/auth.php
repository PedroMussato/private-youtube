<?php
declare(strict_types=1);

const SESSION_NAME = 'ytlib_sid';
const IDLE_TIMEOUT = 7200;            // 2 h inactivity when "remember me" is off
const REMEMBER_TIME = 2592000;        // 30 days
const MAX_FAILED_LOGINS = 5;
const LOCKOUT_SECONDS = 900;          // 15 min
const MIN_PASSWORD_LEN = 8;

function session_boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $dir = DATA_DIR . '/sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)(REMEMBER_TIME + 86400));
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_save_path($dir);
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    // Expire idle sessions.
    if (!empty($_SESSION['uid'])) {
        $limit = !empty($_SESSION['remember']) ? REMEMBER_TIME : IDLE_TIMEOUT;
        if (time() - (int)($_SESSION['last'] ?? 0) > $limit) {
            session_logout(false);
            session_start();
            flash('info', 'You were logged out after a period of inactivity.');
        } else {
            $_SESSION['last'] = time();
        }
    }
}

function account_exists(): bool
{
    return (int)db_val('SELECT COUNT(*) FROM users') > 0;
}

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    return db_one('SELECT id, username FROM users WHERE id = ?', [(int)$_SESSION['uid']]);
}

function login_session(int $uid, bool $remember): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = $uid;
    $_SESSION['remember'] = $remember ? 1 : 0;
    $_SESSION['last'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    if ($remember) {
        setcookie(SESSION_NAME, session_id(), [
            'expires'  => time() + REMEMBER_TIME,
            'path'     => '/',
            'secure'   => is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

function session_logout(bool $destroyCookie = true): void
{
    $_SESSION = [];
    if ($destroyCookie && ini_get('session.use_cookies')) {
        setcookie(SESSION_NAME, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/** Gate: everything except setup/login needs a logged-in owner. */
function require_login(): array
{
    if (!account_exists()) {
        redirect('/setup');
    }
    $u = current_user();
    if (!$u) {
        $next = $_SERVER['REQUEST_URI'] ?? '/';
        redirect('/login?next=' . rawurlencode(safe_local_path($next)));
    }
    return $u;
}

/* ---------- Brute-force protection ---------- */

function login_blocked_seconds(string $ip): int
{
    $since = time() - LOCKOUT_SECONDS;
    db_exec('DELETE FROM login_attempts WHERE at < ?', [$since]);
    $rows = db_all('SELECT at FROM login_attempts WHERE ip = ? AND at >= ? ORDER BY at ASC', [$ip, $since]);
    if (count($rows) < MAX_FAILED_LOGINS) {
        return 0;
    }
    $oldestCounted = (int)$rows[count($rows) - MAX_FAILED_LOGINS]['at'];
    return max(0, $oldestCounted + LOCKOUT_SECONDS - time());
}

function login_record_failure(string $ip): void
{
    db_exec('INSERT INTO login_attempts(ip, at) VALUES(?, ?)', [$ip, time()]);
}

function login_clear_failures(string $ip): void
{
    db_exec('DELETE FROM login_attempts WHERE ip = ?', [$ip]);
}

/* ---------- Account ---------- */

function validate_new_password(string $pw, string $confirm): ?string
{
    if (mb_strlen($pw) < MIN_PASSWORD_LEN) {
        return 'The password must have at least ' . MIN_PASSWORD_LEN . ' characters.';
    }
    if ($pw !== $confirm) {
        return 'The two passwords do not match.';
    }
    return null;
}

function validate_username(string $u): ?string
{
    if (trim($u) === '') {
        return 'The username cannot be empty.';
    }
    if (mb_strlen($u) > 64) {
        return 'The username is too long (max 64 characters).';
    }
    return null;
}

function create_account(string $username, string $password): int
{
    db_exec('INSERT INTO users(username, password_hash, created_at) VALUES(?, ?, ?)', [
        trim($username),
        password_hash($password, PASSWORD_DEFAULT),
        now_utc(),
    ]);
    return (int)db()->lastInsertId();
}
