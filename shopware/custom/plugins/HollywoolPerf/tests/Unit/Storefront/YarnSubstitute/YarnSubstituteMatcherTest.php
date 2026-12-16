<?php declare(strict_types=1);

namespace Hollywool\Perf\Test\Unit\Storefront\YarnSubstitute;

use Doctrine\DBAL\Connection;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

/**
 * Unit tests for the matcher hard gates and pure scoring helpers.
 * The DAL-query path requires a live Shopware instance and is covered through
 * the public guide route.
 */
class YarnSubstituteMatcherTest extends TestCase
{
    private YarnSubstituteMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new YarnSubstituteMatcher(
            $this->createMock(EntityRepository::class),
            $this->createMock(Connection::class)
        );
    }

    public function test_extract_invariants_complete(): void
    {
        $result = $this->matcher->extractInvariants([
            'hollywool_yarn_specs_composition' => '100% Wool',
            'hollywool_yarn_specs_yardage_meters' => 100,
            'hollywool_yarn_specs_ball_weight_grams' => 50,
            'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 20,
            'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 22,
        ]);

        $this->assertNotNull($result);
        $this->assertSame('100% Wool', $result['composition']);
        $this->assertSame(20.0, $result['gauge_min']);
        $this->assertSame(22.0, $result['gauge_max']);
    }

    public function test_extract_invariants_string_numeric_gauge(): void
    {
        // Enrichment may store floats as strings; both forms must parse.
        $result = $this->matcher->extractInvariants([
            'hollywool_yarn_specs_composition' => '100% Merino',
            'hollywool_yarn_specs_yardage_meters' => 100,
            'hollywool_yarn_specs_ball_weight_grams' => 50,
            'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => '18',
            'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => '20',
        ]);

        $this->assertNotNull($result);
        $this->assertSame(18.0, $result['gauge_min']);
        $this->assertSame(20.0, $result['gauge_max']);
    }

    public function test_extract_invariants_missing_composition_returns_null(): void
    {
        $result = $this->matcher->extractInvariants([
            'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 20,
            'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 22,
        ]);

        $this->assertNull($result);
    }

    public function test_extract_invariants_missing_meterage_returns_null(): void
    {
        $result = $this->matcher->extractInvariants([
            'hollywool_yarn_specs_composition' => '100% Wool',
            'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 20,
        ]);

        $this->assertNull($result);
    }

    public function test_extract_invariants_partial_composition_returns_null(): void
    {
        // Empty composition cannot establish fiber compatibility.
        $result = $this->matcher->extractInvariants([
            'hollywool_yarn_specs_composition' => '',
            'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 20,
            'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 22,
        ]);

        $this->assertNull($result);
    }

    public function test_gauge_overlap_exact_match(): void
    {
        $this->assertTrue($this->matcher->gaugeRangesOverlap(20.0, 22.0, 20.0, 22.0));
    }

    public function test_gauge_overlap_partial_overlap(): void
    {
        // Source [20,22], candidate [21,24] -> overlap at [21,22]
        $this->assertTrue($this->matcher->gaugeRangesOverlap(20.0, 22.0, 21.0, 24.0));
    }

    public function test_gauge_overlap_contained(): void
    {
        // Source [20,24], candidate [21,23] -> fully contained, overlaps
        $this->assertTrue($this->matcher->gaugeRangesOverlap(20.0, 24.0, 21.0, 23.0));
    }

    public function test_gauge_no_overlap_below(): void
    {
        // Source [20,22], candidate [16,18] -> no overlap
        $this->assertFalse($this->matcher->gaugeRangesOverlap(20.0, 22.0, 16.0, 18.0));
    }

    public function test_gauge_no_overlap_above(): void
    {
        // Source [20,22], candidate [24,28] -> no overlap
        $this->assertFalse($this->matcher->gaugeRangesOverlap(20.0, 22.0, 24.0, 28.0));
    }

    public function test_gauge_touching_boundaries_overlap(): void
    {
        // Source [20,22], candidate [22,24] -> touching at 22 counts as overlap
        $this->assertTrue($this->matcher->gaugeRangesOverlap(20.0, 22.0, 22.0, 24.0));
    }


    private function fields(string $composition, float $gaugeMin, float $gaugeMax, float $yardage, float $weight, ?float $needleMin = null, ?float $needleMax = null): array
    {
        $fields = [
            'hollywool_yarn_specs_composition' => $composition,
            'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => $gaugeMin,
            'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => $gaugeMax,
            'hollywool_yarn_specs_yardage_meters' => $yardage,
            'hollywool_yarn_specs_ball_weight_grams' => $weight,
        ];
        if ($needleMin !== null) {
            $fields['hollywool_yarn_specs_needle_size_min'] = $needleMin;
        }
        if ($needleMax !== null) {
            $fields['hollywool_yarn_specs_needle_size_max'] = $needleMax;
        }

        return $fields;
    }

    public function test_composition_shares_reads_percentages(): void
    {
        $this->assertSame(['alpaca' => 60.0, 'wool' => 40.0], $this->matcher->compositionShares('60% Alpaca, 40% Wool'));
        $this->assertSame(['cotton' => 100.0], $this->matcher->compositionShares('100% Baumwolle'));
    }

    public function test_composition_shares_refuses_incomplete_strings(): void
    {
        // Nothing to add up: never let an unparsed blend be called exact.
        $this->assertSame([], $this->matcher->compositionShares('Wolle mit Seide'));
        $this->assertSame([], $this->matcher->compositionShares('40% Cotton'));
    }

    public function test_blend_is_never_exact_for_a_pure_fibre(): void
    {
        $source = $this->fields('100% Cotton', 22, 22, 120, 50);
        $candidate = $this->fields('25% Lyocell, 75% Cotton', 22, 22, 120, 50);

        $verdict = $this->matcher->classifyCandidate($source, $candidate);

        $this->assertNotNull($verdict, 'a related blend still belongs on the page');
        $this->assertSame('close', $verdict['tier'], 'but never as an exact substitute');
        $this->assertContains('composition', array_column($verdict['differsBy'], 'code'));
    }

    public function test_same_composition_and_yardage_is_exact(): void
    {
        $source = $this->fields('100% Merino', 22, 22, 120, 50, 3.5, 4.0);
        $candidate = $this->fields('100% Merino', 22, 22, 125, 50, 3.5, 4.5);

        $verdict = $this->matcher->classifyCandidate($source, $candidate);

        $this->assertNotNull($verdict);
        $this->assertSame('exact', $verdict['tier']);
        $this->assertSame([], $verdict['differsBy']);
    }

    public function test_yardage_beyond_a_tenth_is_rejected(): void
    {
        $source = $this->fields('100% Merino', 22, 22, 120, 50);
        $candidate = $this->fields('100% Merino', 22, 22, 135, 50);

        $verdict = $this->matcher->classifyCandidate($source, $candidate);

        $this->assertNull($verdict);
    }

    public function test_yardage_beyond_a_seventh_is_no_substitute_at_all(): void
    {
        $source = $this->fields('100% Merino', 22, 22, 120, 50);
        $candidate = $this->fields('100% Merino', 22, 22, 145, 50);

        $this->assertNull($this->matcher->classifyCandidate($source, $candidate));
    }

    public function test_gauge_two_stitches_apart_no_longer_passes(): void
    {
        // The old padding was two stitches per 10 cm — a whole weight class.
        $source = $this->fields('100% Merino', 22, 22, 120, 50);
        $candidate = $this->fields('100% Merino', 24, 24, 120, 50);

        $this->assertNull($this->matcher->classifyCandidate($source, $candidate));
    }

    public function test_nonoverlapping_needles_reject_candidate(): void
    {
        $source = $this->fields('100% Merino', 22, 22, 120, 50, 4.0, 4.0);
        $near = $this->matcher->classifyCandidate($source, $this->fields('100% Merino', 22, 22, 120, 50, 4.0, 4.0));
        $far = $this->matcher->classifyCandidate($source, $this->fields('100% Merino', 22, 22, 120, 50, 6.0, 6.0));

        $this->assertNotNull($near);
        $this->assertNull($far);
    }
}
