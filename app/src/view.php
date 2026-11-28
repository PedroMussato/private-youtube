<?php
declare(strict_types=1);

/** Shared page layout. Pages call page_start() ... page_end(). */

function security_headers(): void
{
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; media-src 'self'; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function page_start(string $title, string $active = '', bool $withNav = true): void
{
    security_headers();
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="color-scheme" content="dark">
<title><?= e($title) ?> · My Videos</title>
<link rel="stylesheet" href="/assets/style.css">
<script src="/assets/app.js" defer></script>
</head>
<body class="<?= $withNav ? '' : 'plain' ?>">
<?php if ($withNav): ?>
<header class="top">
  <a class="brand" href="/">My Videos</a>
  <nav>
    <a href="/" class="<?= $active === 'library' ? 'on' : '' ?>">Library</a>
    <a href="/settings" class="<?= $active === 'settings' ? 'on' : '' ?>">Settings</a>
    <a href="/activity" class="<?= $active === 'activity' ? 'on' : '' ?>">Activity</a>
  </nav>
  <form method="post" action="/logout" class="logout">
    <?= csrf_field() ?>
    <button type="submit" class="link">Log out</button>
  </form>
</header>
<?php endif; ?>
<main class="<?= $withNav ? 'wrap' : 'narrow' ?>">
<?php foreach (flashes() as $f): ?>
  <div class="msg <?= e($f['t']) ?>" role="status"><?= e($f['m']) ?></div>
<?php endforeach;
}

function page_end(): void
{
    ?>
</main>
</body>
</html>
<?php
}
