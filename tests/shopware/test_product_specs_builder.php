<?php declare(strict_types=1);

require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Specs/ProductSpecsBuilder.php';

use Hollywool\Perf\Storefront\Specs\ProductSpecsBuilder;

function assertSameValue(mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        fwrite(STDERR, $message . "\nExpected:\n" . var_export($expected, true) . "\nActual:\n" . var_export($actual, true) . "\n");
        exit(1);
    }
}

$builder = new ProductSpecsBuilder();

$specs = $builder->buildFromRows([
    ['group' => 'Fiber', 'value' => '57% Mohair / 28% Silk / 15% wool'],
    ['group' => 'Material', 'value' => '57% Mohair / 28% Silk / 15% wool'],
    ['group' => 'Yarn weight (CYC)', 'value' => 'Lace'],
    ['group' => 'Length', 'value' => '212 m / 232 yd'],
    ['group' => 'Yarn ball weight', 'value' => '25 g'],
    ['group' => 'Needle size', 'value' => '3-4 mm'],
    ['group' => 'Needle size', 'value' => '4-5 mm'],
    ['group' => 'Gauge', 'value' => '18-24 sts / 10 cm'],
    ['group' => 'Care', 'value' => 'Hand wash'],
    ['group' => 'Care', 'value' => 'Lay flat'],
    ['group' => 'Certification', 'value' => 'OEKO-TEX 100'],
    ['group' => 'Country of origin', 'value' => 'Norway'],
    ['group' => 'Color', 'value' => '1022 gramelert'],
    ['group' => 'test', 'value' => 'raw'],
]);

assertSameValue(
    ['yarnWeight', 'composition', 'yardage', 'salesUnit', 'needleSize', 'gauge', 'care', 'certification', 'origin'],
    array_column($specs, 'slot'),
    'yarn specs keep only display slots in registry order'
);
assertSameValue('Composition', $specs[1]['label'], 'Fiber/Material collapse to Composition');
assertSameValue('Ball weight', $specs[3]['label'], 'Yarn ball weight renders as buyer-facing ball weight');
assertSameValue(['25 g'], $specs[3]['values'], 'Yarn ball weight source value is preserved');
assertSameValue(['57% Mohair / 28% Silk / 15% wool'], $specs[1]['values'], 'duplicate composition value is rendered once');
assertSameValue(['3-5 mm'], $specs[4]['values'], 'adjacent needle ranges render as one readable interval');
assertSameValue(['Hand wash', 'Lay flat'], $specs[6]['values'], 'multi-value care is preserved');

// BL 29.09 Peer Gynt 191-0001100-005223: the supplier synced the same
// composition twice — Material «100% Wolle» (German, untranslated) and
// Composition «100% wool». The key-facts line must keep ONE entry.
$peerGynt = $builder->buildFromRows([
    ['groupId' => 'b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5', 'group' => 'Composition', 'value' => '100% wool'],
    ['groupId' => 'd51c4e23e205586d91eb205a24a1507d', 'group' => 'Material', 'value' => '100% Wolle'],
]);
assertSameValue(['100% wool'], $peerGynt[0]['values'], 'Material language-duplicate of Composition is dropped (100% Wolle vs 100% wool)');

// BL 78dfb6: a genuinely different Material composition is buyer-visible
// data, not a language duplicate. Keep every different percentage/fibre pair.
$mixed = $builder->buildFromRows([
    ['groupId' => 'b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5', 'group' => 'Composition', 'value' => '57% Mohair / 28% Silk / 15% wool'],
    ['groupId' => 'd51c4e23e205586d91eb205a24a1507d', 'group' => 'Material', 'value' => '100% Wolle'],
]);
assertSameValue(
    ['57% Mohair / 28% Silk / 15% wool', '100% Wolle'],
    $mixed[0]['values'],
    'mixed composition and a different Material composition are both preserved'
);

// Integer percentages must retain their trailing zeroes in the fingerprint:
// 100/10 and 50/5 are distinct compositions, not formatting variants.
$distinctPercentages = $builder->buildFromRows([
    ['group' => 'Composition', 'value' => '100% wool'],
    ['group' => 'Composition', 'value' => '10% wool'],
    ['group' => 'Composition', 'value' => '50% cotton'],
    ['group' => 'Composition', 'value' => '5% cotton'],
]);
assertSameValue(
    ['100% wool', '10% wool', '50% cotton', '5% cotton'],
    $distinctPercentages[0]['values'],
    'integer percentage fingerprints retain significant zeroes'
);

// Same blend synced twice in different languages collapses to one entry.
$blendDuplicates = $builder->buildFromRows([
    ['groupId' => 'b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5', 'group' => 'Composition', 'value' => '53% cotton, 33% viscose, 14% linen'],
    ['groupId' => 'd51c4e23e205586d91eb205a24a1507d', 'group' => 'Material', 'value' => '53% Baumwolle, 33% Viskose, 14% Leinen'],
]);
assertSameValue(['53% cotton, 33% viscose, 14% linen'], $blendDuplicates[0]['values'], 'cross-language duplicate of a blend collapses to the canonical entry');

// Material fallback survives when no canonical Composition group exists.
$materialOnly = $builder->buildFromRows([
    ['groupId' => 'd51c4e23e205586d91eb205a24a1507d', 'group' => 'Material', 'value' => '100% Wolle'],
]);
assertSameValue(['100% Wolle'], $materialOnly[0]['values'], 'Material fallback without Composition group is kept');

// The source list must stay parallel to deduplicated values: a repeated
// Material value before an equivalent canonical one must not shift the
// canonical source and leave the German fallback as the rendered label.
$duplicateMaterialBeforeCanonical = $builder->buildFromRows([
    ['groupId' => 'd51c4e23e205586d91eb205a24a1507d', 'group' => 'Material', 'value' => '100% Wolle'],
    ['groupId' => 'd51c4e23e205586d91eb205a24a1507d', 'group' => 'Material', 'value' => '100% Wolle'],
    ['groupId' => 'b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5', 'group' => 'Composition', 'value' => '100% wool'],
]);
assertSameValue(['100% wool'], $duplicateMaterialBeforeCanonical[0]['values'], 'duplicate Material does not shift the later canonical Composition source');

$meterageSpecs = $builder->buildFromRows([
    ['group' => 'Yarn meterage', 'value' => '155 m'],
]);
assertSameValue(
    [['slot' => 'yardage', 'label' => 'Length', 'values' => ['155 m'], 'order' => 30]],
    $meterageSpecs,
    'Yarn meterage renders in the PDP spec strip as Length'
);

$duplicateMeterageSpecs = $builder->buildFromRows([
    ['groupId' => '2dc597c47c435dfcadd62da644cbd0b8', 'group' => 'Length', 'value' => '165m'],
    ['groupId' => '2dc597c47c435dfcadd62da644cbd0b8', 'group' => 'Length', 'value' => '165 m'],
]);
assertSameValue(
    ['165m'],
    $duplicateMeterageSpecs[0]['values'],
    'whitespace variants of one meterage value render once, not "165m · 165 m"'
);

$toolSpecs = $builder->buildFromRows([
    ['group' => 'Needle type', 'value' => 'Circular needles'],
    ['group' => 'Needle length', 'value' => '80 cm'],
    ['group' => 'Needle size', 'value' => '4 mm'],
    ['group' => 'Needle material', 'value' => 'Birch'],
]);
assertSameValue(
    ['needleSize', 'needleLength', 'needleMaterial', 'needleType'],
    array_column($toolSpecs, 'slot'),
    'tool products render their own populated specs without yarn assumptions'
);

$bookSpecs = $builder->buildFromRows([
    ['group' => 'Craft', 'value' => 'Knitting'],
    ['group' => 'Format', 'value' => 'Book'],
    ['group' => 'Language', 'value' => 'English'],
]);
assertSameValue(
    ['craft', 'format', 'language'],
    array_column($bookSpecs, 'slot'),
    'book products render book-specific populated specs'
);

$groupOrder = ProductSpecsBuilder::groupOrderTable();
assertSameValue(10, $groupOrder['e88ee0e8a5a258bcbe908e8f2af24b9f'], 'yarn weight (CYC) group keeps registry order 10');
assertSameValue(300, $groupOrder['210ac956196f5200a5371b17105b8dfd'], 'owner decision #2: Color renders last at 300');
assertSameValue(300, $groupOrder['461793d65d2654e98369be7582d06912'], 'supplier duplicate Color group also renders at 300');
assertSameValue(310, $groupOrder['d2496415b009598b8922229474baa36a'], 'owner decision #2: Shade renders after Color at 310');
assertSameValue(50, $groupOrder['b34141c763ed51e895a854c21e7fdffb'], 'needle size keeps strip order 50');
$maxKnown = max($groupOrder);
assertSameValue(true, $maxKnown <= 310, 'no group order exceeds the color/shade tail');

// DIAG-hanabi: fabric with a 'Sales unit' property is not yarn — the salesUnit
// slot must not render under 'Ball weight'; it takes the neutral slot whose
// storefront snippet key is salesUnitNeutral (Twig label fallback 'Sales unit').
$fabricSpecs = $builder->buildFromRows([
    ['group' => 'Material', 'value' => '100% Polyester'],
    ['group' => 'Sales unit', 'value' => '10'],
    ['group' => 'Care', 'value' => 'Dry clean only'],
]);
assertSameValue(
    ['composition', 'salesUnitNeutral', 'care'],
    array_column($fabricSpecs, 'slot'),
    'fabric sales unit uses the neutral slot, not the yarn ball-weight slot'
);
assertSameValue('Sales unit', $fabricSpecs[1]['label'], 'neutral sales unit label fallback is Sales unit, not Ball weight');
assertSameValue(40, $fabricSpecs[1]['order'], 'neutral sales unit keeps the salesUnit strip order');

// yarn keeps the classic Ball weight slot
$yarnSpecs = $builder->buildFromRows([
    ['group' => 'Yarn weight (CYC)', 'value' => 'Lace'],
    ['group' => 'Sales unit', 'value' => '25 g'],
]);
assertSameValue('salesUnit', $yarnSpecs[1]['slot'], 'yarn sales unit keeps the Ball weight slot');

// PR #1258 P2: a needle or hook with Needle size + Sales unit is not yarn —
// its sales unit is pack contents, not ball weight.
$needleSpecs = $builder->buildFromRows([
    ['group' => 'Needle size', 'value' => '3-4 mm'],
    ['group' => 'Sales unit', 'value' => '1'],
]);
assertSameValue(
    ['salesUnitNeutral', 'needleSize'],
    array_column($needleSpecs, 'slot'),
    'needle with Needle size + Sales unit is not yarn: no Ball weight label'
);

$hookSpecs = $builder->buildFromRows([
    ['group' => 'Hook size', 'value' => '2,5-4,0 mm'],
    ['group' => 'Sales unit', 'value' => '1'],
]);
assertSameValue('salesUnitNeutral', $hookSpecs[0]['slot'], 'hook with Hook size + Sales unit is not yarn either');

// yarn (yarnWeight bucket) keeps Ball weight even alongside needle sizes
$yarnWithNeedles = $builder->buildFromRows([
    ['group' => 'Yarn weight (CYC)', 'value' => 'Lace'],
    ['group' => 'Needle size', 'value' => '3-4 mm'],
    ['group' => 'Sales unit', 'value' => '25 g'],
]);
assertSameValue('salesUnit', $yarnWithNeedles[1]['slot'], 'yarn keeps the Ball weight slot');

// 25.12: «Machine wash 40°» rendered a «30» icon and plain hand wash claimed 30°.
$careGroup = 'bf4289cae882557dad0e6dc84f2380eb';
$careRow = static fn (string $id, string $value): array => ['groupId' => $careGroup, 'optionId' => $id, 'group' => 'Care', 'value' => $value];
$careSpecs = $builder->buildFromRows([
    $careRow('cca2c4a2f3485073b87e459abae9d805', 'Machine wash 40°'),
    $careRow('1f4a4ddfe16156daa216d961ae1f4ed6', 'Hand wash'),
    $careRow('f233b60a1cc35f479bcf9dd42b4da1fe', 'Hand wash cold'),
    $careRow('189e089b283155aa87fb49eb41eb095b', 'Hand wash 30°'),
    $careRow('7a6a823607565c62a8c25767cd07f750', 'Wool wash cold'),
    $careRow('31c223f242e8512e92fff63d03670911', 'Tumble dry low'),
    $careRow('349eb92fc8b05a1490523c6a01b797f8', 'Do not tumble dry'),
]);
assertSameValue(
    ['wash:40', 'wash:', 'wash:', 'wash:30', 'wash:', 'care:i', 'no-tumble:'],
    array_map(static fn (?array $rule): string => $rule === null ? 'none' : $rule['class'] . ':' . $rule['text'], $careSpecs[0]['tokens']),
    'care icon shows a temperature only when the option names it'
);
