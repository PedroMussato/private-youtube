<?php
declare(strict_types=1);

/** HTML-escape. Every piece of text from YouTube goes through this. */
function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now_utc(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

function fmt_bytes(int $b): string
{
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $f = (float)$b;
    while ($f >= 1024 && $i < count($u) - 1) {
        $f /= 1024;
        $i++;
    }
    return ($i === 0 ? (string)(int)$f : number_format($f, 1)) . ' ' . $u[$i];
}

function fmt_duration(int $s): string
{
    if ($s < 60) {
        return $s . 's';
    }
    $m = intdiv($s, 60);
    $s %= 60;
    if ($m < 60) {
        return $m . 'm ' . $s . 's';
    }
    return intdiv($m, 60) . 'h ' . ($m % 60) . 'm';
}

/** Show an ISO timestamp in a readable way (UTC). */
function fmt_dt(?string $iso): string
{
    if (!$iso) {
        return '—';
    }
    try {
        $d = new DateTimeImmutable($iso);
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i') . ' UTC';
    } catch (Throwable $e) {
        return $iso;
    }
}

function parse_iso(?string $iso): ?DateTimeImmutable
{
    if ($iso === null || trim($iso) === '') {
        return null;
    }
    try {
        return new DateTimeImmutable($iso); // understands "Z" and offsets
    } catch (Throwable $e) {
        return null;
    }
}

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'cli';
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function base_url(string $path = ''): string
{
    return '/' . ltrim($path, '/');
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

/** Only allow redirects to local paths (prevents open redirect). */
function safe_local_path(?string $p, string $default = '/'): string
{
    if ($p === null || $p === '' || $p[0] !== '/' || str_starts_with($p, '//') || str_contains($p, "\\") || preg_match('/[\r\n]/', $p)) {
        return $default;
    }
    return $p;
}

/* ---------- Flash messages ---------- */

function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['t' => $type, 'm' => $msg];
}

function flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(403);
        exit('Invalid or missing security token. Go back, reload the page and try again.');
    }
}

function require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        exit('Method not allowed');
    }
    csrf_check();
}

/** Safe file-name check: YouTube video ids and our own file names only. */
function valid_video_id(string $id): bool
{
    return (bool)preg_match('/^[A-Za-z0-9_-]{6,20}$/', $id);
}

function valid_channel_id(string $id): bool
{
    return (bool)preg_match('/^UC[A-Za-z0-9_-]{22}$/', $id);
}

function log_line(string $s): void
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDOUT, $s . PHP_EOL);
    }
}
