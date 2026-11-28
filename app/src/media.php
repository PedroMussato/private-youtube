<?php
declare(strict_types=1);

/**
 * Serve a saved video or thumbnail to the logged-in owner, with HTTP Range
 * support so seeking works (including on phones). Only files recorded in the
 * catalogue can be requested; the file name comes from the database, never
 * from the URL.
 */
function serve_media(string $kind, string $videoId): void
{
    if (!valid_video_id($videoId)) {
        http_response_code(404);
        exit;
    }
    $row = db_one('SELECT video_file, thumb_file FROM videos WHERE video_id = ?', [$videoId]);
    if (!$row) {
        http_response_code(404);
        exit;
    }
    $name = basename((string)($kind === 'video' ? $row['video_file'] : $row['thumb_file']));
    $path = STORAGE_DIR . '/' . $name;
    if ($name === '' || !is_file($path)) {
        http_response_code(404);
        exit;
    }

    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $types = [
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska', 'mov' => 'video/quicktime',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
    ];
    $mime = $types[$ext] ?? 'application/octet-stream';

    // Release the session lock so a seek doesn't wait for the previous request.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    @set_time_limit(0);
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }

    $size = (int)filesize($path);
    $mtime = (int)filemtime($path);
    $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';

    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=3600');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('ETag: ' . $etag);
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Disposition: inline');

    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag && !isset($_SERVER['HTTP_RANGE'])) {
        http_response_code(304);
        exit;
    }

    $start = 0;
    $end = $size - 1;
    $partial = false;

    if (isset($_SERVER['HTTP_RANGE'])) {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) || ($m[1] === '' && $m[2] === '')) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        if ($m[1] === '') {                       // suffix: last N bytes
            $n = (int)$m[2];
            $start = max(0, $size - $n);
        } else {
            $start = (int)$m[1];
            if ($m[2] !== '') {
                $end = min((int)$m[2], $size - 1);
            }
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $partial = true;
    }

    $length = $end - $start + 1;
    if ($partial) {
        http_response_code(206);
        header("Content-Range: bytes {$start}-{$end}/{$size}");
    }
    header('Content-Length: ' . $length);

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        exit;
    }

    $fh = fopen($path, 'rb');
    if (!$fh) {
        exit;
    }
    fseek($fh, $start);
    $left = $length;
    while ($left > 0 && !feof($fh) && !connection_aborted()) {
        $chunk = fread($fh, (int)min(262144, $left));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        $left -= strlen($chunk);
        flush();
    }
    fclose($fh);
    exit;
}
