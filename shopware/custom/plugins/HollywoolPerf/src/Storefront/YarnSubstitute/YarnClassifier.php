<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\YarnSubstitute;

/** Offline diagnostic policy, not an assertion of interchangeability. */
final class YarnClassifier
{
    public const GAUGE_BANDS = ['le13' => 13, '14-17' => 17, '18-21' => 21,
        '22-25' => 25, '26-29' => 29, 'ge30' => PHP_FLOAT_MAX];
    // Broad draft diagnostic envelopes, not additional matcher gates.
    private const CYC_GAUGE = [[32.5, 100], [26.5, 32.5], [22.5, 26.5], [20.5, 24], [15.5, 20.5], [11.5, 15.5], [6.5, 11.5], [1, 6.5]];
    private const CYC_METERS = [[600, 10000], [350, 600], [250, 400], [180, 300], [120, 240], [70, 160], [30, 100], [1, 60]];
    private const GAUGE_NEEDLES = [[1, 3.5], [2, 3.5], [3, 4.5], [3.75, 5.5], [4.5, 6.5], [5.5, 8], [8, 12.75], [12.75, 50]];

    public function __construct(private readonly YarnSubstituteMatcher $matcher) {}

    public function classify(array $fields): array
    {
        $m = $this->matcher;
        $number = fn(string $key): ?float => $m->scalarFloat($fields, 'hollywool_yarn_specs_' . $key);
        $min = $number('gauge_stitches_min_per_10cm');
        $max = $number('gauge_stitches_max_per_10cm');
        $gauge = $min !== null && $max !== null && $min > 0 && $max >= $min ? [$min, $max] : null;
        $composition = $m->scalarString($fields, 'hollywool_yarn_specs_composition') ?? '';
        $shares = $m->compositionShares($composition);
        $words = $m->fiberWordShares($composition);
        $weight = $m->ballWeight($fields);
        $cyc = $m->cyc($fields);
        $meters = $m->computeYardage50g($fields) * 2;
        $needles = $m->needleRange($fields);
        $passport = [];
        foreach (['gauge' => $gauge, 'needles' => $needles, 'meters_per_100g' => $meters > 0 ? $meters : null,
            'composition' => $words !== [] ? $composition : null, 'cyc' => $cyc, 'ball_weight_grams' => $weight] as $key => $value) {
            $passport[$key] = ['value' => $value, 'status' => $value === null ? 'unknown' : 'known'];
        }
        $flags = [];
        $total = $m->compositionPercentageTotal($composition);
        if ($total !== null && (abs($total - 100) > 0.01 || abs(array_sum($words) - $total) > 0.01)) {
            $flags[] = 'composition-total';
            $passport['composition']['status'] = 'conflict';
        }
        if ($cyc !== null) {
            if ($gauge !== null && !$m->gaugeRangesOverlap(...array_merge($gauge, self::CYC_GAUGE[$cyc]))) {
                $flags[] = 'cyc-gauge';
                $passport['cyc']['status'] = 'conflict';
            }
            if ($meters > 0 && ($meters < self::CYC_METERS[$cyc][0] || $meters > self::CYC_METERS[$cyc][1])) {
                $flags[] = 'cyc-meterage';
                $passport['cyc']['status'] = 'conflict';
            }
        }
        if ($gauge !== null && $needles !== null) {
            $expected = [];
            foreach (self::CYC_GAUGE as $index => $range) {
                if ($m->gaugeRangesOverlap(...array_merge($gauge, $range))) {
                    $expected[] = self::GAUGE_NEEDLES[$index];
                }
            }
            if ($expected !== [] && !array_filter($expected, fn(array $range): bool => $m->gaugeRangesOverlap(...array_merge($needles, $range)))) {
                $flags[] = 'needle-gauge';
                $passport['needles']['status'] = 'conflict';
            }
        }
        $fiberClass = $shares === [] ? null : $m->dominantClass($shares);
        if ($fiberClass === null && $shares !== []) {
            $fiberClass = array_diff(array_keys(array_filter($shares)), ['acrylic', 'nylon', 'polyester', 'elastane']) === [] ? 'synthetic' : 'blend';
        }
        return ['passport' => $passport,
            'completeness' => count(array_filter($passport, static fn(array $fact): bool => $fact['status'] === 'known')),
            'group' => $gauge === null ? 'no-gauge' : $this->group(($gauge[0] + $gauge[1]) / 2),
            'subgroup' => $fiberClass === null ? null : $fiberClass . '-' . $m->yarnCharacter($fields, $shares),
            'flags' => $flags];
    }

    private function group(float $gauge): string
    {
        foreach (self::GAUGE_BANDS as $name => $upper) {
            if ($gauge <= $upper) {
                return $name;
            }
        }
        return 'no-gauge';
    }
}
