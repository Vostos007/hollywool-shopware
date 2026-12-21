<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Appends newly published yarn shades to kit recipes.
 *
 * `hollywool:kit:sync-custom-fields` never touches a published recipe, so a new active
 * child of a yarn parent never reaches `hollywool_kit_recipe_role_option` on its own.
 * This service closes that gap append-only: for every recipe (published or draft) and
 * every role of kind yarn it recomputes the role source exactly like sync (mapper
 * resolution + variant expansion) and appends the active shade variants missing from
 * the role's option rows.
 *
 * Invariants:
 *  - Append-only: never deletes or deactivates an option row; a delisted shade stays
 *    selectable and the storefront filters it by stock, as before.
 *  - Only a parent source (child_count > 0) is refreshed; an explicit list of leaf
 *    variants is a curated selection and is never extended.
 *  - Needle/marker/other roles are not touched.
 *  - The saved role must still describe the compiled source (PR #2423): its quantity
 *    equals the compiled quantity, and every parent source that still has something
 *    to add - at least one active child missing from the saved option rows - is
 *    already represented among them by at least one of its children (an inactive
 *    child counts too, extra options added by hand do not matter, and a parent whose
 *    active children are all saved - or none is active - has nothing to add and
 *    blocks nothing). A quantity divergence (another skein count) leaves the whole
 *    role completely untouched - no measurement, no colour, no option, no revision.
 *    A source divergence - a parent with candidates that is not represented among
 *    the saved options - skips only that parent's candidates (no measurement, no
 *    colour, no option for them; at sync time all of B's children were inactive, so
 *    only A was saved, and B gaining an active child later must not freeze A's new
 *    shades forever), while the represented parents' missing shades are appended as
 *    usual. Both are counted once per role per run as role_source_mismatch and
 *    logged with the recipe key, role and reason (quantity or source); drafts follow
 *    the same rule.
 *    "No measurement, no colour" speaks of the divergence visible at the FIRST
 *    comparison: the written colour describes the skein itself, not the kit, and is
 *    written under its own checks below (never over a human value, only from the
 *    measured photo, only on a calibrated line), so it stays correct whatever the
 *    draft does afterwards. The same guard is repeated inside the write transaction
 *    on fresh state, where it protects the options and the revision: the fresh custom
 *    fields are read blocking (SELECT ... FOR UPDATE on the pattern product's
 *    product_translation row) after the recipe row lock - a plain read there could
 *    serve a read view older than the lock and miss a just-saved draft, and a
 *    parallel draft save would race the append - and only candidates that are still
 *    active children of the fresh compile's parent sources are inserted, so a
 *    quantity divergence or a parent swap (an explicit leaf list, another parent)
 *    that lands between the first comparison and the lock appends nothing and bumps
 *    no revision, while a parent that joined the fresh compile unrepresented has its
 *    candidates skipped there exactly like in the first comparison.
 *    Lock order: the recipe row is always locked before the product_translation row;
 *    the colour write path locks the product row first, then product_translation -
 *    nothing in the plugin takes the translation row before the recipe row.
 *  - One transaction per recipe with SELECT ... FOR UPDATE on the recipe row, INSERTs
 *    like `hollywool:kit:add-option` writes for yarn, revision + 1 only when something
 *    was actually added.
 *  - Idempotent: a repeated run writes nothing and bumps no revision.
 *  - A failure on one recipe logs a warning and does not stop the rest.
 *
 * A shade held back for a missing try-on colour is measured from its own cover photo
 * (ShadeColourMeter, the PHP port of the reference algorithm) and, when the measurement
 * passes the label gate (`auto_ok` true: `needs_review` false, or chroma path with high
 * confidence, raw coverage >= 0.6, `tint` <= 7.0 and `dark_share` <= 0.1),
 * written as hollywool_shade_oklab through the DAL — only under the product row lock,
 * the translations re-read with FOR UPDATE in the same transaction (the product row
 * lock alone does not serialize concurrent product_translation writes), and the
 * landed value verified by a re-read before the transaction commits: a value a human
 * or another worker saved while the photo was being measured is never overwritten,
 * and a write that did not land never reaches the recipe — and added to
 * the role in the same run. Review round 4: the cover is identified by its
 * fingerprint (path + uploaded_at + updated_at + file_size of the media row), not
 * by the path alone — a media replace at the SAME path changes the fingerprint, and
 * the colour of the photo that was measured is never written over a cover the
 * variant no longer shows (also the held-outcome cache key: a replaced photo is
 * measured anew, not held by the old verdict). Review round 5: the fingerprint
 * compares only the media row, so a file replaced at the same path with the media
 * row untouched (identical path, uploaded_at, updated_at, file_size) still passed —
 * under the same lock the file's content hash (ShadeImageLoader::contentHash, taken
 * again after the cheap fingerprint cutoff) must match the hash of the bytes the
 * measurement read, else the shade holds as cover_changed and nothing is written.
 * Before any write the shade's line is calibrated: up to
 * five live brothers that already carry a stored colour are re-measured, and the write
 * happens only when at least three sit within 1.0 (median) and 2.0 (max) of their
 * stored values — the raw distances, rounded only for the report — a publishable
 * measurement alone does not put a new shade in one row with its brothers (the live
 * Kremke Sole Mate line sat ~5.9 off its stored colours).
 * Everything else is held with the reason (no_photo, load_failed, refused:<reason>,
 * needs_review, already_set, cover_changed, deferred, line_uncalibrated,
 * line_mismatch:median=<d>) for a human; at most MAX_MEASURES photos (shades plus
 * calibration brothers, the budget checked immediately before every single
 * measurement) are measured and at most MAX_WRITES colours written per run, the
 * rest defer to the next run. The recipe traversal start rotates one recipe per
 * 6-hour slot, so a fixed order cannot starve the same back-of-the-list lines
 * forever. A held outcome is remembered per (rule version, variant, photo) in
 * cache.object for 30 days; a line is recalibrated in every run that needs it (at most
 * LINE_SIBLING_LIMIT brother measurements, no cross-run verdict cache).
 */
final class KitShadeRefresher
{
    /** At most this many photos are measured per refresh run: new shades plus line calibration (GD + pixel work). */
    private const MAX_MEASURES = 40;

    /** At most this many measured colours are written per refresh run. */
    private const MAX_WRITES = 20;

    /** How long a held (non-publishable) measurement is remembered, in seconds. */
    private const HELD_TTL = 30 * 86400;

    /** Rule version in the held-outcome cache key: bump when auto_ok changes so previously held shades re-measure. */
    private const HELD_RULE_VERSION = 2;

    /** At most this many brothers of one line are re-measured to calibrate it. */
    private const LINE_SIBLING_LIMIT = 5;

    /** A line is calibrated only with at least this many accounted brothers. */
    private const LINE_MIN_ACCOUNTED = 3;

    /** Median OKLab distance (x100) between measured and stored brother colours for a calibrated line. */
    private const LINE_MEDIAN_MAX = 1.0;

    /** Max OKLab distance (x100) between measured and stored brother colours for a calibrated line. */
    private const LINE_DELTA_MAX = 2.0;

    /** One rotation slot, in seconds: the recipe traversal start advances one recipe per 6 hours. */
    private const ROTATION_SLOT_SECONDS = 21600;

    public function __construct(
        private readonly Connection $connection,
        private readonly KitCustomFieldRecipeMapper $mapper,
        private readonly KitOptionVariantExpander $expander,
        private readonly ShadeColourMeter $meter,
        private readonly ShadeImageLoader $loader,
        private readonly EntityRepository $productRepository,
        private readonly ?CacheItemPoolInterface $heldCache = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param string|null $patternKey optional pattern_key (slug) restriction
     * @param int|null    $now        optional clock for the traversal rotation (a test pins the slot; default time())
     *
     * @return array{
     *   items: list<array{recipe_key: string, pattern_key: string, role: string, added: list<string>, no_colour: list<string>, measured: array<string, list<float>>, held: array<string, string>}>,
     *   errors: list<array{recipe_key: string, error: string}>,
     *   stats: array<string, int>
     * }
     */
    public function refresh(bool $apply = false, ?string $patternKey = null, ?int $now = null): array
    {
        $items = [];
        $errors = [];
        // Fresh custom fields every run: a long-lived service (scheduled handler) must not
        // keep proposing a shade whose binding was removed since the last run.
        $this->customFieldsCache = [];
        // The measurement budget and outcomes are per run: the same shade appearing in
        // several recipes is measured (and written) once, not once per recipe.
        $this->measuresUsed = 0;
        $this->writesUsed = 0;
        $this->measureOutcomes = [];
        $this->lineVerdicts = [];
        // Why a run found nothing: every skip is counted, so a quiet zero is explainable.
        // The source-mismatch count is per role per run: the first comparison and the
        // transaction repeat share it (a role is counted, not a pass).
        $this->sourceMismatchCounted = [];
        $this->stats = [
            'recipes' => 0,
            'recipes_without_yarn_roles' => 0,
            'recipes_without_custom_fields' => 0,
            'roles_not_matching_source' => 0,
            'role_source_mismatch' => 0,
            'roles_curated_only' => 0,
            'roles_parent_sourced' => 0,
            'measured' => 0,
            'measure_held' => 0,
            'measure_cached' => 0,
            'measure_deferred' => 0,
            'line_calibrated' => 0,
            'line_mismatch' => 0,
            'line_uncalibrated' => 0,
        ];

        $recipes = $this->fetchRecipes($patternKey);
        // Stateless rotation of the traversal start: the listing order is stable, so
        // with a fixed start the same front recipes would eat the whole measure budget
        // in every scheduled run (a mismatched line burns five brother measurements)
        // and an eligible line at the back would starve forever. The start advances one
        // recipe per 6-hour slot (floor($now / ROTATION_SLOT) % N, no state kept between
        // runs), so every recipe is traversed first at least once in N consecutive slots
        // and its shades eventually get the budget. $now pins the slot for a test.
        $n = \count($recipes);
        if ($n > 1) {
            $offset = intdiv($now ?? time(), self::ROTATION_SLOT_SECONDS) % $n;
            if ($offset !== 0) {
                $recipes = [...\array_slice($recipes, $offset), ...\array_slice($recipes, 0, $offset)];
            }
        }
        foreach ($recipes as $recipe) {
            ++$this->stats['recipes'];
            try {
                $items = [...$items, ...$this->refreshRecipe($recipe, $apply)];
            } catch (\Throwable $e) {
                // One broken recipe must not stop the scheduled run for the others.
                $errors[] = [
                    'recipe_key' => (string) $recipe['recipe_key'],
                    'error' => $e->getMessage(),
                ];
                $this->logger?->warning(
                    'kit shade refresh failed for recipe {recipe_key}: {error}',
                    ['recipe_key' => (string) $recipe['recipe_key'], 'error' => $e->getMessage()],
                );
            }
        }

        return ['items' => $items, 'errors' => $errors, 'stats' => $this->stats];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchRecipes(?string $patternKey): array
    {
        // Both published (active = 1) and draft (active = 0) recipes refresh: a new
        // shade must reach the page and cart either way.
        $sql = 'SELECT LOWER(HEX(id)) AS id, recipe_key, pattern_key, LOWER(HEX(pattern_product_id)) AS pattern_product_id, size_key,
                       LOWER(HEX(source_download_id)) AS source_download_id, source_sha256
                FROM hollywool_kit_recipe';
        $params = [];
        if ($patternKey !== null) {
            $sql .= ' WHERE pattern_key = :pattern';
            $params['pattern'] = $patternKey;
        }
        $sql .= ' ORDER BY pattern_key, recipe_key';

        return $this->connection->fetchAllAssociative($sql, $params);
    }

    /**
     * @param array<string, mixed> $recipe
     *
     * @return list<array{recipe_key: string, pattern_key: string, role: string, added: list<string>, no_colour: list<string>, measured: array<string, list<float>>, held: array<string, string>}>
     */
    private function refreshRecipe(array $recipe, bool $apply): array
    {
        $recipeId = (string) $recipe['id'];
        $yarnRoles = $this->fetchYarnRoles($recipeId);
        if ($yarnRoles === []) {
            ++$this->stats['recipes_without_yarn_roles'];

            return [];
        }

        $customFields = $this->fetchPatternCustomFields((string) $recipe['pattern_product_id']);
        if ($customFields === null) {
            ++$this->stats['recipes_without_custom_fields'];

            return [];
        }
        // The recipe's own stored source stands in for sync's PDF verification: compile() must
        // reproduce exactly this recipe from the current custom fields, else nothing is added.
        $verifiedSource = $this->verifiedSource($recipe);

        // Candidates: role rows whose parent-sourced variants are missing from the option rows.
        $candidates = [];
        /** @var array<string, list<string>> $held role key => new shades without a try-on colour */
        $held = [];
        /** @var array<string, string> $parentOf shade variant id => its parent product id (the line calibrated before a write) */
        $parentOf = [];
        foreach ($yarnRoles as $role) {
            $roleId = (string) $role['id'];
            $roleKey = (string) $role['role_key'];
            $source = $this->mapper->yarnRoleSourceOptions($customFields, $verifiedSource, (string) $recipe['recipe_key'], $roleKey);
            if ($source === null) {
                ++$this->stats['roles_not_matching_source'];

                continue;
            }
            // PR #2423, first comparison: the saved role must still describe the
            // compiled source before anything is measured or written - a published
            // role whose draft moved to another skein count keeps its old options and
            // its old quantity, and a parent with candidates that is not represented
            // among the saved options loses only its own candidates (roleAppendPlan
            // already dropped them from missing). Both are counted and logged; the
            // guard and the candidates come from one shared pass (roleAppendPlan),
            // recomputed inside the write transaction, so the two passes cannot drift
            // apart.
            $plan = $this->roleAppendPlan($this->connection, $role, $roleId, $source);
            if ($plan['mismatch'] !== null) {
                $this->noteRoleSourceMismatch((string) $recipe['recipe_key'], $roleKey, $plan['mismatch'], $roleId);

                continue;
            }
            if ($plan['sourceMismatch']) {
                // Review round 2 of #2423: the role is not blocked - only the
                // unrepresented parent's candidates are gone, and the represented
                // parents' shades below are appended as usual.
                $this->noteRoleSourceMismatch((string) $recipe['recipe_key'], $roleKey, 'source', $roleId);
            }
            ++$this->stats[$plan['parentSourced'] ? 'roles_parent_sourced' : 'roles_curated_only'];
            $missing = $plan['missing'];
            $parentOf = [...$parentOf, ...$plan['parentOf']];
            if ($missing === []) {
                continue;
            }
            // A shade without a try-on colour (colour code or measured OKLab, the same rule as
            // the page: KitPresentation::shadeHex) is held back: in the picker it could not be
            // recoloured. It is reported and joins on the first run after it is measured.
            $coloured = array_values(array_filter($missing, fn (string $pid): bool => $this->hasTryOnColour($pid)));
            $noColour = array_values(array_diff($missing, $coloured));
            if ($noColour !== []) {
                $held[$roleKey] = $noColour;
            }
            if ($coloured !== []) {
                $candidates[] = ['role_id' => $roleId, 'role_key' => $roleKey, 'missing' => $coloured];
            }
        }

        if ($candidates === [] && $held === []) {
            return [];
        }

        // Measure the shades held for a missing try-on colour. A publishable measurement
        // (auto_ok true: needs_review false, or chroma/high with coverage >= 0.6 within
        // the label-gate thresholds) is written as
        // hollywool_shade_oklab and joins the candidates in the same run; everything else
        // stays held with its reason. A dry run measures and reports "would write" only.
        $measured = [];
        $reasons = [];
        if ($held !== []) {
            [$measured, $reasons, $append] = $this->measureHeldShades($held, $apply, $parentOf);
            $roleIdOf = [];
            foreach ($yarnRoles as $role) {
                $roleIdOf[(string) $role['role_key']] = (string) $role['id'];
            }
            foreach ($append as $entry) {
                $merged = false;
                foreach ($candidates as &$candidate) {
                    if ($candidate['role_key'] === $entry['role_key']) {
                        $candidate['missing'][] = $entry['product_id'];
                        $merged = true;
                        break;
                    }
                }
                unset($candidate);
                if (!$merged && isset($roleIdOf[$entry['role_key']])) {
                    $candidates[] = [
                        'role_id' => $roleIdOf[$entry['role_key']],
                        'role_key' => $entry['role_key'],
                        'missing' => [$entry['product_id']],
                    ];
                }
            }
            if ($apply) {
                // Written shades leave the held lists (they are in the candidates now);
                // in a dry run they stay: the value is not written yet.
                foreach ($held as $roleKey => $pids) {
                    $held[$roleKey] = array_values(array_filter(
                        $pids,
                        static fn (string $pid): bool => !isset($measured[$pid]),
                    ));
                }
            }
        }

        $buildItem = function (string $roleKey, array $added) use ($recipe, $held, $measured, $reasons): array {
            $pids = $held[$roleKey] ?? [];
            $itemMeasured = [];
            $itemHeld = [];
            foreach ([...$added, ...$pids] as $pid) {
                if (isset($measured[$pid])) {
                    $itemMeasured[$pid] = $measured[$pid];
                }
                if (isset($reasons[$pid])) {
                    $itemHeld[$pid] = $reasons[$pid];
                }
            }

            return [
                'recipe_key' => (string) $recipe['recipe_key'],
                'pattern_key' => (string) $recipe['pattern_key'],
                'role' => $roleKey,
                'added' => $added,
                'no_colour' => $pids,
                'measured' => $itemMeasured,
                'held' => $itemHeld,
            ];
        };

        if (!$apply || $candidates === []) {
            $items = [];
            foreach ($candidates as $candidate) {
                $items[] = $buildItem($candidate['role_key'], $candidate['missing']);
                unset($held[$candidate['role_key']]);
            }
            foreach ($held as $roleKey => $ids) {
                $items[] = $buildItem((string) $roleKey, []);
            }

            return $items;
        }

        $addedByRole = $this->connection->transactional(
            fn (Connection $conn): array => $this->appendMissingOptions($recipe, $candidates, $conn),
        );

        $items = [];
        foreach ($addedByRole as $roleKey => $added) {
            $items[] = $buildItem((string) $roleKey, $added);
            unset($held[$roleKey]);
        }
        foreach ($held as $roleKey => $ids) {
            $items[] = $buildItem((string) $roleKey, []);
        }

        return $items;
    }

    /**
     * Measure every shade held for a missing try-on colour. The same shade in several
     * roles (or recipes) is measured and written once per run.
     *
     * @param array<string, list<string>> $held role key => shades without a try-on colour
     * @param array<string, string> $parentOf shade variant id => its yarn parent product id
     *
     * @return array{0: array<string, list<float>>, 1: array<string, string>, 2: list<array{role_key: string, product_id: string}>}
     */
    private function measureHeldShades(array $held, bool $apply, array $parentOf): array
    {
        $measured = [];
        $reasons = [];
        $append = [];
        foreach ($held as $roleKey => $pids) {
            foreach ($pids as $pid) {
                $outcome = $this->measureOutcome($pid, $apply, $parentOf[$pid] ?? null);
                if ($outcome['oklab'] !== null) {
                    $measured[$pid] = $outcome['oklab'];
                    if ($apply) {
                        $append[] = ['role_key' => (string) $roleKey, 'product_id' => $pid];
                    }
                } else {
                    $reasons[$pid] = (string) $outcome['reason'];
                }
            }
        }

        return [$measured, $reasons, $append];
    }

    /**
     * One measurement outcome, cached per run. oklab set means publishable and on a
     * calibrated line: written (apply) or would be written (dry run). A null oklab
     * carries the hold reason; cached true marks a reason remembered from a previous
     * run (no new measurement).
     *
     * @return array{oklab: ?list<float>, reason: ?string, cached?: bool}
     */
    private function measureOutcome(string $variantId, bool $apply, ?string $parentId): array
    {
        if (\array_key_exists($variantId, $this->measureOutcomes)) {
            return $this->measureOutcomes[$variantId];
        }
        $outcome = $this->measureShade($variantId, $apply, $parentId);
        $this->measureOutcomes[$variantId] = $outcome;
        if ($outcome['oklab'] !== null) {
            ++$this->stats['measured'];
        } elseif (($outcome['cached'] ?? false) === true) {
            ++$this->stats['measure_cached'];
        } elseif ($outcome['reason'] === 'deferred') {
            ++$this->stats['measure_deferred'];
        } elseif ($outcome['reason'] === 'line_uncalibrated') {
            ++$this->stats['line_uncalibrated'];
        } elseif (str_starts_with((string) $outcome['reason'], 'line_mismatch')) {
            ++$this->stats['line_mismatch'];
        } else {
            ++$this->stats['measure_held'];
        }

        return $outcome;
    }

    /**
     * @param string|null $parentId the shade's yarn parent: the line calibrated before the colour is written
     *
     * @return array{oklab: ?list<float>, reason: ?string, cached?: bool}
     */
    private function measureShade(string $variantId, bool $apply, ?string $parentId): array
    {
        // The cover must be the variant's own: the parent's cover is not the shade's colour.
        $cover = $this->fetchVariantCover($variantId);
        if ($cover === null) {
            return ['oklab' => null, 'reason' => 'no_photo'];
        }
        $mediaPath = $cover['path'];
        // Never overwrite: a value in any translation means a human owns this shade.
        // Cheap pre-check; the authoritative one runs under the product row lock below.
        if ($this->shadeValueExists($variantId)) {
            return ['oklab' => null, 'reason' => 'already_set'];
        }
        // A held outcome for this exact photo is remembered: it is not measured again
        // and costs no budget (only a different photo — a new path, or a media replace
        // at the same path that changed the fingerprint — is measured anew).
        $heldKey = self::heldCacheKey($variantId, $cover['fingerprint']);
        $reason = $this->heldCacheReason($heldKey);
        if ($reason !== null) {
            return ['oklab' => null, 'reason' => $reason, 'cached' => true];
        }
        // At most MAX_WRITES colours per run. The measure budget is checked inside
        // measurePhoto, immediately before every single measurement (the shade's own
        // and every calibration brother alike): a calibration that fills the budget
        // leaves the shade deferred instead of measuring one photo too many.
        if ($this->writesUsed >= self::MAX_WRITES) {
            return ['oklab' => null, 'reason' => 'deferred'];
        }
        // The line is calibrated before the shade's own budget is spent: a reliable
        // measurement alone does not guarantee the shade lands in one row with its
        // brothers, so an uncalibrated or mismatched line holds it untouched.
        $verdict = $this->lineVerdict($parentId);
        if (!$verdict['ok']) {
            return ['oklab' => null, 'reason' => $verdict['reason']];
        }
        ++$this->stats['line_calibrated'];

        $photo = $this->measurePhoto($mediaPath);
        if ($photo['row'] === null) {
            // Review round 7: a failed load can be transient (storage hiccup), so it is
            // never remembered — remembering it in a dry run would silently block the
            // next --apply. Only a deterministic refusal of a decoded photo is kept.
            return $photo['reason'] === 'load_failed'
                ? ['oklab' => null, 'reason' => 'load_failed']
                : ['oklab' => null, 'reason' => 'deferred'];
        }
        $row = $photo['row'];
        if ($row['oklab'] === null) {
            return $this->rememberHeld(['oklab' => null, 'reason' => 'refused:' . $row['reason']], $heldKey);
        }
        if (!$row['auto_ok']) {
            return $this->rememberHeld(['oklab' => null, 'reason' => 'needs_review'], $heldKey);
        }
        $oklab = [
            round($row['oklab'][0], 4) + 0.0,
            round($row['oklab'][1], 4) + 0.0,
            round($row['oklab'][2], 4) + 0.0,
        ];
        if ($apply) {
            return $this->writeShadeValue($variantId, $oklab, $cover['fingerprint'], $photo['sha256']);
        }

        return ['oklab' => $oklab, 'reason' => null];
    }

    /**
     * The one budgeted measurement: every photo load and meter call — a new shade's
     * own cover and every calibration brother alike — goes through here, and the
     * measure budget is checked immediately before each of them, so at most
     * MAX_MEASURES photos are ever loaded per run. The shade's own photo also
     * carries the sha256 of the bytes the loader read (review round 5: the write
     * path re-verifies the file's content under the lock against it).
     *
     * @return array{row: ?array<string, mixed>, sha256: ?string, reason: ?string} row null with reason 'deferred' (no budget left) or 'load_failed'
     */
    private function measurePhoto(string $mediaPath): array
    {
        if ($this->measuresUsed >= self::MAX_MEASURES) {
            return ['row' => null, 'sha256' => null, 'reason' => 'deferred'];
        }
        ++$this->measuresUsed;
        $image = $this->loader->loadByMediaPath($mediaPath);
        if ($image === null) {
            return ['row' => null, 'sha256' => null, 'reason' => 'load_failed'];
        }
        $row = $this->meter->measure($image[0], $image[1], $image[2], $image[3] ?? null);

        return ['row' => $row, 'sha256' => (string) ($image['sha256'] ?? ''), 'reason' => null];
    }

    /**
     * Write the measured OKLab under the product row lock. The check "no translation
     * carries a value yet" (a locking read: the product row lock alone does not
     * serialize concurrent product_translation writes), the re-read of the cover
     * fingerprint (the colour describes the exact photo that was measured; a cover
     * swapped, or its file replaced at the same path — a new uploaded_at, updated_at
     * or file_size on an identical path — while the photo was measured no longer
     * matches), the content hash of the file at the cover's path (review round 5:
     * the fingerprint compares only the media row, so a file replaced at the same
     * path with the media row untouched still passed — the hash of the bytes the
     * measurement read must match the hash of the bytes the path holds now), the
     * write and the verification that the
     * value landed are one transaction: a value that appeared while the photo was
     * being measured wins (already_set, nothing written), a swapped, replaced or
     * rewritten cover holds the shade for the next run (cover_changed, nothing
     * written — the next run measures the new photo), a vanished product row or a
     * DAL failure reports write_failed,
     * and a DAL call that returns without persisting the field rolls the transaction
     * back (write_failed) instead of putting a colourless shade into the recipe.
     *
     * @param list<float> $oklab
     * @param string      $contentHash sha256 of the bytes the measurement read (review round 5)
     *
     * @return array{oklab: ?list<float>, reason: ?string}
     */
    private function writeShadeValue(string $variantId, array $oklab, string $fingerprint, string $contentHash): array
    {
        try {
            $conflict = $this->connection->transactional(
                function (Connection $conn) use ($variantId, $oklab, $fingerprint, $contentHash): ?string {
                    $locked = $conn->fetchOne(
                        'SELECT 1 FROM product WHERE id = UNHEX(:id) AND version_id = UNHEX(:ver) FOR UPDATE',
                        ['id' => $variantId, 'ver' => Defaults::LIVE_VERSION],
                    );
                    if ($locked !== 1) {
                        return 'gone';
                    }
                    if ($this->shadeValueExists($variantId, $conn)) {
                        return 'already_set';
                    }
                    // The cover fingerprint is re-read blocking under the same lock:
                    // the colour was measured from the photo selected before the
                    // transaction, and a cover swapped, or its file replaced at the
                    // same path (media replace: new uploaded_at/updated_at/file_size on
                    // an identical path), while the photo was measured means the value
                    // would describe a photo the variant no longer shows. The path
                    // alone is not the photo's identity. Nothing is written; the shade
                    // stays for the next run, which measures the new photo.
                    $coverNow = $this->fetchVariantCover($variantId, $conn);
                    if ($coverNow === null || $coverNow['fingerprint'] !== $fingerprint) {
                        return 'cover_changed';
                    }
                    // Review round 5: the fingerprint covers only the media row; a file
                    // replaced at the same path with the media row untouched (the same
                    // path, uploaded_at, updated_at and file_size) still passes it. The
                    // content of the path is hashed again under the same lock and must
                    // equal the hash of the bytes the measurement read — the colour
                    // describes those bytes, not whatever the path holds now. A null
                    // hash (the file vanished or grew over the read cap) or a mismatch
                    // holds the shade exactly like a fingerprint change: nothing is
                    // written, the next run measures the photo that is really there.
                    $hashNow = $this->loader->contentHash($coverNow['path']);
                    if ($hashNow === null || $hashNow !== $contentHash) {
                        return 'cover_changed';
                    }
                    $this->productRepository->update(
                        [['id' => $variantId, 'customFields' => ['hollywool_shade_oklab' => $oklab]]],
                        Context::createDefaultContext(),
                    );
                    // The DAL returning is not the value landing: re-read the
                    // translations in the same transaction and confirm the shade is
                    // colourable; a write that did not land rolls back instead of
                    // adding a colourless shade to the recipe.
                    if (!$this->hasTryOnColour($variantId, $conn)) {
                        throw new \RuntimeException('hollywool_shade_oklab did not land in product_translation');
                    }

                    return null;
                },
            );
        } catch (\Throwable $e) {
            $this->logger?->warning(
                'kit shade colour write failed for {variant}: {error}',
                ['variant' => $variantId, 'error' => $e->getMessage()],
            );

            return ['oklab' => null, 'reason' => 'write_failed'];
        }
        if ($conflict === 'already_set') {
            return ['oklab' => null, 'reason' => 'already_set'];
        }
        if ($conflict === 'cover_changed') {
            return ['oklab' => null, 'reason' => 'cover_changed'];
        }
        if ($conflict !== null) {
            $this->logger?->warning(
                'kit shade colour write failed for {variant}: {error}',
                ['variant' => $variantId, 'error' => 'product row gone before the write'],
            );

            return ['oklab' => null, 'reason' => 'write_failed'];
        }
        ++$this->writesUsed;

        return ['oklab' => $oklab, 'reason' => null];
    }

    /** Cache key of a held outcome: the rule version, variant and exact photo — its
     *  cover fingerprint (path, uploaded_at, updated_at, file_size), so a media replace
     *  at the same path or a rule bump measures the photo anew instead of holding the
     *  old verdict. */
    private static function heldCacheKey(string $variantId, string $fingerprint): string
    {
        return 'hw_shade_held_v' . self::HELD_RULE_VERSION . '_' . $variantId . '_' . sha1($fingerprint);
    }

    /** The remembered hold reason for this variant and photo, or null (miss). */
    private function heldCacheReason(string $heldKey): ?string
    {
        if ($this->heldCache === null) {
            return null;
        }
        try {
            $item = $this->heldCache->getItem($heldKey);
        } catch (\Throwable) {
            return null; // a broken cache degrades to "measure again", never blocks
        }
        if (!$item->isHit()) {
            return null;
        }
        $reason = $item->get();

        return \is_string($reason) && $reason !== '' ? $reason : null;
    }

    /**
     * Remember a held outcome (TTL HELD_TTL) so the next runs do not re-measure the
     * same photo. Publishable and deferred outcomes and write failures are not kept:
     * they are either written or retried.
     *
     * @param array{oklab: ?list<float>, reason: ?string} $outcome
     *
     * @return array{oklab: ?list<float>, reason: ?string}
     */
    private function rememberHeld(array $outcome, string $heldKey): array
    {
        if ($this->heldCache !== null) {
            try {
                $item = $this->heldCache->getItem($heldKey);
                $item->set($outcome['reason']);
                $item->expiresAfter(self::HELD_TTL);
                $this->heldCache->save($item);
            } catch (\Throwable $e) {
                $this->logger?->warning(
                    'kit shade held cache write failed: {error}',
                    ['error' => $e->getMessage()],
                );
            }
        }

        return $outcome;
    }

    /**
     * The calibration verdict of one yarn line, memoised per run. Fetched before a
     * shade's own measurement: on a bad line the shade's budget is never spent.
     *
     * @param string|null $parentId the yarn parent whose children form the line
     *
     * @return array{ok: bool, reason: ?string, count: int, median: ?float, max: ?float}
     */
    private function lineVerdict(?string $parentId): array
    {
        if ($parentId === null) {
            // Unreachable today (every measured shade is a child of a parent-sourced
            // role), but an unknown line is never silently written.
            return ['ok' => false, 'reason' => 'line_uncalibrated', 'count' => 0, 'median' => null, 'max' => null];
        }
        if (\array_key_exists($parentId, $this->lineVerdicts)) {
            return $this->lineVerdicts[$parentId];
        }

        return $this->lineVerdicts[$parentId] = $this->calibrateLine($parentId);
    }

    /**
     * Calibrate one line: re-measure up to LINE_SIBLING_LIMIT live brothers that
     * already carry a stored colour and compare with their stored values. The line is
     * calibrated when at least LINE_MIN_ACCOUNTED brothers are accounted and both the
     * median and the max distance fit LINE_MEDIAN_MAX / LINE_DELTA_MAX — the raw
     * distances, rounded only for the report, so a 1.004 median stays above the 1.0
     * threshold. No cross-run cache: a line is recalibrated in every run that needs it
     * (at most LINE_SIBLING_LIMIT brother measurements, lines with new shades are
     * rare); the budget is spent through measurePhoto like every other measurement, so
     * a run that fills its budget mid-calibration leaves the line uncalibrated and the
     * next run finishes it.
     *
     * @return array{ok: bool, reason: ?string, count: int, median: ?float, max: ?float}
     */
    private function calibrateLine(string $parentId): array
    {
        $siblings = $this->fetchLineSiblings($parentId);
        $deltas = [];
        foreach ($siblings as $sibling) {
            $photo = $this->measurePhoto($sibling['media_path']);
            $row = $photo['row'];
            if ($row === null || $row['oklab'] === null || !$row['auto_ok']) {
                continue; // not accounted (budget cut short, load failed, refused or held)
            }
            $measured = [
                round($row['oklab'][0], 4) + 0.0,
                round($row['oklab'][1], 4) + 0.0,
                round($row['oklab'][2], 4) + 0.0,
            ];
            $deltas[] = self::oklabDistance($measured, $sibling['saved']);
        }

        $count = \count($deltas);
        if ($count < self::LINE_MIN_ACCOUNTED) {
            return ['ok' => false, 'reason' => 'line_uncalibrated', 'count' => $count, 'median' => null, 'max' => null];
        }
        // The thresholds are compared on the raw values; rounding is for the report.
        $median = (float) self::medianOf($deltas);
        $max = (float) max($deltas);
        $ok = $median <= self::LINE_MEDIAN_MAX && $max <= self::LINE_DELTA_MAX;

        return [
            'ok' => $ok,
            'reason' => $ok ? null : 'line_mismatch:median=' . number_format($median, 2, '.', ''),
            'count' => $count,
            'median' => round($median, 2),
            'max' => round($max, 2),
        ];
    }

    /**
     * Up to LINE_SIBLING_LIMIT live brothers of a new shade: children of the same
     * parent that already carry a valid hollywool_shade_oklab in the system language
     * and have their own cover (the same own-product cover join as for the new shade),
     * ordered by id. A new shade without a stored colour never matches, so the shade
     * being measured is never its own calibration brother.
     *
     * @return list<array{id: string, saved: list<float>, media_path: string}>
     */
    private function fetchLineSiblings(string $parentId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT LOWER(HEX(c.id)) AS id,
                    JSON_EXTRACT(pt.custom_fields, '$.hollywool_shade_oklab') AS saved,
                    m.path AS media_path
             FROM product c
             JOIN product parent ON parent.id = c.parent_id AND parent.version_id = c.version_id
             JOIN product_translation pt ON pt.product_id = c.id AND pt.product_version_id = c.version_id
                  AND pt.language_id = UNHEX(:lang)
             JOIN product_media pm ON pm.id = c.product_media_id AND pm.version_id = c.product_media_version_id
                  AND pm.product_id = c.id AND pm.product_version_id = c.version_id
             JOIN media m ON m.id = pm.media_id
             WHERE c.parent_id = UNHEX(:pid) AND c.version_id = UNHEX(:ver)
               AND COALESCE(c.active, parent.active) = 1
               AND JSON_EXTRACT(pt.custom_fields, '$.hollywool_shade_oklab') IS NOT NULL
             ORDER BY c.id
             LIMIT " . self::LINE_SIBLING_LIMIT,
            ['pid' => $parentId, 'ver' => Defaults::LIVE_VERSION, 'lang' => Defaults::LANGUAGE_SYSTEM],
        );
        $siblings = [];
        foreach ($rows as $row) {
            $saved = json_decode((string) ($row['saved'] ?? ''), true);
            // A valid stored colour only (the page's own rule, KitPresentation::shadeHex):
            // calibrating against a broken value would poison the line.
            if (!\is_array($saved) || KitPresentation::shadeHex(null, $saved) === null) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            $path = (string) ($row['media_path'] ?? '');
            if ($id === '' || $path === '') {
                continue;
            }
            $siblings[] = [
                'id' => $id,
                'saved' => array_map(static fn (mixed $v): float => (float) $v, $saved),
                'media_path' => $path,
            ];
        }

        return $siblings;
    }

    /** Euclidean OKLab distance x100: the scale the live line comparison used. @param list<float> $a @param list<float> $b */
    private static function oklabDistance(array $a, array $b): float
    {
        return sqrt((($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2) + ($a[2] - $b[2]) ** 2) * 100.0;
    }

    /** Median of a numeric list, or null when empty. @param list<float> $values */
    private static function medianOf(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $mid = intdiv(\count($values), 2);

        return \count($values) % 2 === 1
            ? $values[$mid]
            : ($values[$mid - 1] + $values[$mid]) / 2.0;
    }

    /**
     * The variant's own cover (live version) as [path, fingerprint], or null when it
     * has none. Shopware 6.7 has no product.cover_id: the cover is the product_media
     * row the product points at, and it must be on the product's own media list.
     * Review round 4: the photo's identity is its fingerprint — path plus the media
     * row's uploaded_at, updated_at and file_size. A media replace writes a new file
     * at the SAME path and moves those columns, so comparing the path alone (round 3)
     * would let the old photo's colour be written over a cover the variant no longer
     * shows. Pass the write transaction's connection to re-read it blocking (FOR
     * UPDATE) under the product row lock: a locking read sees the latest committed
     * cover, a plain read inside the transaction would serve its snapshot and miss a
     * concurrent swap or replace.
     *
     * @return array{path: string, fingerprint: string}|null
     */
    private function fetchVariantCover(string $variantId, ?Connection $conn = null): ?array
    {
        $sql = 'SELECT m.path AS media_path, m.uploaded_at AS media_uploaded_at,
                       m.updated_at AS media_updated_at, m.file_size AS media_file_size
             FROM product p
             JOIN product_media pm ON pm.id = p.product_media_id AND pm.version_id = p.product_media_version_id
                  AND pm.product_id = p.id AND pm.product_version_id = p.version_id
             JOIN media m ON m.id = pm.media_id
             WHERE p.id = UNHEX(:variant) AND p.version_id = UNHEX(:ver)'
            . ($conn !== null ? ' FOR UPDATE' : '');
        $row = ($conn ?? $this->connection)->fetchAssociative($sql, ['variant' => $variantId, 'ver' => Defaults::LIVE_VERSION]);
        if ($row === false || !\array_key_exists('media_path', $row)) {
            return null;
        }
        $path = $row['media_path'];
        if (!\is_string($path) || $path === '') {
            return null;
        }

        return [
            'path' => $path,
            'fingerprint' => $path . "\n" . (string) ($row['media_uploaded_at'] ?? '')
                . "\n" . (string) ($row['media_updated_at'] ?? '')
                . "\n" . (string) ($row['media_file_size'] ?? ''),
        ];
    }

    /**
     * True when any translation of the variant already carries hollywool_shade_oklab:
     * the scheduled task never overwrites a value a human set or reviewed. Pass the
     * write transaction's connection to read the translations with FOR UPDATE under
     * the product row lock (the authoritative check); without it a plain read outside
     * the transaction is the cheap pre-check.
     */
    private function shadeValueExists(string $variantId, ?Connection $conn = null): bool
    {
        $sql = 'SELECT JSON_EXTRACT(pt.custom_fields, \'$.hollywool_shade_oklab\') AS shade_oklab
             FROM product_translation pt
             WHERE pt.product_id = UNHEX(:variant) AND pt.product_version_id = UNHEX(:ver)';
        $translations = ($conn ?? $this->connection)->fetchAllAssociative(
            $conn !== null ? $sql . ' FOR UPDATE' : $sql,
            ['variant' => $variantId, 'ver' => Defaults::LIVE_VERSION],
        );
        foreach ($translations as $t) {
            $raw = $t['shade_oklab'] ?? null;
            if (\is_string($raw) && $raw !== 'null') {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the page can colour this shade (KitPageLoader: first option colour code, else
     * hollywool_shade_oklab). Shopware merges translated customFields by key, so a language
     * without the key falls back to the system language; only a language that carries the
     * key with an unusable value would hide it there.
     *  - measured OKLab in the system language and no translation with a broken value, or
     *  - the variant has options and every option has a colour code (any one may be "first").
     *
     * Pass the write transaction's connection to read the translations with FOR UPDATE
     * (the re-read after the DAL write must see the latest state, not a snapshot).
     */
    private function hasTryOnColour(string $variantId, ?Connection $conn = null): bool
    {
        $params = ['variant' => $variantId, 'ver' => Defaults::LIVE_VERSION];
        $translations = ($conn ?? $this->connection)->fetchAllAssociative(
            'SELECT LOWER(HEX(pt.language_id)) AS lang,
                    JSON_EXTRACT(pt.custom_fields, \'$.hollywool_shade_oklab\') AS shade_oklab
             FROM product_translation pt
             WHERE pt.product_id = UNHEX(:variant) AND pt.product_version_id = UNHEX(:ver)'
                . ($conn !== null ? ' FOR UPDATE' : ''),
            $params,
        );
        $systemOk = false;
        $brokenSomewhere = false;
        foreach ($translations as $t) {
            $raw = $t['shade_oklab'] ?? null;
            if (!\is_string($raw) || $raw === 'null') {
                continue; // key absent: falls back to the system language
            }
            $ok = KitPresentation::shadeHex(null, json_decode($raw, true)) !== null;
            if ((string) $t['lang'] === strtolower(Defaults::LANGUAGE_SYSTEM)) {
                $systemOk = $ok;
            } elseif (!$ok) {
                $brokenSomewhere = true;
            }
        }
        if ($systemOk && !$brokenSomewhere) {
            return true;
        }

        $options = ($conn ?? $this->connection)->fetchAllAssociative(
            'SELECT pgo.color_hex_code AS color_hex
             FROM product_option po
             JOIN property_group_option pgo ON pgo.id = po.property_group_option_id
             WHERE po.product_id = UNHEX(:variant) AND po.product_version_id = UNHEX(:ver)',
            $params,
        );
        if ($options === []) {
            return false;
        }
        foreach ($options as $o) {
            if (KitPresentation::shadeHex($o['color_hex'] ?? null, null) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * The recipe's own stored source stands in for sync's PDF verification: compile()
     * must reproduce exactly this recipe from the current custom fields, else nothing
     * is added. Rebuilt for the second guard run inside the write transaction (the
     * pattern product's active flag is re-read there too).
     *
     * @param array<string, mixed> $recipe
     *
     * @return array<string, mixed>
     */
    private function verifiedSource(array $recipe): array
    {
        $downloadId = (string) ($recipe['source_download_id'] ?? '');
        $sha = strtolower((string) ($recipe['source_sha256'] ?? ''));

        return [
            'pattern_product_id' => (string) $recipe['pattern_product_id'],
            'product_active' => $this->patternProductActive((string) $recipe['pattern_product_id']),
            'product_version_id' => Defaults::LIVE_VERSION,
            'attached_download_ids' => $downloadId !== '' ? [$downloadId] : [],
            'actual_download_sha256_by_id' => $downloadId !== '' && $sha !== '' ? [$downloadId => $sha] : [],
            'verified_pdf_languages' => [],
        ];
    }

    /**
     * One guard-and-candidates pass of a role (PR #2423), shared by the first,
     * non-transactional comparison and its repeat inside the write transaction, so
     * the two passes cannot drift apart. The quantity is always compared - a
     * divergence there is the only whole-role lock. A parent source is checked only
     * when it has something to add - at least one active child missing from the saved
     * option rows; a parent whose active children are all saved - or none is active -
     * has nothing to add and never blocks anything. A parent with candidates that is
     * not represented among the saved options by any of its children, active or not
     * (an inactive child still proves the saved options came from this parent, an
     * option of another yarn proves nothing), loses only its own candidates: they are
     * dropped from the missing list - no measurement, no colour, no option for them -
     * while the represented parents' candidates stay (review round 2 of #2423, so a
     * parent whose children were all inactive at sync time, and nothing of it was
     * saved, cannot freeze the other parents' new shades forever after it gains an
     * active child). A leaf source is a curated pick and is never extended. Returns
     * the plan: the mismatch reason ('quantity' or null), whether any parent's
     * candidates were skipped as unrepresented, whether a parent source was seen, the
     * active children of the represented parent sources missing from the saved
     * options (the appendable shades), and every active child's parent (the line
     * calibrated before a colour write).
     *
     * @param array<string, mixed> $role the saved role row (with quantity)
     * @param array{quantity: int, optionProductIds: list<string>} $source the compiled role
     *
     * @return array{mismatch: ?string, sourceMismatch: bool, parentSourced: bool, missing: list<string>, parentOf: array<string, string>}
     */
    private function roleAppendPlan(Connection $conn, array $role, string $roleId, array $source): array
    {
        if ((int) ($role['quantity'] ?? -1) !== (int) $source['quantity']) {
            return ['mismatch' => 'quantity', 'sourceMismatch' => false, 'parentSourced' => false, 'missing' => [], 'parentOf' => []];
        }
        $variants = [];
        $parentOf = [];
        $parentSourced = false;
        foreach ($source['optionProductIds'] as $sourceId) {
            if ($this->expander->childCount($conn, $sourceId) === 0) {
                continue; // a leaf source is a curated pick, never extended
            }
            $parentSourced = true;
            // Parent source: every active child is a pickable shade.
            $children = $this->expander->expand($conn, [$sourceId]);
            $variants = [...$variants, ...$children];
            foreach ($children as $child) {
                $parentOf[$child] = strtolower($sourceId);
            }
        }
        $variants = array_values(array_unique($variants));
        if ($variants === []) {
            return ['mismatch' => null, 'sourceMismatch' => false, 'parentSourced' => $parentSourced, 'missing' => [], 'parentOf' => $parentOf];
        }
        $existing = $this->fetchRoleOptionProductIds($conn, $roleId);
        $missing = array_values(array_filter(
            $variants,
            static fn (string $pid): bool => !\in_array($pid, $existing, true),
        ));
        // The representation check runs only for parents with candidates (something
        // to add): a parent without them never blocks anything. A parent that is not
        // represented loses only its own candidates, not the whole role (review
        // round 2 of #2423): they are dropped from missing - no measurement, no
        // colour, no option for them - and the caller learns it through
        // sourceMismatch to count and log the divergence once.
        $candidateParents = [];
        foreach ($missing as $pid) {
            $candidateParents[$parentOf[$pid]] = true;
        }
        $unrepresented = [];
        foreach (array_keys($candidateParents) as $parentId) {
            if (!$this->roleHasChildOf($conn, $roleId, $parentId)) {
                $unrepresented[$parentId] = true;
            }
        }
        if ($unrepresented !== []) {
            $missing = array_values(array_filter(
                $missing,
                static fn (string $pid): bool => !isset($unrepresented[$parentOf[$pid]]),
            ));
        }

        return [
            'mismatch' => null,
            'sourceMismatch' => $unrepresented !== [],
            'parentSourced' => $parentSourced,
            'missing' => $missing,
            'parentOf' => $parentOf,
        ];
    }

    /**
     * True when the saved role already carries at least one child of the yarn parent —
     * active or not: an inactive child still proves the saved options came from this
     * parent, while an option of another yarn proves nothing.
     */
    private function roleHasChildOf(Connection $conn, string $roleId, string $parentId): bool
    {
        return (int) $conn->fetchOne(
            'SELECT 1
             FROM hollywool_kit_recipe_role_option ro
             JOIN product c ON c.id = ro.product_id AND c.version_id = UNHEX(:ver)
             WHERE ro.role_id = UNHEX(:role) AND c.parent_id = UNHEX(:parent)
             LIMIT 1',
            ['role' => $roleId, 'parent' => $parentId, 'ver' => Defaults::LIVE_VERSION],
        ) === 1;
    }

    /**
     * Count and log one role divergence (reason: quantity or source), once per role
     * per run: the first comparison and its repeat inside the write transaction share
     * the count, so the counter says how many roles diverged, not how many passes saw
     * it. A quantity divergence leaves the whole role untouched; a source divergence
     * has already lost only the unrepresented parent's candidates (roleAppendPlan),
     * and the caller goes on with the represented parents' shades.
     */
    private function noteRoleSourceMismatch(string $recipeKey, string $roleKey, string $reason, string $roleId): void
    {
        $roleId = strtolower($roleId);
        if (isset($this->sourceMismatchCounted[$roleId])) {
            return;
        }
        $this->sourceMismatchCounted[$roleId] = true;
        ++$this->stats['role_source_mismatch'];
        $this->logger?->warning(
            'kit shade refresh diverged role {role} of recipe {recipe_key}: role_source_mismatch ({reason})',
            ['recipe_key' => $recipeKey, 'role' => $roleKey, 'reason' => $reason],
        );
    }

    /**
     * The append transaction (recipe row locked FOR UPDATE first): recompiles every
     * candidate role from the fresh state - the custom fields re-read blocking after
     * the recipe lock (see fetchPatternCustomFields), the fresh role rows, the same
     * guard-and-candidates plan as the first comparison (roleAppendPlan) - and
     * inserts only the candidates that are still missing on that fresh compile. The
     * repeat protects the options and the revision: a divergence or a source change
     * that landed between the first comparison and the lock appends nothing and
     * bumps no revision, while a colour written in between stays written (it
     * describes the skein, not the kit - the class docblock).
     *
     * @param array<string, mixed> $recipe the recipe row (id, key, source columns)
     * @param list<array{role_id: string, role_key: string, missing: list<string>}> $candidates
     *
     * @return array<string, list<string>> role key => actually inserted variant ids
     */
    private function appendMissingOptions(array $recipe, array $candidates, Connection $conn): array
    {
        $recipeId = (string) $recipe['id'];
        $locked = $conn->fetchAssociative(
            'SELECT LOWER(HEX(id)) AS id FROM hollywool_kit_recipe WHERE id = UNHEX(:id) LIMIT 1 FOR UPDATE',
            ['id' => $recipeId],
        );
        if ($locked === false || !isset($locked['id'])) {
            // The recipe vanished between listing and locking: nothing to append to.
            return [];
        }

        // PR #2423: the source guard runs a second time on fresh state inside this
        // transaction, after the recipe row lock. The custom fields are re-read
        // blocking (SELECT ... FOR UPDATE on the pattern product's product_translation
        // row, taken after the recipe row lock - see fetchPatternCustomFields): a
        // plain read there would serve the transaction's read view, which can be older
        // than the lock, and a parallel draft save would race the append. The repeat
        // protects the options and the revision - a colour written between the first
        // comparison and this repeat describes the skein itself and stays written (the
        // class docblock). A divergence that landed between the first check and the
        // lock stops the append here instead of extending a role that no longer
        // matches, and a parent that joined the fresh compile unrepresented has its
        // candidates skipped here exactly like in the first comparison (one count
        // per role per run, shared with it).
        $freshCustomFields = $this->fetchPatternCustomFields((string) $recipe['pattern_product_id'], $conn);
        $freshRoles = [];
        foreach ($this->fetchYarnRoles($recipeId, $conn) as $freshRole) {
            $freshRoles[(string) $freshRole['id']] = $freshRole;
        }
        $verifiedSource = $this->verifiedSource($recipe);

        $addedByRole = [];
        foreach ($candidates as $candidate) {
            $roleKey = (string) $candidate['role_key'];
            $roleRow = $freshRoles[(string) $candidate['role_id']] ?? null;
            $source = $roleRow === null || $freshCustomFields === null ? null
                : $this->mapper->yarnRoleSourceOptions($freshCustomFields, $verifiedSource, (string) $recipe['recipe_key'], $roleKey);
            if ($source === null) {
                // The fresh custom fields no longer compile into this role: the recipe
                // is not extended on state that already changed under the lock.
                ++$this->stats['roles_not_matching_source'];

                continue;
            }
            $plan = $this->roleAppendPlan($conn, $roleRow, (string) $candidate['role_id'], $source);
            if ($plan['mismatch'] !== null) {
                $this->noteRoleSourceMismatch((string) $recipe['recipe_key'], $roleKey, $plan['mismatch'], (string) $candidate['role_id']);

                continue;
            }
            if ($plan['sourceMismatch']) {
                // Review round 2 of #2423: a parent that is unrepresented on the fresh
                // state loses only its own candidates here too (the plan dropped them
                // from missing), so it cannot smuggle its shades in through the lock,
                // and the represented parents' candidates below are still inserted.
                $this->noteRoleSourceMismatch((string) $recipe['recipe_key'], $roleKey, 'source', (string) $candidate['role_id']);
            }
            // Fresh candidates: the plan re-read the saved options inside this
            // transaction (append-only and idempotent even against a concurrent
            // writer that appended the same shade first) and recomputed the active
            // children of the parent sources the recipe compiles to NOW, so only
            // candidates that are still missing on the fresh compile are inserted:
            // a parent replaced by an explicit leaf list or by another parent, or a
            // shade deactivated in the meantime, inserts nothing and bumps no
            // revision.
            $stillMissing = array_values(array_filter(
                $candidate['missing'],
                static fn (string $pid): bool => \in_array($pid, $plan['missing'], true),
            ));
            $inserted = [];
            foreach ($stillMissing as $variantId) {
                // Plain INSERT, same columns and defaults as hollywool:kit:add-option writes for
                // yarn. A conflict on uniq (role_id, product_id) throws and rolls the recipe back;
                // nothing existing is ever overwritten.
                $rows = $conn->executeStatement(
                    'INSERT INTO hollywool_kit_recipe_role_option (id, role_id, product_id, needle_mm, needle_length_cm, sort)
                     VALUES (UNHEX(:id), UNHEX(:role), UNHEX(:product), NULL, NULL, 0)',
                    ['id' => Uuid::randomHex(), 'role' => $candidate['role_id'], 'product' => $variantId],
                );
                if ($rows === 1) {
                    $inserted[] = $variantId;
                }
            }
            if ($inserted !== []) {
                $addedByRole[$candidate['role_key']] = $inserted;
            }
        }

        if ($addedByRole !== []) {
            // Options decide what the buyer can pick: a page open before the change must
            // not add against the old list (same bump as add-option).
            $conn->executeStatement(
                'UPDATE hollywool_kit_recipe SET revision = revision + 1, updated_at = UTC_TIMESTAMP(3) WHERE id = UNHEX(:id)',
                ['id' => $recipeId],
            );
        }

        return $addedByRole;
    }

    private function patternProductActive(string $productId): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COALESCE(p.active, 0) FROM product p WHERE p.id = UNHEX(:pattern) AND p.version_id = UNHEX(:ver) LIMIT 1',
            ['pattern' => $productId, 'ver' => Defaults::LIVE_VERSION],
        ) === 1;
    }

    /** @return list<array{id: string, role_key: string, quantity: int}> */
    private function fetchYarnRoles(string $recipeId, ?Connection $conn = null): array
    {
        return ($conn ?? $this->connection)->fetchAllAssociative(
            "SELECT LOWER(HEX(id)) AS id, role_key, quantity
             FROM hollywool_kit_recipe_role
             WHERE recipe_id = UNHEX(:recipe) AND kind = 'yarn'
             ORDER BY sort",
            ['recipe' => $recipeId],
        );
    }

    /** @var array<string, array<string, mixed>|null> */
    private array $customFieldsCache = [];

    /** @var array<string, int> */
    private array $stats = [];

    /** @var int measurements attempted in the current run: new shades plus line calibration (MAX_MEASURES bound) */
    private int $measuresUsed = 0;

    /** @var int measured colours written in the current run (MAX_WRITES bound) */
    private int $writesUsed = 0;

    /** @var array<string, array{oklab: ?list<float>, reason: ?string}> variant id => per-run measurement outcome */
    private array $measureOutcomes = [];

    /** @var array<string, array{ok: bool, reason: ?string, count: int, median: ?float, max: ?float}> parent id => per-run line verdict */
    private array $lineVerdicts = [];

    /** @var array<string, bool> role ids already counted as role_source_mismatch in this run (once per role, not per pass) */
    private array $sourceMismatchCounted = [];

    /**
     * The pattern product's custom fields (the draft the recipe compiles from) in the
     * system language. Outside a transaction a plain read, cached per run. Inside the
     * write transaction - after the recipe row lock - a locking read: SELECT ... FOR
     * UPDATE on the product_translation row. A plain read there would serve the
     * transaction's read view, which can be older than the recipe lock (a just-saved
     * draft would be missed), and a parallel draft save would race the append; the
     * locking read sees the latest committed draft and holds the row until the
     * transaction ends, so the append and the revision bump run on state nobody
     * changes under them. Lock order: recipe row first, product_translation row
     * second (the colour write path takes the product row first, then
     * product_translation - nothing in the plugin takes the translation row before
     * the recipe row).
     *
     * @param string      $patternProductId
     * @param ?Connection $conn the write transaction's connection: bypasses the per-run
     *                          cache and reads the fields fresh, blocking, inside the
     *                          transaction (the second source-guard run)
     *
     * @return array<string, mixed>|null
     */
    private function fetchPatternCustomFields(string $patternProductId, ?Connection $conn = null): ?array
    {
        if ($conn === null && \array_key_exists($patternProductId, $this->customFieldsCache)) {
            return $this->customFieldsCache[$patternProductId];
        }
        $raw = ($conn ?? $this->connection)->fetchOne(
            'SELECT pt.custom_fields
             FROM product_translation pt
             WHERE pt.product_id = UNHEX(:id) AND pt.product_version_id = UNHEX(:ver) AND pt.language_id = UNHEX(:lang)
             LIMIT 1' . ($conn !== null ? ' FOR UPDATE' : ''),
            ['id' => $patternProductId, 'ver' => Defaults::LIVE_VERSION, 'lang' => Defaults::LANGUAGE_SYSTEM],
        );
        $decoded = \is_string($raw) ? json_decode($raw, true) : null;
        $customFields = \is_array($decoded) ? $decoded : null;
        $this->customFieldsCache[$patternProductId] = $customFields;

        return $customFields;
    }

    /** @return list<string> */
    private function fetchRoleOptionProductIds(Connection $conn, string $roleId): array
    {
        return $conn->fetchFirstColumn(
            'SELECT LOWER(HEX(product_id))
             FROM hollywool_kit_recipe_role_option
             WHERE role_id = UNHEX(:role)',
            ['role' => $roleId],
        );
    }

    /**
     * Read-only verification of stored shade colours: re-measures up to $limit variants
     * that already carry hollywool_shade_oklab in a yarn role of some kit and reports the
     * distance between the stored and the freshly measured value, label-gate metrics
     * (`coverage`, `tint`, `dark_share`, `auto_ok`), and summary totals (`needs_review`,
     * `auto_ok`, plus per-line breakdown), so the owner sees which lines are calibrated.
     * Writes nothing.
     *
     * @return array{rows: list<array<string, mixed>>, summary: array<string, int|float|null|array<string, array<string, int|float|null>>>}
     */
    public function verifyColours(int $limit): array
    {
        // LIMIT is an integer literal in the SQL: DBAL binds parameters as strings, and
        // MySQL with emulated prepared statements rejects LIMIT 'N'. $limit is already
        // int; the clamp only guards against a negative value.
        $rows = $this->connection->fetchAllAssociative(
            'SELECT t.pid AS pid, t.parent AS parent, t.saved AS saved FROM (
                SELECT DISTINCT LOWER(HEX(ro.product_id)) AS pid,
                       LOWER(HEX(p.parent_id)) AS parent,
                       JSON_EXTRACT(pt.custom_fields, \'$.hollywool_shade_oklab\') AS saved
                FROM hollywool_kit_recipe_role_option ro
                JOIN hollywool_kit_recipe_role r ON r.id = ro.role_id
                JOIN product p ON p.id = ro.product_id AND p.version_id = UNHEX(:ver)
                JOIN product_translation pt ON pt.product_id = ro.product_id
                     AND pt.product_version_id = UNHEX(:ver) AND pt.language_id = UNHEX(:lang)
                WHERE r.kind = \'yarn\' AND pt.custom_fields IS NOT NULL
                      AND JSON_EXTRACT(pt.custom_fields, \'$.hollywool_shade_oklab\') IS NOT NULL
            ) t
            ORDER BY t.pid
            LIMIT ' . max(0, $limit),
            ['ver' => Defaults::LIVE_VERSION, 'lang' => Defaults::LANGUAGE_SYSTEM],
        );

        $out = [];
        $deltas = [];
        $needsReview = 0;
        $autoOk = 0;
        // Deltas grouped by line (the stored colour's parent product): the summary shows
        // the owner which lines are calibrated and which are not.
        $deltasByLine = [];
        $linesSeen = [];
        foreach ($rows as $row) {
            $pid = (string) $row['pid'];
            $line = \is_string($row['parent'] ?? null) && $row['parent'] !== ''
                ? strtolower($row['parent'])
                : '';
            $linesSeen[$line] = true;
            $saved = json_decode((string) ($row['saved'] ?? ''), true);
            $saved = \is_array($saved) && array_is_list($saved) && \count($saved) === 3
                ? array_map(static fn (mixed $v): float => (float) $v, $saved)
                : null;
            $item = [
                'id' => $pid,
                'saved' => $saved,
                'measured' => null,
                'delta_ok' => null,
                'path' => null,
                'coverage' => null,
                'tint' => null,
                'dark_share' => null,
                'confidence' => null,
                'needs_review' => null,
                'auto_ok' => null,
                'reason' => null,
            ];
            $cover = $this->fetchVariantCover($pid);
            $mediaPath = $cover['path'] ?? null;
            $image = $mediaPath === null ? null : $this->loader->loadByMediaPath($mediaPath);
            if ($image === null) {
                $item['reason'] = $mediaPath === null ? 'no_photo' : 'load_failed';
                $out[] = $item;

                continue;
            }
            $res = $this->meter->measure($image[0], $image[1], $image[2], $image[3] ?? null);
            $item['path'] = $res['path'];
            $item['coverage'] = $res['coverage'];
            $item['tint'] = $res['tint'] === null ? null : round($res['tint'], 2);
            $item['dark_share'] = $res['dark_share'] === null ? null : round($res['dark_share'], 4);
            $item['confidence'] = $res['confidence'];
            $item['needs_review'] = $res['needs_review'];
            $item['auto_ok'] = $res['auto_ok'];
            if ($res['needs_review']) {
                ++$needsReview;
            }
            if ($res['auto_ok']) {
                ++$autoOk;
            }
            if ($res['oklab'] === null) {
                $item['reason'] = 'refused:' . $res['reason'];
                $out[] = $item;

                continue;
            }
            $measured = [
                round($res['oklab'][0], 5),
                round($res['oklab'][1], 5),
                round($res['oklab'][2], 5),
            ];
            $item['measured'] = $measured;
            if ($saved !== null) {
                $item['delta_ok'] = round(self::oklabDistance($measured, $saved), 2);
                $deltas[] = (float) $item['delta_ok'];
                $deltasByLine[$line][] = (float) $item['delta_ok'];
            }
            $out[] = $item;
        }

        $median = self::medianOf($deltas);
        $lines = [];
        foreach (array_keys($linesSeen) as $line) {
            $lineDeltas = $deltasByLine[$line] ?? [];
            $lineMedian = self::medianOf($lineDeltas);
            $lines[$line] = [
                'count' => \count($lineDeltas),
                'median_delta_ok' => $lineMedian === null ? null : round($lineMedian, 2),
                'max_delta_ok' => $lineDeltas === [] ? null : round(max($lineDeltas), 2),
            ];
        }
        ksort($lines);

        return [
            'rows' => $out,
            'summary' => [
                'count' => \count($out),
                'with_delta' => \count($deltas),
                'median_delta_ok' => $median === null ? null : round($median, 2),
                'max_delta_ok' => $deltas === [] ? null : round(max($deltas), 2),
                'needs_review' => $needsReview,
                'auto_ok' => $autoOk,
                'lines' => $lines,
            ],
        ];
    }
}
