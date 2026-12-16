<?php declare(strict_types=1);

use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;

require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php';

$matcher = (new ReflectionClass(YarnSubstituteMatcher::class))->newInstanceWithoutConstructor();

$source = [
    'hollywool_yarn_specs_composition' => '55% Merino, 45% Cotton',
    'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 20,
    'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 22,
    'hollywool_yarn_specs_yardage_meters' => 115,
    'hollywool_yarn_specs_skein_weight_grams' => 50,
];

$compatibleBlend = [
    'hollywool_yarn_specs_composition' => '40% Baumwolle, 60% Merino',
    'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 20,
    'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 22,
    'hollywool_yarn_specs_yardage_meters' => 120,
    'hollywool_yarn_specs_skein_weight_grams' => 50,
];

$pureCottonSource = [
    'hollywool_yarn_specs_composition' => '100% Cotton',
    'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 26,
    'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 26,
    'hollywool_yarn_specs_yardage_meters' => 125,
    'hollywool_yarn_specs_skein_weight_grams' => 50,
];

$weakFiberOverlap = [
    'hollywool_yarn_specs_composition' => '31% Alpaca, 30% Wool, 22% Linen, 17% Cotton',
    'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 21,
    'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 30,
    'hollywool_yarn_specs_yardage_meters' => 140,
    'hollywool_yarn_specs_skein_weight_grams' => 50,
];

// Animal ↔ plant dominance is not a substitute: YARN SUBSTITUTE RULES.
$oppositeDominance = $compatibleBlend;
$oppositeDominance['hollywool_yarn_specs_composition'] = '60% Baumwolle, 40% Merino';

$meteragePlusNinePercent = $compatibleBlend;
$meteragePlusNinePercent['hollywool_yarn_specs_yardage_meters'] = 115 * 1.09;
$meteragePlusElevenPercent = $compatibleBlend;
$meteragePlusElevenPercent['hollywool_yarn_specs_yardage_meters'] = 115 * 1.11;

$wrongFiber = $compatibleBlend;
$wrongFiber['hollywool_yarn_specs_composition'] = '100% Polyester';

$wrongGauge = $compatibleBlend;
$wrongGauge['hollywool_yarn_specs_gauge_stitches_min_per_10cm'] = 28;
$wrongGauge['hollywool_yarn_specs_gauge_stitches_max_per_10cm'] = 30;

$wrongMeterage = $compatibleBlend;
$wrongMeterage['hollywool_yarn_specs_yardage_meters'] = 160;

$missingMeterage = $compatibleBlend;
unset($missingMeterage['hollywool_yarn_specs_yardage_meters']);

if ($matcher->scoreCandidateSpecs($source, $compatibleBlend) === null) {
    throw new RuntimeException('Compatible mixed-fiber substitute was rejected.');
}
if ($matcher->scoreCandidateSpecs($source, $oppositeDominance) !== null) {
    throw new RuntimeException('Opposite animal/plant dominance was accepted.');
}
if ($matcher->scoreCandidateSpecs($source, $meteragePlusNinePercent) === null) {
    throw new RuntimeException('Meterage +9% per 100 g was rejected.');
}
if ($matcher->scoreCandidateSpecs($source, $meteragePlusElevenPercent) !== null) {
    throw new RuntimeException('Meterage +11% per 100 g was accepted.');
}
if ($matcher->scoreCandidateSpecs($pureCottonSource, $weakFiberOverlap) !== null) {
    throw new RuntimeException('Weak fiber overlap was accepted as a substitute.');
}
if ($matcher->scoreCandidateSpecs($source, $wrongFiber) !== null) {
    throw new RuntimeException('Different fiber family was accepted.');
}
if ($matcher->scoreCandidateSpecs($source, $wrongGauge) !== null) {
    throw new RuntimeException('Incompatible gauge was accepted.');
}
if ($matcher->scoreCandidateSpecs($source, $wrongMeterage) !== null) {
    throw new RuntimeException('Meterage outside 10% per 100 g was accepted.');
}
if ($matcher->scoreCandidateSpecs($source, $missingMeterage) !== null) {
    throw new RuntimeException('Unverifiable meterage was accepted.');
}
$translatedFibers = $matcher->extractFiberList('50% Baumwolle, 50% Шерсть');
sort($translatedFibers);
if ($translatedFibers !== ['cotton', 'wool']) {
    throw new RuntimeException('Translated fiber aliases were not canonicalized.');
}

echo "yarn substitute matcher contract: ok\n";
