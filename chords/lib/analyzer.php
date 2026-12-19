<?php
declare(strict_types=1);

require_once __DIR__ . '/fft.php';

/**
 * Chord, key and tempo analysis in plain PHP (no extensions, no Composer).
 *
 * Input is raw mono 16-bit little-endian PCM at 8 kHz.
 *   1. Short-time FFT -> a per-semitone spectrum (C2..C7), corrected for tuning.
 *   2. A median filter over time keeps notes that last and drops drum hits (harmonic/percussive split).
 *   3. Beat tracking (onset envelope + dynamic programming), so chords are decided once per beat.
 *   4. Each beat is scored against chord templates, with a bonus for the bass note and for chords that
 *      belong to the song's key, then Viterbi-smoothed.
 *   5. Key from the average chroma (Krumhansl-Kessler); tempo from the beat spacing.
 */
final class ChordAnalyzer
{
    public const SR = 8000;
    public const BLOCK = 128;   // samples per onset/energy block (62.5 per second)

    /** Tunable settings. Defaults were chosen on a band-style benchmark (drums, bass, melody, fast changes). */
    public static array $tune = [
        'n'     => 4096,   // FFT window: 4096 = 0.51 s (finer pitch), 2048 = 0.26 s (finer timing)
        'hop'   => 1024,   // frames 0.128 s apart
        'med'   => 1,      // frames in the time-median filter (1 = off; it blurred changes)
        'white' => 0.0,    // spectral whitening strength 0..1
        'bassw' => 0.9,    // weight of "the bass note is the chord root"
        'dia'   => 0.2,    // bonus for chords that fit the key (it keeps odd one-off chords out)
        'tau'   => 0.7,    // a 7th counts when its note is this share of a normal chord tone
        'tausus' => 0.4,   // a sus chord: the third is under this share of the 4th/2nd
        'stay'  => 0.3,    // chance the chord carries on, on a beat where changes are common
        'stayhi' => 0.97,  // ... and on beats where changes are rare (in between the bar's strong beats)
        'meter' => 1,      // 1 = learn which beats chords change on; 0 = treat every beat alike
        'gain'  => 5.0,    // how sharply similarity turns into evidence
        'off'   => 0.0,    // shift the frames used for each beat, as a fraction of a beat
        'sub'   => 1,      // beat subdivisions decoded separately (1 = once per beat)
        'tight' => 100.0,  // beat tracker: how strictly beats follow the tempo
        'hi'    => 84,     // highest semitone used (84 = C6)
        'agg'   => 1,      // 1 = strongest bin per semitone, 0 = sum of bins
        'floor' => 6.0,    // subtract this multiple of the local noise floor (drums, hiss, overtones)
    ];

    private const SHARP = ['C', 'C#', 'D', 'D#', 'E', 'F', 'F#', 'G', 'G#', 'A', 'A#', 'B'];
    private const FLAT  = ['C', 'Db', 'D', 'Eb', 'E', 'F', 'Gb', 'G', 'Ab', 'A', 'Bb', 'B'];

    /** Stage 1 chord vocabulary. 7ths, sus and dim are decided in stage 2 (see refineQualities). */
    private const TRIADS = [
        ''  => [0, 4, 7],
        'm' => [0, 3, 7],
    ];

    private const MAJOR_PROFILE = [6.35, 2.23, 3.48, 2.33, 4.38, 4.09, 2.52, 5.19, 2.39, 3.66, 2.29, 2.88];
    private const MINOR_PROFILE = [6.33, 2.68, 3.52, 5.38, 2.60, 3.53, 2.54, 4.75, 3.98, 2.69, 3.34, 3.17];

    private const M_LO = 36;    // lowest semitone analysed (C2, 65 Hz)
    private const BASS_HI = 55; // the bass line lives below G3

    /**
     * @param string $pcm raw s16le mono audio
     * @return array<string,mixed>
     */
    public static function analyzePcm(string $pcm, int $sr = self::SR, bool $extended = true, ?callable $progress = null): array
    {
        $progress = $progress ?? static function (string $stage, float $frac): void {};
        $t = self::$tune;
        $N = (int)$t['n']; $HOP = (int)$t['hop'];
        $nSamples = intdiv(strlen($pcm), 2);
        $duration = $nSamples / $sr;
        if ($duration < 5.0) {
            throw new RuntimeException('That clip is under 5 seconds. Upload a full song or a longer section.');
        }

        $progress('Measuring loudness and rhythm', 0.30);
        [$blockE, $onsetEnv] = self::blockEnergies($pcm, $nSamples);
        if (max($blockE) < 1e-9) {
            throw new RuntimeException('The file is silent. Check the recording and upload it again.');
        }

        $nFrames = intdiv($nSamples - $N, $HOP) + 1;
        $fft = new ChordFft($N);
        $window = [];
        for ($i = 0; $i < $N; $i++) $window[$i] = 0.5 - 0.5 * cos(2 * M_PI * $i / ($N - 1));

        $progress('Estimating tuning', 0.36);
        $tuning = self::estimateTuning($pcm, $nFrames, $fft, $window, $sr, $N, $HOP);

        $progress('Computing the pitch spectrum', 0.42);
        $P = self::pitchSpectrum($pcm, $nFrames, $fft, $window, $sr, $tuning, $N, $HOP);   // [frame][semitone]
        $P = self::cleanSpectrum($P, (int)$t['med'], (float)$t['white']);

        $progress('Building chroma', 0.62);
        $chroma = []; $bass = [];
        $span = (int)self::$tune['hi'] - self::M_LO + 1;
        for ($f = 0; $f < $nFrames; $f++) {
            $c = array_fill(0, 12, 0.0); $b = array_fill(0, 12, 0.0);
            for ($i = 0; $i < $span; $i++) {
                $m = self::M_LO + $i;
                $c[$m % 12] += $P[$f][$i];
                if ($m <= self::BASS_HI) $b[$m % 12] += $P[$f][$i];
            }
            $chroma[$f] = self::unit($c);
            $bs = array_sum($b);
            $bass[$f] = $bs > 0 ? array_map(static fn($v) => $v / $bs, $b) : $b;
        }

        $progress('Finding the key', 0.68);
        $key = self::detectKey($chroma);
        $flats = self::prefersFlats($key['tonic_index'], $key['mode']);
        $names = $flats ? self::FLAT : self::SHARP;

        $progress('Tracking the beat', 0.74);
        $tempo = self::estimateTempo($onsetEnv, $sr / self::BLOCK);
        $beats = self::trackBeats($onsetEnv, $sr / self::BLOCK, $tempo, (float)$t['tight']);   // seconds
        $beats = self::fitGrid($beats, $duration, $tempo);
        $steps = self::subdivide($beats, max(1, (int)$t['sub']));

        $progress('Matching chords', 0.82);
        $frameT = [];
        for ($f = 0; $f < $nFrames; $f++) $frameT[$f] = ($f * $HOP + $N / 2) / $sr;
        [$bc, $bb, $rms] = self::syncToSteps($steps, $frameT, $chroma, $bass, $blockE, $sr, $duration);
        $stayAt = (int)$t['meter'] === 1 ? self::stayProfile($bc, $bb, (float)$t['stay'], (float)$t['stayhi']) : array_fill(0, count($bc), (float)$t['stay']);
        $path = self::decodeChords($bc, $bb, $rms, $key, $stayAt);          // stage 1: major / minor skeleton
        $labelsPerStep = self::refineQualities($path['states'], $path['labels'], $bc, $names, $extended);   // stage 2: 7ths, sus
        $chords = self::segments($labelsPerStep, $steps, $duration);
        $key = self::chooseRelativeKey($key, $chords, $duration);

        if (count($beats) > 8) {
            $iv = []; for ($i = 1; $i < count($beats); $i++) $iv[] = $beats[$i] - $beats[$i - 1];
            sort($iv); $med = $iv[intdiv(count($iv), 2)];
            if ($med > 0) $tempo = 60.0 / $med;
        }
        return [
            'tempo' => round($tempo, 1),
            'key' => $key,
            'tuning_cents' => round($tuning * 100, 1),
            'chords' => $chords,
            'flats' => $flats,
            'duration' => round($duration, 2),
        ];
    }

    /**
     * Energy per BLOCK, and an onset envelope (rises in loudness) from the raw signal plus a
     * pre-emphasised copy, so hi-hats and snares count as much as the kick.
     * @return array{0:float[],1:float[]}
     */
    private static function blockEnergies(string $pcm, int $nSamples): array
    {
        $E = []; $E2 = [];
        $nBlocks = intdiv($nSamples, self::BLOCK);
        $prev = 0;
        for ($b = 0; $b < $nBlocks; $b++) {
            $s = unpack('s*', substr($pcm, $b * self::BLOCK * 2, self::BLOCK * 2));
            $e = 0.0; $e2 = 0.0;
            foreach ($s as $v) { $e += $v * $v; $d = $v - $prev; $e2 += $d * $d; $prev = $v; }
            $E[] = $e / (32768.0 * 32768.0);
            $E2[] = $e2 / (32768.0 * 32768.0);
        }
        $env = [];
        $a = 0.0; $c = 0.0;
        for ($i = 0; $i < $nBlocks; $i++) {
            $x = sqrt($E[$i]); $y = sqrt($E2[$i]);
            $env[$i] = max(0.0, $x - $a) + max(0.0, $y - $c);
            $a = $x * 0.5 + $a * 0.5; $c = $y * 0.5 + $c * 0.5;   // short memory so sustained notes do not count
        }
        return [$E, $env];
    }

    /** @return float[] */
    private static function windowed(string $pcm, int $start, array $window, int $n): array
    {
        $s = unpack('s*', substr($pcm, $start * 2, $n * 2));
        $out = [];
        $have = count($s);
        for ($i = 0; $i < $n; $i++) $out[$i] = $i < $have ? $s[$i + 1] * $window[$i] / 32768.0 : 0.0;
        return $out;
    }

    /** Offset (in semitones, -0.5..0.5) of the recording from A=440. */
    private static function estimateTuning(string $pcm, int $nFrames, ChordFft $fft, array $window, int $sr, int $N, int $HOP): float
    {
        $binHz = $sr / $N;
        $kLo = (int)ceil(100 / $binHz);
        $kHi = (int)floor(1500 / $binHz);
        $picks = [];
        $want = min($nFrames, 80);
        for ($i = 0; $i < $want; $i++) $picks[] = (int)floor($i * $nFrames / $want);
        $s = 0.0; $c = 0.0;
        for ($p = 0; $p < count($picks); $p += 2) {
            $a = self::windowed($pcm, $picks[$p] * $HOP, $window, $N);
            $b = isset($picks[$p + 1]) ? self::windowed($pcm, $picks[$p + 1] * $HOP, $window, $N) : $a;
            foreach ($fft->magnitudePair($a, $b) as $mag) {
                $max = 0.0;
                for ($k = $kLo; $k <= $kHi; $k++) if ($mag[$k] > $max) $max = $mag[$k];
                if ($max <= 0) continue;
                $thr = 0.1 * $max;
                for ($k = $kLo; $k <= $kHi; $k++) {
                    $m = $mag[$k];
                    if ($m > $thr && $m > $mag[$k - 1] && $m >= $mag[$k + 1]) {
                        $den = $mag[$k - 1] - 2 * $m + $mag[$k + 1];
                        $d = $den != 0.0 ? 0.5 * ($mag[$k - 1] - $mag[$k + 1]) / $den : 0.0;
                        $midi = 69 + 12 * log((($k + $d) * $binHz) / 440.0, 2);
                        $dev = $midi - round($midi);
                        $s += $m * sin(2 * M_PI * $dev);
                        $c += $m * cos(2 * M_PI * $dev);
                    }
                }
            }
        }
        if ($s == 0.0 && $c == 0.0) return 0.0;
        return atan2($s, $c) / (2 * M_PI);
    }

    /**
     * STFT -> energy per semitone (C2..C7). Bins nearer than 0.4 semitone to a note count toward it.
     * @return float[][] [frame][semitone - M_LO]
     */
    private static function pitchSpectrum(string $pcm, int $nFrames, ChordFft $fft, array $window, int $sr, float $tuning, int $N, int $HOP): array
    {
        $binHz = $sr / $N;
        $ks = []; $idx = []; $ws = [];
        for ($k = (int)ceil(60 / $binHz); $k <= (int)floor(2200 / $binHz); $k++) {
            $midi = 69 + 12 * log(($k * $binHz) / 440.0, 2) - $tuning;
            $near = (int)round($midi);
            $dev = abs($midi - $near);
            if ($dev >= 0.4 || $near < self::M_LO || $near > (int)self::$tune['hi']) continue;
            $ks[] = $k; $idx[] = $near - self::M_LO; $ws[] = 1.0 - $dev / 0.4;
        }
        $nb = count($ks); $span = (int)self::$tune['hi'] - self::M_LO + 1;
        $P = [];
        for ($f = 0; $f < $nFrames; $f += 2) {
            $a = self::windowed($pcm, $f * $HOP, $window, $N);
            $hasB = ($f + 1) < $nFrames;
            $b = $hasB ? self::windowed($pcm, ($f + 1) * $HOP, $window, $N) : array_fill(0, $N, 0.0);
            [$ma, $mb] = $fft->magnitudePair($a, $b);
            foreach ([[$f, $ma], [$f + 1, $mb]] as [$ft, $mag]) {
                if ($ft >= $nFrames) break;
                $row = array_fill(0, $span, 0.0);
                if (self::$tune['agg']) {
                    for ($i = 0; $i < $nb; $i++) { $v = $ws[$i] * sqrt($mag[$ks[$i]]); if ($v > $row[$idx[$i]]) $row[$idx[$i]] = $v; }
                } else {
                    for ($i = 0; $i < $nb; $i++) $row[$idx[$i]] += $ws[$i] * sqrt($mag[$ks[$i]]);
                }
                if (self::$tune['floor'] > 0) {            // subtract a share of the local median (noise floor)
                    $fl = (float)self::$tune['floor']; $copy = $row;
                    for ($i = 0; $i < $span; $i++) {
                        $w = array_slice($copy, max(0, $i - 8), min($span, $i + 9) - max(0, $i - 8)); sort($w);
                        $row[$i] = max(0.0, $copy[$i] - $fl * $w[intdiv(count($w), 2)]);
                    }
                }
                $P[$ft] = $row;
            }
        }
        return $P;
    }

    /**
     * Keep what lasts, drop what is short: a median over time of each semitone removes drum hits and
     * clicks. Optional whitening divides each note by the loudness around it so no one note dominates.
     * @param float[][] $P
     * @return float[][]
     */
    private static function cleanSpectrum(array $P, int $med, float $white): array
    {
        $nF = count($P); $span = count($P[0]);
        if ($white > 0) {
            foreach ($P as $f => $row) {
                $out = [];
                for ($i = 0; $i < $span; $i++) {
                    $lo = max(0, $i - 12); $hi = min($span - 1, $i + 12); $s = 0.0;
                    for ($j = $lo; $j <= $hi; $j++) $s += $row[$j];
                    $out[$i] = $row[$i] / (pow($s / ($hi - $lo + 1), $white) + 1e-6);
                }
                $P[$f] = $out;
            }
        }
        if ($med <= 1) return $P;
        $h = intdiv($med, 2);
        $R = [];
        for ($f = 0; $f < $nF; $f++) $R[$f] = array_fill(0, $span, 0.0);
        for ($i = 0; $i < $span; $i++) {
            for ($f = 0; $f < $nF; $f++) {
                $w = [];
                for ($j = max(0, $f - $h); $j <= min($nF - 1, $f + $h); $j++) $w[] = $P[$j][$i];
                sort($w);
                $R[$f][$i] = $w[intdiv(count($w), 2)];
            }
        }
        return $R;
    }

    private static function unit(array $v): array
    {
        $n = sqrt(array_sum(array_map(static fn($x) => $x * $x, $v)));
        return $n > 0 ? array_map(static fn($x) => $x / $n, $v) : $v;
    }

    /** @return array{tonic:string,tonic_index:int,mode:string,name:string,confidence:float} */
    private static function detectKey(array $chroma): array
    {
        $mean = array_fill(0, 12, 0.0);
        foreach ($chroma as $c) foreach ($c as $i => $v) $mean[$i] += $v;
        $best = [-2.0, 0, 'major'];
        for ($tonic = 0; $tonic < 12; $tonic++) {
            foreach (['major' => self::MAJOR_PROFILE, 'minor' => self::MINOR_PROFILE] as $mode => $prof) {
                $rot = [];
                for ($i = 0; $i < 12; $i++) $rot[$i] = $prof[($i - $tonic + 12) % 12];
                $r = self::pearson($mean, $rot);
                if ($r > $best[0]) $best = [$r, $tonic, $mode];
            }
        }
        [$score, $tonic, $mode] = $best;
        return ['tonic' => self::SHARP[$tonic], 'tonic_index' => $tonic, 'mode' => $mode,
                'name' => self::SHARP[$tonic] . ' ' . $mode, 'confidence' => round($score, 3)];
    }

    private static function pearson(array $a, array $b): float
    {
        $n = count($a);
        $ma = array_sum($a) / $n; $mb = array_sum($b) / $n;
        $num = 0.0; $da = 0.0; $db = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $x = $a[$i] - $ma; $y = $b[$i] - $mb;
            $num += $x * $y; $da += $x * $x; $db += $y * $y;
        }
        return ($da > 0 && $db > 0) ? $num / sqrt($da * $db) : 0.0;
    }

    private static function prefersFlats(int $tonic, string $mode): bool
    {
        $majorTonic = $mode === 'major' ? $tonic : ($tonic + 3) % 12;
        return in_array($majorTonic, [5, 10, 3, 8, 1], true);   // F Bb Eb Ab Db
    }

    /** Tempo (BPM) from the autocorrelation of the onset envelope. */
    private static function estimateTempo(array $on, float $fps): float
    {
        $len = min(count($on), (int)($fps * 180));
        if ($len < $fps * 6) return 0.0;
        $on = array_slice($on, 0, $len);
        $mean = array_sum($on) / $len;
        foreach ($on as $i => $v) $on[$i] = $v - $mean;
        $best = 0.0; $bestBpm = 0.0;
        for ($bpm = 60.0; $bpm <= 180.0; $bpm += 0.5) {
            $lag = 60.0 / $bpm * $fps;
            $score = self::lagScore($on, $len, $lag) + 0.5 * self::lagScore($on, $len, 2 * $lag);
            $oct = log($bpm / 110.0, 2) / 0.9;
            $score *= exp(-0.5 * $oct * $oct);         // gentle preference for everyday tempos
            if ($score > $best) { $best = $score; $bestBpm = $bpm; }
        }
        return $bestBpm;
    }

    private static function lagScore(array $x, int $len, float $lag): float
    {
        $li = (int)floor($lag); $fr = $lag - $li;
        $sum = 0.0; $cnt = 0;
        for ($i = 0; $i + $li + 1 < $len; $i++) {
            $sum += $x[$i] * ($x[$i + $li] * (1 - $fr) + $x[$i + $li + 1] * $fr);
            $cnt++;
        }
        return $cnt ? $sum / $cnt : 0.0;
    }

    /**
     * Beat tracking by dynamic programming (Ellis 2007): choose beats that fall on strong onsets and
     * are spaced close to the tempo.
     * @return float[] beat times in seconds
     */
    private static function trackBeats(array $on, float $fps, float $bpm, float $tight): array
    {
        $n = count($on);
        if ($bpm <= 0 || $n < $fps * 6) return [];
        $sd = 0.0; $mean = array_sum($on) / $n;
        foreach ($on as $v) $sd += ($v - $mean) ** 2;
        $sd = sqrt($sd / $n);
        if ($sd <= 0) return [];
        foreach ($on as $i => $v) $on[$i] = $v / $sd;

        $period = 60.0 / $bpm * $fps;
        $lagLo = max(1, (int)round($period / 2)); $lagHi = (int)round($period * 2);
        $pen = [];
        for ($l = $lagLo; $l <= $lagHi; $l++) $pen[$l] = $tight * (log($l / $period) ** 2);
        $score = []; $back = [];
        for ($i = 0; $i < $n; $i++) {
            $best = 0.0; $arg = -1;     // starting fresh is allowed (score 0)
            for ($l = $lagLo; $l <= $lagHi && $l <= $i; $l++) {
                $v = $score[$i - $l] - $pen[$l];
                if ($v > $best) { $best = $v; $arg = $i - $l; }
            }
            $score[$i] = $on[$i] + $best; $back[$i] = $arg;
        }
        // end on the best-scoring point in the final stretch, then trace back
        $end = $n - 1; $bv = -INF;
        for ($i = max(0, $n - (int)round($period)); $i < $n; $i++) if ($score[$i] > $bv) { $bv = $score[$i]; $end = $i; }
        $beats = [];
        for ($i = $end; $i >= 0; $i = $back[$i]) { $beats[] = $i / $fps; if ($back[$i] < 0) break; }
        return array_reverse($beats);
    }

    /**
     * Make the beat list usable: fill gaps with the median spacing and extend to both ends of the song
     * (the tracker often starts late). With no usable beats, fall back to a steady grid.
     * @return float[]
     */
    private static function fitGrid(array $beats, float $duration, float $bpm): array
    {
        if (count($beats) < 8) {
            $step = $bpm > 0 ? 60.0 / $bpm : 0.5;
            $out = []; for ($t = 0.0; $t < $duration; $t += $step) $out[] = $t;
            return $out;
        }
        $iv = []; for ($i = 1; $i < count($beats); $i++) $iv[] = $beats[$i] - $beats[$i - 1];
        sort($iv); $med = $iv[intdiv(count($iv), 2)];
        $out = [$beats[0]];
        for ($i = 1; $i < count($beats); $i++) {
            $gap = $beats[$i] - $beats[$i - 1];
            $k = (int)round($gap / $med);
            for ($j = 1; $j < $k; $j++) $out[] = $beats[$i - 1] + $gap * $j / $k;
            $out[] = $beats[$i];
        }
        while ($out[0] - $med > 0.0) array_unshift($out, $out[0] - $med);
        if ($out[0] > 0.0) array_unshift($out, 0.0);
        while ($out[count($out) - 1] + $med < $duration) $out[] = $out[count($out) - 1] + $med;
        return $out;
    }

    /** @param float[] $beats @return float[] boundaries, each beat split into $k equal parts */
    private static function subdivide(array $beats, int $k): array
    {
        if ($k <= 1) return $beats;
        $out = [];
        for ($i = 0; $i + 1 < count($beats); $i++) {
            for ($j = 0; $j < $k; $j++) $out[] = $beats[$i] + ($beats[$i + 1] - $beats[$i]) * $j / $k;
        }
        $out[] = $beats[count($beats) - 1];
        return $out;
    }

    /**
     * Average the frames that fall inside each step (shifted by `off`, because each frame also hears the
     * previous half-window). Returns per-step chroma, bass chroma and loudness.
     */
    private static function syncToSteps(array $steps, array $frameT, array $chroma, array $bass, array $blockE, int $sr, float $duration): array
    {
        $off = (float)self::$tune['off'];
        $nS = count($steps); $nF = count($frameT);
        $outC = []; $outB = []; $rms = [];
        $f = 0;
        for ($i = 0; $i < $nS; $i++) {
            $t0 = $steps[$i]; $t1 = $i + 1 < $nS ? $steps[$i + 1] : $duration;
            if ($t1 <= $t0) { $t1 = $t0 + 0.05; }
            $shift = $off * ($t1 - $t0);
            $a = $t0 + $shift; $b = $t1 + $shift;
            while ($f > 0 && $frameT[$f - 1] >= $a) $f--;
            while ($f < $nF && $frameT[$f] < $a) $f++;
            $c = array_fill(0, 12, 0.0); $bs = array_fill(0, 12, 0.0); $cnt = 0;
            for ($g = $f; $g < $nF && $frameT[$g] < $b; $g++) {
                for ($p = 0; $p < 12; $p++) { $c[$p] += $chroma[$g][$p]; $bs[$p] += $bass[$g][$p]; }
                $cnt++;
            }
            if ($cnt === 0) {                       // very short step: borrow the nearest frame
                $g = min($nF - 1, max(0, $f)); $c = $chroma[$g]; $bs = $bass[$g]; $cnt = 1;
            }
            $outC[$i] = self::unit($c);
            $sb = array_sum($bs); $outB[$i] = $sb > 0 ? array_map(static fn($v) => $v / $sb, $bs) : $bs;
            // loudness of the step from the 16 ms energy blocks
            $b0 = (int)floor($t0 * $sr / self::BLOCK); $b1 = max($b0 + 1, (int)ceil($t1 * $sr / self::BLOCK));
            $e = 0.0; $m = 0;
            for ($k = $b0; $k < $b1 && $k < count($blockE); $k++) { $e += $blockE[$k]; $m++; }
            $rms[$i] = $m ? sqrt($e / $m) : 0.0;
        }
        return [$outC, $outB, $rms];
    }

    /**
     * Learn the bar structure: chords mostly change on certain beats (the downbeat, or every second beat).
     * Try bars of 2, 3 and 4 beats, keep the one where changes bunch up the most on one beat position,
     * and return, per beat, how likely the chord is to carry on: low where changes are common, high
     * elsewhere. With no clear pattern every beat gets the low value (each beat judged freely).
     * @return float[]
     */
    private static function stayProfile(array $chroma, array $bass, float $lo, float $hi): array
    {
        $n = count($chroma);
        $d = [0.0];
        for ($i = 1; $i < $n; $i++) {
            $dot = 0.0; $l1 = 0.0;
            for ($p = 0; $p < 12; $p++) { $dot += $chroma[$i][$p] * $chroma[$i - 1][$p]; $l1 += abs($bass[$i][$p] - $bass[$i - 1][$p]); }
            $d[$i] = (1 - $dot) + 0.25 * $l1;
        }
        $mean = array_sum($d) / max(1, $n);
        $out = array_fill(0, $n, $lo);
        if ($n < 16 || $mean <= 0) return $out;
        $best = null; $bestRatio = 0.0;
        foreach ([4, 2, 3] as $m) {                 // 4 first, so it wins ties
            $sum = array_fill(0, $m, 0.0); $cnt = array_fill(0, $m, 0);
            for ($i = 1; $i < $n; $i++) { $sum[$i % $m] += $d[$i]; $cnt[$i % $m]++; }
            $avg = [];
            foreach ($sum as $k => $v) $avg[$k] = $cnt[$k] ? $v / $cnt[$k] : 0.0;
            $ratio = max($avg) / $mean;
            if ($ratio > $bestRatio * 1.05) { $bestRatio = $ratio; $best = [$m, $avg]; }
        }
        if ($best === null || $bestRatio < 1.3) return $out;      // no clear bar structure
        [$m, $avg] = $best; $mx = max($avg);
        for ($i = 0; $i < $n; $i++) {
            $w = $avg[$i % $m] / $mx;                              // 1 = beats where changes pile up
            $out[$i] = $lo + ($hi - $lo) * max(0.0, min(1.0, (0.7 - $w) / 0.5));
        }
        return $out;
    }

    /**
     * A major key and its relative minor (G major / E minor) use the same notes, so the chroma alone cannot
     * tell them apart. The chords can: the tonic chord lasts longest, the dominant (a fifth above) shows up,
     * and songs tend to start and end on the tonic.
     */
    private static function chooseRelativeKey(array $key, array $chords, float $duration): array
    {
        if (!$chords || $duration <= 0) return $key;
        $pc = ['C' => 0, 'C#' => 1, 'Db' => 1, 'D' => 2, 'D#' => 3, 'Eb' => 3, 'E' => 4, 'F' => 5, 'F#' => 6, 'Gb' => 6,
               'G' => 7, 'G#' => 8, 'Ab' => 8, 'A' => 9, 'A#' => 10, 'Bb' => 10, 'B' => 11];
        $M = $key['mode'] === 'major' ? $key['tonic_index'] : ($key['tonic_index'] + 3) % 12;
        $m = ($M + 9) % 12;
        $parsed = [];
        foreach ($chords as $c) {
            if ($c['chord'] === 'N' || !preg_match('/^([A-G][#b]?)(.*)$/', $c['chord'], $x)) continue;
            $parsed[] = [$pc[$x[1]], $x[2], ($c['end'] - $c['start']) / $duration];
        }
        if (!$parsed) return $key;
        $isMinor = static fn(string $q): bool => $q === 'm' || $q === 'm7' || $q === 'dim';
        $sMaj = 0.0; $sMin = 0.0;
        foreach ($parsed as [$root, $q, $share]) {
            if ($root === $M && !$isMinor($q)) $sMaj += $share;
            if ($root === ($M + 7) % 12 && !$isMinor($q)) $sMaj += 0.5 * $share;      // dominant of the major key
            if ($root === $m && $isMinor($q)) $sMin += $share;
            if ($root === ($m + 7) % 12 && !$isMinor($q)) $sMin += 0.5 * $share;      // dominant (major or 7th) of the minor key
        }
        foreach ([$parsed[0], $parsed[count($parsed) - 1]] as [$root, $q, $share]) {
            if ($root === $M && !$isMinor($q)) $sMaj += 0.05;
            if ($root === $m && $isMinor($q)) $sMin += 0.05;
        }
        if ($key['mode'] === 'major') $sMaj += 0.03; else $sMin += 0.03;             // the chroma's own opinion breaks ties
        $mode = $sMin > $sMaj ? 'minor' : 'major';
        if ($mode === $key['mode']) return $key;
        $tonic = $mode === 'major' ? $M : $m;
        return ['tonic' => self::SHARP[$tonic], 'tonic_index' => $tonic, 'mode' => $mode,
                'name' => self::SHARP[$tonic] . ' ' . $mode, 'confidence' => $key['confidence']];
    }

    /** Is this chord one that belongs to the key? (minor keys use their relative major.) */
    private static function diatonic(int $root, string $suffix, array $key): bool
    {
        $tm = $key['mode'] === 'major' ? $key['tonic_index'] : ($key['tonic_index'] + 3) % 12;
        $d = (($root - $tm) % 12 + 12) % 12;
        $ok = [0 => ['', 'maj7', 'sus2', 'sus4'], 2 => ['m', 'm7', 'sus2', 'sus4'], 4 => ['m', 'm7', 'sus4'],
               5 => ['', 'maj7', 'sus2'], 7 => ['', '7', 'sus2', 'sus4'], 9 => ['m', 'm7', 'sus2', 'sus4'], 11 => ['dim']];
        return isset($ok[$d]) && in_array($suffix, $ok[$d], true);
    }

    /**
     * Viterbi over chord states plus a "no chord" state, one observation per beat.
     * @return array{states:int[],labels:array<int,array{0:int,1:string}>}
     */
    private static function decodeChords(array $chroma, array $bass, array $rms, array $key, array $stayAt): array
    {
        $t = self::$tune;
        $labels = []; $templates = []; $bonus = [];
        for ($root = 0; $root < 12; $root++) {
            foreach (self::TRIADS as $suffix => $intervals) {
                $suffix = (string)$suffix;
                $norm = sqrt(count($intervals)); $notes = [];
                foreach ($intervals as $iv) $notes[($root + $iv) % 12] = 1.0 / $norm;
                $labels[] = [$root, $suffix];
                $templates[] = $notes;
                $bonus[] = self::diatonic($root, $suffix, $key) ? (float)$t['dia'] : 0.0;
            }
        }
        $nChords = count($labels);
        $S = $nChords + 1;                       // last state = no chord
        $T = count($chroma);

        $sorted = $rms; sort($sorted);
        $median = $sorted[intdiv(count($sorted), 2)] ?? 0.0;
        $silentBelow = max(0.0003, 0.12 * $median);

        $gain = (float)$t['gain']; $bassw = (float)$t['bassw'];

        $delta = []; $bp = [];
        for ($i = 0; $i < $T; $i++) {
            $c = $chroma[$i]; $b = $bass[$i];
            $ev = [];
            $quiet = $rms[$i] < $silentBelow;
            for ($s = 0; $s < $nChords; $s++) {
                if ($quiet) { $ev[$s] = 0.0; continue; }
                $sim = 0.0;
                foreach ($templates[$s] as $pc => $w) $sim += $w * $c[$pc];
                $ev[$s] = $gain * ($sim + $bassw * $b[$labels[$s][0]] + $bonus[$s]);
            }
            $ev[$nChords] = $quiet ? $gain * 1.5 : 0.0;

            if ($i === 0) { $delta = $ev; $bp[0] = []; continue; }
            $m = 0; $mv = $delta[0];
            for ($s = 1; $s < $S; $s++) if ($delta[$s] > $mv) { $mv = $delta[$s]; $m = $s; }
            $stay = $stayAt[$i];
            $logStay = log($stay);
            $jump = $mv + log((1 - $stay) / ($S - 1));
            $new = []; $from = [];
            for ($s = 0; $s < $S; $s++) {
                $st = $delta[$s] + $logStay;
                if ($st >= $jump) { $new[$s] = $st + $ev[$s]; $from[$s] = $s; }
                else              { $new[$s] = $jump + $ev[$s]; $from[$s] = $m; }
            }
            $delta = $new;
            $bp[$i] = $from;
        }
        $best = 0; $bv = $delta[0];
        for ($s = 1; $s < $S; $s++) if ($delta[$s] > $bv) { $bv = $delta[$s]; $best = $s; }
        $states = array_fill(0, $T, 0);
        for ($i = $T - 1; $i >= 0; $i--) {
            $states[$i] = $best;
            if ($i > 0) $best = $bp[$i][$best];
        }
        return ['states' => $states, 'labels' => $labels];
    }

    /**
     * Stage 2. Each run of one chord is judged as a whole: averaged over the run, a 7th shows up as a
     * note almost as loud as the third and fifth. Likewise a sus chord is a missing third with a
     * fourth or second in its place.
     * @return string[] chord name per step
     */
    private static function refineQualities(array $states, array $labels, array $chroma, array $names, bool $extended): array
    {
        $t = self::$tune;
        $tau = (float)$t['tau']; $tauSus = (float)$t['tausus'];
        $nChords = count($labels);
        $out = [];
        $n = count($states);
        for ($i = 0; $i < $n; ) {
            $j = $i;
            while ($j + 1 < $n && $states[$j + 1] === $states[$i]) $j++;
            $s = $states[$i];
            if ($s >= $nChords) { $name = 'N'; }
            else {
                [$root, $suffix] = $labels[$s];
                $suffix = (string)$suffix;
                $name = $names[$root] . $suffix;
                if ($extended) {
                    $c = array_fill(0, 12, 0.0);
                    for ($k = $i; $k <= $j; $k++) for ($p = 0; $p < 12; $p++) $c[$p] += $chroma[$k][$p];
                    $v = static fn(int $semi) => $c[($root + $semi) % 12];
                    $third = $suffix === 'm' ? $v(3) : $v(4);
                    $fifth = $v(7);
                    $ref = max(1e-9, ($third + $fifth) / 2);          // how loud a chord tone is, here
                    $q = $suffix;
                    if ($suffix === '' && $third < $tauSus * max($v(5), $v(2)) && max($v(5), $v(2)) >= 0.5 * $fifth) {
                        $q = $v(5) >= $v(2) ? 'sus4' : 'sus2';          // no third, a 4th or 2nd instead
                    } elseif ($suffix === 'm' && $v(6) >= $tau * $ref && $fifth < 0.5 * $v(6)) {
                        $q = 'dim';                                      // flat fifth replaces the fifth
                    } elseif ($v(10) >= $tau * $ref && $v(10) >= $v(11)) {
                        $q = $suffix === '' ? '7' : 'm7';
                    } elseif ($suffix === '' && $v(11) >= $tau * $ref) {
                        $q = 'maj7';
                    }
                    $name = $names[$root] . $q;
                }
            }
            for ($k = $i; $k <= $j; $k++) $out[$k] = $name;
            $i = $j + 1;
        }
        return $out;
    }

    /** Per-step chord names -> timed chord segments (equal neighbours merged). */
    private static function segments(array $perStep, array $steps, float $duration): array
    {
        $segments = [];
        $n = count($perStep);
        foreach ($perStep as $i => $name) {
            $start = $i === 0 ? 0.0 : $steps[$i];
            $end = ($i + 1 < count($steps) && $i + 1 < $n) ? $steps[$i + 1] : $duration;
            $last = count($segments) - 1;
            if ($last >= 0 && $segments[$last]['chord'] === $name) {
                $segments[$last]['end'] = round($end, 3);
            } else {
                $segments[] = ['start' => round($start, 3), 'end' => round($end, 3), 'chord' => $name];
            }
        }
        return $segments;
    }

    /**
     * Chords + lyric words -> display lines. Each lyric line opens with the chord that is
     * sounding; later words get a chord only where it changes. Stretches with no singing
     * become "instrumental" lines.
     */
    public static function buildSheet(array $chords, array $lyrics): array
    {
        $sheet = [];
        $cursor = 0.0;
        $chordAt = static function (float $t) use ($chords): ?string {
            foreach ($chords as $c) if ($c['start'] <= $t && $t < $c['end']) return $c['chord'];
            return $chords ? $chords[count($chords) - 1]['chord'] : null;
        };
        // A stretch with no singing becomes rows of up to four chords. Short rows give the page
        // something to highlight as the song plays, so a song with no lyrics is still followable.
        $instrumental = static function (float $t0, float $t1) use ($chords, &$sheet): void {
            $items = [];
            foreach ($chords as $c) {
                if ($c['end'] > $t0 && $c['start'] < $t1 && $c['chord'] !== 'N') {
                    $items[] = ['chord' => $c['chord'], 'text' => '', 'start' => round(max($c['start'], $t0), 3),
                                'end' => round(min($c['end'], $t1), 3)];
                }
            }
            foreach (array_chunk($items, 4) as $i => $row) {
                $sheet[] = ['start' => $row[0]['start'], 'end' => $row[count($row) - 1]['end'],
                            'kind' => 'instrumental', 'first' => $i === 0, 'items' => $row];
            }
        };

        foreach ($lyrics as $line) {
            if ($line['start'] - $cursor > 2.0) $instrumental($cursor, $line['start']);
            $items = []; $last = null;
            foreach ($line['words'] as $w) {
                $chord = $chordAt((float)$w['start']);
                $show = ($chord !== null && $chord !== 'N' && $chord !== $last) ? $chord : null;
                if ($show !== null) $last = $show;
                $items[] = ['chord' => $show, 'text' => $w['w'], 'start' => $w['start']];
            }
            $sheet[] = ['start' => $line['start'], 'end' => $line['end'], 'kind' => 'lyric', 'items' => $items];
            $cursor = (float)$line['end'];
        }
        if ($chords && $chords[count($chords) - 1]['end'] - $cursor > 2.0) {
            $instrumental($cursor, $chords[count($chords) - 1]['end']);
        }
        return $sheet;
    }
}
