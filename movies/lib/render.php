<?php
declare(strict_types=1);

function movies_hue(string $seed): int
{
    return (int)(sprintf('%u', crc32($seed)) % 360);
}

function movies_head(string $title, string $active = '', string $bodyClass = ''): void
{
    $user = current_user();
    $owner = movies_is_owner($user);
    $flash = flash();
    $bodyClass = trim('house ' . $bodyClass);
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#110e0b">
<meta name="description" content="Morse Studios — films and live games from the house of AllTheRex.">
<meta name="csrf" content="<?= e(csrf_token()) ?>">
<title><?= e($title) ?> · Morse Studios</title>
<link rel="icon" href="<?= e(movies_asset('favicon.svg')) ?>" type="image/svg+xml">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,560;9..144,680&family=Outfit:wght@400;520;650&family=Syne:wght@700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= e(movies_asset('style.css')) ?>">
</head>
<body class="<?= e($bodyClass) ?>">
<a class="skip" href="#content">Skip to content</a>
<header class="mast">
  <a class="brand" href="<?= e(movies_url('')) ?>">
    <img src="<?= e(movies_asset('mark.svg')) ?>" width="42" height="42" alt="">
    <span class="word"><span>Morse</span><span>Studios</span></span>
  </a>
  <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="site-nav">Menu</button>
  <nav id="site-nav" class="mast-nav" aria-label="Morse Studios">
    <a href="<?= e(movies_url('')) ?>"<?= $active === 'house' ? ' aria-current="page"' : '' ?>>House</a>
    <a href="<?= e(movies_url('live')) ?>"<?= $active === 'live' ? ' aria-current="page"' : '' ?>>Live</a>
    <a href="<?= e(movies_url('games')) ?>"<?= $active === 'games' ? ' aria-current="page"' : '' ?>>Games</a>
  </nav>
  <div class="mast-account">
    <?php if ($user): ?>
      <?php if ($owner): ?><a href="<?= e(movies_url('admin')) ?>">Shelf desk</a><?php endif; ?>
      <a href="<?= e(movies_url('account')) ?>"<?= $active === 'account' ? ' aria-current="page"' : '' ?>><?= e($user['display_name']) ?></a>
      <form method="post" action="<?= e(movies_url('logout')) ?>"><?= csrf_field() ?><button class="text-btn" type="submit">Sign out</button></form>
    <?php else: ?>
      <a href="<?= e(movies_url('login')) ?>">Sign in</a>
      <a class="btn lamp small" href="<?= e(movies_url('register')) ?>">Create account</a>
    <?php endif; ?>
  </div>
</header>
<?php if ($flash): ?><div class="flash <?= e($flash['type'] === 'err' ? 'err' : 'ok') ?>" role="status"><?= e($flash['msg']) ?></div><?php endif; ?>
<main id="content">
<?php
}

function movies_foot(array $scripts = [], string $module = ''): void
{
    ?>
</main>
<footer class="colophon">
  <p>Morse Studios is the film and live-games house on AllTheRex.</p>
  <p><a href="/">AllTheRex</a> · <a href="/chess/">Morse Chess</a> · <a href="<?= e(movies_url('games')) ?>">Games Live</a></p>
</footer>
<script src="<?= e(movies_asset('app.js')) ?>" defer></script>
<?php foreach ($scripts as $src): ?>
<script src="<?= e($src) ?>" defer></script>
<?php endforeach; ?>
<?php if ($module !== ''): ?>
<script type="module" src="<?= e(movies_asset($module)) ?>"></script>
<?php endif; ?>
</body>
</html>
<?php
}

function movies_art(array $title, string $class = 'art'): void
{
    $hue = movies_hue($title['title']);
    $initials = initials($title['title']);
    echo '<div class="' . e($class) . '" style="--hue:' . $hue . '">';
    if ($title['poster'] !== '') {
        echo '<img class="js-fallback" src="' . e($title['poster']) . '" alt="' . e($title['title']) . ' poster" data-initials="' . e($initials) . '">';
    } else {
        echo '<div class="monogram" role="img" aria-label="' . e($title['title']) . '">' . e($initials) . '</div>';
    }
    if (!empty($title['live'])) {
        echo '<span class="pill">Live</span>';
    }
    echo '</div>';
}

function movies_home(): void
{
    $featured = movies_featured_title();
    $titles = movies_titles();
    $liveTitles = array_values(array_filter($titles, static fn (array $t): bool => !empty($t['live'])));
    $lamp = movies_live_settings();
    movies_head($featured ? $featured['title'] : 'The lamp is dark', 'house');
    ?>
    <section class="bay">
      <div class="gate">
        <div class="sprocket" aria-hidden="true"></div>
        <div class="gate-inner">
          <?php if ($featured && $featured['backdrop'] !== ''): ?>
            <img src="<?= e($featured['backdrop']) ?>" alt="">
          <?php elseif ($featured && $featured['poster'] !== ''): ?>
            <img src="<?= e($featured['poster']) ?>" alt="">
          <?php else: ?>
            <div class="lamp" aria-hidden="true">
              <div class="lamp-glow"></div>
              <div class="lamp-glass"><span></span><span></span></div>
              <div class="lamp-neck"></div>
              <div class="lamp-base"></div>
            </div>
          <?php endif; ?>
        </div>
      </div>
      <div class="bay-copy">
        <?php if ($featured): ?>
          <p class="kicker"><?= !empty($featured['live']) ? 'Live on the lamp' : 'On the shelf' ?></p>
          <h1><?= e($featured['title']) ?></h1>
          <?php if ($featured['description'] !== ''): ?><p class="lede"><?= nl2br(e($featured['description']), false) ?></p><?php endif; ?>
          <div class="actions">
            <a class="btn lamp" href="<?= e(movies_url('trailer/' . $featured['slug'])) ?>">Watch trailer</a>
            <a class="btn line" href="<?= e(movies_url('watch/' . $featured['slug'])) ?>"><?= !empty($featured['live']) ? 'Watch live' : 'Watch' ?></a>
          </div>
        <?php else: ?>
          <p class="kicker">Film and live games</p>
          <h1>The lamp is dark.</h1>
          <p class="lede">Morse Studios hangs films and live pictures for AllTheRex. The shelf stays clear until a real title is added. Games Live is already open.</p>
          <div class="actions">
            <a class="btn lamp" href="<?= e(movies_url('games')) ?>">Games Live</a>
            <a class="btn line" href="<?= e(movies_url('live')) ?>">The live lamp</a>
          </div>
        <?php endif; ?>
      </div>
    </section>

    <?php if ($lamp['onAir']): ?>
      <section class="reel" aria-labelledby="lamp-heading">
        <div class="reel-head"><h2 id="lamp-heading">The lamp is lit</h2></div>
        <a class="lamp-banner" href="<?= e(movies_url('live')) ?>">
          <span class="pill">Live</span>
          <strong><?= e($lamp['headline'] !== '' ? $lamp['headline'] : 'House camera') ?></strong>
          <span>Watch live</span>
        </a>
      </section>
    <?php endif; ?>

    <?php if ($liveTitles): ?>
      <section class="reel" aria-labelledby="live-row">
        <div class="reel-head"><h2 id="live-row">Live titles</h2></div>
        <div class="cards posters">
          <?php foreach ($liveTitles as $title) { movies_title_card($title); } ?>
        </div>
      </section>
    <?php endif; ?>

    <section class="reel" aria-labelledby="shelf-heading">
      <div class="reel-head">
        <h2 id="shelf-heading">The shelf</h2>
      </div>
      <?php if (!$titles): ?>
        <div class="coming">
          <p class="kicker">Coming soon</p>
          <h3>No titles on the shelf.</h3>
          <p>Posters, trailers, and films appear here when the house adds them. This page is not holding sample pictures.</p>
        </div>
      <?php else: ?>
        <div class="cards posters">
          <?php foreach ($titles as $title) { movies_title_card($title); } ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="reel" aria-labelledby="games-heading">
      <div class="reel-head">
        <h2 id="games-heading">Games Live</h2>
        <a href="<?= e(movies_url('games')) ?>">Search the games</a>
      </div>
      <div class="cards games">
        <?php foreach (movies_games_all() as $game) { movies_game_card($game); } ?>
      </div>
    </section>
    <?php
    movies_foot();
}

function movies_title_card(array $title): void
{
    $href = movies_url('title/' . $title['slug']);
    ?>
    <article class="poster-card">
      <a class="poster-link" href="<?= e($href) ?>">
        <?php movies_art($title); ?>
        <h3><?= e($title['title']) ?></h3>
        <?php if ($title['description'] !== ''): ?><p><?= e(mb_strimwidth($title['description'], 0, 110, '…')) ?></p><?php endif; ?>
      </a>
    </article>
    <?php
}

function movies_game_card(array $game): void
{
    ?>
    <article class="game-card" data-game-card data-hay="<?= e(movies_game_hay($game)) ?>" data-kind="<?= e($game['kind']) ?>">
      <p class="kicker"><?= e($game['kind'] === 'football' ? 'Match' : 'Board') ?></p>
      <h3><?= e($game['name']) ?></h3>
      <p><?= e($game['blurb']) ?></p>
      <div class="actions">
        <a class="btn lamp small" href="<?= e(movies_url('games/' . $game['slug'])) ?>">Watch live</a>
        <a class="btn line small" href="<?= e($game['href']) ?>">Open the game</a>
      </div>
    </article>
    <?php
}

function movies_title_page(array $title): void
{
    movies_head($title['title'], 'house');
    $watchLabel = !empty($title['live']) ? 'Watch live' : 'Watch';
    ?>
    <article class="detail">
      <div class="detail-visual">
        <?php movies_art($title, 'art tall'); ?>
      </div>
      <div class="detail-copy">
        <p class="kicker"><?= !empty($title['live']) ? 'Live title' : 'Title' ?></p>
        <h1><?= e($title['title']) ?></h1>
        <?php if ($title['description'] !== ''): ?>
          <p class="lede"><?= nl2br(e($title['description']), false) ?></p>
        <?php else: ?>
          <p class="lede">No description has been added for this title yet.</p>
        <?php endif; ?>
        <div class="actions">
          <a class="btn lamp" href="<?= e(movies_url('trailer/' . $title['slug'])) ?>">Watch trailer</a>
          <a class="btn line" href="<?= e(movies_url('watch/' . $title['slug'])) ?>"><?= e($watchLabel) ?></a>
        </div>
      </div>
    </article>
    <?php
    movies_foot();
}

function movies_screen(array $media): void
{
    echo '<div class="screen">';
    if ($media['kind'] === 'empty') {
        echo '<div class="slate" role="status"><p class="kicker">No picture yet</p><p>The house has not attached a picture to this button.</p></div>';
    } elseif ($media['kind'] === 'youtube' || $media['kind'] === 'twitch' || $media['kind'] === 'iframe') {
        echo '<iframe class="frame" src="' . e($media['src']) . '" title="' . e($media['title']) . '" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen></iframe>';
    } else {
        $kind = $media['kind'] === 'hls' ? 'hls' : 'file';
        echo '<video class="frame" controls playsinline preload="metadata" data-kind="' . e($kind) . '" data-src="' . e($media['src']) . '">';
        echo '<p>Your browser cannot play this picture. The address is <a href="' . e($media['src']) . '">the video file</a>.</p>';
        echo '</video>';
    }
    echo '</div>';
}

function movies_player_page(array $title, string $mode): void
{
    $isTrailer = $mode === 'trailer';
    $url = $isTrailer ? $title['trailerUrl'] : $title['videoUrl'];
    $media = movies_present_media($url, $title['title']);
    $label = $isTrailer ? 'Trailer' : (!empty($title['live']) ? 'Live' : 'Film');
    movies_head($label . ' · ' . $title['title'], 'house', 'theater-page');
    ?>
    <section class="theater">
      <p class="kicker"><?= e($label) ?></p>
      <h1><?= e($title['title']) ?></h1>
      <?php movies_screen($media); ?>
      <p class="backline"><a href="<?= e(movies_url('title/' . $title['slug'])) ?>">Back to the title</a></p>
    </section>
    <?php
    $scripts = [];
    if ($media['kind'] === 'hls') {
        $scripts[] = movies_asset('vendor/hls.min.js');
    }
    if ($media['kind'] === 'hls' || $media['kind'] === 'file') {
        $scripts[] = movies_asset('player.js');
    }
    movies_foot($scripts);
}

function movies_live_page(): void
{
    $lamp = movies_live_settings();
    $media = movies_present_media($lamp['onAir'] ? $lamp['playbackUrl'] : '', $lamp['headline'] !== '' ? $lamp['headline'] : 'Morse Studios live');
    movies_head('Live', 'live', 'theater-page');
    ?>
    <section class="theater">
      <p class="kicker"><?= $lamp['onAir'] ? 'On the lamp' : 'The lamp is dark' ?></p>
      <h1><?= e($lamp['headline'] !== '' ? $lamp['headline'] : 'Morse Studios live') ?></h1>
      <?php if (!$lamp['onAir']): ?>
        <div class="screen"><div class="slate" role="status"><p class="kicker">Standby</p><p>Nothing is broadcasting on the house lamp right now.</p></div></div>
      <?php else: movies_screen($media); endif; ?>
      <?php if (movies_is_owner(current_user())): ?>
        <p class="backline"><a href="<?= e(movies_url('admin')) ?>">Set the live picture</a></p>
      <?php endif; ?>
    </section>
    <?php
    $scripts = [];
    if ($media['kind'] === 'hls') {
        $scripts[] = movies_asset('vendor/hls.min.js');
    }
    if ($media['kind'] === 'hls' || $media['kind'] === 'file') {
        $scripts[] = movies_asset('player.js');
    }
    movies_foot($scripts);
}

function movies_games_page(string $q): void
{
    $games = movies_search_games($q);
    movies_head('Games Live', 'games');
    ?>
    <section class="page-intro">
      <p class="kicker">Morse Studios Games Live</p>
      <h1><?= $q === '' ? 'Find a live game' : 'Games matching “' . e($q) . '”' ?></h1>
      <form class="search" method="get" action="<?= e(movies_url('games')) ?>" role="search">
        <label for="game-q">Search games</label>
        <div class="search-row">
          <input id="game-q" type="search" name="q" value="<?= e($q) ?>" placeholder="Morse Chess" data-game-search>
          <button class="btn lamp" type="submit">Search</button>
        </div>
      </form>
    </section>
    <p class="empty-note" data-game-empty<?= $games ? ' hidden' : '' ?>>No game matches that search.</p>
    <div class="cards games" data-game-list>
      <?php foreach (movies_games_all() as $game):
          $match = $q === '' || str_contains(movies_game_hay($game), mb_strtolower($q));
          ?>
        <article class="game-card" data-game-card data-hay="<?= e(movies_game_hay($game)) ?>" data-kind="<?= e($game['kind']) ?>"<?= $match ? '' : ' hidden' ?>>
          <p class="kicker"><?= e($game['kind'] === 'football' ? 'Match' : 'Board') ?></p>
          <h3><?= e($game['name']) ?></h3>
          <p><?= e($game['blurb']) ?></p>
          <div class="actions">
            <a class="btn lamp small" href="<?= e(movies_url('games/' . $game['slug'])) ?>">Watch live</a>
            <a class="btn line small" href="<?= e($game['href']) ?>">Open the game</a>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
    <?php
    movies_foot();
}

function movies_broadcast_page(array $game, ?int $spinIndex): void
{
    $state = movies_board_state($game['slug']) ?? movies_standby_state($game);
    $segments = movies_wheel_segments();
    $angle = $spinIndex === null ? 0 : (5 * 360 - ($spinIndex * 60 + 30));
    $camera = movies_camera_url($game['slug']);
    if ($camera === '') {
        $lamp = movies_live_settings();
        if (!empty($lamp['onAir'])) {
            $camera = $lamp['playbackUrl'];
        }
    }
    $cameraMedia = movies_present_media($camera, $game['name'] . ' camera');
    $nar = movies_narration();
    $cue = movies_cue();
    $user = current_user();
    $owner = movies_is_owner($user);
    movies_head($game['name'] . ' live', 'games', 'is-broadcast');
    ?>
    <div class="sting" id="sting">
      <div class="sting-iris" aria-hidden="true"></div>
      <p class="sting-kicker">Morse Studios</p>
      <p class="sting-title">Games Live</p>
      <p class="sting-game"><?= e($game['name']) ?></p>
      <p class="sting-code" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></p>
      <a class="btn line" id="sting-skip" href="#stage">Skip intro</a>
    </div>
    <section class="stage<?= $cameraMedia['kind'] !== 'empty' ? ' has-side' : '' ?>" id="stage" tabindex="-1" data-broadcast data-board-url="<?= e(movies_url('api/board?game=' . rawurlencode($game['slug']))) ?>" data-cue-url="<?= e(movies_url('api/cue')) ?>" data-speak="<?= $owner ? '1' : '0' ?>">
      <div class="bug" id="bug" aria-live="polite">
        <span class="bug-brand">Lamp desk</span>
        <strong id="bug-label"><?= e((string)$state['label']) ?></strong>
        <span id="bug-detail"><?= e((string)$state['detail']) ?></span>
      </div>
      <div class="board-wrap">
        <canvas id="board" aria-hidden="true"></canvas>
        <?php
          $seatHome = $game['kind'] === 'football' ? 'Home' : ($game['kind'] === 'chess' ? 'White' : 'Booth');
          $seatAway = $game['kind'] === 'football' ? 'Away' : ($game['kind'] === 'chess' ? 'Black' : 'Guest');
        ?>
        <div class="namebar left" id="name-white">
          <span><?= e($seatHome) ?></span>
          <strong><?= e((string)$state['white']) ?></strong>
        </div>
        <div class="namebar right" id="name-black">
          <span><?= e($seatAway) ?></span>
          <strong><?= e((string)$state['black']) ?></strong>
        </div>
        <p class="board-caption" id="board-caption"><?= e($game['name']) ?> · <?= e((string)$state['detail']) ?></p>
      </div>
      <?php if ($cameraMedia['kind'] !== 'empty'): ?>
        <aside class="side-cam" aria-label="Booth camera">
          <p class="kicker">Booth camera</p>
          <?php movies_screen($cameraMedia); ?>
        </aside>
      <?php endif; ?>
      <aside class="narrator" aria-label="Narrator">
        <div class="nar-flag">
          <span class="lamp-dot" aria-hidden="true"></span>
          <span><strong id="nar-name"><?= e($nar['name']) ?></strong><em id="nar-role"><?= e($nar['role']) ?></em></span>
        </div>
        <p id="nar-line" aria-live="polite"><?= e($cue['text'] !== '' ? $cue['text'] : 'The booth is quiet.') ?></p>
        <?php if ($nar['audioUrl'] !== ''): ?>
          <audio id="nar-audio" controls preload="none" src="<?= e($nar['audioUrl']) ?>">Narration audio</audio>
        <?php else: ?>
          <p class="nar-hint" id="nar-hint">No narration feed is connected. The lower third still carries the booth line.</p>
          <audio id="nar-audio" hidden></audio>
        <?php endif; ?>
        <?php if ($owner): ?>
          <form class="cue-form" method="post" action="<?= e(movies_url('api/cue')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="back" value="<?= e(movies_url('games/' . $game['slug'])) ?>">
            <label for="cue-text">Booth line</label>
            <div class="search-row">
              <input id="cue-text" name="text" maxlength="240" placeholder="White has an open file.">
              <button class="btn lamp small" type="submit">Send</button>
            </div>
            <label class="check"><input type="checkbox" id="speak-here" checked> Speak on this computer</label>
          </form>
        <?php endif; ?>
      </aside>
      <aside class="wheel-dock" aria-label="Lamp wheel">
        <div class="wheel-stage">
          <div class="wheel-pointer" aria-hidden="true"></div>
          <div class="wheel" id="wheel" style="--turn: <?= (int)$angle ?>deg">
            <ol>
              <?php foreach ($segments as $label): ?><li><?= e($label) ?></li><?php endforeach; ?>
            </ol>
            <div class="wheel-hub" aria-hidden="true"></div>
          </div>
        </div>
        <form method="get" action="<?= e(movies_url('games/' . $game['slug'])) ?>" id="wheel-form">
          <button class="btn lamp" type="submit" name="spin" value="1" id="spin">Spin the lamp</button>
        </form>
        <p id="wheel-result" aria-live="polite"><?= $spinIndex === null ? 'Spin for a booth prompt.' : e($segments[$spinIndex]) ?></p>
      </aside>
    </section>
    <script type="application/json" id="board-seed"><?= json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
    <p class="backline broadcast-back"><a href="<?= e(movies_url('games')) ?>">All games</a> · <a href="<?= e($game['href']) ?>">Open <?= e($game['name']) ?></a></p>
    <?php
    $scripts = [movies_asset('app.js')];
    if ($cameraMedia['kind'] === 'hls') {
        $scripts[] = movies_asset('vendor/hls.min.js');
        $scripts[] = movies_asset('player.js');
    } elseif ($cameraMedia['kind'] === 'file') {
        $scripts[] = movies_asset('player.js');
    }
    // app.js is already in movies_foot; don't double-load. Pass only player scripts.
    $scripts = array_values(array_filter($scripts, static fn (string $s): bool => !str_contains($s, 'app.js')));
    movies_foot($scripts, 'broadcast.js');
}

function movies_auth_page(string $mode, string $error, string $email, string $name, string $next): void
{
    $login = $mode === 'login';
    movies_head($login ? 'Sign in' : 'Create account', 'account');
    ?>
    <section class="sheet">
      <p class="kicker">AllTheRex account</p>
      <h1><?= $login ? 'Sign in' : 'Create an account' ?></h1>
      <p class="lede"><?= $login
          ? 'The same account opens Morse Studios and the rest of AllTheRex.'
          : 'This creates an AllTheRex account. You can rate titles on the main site with it too.' ?></p>
      <?php if ($error !== ''): ?><div class="flash err" role="alert"><?= e($error) ?></div><?php endif; ?>
      <form method="post" class="stack" action="<?= e(movies_url($login ? 'login' : 'register')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="next" value="<?= e($next) ?>">
        <?php if (!$login): ?>
          <label>Display name
            <input name="name" required maxlength="60" autocomplete="nickname" value="<?= e($name) ?>">
          </label>
        <?php endif; ?>
        <label>Email
          <input type="email" name="email" required maxlength="190" autocomplete="email" value="<?= e($email) ?>">
        </label>
        <label>Password
          <input type="password" name="password" required minlength="8" maxlength="200" autocomplete="<?= $login ? 'current-password' : 'new-password' ?>">
        </label>
        <?php if (!$login): ?><p class="hint">At least 8 characters.</p><?php endif; ?>
        <button class="btn lamp" type="submit"><?= $login ? 'Sign in' : 'Create account' ?></button>
        <p class="hint"><?php if ($login): ?>New here? <a href="<?= e(movies_url('register') . '?next=' . rawurlencode($next)) ?>">Create an account</a><?php else: ?>Already have an account? <a href="<?= e(movies_url('login') . '?next=' . rawurlencode($next)) ?>">Sign in</a><?php endif; ?></p>
      </form>
    </section>
    <?php
    movies_foot();
}

function movies_account_page(array $user): void
{
    movies_head('Account', 'account');
    ?>
    <section class="sheet">
      <p class="kicker">Signed in</p>
      <h1><?= e($user['display_name']) ?></h1>
      <p class="lede"><?= e($user['email']) ?></p>
      <p>This is your AllTheRex account. Signing out here signs you out of the shared session.</p>
      <?php if (movies_is_owner($user)): ?>
        <p><a class="btn lamp" href="<?= e(movies_url('admin')) ?>">Open the shelf desk</a></p>
      <?php endif; ?>
      <form method="post" action="<?= e(movies_url('logout')) ?>"><?= csrf_field() ?><button class="btn line" type="submit">Sign out</button></form>
    </section>
    <?php
    movies_foot();
}

function movies_admin_page(array $state): void
{
    $doc = movies_document();
    $edit = $state['edit'] ?? null;
    $errors = $state['errors'] ?? [];
    $form = $state['form'] ?? ($edit ?: [
        'title' => '', 'description' => '', 'poster' => '', 'backdrop' => '',
        'trailerUrl' => '', 'videoUrl' => '', 'live' => false, 'featured' => false, 'slug' => '',
    ]);
    $confirm = $state['confirm'] ?? '';
    movies_head('Shelf desk', 'account');
    ?>
    <section class="page-intro">
      <p class="kicker">House only</p>
      <h1>Shelf desk</h1>
      <p class="lede">Add a real title when you have one. Playback links are public watch addresses. Stream keys stay in OBS and are rejected here.</p>
    </section>
    <?php if ($confirm !== ''):
        $victim = movies_title_by_slug($confirm); ?>
      <section class="sheet">
        <h2>Remove <?= e($victim['title'] ?? $confirm) ?>?</h2>
        <form method="post" action="<?= e(movies_url('admin')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete-title">
          <input type="hidden" name="slug" value="<?= e($confirm) ?>">
          <button class="btn lamp" type="submit">Remove it</button>
          <a class="btn line" href="<?= e(movies_url('admin')) ?>">Keep it</a>
        </form>
      </section>
    <?php endif; ?>
    <section class="sheet">
      <h2><?= $edit ? 'Edit title' : 'Add a title' ?></h2>
      <?php if ($errors && ($state['which'] ?? '') === 'title'): ?><div class="flash err" role="alert"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>
      <form method="post" class="stack" action="<?= e(movies_url('admin')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save-title">
        <input type="hidden" name="slug" value="<?= e((string)($form['slug'] ?? '')) ?>">
        <label>Title
          <input name="title" required maxlength="120" value="<?= e((string)($form['title'] ?? '')) ?>">
        </label>
        <label>Description
          <textarea name="description" maxlength="2000" rows="5"><?= e((string)($form['description'] ?? '')) ?></textarea>
        </label>
        <label>Poster image URL
          <input name="poster" type="url" inputmode="url" placeholder="https://" value="<?= e((string)($form['poster'] ?? '')) ?>">
        </label>
        <label>Backdrop image URL
          <input name="backdrop" type="url" inputmode="url" placeholder="https://" value="<?= e((string)($form['backdrop'] ?? '')) ?>">
        </label>
        <label>Trailer URL
          <input name="trailerUrl" type="url" inputmode="url" placeholder="https://" value="<?= e((string)($form['trailerUrl'] ?? '')) ?>">
        </label>
        <label>Full video or live URL
          <input name="videoUrl" type="url" inputmode="url" placeholder="https://" value="<?= e((string)($form['videoUrl'] ?? '')) ?>">
        </label>
        <label class="check"><input type="checkbox" name="live" value="1"<?= !empty($form['live']) ? ' checked' : '' ?>> This title is live</label>
        <label class="check"><input type="checkbox" name="featured" value="1"<?= !empty($form['featured']) ? ' checked' : '' ?>> Feature it on the house page</label>
        <button class="btn lamp" type="submit"><?= $edit ? 'Save title' : 'Add title' ?></button>
      </form>
      <?php if ($doc['titles']): ?>
        <ul class="edit-list">
          <?php foreach ($doc['titles'] as $title): ?>
            <li>
              <a href="<?= e(movies_url('title/' . $title['slug'])) ?>"><?= e($title['title']) ?></a>
              <a href="<?= e(movies_url('admin') . '?edit=' . rawurlencode($title['slug'])) ?>">Edit</a>
              <a href="<?= e(movies_url('admin') . '?delete=' . rawurlencode($title['slug'])) ?>">Remove</a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="hint">The shelf is empty.</p>
      <?php endif; ?>
    </section>
    <section class="sheet">
      <h2>Live lamp</h2>
      <p>Paste a public YouTube, Twitch, Cloudflare Stream, Mux, or HLS link. Do not paste an RTMP address or a stream key.</p>
      <?php if ($errors && ($state['which'] ?? '') === 'live'): ?><div class="flash err" role="alert"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>
      <form method="post" class="stack" action="<?= e(movies_url('admin')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save-live">
        <label>Headline
          <input name="headline" maxlength="140" value="<?= e($doc['live']['headline']) ?>">
        </label>
        <label>Playback URL
          <input name="playbackUrl" type="url" inputmode="url" placeholder="https://" value="<?= e($doc['live']['playbackUrl']) ?>">
        </label>
        <label class="check"><input type="checkbox" name="onAir" value="1"<?= !empty($doc['live']['onAir']) ? ' checked' : '' ?>> On air</label>
        <button class="btn lamp" type="submit">Save the lamp</button>
      </form>
    </section>
    <section class="sheet">
      <h2>Narrator</h2>
      <p>The audio link is what viewers hear in the booth. A booth line is the lower third. See the setup notes for the camera and the assistant token.</p>
      <?php if ($errors && ($state['which'] ?? '') === 'narration'): ?><div class="flash err" role="alert"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>
      <form method="post" class="stack" action="<?= e(movies_url('admin')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save-narration">
        <label>Name <input name="name" maxlength="40" value="<?= e($doc['narration']['name']) ?>"></label>
        <label>Role <input name="role" maxlength="40" value="<?= e($doc['narration']['role']) ?>"></label>
        <label>Narration audio URL
          <input name="audioUrl" type="url" inputmode="url" placeholder="https://" value="<?= e($doc['narration']['audioUrl']) ?>">
        </label>
        <button class="btn lamp" type="submit">Save narrator</button>
      </form>
    </section>
    <section class="sheet">
      <h2>Game cameras</h2>
      <p>Optional booth camera for a Games Live board. Leave blank to use the house lamp when it is on air.</p>
      <?php if ($errors && ($state['which'] ?? '') === 'cameras'): ?><div class="flash err" role="alert"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>
      <form method="post" class="stack" action="<?= e(movies_url('admin')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save-cameras">
        <?php foreach (movies_games_all() as $game): ?>
          <label><?= e($game['name']) ?>
            <input name="cameras[<?= e($game['slug']) ?>]" type="url" inputmode="url" placeholder="https://" value="<?= e((string)($doc['cameras'][$game['slug']] ?? '')) ?>">
          </label>
        <?php endforeach; ?>
        <button class="btn lamp" type="submit">Save cameras</button>
      </form>
    </section>
    <?php
    movies_foot();
}

function movies_message(string $title, string $body, int $status = 200): void
{
    http_response_code($status);
    movies_head($title, '');
    ?>
    <section class="sheet">
      <h1><?= e($title) ?></h1>
      <p class="lede"><?= e($body) ?></p>
      <p><a class="btn lamp" href="<?= e(movies_url('')) ?>">Back to the house</a></p>
    </section>
    <?php
    movies_foot();
}
