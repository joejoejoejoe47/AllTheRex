<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

/** [folder-or-path, title, emoji, kind, hue] — titles come from each app's own page/README. */
$apps = [
    ['index.php',        'AllTheRex Recommendations', '⭐', 'Ratings',   45],
    ['chess/',           'Morse Chess',               '♞',  'Game',      265],
    ['chessLegendary/',  'Morse Chess Legendary',     '♛',  'Game',      35],
    ['combocraft/',      'ComboCraft',                '⚗️', 'Game',      285],
    ['saintquest/',      'Saint Quest',               '😇', 'Game',      50],
    ['worlddomination/', 'World Domination',          '🌍', 'Game',      205],
    ['vchat/',           'vchat Group Video Meetings','📹', 'Tool',      215],
    ['studios/',         'Morse Studios',             '🎬', 'Creative',  330],
    ['urbank/',          'UMU Basket Tracker',        '💱', 'Finance',   150],
    ['morse/',           'Survival Wilderness',       '🏕️', 'Game',      130],
    ['game/',            'Morse 3D Sky Builder',      '🏗️', 'Game',      195],
    ['mars/',            'Mars Horizon',              '🪐', 'Game',      15],
    ['rexy/',            'Rexy: Escape the Hunters',  '🦖', 'Game',      110],
    ['GEORGES/',         'Dino Creator Tycoon Deluxe','🦕', 'Game',      95],
    ['uni/',             'Protect the Unicorn',       '🦄', 'Game',      310],
    ['crusade/',         'Third Crusade',             '🛡️', 'Game',      20],
    ['marymusic/',       '4-Lane Rhythm Game',        '🎵', 'Game',      300],
    ['talk/',            'Princess Math Castle',      '👑', 'Kids',      335],
    ['squares/',         '2D Physics Sandbox',        '🟦', 'Sandbox',   225],
    ['sat%20super/',     'Cosmic Gravity Sandbox',    '🌌', 'Sandbox',   250],
    ['gene/',            'Allele Drift Simulator',    '🧬', 'Science',   170],
    ['gene%20v.2/',      'Neon Allele Drift Lab',     '🔬', 'Science',   180],
    ['nuke/',            'Suburban Life Simulator',   '🏠', 'Sim',       160],
    ['re/',              'Altamint Property Tycoon',  '🏙️', 'Sim',       190],
    ['project/',         'Khazad-dûm Economy',        '⛏️', 'Sim',       30],
    ['proof/',           "The Settler's Codex",       '📜', 'Guide',     40],
    ['bn/',              'The Table',                 '🃏', 'Game',      350],
    ['40/',              'BakeAI Dessert Creator',    '🧁', 'Creative',  340],
    ['music/',           'Victorian Mansion Walkthrough','🏰', '3D',     270],
    ['video/',           'The Shattered Crown',       '👑', 'Story',     55],
    ['ai/',              'OmniAI Multimodal Chat',    '🤖', 'AI',        200],
    ['supers/',          'Gemini OmniStudio Ultra',   '✨', 'AI',        260],
    ['chat/',            'Cinematic Engine X',        '🎥', 'AI',        10],
    ['big%20mabn/',      'AI Neural Upscaler',        '🖼️', 'AI',        175],
    ['u/',               'Mortisify Ultra',           '⚡', 'Creative',  60],
    ['goblin/',          'Visual Node & Screen Builder','🧩', 'Tool',    240],
    ['gh/',              'Smooth Audio Narrator',     '🎙️', 'Tool',      155],
    ['dg/',              'Base64 Image Display',      '🔡', 'Tool',      220],
    ['chords/',          'Chord Finder',              '🎸', 'Music',     25],
];
// Only list apps that exist on this server.
$apps = array_values(array_filter($apps, function ($a) {
    $p = rawurldecode(rtrim($a[0], '/'));
    return $a[0] === 'index.php' || is_dir(__DIR__ . '/' . $p);
}));

page_head('Apps', 'apps');
?>
<h1 class="sec">All the apps</h1>
<p class="muted">Everything on AllTheRex.com in one place. Pick a tile to open it.</p>
<div class="appgrid">
<?php foreach ($apps as [$path, $title, $icon, $kind, $hue]): ?>
  <a class="apptile" href="<?= e(url($path)) ?>">
    <span class="appicon" style="--h:<?= (int)$hue ?>" aria-hidden="true"><?= e($icon) ?></span>
    <span class="apptitle"><?= e($title) ?></span>
    <span class="appkind"><?= e($kind) ?></span>
  </a>
<?php endforeach; ?>
</div>
<?php page_foot();
