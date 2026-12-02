<?php
declare(strict_types=1);

/**
 * Morse Studios checks. No MySQL:
 *   php movies/tests/run.php
 */
define('MOVIES_LIBRARY', true);
require dirname(__DIR__) . '/lib/bootstrap.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : "  -> $detail") . "\n";
}

$tmp = sys_get_temp_dir() . '/morse-studios-' . getmypid();
@mkdir($tmp, 0775, true);
putenv('MOVIES_SQLITE=' . $tmp . '/accounts.sqlite');
putenv('MOVIES_STUDIO=' . $tmp . '/studio.json');
putenv('MOVIES_CUE=' . $tmp . '/cue.json');
movies_document_flush();

echo "Catalog\n";
$fresh = json_decode((string)file_get_contents(MOVIES_ROOT . '/catalog.json'), true);
check('shipped shelf is empty', is_array($fresh) && ($fresh['titles'] ?? null) === []);
check('shipped lamp is off', empty($fresh['live']['onAir']) && ($fresh['live']['playbackUrl'] ?? '') === '');
check('slug from a title', movies_slugify('Morse Chess') === 'morse-chess');
check('empty slug is not invented for a blank name', movies_slugify('   ') === 'title');

[$url, $err] = movies_clean_url('https://www.youtube.com/watch?v=abc123XYZ_');
check('youtube link kept', $err === null && str_contains($url, 'youtube.com'), (string)$err);
[$url, $err] = movies_clean_url('rtmp://live.example/app/SECRETKEY');
check('ingest address rejected', $url === '' && $err !== null);
[$url, $err] = movies_clean_url('https://cdn.example/live.m3u8?stream_key=abc');
check('stream key rejected', $url === '' && $err !== null);
[$url, $err] = movies_clean_url('');
check('empty link allowed', $url === '' && $err === null);

[$errors, $row] = movies_title_from_input([
    'title' => 'Signal',
    'description' => 'A real note.',
    'trailerUrl' => 'https://youtu.be/dQw4w9wg',
    'videoUrl' => 'https://cdn.example/film.mp4',
    'live' => '0',
]);
check('title accepted', $errors === [] && ($row['slug'] ?? '') === 'signal', json_encode($errors));
if ($row) {
    movies_save_title($row);
}
$loaded = movies_title_by_slug('signal');
check('title stored beside git', $loaded !== null && $loaded['title'] === 'Signal');
check('git catalog untouched', json_decode((string)file_get_contents(MOVIES_ROOT . '/catalog.json'), true)['titles'] === []);
$liveErr = movies_save_live(['playbackUrl' => 'https://evil.example/a?password=no', 'onAir' => '1']);
check('lamp rejects a secret', isset($liveErr['playbackUrl']));
$liveErr = movies_save_live(['playbackUrl' => 'https://youtu.be/abcdefghijk', 'onAir' => '1', 'headline' => 'House']);
check('lamp accepts a public link', $liveErr === [] && movies_live_settings()['onAir'] === true);

echo "Pictures\n";
check('youtube id', movies_youtube_id('https://youtu.be/abcdefghijk') === 'abcdefghijk');
$media = movies_present_media('https://customer.cloudflarestream.com/abc/manifest/video.m3u8', 'Lamp');
check('hls detected', $media['kind'] === 'hls');
$twitch = movies_present_media('https://www.twitch.tv/morsestudios', 'Lamp');
check('twitch detected', $twitch['kind'] === 'twitch');

echo "Games\n";
$games = movies_games_all();
check('games list', count($games) >= 3);
$found = movies_search_games('chess');
check('search finds Morse Chess', (bool)array_filter($found, static fn (array $g): bool => $g['slug'] === 'morse-chess'));
check('search misses nothing real', movies_search_games('not-a-morse-game') === []);
check('wheel has six stops', count(movies_wheel_segments()) === 6);
check('unknown board', movies_board_state('nope') === null);
$standby = movies_board_state('morse-chess');
check('chess standby without a club database', is_array($standby) && $standby['connected'] === false && str_starts_with($standby['fen'], 'rnbqkbnr'));
$craft = movies_board_state('combocraft');
check('craft board kind', is_array($craft) && $craft['kind'] === 'craft');

echo "Accounts\n";
$_SERVER['SCRIPT_NAME'] = '/movies/index.php';
$_SERVER['REQUEST_URI'] = '/movies/login';
movies_connect();
[$uid, $errs] = register_user('owner@example.com', 'MasterGus', 'correct horse');
check('owner can register', $uid > 0 && $errs === [], json_encode($errs));
$owner = q1('SELECT id, email, display_name FROM users WHERE id = ?', [$uid]);
check('MasterGus is the house account', movies_is_owner($owner));
[$other, $errs] = register_user('guest@example.com', 'Guest', 'correct horse');
$guest = q1('SELECT id, email, display_name FROM users WHERE id = ?', [$other]);
check('guest is not the house', $other > 0 && !movies_is_owner($guest));
check('shared login helper', check_credentials('owner@example.com', 'correct horse') === $uid);
check('next stays on the site', movies_safe_next('/movies/games/morse-chess') === '/movies/games/morse-chess');
check('next rejects a jump', movies_safe_next('/movies/../chess') === '/movies/');
$cueErr = movies_save_cue('  White has an open file. ');
check('booth line', $cueErr === null && movies_cue()['text'] === 'White has an open file.');

echo "\n" . $pass . " passed, " . $fail . " failed\n";
exit($fail > 0 ? 1 : 0);
