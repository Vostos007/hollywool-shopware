<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Mean OKLab of the yarn in a studio photo: a PHP port of the Python reference
 * scripts/kit_tryon/shade_colour.py measure_shade (branch claude/kit-shade-measure,
 * commit 3c5f39472), which measured all live hollywool_shade_oklab values. Same
 * constants, same masks, same decisions, so a PHP-measured shade matches a
 * Python-measured one. Pure computation on raw RGB bytes: no GD, no Shopware.
 *
 * Two ways to find the yarn, chosen per photo: the chroma/dark mask (yarn is
 * chroma-distant from the background or much darker; exact for coloured and dark
 * yarn) and the texture mask (yarn is the textured part; used when the chroma mask
 * covers less than COVERAGE_MIN of the visible yarn). Either mask is eroded so edge
 * pixels mixed with the background do not count; the mean is robust (lightness
 * percentiles 3..97, chroma below its 98th percentile).
 *
 * Transparency: the loader composites alpha on white and passes the opacity mask
 * (the reference's alpha >= 128 rule); a pixel the mask marks invalid is never
 * yarn, in any mask, exactly like the reference's valid argument.
 *
 * Label gate (PHP-side extension on top of the unchanged reference outputs): for
 * the chroma path, `tint` measures chromaticity drift (a/L, b/L) between dark and
 * bright pixels (rejecting a coloured label inside the mask while tolerating pure
 * shading), and `dark_share` measures the fraction of mask pixels admitted solely
 * by darkness (rejecting a dark neutral label). `auto_ok` passes either when
 * `needs_review` is false or when chroma/high reaches AUTO_COVERAGE_MIN within both
 * label thresholds; `oklab`, `path`, `coverage`, `confidence` and `needs_review`
 * keep exact parity with the Python reference.
 */
final class ShadeColourMeter
{
    // Constants of the Python reference; do not tune them apart from it.
    private const CHROMA_MIN = 0.012;
    private const DARK_DROP = 0.3;
    private const TEXTURE_K = 3.0;
    private const TEXTURE_FLOOR = 0.002;
    private const TEXTURE_WINDOW = 3;
    private const COVERAGE_MIN = 0.5;
    private const STABLE_MAX = 0.01;
    private const MIN_PIXELS = 500;
    private const N_RADII = 3;
    private const REVIEW_COVERAGE = 0.8;
    private const SILHOUETTE_DARK = 0.05;

    // Label-gate constants: admit chroma/high shots with white paper labels (0.6..0.8
    // coverage) while still rejecting coloured or dark neutral labels inside the mask.
    /** Ignore near-black pixels when computing a/L, b/L so tiny L does not amplify noise. */
    private const TINT_L_MIN = 0.08;
    /** Minimum raw coverage on chroma/high when a white label masks part of the skein. */
    private const AUTO_COVERAGE_MIN = 0.6;
    /** Max chromaticity shift (x100) between L<=p30 and L>median; catches coloured labels in mask. */
    private const AUTO_TINT_MAX = 7.0;
    /** Max share of mask pixels admitted only by darkness (dc <= chromaGate); catches dark neutral labels. */
    private const AUTO_DARK_SHARE_MAX = 0.1;

    private int $w = 0;
    private int $h = 0;
    /** @var list<float> per-pixel OKLab channels, row-major */
    private array $L = [];
    private array $A = [];
    private array $B = [];
    /** @var list<float> chroma distance from the background */
    private array $dc = [];
    private float $bgL = 0.0;
    private float $bgA = 0.0;
    private float $bgB = 0.0;
    private int $border = 0;
    private float $chromaGate = 0.0;
    private string $chromaYarn = '';
    private bool $textureReady = false;
    /** @var list<float> */
    private array $sd = [];
    private float $textureGate = 0.0;
    private string $textureRaw = '';
    /** @var array<string, string> "path:r" => eroded mask */
    private array $maskCache = [];

    /**
     * Measure one photo.
     *
     * @param string $rgb raw RGB bytes, 3 per pixel, row-major
     * @param string|null $valid '1'/'0' opacity mask, one byte per pixel, row-major;
     *                            a '0' pixel is never yarn (reference: alpha < 128)
     *
     * @return array{oklab: ?list<float>, pixels: int, path: string, coverage: float, stability: ?float, confidence: string, reason: string, needs_review: bool, tint: ?float, dark_share: ?float, auto_ok: bool}
     */
    public function measure(int $width, int $height, string $rgb, ?string $valid = null): array
    {
        if ($width < 1 || $height < 1 || \strlen($rgb) !== 3 * $width * $height) {
            throw new \InvalidArgumentException('rgb must hold width*height*3 bytes');
        }
        if ($valid !== null && \strlen($valid) !== $width * $height) {
            throw new \InvalidArgumentException('valid must hold width*height bytes');
        }
        $this->init($width, $height, $rgb);

        $r0 = max(2, intdiv(min($width, $height), 80));
        $sil = $this->erodeMask($this->applyValid($this->visibleYarn(), $valid), $r0);
        $chromaR0 = $this->applyValid($this->pathMask('chroma', $r0), $valid);
        $chosen = $this->coverageOf($chromaR0, $sil) >= self::COVERAGE_MIN ? 'chroma' : 'texture';

        $radii = [max(1, intdiv($r0, 2)), $r0, 2 * $r0];
        $radii = array_values(array_unique($radii));
        sort($radii);
        /** @var array<int, list<float>> $means radius => mean OKLab */
        $means = [];
        foreach ($radii as $r) {
            $mean = $this->meanOfMask($this->applyValid($this->pathMask($chosen, $r), $valid));
            if ($mean !== null) {
                $means[$r] = $mean;
            }
        }

        $mask = $chosen === 'chroma' ? $chromaR0 : $this->applyValid($this->pathMask('texture', $r0), $valid);
        $pixels = substr_count($mask, '1');
        $coverage = $this->coverageOf($mask, $sil);

        $reason = '';
        if ($pixels < self::MIN_PIXELS || !isset($means[$r0])) {
            $reason = 'too_few_pixels';
        } elseif ($coverage < self::COVERAGE_MIN) {
            $reason = 'low_coverage';
        }

        $row = [
            'oklab' => null,
            'pixels' => $pixels,
            'path' => $chosen,
            'coverage' => self::pyRound($coverage, 3),
            'stability' => null,
            'confidence' => 'refused',
            'reason' => $reason,
            'needs_review' => true,
            'tint' => null,
            'dark_share' => null,
            'auto_ok' => false,
        ];
        if ($reason !== '') {
            return $row;
        }

        $stability = null;
        if (\count($means) > 1) {
            $stability = 0.0;
            foreach ($means as $a) {
                foreach ($means as $b) {
                    $d = sqrt((($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2) + ($a[2] - $b[2]) ** 2);
                    if ($d > $stability) {
                        $stability = $d;
                    }
                }
            }
        }
        $allThree = \count($radii) === self::N_RADII && \count($means) === self::N_RADII;
        $confidence = $allThree && $stability !== null && $stability <= self::STABLE_MAX ? 'high' : 'medium';

        $row['oklab'] = $means[$r0];
        $row['stability'] = $stability === null ? null : self::pyRound($stability, 4);
        $row['confidence'] = $confidence;
        $row['reason'] = '';
        // Same gate as the reference: needs a human look unless it is the chroma path,
        // covers >= 0.8 of the yarn and is high confidence.
        $needsReview = !($chosen === 'chroma' && $row['coverage'] >= self::REVIEW_COVERAGE && $confidence === 'high');
        $row['needs_review'] = $needsReview;

        $tint = null;
        $darkShare = null;
        if ($chosen === 'chroma') {
            [$tint, $darkShare] = $this->labelGateMetrics($mask);
        }
        $row['tint'] = $tint;
        $row['dark_share'] = $darkShare;
        // Compare raw coverage, tint and dark_share against the label-gate thresholds.
        $row['auto_ok'] = !$needsReview || (
            $chosen === 'chroma'
            && $confidence === 'high'
            && self::passesLabelGate($coverage, $tint, $darkShare)
        );

        return $row;
    }

    /** Label-gate decision on raw metrics for chroma/high photos in the 0.6..0.8 zone. */
    public static function passesLabelGate(float $coverage, ?float $tint, ?float $darkShare): bool
    {
        return $coverage >= self::AUTO_COVERAGE_MIN
            && $tint !== null
            && $tint <= self::AUTO_TINT_MAX
            && $darkShare !== null
            && $darkShare <= self::AUTO_DARK_SHARE_MAX;
    }

    /**
     * Label-gate metrics on the eroded chroma r0 mask:
     *  - tint: 100 * Euclidean distance between componentwise medians of (a/L, b/L)
     *    in L <= 30th percentile and L > median(L) over pixels with L > TINT_L_MIN;
     *  - dark_share: share of mask pixels admitted solely by darkness (dc <= chromaGate).
     *
     * @return array{0: ?float, 1: float}
     */
    private function labelGateMetrics(string $mask): array
    {
        $n = $this->w * $this->h;
        $total = 0;
        $darkOnly = 0;
        $ls = [];
        $tas = [];
        $tbs = [];
        for ($i = 0; $i < $n; ++$i) {
            if ($mask[$i] !== '1') {
                continue;
            }
            ++$total;
            if ($this->dc[$i] <= $this->chromaGate) {
                ++$darkOnly;
            }
            $l = $this->L[$i];
            if ($l > self::TINT_L_MIN) {
                $ls[] = $l;
                $tas[] = $this->A[$i] / $l;
                $tbs[] = $this->B[$i] / $l;
            }
        }
        $darkShare = $total > 0 ? $darkOnly / (float) $total : 0.0;

        return [self::tintFromSamples($ls, $tas, $tbs), $darkShare];
    }

    /**
     * Chromaticity drift (x100) between L <= p30 and L > median(L).
     *
     * @param list<float> $ls
     * @param list<float> $tas
     * @param list<float> $tbs
     */
    public static function tintFromSamples(array $ls, array $tas, array $tbs): ?float
    {
        if ($ls === []) {
            return null;
        }
        $sortedL = $ls;
        sort($sortedL, \SORT_NUMERIC);
        $p30 = self::percentile($sortedL, 30.0);
        $medL = self::medianSorted($sortedL);
        $loA = [];
        $loB = [];
        $hiA = [];
        $hiB = [];
        foreach ($ls as $k => $l) {
            if ($l <= $p30) {
                $loA[] = $tas[$k];
                $loB[] = $tbs[$k];
            }
            if ($l > $medL) {
                $hiA[] = $tas[$k];
                $hiB[] = $tbs[$k];
            }
        }
        if ($loA === [] || $hiA === []) {
            return null;
        }

        return 100.0 * hypot(
            self::median($loA) - self::median($hiA),
            self::median($loB) - self::median($hiB),
        );
    }

    private function init(int $w, int $h, string $rgb): void
    {
        $this->w = $w;
        $this->h = $h;
        $n = $w * $h;
        $this->border = max(4, intdiv(min($w, $h), 40));
        $this->maskCache = [];
        $this->textureReady = false;

        $L = [];
        $A = [];
        $B = [];
        for ($off = 0, $i = 0; $i < $n; ++$i, $off += 3) {
            $r = \ord($rgb[$off]) / 255.0;
            $g = \ord($rgb[$off + 1]) / 255.0;
            $b = \ord($rgb[$off + 2]) / 255.0;
            $rl = $r <= 0.04045 ? $r / 12.92 : (($r + 0.055) / 1.055) ** 2.4;
            $gl = $g <= 0.04045 ? $g / 12.92 : (($g + 0.055) / 1.055) ** 2.4;
            $bl = $b <= 0.04045 ? $b / 12.92 : (($b + 0.055) / 1.055) ** 2.4;
            $l = (0.4122214708 * $rl + 0.5363325363 * $gl + 0.0514459929 * $bl) ** (1.0 / 3.0);
            $m = (0.2119034982 * $rl + 0.6806995451 * $gl + 0.1073969566 * $bl) ** (1.0 / 3.0);
            $s = (0.0883024619 * $rl + 0.2817188376 * $gl + 0.6299787005 * $bl) ** (1.0 / 3.0);
            $L[$i] = 0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s;
            $A[$i] = 1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s;
            $B[$i] = 0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s;
        }
        $this->L = $L;
        $this->A = $A;
        $this->B = $B;

        // Background: median of the border strips (top, bottom, left, right; corners twice).
        $borderL = [];
        $borderA = [];
        $borderB = [];
        foreach ($this->borderIndices() as $i) {
            $borderL[] = $L[$i];
            $borderA[] = $A[$i];
            $borderB[] = $B[$i];
        }
        $this->bgL = self::median($borderL);
        $this->bgA = self::median($borderA);
        $this->bgB = self::median($borderB);

        $spreadA = [];
        $spreadB = [];
        foreach ($this->borderIndices() as $i) {
            $spreadA[] = abs($A[$i] - $this->bgA);
            $spreadB[] = abs($B[$i] - $this->bgB);
        }
        $this->chromaGate = max(self::CHROMA_MIN, 6.0 * hypot(self::median($spreadA), self::median($spreadB)));

        $dc = [];
        for ($i = 0; $i < $n; ++$i) {
            $dc[$i] = hypot($A[$i] - $this->bgA, $B[$i] - $this->bgB);
        }
        $this->dc = $dc;

        // Un-eroded chroma/dark mask: chroma away from the background's, or much darker.
        $darkGate = $this->bgL - self::DARK_DROP;
        $yarn = str_repeat('0', $n);
        for ($i = 0; $i < $n; ++$i) {
            if ($dc[$i] > $this->chromaGate || $L[$i] < $darkGate) {
                $yarn[$i] = '1';
            }
        }
        $this->chromaYarn = $yarn;
    }

    /** @return \Generator<int> border strip pixel indices, corners twice, reference order */
    private function borderIndices(): \Generator
    {
        $w = $this->w;
        $h = $this->h;
        $b = $this->border;
        for ($y = 0; $y < min($b, $h); ++$y) {
            for ($x = 0; $x < $w; ++$x) {
                yield $y * $w + $x;
            }
        }
        for ($y = max(0, $h - $b); $y < $h; ++$y) {
            for ($x = 0; $x < $w; ++$x) {
                yield $y * $w + $x;
            }
        }
        for ($y = 0; $y < $h; ++$y) {
            for ($x = 0; $x < min($b, $w); ++$x) {
                yield $y * $w + $x;
            }
        }
        for ($y = 0; $y < $h; ++$y) {
            for ($x = max(0, $w - $b); $x < $w; ++$x) {
                yield $y * $w + $x;
            }
        }
    }

    /** @param list<float> $values */
    private static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values, \SORT_NUMERIC);

        return self::medianSorted($values);
    }

    /** @param list<float> $sorted */
    private static function medianSorted(array $sorted): float
    {
        $n = \count($sorted);
        if ($n === 0) {
            return 0.0;
        }
        $mid = ($n - 1) / 2.0;
        $lo = (int) floor($mid);
        $hi = (int) ceil($mid);
        if ($lo === $hi) {
            return $sorted[$lo];
        }

        return ($sorted[$lo] + $sorted[$hi]) / 2.0;
    }

    /**
     * np.percentile with method "linear": idx = (n-1)*p/100 between sorted neighbours.
     *
     * @param list<float> $sorted
     */
    public static function percentile(array $sorted, float $p): float
    {
        $n = \count($sorted);
        if ($n === 0) {
            return 0.0;
        }
        $idx = ($n - 1) * $p / 100.0;
        $lo = (int) floor($idx);
        $hi = min($lo + 1, $n - 1);
        if ($hi <= $lo) {
            return $sorted[$lo];
        }
        $t = $idx - $lo;
        $a = $sorted[$lo];
        $b = $sorted[$hi];
        $diff = $b - $a;

        return $t >= 0.5 ? $b - $diff * (1.0 - $t) : $a + $diff * $t;
    }

    /**
     * Mean over a (2r+1) square window with edge normalisation: an integral image,
     * cumsum axis 0 then axis 1, exactly like the reference masks.box.
     *
     * @param list<float> $img
     *
     * @return list<float>
     */
    private function boxMean(array $img, int $r): array
    {
        $w = $this->w;
        $h = $this->h;
        $stride = $w + 1;
        $ii = array_fill(0, ($h + 1) * $stride, 0.0);
        for ($x = 0; $x < $w; ++$x) {
            $acc = 0.0;
            for ($y = 1; $y <= $h; ++$y) {
                $acc += $img[($y - 1) * $w + $x];
                $ii[$y * $stride + $x + 1] = $acc;
            }
        }
        for ($y = 0; $y <= $h; ++$y) {
            $base = $y * $stride;
            for ($x = 1; $x <= $w; ++$x) {
                $ii[$base + $x] += $ii[$base + $x - 1];
            }
        }
        $out = [];
        for ($y = 0; $y < $h; ++$y) {
            $y0 = max($y - $r, 0);
            $y1 = min($y + $r + 1, $h);
            for ($x = 0; $x < $w; ++$x) {
                $x0 = max($x - $r, 0);
                $x1 = min($x + $r + 1, $w);
                $s = (($ii[$y1 * $stride + $x1] - $ii[$y0 * $stride + $x1]) - $ii[$y1 * $stride + $x0]) + $ii[$y0 * $stride + $x0];
                $out[$y * $w + $x] = $s / (($y1 - $y0) * ($x1 - $x0));
            }
        }

        return $out;
    }

    /**
     * Binary erosion with a (2r+1) square, padding False: the row-wise minimum,
     * then the column-wise minimum of that; for a square window this is the
     * window minimum, as the reference's shifted-AND erosion.
     */
    private function erodeMask(string $mask, int $r): string
    {
        $w = $this->w;
        $h = $this->h;
        $n = $w * $h;
        if ($r <= 0) {
            return $mask;
        }
        $span = 2 * $r + 1;

        $row = str_repeat('0', $n);
        for ($y = 0; $y < $h; ++$y) {
            $base = $y * $w;
            $cnt = array_fill(0, $w + 1, 0);
            $c = 0;
            for ($x = 0; $x < $w; ++$x) {
                if ($mask[$base + $x] === '1') {
                    ++$c;
                }
                $cnt[$x + 1] = $c;
            }
            for ($x = $r; $x + $r < $w; ++$x) {
                if ($cnt[$x + $r + 1] - $cnt[$x - $r] === $span) {
                    $row[$base + $x] = '1';
                }
            }
        }

        $out = str_repeat('0', $n);
        for ($x = 0; $x < $w; ++$x) {
            $sum = 0;
            for ($k = 0; $k <= min($r, $h - 1); ++$k) {
                if ($row[$k * $w + $x] === '1') {
                    ++$sum;
                }
            }
            for ($y = 0; $y < $h; ++$y) {
                if ($y >= $r && $y + $r < $h && $sum === $span) {
                    $out[$y * $w + $x] = '1';
                }
                $add = $y + 1 + $r;
                if ($add < $h && $row[$add * $w + $x] === '1') {
                    ++$sum;
                }
                $rem = $y - $r;
                if ($rem >= 0 && $row[$rem * $w + $x] === '1') {
                    --$sum;
                }
            }
        }

        return $out;
    }

    /** sd and the texture gate, computed once per photo. */
    private function textureData(): void
    {
        if ($this->textureReady) {
            return;
        }
        $n = $this->w * $this->h;
        $Lsq = [];
        for ($i = 0; $i < $n; ++$i) {
            $Lsq[$i] = $this->L[$i] * $this->L[$i];
        }
        $m = $this->boxMean($this->L, self::TEXTURE_WINDOW);
        $m2 = $this->boxMean($Lsq, self::TEXTURE_WINDOW);
        $sd = [];
        for ($i = 0; $i < $n; ++$i) {
            $d = $m2[$i] - $m[$i] * $m[$i];
            $sd[$i] = $d > 0.0 ? sqrt($d) : 0.0;
        }
        $this->sd = $sd;

        $borderSd = [];
        foreach ($this->borderIndices() as $i) {
            $borderSd[] = $sd[$i];
        }
        $floor = self::median($borderSd);
        $this->textureGate = max(self::TEXTURE_K * $floor, self::TEXTURE_FLOOR);

        $b = $this->border;
        $tex = str_repeat('0', $n);
        for ($i = 0; $i < $n; ++$i) {
            if ($sd[$i] > $this->textureGate) {
                $tex[$i] = '1';
            }
        }
        $this->textureRaw = $this->stripBorder($tex, $b);
        $this->textureReady = true;
    }

    /** False in the b-wide border, like the reference _strip_border. */
    private function stripBorder(string $mask, int $b): string
    {
        $w = $this->w;
        $h = $this->h;
        $out = $mask;
        for ($y = 0; $y < $h; ++$y) {
            for ($x = 0; $x < $w; ++$x) {
                if ($x < $b || $x >= $w - $b || $y < $b || $y >= $h - $b) {
                    $out[$y * $w + $x] = '0';
                }
            }
        }

        return $out;
    }

    /** Pixels that are visibly not background: the denominator of coverage. */
    private function visibleYarn(): string
    {
        $n = $this->w * $this->h;
        $this->textureData();
        $silhouetteGate = $this->bgL - self::SILHOUETTE_DARK;
        $sil = str_repeat('0', $n);
        for ($i = 0; $i < $n; ++$i) {
            if ($this->dc[$i] > self::CHROMA_MIN || $silhouetteGate > $this->L[$i] || $this->textureRaw[$i] === '1') {
                $sil[$i] = '1';
            }
        }

        return $this->stripBorder($sil, $this->border);
    }

    /** The eroded mask a measurement uses on the given path. */
    private function pathMask(string $path, int $r): string
    {
        $key = $path . ':' . $r;
        if (isset($this->maskCache[$key])) {
            return $this->maskCache[$key];
        }
        if ($path === 'chroma') {
            $mask = $this->erodeMask($this->chromaYarn, $r);
        } else {
            $this->textureData();
            $mask = $this->erodeMask($this->textureRaw, $r);
        }
        $this->maskCache[$key] = $mask;

        return $mask;
    }

    /**
     * Python's round(x, digits): the exact binary value, half to even. PHP's round()
     * pre-rounds to 15 significant digits and rounds half away from zero, so
     * round(1599/2000, 3) gives 0.800 where Python (and the reference) give 0.799 -
     * a difference that flips needs_review at the 0.8 gate. sprintf formats the
     * exact binary value with the same half-even rule.
     */
    private static function pyRound(float $x, int $digits): float
    {
        return (float) sprintf('%.' . $digits . 'F', $x);
    }

    /**
     * The reference's mask & valid: a pixel valid '0' marks is never yarn. Applied
     * after erosion, like the reference's _mask(..., valid).
     */
    private function applyValid(string $mask, ?string $valid): string
    {
        if ($valid === null) {
            return $mask;
        }
        $out = $mask;
        $len = \strlen($mask);
        for ($i = 0; $i < $len; ++$i) {
            if ($valid[$i] === '0') {
                $out[$i] = '0';
            }
        }

        return $out;
    }

    private function coverageOf(string $mask, string $sil): float
    {
        $n = 0;
        $both = 0;
        $len = \strlen($sil);
        for ($i = 0; $i < $len; ++$i) {
            if ($sil[$i] === '1') {
                ++$n;
                if ($mask[$i] === '1') {
                    ++$both;
                }
            }
        }

        return $n > 0 ? $both / $n : 0.0;
    }

    /**
     * robust_mean over the masked pixels (lightness percentiles 3..97, chroma below
     * its 98th), or null with too few pixels for a population.
     *
     * @return ?list<float>
     */
    private function meanOfMask(string $mask): ?array
    {
        if (substr_count($mask, '1') < self::MIN_PIXELS) {
            return null;
        }
        $Lsel = [];
        $Csel = [];
        $n = $this->w * $this->h;
        for ($i = 0; $i < $n; ++$i) {
            if ($mask[$i] === '1') {
                $Lsel[] = $this->L[$i];
                $Csel[] = hypot($this->A[$i], $this->B[$i]);
            }
        }
        $sortedL = $Lsel;
        sort($sortedL, \SORT_NUMERIC);
        $sortedC = $Csel;
        sort($sortedC, \SORT_NUMERIC);
        $lLo = self::percentile($sortedL, 3.0);
        $lHi = self::percentile($sortedL, 97.0);
        $cHi = self::percentile($sortedC, 98.0);

        $sumL = 0.0;
        $sumA = 0.0;
        $sumB = 0.0;
        $count = 0;
        for ($i = 0; $i < $n; ++$i) {
            if ($mask[$i] !== '1') {
                continue;
            }
            if ($this->L[$i] < $lLo || $this->L[$i] > $lHi || hypot($this->A[$i], $this->B[$i]) > $cHi) {
                continue;
            }
            $sumL += $this->L[$i];
            $sumA += $this->A[$i];
            $sumB += $this->B[$i];
            ++$count;
        }
        if ($count === 0) {
            return null; // nan in the reference, refused as too_few_pixels
        }

        return [$sumL / $count, $sumA / $count, $sumB / $count];
    }
}
