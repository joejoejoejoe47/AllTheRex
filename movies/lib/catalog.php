<?php
declare(strict_types=1);

function movies_studio_path(): string
{
    $env = getenv('MOVIES_STUDIO');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    return MOVIES_ROOT . '/data/studio.json';
}

function movies_cue_path(): string
{
    $env = getenv('MOVIES_CUE');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    return MOVIES_ROOT . '/data/cue.json';
}

function movies_read_json(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string)file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function movies_default_document(): array
{
    return [
        'titles' => [],
        'live' => [
            'headline' => '',
            'playbackUrl' => '',
            'onAir' => false,
        ],
        'narration' => [
            'name' => 'Lamp',
            'role' => 'Booth',
            'audioUrl' => '',
        ],
        'cameras' => [],
    ];
}

function movies_slugify(string $title): string
{
    $s = strtolower(trim($title));
    $s = strtr($s, [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'ñ' => 'n', 'ç' => 'c',
    ]);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    $s = trim($s, '-');
    if ($s === '') {
        $s = 'title';
    }
    return mb_substr($s, 0, 80);
}

/** @return array{0:string,1:?string} [url, error] */
function movies_clean_url(string $raw, bool $required = false): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return $required ? ['', 'Add a link.'] : ['', null];
    }
    if (strlen($raw) > 500) {
        return ['', 'That link is too long.'];
    }
    if (preg_match('#^(rtmp|rtmps|rtsp|srt|javascript|data):#i', $raw)) {
        return ['', 'Use the public https playback link. Stream keys and ingest addresses stay in OBS.'];
    }
    if (preg_match('/(^|[?&#])(stream_key|streamkey|api_key|apikey|secret|password|access_key)=/i', $raw)) {
        return ['', 'That link looks like a secret. Paste the public watch URL, never a stream key.'];
    }
    if (str_starts_with($raw, '/movies/')) {
        if (!preg_match('#^/movies/[A-Za-z0-9_./-]+$#', $raw) || str_contains($raw, '..')) {
            return ['', 'That site path is not allowed.'];
        }
        return [$raw, null];
    }
    if (!preg_match('#^https://#i', $raw)) {
        return ['', 'Links need to start with https://'];
    }
    $parts = parse_url($raw);
    if (!is_array($parts) || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass'])) {
        return ['', 'That link could not be read.'];
    }
    return [$raw, null];
}

function movies_normalize_document(?array $raw): array
{
    $doc = movies_default_document();
    if (!$raw) {
        return $doc;
    }
    $titles = [];
    foreach (($raw['titles'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $title = clean_text((string)($row['title'] ?? ''), 120);
        $slug = movies_slugify((string)($row['slug'] ?? $title));
        if ($title === '' || $slug === '') {
            continue;
        }
        $description = trim(strip_tags((string)($row['description'] ?? '')));
        $description = mb_substr($description, 0, 2000);
        [$poster] = movies_clean_url((string)($row['poster'] ?? ''));
        [$backdrop] = movies_clean_url((string)($row['backdrop'] ?? ''));
        [$trailer] = movies_clean_url((string)($row['trailerUrl'] ?? ''));
        [$video] = movies_clean_url((string)($row['videoUrl'] ?? ''));
        $titles[] = [
            'slug' => $slug,
            'title' => $title,
            'description' => $description,
            'poster' => $poster,
            'backdrop' => $backdrop,
            'trailerUrl' => $trailer,
            'videoUrl' => $video,
            'live' => !empty($row['live']),
            'featured' => !empty($row['featured']),
        ];
        if (count($titles) >= 200) {
            break;
        }
    }
    $doc['titles'] = $titles;
    $live = is_array($raw['live'] ?? null) ? $raw['live'] : [];
    [$playback] = movies_clean_url((string)($live['playbackUrl'] ?? ''));
    $doc['live'] = [
        'headline' => clean_text((string)($live['headline'] ?? ''), 140),
        'playbackUrl' => $playback,
        'onAir' => !empty($live['onAir']) && $playback !== '',
    ];
    $nar = is_array($raw['narration'] ?? null) ? $raw['narration'] : [];
    [$audio] = movies_clean_url((string)($nar['audioUrl'] ?? ''));
    $name = clean_text((string)($nar['name'] ?? 'Lamp'), 40);
    $role = clean_text((string)($nar['role'] ?? 'Booth'), 40);
    $doc['narration'] = [
        'name' => $name !== '' ? $name : 'Lamp',
        'role' => $role !== '' ? $role : 'Booth',
        'audioUrl' => $audio,
    ];
    $cameras = [];
    if (is_array($raw['cameras'] ?? null)) {
        foreach ($raw['cameras'] as $slug => $url) {
            $key = movies_slugify((string)$slug);
            if ($key === '' || $key === 'title') {
                continue;
            }
            [$clean] = movies_clean_url((string)$url);
            if ($clean !== '') {
                $cameras[$key] = $clean;
            }
        }
    }
    $doc['cameras'] = $cameras;
    return $doc;
}

function movies_document_flush(): void
{
    $GLOBALS['MOVIES_DOCUMENT'] = null;
}

function movies_document(): array
{
    if (array_key_exists('MOVIES_DOCUMENT', $GLOBALS) && is_array($GLOBALS['MOVIES_DOCUMENT'])) {
        return $GLOBALS['MOVIES_DOCUMENT'];
    }
    $base = movies_read_json(MOVIES_ROOT . '/catalog.json') ?? movies_default_document();
    $studio = movies_studio_path();
    if (is_file($studio)) {
        $over = movies_read_json($studio);
        if ($over) {
            $base = $over;
        }
    }
    $doc = movies_normalize_document($base);
    $GLOBALS['MOVIES_DOCUMENT'] = $doc;
    return $doc;
}

function movies_write_document(array $doc): void
{
    $doc = movies_normalize_document($doc);
    $path = movies_studio_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not store the catalog.');
    }
    $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException('Could not store the catalog.');
    }
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        throw new RuntimeException('Could not store the catalog.');
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Could not store the catalog.');
    }
    movies_document_flush();
}

function movies_titles(): array
{
    return movies_document()['titles'];
}

function movies_title_by_slug(string $slug): ?array
{
    foreach (movies_titles() as $title) {
        if ($title['slug'] === $slug) {
            return $title;
        }
    }
    return null;
}

function movies_featured_title(): ?array
{
    $titles = movies_titles();
    foreach ($titles as $title) {
        if (!empty($title['featured'])) {
            return $title;
        }
    }
    return $titles[0] ?? null;
}

function movies_live_settings(): array
{
    return movies_document()['live'];
}

function movies_narration(): array
{
    return movies_document()['narration'];
}

function movies_camera_url(string $slug): string
{
    $cameras = movies_document()['cameras'];
    return (string)($cameras[$slug] ?? '');
}

/** @return array{0:array<string,string>,1:?array} */
function movies_title_from_input(array $in, ?string $existingSlug = null): array
{
    $errors = [];
    $title = clean_text((string)($in['title'] ?? ''), 120);
    if ($title === '') {
        $errors['title'] = 'Give the title a name.';
    }
    $description = trim(strip_tags((string)($in['description'] ?? '')));
    if (mb_strlen($description) > 2000) {
        $description = mb_substr($description, 0, 2000);
    }
    $urls = [];
    foreach (['poster' => 'Poster', 'backdrop' => 'Backdrop', 'trailerUrl' => 'Trailer', 'videoUrl' => 'Video'] as $key => $label) {
        [$clean, $err] = movies_clean_url((string)($in[$key] ?? ''));
        if ($err) {
            $errors[$key] = $label . ': ' . $err;
        }
        $urls[$key] = $clean;
    }
    if ($errors) {
        return [$errors, null];
    }
    $slug = $existingSlug ?: movies_unique_slug(movies_slugify($title));
    return [[], [
        'slug' => $slug,
        'title' => $title,
        'description' => $description,
        'poster' => $urls['poster'],
        'backdrop' => $urls['backdrop'],
        'trailerUrl' => $urls['trailerUrl'],
        'videoUrl' => $urls['videoUrl'],
        'live' => !empty($in['live']) && (string)$in['live'] !== '0',
        'featured' => !empty($in['featured']) && (string)$in['featured'] !== '0',
    ]];
}

function movies_unique_slug(string $base): string
{
    $slug = $base;
    $n = 2;
    while (movies_title_by_slug($slug)) {
        $suffix = '-' . $n;
        $slug = mb_substr($base, 0, 80 - strlen($suffix)) . $suffix;
        $n++;
        if ($n > 50) {
            break;
        }
    }
    return $slug;
}

function movies_save_title(array $row): void
{
    $doc = movies_document();
    $replaced = false;
    foreach ($doc['titles'] as $i => $existing) {
        if ($existing['slug'] === $row['slug']) {
            $doc['titles'][$i] = $row;
            $replaced = true;
            break;
        }
    }
    if (!$replaced) {
        if (!empty($row['featured'])) {
            foreach ($doc['titles'] as $i => $existing) {
                $doc['titles'][$i]['featured'] = false;
            }
        }
        $doc['titles'][] = $row;
    } elseif (!empty($row['featured'])) {
        foreach ($doc['titles'] as $i => $existing) {
            if ($existing['slug'] !== $row['slug']) {
                $doc['titles'][$i]['featured'] = false;
            }
        }
    }
    movies_write_document($doc);
}

function movies_delete_title(string $slug): void
{
    $doc = movies_document();
    $doc['titles'] = array_values(array_filter(
        $doc['titles'],
        static fn (array $row): bool => $row['slug'] !== $slug
    ));
    movies_write_document($doc);
}

function movies_save_live(array $in): array
{
    [$url, $err] = movies_clean_url((string)($in['playbackUrl'] ?? ''));
    if ($err) {
        return ['playbackUrl' => $err];
    }
    $on = !empty($in['onAir']) && (string)$in['onAir'] !== '0';
    if ($on && $url === '') {
        return ['playbackUrl' => 'Add the public playback link before lighting the lamp.'];
    }
    $doc = movies_document();
    $doc['live'] = [
        'headline' => clean_text((string)($in['headline'] ?? ''), 140),
        'playbackUrl' => $url,
        'onAir' => $on,
    ];
    movies_write_document($doc);
    return [];
}

function movies_save_narration(array $in): array
{
    [$url, $err] = movies_clean_url((string)($in['audioUrl'] ?? ''));
    if ($err) {
        return ['audioUrl' => $err];
    }
    $doc = movies_document();
    $name = clean_text((string)($in['name'] ?? ''), 40);
    $role = clean_text((string)($in['role'] ?? ''), 40);
    $doc['narration'] = [
        'name' => $name !== '' ? $name : 'Lamp',
        'role' => $role !== '' ? $role : 'Booth',
        'audioUrl' => $url,
    ];
    movies_write_document($doc);
    return [];
}

function movies_save_cameras(array $in): array
{
    $posted = $in['cameras'] ?? [];
    if (!is_array($posted)) {
        return ['cameras' => 'Could not read those camera links.'];
    }
    $errors = [];
    $cameras = [];
    foreach ($posted as $slug => $url) {
        $key = movies_slugify((string)$slug);
        [$clean, $err] = movies_clean_url((string)$url);
        if ($err) {
            $errors['cameras'] = $err;
            continue;
        }
        if ($clean !== '') {
            $cameras[$key] = $clean;
        }
    }
    if ($errors) {
        return $errors;
    }
    $doc = movies_document();
    $doc['cameras'] = $cameras;
    movies_write_document($doc);
    return [];
}

function movies_public_document(): array
{
    $doc = movies_document();
    return [
        'titles' => $doc['titles'],
        'live' => $doc['live'],
        'narration' => [
            'name' => $doc['narration']['name'],
            'role' => $doc['narration']['role'],
            'hasAudio' => $doc['narration']['audioUrl'] !== '',
        ],
    ];
}

function movies_cue(): array
{
    $nar = movies_narration();
    $row = movies_read_json(movies_cue_path()) ?? [];
    $text = trim(strip_tags((string)($row['text'] ?? '')));
    return [
        'text' => mb_substr($text, 0, 240),
        'at' => (int)($row['at'] ?? 0),
        'name' => $nar['name'],
        'role' => $nar['role'],
    ];
}

function movies_save_cue(string $text): ?string
{
    $text = trim(strip_tags($text));
    $text = preg_replace('/\s+/u', ' ', $text) ?? '';
    if ($text === '') {
        return 'Write a line for the booth.';
    }
    if (mb_strlen($text) > 240) {
        $text = mb_substr($text, 0, 240);
    }
    $path = movies_cue_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return 'Could not store that line.';
    }
    $json = json_encode(['text' => $text, 'at' => time()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($path, $json . "\n", LOCK_EX) === false) {
        return 'Could not store that line.';
    }
    return null;
}
