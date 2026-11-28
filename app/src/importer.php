<?php
declare(strict_types=1);

/**
 * One-time import helpers for the old Python app (settings.json / data.json).
 * The old file layouts are not known exactly, so these read several plausible
 * shapes and report what they understood.
 */

function importer_first(array $a, array $keys): mixed
{
    foreach ($keys as $k) {
        foreach ($a as $ak => $av) {
            if (is_string($ak) && strcasecmp($ak, $k) === 0) {
                return $av;
            }
        }
    }
    return null;
}

function importer_truthy(mixed $v): ?bool
{
    if (is_bool($v)) {
        return $v;
    }
    if (is_int($v)) {
        return $v !== 0;
    }
    if (is_string($v)) {
        $l = strtolower(trim($v));
        if (in_array($l, ['true', '1', 'yes', 'sim', 'on'], true)) {
            return true;
        }
        if (in_array($l, ['false', '0', 'no', 'nao', 'não', 'off'], true)) {
            return false;
        }
    }
    return null;
}

/** Pull (name, id) pairs out of whatever shape the channel list has. */
function importer_collect_channels(mixed $node, array &$out, ?string $nameHint = null): void
{
    if (is_string($node)) {
        if (preg_match('/UC[A-Za-z0-9_-]{22}/', $node, $m)) {
            $out[$m[0]] = $nameHint ?? '';
        }
        return;
    }
    if (!is_array($node)) {
        return;
    }
    // {"name": "...", "id": "UC..."} style record
    $id = importer_first($node, ['channel_id', 'channelId', 'id', 'canal_id', 'identifier']);
    $name = importer_first($node, ['name', 'nome', 'title', 'channel_name', 'display_name']);
    if (is_string($id) && preg_match('/UC[A-Za-z0-9_-]{22}/', $id, $m)) {
        $out[$m[0]] = is_string($name) ? $name : ($nameHint ?? '');
        return;
    }
    foreach ($node as $k => $v) {
        // {"Channel name": "UC..."} dictionary style
        if (is_string($k) && is_string($v) && preg_match('/UC[A-Za-z0-9_-]{22}/', $v, $m)) {
            $out[$m[0]] = $k;
        } elseif (is_string($k) && is_string($v) === false) {
            importer_collect_channels($v, $out, $k);
        } else {
            importer_collect_channels($v, $out, null);
        }
    }
}

/** @return array{ok:bool,message:string} */
function import_old_settings(string $raw): array
{
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        // Not JSON: still try to pick channel ids out of plain text.
        $data = ['channels' => $raw];
    }
    $notes = [];

    $days = importer_first($data, ['retention_days', 'retentionDays', 'dias_retencao', 'dias', 'days', 'retention']);
    if (is_numeric($days) && (int)$days >= 0) {
        setting_set('retention_days', (string)(int)$days);
        $notes[] = 'retention ' . (int)$days . ' day(s)';
    }

    $shorts = importer_truthy(importer_first($data, ['shorts', 'download_shorts', 'include_shorts', 'baixar_shorts', 'shorts_enabled']));
    if ($shorts !== null) {
        setting_set('download_mode', $shorts ? 'both' : 'videos');
        $notes[] = $shorts ? 'videos and Shorts' : 'regular videos only';
    }

    $found = [];
    $chNode = importer_first($data, ['channels', 'canais', 'channel_ids', 'channel_list']);
    importer_collect_channels($chNode ?? $data, $found);

    $added = 0;
    $dupes = 0;
    $pos = (int)db_val('SELECT COALESCE(MAX(position), 0) FROM channels');
    foreach ($found as $cid => $name) {
        if (db_val('SELECT 1 FROM channels WHERE channel_id = ?', [$cid])) {
            $dupes++;
            continue;
        }
        $pos++;
        db_exec('INSERT INTO channels(name, channel_id, enabled, position) VALUES(?,?,1,?)', [$name !== '' ? mb_substr($name, 0, 120) : $cid, $cid, $pos]);
        $added++;
    }
    if ($added || $dupes) {
        $notes[] = "{$added} channel(s) added" . ($dupes ? ", {$dupes} already present" : '');
    }

    if (!$notes) {
        return ['ok' => false, 'message' => 'Nothing recognisable was found in that file. Channels need identifiers starting with UC.'];
    }
    return ['ok' => true, 'message' => 'Imported: ' . implode('; ', $notes) . '.'];
}

function importer_short_id(string $id): string
{
    $id = trim($id);
    if (preg_match('/([A-Za-z0-9_-]{11})$/', $id, $m)) {
        return $m[1];     // handles "yt:video:ID" and similar prefixes
    }
    return $id;
}

function importer_find_file(string $id, array $exts, bool $loose): string
{
    foreach ($exts as $x) {
        if (is_file(STORAGE_DIR . '/' . $id . '.' . $x)) {
            return $id . '.' . $x;
        }
    }
    if ($loose) {
        foreach ($exts as $x) {
            $g = glob(STORAGE_DIR . '/*' . $id . '*.' . $x) ?: [];
            if ($g) {
                return basename($g[0]);
            }
        }
    }
    return '';
}

/** @return array{ok:bool,message:string} */
function import_old_catalogue(string $raw): array
{
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'message' => 'That is not valid JSON.'];
    }
    $list = $data;
    foreach (['videos', 'items', 'data', 'catalogue', 'catalog'] as $k) {
        if (isset($data[$k]) && is_array($data[$k])) {
            $list = $data[$k];
            break;
        }
    }
    $added = 0;
    $already = 0;
    $noFile = 0;
    foreach ($list as $key => $rec) {
        if (!is_array($rec)) {
            continue;
        }
        $rawId = importer_first($rec, ['video_id', 'videoId', 'id', 'yt_videoid']);
        if (!is_string($rawId) || $rawId === '') {
            $rawId = is_string($key) ? $key : '';
        }
        $id = importer_short_id((string)$rawId);
        if (!valid_video_id($id)) {
            continue;
        }
        if (db_val('SELECT 1 FROM videos WHERE video_id = ?', [$id])) {
            $already++;
            continue;
        }
        $vfile = importer_find_file($id, ['mp4', 'mkv', 'webm', 'mov', 'm4v'], false);
        $tfile = importer_find_file($id, ['jpg', 'jpeg', 'png', 'webp'], true);
        if ($vfile === '') {
            $noFile++;
            continue; // nothing to play, so it would show up broken
        }
        $title = importer_first($rec, ['title', 'titulo']);
        $chan = importer_first($rec, ['channel_name', 'channel', 'canal', 'author', 'autor']);
        $pub = importer_first($rec, ['published', 'publicado', 'date', 'data', 'published_at']);
        $link = importer_first($rec, ['link', 'url']);
        $thumbUrl = importer_first($rec, ['thumbnail', 'thumb', 'thumbnail_url', 'miniatura']);
        $short = importer_truthy(importer_first($rec, ['is_short', 'short', 'shorts']));
        if ($short === null && is_string($link)) {
            $short = link_is_short($link);
        }
        db_exec(
            'INSERT INTO videos(video_id, title, channel_name, channel_id, published, link, thumbnail_url, is_short, video_file, thumb_file, video_size, thumb_size, saved_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $id, is_string($title) && $title !== '' ? $title : $id, is_string($chan) ? $chan : '', '',
                is_string($pub) ? $pub : null, is_string($link) ? $link : '', is_string($thumbUrl) ? $thumbUrl : '',
                $short ? 1 : 0, $vfile, $tfile, (int)@filesize(STORAGE_DIR . '/' . $vfile),
                $tfile !== '' ? (int)@filesize(STORAGE_DIR . '/' . $tfile) : 0, now_utc(),
            ]
        );
        $added++;
    }
    $msg = "Catalogue import: {$added} added";
    if ($already) {
        $msg .= ", {$already} already present";
    }
    if ($noFile) {
        $msg .= ", {$noFile} skipped because the video file was not found in app/data/storage";
    }
    return ['ok' => $added > 0 || $already > 0, 'message' => $msg . '.'];
}
