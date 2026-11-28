<?php
declare(strict_types=1);

/** Front controller: every web request is routed here by public/index.php. */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/view.php';
require_once __DIR__ . '/importer.php';
require_once __DIR__ . '/media.php';
require_once APP_DIR . '/web/auth_pages.php';
require_once APP_DIR . '/web/library.php';
require_once APP_DIR . '/web/settings_page.php';
require_once APP_DIR . '/web/activity.php';

function web_dispatch(): void
{
    session_boot();

    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $path = '/' . trim($path, '/');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // ---- Public routes (only while appropriate) ----
    if ($path === '/setup') {
        page_setup($method);
        return;
    }
    if ($path === '/login') {
        page_login($method);
        return;
    }

    // ---- Everything else needs the owner ----
    $user = require_login();

    // Static asset names are served by the web server directly; anything else lands here.
    if (preg_match('#^/media/(video|thumb)/([A-Za-z0-9_-]{6,20})$#', $path, $m)) {
        serve_media($m[1], $m[2]);
        return;
    }

    switch ($path) {
        case '/':
            page_library();
            return;
        case '/logout':
            require_post();
            session_logout();
            session_start();
            flash('ok', 'You have been logged out.');
            redirect('/login');
        case '/video/delete':
            action_delete_video();
            return;
        case '/settings':
            page_settings($method, $user);
            return;
        case '/activity':
            page_activity($method);
            return;
        case '/activity/lines':
            activity_lines_fragment();
            return;
    }

    http_response_code(404);
    page_start('Not found', '');
    echo '<h1>Not found</h1><p><a href="/">Back to the library</a></p>';
    page_end();
}
