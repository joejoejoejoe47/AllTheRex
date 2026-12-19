<?php
declare(strict_types=1);
/**
 * Offline tests for the Chord Finder:  php chords/tests/run.php
 * Builds a synthetic C - Am - F - G song and checks the analyzer finds it.
 * Not needed on the server; safe to leave out of deployment.
 */
require __DIR__ . '/../lib/analyzer.php';
require __DIR__ . '/../lib/lyrics.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . ($ok || $detail === '' ? '' : "  -> $detail") . "\n";
}

/** Synthesize a chord progression as s16le PCM. $semitone shifts everything (for key tests). */
function synth(array $prog, int $sr, float $bpm, int $bars, float $cents = 0.0, int $semitone = 0): string {
    $beat = 60.0 / $bpm; $barLen = (int)($sr * $beat * 4);
    $pcm = '';
    for ($bar = 0; $bar < $bars; $bar++) {
        [$name, $notes] = $prog[$bar % count($prog)];
        $buf = array_fill(0, $barLen, 0.0);
        foreach ($notes as $semi) {
            $f = 261.63 * 2 ** (($semi + $semitone + $cents / 100) / 12);
            for ($h = 1; $h <= 4; $h++) {
                $w = 2 * M_PI * $f * $h / $sr;
                for ($i = 0; $i < $barLen; $i++) $buf[$i] += sin($w * $i) / $h;
            }
        }
        for ($i = 0; $i < $barLen; $i++) $buf[$i] *= 0.05 * exp(-0.3 * $i / $sr);
        for ($b = 0; $b < 4; $b++) {                       // kick on every beat
            $s = (int)($b * $beat * $sr);
            for ($i = 0; $i < (int)(0.08 * $sr) && $s + $i < $barLen; $i++) {
                $buf[$s + $i] += 0.4 * sin(2 * M_PI * 60 * $i / $sr) * exp(-40 * $i / $sr);
            }
        }
        $ints = [];
        foreach ($buf as $v) $ints[] = (int)max(-32767, min(32767, round($v * 32767 * 0.9)));
        $pcm .= pack('s*', ...$ints);
    }
    return $pcm;
}


/**
 * A band-like song: bass on every beat, strummed chords, a wandering melody, kick/snare/hi-hat.
 * $chords = list of [name, root pitch class, intervals]; each lasts $beatsEach beats. Deterministic.
 */
function band(array $chords, int $sr, float $bpm, int $beatsEach, int $seed = 5): string {
    mt_srand($seed);
    $beat = 60.0 / $bpm; $len = (int)($sr * $beat * $beatsEach * count($chords)); $buf = array_fill(0, $len, 0.0);
    $tone = function (float $f, float $t0, float $dur, float $amp, float $decay) use (&$buf, $sr, $len): void {
        $i0 = (int)($t0 * $sr); $n = min((int)($dur * $sr), $len - $i0);
        for ($h = 1; $h <= 6 && $f * $h < 3800; $h++) {
            $w = 2 * M_PI * $f * $h / $sr; $ph = mt_rand() / mt_getrandmax() * 6.28;
            for ($i = 0; $i < $n; $i++) $buf[$i0 + $i] += $amp * sin($w * $i + $ph) / $h * exp(-$decay * $i / $sr) * min(1.0, $i / 40);
        }
    };
    $midi = fn(int $m): float => 440.0 * 2 ** (($m - 69) / 12);
    foreach ($chords as $c => [$name, $root, $iv]) {
        $t0 = $c * $beatsEach * $beat;
        for ($b = 0; $b < $beatsEach; $b++) $tone($midi(36 + $root), $beat * 0.9, 0, 0, 0) ?: $tone($midi(36 + $root), $t0 + $b * $beat, $beat * 0.9, 0.7, 2.5);
        foreach ($iv as $k => $semi) $tone($midi(55 + (($root + $semi - 55) % 12 + 12) % 12 + ($k % 2) * 12), $t0 + $k * 0.012, $beat * $beatsEach, 0.35, 2.5);
        for ($b = 0; $b < $beatsEach; $b++) if (mt_rand(0, 3)) $tone($midi(72 + ($root + [0, 2, 4, 7][mt_rand(0, 3)]) % 12), $t0 + $b * $beat + 0.03, $beat * 0.7, 0.25, 2.0);
    }
    for ($b = 0; $b < $beatsEach * count($chords); $b++) {                 // drums
        $i0 = (int)($b * $beat * $sr);
        for ($i = 0; $i < (int)(0.12 * $sr) && $i0 + $i < $len; $i++) {
            $x = $i / $sr;
            $buf[$i0 + $i] += $b % 2 === 0 ? 0.9 * sin(2 * M_PI * (50 + 80 * exp(-30 * $x)) * $x) * exp(-25 * $x)
                                           : 0.5 * (mt_rand() / mt_getrandmax() * 2 - 1) * exp(-28 * $x);
        }
    }
    $max = max(array_map('abs', $buf)) * 1.05; $ints = [];
    foreach ($buf as $v) $ints[] = (int)round($v / $max * 32767 * 0.9);
    return pack('s*', ...$ints);
}

$sr = ChordAnalyzer::SR;
$prog = [['C', [0, 4, 7]], ['Am', [9, 0, 4]], ['F', [5, 9, 0]], ['G', [7, 11, 2]]];
$bpm = 100.0; $barSec = 2.4;

echo "Progression C - Am - F - G, 16 bars\n";
$t0 = microtime(true);
$r = ChordAnalyzer::analyzePcm(synth($prog, $sr, $bpm, 16), $sr);
$secs = microtime(true) - $t0;
$names = array_column($r['chords'], 'chord');
echo "  detected: " . implode(' ', $names) . "\n";
check('finds all 16 chords in order', $names === array_merge(...array_fill(0, 4, ['C', 'Am', 'F', 'G'])), implode(' ', $names));
$offBy = 0.0;
foreach ($r['chords'] as $i => $c) $offBy = max($offBy, abs($c['start'] - $i * $barSec));
check('chord changes land within 0.4 s of the bar lines', $offBy < 0.4, "max error $offBy s");
check('key is C major', $r['key']['name'] === 'C major', $r['key']['name']);
check('tempo within 5% of 100 BPM (or a clean half/double)', in_array(true, array_map(fn($m) => abs($r['tempo'] - 100 * $m) < 5 * $m, [0.5, 1, 2]), true), (string)$r['tempo']);
check('duration is 38.4 s', abs($r['duration'] - 38.4) < 0.05, (string)$r['duration']);
echo "  (analysis took " . round($secs, 1) . " s for 38 s of audio, memory peak " . round(memory_get_peak_usage() / 1048576) . " MB)\n";

echo "Band-style song: bass, melody, drums, two chords per bar (G D Em C, 16 chords)\n";
$M = fn(string $n, int $r, array $iv) => [$n, $r, $iv];
$seq = [];
foreach (range(1, 4) as $_) foreach ([['G', 7, [0, 4, 7]], ['D', 2, [0, 4, 7]], ['Em', 4, [0, 3, 7]], ['C', 0, [0, 4, 7]]] as $c) $seq[] = $c;
$rb = ChordAnalyzer::analyzePcm(band($seq, $sr, 110.0, 2), $sr);
$beatSec = 60 / 110; $chordSec = 2 * $beatSec; $okTime = 0; $total = 0; $okRoot = 0;
$rootOf = fn(string $c): string => preg_match('/^[A-G][#b]?/', $c, $m) ? $m[0] : '';
for ($t = 0.1; $t < 16 * $chordSec - 0.2; $t += 0.1) {
    $truth = $seq[(int)($t / $chordSec)][0]; $found = 'N';
    foreach ($rb['chords'] as $d) if ($d['start'] <= $t && $t < $d['end']) { $found = $d['chord']; break; }
    $total++; if ($found === $truth) $okTime++; if ($rootOf($found) === $rootOf($truth)) $okRoot++;
}
echo "  detected: " . implode(' ', array_column($rb['chords'], 'chord')) . "\n";
check('at least 70% of the song has exactly the right chord', $okTime / $total >= 0.70, round(100 * $okTime / $total) . '%');
check('at least 85% has the right root', $okRoot / $total >= 0.85, round(100 * $okRoot / $total) . '%');
check('finds the fast changes: 12 to 24 chord segments for 16 real chords', count($rb['chords']) >= 12 && count($rb['chords']) <= 24, (string)count($rb['chords']));
check('key is G major and tempo is about 110', $rb['key']['name'] === 'G major' && abs($rb['tempo'] - 110) < 6, $rb['key']['name'] . ' ' . $rb['tempo']);

echo "Detuned recording (+30 cents) and transposed (up 2 semitones to D major)\n";
$r2 = ChordAnalyzer::analyzePcm(synth($prog, $sr, $bpm, 8, 30.0, 2), $sr);
$names2 = array_column($r2['chords'], 'chord');
check('still reads D Bm G A', $names2 === ['D', 'Bm', 'G', 'A', 'D', 'Bm', 'G', 'A'], implode(' ', $names2));
check('tuning offset reported near +30 cents', abs($r2['tuning_cents'] - 30) < 12, (string)$r2['tuning_cents']);
check('key is D major, sharp spelling', $r2['key']['name'] === 'D major' && $r2['flats'] === false, $r2['key']['name']);

echo "Flat keys spell with flats\n";
$r3 = ChordAnalyzer::analyzePcm(synth($prog, $sr, $bpm, 8, 0.0, 5), $sr);   // F major: F Dm Bb C
$names3 = array_column($r3['chords'], 'chord');
check('F Dm Bb C', $names3 === ['F', 'Dm', 'Bb', 'C', 'F', 'Dm', 'Bb', 'C'], implode(' ', $names3));

echo "Edge cases\n";
try { ChordAnalyzer::analyzePcm(str_repeat("\0\0", $sr * 10), $sr); check('silence is rejected', false); }
catch (RuntimeException $e) { check('silence is rejected', str_contains($e->getMessage(), 'silent')); }
try { ChordAnalyzer::analyzePcm(str_repeat("\x10\x00", $sr * 2), $sr); check('short clip is rejected', false); }
catch (RuntimeException $e) { check('short clip is rejected', str_contains($e->getMessage(), '5 seconds')); }

echo "Chord sheet alignment\n";
$chords = [['start' => 0, 'end' => 2.4, 'chord' => 'C'], ['start' => 2.4, 'end' => 4.8, 'chord' => 'Am'],
           ['start' => 4.8, 'end' => 7.2, 'chord' => 'F'], ['start' => 7.2, 'end' => 9.6, 'chord' => 'G']];
$words = [];
foreach ([['Hello', 3.0], ['darkness', 4.0], ['my', 5.0], ['old', 6.0], ['friend', 7.5]] as [$w, $s]) {
    $words[] = ['w' => $w, 'start' => $s, 'end' => $s + 0.4];
}
$sheet = ChordAnalyzer::buildSheet($chords, [['start' => 3.0, 'end' => 8.0, 'text' => 'x', 'words' => $words]]);
check('intro becomes an instrumental line', $sheet[0]['kind'] === 'instrumental' && count($sheet[0]['items']) === 2);
$got = array_map(fn($i) => $i['chord'], $sheet[1]['items']);
check('lyric line opens with the sounding chord, then marks changes', $got === ['Am', null, 'F', null, 'G'], json_encode($got));

echo "Songs with no lyrics get short rows to follow\n";
$ten = [];
foreach (range(0, 9) as $i) $ten[] = ['start' => $i * 2.4, 'end' => ($i + 1) * 2.4, 'chord' => ['C', 'Am', 'F', 'G'][$i % 4]];
$rows = ChordAnalyzer::buildSheet($ten, []);
check('10 chords make rows of 4, 4 and 2', array_map(fn($r) => count($r['items']), $rows) === [4, 4, 2], json_encode(array_map(fn($r) => count($r['items']), $rows)));
check('only the first row of a stretch is marked first', array_column($rows, 'first') === [true, false, false]);
check('each row runs from its first chord to its last', abs($rows[1]['start'] - 9.6) < 0.01 && abs($rows[1]['end'] - 19.2) < 0.01, "{$rows[1]['start']}-{$rows[1]['end']}");
check('rows are contiguous so one row is always highlighted', abs($rows[0]['end'] - $rows[1]['start']) < 0.01 && abs($rows[1]['end'] - $rows[2]['start']) < 0.01);

echo "Lyrics audio built from browser-decoded samples (no ffmpeg)\n";
$samples = pack('s*', 0, 1000, -1000, 32767);
$wav = ChordLyrics::wavFromPcm($samples, 8000);
$h = unpack('a4riff/Vsize/a4wave/a4fmt/Vfmtlen/vtype/vch/Vrate/Vbyterate/valign/vbits/a4data/Vlen', $wav);
check('valid RIFF/WAVE header', $h['riff'] === 'RIFF' && $h['wave'] === 'WAVE' && $h['fmt'] === 'fmt ' && $h['data'] === 'data');
check('mono 16-bit PCM at 8000 Hz', $h['type'] === 1 && $h['ch'] === 1 && $h['rate'] === 8000 && $h['bits'] === 16 && $h['byterate'] === 16000);
check('sizes match the samples', $h['len'] === 8 && $h['size'] === 36 + 8 && strlen($wav) === 44 + 8);
check('samples follow the header unchanged', substr($wav, 44) === $samples);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
