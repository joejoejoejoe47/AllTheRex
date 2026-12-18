<?php
declare(strict_types=1);

require_once __DIR__ . '/fft.php';

/**
 * Chord, key and tempo analysis in plain PHP (no extensions, no Composer).
 *
 * Input is raw mono 16-bit little-endian PCM at 8 kHz (ffmpeg produces it).
 *   1. Short-time FFT -> chromagram (12 pitch classes), corrected for tuning.
 *   2. Cosine similarity against chord templates for every frame.
 *   3. Viterbi smoothing so chords do not flicker from frame to frame.
 *   4. Key from the average chroma (Krumhansl-Kessler profiles); tempo from onset autocorrelation.
 */
final class ChordAnalyzer
{
    public const SR = 8000;
    public const N = 4096;      // FFT size  (0.51 s window)
    public const HOP = 2048;    // 0.26 s between frames
    public const BLOCK = 128;   // samples per energy block (tempo + silence)

    private const SHARP = ['C', 'C#', 'D', 'D#', 'E', 'F', 'F#', 'G', 'G#', 'A', 'A#', 'B'];
    private const FLAT  = ['C', 'Db', 'D', 'Eb', 'E', 'F', 'Gb', 'G', 'Ab', 'A', 'Bb', 'B'];

    /** suffix => [intervals, bias]. Bias nudges ties toward simpler chords. */
    private const Q_SIMPLE = [
        ''  => [[0, 4, 7], 1.00],
        'm' => [[0, 3, 7], 1.00],
    ];
    private const Q_EXTENDED = [
        ''     => [[0, 4, 7], 1.00],
        'm'    => [[0, 3, 7], 1.00],
        '7'    => [[0, 4, 7, 10], 0.93],
        'maj7' => [[0, 4, 7, 11], 0.92],
        'm7'   => [[0, 3, 7, 10], 0.93],
        'sus4' => [[0, 5, 7], 0.90],
        'sus2' => [[0, 2, 7], 0.88],
        'dim'  => [[0, 3, 6], 0.88],
    ];

    private const MAJOR_PROFILE = [6.35, 2.23, 3.48, 2.33, 4.38, 4.09, 2.52, 5.19, 2.39, 3.66, 2.29, 2.88];
    private const MINOR_PROFILE = [6.33, 2.68, 3.52, 5.38, 2.60, 3.53, 2.54, 4.75, 3.98, 2.69, 3.34, 3.17];

    private const EVIDENCE_GAIN = 14.0;   // how sharply similarity turns into evidence
    private const STAY = 0.95;            // chance a chord continues into the next frame

    /**
     * @param string $pcm raw s16le mono audio
     * @return array<string,mixed>
     */
    public static function analyzePcm(string $pcm, int $sr = self::SR, bool $extended = true, ?callable $progress = null): array
    {
        $progress = $progress ?? static function (string $stage, float $frac): void {};
        $nSamples = intdiv(strlen($pcm), 2);
        $duration = $nSamples / $sr;
        if ($duration < 5.0) {
            throw new RuntimeException('That clip is under 5 seconds. Upload a full song or a longer section.');
        }

        $progress('Measuring loudness and rhythm', 0.30);
        $blockE = self::blockEnergies($pcm, $nSamples);
        if (max($blockE) < 1e-9) {
            throw new RuntimeException('The file is silent. Check the recording and upload it again.');
        }

        $nFrames = intdiv($nSamples - self::N, self::HOP) + 1;
        $fft = new ChordFft(self::N);
        $window = [];
        for ($i = 0; $i < self::N; $i++) {
            $window[$i] = 0.5 - 0.5 * cos(2 * M_PI * $i / (self::N - 1));
        }

        $progress('Estimating tuning', 0.38);
        $tuning = self::estimateTuning($pcm, $nFrames, $fft, $window, $sr);

        $progress('Computing chromagram', 0.45);
        [$ks, $pcs, $ws] = self::binMap($sr, $tuning);
        $nb = count($ks);
        $chroma = [];
        $framesPerBlockHop = intdiv(self::HOP, self::BLOCK);
        $blocksPerFrame = intdiv(self::N, self::BLOCK);
        $frameRms = [];
        for ($t = 0; $t < $nFrames; $t += 2) {
            $a = self::windowed($pcm, $t * self::HOP, $window);
            $hasB = ($t + 1) < $nFrames;
            $b = $hasB ? self::windowed($pcm, ($t + 1) * self::HOP, $window) : array_fill(0, self::N, 0.0);
            [$ma, $mb] = $fft->magnitudePair($a, $b);
            foreach ([[$t, $ma], [$t + 1, $mb]] as [$ft, $mag]) {
                if ($ft >= $nFrames) break;
                $c = array_fill(0, 12, 0.0);
                for ($i = 0; $i < $nb; $i++) {
                    $c[$pcs[$i]] += $ws[$i] * sqrt($mag[$ks[$i]]);
                }
                $norm = sqrt(array_sum(array_map(static fn($v) => $v * $v, $c)));
                if ($norm > 0) {
                    foreach ($c as $i => $v) $c[$i] = $v / $norm;
                }
                $chroma[$ft] = $c;
                $e = 0.0;
                $b0 = $ft * $framesPerBlockHop;
                for ($k = 0; $k < $blocksPerFrame && ($b0 + $k) < count($blockE); $k++) $e += $blockE[$b0 + $k];
                $frameRms[$ft] = sqrt($e / self::N);
            }
        }

        $progress('Finding the key', 0.75);
        $key = self::detectKey($chroma);
        $flats = self::prefersFlats($key['tonic_index'], $key['mode']);
        $names = $flats ? self::FLAT : self::SHARP;

        $progress('Matching chords', 0.80);
        $path = self::decodeChords($chroma, $frameRms, $extended);
        $chords = self::segments($path['states'], $path['labels'], $names, $nFrames, $duration, $sr);

        $progress('Estimating tempo', 0.92);
        $tempo = self::estimateTempo($blockE, $sr / self::BLOCK);

        return [
            'tempo' => round($tempo, 1),
            'key' => $key,
            'tuning_cents' => round($tuning * 100, 1),
            'chords' => $chords,
            'flats' => $flats,
            'duration' => round($duration, 2),
        ];
    }

    /** @return float[] sum of squared samples (scaled to +-1) per BLOCK */
    private static function blockEnergies(string $pcm, int $nSamples): array
    {
        $out = [];
        $nBlocks = intdiv($nSamples, self::BLOCK);
        for ($b = 0; $b < $nBlocks; $b++) {
            $s = unpack('s*', substr($pcm, $b * self::BLOCK * 2, self::BLOCK * 2));
            $e = 0.0;
            foreach ($s as $v) $e += $v * $v;
            $out[] = $e / (32768.0 * 32768.0);
        }
        return $out;
    }

    /** @return float[] */
    private static function windowed(string $pcm, int $start, array $window): array
    {
        $n = self::N;
        $s = unpack('s*', substr($pcm, $start * 2, $n * 2));
        $out = [];
        $have = count($s);
        for ($i = 0; $i < $n; $i++) {
            $out[$i] = $i < $have ? $s[$i + 1] * $window[$i] / 32768.0 : 0.0;
        }
        return $out;
    }

    /** Offset (in semitones, -0.5..0.5) of the recording from A=440. */
    private static function estimateTuning(string $pcm, int $nFrames, ChordFft $fft, array $window, int $sr): float
    {
        $binHz = $sr / self::N;
        $kLo = (int)ceil(100 / $binHz);
        $kHi = (int)floor(1500 / $binHz);
        $picks = [];
        $want = min($nFrames, 80);
        for ($i = 0; $i < $want; $i++) $picks[] = (int)floor($i * $nFrames / $want);
        $s = 0.0; $c = 0.0;
        for ($p = 0; $p < count($picks); $p += 2) {
            $a = self::windowed($pcm, $picks[$p] * self::HOP, $window);
            $b = isset($picks[$p + 1]) ? self::windowed($pcm, $picks[$p + 1] * self::HOP, $window) : $a;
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
     * FFT bins (65 Hz - 2 kHz) -> pitch class, with a weight that fades out for bins
     * lying between two semitones.
     * @return array{0:int[],1:int[],2:float[]}
     */
    private static function binMap(int $sr, float $tuning): array
    {
        $binHz = $sr / self::N;
        $ks = []; $pcs = []; $ws = [];
        for ($k = (int)ceil(65 / $binHz); $k <= (int)floor(2000 / $binHz); $k++) {
            $midi = 69 + 12 * log(($k * $binHz) / 440.0, 2) - $tuning;
            $nearest = (int)round($midi);
            $dev = abs($midi - $nearest);
            if ($dev >= 0.4) continue;
            $ks[] = $k;
            $pcs[] = (($nearest % 12) + 12) % 12;
            $ws[] = 1.0 - $dev / 0.4;
        }
        return [$ks, $pcs, $ws];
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

    /**
     * Viterbi over chord states plus a "no chord" state.
     * @return array{states:int[],labels:array<int,array{0:int,1:string}>}
     */
    private static function decodeChords(array $chroma, array $frameRms, bool $extended): array
    {
        $qualities = $extended ? self::Q_EXTENDED : self::Q_SIMPLE;
        $labels = []; $templates = [];
        for ($root = 0; $root < 12; $root++) {
            foreach ($qualities as $suffix => [$intervals, $bias]) {
                $notes = []; $norm = 0.0;
                foreach ($intervals as $i => $iv) {
                    $w = $i !== 3 ? 1.0 : 0.7;     // 7ths count a little less
                    $notes[($root + $iv) % 12] = $w;
                    $norm += $w * $w;
                }
                $norm = sqrt($norm);
                foreach ($notes as $pc => $w) $notes[$pc] = $w / $norm * $bias;
                $labels[] = [$root, $suffix];
                $templates[] = $notes;
            }
        }
        $nChords = count($labels);
        $S = $nChords + 1;                       // last state = no chord
        $T = count($chroma);

        $sorted = $frameRms; sort($sorted);
        $median = $sorted[intdiv(count($sorted), 2)] ?? 0.0;
        $silentBelow = max(0.0003, 0.12 * $median);

        $logStay = log(self::STAY);
        $logOff = log((1 - self::STAY) / ($S - 1));
        $gain = self::EVIDENCE_GAIN;

        $delta = []; $bp = [];
        for ($t = 0; $t < $T; $t++) {
            $c = $chroma[$t];
            $ev = [];
            for ($s = 0; $s < $nChords; $s++) {
                $sim = 0.0;
                foreach ($templates[$s] as $pc => $w) $sim += $w * $c[$pc];
                $ev[$s] = $gain * $sim;
            }
            $ev[$nChords] = $frameRms[$t] < $silentBelow ? $gain * 1.5 : 0.0;
            if ($frameRms[$t] < $silentBelow) {
                for ($s = 0; $s < $nChords; $s++) $ev[$s] = 0.0;
            }

            if ($t === 0) {
                $delta = $ev;
                $bp[0] = [];
                continue;
            }
            $m = 0; $mv = $delta[0];
            for ($s = 1; $s < $S; $s++) if ($delta[$s] > $mv) { $mv = $delta[$s]; $m = $s; }
            $jump = $mv + $logOff;
            $new = []; $from = [];
            for ($s = 0; $s < $S; $s++) {
                $stay = $delta[$s] + $logStay;
                if ($stay >= $jump) { $new[$s] = $stay + $ev[$s]; $from[$s] = $s; }
                else                { $new[$s] = $jump + $ev[$s]; $from[$s] = $m; }
            }
            $delta = $new;
            $bp[$t] = $from;
        }

        $best = 0; $bv = $delta[0];
        for ($s = 1; $s < $S; $s++) if ($delta[$s] > $bv) { $bv = $delta[$s]; $best = $s; }
        $states = array_fill(0, $T, 0);
        for ($t = $T - 1; $t >= 0; $t--) {
            $states[$t] = $best;
            if ($t > 0) $best = $bp[$t][$best];
        }
        return ['states' => $states, 'labels' => $labels];
    }

    /** Turn per-frame states into timed chord segments. */
    private static function segments(array $states, array $labels, array $names, int $nFrames, float $duration, int $sr): array
    {
        $nChords = count($labels);
        $segments = [];
        for ($t = 0; $t < $nFrames; $t++) {
            $start = $t === 0 ? 0.0 : ($t * self::HOP + (self::N - self::HOP) / 2) / $sr;
            $end = $t === $nFrames - 1 ? $duration : (($t + 1) * self::HOP + (self::N - self::HOP) / 2) / $sr;
            $s = $states[$t];
            $name = $s >= $nChords ? 'N' : $names[$labels[$s][0]] . $labels[$s][1];
            $last = count($segments) - 1;
            if ($last >= 0 && $segments[$last]['chord'] === $name) {
                $segments[$last]['end'] = round($end, 3);
            } else {
                $segments[] = ['start' => round($start, 3), 'end' => round($end, 3), 'chord' => $name];
            }
        }
        // absorb blips shorter than 0.3 s into the previous chord
        $clean = [];
        foreach ($segments as $seg) {
            $n = count($clean);
            if ($n && ($seg['end'] - $seg['start']) < 0.3) {
                $clean[$n - 1]['end'] = $seg['end'];
            } elseif ($n && $clean[$n - 1]['chord'] === $seg['chord']) {
                $clean[$n - 1]['end'] = $seg['end'];
            } else {
                $clean[] = $seg;
            }
        }
        return $clean;
    }

    /** Tempo from the autocorrelation of the onset envelope. */
    private static function estimateTempo(array $blockE, float $fps): float
    {
        $env = [];
        $n = count($blockE) - 1;
        $limit = min($n, (int)($fps * 180));
        for ($i = 0; $i < $limit; $i++) $env[$i] = sqrt($blockE[$i] + $blockE[$i + 1]);
        $on = [0.0];
        for ($i = 1; $i < $limit; $i++) $on[$i] = max(0.0, $env[$i] - $env[$i - 1]);
        $len = count($on);
        if ($len < $fps * 6) return 0.0;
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
