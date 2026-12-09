<?php
declare(strict_types=1);

function movies_youtube_id(string $url): ?string
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return null;
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    $path = (string)($parts['path'] ?? '');
    if ($host === 'youtu.be') {
        $id = trim($path, '/');
        return preg_match('/^[A-Za-z0-9_-]{6,}$/', $id) ? $id : null;
    }
    if (!str_contains($host, 'youtube.com') && !str_contains($host, 'youtube-nocookie.com')) {
        return null;
    }
    parse_str((string)($parts['query'] ?? ''), $q);
    if (!empty($q['v']) && preg_match('/^[A-Za-z0-9_-]{6,}$/', (string)$q['v'])) {
        return (string)$q['v'];
    }
    if (preg_match('#/(embed|live|shorts|v)/([A-Za-z0-9_-]{6,})#', $path, $m)) {
        return $m[2];
    }
    return null;
}

function movies_twitch(string $url): ?array
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return null;
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    $path = trim((string)($parts['path'] ?? ''), '/');
    parse_str((string)($parts['query'] ?? ''), $q);
    if ($host === 'player.twitch.tv') {
        if (!empty($q['channel'])) {
            return ['channel' => preg_replace('/[^A-Za-z0-9_]/', '', (string)$q['channel'])];
        }
        if (!empty($q['video'])) {
            return ['video' => preg_replace('/[^0-9]/', '', (string)$q['video'])];
        }
    }
    if (!str_contains($host, 'twitch.tv')) {
        return null;
    }
    if (preg_match('#^videos/(\d+)$#', $path, $m)) {
        return ['video' => $m[1]];
    }
    if (preg_match('#^([A-Za-z0-9_]{2,25})$#', $path, $m) && !in_array(strtolower($m[1]), ['directory', 'videos', 'settings'], true)) {
        return ['channel' => $m[1]];
    }
    return null;
}

function movies_parent_host(): string
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? 'alltherex.com'));
    $host = preg_replace('/:\d+$/', '', $host) ?? 'alltherex.com';
    if (!preg_match('/^[a-z0-9.-]+$/', $host)) {
        return 'alltherex.com';
    }
    return $host;
}

/**
 * @return array{kind:string,src:string,title:string}
 */
function movies_present_media(string $url, string $title): array
{
    $url = trim($url);
    if ($url === '') {
        return ['kind' => 'empty', 'src' => '', 'title' => $title];
    }
    $yt = movies_youtube_id($url);
    if ($yt) {
        return [
            'kind' => 'youtube',
            'src' => 'https://www.youtube-nocookie.com/embed/' . rawurlencode($yt) . '?rel=0',
            'title' => $title,
        ];
    }
    $twitch = movies_twitch($url);
    if ($twitch) {
        $parent = rawurlencode(movies_parent_host());
        if (!empty($twitch['video'])) {
            $src = 'https://player.twitch.tv/?video=' . rawurlencode($twitch['video']) . '&parent=' . $parent;
        } else {
            $src = 'https://player.twitch.tv/?channel=' . rawurlencode((string)$twitch['channel']) . '&parent=' . $parent;
        }
        return ['kind' => 'twitch', 'src' => $src, 'title' => $title];
    }
    $path = strtolower((string)(parse_url($url, PHP_URL_PATH) ?? ''));
    $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
    if (str_contains($path, '/iframe') || str_contains($host, 'iframe.videodelivery.net')) {
        return ['kind' => 'iframe', 'src' => $url, 'title' => $title];
    }
    if (str_ends_with($path, '.m3u8') || str_contains($host, 'mux.com') || str_contains($path, '/manifest/video.m3u8')) {
        return ['kind' => 'hls', 'src' => $url, 'title' => $title];
    }
    if (preg_match('/\.(mp4|webm|ogv|mp3|ogg|wav|m4a)$/', $path)) {
        return ['kind' => 'file', 'src' => $url, 'title' => $title];
    }
    if (preg_match('/\.(m3u8)(\?|$)/', $url)) {
        return ['kind' => 'hls', 'src' => $url, 'title' => $title];
    }
    return ['kind' => 'file', 'src' => $url, 'title' => $title];
}
