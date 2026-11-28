<?php
declare(strict_types=1);

const YT_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

/* ---------- HTTP ---------- */

/** @return array{ok:bool,status:int,body:string,error:string,headers:string} */
function http_get(string $url, int $timeout = 10, bool $follow = true, bool $headOnly = false): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => min($timeout, 10),
        CURLOPT_USERAGENT      => YT_UA,
        CURLOPT_HEADER         => true,
        CURLOPT_NOBODY         => $headOnly,
        CURLOPT_HTTPHEADER     => ['Accept-Language: en-US,en;q=0.9'],
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hsize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if ($raw === false) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $err ?: 'request failed', 'headers' => ''];
    }
    return [
        'ok'      => $status >= 200 && $status < 400,
        'status'  => $status,
        'body'    => (string)substr((string)$raw, $hsize),
        'error'   => $status >= 400 ? 'HTTP ' . $status : '',
        'headers' => (string)substr((string)$raw, 0, $hsize),
    ];
}

/* ---------- Feed ---------- */

/**
 * Public upload list of a channel (Atom feed).
 * @return array{ok:bool,error:string,videos:array<int,array<string,string>>}
 */
function fetch_channel_feed(string $channelId, int $timeout = 10): array
{
    $r = http_get('https://www.youtube.com/feeds/videos.xml?channel_id=' . rawurlencode($channelId), $timeout);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => $r['error'] ?: 'HTTP ' . $r['status'], 'videos' => []];
    }
    return parse_feed_xml($r['body']);
}

function parse_feed_xml(string $xml): array
{
    $prev = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if ($doc === false) {
        return ['ok' => false, 'error' => 'Invalid feed XML', 'videos' => []];
    }
    $ns = $doc->getNamespaces(true);
    $out = [];
    foreach ($doc->entry as $entry) {
        $yt = isset($ns['yt']) ? $entry->children($ns['yt']) : null;
        $media = isset($ns['media']) ? $entry->children($ns['media']) : null;
        $link = '';
        foreach ($entry->link as $l) {
            $attrs = $l->attributes();
            if ((string)($attrs['rel'] ?? 'alternate') === 'alternate') {
                $link = (string)$attrs['href'];
                break;
            }
        }
        $thumb = '';
        if ($media && isset($media->group->thumbnail)) {
            $thumb = (string)$media->group->thumbnail->attributes()['url'];
        }
        $out[] = [
            'video_id'      => $yt ? trim((string)$yt->videoId) : '',
            'published'     => trim((string)$entry->published),
            'link'          => trim($link),
            'title'         => trim((string)$entry->title),
            'channel_name'  => trim((string)($entry->author->name ?? '')),
            'thumbnail_url' => trim($thumb),
        ];
    }
    return ['ok' => true, 'error' => '', 'videos' => $out];
}

/* ---------- Shorts detection ---------- */

function link_is_short(string $link): bool
{
    return (bool)preg_match('#/shorts/#i', $link);
}

/**
 * Fallback probe: youtube.com/shorts/<id> answers 200 for Shorts and redirects
 * (30x) to /watch for regular videos. Returns null if undecidable.
 */
function probe_is_short(string $videoId): ?bool
{
    $r = http_get('https://www.youtube.com/shorts/' . rawurlencode($videoId), 10, false, true);
    if ($r['status'] === 200) {
        return true;
    }
    if ($r['status'] >= 300 && $r['status'] < 400) {
        return false;
    }
    return null;
}

/* ---------- Channel input ---------- */

/**
 * Accepts a UC… id, a /channel/UC… link or an @handle (link or bare).
 * @return array{id:?string,name:?string,error:?string}
 */
function resolve_channel_input(string $input): array
{
    $input = trim($input);
    if ($input === '') {
        return ['id' => null, 'name' => null, 'error' => 'Enter a channel link, @handle or identifier.'];
    }
    if (valid_channel_id($input)) {
        return ['id' => $input, 'name' => null, 'error' => null];
    }
    if (preg_match('#/channel/(UC[A-Za-z0-9_-]{22})#', $input, $m)) {
        return ['id' => $m[1], 'name' => null, 'error' => null];
    }
    $handle = null;
    if (preg_match('#youtube\.com/(@[A-Za-z0-9._-]+)#i', $input, $m)) {
        $handle = $m[1];
    } elseif (preg_match('/^@[A-Za-z0-9._-]+$/', $input)) {
        $handle = $input;
    }
    if ($handle === null) {
        return ['id' => null, 'name' => null, 'error' => 'Could not find a channel identifier in that text.'];
    }
    $r = http_get('https://www.youtube.com/' . rawurlencode($handle), 10);
    if (!$r['ok']) {
        return ['id' => null, 'name' => null, 'error' => 'Could not look up ' . $handle . ' (' . ($r['error'] ?: 'error') . '). Enter the channel identifier (UC…) instead.'];
    }
    $id = null;
    if (preg_match('#<link rel="canonical" href="https://www\.youtube\.com/channel/(UC[A-Za-z0-9_-]{22})"#', $r['body'], $m)) {
        $id = $m[1];
    } elseif (preg_match('#"(?:externalId|channelId)":"(UC[A-Za-z0-9_-]{22})"#', $r['body'], $m)) {
        $id = $m[1];
    }
    if ($id === null) {
        return ['id' => null, 'name' => null, 'error' => 'YouTube did not reveal the identifier for ' . $handle . '. Enter the channel identifier (UC…) instead.'];
    }
    $name = null;
    if (preg_match('#<meta property="og:title" content="([^"]+)"#', $r['body'], $m)) {
        $name = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return ['id' => $id, 'name' => $name, 'error' => null];
}

/** Ask YouTube once whether the channel exists. Returns [exists|null, name|null]. */
function check_channel_exists(string $channelId): array
{
    $feed = fetch_channel_feed($channelId, 10);
    if (!$feed['ok']) {
        return [str_contains($feed['error'], '404') ? false : null, null];
    }
    $name = null;
    if (!empty($feed['videos'][0]['channel_name'])) {
        $name = $feed['videos'][0]['channel_name'];
    }
    return [true, $name];
}

/* ---------- Tools (yt-dlp / ffmpeg) ---------- */

function find_binary(string $name, string $configured = ''): ?string
{
    $candidates = [];
    if ($configured !== '') {
        $candidates[] = $configured;
    }
    $candidates[] = BIN_DIR . '/' . $name;
    foreach (['/usr/local/bin/', '/usr/bin/', '/opt/bin/'] as $dir) {
        $candidates[] = $dir . $name;
    }
    $home = getenv('HOME');
    if ($home) {
        $candidates[] = $home . '/.local/bin/' . $name;
        $candidates[] = $home . '/bin/' . $name;
    }
    foreach ($candidates as $c) {
        if (is_file($c) && is_executable($c)) {
            return $c;
        }
    }
    if (function_exists('shell_exec') && !str_contains((string)ini_get('disable_functions'), 'shell_exec')) {
        $p = trim((string)@shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));
        if ($p !== '' && is_executable($p)) {
            return $p;
        }
    }
    return null;
}

function proc_available(): bool
{
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    return function_exists('proc_open') && !in_array('proc_open', $disabled, true);
}

/**
 * Run a command with a hard time limit. Output (stdout+stderr) is captured.
 * @return array{code:int,out:string,timeout:bool}
 */
function run_command(array $argv, int $timeoutSec, ?string $cwd = null): array
{
    $cmd = implode(' ', array_map('escapeshellarg', $argv));
    $desc = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $desc, $pipes, $cwd);
    if (!is_resource($proc)) {
        return ['code' => -1, 'out' => 'Could not start process', 'timeout' => false];
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $start = time();
    $timedOut = false;
    while (true) {
        $st = proc_get_status($proc);
        $out .= (string)stream_get_contents($pipes[1]);
        $out .= (string)stream_get_contents($pipes[2]);
        if (strlen($out) > 200000) {
            $out = substr($out, -100000);
        }
        if (!$st['running']) {
            break;
        }
        if (time() - $start > $timeoutSec) {
            $timedOut = true;
            // terminate process group as best we can
            @proc_terminate($proc, 15);
            usleep(500000);
            @proc_terminate($proc, 9);
            break;
        }
        usleep(200000);
    }
    $out .= (string)stream_get_contents($pipes[1]);
    $out .= (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if (isset($st['exitcode']) && $st['exitcode'] >= 0 && !$st['running']) {
        $code = $st['exitcode'];
    }
    return ['code' => $timedOut ? -2 : (int)$code, 'out' => trim($out), 'timeout' => $timedOut];
}

/**
 * Download the best video+audio into $destFile (mp4). Returns null on success or an error text.
 */
function download_video_file(string $videoId, string $link, string $destFile, int $maxHeight, int $timeoutSec, string $ytdlp, ?string $ffmpeg): ?string
{
    $fmt = $maxHeight > 0
        ? "bv*[height<={$maxHeight}]+ba/b[height<={$maxHeight}]/b"
        : 'bv*+ba/b';
    $argv = [
        $ytdlp,
        '--no-playlist', '--no-warnings', '--no-progress', '--newline',
        '--socket-timeout', '30', '--retries', '3',
        '-f', $fmt,
        '--merge-output-format', 'mp4',
        '-o', $destFile,
    ];
    if ($ffmpeg) {
        $argv[] = '--ffmpeg-location';
        $argv[] = $ffmpeg;
    }
    $argv[] = $link !== '' ? $link : 'https://www.youtube.com/watch?v=' . $videoId;
    $r = run_command($argv, $timeoutSec);
    if ($r['timeout']) {
        return 'Download timed out after ' . $timeoutSec . 's';
    }
    if ($r['code'] !== 0) {
        $lines = array_filter(array_map('trim', explode("\n", $r['out'])));
        $last = $lines ? end($lines) : 'yt-dlp exited with code ' . $r['code'];
        return mb_substr($last, 0, 400);
    }
    if (!is_file($destFile) || filesize($destFile) === 0) {
        return 'yt-dlp finished but no output file was produced';
    }
    return null;
}

function download_thumbnail(string $url, string $destFile, string $videoId): ?string
{
    $urls = [];
    if ($url !== '' && preg_match('#^https://[^/]*(ytimg\.com|ggpht\.com|youtube\.com)/#i', $url)) {
        $urls[] = $url;
    }
    $urls[] = 'https://i.ytimg.com/vi/' . rawurlencode($videoId) . '/hqdefault.jpg';
    $last = 'no thumbnail address';
    foreach ($urls as $u) {
        $r = http_get($u, 20);
        if ($r['ok'] && strlen($r['body']) > 200) {
            if (file_put_contents($destFile, $r['body']) !== false) {
                return null;
            }
            $last = 'could not write thumbnail file';
        } else {
            $last = $r['error'] ?: 'empty response';
        }
    }
    return $last;
}
