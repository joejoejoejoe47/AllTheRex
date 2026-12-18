<?php
declare(strict_types=1);

/**
 * Small radix-2 FFT. Two real frames are packed into one complex transform
 * (frame A in the real part, frame B in the imaginary part), which halves the work.
 */
final class ChordFft
{
    private int $n;
    /** @var float[] */ private array $cos = [];
    /** @var float[] */ private array $sin = [];
    /** @var int[] */   private array $rev = [];

    public function __construct(int $n)
    {
        if ($n < 2 || ($n & ($n - 1)) !== 0) {
            throw new InvalidArgumentException('FFT size must be a power of two');
        }
        $this->n = $n;
        for ($k = 0; $k < $n / 2; $k++) {
            $a = 2 * M_PI * $k / $n;
            $this->cos[$k] = cos($a);
            $this->sin[$k] = sin($a);
        }
        $bits = (int)log($n, 2);
        for ($i = 0; $i < $n; $i++) {
            $r = 0;
            for ($b = 0; $b < $bits; $b++) {
                if ($i & (1 << $b)) $r |= 1 << ($bits - 1 - $b);
            }
            $this->rev[$i] = $r;
        }
    }

    /** In-place forward FFT. */
    public function transform(array &$re, array &$im): void
    {
        $n = $this->n; $rev = $this->rev; $cos = $this->cos; $sin = $this->sin;
        for ($i = 0; $i < $n; $i++) {
            $j = $rev[$i];
            if ($j > $i) {
                $t = $re[$i]; $re[$i] = $re[$j]; $re[$j] = $t;
                $t = $im[$i]; $im[$i] = $im[$j]; $im[$j] = $t;
            }
        }
        for ($size = 2; $size <= $n; $size <<= 1) {
            $half = $size >> 1;
            $step = intdiv($n, $size);
            for ($start = 0; $start < $n; $start += $size) {
                $tw = 0;
                for ($k = 0; $k < $half; $k++, $tw += $step) {
                    $a = $start + $k; $b = $a + $half;
                    $wr = $cos[$tw]; $wi = -$sin[$tw];
                    $tr = $re[$b] * $wr - $im[$b] * $wi;
                    $ti = $re[$b] * $wi + $im[$b] * $wr;
                    $re[$b] = $re[$a] - $tr; $im[$b] = $im[$a] - $ti;
                    $re[$a] += $tr;          $im[$a] += $ti;
                }
            }
        }
    }

    /**
     * Magnitude spectra (bins 0..n/2) of two real frames at once.
     * @param float[] $a @param float[] $b
     * @return array{0: float[], 1: float[]}
     */
    public function magnitudePair(array $a, array $b): array
    {
        $n = $this->n; $mask = $n - 1;
        $re = $a; $im = $b;
        $this->transform($re, $im);
        $ma = []; $mb = [];
        for ($k = 0; $k <= $n >> 1; $k++) {
            $k2 = ($n - $k) & $mask;
            $ar = 0.5 * ($re[$k] + $re[$k2]); $ai = 0.5 * ($im[$k] - $im[$k2]);
            $br = 0.5 * ($im[$k] + $im[$k2]); $bi = 0.5 * ($re[$k2] - $re[$k]);
            $ma[$k] = sqrt($ar * $ar + $ai * $ai);
            $mb[$k] = sqrt($br * $br + $bi * $bi);
        }
        return [$ma, $mb];
    }
}
