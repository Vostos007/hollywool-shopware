<?php declare(strict_types=1);

/**
 * Group A of the KitShadeRefresher self-test, run by KitShadeRefresherSelfTest.php
 * with --group=a: sections 1-19 - the apply/append contract and its write boundary,
 * idempotency, dry runs, source guards, the colour-decision holds (no_colour,
 * needs_review, already_set, no_photo), measurement writes, the 20-shade write
 * budget and the held-cache run pair - plus section 33, the role source guard of
 * PR #2423 (a saved role that diverged from its draft is never extended), driven
 * through KitShadeRefreshTaskHandler::run() for the scheduled background path -
 * and sections 34-36, the review rework of #2423: the fresh custom fields read
 * blocking inside the append transaction (33f, the stub serves the fresh draft only
 * to a FOR UPDATE read), a parent replaced by an explicit leaf list mid-flight
 * inserts nothing (34), and a parent source without candidates no longer blocks the
 * role while one with candidates blocks only its own candidates - the represented
 * parent's shade is still appended, the skip counted once per run (35, 36).
 *
 * Included by the runner after its shared boot; not a standalone script.
 */

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\KnittingKits\ScheduledTask\KitShadeRefreshTaskHandler;
    use Hollywool\KnittingKits\Kit\ShadeImageLoader;
    use Psr\Cache\ArrayCachePool;
    use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

    // 1. Apply: the new child of the yarn parent is appended; the broken recipe (first in
    // the list) does not stop the good one.
    $conn = $buildConn();
    $logger = new RecordingLogger();
    $svc = $makeService($conn, $logger);
    $result = $svc->refresh(true);

    $check(\count($result['items']) === 1, 'apply reports exactly one item');
    $item = $result['items'][0] ?? [];
    $check(
        ($item['recipe_key'] ?? '') === $goodKey
        && ($item['pattern_key'] ?? '') === 'sweater'
        && ($item['role'] ?? '') === 'main'
        && ($item['added'] ?? null) === [$shadeNew],
        'report item {recipe_key, pattern_key, role, added} lists the new shade',
    );
    $check(
        \count($result['errors']) === 1
        && ($result['errors'][0]['recipe_key'] ?? '') === 'broken:s'
        && str_contains((string) ($result['errors'][0]['error'] ?? ''), 'boom'),
        'a failing recipe is reported, not fatal',
    );
    $check(\count($logger->warnings) === 1, 'the failing recipe is logged as one warning');
    $check($conn->transactionalCalls === 1, 'one transaction per recipe with additions');
    $check(\count($conn->statements) === 2, 'apply writes exactly the option INSERT and the revision UPDATE');
    $check(($result['stats'] ?? null) === [
        'recipes' => 2,
        'recipes_without_yarn_roles' => 0,
        'recipes_without_custom_fields' => 0,
        'roles_not_matching_source' => 0,
        'role_source_mismatch' => 0,
        'roles_curated_only' => 1,
        'roles_parent_sourced' => 1,
        'measured' => 0,
        'measure_held' => 0,
        'measure_cached' => 0,
        'measure_deferred' => 0,
        'line_calibrated' => 0,
        'line_mismatch' => 0,
        'line_uncalibrated' => 0,
    ], 'stats count the parent-sourced main role and the curated contrast role');

    $insert = $conn->statements[0] ?? ['sql' => '', 'params' => []];
    $check(str_contains((string) $insert['sql'], 'INSERT INTO hollywool_kit_recipe_role_option'), 'the new shade is appended with an option INSERT');
    $check(!str_contains((string) $insert['sql'], 'ON DUPLICATE'), 'the INSERT never overwrites an existing row (no ON DUPLICATE KEY)');
    $check(($insert['params']['role'] ?? '') === $mainRoleId, 'the INSERT targets the yarn role');
    $check(($insert['params']['product'] ?? '') === $shadeNew, 'the INSERT targets the new shade variant');
    $check(
        str_contains(preg_replace('/\s+/', ' ', (string) $insert['sql']), 'UNHEX(:product), NULL, NULL, 0)'),
        'yarn option INSERT leaves needle columns NULL like add-option',
    );

    $update = $conn->statements[1] ?? ['sql' => '', 'params' => []];
    $check(
        str_contains((string) $update['sql'], 'UPDATE hollywool_kit_recipe SET revision = revision + 1, updated_at = UTC_TIMESTAMP(3)'),
        'revision is bumped once per recipe',
    );
    $check(($update['params']['id'] ?? '') === $goodRecipeId, 'the revision bump targets the locked recipe');

    $lockIdx = null;
    $insertIdx = null;
    $revisionIdx = null;
    foreach ($conn->log as $i => $entry) {
        $sql = (string) $entry['sql'];
        if ($lockIdx === null && str_contains($sql, 'FOR UPDATE')) {
            $lockIdx = $i;
        }
        if ($insertIdx === null && $entry['kind'] === 'stmt' && str_contains($sql, 'INSERT INTO hollywool_kit_recipe_role_option')) {
            $insertIdx = $i;
        }
        if ($revisionIdx === null && $entry['kind'] === 'stmt' && str_contains($sql, 'UPDATE hollywool_kit_recipe SET revision')) {
            $revisionIdx = $i;
        }
    }
    $check($lockIdx !== null && $insertIdx !== null && $lockIdx < $insertIdx, 'the recipe row is locked FOR UPDATE before any INSERT');
    $check($insertIdx !== null && $revisionIdx !== null && $insertIdx < $revisionIdx, 'the revision bump follows the option INSERTs');

    $check(($conn->revisionByRecipe[$goodRecipeId] ?? 0) === 1, 'revision grew by exactly 1');
    $check($conn->optionsByRole[$mainRoleId] === [$shadeExisting, $shadeNew], 'the new shade is now an option of the yarn role');

    $statementsJson = json_encode($conn->statements) ?: '';
    $check(!str_contains($statementsJson, $shadeDelisted), 'a delisted (inactive) shade child is not appended');
    $check(!str_contains($statementsJson, $curatedLeaf), 'a curated leaf source is not extended');
    $check(!str_contains($statementsJson, $needleVariant), 'the needle variant is not touched');
    $check(!str_contains($statementsJson, $contrastRoleId), 'the curated role row is never written');
    $check(!str_contains($statementsJson, $needleRoleId), 'the needle role row is never written');

    $allSql = implode("\n", array_column($conn->statements, 'sql'));
    $check(!str_contains($allSql, 'DELETE'), 'append-only: no DELETE is issued');
    $updateStmts = array_values(array_filter(
        $conn->statements,
        static fn (array $st): bool => str_starts_with(trim((string) $st['sql']), 'UPDATE'),
    ));
    $check(
        \count($updateStmts) === 1 && !str_contains((string) $updateStmts[0]['sql'], 'active'),
        'the only UPDATE statement is the revision bump, never active',
    );
    $check(!str_contains($allSql, 'UPDATE hollywool_kit_recipe_role_option'), 'no option row is updated or deactivated');

    $listingSql = (string) ($conn->log[0]['sql'] ?? '');
    $check(
        str_contains($listingSql, 'FROM hollywool_kit_recipe') && !str_contains($listingSql, 'role') && !str_contains($listingSql, 'active'),
        'drafts and published recipes are both listed (no active filter in the listing SQL)',
    );
    $rolesSql = null;
    foreach ($conn->log as $entry) {
        if (str_contains((string) $entry['sql'], 'FROM hollywool_kit_recipe_role')) {
            $rolesSql = (string) $entry['sql'];
            break;
        }
    }
    $check($rolesSql !== null && str_contains($rolesSql, "kind = 'yarn'"), 'only yarn roles are selected');

    // 2. Idempotency: a repeated apply run writes nothing and bumps no revision.
    $conn->rolesQueryFailureFor = null;
    $second = $svc->refresh(true);
    $check($second['items'] === [] && $second['errors'] === [], 'a repeated apply run reports nothing');
    $check($conn->transactionalCalls === 1, 'a repeated apply run opens no transaction');
    $check(\count($conn->statements) === 2, 'a repeated apply run writes nothing');
    $check(($conn->revisionByRecipe[$goodRecipeId] ?? 0) === 1, 'revision does not grow on a repeated run');

    // 3. Dry run (default): reports what would be added, writes nothing.
    $connDry = $buildConn();
    $dry = $makeService($connDry)->refresh(false);
    $check(
        \count($dry['items']) === 1
        && ($dry['items'][0]['role'] ?? '') === 'main'
        && ($dry['items'][0]['added'] ?? null) === [$shadeNew],
        'dry run reports the shade that would be added',
    );
    $check($connDry->statements === [], 'dry run issues no INSERT or UPDATE');
    $check($connDry->transactionalCalls === 0, 'dry run opens no transaction');
    $check(!str_contains(json_encode($connDry->log) ?: '', '"kind":"stmt"'), 'dry run writes nothing at all');
    $check(\count($dry['items']) === 1 && ($dry['items'][0]['role'] ?? '') !== 'contrast', 'dry run does not extend the curated role');

    // 4. Pattern-key filter: pushed down to the listing, no match touches nothing.
    $connPat = $buildConn();
    $pat = $makeService($connPat)->refresh(false, 'sweater');
    $check(\count($pat['items']) === 1 && $pat['errors'] === [], 'pattern-key filter keeps the matching pattern');
    $connNope = $buildConn();
    $nope = $makeService($connNope)->refresh(false, 'nope');
    $check($nope['items'] === [] && $nope['errors'] === [], 'a pattern key with no match refreshes nothing');
    $check(
        \count($connNope->log) === 1 && str_contains((string) ($connNope->log[0]['sql'] ?? ''), 'WHERE pattern_key = :pattern'),
        'the pattern filter is pushed down to the listing SQL',
    );

    // 5. A new shade without a try-on colour (no colour code, no measured OKLab) is held
    // back: nothing inserted, no revision bump, reported under no_colour. A colour code
    // alone is enough.
    $ru = str_repeat('e', 32);
    $connNoCol = $buildConn();
    $connNoCol->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $noCol = $makeService($connNoCol)->refresh(true);
    $inserts = array_filter($connNoCol->log, static fn (array $e): bool => $e['kind'] === 'stmt');
    $check($inserts === [], 'a shade without a try-on colour is not inserted and bumps no revision');
    $check(
        \count($noCol['items']) === 1 && ($noCol['items'][0]['added'] ?? null) === []
            && ($noCol['items'][0]['no_colour'] ?? null) === [$shadeNew],
        'the held shade is reported under no_colour',
    );
    // A translation without the OKLab key falls back to the system language (Shopware merges
    // customFields by key): the page can colour it, so the shade goes in.
    $connLang = $buildConn();
    $connLang->translationsByVariant = [$shadeNew => [
        ['lang' => $sys, 'shade_oklab' => '[0.62, 0.01, 0.03]'],
        ['lang' => $ru, 'shade_oklab' => null],
    ]];
    $check(($makeService($connLang)->refresh(true)['items'][0]['added'] ?? null) === [$shadeNew], 'a translation without the OKLab key falls back and lets the shade in');
    // A translation that carries the key with a broken value hides the colour there: held.
    $connBroken = $buildConn();
    $connBroken->translationsByVariant = [$shadeNew => [
        ['lang' => $sys, 'shade_oklab' => '[0.62, 0.01, 0.03]'],
        ['lang' => $ru, 'shade_oklab' => '[7, 7, 7]'],
    ]];
    $check(($makeService($connBroken)->refresh(true)['items'][0]['no_colour'] ?? null) === [$shadeNew], 'a translation with a broken OKLab value holds the shade');
    // Colour codes: every option coloured -> in; one option without -> held.
    $connHex = $buildConn();
    $connHex->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connHex->optionHexByVariant = [$shadeNew => [['color_hex' => '#A0522D'], ['color_hex' => '#112233']]];
    $check(($makeService($connHex)->refresh(true)['items'][0]['added'] ?? null) === [$shadeNew], 'every option with a colour code lets the shade in');
    $connHex2 = $buildConn();
    $connHex2->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connHex2->optionHexByVariant = [$shadeNew => [['color_hex' => null], ['color_hex' => '#A0522D']]];
    $check(($makeService($connHex2)->refresh(true)['items'][0]['no_colour'] ?? null) === [$shadeNew], 'an option without a colour code (may be first): held');

    // 6. A source that sync would refuse (one bad id next to a good parent) refreshes nothing.
    $connBad = $buildConn();
    // Codex 18.12: an explicit list [valid parent, 'not-a-uuid'] — sync refuses it, so must we.
    $badFields = $customFields;
    $sizes = json_decode((string) $badFields['hollywool_kit_sizes_json'], true);
    foreach ($sizes[0]['roles'] as &$r) {
        if ($r['role_key'] === 'main') {
            $r['option_product_ids'] = [$yarnParent, 'not-a-uuid'];
        }
    }
    unset($r);
    $badFields['hollywool_kit_sizes_json'] = json_encode($sizes);
    $connBad->customFieldsByProduct = [$patternProduct => (string) json_encode($badFields)];
    $bad = $makeService($connBad)->refresh(true);
    $check(array_filter($connBad->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'a source with parse problems writes nothing');

    // 6b. A parse problem in a NEIGHBOUR role (contrast) blocks the whole recipe, like sync.
    $connNb = $buildConn();
    $nbFields = $customFields;
    $nbSizes = json_decode((string) $nbFields['hollywool_kit_sizes_json'], true);
    foreach ($nbSizes[0]['roles'] as &$r) {
        if ($r['role_key'] === 'contrast') {
            $r['option_product_ids'] = ['not-a-uuid'];
        }
    }
    unset($r);
    $nbFields['hollywool_kit_sizes_json'] = json_encode($nbSizes);
    $connNb->customFieldsByProduct = [$patternProduct => (string) json_encode($nbFields)];
    $makeService($connNb)->refresh(true);
    $check(array_filter($connNb->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'a parse problem in a neighbour role writes nothing to the recipe');

    // 6c. Codex round 3: two roles with key `main` (sync: duplicate_role_key, blocked) -> nothing.
    $noWrite = static fn (Connection $c): bool => array_filter($c->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [];
    $connDup = $buildConn();
    $dupFields = $customFields;
    $dupSizes = json_decode((string) $dupFields['hollywool_kit_sizes_json'], true);
    // The second `main` points at another parent with an active, coloured shade that is
    // missing from the role: without the duplicate check this shade would be inserted.
    $dupParent = str_repeat('0', 32);
    $dupShade = str_repeat('6', 32);
    $dupSizes[0]['roles'][] = ['role_key' => 'main', 'kind' => 'yarn', 'quantity' => 1, 'option_product_ids' => [$dupParent]];
    $dupFields['hollywool_kit_sizes_json'] = json_encode($dupSizes);
    $connDup->customFieldsByProduct = [$patternProduct => (string) json_encode($dupFields)];
    $connDup->productsById[$dupParent] = ['id' => $dupParent, 'active' => 1, 'child_count' => 1, 'parent_active' => null];
    $connDup->childrenRowsByParent[$dupParent] = [['id' => $dupShade, 'active' => 1]];
    $connDup->optionsByRole[$mainRoleId] = [$shadeExisting, $shadeNew];
    $makeService($connDup)->refresh(true);
    $dupResult = $makeService($connDup)->refresh(false);
    $check($noWrite($connDup), 'a duplicated role key (sync would block) writes nothing');
    $check(($dupResult['stats']['roles_not_matching_source'] ?? 0) === 2, 'a blocked source is counted, not silent');
    // 6d. Custom fields now describe another PDF: compile yields another recipe_key -> nothing.
    $connPdf = $buildConn();
    $pdfFields = $customFields;
    $pdfFields['hollywool_kit_source_pdf_sha256'] = str_repeat('6', 64);
    $connPdf->customFieldsByProduct = [$patternProduct => (string) json_encode($pdfFields)];
    $makeService($connPdf)->refresh(true);
    $check($noWrite($connPdf), 'custom fields of another PDF do not feed this recipe');
    // 6e. Pattern product inactive (sync: pattern_product_inactive) -> nothing.
    $connOff = $buildConn();
    $connOff->patternActive = false;
    $makeService($connOff)->refresh(true);
    $check($noWrite($connOff), 'an inactive pattern product writes nothing');

    // 7. The service re-reads custom fields every run (no stale cache across runs).
    $connCache = $buildConn();
    $svcCache = $makeService($connCache);
    $svcCache->refresh(false);
    $connCache->customFieldsByProduct = [$patternProduct => (string) json_encode(['hollywool_kit_sizes_json' => '[]'])];
    $check($svcCache->refresh(false)['items'] === [], 'a second run on the same service sees the removed binding');

    // 8. Re-read under the lock: a concurrent writer that appended the shade first wins.
    $connRace = $buildConn();
    $connRace->beforeTransaction = static function (Connection $c) use ($mainRoleId, $shadeNew): void {
        $c->optionsByRole[$mainRoleId][] = $shadeNew;
    };
    $race = $makeService($connRace)->refresh(true);
    $check(array_filter($connRace->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'a shade appended concurrently is not inserted again and bumps no revision');

    // 9. A held shade with a publishable measurement (chroma, coverage, high, no review)
    // is written through the DAL and joins the role in the same run.

    $connGood = $buildConn();
    $connGood->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connGood->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connGood->lineSiblingsByParent = $siblingsOk;
    $loaderGood = new ShadeImageLoader();
    $loaderGood->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderGood, $siblingsOk);
    $repoGood = new EntityRepository();
    $repoGood->onUpdate = static function (array $payload) use ($connGood, $shadeNew, $sys): void {
        // The DAL write lands in product_translation, so the re-check sees the value.
        $connGood->translationsByVariant[$shadeNew] = [
            ['lang' => $sys, 'shade_oklab' => (string) json_encode($payload['customFields']['hollywool_shade_oklab'])],
        ];
    };
    $good = $makeService($connGood, null, $loaderGood, $repoGood)->refresh(true);
    $goodItem = $good['items'][0] ?? [];
    $check(($goodItem['added'] ?? null) === [$shadeNew], 'a publishable measurement adds the shade in the same run');
    $check(($goodItem['no_colour'] ?? null) === [] && ($goodItem['held'] ?? []) === [], 'the measured shade is not held any more');
    $check(($goodItem['measured'][$shadeNew] ?? null) === $expectedOklab, 'the report carries the measured oklab (4 decimals)');
    $check(\count($repoGood->updates) === 1, 'exactly one DAL update is issued for the shade');
    $check(($repoGood->updates[0]['id'] ?? '') === $shadeNew, 'the DAL update targets the shade variant (32-char hex id, as the DAL expects)');
    $check(($repoGood->updates[0]['customFields']['hollywool_shade_oklab'] ?? null) === $expectedOklab, 'the DAL update writes hollywool_shade_oklab');
    $check(($good['stats']['measured'] ?? null) === 1 && ($good['stats']['measure_held'] ?? null) === 0, 'stats count the measurement');
    $check(($good['stats']['line_calibrated'] ?? null) === 1, 'stats count the calibrated line');
    $check($connGood->optionsByRole[$mainRoleId] === [$shadeExisting, $shadeNew], 'the measured shade is an option of the role');
    $check(($connGood->revisionByRecipe[$goodRecipeId] ?? 0) === 1, 'the revision is bumped once for the append');
    $check(
        $loaderGood->loaded === ['media/aa/sib-00.jpg', 'media/aa/sib-01.jpg', 'media/aa/sib-02.jpg', 'media/aa/good.jpg'],
        'the loader reads the calibration brothers first, then the cover media path',
    );

    // 10. needs_review: the shade is held, nothing is written.
    $connReview = $buildConn();
    $connReview->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connReview->coverByVariant = [$shadeNew => 'media/aa/review.jpg'];
    $connReview->lineSiblingsByParent = $siblingsOk;
    $loaderReview = new ShadeImageLoader();
    $loaderReview->byPath = ['media/aa/review.jpg' => [200, 200, $reviewRgb]];
    $loadSiblings($loaderReview, $siblingsOk);
    $repoReview = new EntityRepository();
    $review = $makeService($connReview, null, $loaderReview, $repoReview)->refresh(true);
    $reviewItem = $review['items'][0] ?? [];
    $check(($reviewItem['added'] ?? null) === [] && ($reviewItem['no_colour'] ?? null) === [$shadeNew], 'a needs_review measurement holds the shade');
    $check(($reviewItem['held'][$shadeNew] ?? null) === 'needs_review', 'the hold reason is needs_review');
    $check($repoReview->updates === [], 'no DAL write for a needs_review measurement');
    $check(($review['stats']['measured'] ?? null) === 0 && ($review['stats']['measure_held'] ?? null) === 1, 'stats count the held measurement');
    $check(($review['stats']['line_calibrated'] ?? null) === 1, 'a needs_review shade still passes its line gate');

    // 11. A value in any translation is never overwritten.
    $connSet = $buildConn();
    $connSet->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => '[7, 7, 7]']]];
    $connSet->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $loaderSet = new ShadeImageLoader();
    $loaderSet->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $repoSet = new EntityRepository();
    $set = $makeService($connSet, null, $loaderSet, $repoSet)->refresh(true);
    $setItem = $set['items'][0] ?? [];
    $check(($setItem['held'][$shadeNew] ?? null) === 'already_set', 'a translation that carries the value holds the shade');
    $check($repoSet->updates === [], 'an existing value is never overwritten');
    $check($loaderSet->loaded === [], 'an already-set shade is not even loaded');
    // A usable value in a non-system language only: still never overwritten.
    $connRu = $buildConn();
    $connRu->translationsByVariant = [$shadeNew => [
        ['lang' => $sys, 'shade_oklab' => null],
        ['lang' => $ru, 'shade_oklab' => '[0.62, 0.01, 0.03]'],
    ]];
    $connRu->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $repoRu = new EntityRepository();
    $ruResult = $makeService($connRu, null, $loaderSet, $repoRu)->refresh(true);
    $check(($ruResult['items'][0]['held'][$shadeNew] ?? null) === 'already_set', 'a value in a non-system translation is never overwritten either');
    $check($repoRu->updates === [], 'no DAL write when a translation already carries the key');

    // 12. A variant without its own cover is never measured (the parent's cover is not
    // the shade's colour).
    $connNoPhoto = $buildConn();
    $connNoPhoto->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $loaderNoPhoto = new ShadeImageLoader();
    $loaderNoPhoto->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $repoNoPhoto = new EntityRepository();
    $noPhoto = $makeService($connNoPhoto, null, $loaderNoPhoto, $repoNoPhoto)->refresh(true);
    $noPhotoItem = $noPhoto['items'][0] ?? [];
    $check(($noPhotoItem['held'][$shadeNew] ?? null) === 'no_photo', 'a variant without its own cover is held as no_photo');
    $check($loaderNoPhoto->loaded === [], 'a coverless variant is not loaded');
    $check($repoNoPhoto->updates === [], 'a coverless variant is not written');

    // 13. Dry run: measures and reports "would write", writes nothing.
    $connDryMeasure = $buildConn();
    $connDryMeasure->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connDryMeasure->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connDryMeasure->lineSiblingsByParent = $siblingsOk;
    $loaderDry = new ShadeImageLoader();
    $loaderDry->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderDry, $siblingsOk);
    $repoDry = new EntityRepository();
    $dryMeasure = $makeService($connDryMeasure, null, $loaderDry, $repoDry)->refresh(false);
    $dryItem = $dryMeasure['items'][0] ?? [];
    $check(($dryItem['added'] ?? null) === [] && ($dryItem['no_colour'] ?? null) === [$shadeNew], 'a dry run does not add the measured shade');
    $check(($dryItem['measured'][$shadeNew] ?? null) === $expectedOklab, 'a dry run reports the oklab it would write');
    $check(($dryItem['held'] ?? []) === [], 'a would-write shade has no hold reason');
    $check($repoDry->updates === [], 'a dry run issues no DAL write');
    $check(array_filter($connDryMeasure->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'a dry run writes nothing at all');
    $check(
        $loaderDry->loaded === ['media/aa/sib-00.jpg', 'media/aa/sib-01.jpg', 'media/aa/sib-02.jpg', 'media/aa/good.jpg'],
        'a dry run still calibrates the line and measures the photo',
    );

    // 14. The measure budget: at most 20 measurements per run, the rest defer.
    $manyParent = str_repeat('c0', 16);
    $kids = [];
    for ($i = 0; $i < 21; ++$i) {
        $kids[] = bin2hex(pack('n', $i) . str_repeat("\xab", 14));
    }
    $manyFields = $customFields;
    $manySizes = json_decode((string) $manyFields['hollywool_kit_sizes_json'], true);
    foreach ($manySizes[0]['roles'] as &$mr) {
        if ($mr['role_key'] === 'main') {
            $mr['option_product_ids'] = [$manyParent];
        }
    }
    unset($mr);
    $manyFields['hollywool_kit_sizes_json'] = json_encode($manySizes);
    $connMany = $buildConn();
    $connMany->customFieldsByProduct = [$patternProduct => (string) json_encode($manyFields)];
    $connMany->productsById[$manyParent] = ['id' => $manyParent, 'active' => 1, 'child_count' => 21, 'parent_active' => null];
    $connMany->childrenRowsByParent[$manyParent] = array_map(
        static fn (string $kid): array => ['id' => $kid, 'active' => 1],
        $kids,
    );
    // The saved role still points at this line (PR #2423): one inactive child of the
    // parent among the options proves the role belongs to it - the delisted shade of
    // an earlier publish - while the 21 active children stay the missing shades.
    $manyExisting = bin2hex(str_repeat("\xb2", 16));
    $connMany->childrenRowsByParent[$manyParent][] = ['id' => $manyExisting, 'active' => 0];
    $connMany->optionsByRole[$mainRoleId] = [$manyExisting];
    foreach ($kids as $kid) {
        $connMany->translationsByVariant[$kid] = [['lang' => $sys, 'shade_oklab' => null]];
        $connMany->coverByVariant[$kid] = 'media/aa/kid.jpg';
    }
    $loaderMany = new ShadeImageLoader();
    $loaderMany->byPath = ['media/aa/kid.jpg' => [200, 200, $goodRgb]];
    $siblingsMany = $lineSiblings($manyParent, [0.0, 0.0, 0.0]);
    $connMany->lineSiblingsByParent = $siblingsMany;
    $loadSiblings($loaderMany, $siblingsMany);
    $repoMany = new EntityRepository();
    $repoMany->onUpdate = static function (array $payload) use ($connMany, $sys): void {
        $pid = (string) $payload['id'];
        $connMany->translationsByVariant[$pid] = [
            ['lang' => $sys, 'shade_oklab' => (string) json_encode($payload['customFields']['hollywool_shade_oklab'])],
        ];
    };
    $many = $makeService($connMany, null, $loaderMany, $repoMany)->refresh(true);
    $manyItem = $many['items'][0] ?? [];
    $check(\count($repoMany->updates) === 20, 'at most 20 shades are written per run');
    $check(\count($loaderMany->loaded) === 23, 'the three calibration brothers plus at most 20 shade photos are loaded per run');
    $check(\count($manyItem['measured'] ?? []) === 20, 'the report carries 20 measurements');
    $check(($many['stats']['measured'] ?? null) === 20, 'stats count 20 measurements');
    $check(($many['stats']['measure_deferred'] ?? null) === 1, 'the 21st shade defers to the next run');
    $check(($many['stats']['line_calibrated'] ?? null) === 20, 'each written shade passed its calibrated line');
    $check(\count($manyItem['added'] ?? []) === 20, 'the 20 measured shades join the role');
    $check(($manyItem['no_colour'] ?? null) === [$kids[20]], 'only the deferred shade stays without colour');
    $check(($manyItem['held'][$kids[20]] ?? null) === 'deferred', 'the deferred shade is held as deferred');

    // 15. verifyColours: read-only re-measurement of shades that already carry a value.
    $connVerify = $buildConn();
    $connVerify->verifyRows = [
        ['pid' => $shadeExisting, 'saved' => (string) json_encode($expectedOklab), 'parent' => $yarnParent],
        ['pid' => $curatedLeaf, 'saved' => '[0.62, 0.01, 0.03]', 'parent' => null],
    ];
    $connVerify->coverByVariant = [$shadeExisting => 'media/aa/good.jpg'];
    $loaderVerify = new ShadeImageLoader();
    $loaderVerify->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $verify = $makeService($connVerify, null, $loaderVerify, new EntityRepository())->verifyColours(5);
    $verifyRows = $verify['rows'] ?? [];
    $check(\count($verifyRows) === 2, 'verifyColours reports one row per stored shade');
    $check(($verifyRows[0]['id'] ?? '') === $shadeExisting && ($verifyRows[0]['measured'] ?? null) !== null, 'the first row is re-measured');
    $check(\is_float($verifyRows[0]['delta_ok'] ?? null) && ($verifyRows[0]['delta_ok'] ?? 99.0) < 1.0, 'a re-measurement of the same photo is close to the stored value');
    $check(($verifyRows[0]['needs_review'] ?? null) === false, 'the re-measured row carries needs_review');
    $check(
        \is_float($verifyRows[0]['coverage'] ?? null)
        && \is_float($verifyRows[0]['tint'] ?? null)
        && \is_float($verifyRows[0]['dark_share'] ?? null)
        && ($verifyRows[0]['auto_ok'] ?? null) === true,
        'the re-measured row carries coverage, tint, dark_share and auto_ok',
    );
    $check(($verifyRows[1]['reason'] ?? null) === 'no_photo', 'a shade without a cover reports no_photo');
    $check(
        \array_key_exists('coverage', $verifyRows[1]) && $verifyRows[1]['coverage'] === null
        && \array_key_exists('tint', $verifyRows[1]) && $verifyRows[1]['tint'] === null
        && \array_key_exists('dark_share', $verifyRows[1]) && $verifyRows[1]['dark_share'] === null
        && \array_key_exists('auto_ok', $verifyRows[1]) && $verifyRows[1]['auto_ok'] === null,
        'an unmeasured row keeps coverage, tint, dark_share and auto_ok null',
    );
    $check(\is_array($verify['summary'] ?? null)
        && ($verify['summary']['count'] ?? 0) === 2
        && ($verify['summary']['with_delta'] ?? 0) === 1
        && ($verify['summary']['needs_review'] ?? 0) === 0
        && ($verify['summary']['auto_ok'] ?? null) === 1, 'the summary counts rows, deltas, reviews and auto_ok');
    $check(($verify['summary']['median_delta_ok'] ?? null) === ($verify['summary']['max_delta_ok'] ?? null), 'the median and max delta are reported');
    $verifyLines = $verify['summary']['lines'] ?? [];
    $check(\is_array($verifyLines) && \array_keys($verifyLines) === ['', $yarnParent], 'the verify summary breaks the deltas down by line (parent), in a stable order');
    $check(
        ($verifyLines[$yarnParent]['count'] ?? 0) === 1
        && ($verifyLines[$yarnParent]['median_delta_ok'] ?? 99.0) < 1.0
        && ($verifyLines[$yarnParent]['max_delta_ok'] ?? 99.0) < 1.0,
        'a line reports its count, median and max delta_ok',
    );
    $check(
        \is_array($verifyLines[''] ?? null)
        && ($verifyLines['']['count'] ?? -1) === 0
        && $verifyLines['']['median_delta_ok'] === null
        && $verifyLines['']['max_delta_ok'] === null,
        'a line without measurable rows reports zero deltas',
    );
    $check(array_filter($connVerify->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'verifyColours writes nothing');
    $verifyEntry = null;
    foreach ($connVerify->log as $entry) {
        if (str_contains((string) $entry['sql'], 't.saved')) {
            $verifyEntry = $entry;

            break;
        }
    }
    $check(
        $verifyEntry !== null && preg_match('/LIMIT\s+5\z/', (string) $verifyEntry['sql']) === 1,
        'the verify-colours LIMIT is an integer literal in the SQL (DBAL would bind a string)',
    );
    $check(
        $verifyEntry !== null && !\array_key_exists('lim', $verifyEntry['params']),
        'the verify-colours listing binds no :lim parameter',
    );

    // 16. Review round 1, hex id: the DAL update carries the variant id as 32 lowercase
    // hex chars. The stub repository fails loudly on a binary id (the serializer would
    // refuse it in the real DAL), so this is the negative control for that contract.
    $check(
        \count($repoGood->updates) > 0 && preg_match('/^[0-9a-f]{32}\z/', (string) $repoGood->updates[0]['id']) === 1,
        'the DAL update id is 32 lowercase hex chars',
    );

    // 17. Review round 1 + 2, locked write: a value that appears while the photo is
    // being measured wins. The re-read under the product row lock (the same transaction
    // as the DAL update) is a BLOCKING read of the translations: the stub serves the
    // pre-transaction snapshot to plain reads (InnoDB consistent reads), so only
    // FOR UPDATE sees the concurrent value - a plain read would write over it.
    $connLock = $buildConn();
    $connLock->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connLock->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connLock->lineSiblingsByParent = $siblingsOk;
    $loaderLock = new ShadeImageLoader();
    $loaderLock->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderLock, $siblingsOk);
    $repoLock = new EntityRepository();
    $connLock->beforeTransaction = static function (Connection $c) use ($connLock, $shadeNew, $sys): void {
        // A human saves a value after the early check, while the photo is measured.
        $connLock->translationsByVariant[$shadeNew] = [
            ['lang' => $sys, 'shade_oklab' => '[0.5, 0.2, 0.1]'],
        ];
    };
    $lock = $makeService($connLock, null, $loaderLock, $repoLock)->refresh(true);
    $lockItem = $lock['items'][0] ?? [];
    $check($repoLock->updates === [], 'a value that appeared under the lock is never overwritten');
    $check(($lockItem['held'][$shadeNew] ?? null) === 'already_set', 'the concurrent value holds the shade as already_set');
    $check(\count($loaderLock->loaded) === 4, 'the line and the photo were measured before the conflict was seen');
    $check(\in_array($shadeNew, $connLock->productLocks, true), 'the product row was locked FOR UPDATE before the write decision');
    $lockingTranslationReads = array_filter(
        $connLock->log,
        static fn (array $e): bool => $e['kind'] === 'select'
            && str_contains((string) $e['sql'], 'FROM product_translation')
            && str_contains((string) $e['sql'], 'FOR UPDATE'),
    );
    $check(\count($lockingTranslationReads) > 0, 'the translation check under the lock is a blocking read (FOR UPDATE), not a plain snapshot read');
    $check(array_filter($connLock->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'no option INSERT or revision bump for a shade held by the concurrent value');

    // 18. Review round 1, locked write: the product row vanished between listing and
    // write - write_failed, no DAL write, one warning.
    $connGone = $buildConn();
    $connGone->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connGone->coverByVariant = [$shadeNew => 'media/aa/good.jpg'];
    $connGone->lineSiblingsByParent = $siblingsOk;
    $connGone->productsMissingForUpdate = [$shadeNew];
    $loaderGone = new ShadeImageLoader();
    $loaderGone->byPath = ['media/aa/good.jpg' => [200, 200, $goodRgb]];
    $loadSiblings($loaderGone, $siblingsOk);
    $repoGone = new EntityRepository();
    $loggerGone = new RecordingLogger();
    $gone = $makeService($connGone, $loggerGone, $loaderGone, $repoGone)->refresh(true);
    $check($repoGone->updates === [], 'a vanished product row writes nothing');
    $check(($gone['items'][0]['held'][$shadeNew] ?? null) === 'write_failed', 'a vanished product row holds the shade as write_failed');
    $check(
        \count(array_filter(
            $loggerGone->warnings,
            static fn (string $w): bool => str_contains($w, 'kit shade colour write failed'),
        )) === 1,
        'the vanished product row is logged as one write-failed warning',
    );

    // 19. Review round 1, held cache + the 40-measure budget: 37 needs_review shades plus
    // 3 calibration brothers eat the whole budget (40 = shades + calibration) on the first
    // run; the second run finds the held shades in cache.object, spends no budget on them,
    // and writes the one eligible shade (its line recalibrated: no cross-run verdict
    // cache). A new photo for a cached shade is measured again.
    $manyParent2 = str_repeat('c1', 16);
    $kids2 = [];
    for ($i = 0; $i < 38; ++$i) {
        $kids2[] = bin2hex(pack('n', $i) . str_repeat("\xcd", 14));
    }
    $manyFields2 = $customFields;
    $manySizes2 = json_decode((string) $manyFields2['hollywool_kit_sizes_json'], true);
    foreach ($manySizes2[0]['roles'] as &$mr2) {
        if ($mr2['role_key'] === 'main') {
            $mr2['option_product_ids'] = [$manyParent2];
        }
    }
    unset($mr2);
    $manyFields2['hollywool_kit_sizes_json'] = json_encode($manySizes2);
    $connHeld = $buildConn();
    $connHeld->customFieldsByProduct = [$patternProduct => (string) json_encode($manyFields2)];
    $connHeld->productsById[$manyParent2] = ['id' => $manyParent2, 'active' => 1, 'child_count' => 38, 'parent_active' => null];
    $connHeld->childrenRowsByParent[$manyParent2] = array_map(
        static fn (string $kid): array => ['id' => $kid, 'active' => 1],
        $kids2,
    );
    // PR #2423: the saved role belongs to this line via one inactive (delisted) child.
    $manyExisting2 = bin2hex(str_repeat("\xb3", 16));
    $connHeld->childrenRowsByParent[$manyParent2][] = ['id' => $manyExisting2, 'active' => 0];
    $connHeld->optionsByRole[$mainRoleId] = [$manyExisting2];
    $siblingsHeld = $lineSiblings($manyParent2, [0.0, 0.0, 0.0]);
    $connHeld->lineSiblingsByParent = $siblingsHeld;
    foreach ($kids2 as $i => $kid) {
        $connHeld->translationsByVariant[$kid] = [['lang' => $sys, 'shade_oklab' => null]];
        // 37 review-worthy photos first, the one eligible shade last (it defers on run 1:
        // 3 brothers + 37 review measures exhaust the 40-measure budget).
        $connHeld->coverByVariant[$kid] = $i < 37 ? 'media/aa/review.jpg' : 'media/aa/good.jpg';
    }
    $loaderHeld = new ShadeImageLoader();
    $loaderHeld->byPath = [
        'media/aa/review.jpg' => [200, 200, $reviewRgb],
        'media/aa/good.jpg' => [200, 200, $goodRgb],
    ];
    $loadSiblings($loaderHeld, $siblingsHeld);
    $repoHeld = new EntityRepository();
    $repoHeld->onUpdate = static function (array $payload) use ($connHeld, $sys): void {
        $pid = (string) $payload['id'];
        $connHeld->translationsByVariant[$pid] = [
            ['lang' => $sys, 'shade_oklab' => (string) json_encode($payload['customFields']['hollywool_shade_oklab'])],
        ];
    };
    $pool = new ArrayCachePool();
    $svcHeld = $makeService($connHeld, null, $loaderHeld, $repoHeld, $pool);

    $held1 = $svcHeld->refresh(true);
    $held1Item = $held1['items'][0] ?? [];
    $check(\count($repoHeld->updates) === 0, 'held run 1: needs_review shades are held, nothing is written');
    $check(\count($loaderHeld->loaded) === 40, 'held run 1: 3 brothers + 37 review photos exhaust the 40-measure budget (shades plus calibration)');
    $check(($held1['stats']['measured'] ?? null) === 0 && ($held1['stats']['measure_held'] ?? null) === 37, 'held run 1: 37 measurements, all held');
    $check(($held1['stats']['measure_deferred'] ?? null) === 1, 'held run 1: the eligible shade defers behind the budget');
    $check(($held1Item['held'][$kids2[37]] ?? null) === 'deferred', 'held run 1: the eligible shade is held as deferred');
    $check(\count($pool->storage) === 37, 'held run 1: the 37 held reasons are remembered in cache.object (no line verdict any more)');

    $held2 = $svcHeld->refresh(true);
    $held2Item = $held2['items'][0] ?? [];
    $check(\count($repoHeld->updates) === 1 && ($repoHeld->updates[0]['id'] ?? '') === $kids2[37], 'held run 2: the eligible shade is written');
    $check(\count($loaderHeld->loaded) === 44, 'held run 2: the line is recalibrated (3 brothers) and the one not-yet-measured photo is loaded');
    $check(($held2['stats']['measure_cached'] ?? null) === 37, 'held run 2: the 37 held shades come from the cache');
    $check(($held2['stats']['measured'] ?? null) === 1, 'held run 2: exactly one fresh measurement');
    $check(($held2Item['added'] ?? null) === [$kids2[37]], 'held run 2: the eligible shade joins the role');
    $check(($held2Item['held'][$kids2[0]] ?? null) === 'needs_review', 'held run 2: the cached reason is reported as the hold reason');
    $check(substr_count(implode(',', $loaderHeld->loaded), 'media/aa/sib-') === 6, 'held run 2: the line is recalibrated from scratch, its 3 brothers measured again');

    // A new photo (a different media path) for a cached shade is measured again.
    $connHeld->coverByVariant[$kids2[0]] = 'media/aa/review2.jpg';
    $loaderHeld->byPath['media/aa/review2.jpg'] = [200, 200, $reviewRgb];
    $held3 = $svcHeld->refresh(true);
    $check(($held3['stats']['measure_cached'] ?? null) === 36, 'held run 3: a new photo is measured again, the other 36 stay cached');
    $check(($held3['stats']['measure_held'] ?? null) === 1, 'held run 3: the re-measured needs_review shade is held fresh');
    $check(\count($loaderHeld->loaded) === 48, 'held run 3: the line recalibrates and only the new photo is measured');

    // Review round 4: a media replace at the SAME path (new uploaded_at, identical
    // path) is a different photo too — the hold keyed by the old photo's fingerprint
    // must not apply, the replaced photo is measured again.
    $connHeld->coverByVariant[$kids2[0]] = ['path' => 'media/aa/review2.jpg', 'uploaded_at' => '2026-12-09 09:00:00.000'];
    $held4 = $svcHeld->refresh(true);
    $check(($held4['stats']['measure_cached'] ?? null) === 36, 'held run 4: a media replace at the same path is measured again, the other 36 stay cached');
    $check(($held4['stats']['measure_held'] ?? null) === 1, 'held run 4: the replaced photo is held fresh from its own measurement');
    $check(\count($loaderHeld->loaded) === 52, 'held run 4: the line recalibrates and only the replaced photo is measured');
    $check(substr_count(implode(',', $loaderHeld->loaded), 'media/aa/review2.jpg') === 2, 'held run 4: the same path is loaded a second time for the new fingerprint');

    // 19b. Label-gate rules in refresher:
    // - white paper label (coverage 0.6-0.8, needs_review=true, auto_ok=true) writes the colour,
    //   even when the calibration brothers also carry white labels (calibrateLine uses auto_ok),
    //   and an unversioned old held cache key no longer blocks it;
    // - brown label inside mask (auto_ok=false via tint) is held with reason needs_review.
    $whiteRgb = $makeLabelScene('white_label');
    $brownRgb = $makeLabelScene('brown_label');
    $whiteMeasured = (new \Hollywool\KnittingKits\Kit\ShadeColourMeter())->measure(200, 200, $whiteRgb);
    $whiteOklab = array_map(static fn (float $v): float => round($v, 4) + 0.0, $whiteMeasured['oklab'] ?? [0.0, 0.0, 0.0]);
    $whiteSiblings = [
        $yarnParent => array_map(
            static fn (int $i): array => [
                'id' => bin2hex(pack('n', $i) . str_repeat("\xe2", 14)),
                'saved' => (string) json_encode($whiteOklab),
                'media_path' => 'media/aa/wsib-' . $i . '.jpg',
            ],
            [0, 1, 2],
        ),
    ];

    $connWhite = $buildConn();
    $connWhite->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connWhite->coverByVariant = [$shadeNew => 'media/aa/white.jpg'];
    $connWhite->lineSiblingsByParent = $whiteSiblings;
    $loaderWhite = new ShadeImageLoader();
    $loaderWhite->byPath = ['media/aa/white.jpg' => [200, 200, $whiteRgb]];
    foreach ($whiteSiblings[$yarnParent] as $ws) {
        $loaderWhite->byPath[$ws['media_path']] = [200, 200, $whiteRgb];
    }
    $repoWhite = new EntityRepository();
    $repoWhite->onUpdate = static function (array $payload) use ($connWhite, $shadeNew, $sys): void {
        $connWhite->translationsByVariant[$shadeNew] = [
            ['lang' => $sys, 'shade_oklab' => (string) json_encode($payload['customFields']['hollywool_shade_oklab'])],
        ];
    };
    $poolWhite = new ArrayCachePool();
    // Seed the old unversioned held cache key for this exact photo fingerprint.
    $oldFingerprint = "media/aa/white.jpg\n2026-12-01 10:00:00.000\n2026-12-01 10:00:00.000\n10240";
    $oldItem = $poolWhite->getItem('hw_shade_held_' . $shadeNew . '_' . sha1($oldFingerprint));
    $oldItem->set('needs_review');
    $poolWhite->save($oldItem);

    $whiteRun = $makeService($connWhite, null, $loaderWhite, $repoWhite, $poolWhite)->refresh(true);
    $whiteItem = $whiteRun['items'][0] ?? [];
    $check(\count($repoWhite->updates) === 1 && ($repoWhite->updates[0]['id'] ?? '') === $shadeNew, 'white label + old cache key: colour is written through DAL');
    $check(($whiteItem['added'] ?? null) === [$shadeNew], 'white label: shade joins the recipe in the same run');
    $check(($whiteItem['held'] ?? []) === [], 'white label: not held even when seeded under the old unversioned cache key');
    $check(($whiteRun['stats']['measure_cached'] ?? null) === 0 && ($whiteRun['stats']['measured'] ?? null) === 1, 'old cache key is ignored and white-label shade is measured');

    $connBrown = $buildConn();
    $connBrown->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connBrown->coverByVariant = [$shadeNew => 'media/aa/brown.jpg'];
    $connBrown->lineSiblingsByParent = $whiteSiblings;
    $loaderBrown = new ShadeImageLoader();
    $loaderBrown->byPath = ['media/aa/brown.jpg' => [200, 200, $brownRgb]];
    foreach ($whiteSiblings[$yarnParent] as $ws) {
        $loaderBrown->byPath[$ws['media_path']] = [200, 200, $whiteRgb];
    }
    $repoBrown = new EntityRepository();
    $brownRun = $makeService($connBrown, null, $loaderBrown, $repoBrown, new ArrayCachePool())->refresh(true);
    $brownItem = $brownRun['items'][0] ?? [];
    $check($repoBrown->updates === [], 'brown label: no DAL write');
    $check(($brownItem['added'] ?? null) === [] && ($brownItem['no_colour'] ?? null) === [$shadeNew], 'brown label: shade stays out of recipe');
    $check(($brownItem['held'][$shadeNew] ?? null) === 'needs_review', 'brown label: held with reason needs_review');

    // Third calibration brother carries a coloured label (auto_ok=false), even with a
    // stored value matching its measurement: calibrateLine excludes it, leaving only 2
    // accounted brothers -> line_uncalibrated, no write.
    $brownMeasured = (new \Hollywool\KnittingKits\Kit\ShadeColourMeter())->measure(200, 200, $brownRgb);
    $brownOklab = array_map(static fn (float $v): float => round($v, 4) + 0.0, $brownMeasured['oklab'] ?? [0.0, 0.0, 0.0]);
    $brownSiblings = [
        $yarnParent => [
            ['id' => bin2hex(pack('n', 0) . str_repeat("\xe3", 14)), 'saved' => (string) json_encode($whiteOklab), 'media_path' => 'media/aa/wsib-0.jpg'],
            ['id' => bin2hex(pack('n', 1) . str_repeat("\xe3", 14)), 'saved' => (string) json_encode($whiteOklab), 'media_path' => 'media/aa/wsib-1.jpg'],
            ['id' => bin2hex(pack('n', 2) . str_repeat("\xe3", 14)), 'saved' => (string) json_encode($brownOklab), 'media_path' => 'media/aa/bsib-2.jpg'],
        ],
    ];
    $connBrownSib = $buildConn();
    $connBrownSib->translationsByVariant = [$shadeNew => [['lang' => $sys, 'shade_oklab' => null]]];
    $connBrownSib->coverByVariant = [$shadeNew => 'media/aa/new-white.jpg'];
    $connBrownSib->lineSiblingsByParent = $brownSiblings;
    $loaderBrownSib = new ShadeImageLoader();
    $loaderBrownSib->byPath = [
        'media/aa/new-white.jpg' => [200, 200, $whiteRgb],
        'media/aa/wsib-0.jpg' => [200, 200, $whiteRgb],
        'media/aa/wsib-1.jpg' => [200, 200, $whiteRgb],
        'media/aa/bsib-2.jpg' => [200, 200, $brownRgb],
    ];
    $repoBrownSib = new EntityRepository();
    $brownSibRun = $makeService($connBrownSib, null, $loaderBrownSib, $repoBrownSib, new ArrayCachePool())->refresh(true);
    $brownSibItem = $brownSibRun['items'][0] ?? [];
    $check($repoBrownSib->updates === [], 'calibrateLine: brown-label 3rd brother leaves only 2 accounted -> no DAL write');
    $check(($brownSibItem['added'] ?? null) === [] && ($brownSibItem['no_colour'] ?? null) === [$shadeNew], 'calibrateLine: shade stays out of recipe when 3rd brother fails auto_ok');
    $check(($brownSibItem['held'][$shadeNew] ?? null) === 'line_uncalibrated', 'calibrateLine: 3rd brother failing auto_ok holds shade as line_uncalibrated');
    $check(($brownSibRun['stats']['line_uncalibrated'] ?? null) === 1, 'calibrateLine: stats count line_uncalibrated');

    // 33. PR #2423, the role source guard: the saved role must still describe the
    // compiled source before anything is measured or written. Published A x 3 (the
    // saved role sells 3 skeins, its options are children of A); the draft custom
    // fields now describe B x 5 - the recipe key is unchanged (pattern + sha + size,
    // the yarn and the skein count are not part of it), so without the guard the
    // shades of B would be appended to the published role that still sells 3 skeins
    // of A. The role is left completely untouched instead: no option, no colour, no
    // measurement, no revision - the divergence is counted and logged.
    $parentB = str_repeat('ab', 16);
    $shadeB = str_repeat('ac', 16);
    // Custom fields of the diverged draft: main yarn $yarn, main quantity $qty.
    $draftFields = static function (string $yarn, int $qty) use ($customFields): array {
        $fields = $customFields;
        $fields['hollywool_kit_main_yarn_product_id'] = $yarn;
        $sizes = json_decode((string) $fields['hollywool_kit_sizes_json'], true);
        foreach ($sizes[0]['roles'] as &$dr) {
            if ($dr['role_key'] === 'main') {
                $dr['quantity'] = $qty;
            }
        }
        unset($dr);
        $fields['hollywool_kit_sizes_json'] = json_encode($sizes);

        return $fields;
    };
    // The published state: the main role carries quantity 3, its options are A's
    // children; the custom fields describe the (diverged) draft.
    $guardConn = static function (string $fieldsJson) use ($buildConn, $patternProduct, $goodRecipeId): Connection {
        $conn = $buildConn();
        $conn->customFieldsByProduct = [$patternProduct => $fieldsJson];
        foreach ($conn->rolesByRecipe[$goodRecipeId] as &$gr) {
            if ($gr['role_key'] === 'main') {
                $gr['quantity'] = 3;
            }
        }
        unset($gr);

        return $conn;
    };
    $addYarnB = static function (Connection $conn) use ($parentB, $shadeB): void {
        $conn->productsById[$parentB] = ['id' => $parentB, 'active' => 1, 'child_count' => 1, 'parent_active' => null];
        $conn->childrenRowsByParent[$parentB] = [['id' => $shadeB, 'active' => 1]];
    };
    // The role_source_mismatch record of a logger (the broken-recipe fixture also warns).
    $mismatchRecord = static function (RecordingLogger $logger): ?array {
        $found = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => str_contains((string) $record['message'], 'role_source_mismatch'),
        ));

        return \count($found) === 1 ? $found[0] : null;
    };

    // 33a. Through KitShadeRefreshTaskHandler::run() (the scheduled background path,
    // apply=true): published A x 3, draft B x 5 -> zero options, zero colours, zero
    // measurements, revision and role quantity untouched, the divergence counted.
    $connB5 = $guardConn((string) json_encode($draftFields($parentB, 5)));
    $addYarnB($connB5);
    $loggerB5 = new RecordingLogger();
    $repoB5 = new EntityRepository();
    $loaderB5 = new ShadeImageLoader();
    $handlerB5 = new KitShadeRefreshTaskHandler(
        new EntityRepository(),
        new RecordingLogger(),
        $makeService($connB5, $loggerB5, $loaderB5, $repoB5),
    );
    $handlerB5->run();
    $check($connB5->statements === [], 'handler, A x 3 published vs B x 5 draft: zero option INSERTs and zero revision UPDATEs');
    $check($connB5->optionsByRole[$mainRoleId] === [$shadeExisting], 'handler, A x 3 published vs B x 5 draft: the role keeps exactly its saved options');
    $check(($connB5->revisionByRecipe[$goodRecipeId] ?? 0) === 0, 'handler, A x 3 published vs B x 5 draft: the revision is untouched');
    $check($repoB5->updates === [], 'handler, A x 3 published vs B x 5 draft: zero colours are written');
    $check($loaderB5->loaded === [], 'handler, A x 3 published vs B x 5 draft: nothing is even measured');
    $check(\count(array_filter(
        $connB5->log,
        static fn (array $e): bool => $e['kind'] === 'select' && str_contains((string) $e['sql'], 'INSERT'),
    )) === 0, 'handler, A x 3 published vs B x 5 draft: no INSERT is even prepared');
    $warnB5 = $mismatchRecord($loggerB5);
    $check(\is_array($warnB5)
        && ($warnB5['context']['recipe_key'] ?? null) === $goodKey
        && ($warnB5['context']['role'] ?? null) === 'main'
        && ($warnB5['context']['reason'] ?? null) === 'quantity',
        'exactly one warning is logged, carrying the recipe_key, the role and the reason (quantity)'
    );
    // The same fixture through the service: the counter is observable in stats.
    $connB5b = $guardConn((string) json_encode($draftFields($parentB, 5)));
    $addYarnB($connB5b);
    $rB5b = $makeService($connB5b)->refresh(true);
    $check(($rB5b['stats']['role_source_mismatch'] ?? 0) === 1, 'A x 3 vs B x 5: the divergence is counted in stats');
    $check(($rB5b['stats']['roles_parent_sourced'] ?? 0) === 0, 'A x 3 vs B x 5: the role is never even classified as refreshable');

    // 33b. B x 3 - the same skein count, another yarn: only the source diverges.
    $connB3 = $guardConn((string) json_encode($draftFields($parentB, 3)));
    $addYarnB($connB3);
    $loggerB3 = new RecordingLogger();
    $rB3 = $makeService($connB3, $loggerB3)->refresh(true);
    $check($rB3['items'] === [], 'B x 3: nothing is reported for the recipe');
    $check(array_filter($connB3->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'B x 3: nothing is written');
    $check(($rB3['stats']['role_source_mismatch'] ?? 0) === 1, 'B x 3: the divergence is counted');
    $check(\is_array($mismatchRecord($loggerB3)) && ($mismatchRecord($loggerB3)['context']['reason'] ?? null) === 'source', 'B x 3: one warning, its reason is source');

    // 33c. A x 5 - the same yarn, another skein count: only the quantity diverges.
    $connA5 = $guardConn((string) json_encode($draftFields($yarnParent, 5)));
    $loggerA5 = new RecordingLogger();
    $rA5 = $makeService($connA5, $loggerA5)->refresh(true);
    $check($rA5['items'] === [], 'A x 5: nothing is reported for the recipe');
    $check(array_filter($connA5->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'A x 5: nothing is written, the role keeps its 3 skeins');
    $check(($rA5['stats']['role_source_mismatch'] ?? 0) === 1, 'A x 5: the divergence is counted');
    $check(\is_array($mismatchRecord($loggerA5)) && ($mismatchRecord($loggerA5)['context']['reason'] ?? null) === 'quantity', 'A x 5: one warning, its reason is quantity');

    // 33d. Control: A x 3 with one new coloured shade of A - added once, the role
    // keeps its 3 skeins, revision + 1; a repeated run changes nothing.
    $connA3 = $guardConn((string) json_encode($draftFields($yarnParent, 3)));
    $svcA3 = $makeService($connA3);
    $rA3 = $svcA3->refresh(true);
    $check(($rA3['items'][0]['added'] ?? null) === [$shadeNew], 'A x 3 control: the new shade of A is added');
    $check(($rA3['stats']['role_source_mismatch'] ?? 0) === 0, 'A x 3 control: no divergence is counted');
    $check($connA3->optionsByRole[$mainRoleId] === [$shadeExisting, $shadeNew], 'A x 3 control: the role gained exactly the new shade');
    $check(\count($connA3->statements) === 2, 'A x 3 control: exactly the option INSERT and the revision UPDATE are written');
    $roleRowUpdates = array_values(array_filter(
        $connA3->statements,
        static fn (array $s): bool => str_starts_with(trim((string) $s['sql']), 'UPDATE hollywool_kit_recipe_role'),
    ));
    $check($roleRowUpdates === [], 'A x 3 control: the role row (its skein count) is never updated');
    $insertA3 = $connA3->statements[0] ?? ['params' => []];
    $check(!\array_key_exists('qty', $insertA3['params']) && !\array_key_exists('quantity', $insertA3['params']), 'A x 3 control: the option INSERT carries no skein count');
    $check(($connA3->revisionByRecipe[$goodRecipeId] ?? 0) === 1, 'A x 3 control: revision + 1 for the append');
    $rA3b = $svcA3->refresh(true);
    $check($rA3b['items'] === [], 'A x 3 control: a repeated run reports nothing');
    $check(\count($connA3->statements) === 2 && ($connA3->revisionByRecipe[$goodRecipeId] ?? 0) === 1, 'A x 3 control: a repeated run writes nothing and bumps no revision');

    // 33e. A manual extra option of another yarn (add-option) is not a divergence:
    // the shade of A is still appended.
    $connExtra = $guardConn((string) json_encode($draftFields($yarnParent, 3)));
    $extraChild = str_repeat('ae', 16);
    $connExtra->optionsByRole[$mainRoleId] = [$shadeExisting, $extraChild];
    $rExtra = $makeService($connExtra)->refresh(true);
    $check(($rExtra['items'][0]['added'] ?? null) === [$shadeNew], 'a manual extra option of another yarn does not block the shade of A');
    $check(($rExtra['stats']['role_source_mismatch'] ?? 0) === 0, 'a manual extra option is not counted as a divergence');
    $check($connExtra->optionsByRole[$mainRoleId] === [$shadeExisting, $extraChild, $shadeNew], 'the extra option survives and the new shade is appended after it');

    // 33f. The divergence lands between the first check and the write transaction: the
    // guard runs a second time on fresh custom fields inside the transaction, after the
    // recipe row lock - the append stops there. Review rework of #2423: the stub models
    // InnoDB consistent reads for the custom fields too (a plain read inside the open
    // transaction serves the pre-transaction snapshot, so the fresh B x 5 draft is
    // invisible to it), so this only works because the fresh read is blocking.
    $connMid = $guardConn((string) json_encode($draftFields($yarnParent, 3)));
    $addYarnB($connMid);
    $loggerMid = new RecordingLogger();
    $connMid->beforeTransaction = static function (Connection $c) use ($connMid, $patternProduct, $draftFields, $parentB): void {
        // The draft moves to B x 5 after the first check passed, while the transaction
        // opens: only the re-check under the lock can still stop the append.
        $connMid->customFieldsByProduct[$patternProduct] = (string) json_encode($draftFields($parentB, 5));
    };
    $rMid = $makeService($connMid, $loggerMid)->refresh(true);
    $check(array_filter($connMid->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'a divergence that lands between the first check and the transaction writes nothing');
    $check(($connMid->revisionByRecipe[$goodRecipeId] ?? 0) === 0, 'a mid-flight divergence bumps no revision');
    $check($connMid->optionsByRole[$mainRoleId] === [$shadeExisting], 'a mid-flight divergence adds no option');
    $check(($rMid['stats']['role_source_mismatch'] ?? 0) === 1, 'the mid-flight divergence is counted');
    $check(\is_array($mismatchRecord($loggerMid)) && ($mismatchRecord($loggerMid)['context']['reason'] ?? null) === 'quantity', 'the mid-flight divergence is logged with its reason');
    $cfLocking = array_values(array_filter(
        $connMid->log,
        static fn (array $e): bool => $e['kind'] === 'select'
            && str_contains((string) $e['sql'], 'FROM product_translation')
            && str_contains((string) $e['sql'], 'FOR UPDATE'),
    ));
    $check(\count($cfLocking) === 1, 'the fresh custom fields are read exactly once inside the transaction, blocking (FOR UPDATE)');
    $recipeLockAt = null;
    $cfLockAt = null;
    foreach ($connMid->log as $i => $e) {
        $sql = (string) $e['sql'];
        if ($recipeLockAt === null && str_contains($sql, 'FROM hollywool_kit_recipe') && str_contains($sql, 'FOR UPDATE')) {
            $recipeLockAt = $i;
        }
        if ($cfLockAt === null && str_contains($sql, 'FROM product_translation') && str_contains($sql, 'FOR UPDATE')) {
            $cfLockAt = $i;
        }
    }
    $check($recipeLockAt !== null && $cfLockAt !== null && $recipeLockAt < $cfLockAt, 'the recipe row is locked before the custom-fields translation row (lock order: recipe, then translation)');

    // 33g. Drafts (active=0) follow the same rule.
    $connDraft = $guardConn((string) json_encode($draftFields($parentB, 5)));
    $addYarnB($connDraft);
    foreach ($connDraft->recipes as &$draftRecipeRow) {
        if ($draftRecipeRow['recipe_key'] === $goodKey) {
            $draftRecipeRow['active'] = 0;
        }
    }
    unset($draftRecipeRow);
    $rDraft = $makeService($connDraft)->refresh(true);
    $check(array_filter($connDraft->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'draft recipes follow the same source guard');
    $check(($rDraft['stats']['role_source_mismatch'] ?? 0) === 1, 'the divergence of a draft recipe is counted too');

    // 34. Review rework of #2423 (the transaction repeat): between the first comparison
    // and the write transaction the parent source is replaced by an explicit list of
    // leaves at the same skein count. The repeat recomputes the candidates from the
    // fresh compile: the shade collected against the old parent is not an active child
    // of any parent source any more, so nothing is inserted and no revision is bumped.
    $multiSourceFields = static function (array $mainOptions) use ($customFields): array {
        $fields = $customFields;
        $sizes = json_decode((string) $fields['hollywool_kit_sizes_json'], true);
        foreach ($sizes[0]['roles'] as &$mr) {
            if ($mr['role_key'] === 'main') {
                $mr['option_product_ids'] = $mainOptions;
            }
        }
        unset($mr);
        $fields['hollywool_kit_sizes_json'] = json_encode($sizes);

        return $fields;
    };
    $leafX = str_repeat('ad', 16);
    $leafY = str_repeat('af', 16);
    $connLeaf = $buildConn();
    $connLeaf->productsById[$leafX] = ['id' => $leafX, 'active' => 1, 'child_count' => 0, 'parent_active' => null];
    $connLeaf->productsById[$leafY] = ['id' => $leafY, 'active' => 1, 'child_count' => 0, 'parent_active' => null];
    $connLeaf->beforeTransaction = static function (Connection $c) use ($connLeaf, $patternProduct, $multiSourceFields, $leafX, $leafY): void {
        // The draft replaces the yarn parent with an explicit two-leaf list at the
        // same skein count while the transaction opens.
        $connLeaf->customFieldsByProduct[$patternProduct] = (string) json_encode($multiSourceFields([$leafX, $leafY]));
    };
    $rLeaf = $makeService($connLeaf)->refresh(true);
    $check(array_filter($connLeaf->log, static fn (array $e): bool => $e['kind'] === 'stmt') === [], 'a parent replaced by a leaf list mid-flight inserts no option');
    $check($connLeaf->optionsByRole[$mainRoleId] === [$shadeExisting], 'the role keeps exactly its saved options after a mid-flight leaf swap');
    $check(($connLeaf->revisionByRecipe[$goodRecipeId] ?? 0) === 0, 'a mid-flight leaf swap bumps no revision');
    $check(($rLeaf['items'] ?? []) === [], 'a mid-flight leaf swap reports nothing as added');
    $check(($rLeaf['stats']['role_source_mismatch'] ?? 0) === 0, 'a same-count leaf swap is no divergence: the repeat quietly inserts nothing');

    // 35. Review rework of #2423 (representation only for parents with candidates):
    // the source is A + B + a leaf, and B's only child is inactive with nothing of B
    // saved. B has nothing to add, so it no longer blocks the role (the pre-rework
    // guard demanded every parent source be represented and skipped the role); the
    // new shade of A is appended, mismatch = 0.
    $connNoCand = $buildConn();
    $connNoCand->customFieldsByProduct = [$patternProduct => (string) json_encode($multiSourceFields([$yarnParent, $parentB, $curatedLeaf]))];
    $connNoCand->productsById[$parentB] = ['id' => $parentB, 'active' => 1, 'child_count' => 1, 'parent_active' => null];
    $connNoCand->childrenRowsByParent[$parentB] = [['id' => $shadeB, 'active' => 0]];
    $rNoCand = $makeService($connNoCand)->refresh(true);
    $check(($rNoCand['items'][0]['added'] ?? null) === [$shadeNew], 'a parent whose children are all inactive does not block the new shade of A');
    $check(($rNoCand['stats']['role_source_mismatch'] ?? 0) === 0, 'an unrepresented parent with no candidates is no divergence');
    $check($connNoCand->optionsByRole[$mainRoleId] === [$shadeExisting, $shadeNew], 'the role gains exactly the new shade of A');
    $check(($connNoCand->revisionByRecipe[$goodRecipeId] ?? 0) === 1, 'revision + 1 for the append');

    // 36. Review round 2 of #2423 (the per-parent rule): the source is A + B (+ a
    // leaf) at skein count 3, but the saved options carry only A's children - at sync
    // time every child of B was inactive, so nothing of B was saved - and B gained
    // an active child later. B has something to add and is not represented, so only
    // B's candidates are skipped: no measurement, no colour, no option for B's child
    // (it is even measurable here - a cover, a calibrated line - so the assertions
    // prove the skip happens before any of it is touched), while A's new shade is
    // still appended, revision + 1. The skip is counted once per run with reason
    // source (the transaction repeat sees the same unrepresented B and shares the
    // count); a repeated run writes nothing - A has nothing more to add, B's child
    // stays skipped.
    $perParentFields = static function (array $mainOptions) use ($multiSourceFields): array {
        $fields = $multiSourceFields($mainOptions);
        $sizes = json_decode((string) $fields['hollywool_kit_sizes_json'], true);
        foreach ($sizes[0]['roles'] as &$mr) {
            if ($mr['role_key'] === 'main') {
                $mr['quantity'] = 3;
            }
        }
        unset($mr);
        $fields['hollywool_kit_sizes_json'] = json_encode($sizes);

        return $fields;
    };
    $connCand = $guardConn((string) json_encode($perParentFields([$yarnParent, $parentB, $curatedLeaf])));
    $addYarnB($connCand);
    $connCand->translationsByVariant[$shadeB] = [['lang' => $sys, 'shade_oklab' => null]];
    $connCand->coverByVariant[$shadeB] = 'media/ac/shade-b.jpg';
    $connCand->lineSiblingsByParent = $siblingsOk + $lineSiblings($parentB, [0.0, 0.0, 0.0]);
    $loaderCand = new ShadeImageLoader();
    $loaderCand->byPath['media/ac/shade-b.jpg'] = [200, 200, $goodRgb];
    $loadSiblings($loaderCand, $connCand->lineSiblingsByParent);
    $repoCand = new EntityRepository();
    $loggerCand = new RecordingLogger();
    $svcCand = $makeService($connCand, $loggerCand, $loaderCand, $repoCand);
    $rCand = $svcCand->refresh(true);
    $check(($rCand['items'][0]['added'] ?? null) === [$shadeNew], 'only the new shade of the represented A is added');
    $check(($rCand['items'][0]['no_colour'] ?? null) === [] && ($rCand['items'][0]['held'] ?? []) === [], 'the unrepresented B\'s child is not even held for a colour');
    $check($connCand->optionsByRole[$mainRoleId] === [$shadeExisting, $shadeNew], 'the role gains exactly A\'s new shade, not B\'s child');
    $check(($connCand->revisionByRecipe[$goodRecipeId] ?? 0) === 1, 'revision + 1 for A\'s append');
    $check(($rCand['stats']['role_source_mismatch'] ?? 0) === 1, 'the skipped parent is counted once per run, not once per pass');
    $check(($rCand['stats']['measured'] ?? 0) === 0 && $loaderCand->loaded === [], 'B\'s child is not measured');
    $check($repoCand->updates === [], 'B\'s child gets no colour');
    $check(\is_array($mismatchRecord($loggerCand)) && ($mismatchRecord($loggerCand)['context']['reason'] ?? null) === 'source', 'the skipped parent is logged with reason source');
    $rCand2 = $svcCand->refresh(true);
    $check($rCand2['items'] === [], 'a repeated run reports nothing');
    $check(\count($connCand->statements) === 2 && ($connCand->revisionByRecipe[$goodRecipeId] ?? 0) === 1, 'a repeated run writes nothing and bumps no revision');
    $check($connCand->optionsByRole[$mainRoleId] === [$shadeExisting, $shadeNew], 'a repeated run adds no option');
    $check($loaderCand->loaded === [] && $repoCand->updates === [], 'a repeated run neither measures nor colours B\'s child');
}
