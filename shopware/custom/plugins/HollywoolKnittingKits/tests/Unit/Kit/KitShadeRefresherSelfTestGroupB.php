<?php declare(strict_types=1);

/**
 * Group B of the KitShadeRefresher self-test, run by KitShadeRefresherSelfTest.php
 * with --group=b: sections 20-27 - the line-calibration gates and the run budget:
 * a Shima-like mismatch, the median/max thresholds on both sides of the rounding,
 * uncalibrated lines, the budget-cut calibration, the landed-write re-read and
 * V's line calibration filling the budget.
 *
 * Included by the runner after its shared boot; not a standalone script.
 */

namespace {
    use Hollywool\KnittingKits\Kit\ShadeImageLoader;
    use Psr\Cache\ArrayCachePool;
    use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

    // 20. A Shima-like line (median 6): the measurement would be publishable, but the
    // brothers sit 6 apart from their stored colours. The shade is held as
    // line_mismatch with the median in the reason, nothing is written, and the shade's
    // own photo is never measured (the line is checked before its budget is spent).
    $connShima = $buildConn();
    $connShima->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connShima->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $siblingsShima = $lineSiblings($yarnParent, [6.0, 6.0, 6.0]);
    $connShima->lineSiblingsByParent = $siblingsShima;
    $loaderShima = new ShadeImageLoader();
    $loaderShima->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderShima, $siblingsShima);
    $repoShima = new EntityRepository();
    $poolShima = new ArrayCachePool();
    $svcShima = $makeService($connShima, null, $loaderShima, $repoShima, $poolShima);
    $shima = $svcShima->refresh(true);
    $shimaItem = $shima['items'][0] ?? [];
    $check(($shimaItem['added'] ?? null) === [] && ($shimaItem['no_colour'] ?? null) === [$shadeNew], 'a mismatched line holds the shade back');
    $check(($shimaItem['held'][$shadeNew] ?? null) === 'line_mismatch:median=6.00', 'the hold reason carries the line median');
    $check($repoShima->updates === [], 'a mismatched line writes no colour');
    $check(array_filter($connShima->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'a mismatched line appends nothing and bumps no revision');
    $check(!\in_array('media/aa/good.jpg', $loaderShima->loaded, true), 'the shade own photo costs no budget on a mismatched line');
    $check(\count($loaderShima->loaded) === 3, 'only the three brothers are measured');
    $check(($shima['stats']['line_mismatch'] ?? null) === 1 && ($shima['stats']['measured'] ?? null) === 0, 'stats count the line mismatch, not a measurement');
    // The mismatch verdict is not kept anywhere (no cross-run cache): the next run
    // recalibrates the three brothers and holds the shade again without measuring it.
    $shima2 = $svcShima->refresh(true);
    $check(($shima2['stats']['line_mismatch'] ?? null) === 1, 'the recalibrated mismatch holds the shade again');
    $check(\count($loaderShima->loaded) === 6, 'run 2 recalibrates the three brothers; the shade own photo is still not measured');
    $check(\count($poolShima->storage) === 0, 'nothing is remembered for the line (no verdict cache, the outcome is not a held measurement)');

    // 21. Median-only mismatch (median 1.5 > 1.0, max 1.5 <= 2.0): the median check is
    // what holds the line.
    $connMedian = $buildConn();
    $connMedian->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connMedian->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connMedian->lineSiblingsByParent = $lineSiblings($yarnParent, [1.5, 1.5, 1.5]);
    $loaderMedian = new ShadeImageLoader();
    $loaderMedian->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderMedian, $connMedian->lineSiblingsByParent);
    $repoMedian = new EntityRepository();
    $medianRun = $makeService($connMedian, null, $loaderMedian, $repoMedian)->refresh(true);
    $check(($medianRun['items'][0]['held'][$shadeNew] ?? null) === 'line_mismatch:median=1.50', 'a median above 1.0 holds the line even when the max fits');
    $check($repoMedian->updates === [], 'a median-only mismatch writes no colour');

    // 22. Max-only mismatch (median 0.2 <= 1.0, max 3.0 > 2.0): the max check is what
    // holds the line.
    $connMax = $buildConn();
    $connMax->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connMax->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connMax->lineSiblingsByParent = $lineSiblings($yarnParent, [0.2, 0.2, 3.0]);
    $loaderMax = new ShadeImageLoader();
    $loaderMax->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderMax, $connMax->lineSiblingsByParent);
    $repoMax = new EntityRepository();
    $maxRun = $makeService($connMax, null, $loaderMax, $repoMax)->refresh(true);
    $check(($maxRun['items'][0]['held'][$shadeNew] ?? null) === 'line_mismatch:median=0.20', 'a max above 2.0 holds the line even when the median fits');
    $check($repoMax->updates === [], 'a max-only mismatch writes no colour');

    // 23. Only two accounted brothers: the line is not calibrated, the shade is held
    // without a write and without measuring its own photo.
    $connTwo = $buildConn();
    $connTwo->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connTwo->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connTwo->lineSiblingsByParent = $lineSiblings($yarnParent, [0.0, 0.0]);
    $loaderTwo = new ShadeImageLoader();
    $loaderTwo->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderTwo, $connTwo->lineSiblingsByParent);
    $repoTwo = new EntityRepository();
    $two = $makeService($connTwo, null, $loaderTwo, $repoTwo)->refresh(true);
    $check(($two['items'][0]['held'][$shadeNew] ?? null) === 'line_uncalibrated', 'two accounted brothers hold the shade as line_uncalibrated');
    $check($repoTwo->updates === [], 'an uncalibrated line writes no colour');
    $check(!\in_array('media/aa/good.jpg', $loaderTwo->loaded, true), 'the shade own photo costs no budget on an uncalibrated line');
    $check(\count($loaderTwo->loaded) === 2, 'both brothers are measured, the shade is not');
    $check(($two['stats']['line_uncalibrated'] ?? null) === 1, 'stats count the uncalibrated line');

    // 24. The budget cuts a calibration short: the verdict is not cached, the shade is
    // held as line_uncalibrated, and the next run (fresh budget, nothing cached for that
    // line) finishes the calibration and writes the colour.
    $lineA = str_repeat('c2', 16);
    $lineB = str_repeat('c3', 16);
    $kidsA = [];
    for ($i = 0; $i < 33; ++$i) {
        $kidsA[] = bin2hex(pack('n', $i) . str_repeat("\xab", 14));
    }
    $kidB = bin2hex(str_repeat("\xce", 16));
    $cutFields = $customFields;
    $cutFields['hollywool_kit_main_yarn_product_id'] = $lineA;
    $cutSizes = json_decode((string) $cutFields['hollywool_kit_sizes_json'], true);
    foreach ($cutSizes[0]['roles'] as &$cr) {
        if ($cr['role_key'] === 'contrast') {
            $cr['option_product_ids'] = [$lineB];
        }
    }
    unset($cr);
    $cutFields['hollywool_kit_sizes_json'] = json_encode($cutSizes);
    $connCut = $buildConn();
    $connCut->customFieldsByProduct = [$patternProduct => (string) json_encode($cutFields)];
    $connCut->productsById[$lineA] = ['id' => $lineA, 'active' => 1, 'child_count' => 33, 'parent_active' => null];
    $connCut->productsById[$lineB] = ['id' => $lineB, 'active' => 1, 'child_count' => 1, 'parent_active' => null];
    $connCut->childrenRowsByParent[$lineA] = array_map(
        static fn (string $kid): array => ['id' => $kid, 'active' => 1],
        $kidsA,
    );
    $connCut->childrenRowsByParent[$lineB] = [['id' => $kidB, 'active' => 1]];
    // PR #2423: both saved roles still point at their lines - an inactive (delisted)
    // child among the options proves the role came from that parent, while the active
    // children stay the missing shades.
    $cutInactiveA = bin2hex(str_repeat("\xb4", 16));
    $cutInactiveB = bin2hex(str_repeat("\xb5", 16));
    $connCut->childrenRowsByParent[$lineA][] = ['id' => $cutInactiveA, 'active' => 0];
    $connCut->childrenRowsByParent[$lineB][] = ['id' => $cutInactiveB, 'active' => 0];
    $connCut->optionsByRole[$mainRoleId] = [$cutInactiveA];
    $connCut->optionsByRole[$contrastRoleId] = [$cutInactiveB];
    $connCut->lineSiblingsByParent = [
        ...$lineSiblings($lineA, [0.0, 0.0, 0.0, 0.0, 0.0]),
        ...$lineSiblings($lineB, [0.0, 0.0, 0.0]),
    ];
    foreach ($kidsA as $kid) {
        $connCut->translationsByVariant[$kid] = [['lang' => $sys, 'shade_oklab' => null]];
        $connCut->coverByVariant[$kid] = 'media/aa/review.jpg';
    }
    $connCut->translationsByVariant[$kidB] = [['lang' => $sys, 'shade_oklab' => null]];
    $connCut->coverByVariant[$kidB] = 'media/aa/good.jpg';
    $loaderCut = new ShadeImageLoader();
    $loaderCut->byPath = [
        'media/aa/review.jpg' => [200, 200, $reviewRgb],
        'media/aa/good.jpg' => [200, 200, $goodRgb],
    ];
    $loadSiblings($loaderCut, $connCut->lineSiblingsByParent);
    $repoCut = new EntityRepository();
    $repoCut->onUpdate = static function (array $payload) use ($connCut, $sys): void {
        $pid = (string) $payload['id'];
        $connCut->translationsByVariant[$pid] = [
            ['lang' => $sys, 'shade_oklab' => (string) json_encode($payload['customFields']['hollywool_shade_oklab'])],
        ];
    };
    $poolCut = new ArrayCachePool();
    $svcCut = $makeService($connCut, null, $loaderCut, $repoCut, $poolCut);

    $cut1 = $svcCut->refresh(true);
    $cutItem = null;
    foreach ($cut1['items'] as $ci) {
        if (($ci['role'] ?? '') === 'contrast') {
            $cutItem = $ci;
        }
    }
    $check(($cutItem['held'][$kidB] ?? null) === 'line_uncalibrated', 'a budget-cut calibration holds the shade as line_uncalibrated');
    $check(($cut1['stats']['line_calibrated'] ?? null) === 33 && ($cut1['stats']['line_uncalibrated'] ?? null) === 1, 'line stats count the calibrated and the cut-short line');
    $check(\count($loaderCut->loaded) === 40, 'run 1 spends exactly the 40-measure budget: 5 brothers of line A, 33 shades, 2 brothers of line B');
    $check(\count($poolCut->storage) === 33, 'run 1 remembers only the 33 held reasons; no line verdict is cached any more');

    $cut2 = $svcCut->refresh(true);
    $check(\count($repoCut->updates) === 1 && ($repoCut->updates[0]['id'] ?? '') === $kidB, 'run 2 finishes the calibration and writes the shade');
    $check(($cut2['stats']['measure_cached'] ?? null) === 33 && ($cut2['stats']['measured'] ?? null) === 1, 'run 2: cached held shades cost nothing, one fresh measurement writes the colour');
    $check(\count($loaderCut->loaded) === 44, 'run 2 recalibrates line B (3 brothers) and loads the shade photo');

    // 25. Review round 2, landed write: a DAL update that returns without persisting the
    // field (a stub repository without onUpdate: product_translation never carries the
    // value) is caught by the re-read in the same transaction. The transaction rolls
    // back, the shade is held as write_failed and the recipe gains no colourless variant.
    $connStub = $buildConn();
    $connStub->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connStub->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connStub->lineSiblingsByParent = $siblingsOk;
    $loaderStub = new ShadeImageLoader();
    $loaderStub->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderStub, $siblingsOk);
    $repoStub = new EntityRepository(); // no onUpdate: the DAL write never lands
    $loggerStub = new RecordingLogger();
    $stubRun = $makeService($connStub, $loggerStub, $loaderStub, $repoStub)->refresh(true);
    $stubItem = $stubRun['items'][0] ?? [];
    $check(\count($repoStub->updates) === 1, 'the DAL update is attempted once');
    $check(($stubItem['added'] ?? null) === [], 'a shade whose colour did not land is not added');
    $check(($stubItem['no_colour'] ?? null) === [$shadeNew], 'the shade stays without colour');
    $check(($stubItem['held'][$shadeNew] ?? null) === 'write_failed', 'a DAL write that did not land holds the shade as write_failed');
    $check(($stubRun['stats']['measured'] ?? null) === 0 && ($stubRun['stats']['measure_held'] ?? null) === 1, 'a failed write is not counted as a measured shade');
    $check(array_filter($connStub->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'no option INSERT or revision bump for a shade whose colour did not land');
    $check(
        \count(array_filter(
            $loggerStub->warnings,
            static fn (string $w): bool => str_contains($w, 'kit shade colour write failed'),
        )) === 1,
        'the write that did not land is logged as one write-failed warning',
    );

    // 26. Review round 2, one budget: with 37 measures already spent, the three
    // calibration brothers of V's line fill the budget to 40 and V itself is neither
    // measured nor written - exactly 40 photos loaded. (The old pre-check ran before
    // the calibration, let V's own photo through as the 41st and wrote it.)
    $p1 = str_repeat('c4', 16);
    $p2 = str_repeat('c5', 16);
    $v = bin2hex(str_repeat("\xcf", 16));
    $kidsP2 = [];
    for ($i = 0; $i < 34; ++$i) {
        $kidsP2[] = bin2hex(pack('n', $i) . str_repeat("\xad", 14));
    }
    $budgetFields = $customFields;
    $budgetSizes = json_decode((string) $budgetFields['hollywool_kit_sizes_json'], true);
    foreach ($budgetSizes[0]['roles'] as &$br) {
        if ($br['role_key'] === 'main') {
            $br['option_product_ids'] = [$p2];
        } elseif ($br['role_key'] === 'contrast') {
            $br['option_product_ids'] = [$p1];
        }
    }
    unset($br);
    $budgetFields['hollywool_kit_sizes_json'] = json_encode($budgetSizes);
    $connBudget = $buildConn();
    $connBudget->customFieldsByProduct = [$patternProduct => (string) json_encode($budgetFields)];
    $connBudget->productsById[$p1] = ['id' => $p1, 'active' => 1, 'child_count' => 1, 'parent_active' => null];
    $connBudget->productsById[$p2] = ['id' => $p2, 'active' => 1, 'child_count' => 34, 'parent_active' => null];
    $connBudget->childrenRowsByParent[$p1] = [['id' => $v, 'active' => 1]];
    $connBudget->childrenRowsByParent[$p2] = array_map(
        static fn (string $kid): array => ['id' => $kid, 'active' => 1],
        $kidsP2,
    );
    // PR #2423: both saved roles still point at their lines (one inactive child each).
    $budgetInactive1 = bin2hex(str_repeat("\xb6", 16));
    $budgetInactive2 = bin2hex(str_repeat("\xb7", 16));
    $connBudget->childrenRowsByParent[$p1][] = ['id' => $budgetInactive1, 'active' => 0];
    $connBudget->childrenRowsByParent[$p2][] = ['id' => $budgetInactive2, 'active' => 0];
    $connBudget->optionsByRole[$mainRoleId] = [$budgetInactive2];
    $connBudget->optionsByRole[$contrastRoleId] = [$budgetInactive1];
    $connBudget->lineSiblingsByParent = [
        ...$lineSiblings($p2, [0.0, 0.0, 0.0]),
        ...$lineSiblings($p1, [0.0, 0.0, 0.0]),
    ];
    foreach ($kidsP2 as $kid) {
        $connBudget->translationsByVariant[$kid] = [['lang' => $sys, 'shade_oklab' => null]];
        $connBudget->coverByVariant[$kid] = 'media/aa/review.jpg';
    }
    $connBudget->translationsByVariant[$v] = [['lang' => $sys, 'shade_oklab' => null]];
    $connBudget->coverByVariant[$v] = 'media/aa/good.jpg';
    $loaderBudget = new ShadeImageLoader();
    $loaderBudget->byPath = [
        'media/aa/review.jpg' => [200, 200, $reviewRgb],
        'media/aa/good.jpg' => [200, 200, $goodRgb],
    ];
    $loadSiblings($loaderBudget, $connBudget->lineSiblingsByParent);
    $repoBudget = new EntityRepository();
    $budgetRun = $makeService($connBudget, null, $loaderBudget, $repoBudget)->refresh(true);
    $budgetItem = null;
    foreach ($budgetRun['items'] as $bi) {
        if (($bi['role'] ?? '') === 'contrast') {
            $budgetItem = $bi;
        }
    }
    $check(\count($loaderBudget->loaded) === 40, 'exactly 40 photos are loaded: 3 brothers + 34 review shades, then 3 brothers of V line fill the budget');
    $check(!\in_array('media/aa/good.jpg', $loaderBudget->loaded, true), 'V own photo is not measured once its line calibration filled the budget');
    $check($repoBudget->updates === [], 'V is not written when the budget is full');
    $check(($budgetItem['held'][$v] ?? null) === 'deferred', 'V defers to the next run');
    $check(($budgetItem['added'] ?? null) === [] && ($budgetItem['no_colour'] ?? null) === [$v], 'the contrast role gains nothing');
    $check(($budgetRun['stats']['measure_deferred'] ?? null) === 1 && ($budgetRun['stats']['measured'] ?? null) === 0, 'stats count the deferral, no shade is written');

    // 27. Review round 2, raw thresholds: the median and max are compared before
    // rounding - a 1.004 median and a 2.004 max each hold the line (rounding them to
    // 1.00 / 2.00 first would let the write through); the report still shows two
    // decimals.
    $connRaw = $buildConn();
    $connRaw->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connRaw->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connRaw->lineSiblingsByParent = $lineSiblings($yarnParent, [1.004, 1.004, 1.004]);
    $loaderRaw = new ShadeImageLoader();
    $loaderRaw->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderRaw, $connRaw->lineSiblingsByParent);
    $repoRaw = new EntityRepository();
    $rawRun = $makeService($connRaw, null, $loaderRaw, $repoRaw)->refresh(true);
    $check(($rawRun['items'][0]['held'][$shadeNew] ?? null) === 'line_mismatch:median=1.00', 'a raw 1.004 median holds the line (reported as 1.00)');
    $check($repoRaw->updates === [], 'a 1.004 median writes no colour');

    $connRawMax = $buildConn();
    $connRawMax->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connRawMax->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connRawMax->lineSiblingsByParent = $lineSiblings($yarnParent, [0.2, 0.2, 2.004]);
    $loaderRawMax = new ShadeImageLoader();
    $loaderRawMax->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderRawMax, $connRawMax->lineSiblingsByParent);
    $repoRawMax = new EntityRepository();
    $rawMaxRun = $makeService($connRawMax, null, $loaderRawMax, $repoRawMax)->refresh(true);
    $check(($rawMaxRun['items'][0]['held'][$shadeNew] ?? null) === 'line_mismatch:median=0.20', 'a raw 2.004 max holds the line even when the median fits');
    $check($repoRawMax->updates === [], 'a 2.004 max writes no colour');
}
