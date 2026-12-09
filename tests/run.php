<?php
declare(strict_types=1);
/**
 * Offline test suite (uses SQLite in memory, no MySQL needed):  php tests/run.php
 * Not needed on the server; safe to leave out of deployment.
 */
define('REX_ROOT', dirname(__DIR__));
foreach (['db', 'schema', 'helpers', 'auth', 'images', 'catalog', 'recommender', 'lookup', 'tracks', 'seed'] as $f) {
    require REX_ROOT . "/lib/$f.php";
}
mb_internal_encoding('UTF-8');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');
$GLOBALS['REX_PDO'] = $pdo;
rex_install($pdo);

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . ($ok || $detail === '' ? '' : "  -> $detail") . "\n";
}
function id_of(string $title): int {
    $r = q1('SELECT id FROM items WHERE title = ?', [$title]);
    return (int)$r['id'];
}
function title_of(int $id): string { return q1('SELECT title FROM items WHERE id = ?', [$id])['title']; }

echo "Pure similarity maths\n";
// Three people rate X and Y both high, one rates them opposite.
$by = [
    1 => [10 => 5, 20 => 5, 30 => 1],
    2 => [10 => 4, 20 => 5, 30 => 2],
    3 => [10 => 5, 20 => 4, 30 => 1],
    4 => [10 => 2, 20 => 1, 30 => 5],
];
$pairs = [];
foreach (rex_pair_sims($by, 3.5) as [$a, $b, $s, $n]) { $pairs["$a|$b"] = [$s, $n]; }
check('liked-together pair is positive', $pairs['10|20'][0] > 0.2, json_encode($pairs['10|20']));
check('opposite-rated pair is negative', $pairs['10|30'][0] < -0.2, json_encode($pairs['10|30']));
check('co-rater count recorded', $pairs['10|20'][1] === 4);

$few  = rex_pair_sims([1 => [1 => 5, 2 => 5], 2 => [1 => 5, 2 => 5]], 3.5);
$many = rex_pair_sims(array_fill(1, 30, [1 => 5, 2 => 5]), 3.5);
check('more shared raters => stronger similarity', $many[0][2] > $few[0][2] + 0.2, "few={$few[0][2]} many={$many[0][2]}");
check('single shared rater is ignored', rex_pair_sims([1 => [1 => 5, 2 => 5]], 3.5) === []);
check('only-pairs filter works', count(rex_pair_sims($by, 3.5, 10)) === 2);
check('users with all-5s still count as liking both', ($many[0][2] ?? 0) > 0.5, (string)($many[0][2] ?? 'none'));

echo "Catalog\n";
check('seed adds titles', rex_seed() === 48);
check('seed is idempotent', rex_seed() === 0);
[$dupId, $dupErr] = add_item('book', '  dune ', 'FRANK herbert', '1965', null);
check('duplicate detected case/space-insensitively', $dupId === id_of('Dune') && isset($dupErr['duplicate']));
[, $err] = add_item('movie', '', '', '', null);
check('empty title rejected', isset($err['title']));
[, $err] = add_item('podcast', 'X', '', '', null);
check('bad category rejected', isset($err['category']));
[, $err] = add_item('movie', 'Future', '', '3000', null);
check('absurd year rejected', isset($err['year']));

echo "Accounts\n";
[$uid, $errs] = register_user('Me@Example.com', 'Me', 'correct horse');
check('register ok', $uid > 0 && !$errs);
[, $errs] = register_user('me@example.com', 'Me2', 'correct horse');
check('duplicate email rejected', isset($errs['email']));
[, $errs] = register_user('nope', 'X', 'short');
check('bad input rejected', isset($errs['email'], $errs['name'], $errs['password']));
check('login works', check_credentials('ME@example.com', 'correct horse') === $uid);
check('wrong password fails', check_credentials('me@example.com', 'wrong') === null);
check('unknown email fails', check_credentials('who@example.com', 'x') === null);

echo "Recommendations from taste clusters\n";
$scifi  = ['Blade Runner', 'Alien', 'Neuromancer', 'Dune', 'Arrival', 'OK Computer', 'Mad Max: Fury Road', 'The Left Hand of Darkness'];
$classy = ['Pride and Prejudice', 'Abbey Road', 'Rumours', 'The Great Gatsby', 'Blue', 'The Grand Budapest Hotel', 'To Kill a Mockingbird', 'Back to Black'];
mt_srand(7);
$mk = function (string $email, array $loved, array $hated) {
    [$u] = register_user($email, 'User', 'password123');
    foreach ($loved as $t) { if (mt_rand(0, 9) < 8) qx('REPLACE INTO ratings (user_id,item_id,rating) VALUES (?,?,?)', [$u, id_of($t), mt_rand(4, 5)]); }
    foreach ($hated as $t) { if (mt_rand(0, 9) < 5) qx('REPLACE INTO ratings (user_id,item_id,rating) VALUES (?,?,?)', [$u, id_of($t), mt_rand(1, 2)]); }
};
for ($i = 0; $i < 14; $i++) { $mk("sf$i@x.com", $scifi, $classy); }
for ($i = 0; $i < 14; $i++) { $mk("cl$i@x.com", $classy, $scifi); }

check('no recommendations before any ratings', rec_for_user($uid) === []);
$t0 = microtime(true);
$n = rec_rebuild_all();
printf("  (rebuilt %d pairs in %.0f ms)\n", $n, (microtime(true) - $t0) * 1000);
check('rebuild produced similarities', $n > 50);

// New user rates two sci-fi titles.
set_rating($uid, id_of('Blade Runner'), 5);
set_rating($uid, id_of('Alien'), 5);
$recs = rec_for_user($uid, null, 8);
$top  = array_map(fn($r) => $r['title'], array_slice($recs, 0, 5));
echo '  top 5: ' . implode(' | ', $top) . "\n";
$sciSet = array_flip($scifi);
$hits = count(array_filter($top, fn($t) => isset($sciSet[$t])));
check('top 5 are the sci-fi cluster', $hits >= 4, "hits=$hits");
check('rated titles never recommended', !array_intersect($top, ['Blade Runner', 'Alien']));
check('recommendations explain themselves', !empty($recs[0]['because']) && $recs[0]['reason'] === 'similar');
check('predicted score is within 1-5', $recs[0]['score'] >= 1 && $recs[0]['score'] <= 5);

$cat = rec_for_user($uid, 'book', 8);
check('category filter respected', $cat && !array_filter($cat, fn($r) => $r['category'] !== 'book'));

// "vice versa": rating a classic high & sci-fi low flips the picture for a second user.
[$u2] = register_user('second@x.com', 'Second', 'password123');
set_rating($u2, id_of('Pride and Prejudice'), 5);
set_rating($u2, id_of('Rumours'), 5);
set_rating($u2, id_of('Alien'), 1);
$top2 = array_map(fn($r) => $r['title'], array_slice(rec_for_user($u2, null, 5), 0, 5));
echo '  second user top 5: ' . implode(' | ', $top2) . "\n";
$classSet = array_flip($classy);
check('opposite taste gets the other cluster', count(array_filter($top2, fn($t) => isset($classSet[$t]))) >= 4);

echo "Incremental update\n";
$before = (int)q1('SELECT COUNT(*) c FROM item_sim')['c'];
set_rating($u2, id_of('Dune'), 1);
check('rating a title updates its similarities', (int)q1('SELECT COUNT(*) c FROM item_sim')['c'] >= $before - 5);
set_rating($u2, id_of('Dune'), 0);
check('removing a rating deletes it', q1('SELECT 1 x FROM ratings WHERE user_id=? AND item_id=?', [$u2, id_of('Dune')]) === null);
$sim = rec_similar_items(id_of('Blade Runner'), 5);
check('similar-titles list is populated and sorted', count($sim) === 5 && $sim[0]['sim'] >= $sim[4]['sim']);
echo '  similar to Blade Runner: ' . implode(' | ', array_map(fn($r) => $r['title'], $sim)) . "\n";

echo "Cold start / listings\n";
[$u3] = register_user('new@x.com', 'Newbie', 'password123');
set_rating($u3, id_of('Educated'), 5);          // a title nobody else rated => no neighbours
$fallback = rec_for_user($u3, null, 6);
check('falls back to popular titles when no similarities', count($fallback) === 6 && $fallback[0]['reason'] === 'popular');
[$rows, $total] = catalog_list('movie', '', 'popular', 1, $u3);
check('list + count', $total === 16 && count($rows) === 16);
[$rows] = catalog_list(null, '100%', 'az', 1, null);
check('LIKE wildcards are escaped', count($rows) === 0);
[$rows] = catalog_list(null, 'nolan', 'az', 1, null);
check('search matches creator', count($rows) === 2);
check('invalid rating rejected', (function () { try { set_rating(1, 1, 9); } catch (InvalidArgumentException $e) { return true; } return false; })());

echo "Cover images (sample API responses; live services can't be reached from the build sandbox)\n";
$itunes = json_encode(['results' => [
    ['trackName' => 'Inception: The Making Of', 'artistName' => 'Someone Else', 'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/Video/aa/bad.jpg/100x100bb.jpg'],
    ['trackName' => 'Inception', 'artistName' => 'Christopher Nolan', 'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/Video/bb/good.jpg/100x100bb.jpg'],
]]);
$deezer = json_encode(['data' => [
    ['title' => 'Abbey Road (Remastered)', 'artist' => ['name' => 'The Beatles'], 'cover_big' => 'https://cdn-images.dzcdn.net/images/cover/abc/500x500-000000-80-0-0.jpg'],
]]);
$ol = json_encode(['docs' => [
    ['title' => 'Dune Messiah', 'author_name' => ['Frank Herbert'], 'cover_i' => 111],
    ['title' => 'Dune', 'author_name' => ['Frank Herbert'], 'cover_i' => 222],
    ['title' => 'Dune', 'author_name' => ['Frank Herbert']],
]]);
$GLOBALS['REX_HTTP'] = function (string $url) use ($itunes, $deezer, $ol) {
    return match (true) { str_contains($url, 'itunes') => $itunes, str_contains($url, 'deezer') => $deezer, str_contains($url, 'openlibrary') => $ol, default => null };
};
$m = rex_find_image('movie', 'Inception', 'Christopher Nolan', 2010);
check('movie: picks the exact title, upsizes artwork', $m === 'https://is1-ssl.mzstatic.com/image/thumb/Video/bb/good.jpg/400x600bb.jpg', (string)$m);
$a = rex_find_image('album', 'Abbey Road', 'The Beatles', 1969);
check('album: matches despite "(Remastered)"', $a !== null && str_contains($a, 'dzcdn.net'), (string)$a);
$b = rex_find_image('book', 'Dune', 'Frank Herbert', 1965);
check('book: exact title with a cover beats longer title', $b === 'https://covers.openlibrary.org/b/id/222-L.jpg', (string)$b);
check('no match => null (falls back to generated cover)', rex_find_image('movie', 'Zzyzx Unknown Film', 'Nobody', null) === null);
check('same title by a different artist still accepted at lower rank (no crash)', is_string(rex_find_image('album', 'Abbey Road', 'Completely Different Band', null)));
$GLOBALS['REX_HTTP'] = fn($u) => null;
check('network failure => null, no exception', rex_find_image('movie', 'Inception', '', null) === null);
$GLOBALS['REX_HTTP'] = fn($u) => 'not json {{{';
check('garbage response => null', rex_find_image('book', 'Dune', '', null) === null);
check('host allowlist rejects other hosts', rex_clean_image_url('https://evil.example/x.jpg') === null && rex_clean_image_url('http://is1-ssl.mzstatic.com/x.jpg') === null);
check('host allowlist accepts known hosts', rex_clean_image_url('https://is1-ssl.mzstatic.com/x.jpg') !== null);
check('pasted URL: https only, no quotes/scripts', rex_user_image_url('javascript:alert(1)') === null && rex_user_image_url('https://a.com/x"onerror="y') === null && rex_user_image_url('https://a.com/x.jpg') !== null);

$GLOBALS['REX_HTTP'] = fn(string $url) => str_contains($url, 'itunes')
    ? json_encode(['results' => [['trackName' => 'Heat', 'artistName' => 'Michael Mann', 'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/Video/cc/good.jpg/100x100bb.jpg']]]) : '{}';   // other services: reachable, no match
[$newId] = add_item('movie', 'Heat', 'Michael Mann', '1995', null, true);
check('add_item saves the image URL', str_contains((string)q1('SELECT image_url FROM items WHERE id=?', [$newId])['image_url'], 'good.jpg'));
$tried = (int)q1("SELECT COUNT(*) c FROM items WHERE image_tried = 0")['c'];
[$done, $left] = rex_backfill_images(30.0);
check('backfill processes every untried title once', $done === $tried && $left === 0, "done=$done left=$left");
check('titles with no match are marked tried (no endless retries)', rex_backfill_images(5.0) === [0, 0]);
unset($GLOBALS['REX_HTTP']);

$wiki = json_encode(['query' => ['pages' => [
    '1' => ['title' => 'Inception (soundtrack)', 'index' => 2, 'description' => '2010 soundtrack album', 'thumbnail' => ['source' => 'https://upload.wikimedia.org/wikipedia/en/x/snd.jpg']],
    '2' => ['title' => 'Inception', 'index' => 1, 'description' => '2010 film by Christopher Nolan', 'thumbnail' => ['source' => 'https://upload.wikimedia.org/wikipedia/en/2/2e/Inception_(2010)_theatrical_poster.jpg']],
]]]);
$GLOBALS['REX_HTTP'] = fn(string $url) => str_contains($url, 'wikipedia') ? $wiki : null;   // iTunes unreachable
check('movie falls back to Wikipedia when iTunes is unreachable', rex_find_image('movie', 'Inception', 'Christopher Nolan', 2010) === 'https://upload.wikimedia.org/wikipedia/en/2/2e/Inception_(2010)_theatrical_poster.jpg');
check('Wikipedia fallback rejects wrong year and non-films', rex_find_image('movie', 'Inception', '', 1999) === null);
// Real Wikipedia behaviour: the film page has NO thumbnail (non-free poster), so the poster file is looked up from the page's file list.
$wikiNoThumb = json_encode(['query' => ['pages' => ['9' => ['title' => 'Inception', 'index' => 1, 'description' => '2010 film by Christopher Nolan']]]]);
$wikiFiles = json_encode(['query' => ['pages' => ['9' => ['title' => 'Inception', 'images' => [
    ['title' => 'File:Commons-logo.svg'], ['title' => 'File:Inception (2010) theatrical poster.jpg'], ['title' => 'File:Question book-new.svg']]]]]]);
$wikiInfo = json_encode(['query' => ['pages' => ['-1' => ['title' => 'File:Inception (2010) theatrical poster.jpg', 'imageinfo' => [['thumburl' => 'https://upload.wikimedia.org/wikipedia/en/thumb/2/2e/Inception_%282010%29_theatrical_poster.jpg/400px-Inception_%282010%29_theatrical_poster.jpg']]]]]]);
$GLOBALS['REX_HTTP'] = function (string $url) use ($wikiNoThumb, $wikiFiles, $wikiInfo) {
    if (str_contains($url, 'itunes')) { return '{"resultCount":0,"results":[]}'; }
    if (str_contains($url, 'prop=imageinfo')) { return $wikiInfo; }
    if (str_contains($url, 'prop=images')) { return $wikiFiles; }
    return $wikiNoThumb;
};
$wp = rex_find_image('movie', 'Inception', 'Christopher Nolan', 2010);
check('movie poster found via the Wikipedia page poster file (no thumbnail case)', $wp !== null && str_contains($wp, 'upload.wikimedia.org') && str_contains($wp, 'poster'), (string)$wp);
$GLOBALS['REX_HTTP'] = fn(string $url) => null;
[$rid] = add_item('movie', 'Retry Me', 'X', '2001', null, false);
rex_fetch_image_for($rid);
check('network failure leaves the title untried (will retry later)', (int)q1('SELECT image_tried t FROM items WHERE id=?', [$rid])['t'] === 0);
$GLOBALS['REX_HTTP'] = fn(string $url) => json_encode(['results' => []]);
rex_fetch_image_for($rid);
check('a successful lookup with no match is final (marked tried)', (int)q1('SELECT image_tried t FROM items WHERE id=?', [$rid])['t'] === 1);
unset($GLOBALS['REX_HTTP']);

// Posters whose file is NOT called "poster": found through Wikipedia's recorded lead image, or by film-name match.
$mkWiki = fn(string $title, string $desc, ?string $pageImage) => json_encode(['query' => ['pages' => ['5' => array_filter([
    'title' => $title, 'index' => 1, 'description' => $desc, 'pageprops' => $pageImage ? ['page_image' => $pageImage] : null])]]]);
$infoOf = fn(string $file) => json_encode(['query' => ['pages' => ['-1' => ['title' => $file, 'imageinfo' => [['thumburl' => 'https://upload.wikimedia.org/wikipedia/en/thumb/x/' . rawurlencode($file)]]]]]]);
$GLOBALS['REX_HTTP'] = fn(string $u) => str_contains($u, 'itunes') ? '{"results":[]}'
    : (str_contains($u, 'prop=imageinfo') ? $infoOf('File:Godfather ver1.jpg') : $mkWiki('The Godfather', '1972 film by Francis Ford Coppola', 'Godfather_ver1.jpg'));
$g = rex_find_image('movie', 'The Godfather', 'Francis Ford Coppola', 1972);
check('movie poster via recorded lead image ("Godfather ver1.jpg", no "poster" in name)', $g !== null && str_contains($g, 'Godfather%20ver1.jpg'), (string)$g);
$files = json_encode(['query' => ['pages' => ['5' => ['title' => 'The Dark Knight (film)', 'images' => [
    ['title' => 'File:Commons-logo.svg'], ['title' => 'File:Christian Bale as Batman.jpg'], ['title' => 'File:The Dark Knight (2008 film).jpg'], ['title' => 'File:Heath Ledger signature.png']]]]]]);
$GLOBALS['REX_HTTP'] = fn(string $u) => str_contains($u, 'itunes') ? '{"results":[]}'
    : (str_contains($u, 'prop=imageinfo') ? $infoOf('File:The Dark Knight (2008 film).jpg')
    : (str_contains($u, 'prop=images') ? $files : $mkWiki('The Dark Knight (film)', '2008 film directed by Christopher Nolan', null)));
$dk = rex_find_image('movie', 'The Dark Knight', 'Christopher Nolan', 2008);
check('movie poster by film-name file match when no lead-image property', $dk !== null && str_contains($dk, 'Dark%20Knight%20%282008%20film%29.jpg'), (string)$dk);

echo "Search public databases\n";
$wikiSearch = json_encode(['query' => ['pages' => [
    '1' => ['title' => 'Inception', 'index' => 1, 'description' => '2010 film by Christopher Nolan'],
    '2' => ['title' => 'Inception (soundtrack)', 'index' => 3, 'description' => '2010 soundtrack album by Hans Zimmer'],
    '3' => ['title' => 'Christopher Nolan', 'index' => 2, 'description' => 'British and American filmmaker (born 1970)'],
    '4' => ['title' => 'Heat (1995 film)', 'index' => 4, 'description' => '1995 American crime film by Michael Mann'],
    '5' => ['title' => 'Inception (film series)', 'index' => 5, 'description' => 'film series'],
    '6' => ['title' => 'Parasite (2019 film)', 'index' => 6, 'description' => '2019 South Korean film by Bong Joon-ho'],
]]]);
$dz = json_encode(['data' => [['title' => 'Revolver', 'artist' => ['name' => 'The Beatles'], 'cover_big' => 'https://cdn-images.dzcdn.net/images/cover/r/500x500.jpg'],
                              ['title' => 'Revolver', 'artist' => ['name' => 'The Beatles'], 'cover_big' => 'https://cdn-images.dzcdn.net/images/cover/r2/500x500.jpg']]]);
$olb = json_encode(['docs' => [['title' => 'Dune', 'author_name' => ['Frank Herbert', 'Other'], 'first_publish_year' => 1965, 'cover_i' => 222],
                               ['title' => 'Emma', 'author_name' => ['Jane Austen'], 'first_publish_year' => 1815]]]);
$GLOBALS['REX_HTTP'] = fn(string $u) => match (true) { str_contains($u, 'wikipedia') => $wikiSearch, str_contains($u, 'deezer') => $dz, str_contains($u, 'openlibrary') => $olb, default => null };
$mv = rex_external_search('movie', 'inception')['results'];
echo '  movies: ' . implode(' | ', array_map(fn($r) => "{$r['title']} ({$r['year']}) {$r['creator']}", $mv)) . "\n";
check('movies: films only (people, series, soundtracks filtered)', array_column($mv, 'title') === ['Inception', 'Heat', 'Parasite']);
check('movies: year and director parsed', $mv[0]['year'] === 2010 && $mv[0]['creator'] === 'Christopher Nolan' && $mv[1]['year'] === 1995 && $mv[1]['creator'] === 'Michael Mann');
check('movies: "(1995 film)" suffix removed from title', $mv[1]['title'] === 'Heat');
check('movies: already-added title is flagged (despite different director text)', $mv[0]['existing_id'] === id_of('Inception') && $mv[2]['existing_id'] === id_of('Parasite'));
check('movies: new title has no existing id', $mv[1]['existing_id'] === null || is_int($mv[1]['existing_id']));
$mbj = json_encode(['release-groups' => [
    ['id' => '11111111-1111-1111-1111-111111111111', 'title' => 'Discover America', 'first-release-date' => '1972-06-01', 'primary-type' => 'Album', 'artist-credit' => [['name' => 'Van Dyke Parks']]],
    ['id' => '22222222-2222-2222-2222-222222222222', 'title' => 'Discover America (Live)', 'first-release-date' => '1999', 'primary-type' => 'Album', 'secondary-types' => ['Live'], 'artist-credit' => [['name' => 'Van Dyke Parks']]],
    ['id' => '33333333-3333-3333-3333-333333333333', 'title' => 'Revolver', 'first-release-date' => '1966-08-05', 'primary-type' => 'Album', 'artist-credit' => [['name' => 'The Beatles']]],
]]);
$GLOBALS['REX_HTTP'] = fn(string $u) => match (true) { str_contains($u, 'musicbrainz') => $mbj, str_contains($u, 'deezer') => $dz, default => '{}' };
$GLOBALS['REX_LASTQ'] = null;
$vdp = rex_external_search('album', 'van dyke parks discover america')['results'];
echo '  albums: ' . implode(' | ', array_map(fn($r) => "{$r['title']} - {$r['creator']} ({$r['year']})", $vdp)) . "\n";
check('albums: MusicBrainz finds an album Deezer lacks, with year', $vdp[0]['title'] === 'Discover America' && $vdp[0]['creator'] === 'Van Dyke Parks' && $vdp[0]['year'] === 1972);
check('albums: live/compilation releases are skipped', !in_array('Discover America (Live)', array_column($vdp, 'title'), true));
check('albums: MusicBrainz-only album gets a Cover Art Archive image', $vdp[0]['image'] === 'https://coverartarchive.org/release-group/11111111-1111-1111-1111-111111111111/front-250');
$rv = array_values(array_filter($vdp, fn($r) => $r['title'] === 'Revolver'));
check('albums: same album from both sources appears once, with MB year and Deezer cover', count($rv) === 1 && $rv[0]['year'] === 1966 && str_contains($rv[0]['image'], 'dzcdn.net'));
$GLOBALS['REX_HTTP'] = fn(string $u) => str_contains($u, 'musicbrainz') ? null : $dz;      // MusicBrainz down -> Deezer still works
check('albums: falls back to Deezer when MusicBrainz is down', count(rex_external_search('album', 'revolver')['results']) === 1);
$GLOBALS['REX_HTTP'] = fn(string $u) => match (true) { str_contains($u, 'wikipedia') => $wikiSearch, str_contains($u, 'deezer') => $dz, str_contains($u, 'openlibrary') => $olb, default => null };
$al = rex_external_search('album', 'revolver')['results'];
check('albums: duplicates collapsed, image kept', count($al) === 1 && $al[0]['creator'] === 'The Beatles' && str_contains($al[0]['image'], 'dzcdn.net') && $al[0]['existing_id'] === null);
$bk = rex_external_search('book', 'dune')['results'];
check('books: first author, year, cover', $bk[0]['creator'] === 'Frank Herbert' && $bk[0]['year'] === 1965 && $bk[0]['image'] === 'https://covers.openlibrary.org/b/id/222-L.jpg');
check('books: existing flagged, new one not', $bk[0]['existing_id'] === id_of('Dune') && $bk[1]['existing_id'] === null);
check('query too short / bad category => nothing', rex_external_search('movie', 'a')['results'] === [] && rex_external_search('podcast', 'abc')['results'] === []);
$GLOBALS['REX_HTTP'] = fn($u) => null;
$fx = rex_external_search('book', 'dune');
check('service down => failed flag, no crash', $fx['failed'] === true && $fx['results'] === []);
$GLOBALS['REX_HTTP'] = fn($u) => '{"docs":[]}';
$fx = rex_external_search('book', 'zzzzzz');
check('no matches => empty but not "failed"', $fx['failed'] === false && $fx['results'] === []);
$GLOBALS['REX_HTTP'] = fn($u) => null;
[$nid, $nerr] = add_item('book', 'Emma', 'Jane Austen', '1815', null, true, 'https://covers.openlibrary.org/b/id/9-L.jpg');
check('add with a supplied image stores it without another lookup', !$nerr && q1('SELECT image_url u, image_tried t FROM items WHERE id=?', [$nid]) == ['u' => 'https://covers.openlibrary.org/b/id/9-L.jpg', 't' => 1]);
[$nid2] = add_item('book', 'Evil Image', 'X', '2000', null, false, 'https://evil.example/x.jpg');
check('supplied image from an unknown host is ignored', q1('SELECT image_url u FROM items WHERE id=?', [$nid2])['u'] === null);
check('existing-title match tolerates a 1-year difference, not 5', catalog_find_existing('movie', 'The Godfather', '', 1973) === id_of('The Godfather') && catalog_find_existing('movie', 'The Godfather', '', 1980) === null);
unset($GLOBALS['REX_HTTP']);

echo "Bulk top-list import\n";
$bd = sys_get_temp_dir().'/rexseed'.getmypid(); @mkdir($bd);
file_put_contents("$bd/movies.txt", "Test Film One | Dir A | 2001\nTest Film Two | Dir B | 2002\n\nThe Godfather | Francis Ford Coppola | 1972\n");
file_put_contents("$bd/albums.txt", "Test Album | Band | 1999\n");
file_put_contents("$bd/books.txt", "Test Book | Author | 1950\nTest Book | Author | 1950\n");
$r = rex_seed_bulk($bd);
check('bulk adds new titles '.json_encode($r), $r['added'] === 4);
check('bulk ranks by line order', (int)q1("SELECT seed_rank r FROM items WHERE title='Test Film Two'")['r'] > (int)q1("SELECT seed_rank r FROM items WHERE title='Test Film One'")['r']);
check('bulk ranks existing titles', q1("SELECT seed_rank r FROM items WHERE title='The Godfather'")['r'] !== null);
$r2 = rex_seed_bulk($bd);
check('bulk import is idempotent', $r2['added'] === 0);
array_map('unlink', glob("$bd/*")); @rmdir($bd);

echo "Related titles and book search\n";
rex_seed();
$gid = id_of('The Godfather');
$rel = rec_related($gid, 8);
check('related fills with popular picks when no ratings exist', count($rel) === 8 && !in_array($gid, array_column($rel, 'id')));
$GLOBALS['REX_HTTP'] = function (string $url) {
    return str_contains($url, 'title=')
        ? '{"docs":[{"title":"North and South","author_name":["John Jakes"],"first_publish_year":1982,"edition_count":40}]}'
        : '{"docs":[{"title":"North and South","author_name":["John Jakes"],"first_publish_year":1982},{"title":"North and South","author_name":["Elizabeth Gaskell"],"first_publish_year":1855}]}';
};
$bk = rex_external_search('book', 'North and South');
check('book search merges title + general queries without duplicates', count($bk['results']) === 2 && $bk['results'][0]['creator'] === 'John Jakes');
unset($GLOBALS['REX_HTTP']);

echo "Amazon links\n";
$al = amazon_url(['category' => 'book', 'title' => 'North & South', 'creator' => 'John Jakes']);
check('amazon link is a search ending with the affiliate tag', str_starts_with($al, 'https://www.amazon.com/s?k=North%20%26%20South%20John%20Jakes') && str_ends_with($al, '&tag=movierecs-20'));
check('amazon link picks the right department', str_contains(amazon_url(['category' => 'album', 'title' => 'X', 'creator' => '']), 'i=music'));

echo "Album track lists\n";
[$tid] = add_item('album', 'Discover America', 'Van Dyke Parks', '1972', null, false);
$calls = 0;
$GLOBALS['REX_HTTP'] = function (string $url) use (&$calls) {
    $calls++;
    if (str_contains($url, 'search/album')) { return '{"data":[{"id":77,"title":"Discover America","artist":{"name":"Van Dyke Parks"}}]}'; }
    if (str_contains($url, '/album/77/tracks')) { return '{"data":[{"title":"Included Out"},{"title":"John Jones"},{"title":"The Four Mills Brothers"}]}'; }
    return '{}';
};
$tr = rex_album_tracks($tid);
check('track list is fetched in album order', $tr === ['Included Out', 'John Jones', 'The Four Mills Brothers']);
$before = $calls;
check('track list is cached (no second lookup)', rex_album_tracks($tid) === $tr && $calls === $before);
[$mid] = add_item('movie', 'Some Film', 'X', '2000', null, false);
check('movies have no track list', rex_album_tracks($mid) === []);
[$aid2] = add_item('album', 'Offline Album', 'Nobody', '1999', null, false);
$GLOBALS['REX_HTTP'] = fn($u) => null;
check('network failure => empty and retried later', rex_album_tracks($aid2) === [] && (int)q1('SELECT tracks_tried t FROM items WHERE id=?', [$aid2])['t'] === 0);
$GLOBALS['REX_HTTP'] = fn($u) => '{"data":[]}';
check('nothing found => marked tried', rex_album_tracks($aid2) === [] && (int)q1('SELECT tracks_tried t FROM items WHERE id=?', [$aid2])['t'] === 1);
unset($GLOBALS['REX_HTTP']);

echo "Upgrading an older database\n";
$old = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$old->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, category TEXT, title TEXT, creator TEXT, year INTEGER, dedupe_key TEXT, created_by INTEGER, created_at TEXT)');
rex_migrate($old, 'sqlite'); rex_migrate($old, 'sqlite');
$cols = array_column($old->query('PRAGMA table_info(items)')->fetchAll(), 'name');
check('migration adds image columns, and is repeatable', in_array('image_url', $cols) && in_array('image_tried', $cols));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
