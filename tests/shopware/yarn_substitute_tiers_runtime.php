<?php declare(strict_types=1);

/**
 * EU-UI-08 runtime proof: the guide's «Exact Matches» tier must mean an
 * identical fiber composition. The myboshi 50/50 guide listed Sandnes Garn Duo
 * (55% Merino / 45% Cotton) under «Exact Matches in Stock … identical fiber
 * composition» — the ±10 pp tolerance let a 5-point blend difference pass as
 * exact (live guide 07.10). Exact now requires identical shares; anything
 * else falls to the close tier, whose cards already print the difference.
 *
 * Drives the real YarnSubstituteMatcher::classifyCandidate (pure scoring path)
 * without its DAL dependencies. Prints JSON verdicts.
 *
 * Run: php yarn_substitute_tiers_runtime.php
 */

require __DIR__ . '/pdp_v2_render/autoload_twig.php';

require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnGuideSlug.php';
require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php';

use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;

function fields(string $composition, float $gaugeMin, float $gaugeMax, float $yardage, float $weight): array
{
    return [
        'hollywool_yarn_specs_composition' => $composition,
        'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => $gaugeMin,
        'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => $gaugeMax,
        'hollywool_yarn_specs_yardage_meters' => $yardage,
        'hollywool_yarn_specs_ball_weight_grams' => $weight,
    ];
}

$matcher = (new \ReflectionClass(YarnSubstituteMatcher::class))->newInstanceWithoutConstructor();

$source = fields('50% Merino, 50% Cotton', 20, 22, 125, 50);

$out = [
    // The live defect: Duo 55/45 next to the 50/50 source, same gauge/yardage.
    'duo_55_45_vs_50_50' => $matcher->classifyCandidate(
        $source,
        fields('55% Merino, 45% Cotton', 20, 22, 125, 50)
    ),
    // Truly identical blend (order and case of the fibres must not matter).
    'identical_blend_reordered' => $matcher->classifyCandidate(
        $source,
        fields('50% cotton, 50% merino', 20, 22, 125, 50)
    ),
    // One point off in each fibre: close, not exact.
    'one_point_off' => $matcher->classifyCandidate(
        $source,
        fields('51% Merino, 49% Cotton', 20, 22, 125, 50)
    ),
    // fixup #1610: the alias table folds the viscose family into one key —
    // shares become identical, but the labels differ, so this is a CLOSE
    // substitute with a shown composition difference, never an exact match.
    'viscose_vs_lyocell' => $matcher->classifyCandidate(
        fields('100% Viscose', 20, 22, 125, 50),
        fields('100% Lyocell', 20, 22, 125, 50)
    ),
    // fixup #1619 (бот): доли по каждому ярлыку входят в exact-идентичность —
    // «50/50» и «90/10» внутри одной семьи волокон не идентичны.
    'viscose_lyocell_share_swap' => $matcher->classifyCandidate(
        fields('50% Viscose, 50% Lyocell', 20, 22, 125, 50),
        fields('90% Viscose, 10% Lyocell', 20, 22, 125, 50)
    ),
];

$slim = [];
foreach ($out as $name => $verdict) {
    $slim[$name] = $verdict === null ? null : [
        'tier' => $verdict['tier'],
        'differsBy' => array_column($verdict['differsBy'] ?? [], 'code'),
    ];
}

echo json_encode($slim, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
