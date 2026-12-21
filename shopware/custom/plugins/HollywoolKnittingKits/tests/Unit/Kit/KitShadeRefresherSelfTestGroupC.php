<?php declare(strict_types=1);

/**
 * Group C of the KitShadeRefresher self-test, run by KitShadeRefresherSelfTest.php
 * with --group=c: sections 28-32 - the write-path races and rotation: the cover
 * swap under the write lock, the 6-hour traversal rotation, the same-path media
 * replace (fingerprint), the same-path file rewrite (content hash) and the
 * transient load failure.
 *
 * Included by the runner after its shared boot; not a standalone script.
 */

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\KnittingKits\Kit\ShadeImageLoader;
    use Psr\Cache\ArrayCachePool;
    use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

    // 28. Review round 3, cover re-read under the lock: the cover is swapped (media
    // replace) while the photo is measured. The write transaction re-reads the cover
    // path blocking (FOR UPDATE) after the product row lock - a plain read inside the
    // transaction would serve the pre-transaction snapshot (the stub models InnoDB
    // consistent reads for the covers too) and miss the swap. Nothing is written: the
    // shade is held as cover_changed and stays for the next run, which measures the
    // new photo and writes the colour from it.
    $connCover = $buildConn();
    $connCover->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connCover->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connCover->lineSiblingsByParent = $siblingsOk;
    $loaderCover = new ShadeImageLoader();
    $loaderCover->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderCover, $siblingsOk);
    $repoCover = new EntityRepository();
    $poolCover = new ArrayCachePool();
    $connCover->beforeTransaction = static function (Connection $c) use ($connCover, $shadeNew): void {
        // The cover is replaced (media replace) while the measured photo's colour is
        // about to be written.
        $connCover->coverByVariant[$shadeNew] = 'media/aa/replacement.jpg';
    };
    $coverRun = $makeService($connCover, null, $loaderCover, $repoCover, $poolCover)->refresh(true);
    $coverItem = $coverRun['items'][0] ?? [];
    $check($repoCover->updates === [], 'a cover swapped under the lock writes no colour');
    $check(($coverItem['held'][$shadeNew] ?? null) === 'cover_changed', 'the swapped cover holds the shade as cover_changed');
    $check(($coverItem['added'] ?? null) === [] && ($coverItem['no_colour'] ?? null) === [$shadeNew], 'the shade stays out of the recipe');
    $check(array_filter($connCover->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'no option INSERT or revision bump for a swapped cover');
    $check(!\in_array('media/aa/replacement.jpg', $loaderCover->loaded, true), 'the replacement photo is not measured in this run');
    $check($poolCover->storage === [], 'cover_changed is not cached: the next run re-measures the new photo');
    $coverLockingReads = array_filter(
        $connCover->log,
        static fn (array $e): bool => $e['kind'] === 'select'
            && str_contains((string) $e['sql'], 'product_media')
            && str_contains((string) $e['sql'], 'FOR UPDATE'),
    );
    $check(\count($coverLockingReads) === 1, 'the cover is re-read exactly once, blocking (FOR UPDATE), under the write lock');

    // The shade stays eligible for the next run: it is measured from the new photo
    // and written then (cover_changed never caches the shade away).
    $connCover->beforeTransaction = null;
    $loaderCover->byPath['media/aa/replacement.jpg'] = [200, 200, $goodRgb];
    $repoCover->onUpdate = static function (array $payload) use ($connCover, $shadeNew, $sys): void {
        $connCover->translationsByVariant[$shadeNew] = [
            ['lang' => $sys, 'shade_oklab' => (string) json_encode($payload['customFields']['hollywool_shade_oklab'])],
        ];
    };
    $cover2 = $makeService($connCover, null, $loaderCover, $repoCover)->refresh(true);
    $cover2Item = null;
    foreach ($cover2['items'] as $ci) {
        if (($ci['recipe_key'] ?? '') === $goodKey) {
            $cover2Item = $ci;
        }
    }
    $check(\count($repoCover->updates) === 1 && ($repoCover->updates[0]['id'] ?? '') === $shadeNew, 'the next run measures the new photo and writes the colour');
    $check(($cover2Item['added'] ?? null) === [$shadeNew], 'the shade joins the recipe on the next run');
    $check(\in_array('media/aa/replacement.jpg', $loaderCover->loaded, true), 'the new photo is the one measured on the next run');

    // 29. Review round 3, rotation: 9 recipes, one parent-sourced yarn line each; 8
    // mismatched lines burn five brother measurements each (the whole 40-measure
    // budget), the 9th line would calibrate and write. With a fixed traversal order
    // the 9th recipe starves in every run; with the rotation one recipe per 6-hour
    // slot, in one of the slots it is traversed first and its shade is written.
    $hexId = static fn (int $n): string => str_pad(dechex($n), 32, '0', STR_PAD_LEFT);
    $shade9 = $hexId(0x3308);
    $buildRot = static function () use ($hexId, $customFields, $downloadId, $pdfSha, $lineSiblings, $loadSiblings, $sys, $curatedLeaf, $needleVariant, $goodRgb): array {
        $conn = new Connection();
        $loader = new ShadeImageLoader();
        $loader->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
        $repo = new EntityRepository();
        $repo->onUpdate = static function (array $payload) use ($conn, $sys): void {
            $pid = (string) $payload['id'];
            $conn->translationsByVariant[$pid] = [
                ['lang' => $sys, 'shade_oklab' => (string) json_encode($payload['customFields']['hollywool_shade_oklab'])],
            ];
        };
        $conn->productsById = [
            $curatedLeaf => ['id' => $curatedLeaf, 'active' => 1, 'child_count' => 0, 'parent_active' => null],
            $needleVariant => ['id' => $needleVariant, 'active' => 1, 'child_count' => 0, 'parent_active' => null],
        ];
        for ($i = 0; $i < 9; ++$i) {
            $pattern = 'rot' . $i;
            $patternProduct = $hexId(0x1100 + $i);
            $parent = $hexId(0x2200 + $i);
            $shade = $hexId(0x3300 + $i);
            $recipeId = $hexId(0x4400 + $i);
            $mainRole = $hexId(0x5500 + $i);
            $contrastRole = $hexId(0x6600 + $i);
            $needleRole = $hexId(0x7700 + $i);
            $fields = $customFields;
            $fields['hollywool_kit_pattern_key'] = $pattern;
            $fields['hollywool_kit_main_yarn_product_id'] = $parent;
            $conn->recipes[] = [
                'id' => $recipeId,
                'recipe_key' => 'draft-' . $pattern . '-88888888-s',
                'pattern_key' => $pattern,
                'pattern_product_id' => $patternProduct,
                'size_key' => 's',
                'active' => 1,
                'source_download_id' => $downloadId,
                'source_sha256' => $pdfSha,
            ];
            $conn->rolesByRecipe[$recipeId] = [
                ['id' => $mainRole, 'role_key' => 'main', 'kind' => 'yarn', 'quantity' => 2],
                ['id' => $contrastRole, 'role_key' => 'contrast', 'kind' => 'yarn', 'quantity' => 1],
                ['id' => $needleRole, 'role_key' => 'needles', 'kind' => 'needle', 'quantity' => 1],
            ];
            $conn->customFieldsByProduct[$patternProduct] = (string) json_encode($fields);
            $conn->productsById[$parent] = ['id' => $parent, 'active' => 1, 'child_count' => 1, 'parent_active' => null];
            // PR #2423: the saved main role still points at its line - one inactive
            // (delisted) child among the options - so the new active shade is the only
            // missing variant, exactly as before the source guard existed.
            $rotExisting = $hexId(0x9900 + $i);
            $conn->childrenRowsByParent[$parent] = [
                ['id' => $shade, 'active' => 1],
                ['id' => $rotExisting, 'active' => 0],
            ];
            $conn->translationsByVariant[$shade] = [['lang' => $sys, 'shade_oklab' => null]];
            $conn->coverByVariant[$shade] = 'media/aa/good.jpg';
            $conn->optionsByRole[$mainRole] = [$rotExisting];
            $conn->optionsByRole[$contrastRole] = [$curatedLeaf];
            $conn->optionsByRole[$needleRole] = [$needleVariant];
            $conn->recipesForUpdate[$recipeId] = ['id' => $recipeId];
            // Lines 0-7 mismatch (5 brothers, delta 6: the whole budget together);
            // line 8 is calibrated and its shade would be written.
            $siblings = $i < 8 ? $lineSiblings($parent, [6.0, 6.0, 6.0, 6.0, 6.0]) : $lineSiblings($parent, [0.0, 0.0, 0.0]);
            $conn->lineSiblingsByParent += $siblings;
            $loadSiblings($loader, $siblings);
        }

        return [$conn, $loader, $repo];
    };

    // Slot 0 (offset 0, the natural order): the 8 mismatched lines burn the whole
    // 40-measure budget, the 9th line gets line_uncalibrated and nothing is written
    // - the starvation the review found in every run of the fixed order.
    [$connRotA, $loaderRotA, $repoRotA] = $buildRot();
    $rotA = $makeService($connRotA, null, $loaderRotA, $repoRotA)->refresh(true, null, 0);
    $check($repoRotA->updates === [], 'slot 0: the eligible 9th line starves behind the budget, nothing is written');
    $heldRotA = [];
    foreach ($rotA['items'] as $item) {
        foreach ($item['held'] ?? [] as $pid => $reason) {
            $heldRotA[$pid] = $reason;
        }
    }
    $check(($heldRotA[$shade9] ?? null) === 'line_uncalibrated', 'slot 0: the 9th line holds its shade as line_uncalibrated');
    $check(\count($loaderRotA->loaded) === 40, 'slot 0: exactly 40 photos are loaded (8 lines x 5 brothers)');
    $check(\count(array_filter($connRotA->log, static fn (array $e): bool => $e['kind'] === 'stmt')) === 0, 'slot 0: no INSERT or revision bump at all');

    // Slot 8 (offset 8): the eligible recipe is traversed FIRST - its line
    // calibrates (3 brothers), its photo is measured and written, and only then the
    // mismatched lines spend what is left of the budget.
    [$connRotB, $loaderRotB, $repoRotB] = $buildRot();
    $rotB = $makeService($connRotB, null, $loaderRotB, $repoRotB)->refresh(true, null, 8 * 21600);
    $check(\count($repoRotB->updates) === 1 && ($repoRotB->updates[0]['id'] ?? '') === $shade9, 'slot 8: the eligible line is traversed first and its shade is written');
    $addedRotB = null;
    foreach ($rotB['items'] as $item) {
        if (($item['recipe_key'] ?? '') === 'draft-rot8-88888888-s') {
            $addedRotB = $item['added'] ?? [];
        }
    }
    $check($addedRotB === [$shade9], 'slot 8: the written shade joins its recipe');
    $check(\in_array('media/aa/good.jpg', $loaderRotB->loaded, true), 'slot 8: the eligible shade own photo is measured');
    $check(\count($loaderRotB->loaded) === 40, 'slot 8: the budget is still 40 photos (4 for the eligible line, 36 for the mismatched ones)');

    // Over N slots every recipe is traversed first at least once: the first recipe
    // query after the listing is recipes[slot % N], and a time anywhere inside the
    // same 6-hour slot rotates to the same start.
    $firstRecipeOf = static function (Connection $conn): ?string {
        foreach ($conn->log as $e) {
            if (str_contains((string) $e['sql'], 'FROM hollywool_kit_recipe_role')) {
                return (string) $e['params']['recipe'];
            }
        }

        return null;
    };
    $firstIds = [];
    for ($slot = 0; $slot < 9; ++$slot) {
        [$connRotC] = $buildRot();
        // Light fixture: the shades already carry a colour, so the runs measure
        // nothing (the rotation is what is asserted, not the budget) and stay fast.
        foreach ($connRotC->translationsByVariant as $pid => $rows) {
            $connRotC->translationsByVariant[$pid] = [['lang' => $sys, 'shade_oklab' => '[0.62, 0.01, 0.03]']];
        }
        $makeService($connRotC)->refresh(false, null, $slot * 21600);
        $firstIds[$slot] = $firstRecipeOf($connRotC);
        $check($firstIds[$slot] === $hexId(0x4400 + $slot), "slot $slot traverses recipe $slot first");
    }
    $check(\count(\array_unique($firstIds)) === 9, 'over N slots every recipe is traversed first at least once');
    [$connRotD] = $buildRot();
    foreach ($connRotD->translationsByVariant as $pid => $rows) {
        $connRotD->translationsByVariant[$pid] = [['lang' => $sys, 'shade_oklab' => '[0.62, 0.01, 0.03]']];
    }
    $makeService($connRotD)->refresh(false, null, 5 * 21600 + 12345);
    $check($firstRecipeOf($connRotD) === $hexId(0x4405), 'a time inside the same 6-hour slot rotates to the same start');

    // 30. Review round 4, cover fingerprint: the file is REPLACED at the same path
    // (media replace: uploaded_at/updated_at/file_size move, the path does not) while
    // the measured photo's colour is about to be written. Round 3 compared the path
    // alone and the stale colour went through; the fingerprint compare holds the
    // shade as cover_changed, nothing is written, and the next run measures the new
    // photo and writes from it.
    $connFp = $buildConn();
    $connFp->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connFp->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connFp->lineSiblingsByParent = $siblingsOk;
    $loaderFp = new ShadeImageLoader();
    $loaderFp->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderFp, $siblingsOk);
    $repoFp = new EntityRepository();
    $poolFp = new ArrayCachePool();
    $connFp->beforeTransaction = static function (Connection $c) use ($connFp, $shadeNew): void {
        // A media replace at the SAME path: only the fingerprint columns move.
        $connFp->coverByVariant[$shadeNew] = [
            'path' => 'media/aa/good.jpg',
            'uploaded_at' => '2026-12-05 08:00:00.000',
        ];
    };
    $fpRun = $makeService($connFp, null, $loaderFp, $repoFp, $poolFp)->refresh(true);
    $fpItem = null;
    foreach ($fpRun['items'] as $fpit) {
        if (($fpit['recipe_key'] ?? '') === $goodKey) {
            $fpItem = $fpit;
        }
    }
    $check($repoFp->updates === [], 'a media replace at the same path writes no colour');
    $check(($fpItem['held'][$shadeNew] ?? null) === 'cover_changed', 'the replaced file holds the shade as cover_changed');
    $check(($fpItem['added'] ?? null) === [] && ($fpItem['no_colour'] ?? null) === [$shadeNew], 'the shade stays out of the recipe');
    $check(array_filter($connFp->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'no option INSERT or revision bump for a replaced cover');
    $check($poolFp->storage === [], 'cover_changed is not cached: the next run re-measures the new photo');
    $fpLockingReads = array_filter(
        $connFp->log,
        static fn (array $e): bool => $e['kind'] === 'select'
            && str_contains((string) $e['sql'], 'product_media')
            && str_contains((string) $e['sql'], 'FOR UPDATE'),
    );
    $check(\count($fpLockingReads) === 1, 'the fingerprint is re-read exactly once, blocking (FOR UPDATE), under the write lock');

    // The next run sees the replaced photo's fingerprint, measures it and writes from it
    // (cover_changed never caches the shade away).
    $connFp->beforeTransaction = null;
    $repoFp->onUpdate = static function (array $payload) use ($connFp, $shadeNew, $sys): void {
        $connFp->translationsByVariant[$shadeNew] = [
            ['lang' => $sys, 'shade_oklab' => (string) json_encode($payload['customFields']['hollywool_shade_oklab'])],
        ];
    };
    $fp2 = $makeService($connFp, null, $loaderFp, $repoFp)->refresh(true);
    $fp2Item = null;
    foreach ($fp2['items'] as $fpit) {
        if (($fpit['recipe_key'] ?? '') === $goodKey) {
            $fp2Item = $fpit;
        }
    }
    $check(\count($repoFp->updates) === 1 && ($repoFp->updates[0]['id'] ?? '') === $shadeNew, 'the next run measures the replaced photo and writes the colour');
    $check(($fp2Item['added'] ?? null) === [$shadeNew], 'the shade joins the recipe on the next run');

    // 31. Review round 5, content hash: the file's BYTES are replaced at the same
    // path while the media row stays untouched (the reviewer's round-5 run: round 4's
    // fingerprint compares only path/uploaded_at/updated_at/file_size, so a same-path
    // rewrite that keeps the row identical passed and the stale colour was written).
    // beforeTransaction swaps only the fixture bytes the stub loader holds at the
    // path - the path and every fingerprint column are the ones measured. The content
    // hash compare under the write lock holds the shade as cover_changed, nothing is
    // written, and the next run measures the photo that is really there and writes
    // from it.
    $swappedRgb = 'zzz' . substr($goodRgb, 3); // same dims, one different pixel: still a publishable chroma photo
    $connCh = $buildConn();
    $connCh->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connCh->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connCh->lineSiblingsByParent = $siblingsOk;
    $loaderCh = new ShadeImageLoader();
    $loaderCh->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderCh, $siblingsOk);
    $repoCh = new EntityRepository();
    $poolCh = new ArrayCachePool();
    $connCh->beforeTransaction = static function (Connection $c) use ($loaderCh, $swappedRgb): void {
        // ONLY the file's content changes: the same path, and the media row (the
        // fingerprint columns) is not touched at all.
        $loaderCh->byPath['media/aa/good.jpg'] = [200, 200, $swappedRgb];
    };
    $chRun = $makeService($connCh, null, $loaderCh, $repoCh, $poolCh)->refresh(true);
    $chItem = null;
    foreach ($chRun['items'] as $chit) {
        if (($chit['recipe_key'] ?? '') === $goodKey) {
            $chItem = $chit;
        }
    }
    $check($repoCh->updates === [], 'a file rewritten at the same path (media row untouched) writes no colour');
    $check(($chItem['held'][$shadeNew] ?? null) === 'cover_changed', 'the rewritten file holds the shade as cover_changed');
    $check(($chItem['added'] ?? null) === [] && ($chItem['no_colour'] ?? null) === [$shadeNew], 'the shade stays out of the recipe');
    $check(array_filter($connCh->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'no option INSERT or revision bump for a rewritten cover');
    $check($poolCh->storage === [], 'cover_changed is not cached: the next run re-measures the photo');
    $check($loaderCh->hashed === ['media/aa/good.jpg'], 'the content hash is taken exactly once, under the write lock, after the fingerprint cutoff');
    $chLockingReads = array_filter(
        $connCh->log,
        static fn (array $e): bool => $e['kind'] === 'select'
            && str_contains((string) $e['sql'], 'product_media')
            && str_contains((string) $e['sql'], 'FOR UPDATE'),
    );
    $check(\count($chLockingReads) === 1, 'the media row fingerprint is still re-read once (the cheap cutoff) before the hash compare');

    // The next run measures the photo that is really at the path now and writes from
    // it (cover_changed never caches the shade away).
    $connCh->beforeTransaction = null;
    $repoCh->onUpdate = static function (array $payload) use ($connCh, $shadeNew, $sys): void {
        $connCh->translationsByVariant[$shadeNew] = [
            ['lang' => $sys, 'shade_oklab' => (string) json_encode($payload['customFields']['hollywool_shade_oklab'])],
        ];
    };
    $ch2 = $makeService($connCh, null, $loaderCh, $repoCh)->refresh(true);
    $ch2Item = null;
    foreach ($ch2['items'] as $chit) {
        if (($chit['recipe_key'] ?? '') === $goodKey) {
            $ch2Item = $chit;
        }
    }
    $check(\count($repoCh->updates) === 1 && ($repoCh->updates[0]['id'] ?? '') === $shadeNew, 'the next run measures the rewritten photo and writes the colour');
    $check(($ch2Item['added'] ?? null) === [$shadeNew], 'the shade joins the recipe on the next run');
    $check($loaderCh->hashed === ['media/aa/good.jpg', 'media/aa/good.jpg'], 'the write path hashes the cover exactly once per write attempt');

    // 32. Review round 7: a transient load failure is never cached. A dry run whose
    // photo read fails (storage hiccup) must not leave a 30-day mark that silently
    // blocks the next --apply on the same, now readable, photo.
    $connLf = $buildConn();
    $connLf->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connLf->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connLf->lineSiblingsByParent = $siblingsOk;
    $loaderLf = new ShadeImageLoader();
    $loadSiblings($loaderLf, $siblingsOk); // the shade's own photo is NOT served: its load fails
    $repoLf = new EntityRepository();
    $poolLf = new ArrayCachePool();
    $makeService($connLf, null, $loaderLf, $repoLf, $poolLf)->refresh(false);
    $check($repoLf->updates === [], 'a dry run never writes');
    $check($poolLf->storage === [], 'a failed load is not cached (dry run leaves no mark)');
    $loaderLf->byPath['media/aa/good.jpg'] = [200, 200, $goodRgb]; // the storage recovers
    $repoLf->onUpdate = static function (array $payload) use ($connLf, $shadeNew, $sys): void {
        $connLf->translationsByVariant[$shadeNew] = [
            ['lang' => $sys, 'shade_oklab' => (string) json_encode($payload['customFields']['hollywool_shade_oklab'])],
        ];
    };
    $lf2 = $makeService($connLf, null, $loaderLf, $repoLf, $poolLf)->refresh(true);
    $lf2Item = null;
    foreach ($lf2['items'] as $lfit) {
        if (($lfit['recipe_key'] ?? '') === $goodKey) {
            $lf2Item = $lfit;
        }
    }
    $check(\count($repoLf->updates) === 1 && ($repoLf->updates[0]['id'] ?? '') === $shadeNew, 'after a failed dry-run load, --apply measures the recovered photo and writes');
    $check(($lf2Item['added'] ?? null) === [$shadeNew], 'the shade joins the recipe after the storage recovers');
}
