<?php
declare(strict_types=1);

/**
 * Album track lists, fetched once per album from public databases (no API keys) and cached in items.tracks (JSON).
 *   1) Deezer  2) MusicBrainz (fallback)
 */

/** @return string[] track titles in album order (empty if none found) */
function rex_find_tracks(string $title, string $artist): array
{
    $t = rex_tracks_deezer($title, $artist);
    return $t ?: rex_tracks_musicbrainz($title, $artist);
}

function rex_tracks_clean(array $names): array
{
    $out = [];
    foreach ($names as $n) {
        $n = trim(preg_replace('/\s+/u', ' ', (string)$n));
        if ($n !== '' && mb_strlen($n) <= 200) {
            $out[] = $n;
        }
        if (count($out) >= 80) {
            break;
        }
    }
    return $out;
}

function rex_tracks_deezer(string $title, string $artist): array
{
    $strip = fn(string $s) => trim(str_replace('"', ' ', $s));
    $body = rex_http_get('https://api.deezer.com/search/album?' . http_build_query([
        'q' => 'artist:"' . $strip($artist) . '" album:"' . $strip($title) . '"', 'limit' => 10,
    ]));
    $want = rex_norm($title);
    $by   = rex_norm($artist);
    $best = null;
    foreach ((json_decode((string)$body, true)['data'] ?? []) as $r) {
        $n  = rex_norm((string)($r['title'] ?? ''));
        $ar = rex_norm((string)($r['artist']['name'] ?? ''));
        $artistOk = $by === '' || str_contains($ar, $by) || str_contains($by, $ar);
        if ($artistOk && $n === $want) { $best = $r; break; }
        if ($best === null && $artistOk && $n !== '' && (str_contains($n, $want) || str_contains($want, $n))) { $best = $r; }
    }
    $id = (int)($best['id'] ?? 0);
    if (!$id) {
        return [];
    }
    $tb = rex_http_get('https://api.deezer.com/album/' . $id . '/tracks?limit=100');
    return rex_tracks_clean(array_column((json_decode((string)$tb, true)['data'] ?? []), 'title'));
}

function rex_tracks_musicbrainz(string $title, string $artist): array
{
    $esc = fn(string $s) => str_replace(['\\', '"'], ['\\\\', '\\"'], $s);
    $q = 'release:"' . $esc($title) . '"' . ($artist !== '' ? ' AND artist:"' . $esc($artist) . '"' : '') . ' AND status:official';
    $body = rex_http_get('https://musicbrainz.org/ws/2/release?' . http_build_query(['query' => $q, 'fmt' => 'json', 'limit' => 5]));
    $id = '';
    foreach ((json_decode((string)$body, true)['releases'] ?? []) as $r) {
        if (rex_norm((string)($r['title'] ?? '')) === rex_norm($title) && preg_match('/^[0-9a-f\-]{36}$/i', (string)($r['id'] ?? ''))) {
            $id = (string)$r['id'];
            break;
        }
    }
    if ($id === '') {
        return [];
    }
    $rb = rex_http_get('https://musicbrainz.org/ws/2/release/' . $id . '?' . http_build_query(['inc' => 'recordings', 'fmt' => 'json']));
    $names = [];
    foreach ((json_decode((string)$rb, true)['media'] ?? []) as $m) {
        foreach (($m['tracks'] ?? []) as $tr) {
            $names[] = $tr['title'] ?? '';
        }
    }
    return rex_tracks_clean($names);
}

/**
 * Track list for an album item: cached, or fetched once. Returns [] when unknown.
 * Never throws; a failed network request leaves the album untried so a later view retries.
 */
function rex_album_tracks(int $itemId): array
{
    try {
        try {
            $row = q1('SELECT category, title, creator, tracks, tracks_tried FROM items WHERE id = ?', [$itemId]);
        } catch (Throwable $e) {                  // columns not added yet on this database: upgrade, then retry once
            rex_install(db());
            $row = q1('SELECT category, title, creator, tracks, tracks_tried FROM items WHERE id = ?', [$itemId]);
        }
        if (!$row || $row['category'] !== 'album') {
            return [];
        }
        if ($row['tracks'] !== null && $row['tracks'] !== '') {
            $t = json_decode((string)$row['tracks'], true);
            return is_array($t) ? $t : [];
        }
        if ((int)$row['tracks_tried'] === 1) {
            return [];
        }
        $GLOBALS['REX_HTTP_FAILED'] = false;
        $tracks = rex_find_tracks((string)$row['title'], (string)$row['creator']);
        $tried = ($tracks || empty($GLOBALS['REX_HTTP_FAILED'])) ? 1 : 0;
        qx('UPDATE items SET tracks = ?, tracks_tried = ? WHERE id = ?', [$tracks ? json_encode($tracks, JSON_UNESCAPED_UNICODE) : null, $tried, $itemId]);
        return $tracks;
    } catch (Throwable $e) {
        error_log('[rex] tracks failed: ' . $e->getMessage());
        return [];
    }
}
