<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\YarnSubstitute;

use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;

/**
 * Yarn substitute matcher shared by the PDP slider and guide pages.
 *
 * Category, stock, fiber family, gauge and normalized meterage are hard gates.
 * Compatible candidates are ranked by closeness and limited only afterwards.
 */
class YarnSubstituteMatcher
{
    private const YARN_CATEGORY_ID = '019db030f3157085bb9f466790c4c4a5';

    private const GAUGE_MIN_FIELD = 'hollywool_yarn_specs_gauge_stitches_min_per_10cm';
    private const GAUGE_MAX_FIELD = 'hollywool_yarn_specs_gauge_stitches_max_per_10cm';
    private const COMPOSITION_FIELD = 'hollywool_yarn_specs_composition';

    /**
     * Exact means identical: every fibre share must match the source exactly
     * (EU-UI-08, owner 2026-10-07 — was ±10 pp). The shop tells knitters these
     * yarns have an IDENTICAL fiber composition, so a 55/45 blend next to a
     * 50/50 source is a close substitute with a shown difference, never an
     * exact match. Rounding noise in supplier percentages travels with the
     * close tier and its «Differs by: composition» line.
     */
    private const EXACT_FIBER_TOLERANCE_PP = 0.0;

    /**
     * The close tier is for a yarn a knitter would actually accept, not for filling the
     * page. Beyond this gap in any single fibre it is a different yarn and belongs nowhere
     * on the guide: an empty section is a fair answer, six stretched ones are not.
     */
    private const FIBRE_SHARE_GAP_PP = 25.0;
    private const FIBRE_JACCARD_MIN = 0.5;
    private const METERS_PER_100G_TOLERANCE = 0.10;
    private const DOMINANT_SHARE_PP = 50.0;
    private const CHARACTER_SHARE_PP = 30.0;
    private const FIBRE_CLASSES = [
        'animal' => ['wool', 'merino', 'alpaca', 'mohair', 'cashmere', 'yak', 'camel', 'angora', 'silk'],
        'plant' => ['cotton', 'linen', 'hemp', 'bamboo', 'viscose'],
    ];

    private const NEEDLE_MIN_FIELD = 'hollywool_yarn_specs_needle_size_min';
    private const NEEDLE_MAX_FIELD = 'hollywool_yarn_specs_needle_size_max';

    private const FIBER_ALIASES = [
        // Merino is its own fibre, not a synonym for wool. Folding them together let a
        // 100% Bluefaced Leicester sit on the page as an exact match for 100% merino - same
        // gauge, same metres, entirely different yarn in the hand and in the wash. Listed
        // first so "merino wool" resolves to merino, not to wool.
        'merino' => ['merino', 'меринос'],
        'wool' => ['wool', 'wolle', 'schurwolle', 'laine', 'шерсть'],
        'alpaca' => ['alpaca', 'alpaka', 'alpaga', 'альпака'],
        'cotton' => ['cotton', 'baumwolle', 'coton', 'хлопок'],
        'cashmere' => ['cashmere', 'kaschmir', 'cachemire', 'кашемир'],
        'silk' => ['silk', 'seide', 'soie', 'шелк', 'шёлк'],
        'linen' => ['linen', 'leinen', 'lin', 'лён'],
        'mohair' => ['mohair', 'мохер'],
        // 'polyacryl' spelled out: the boundary rule that stopped "Baumwolle" being wool
        // also stopped "Polyacryl" being acrylic, and the supplier writes it that way on
        // 471 rows. Compounds belong in the dictionary, not in the matching rule.
        'acrylic' => ['acrylic', 'acryl', 'polyacryl', 'polyacrylic', 'акрил', 'полиакрил'],
        'viscose' => ['viscose', 'viskose', 'lyocell', 'tencel', 'modal', 'rayon', 'вискоза', 'лиоцелл', 'модал'],
        'polyester' => ['polyester', 'polybutylenterephthalat', 'полиэстер'],
        'elastane' => ['elastane', 'elasthan', 'elastodien', 'spandex', 'эластан'],
        'nylon' => ['nylon', 'polyamide', 'polyamid', 'нейлон', 'полиамид'],
        'bamboo' => ['bamboo', 'bambus', 'бамбук'],
        'yak' => ['yak', 'як'],
        'camel' => ['camel', 'kamel', 'chameau', 'верблюд'],
        'angora' => ['angora', 'ангора'],
        'hemp' => ['hemp', 'hanf', 'конопля'],
    ];

    private const LIVE_VERSION_HEX = '0fa91ce3e96a4bc2be4bd9ce752c3425';

    /** Exact property group names parsed by parsePropertySpecs() (utf8mb4_unicode_ci in MariaDB). */
    private const SPEC_PROPERTY_GROUPS = [
        'composition', 'zusammensetzung', 'состав', 'material', 'материал',
        'gauge', 'yarn gauge', 'maschenprobe', 'плотность вязания', 'плотность пряжи', 'maschenprobe (10x10 cm)',
        'needle size', 'nadelstärke', 'размер спиц', 'needles', 'спицы', 'спицы, мм',
        'yarn weight (cyc)',
        'yarn meterage', 'lauflänge', 'метраж пряжи', 'length', 'длина нити', 'метраж',
        'sales unit', 'yarn ball weight', 'gewicht', 'вес мотка', 'вес', 'масса', 'unit weight', 'weight per ball',
    ];

    /** @var array<string, array<string, mixed>> */
    private array $propertySpecsCache = [];

    private bool $sharedPoolEnabled = false;

    /** @var array<string, array<string, mixed>>|null Candidate id => specs, only inside withSharedPool(). */
    private ?array $sharedPool = null;

    /**
     * Uses Admin EntityRepository (system context) — sales_channel.repository
     * returns NULL customFields in non-default language contexts (DE/RU),
     * which breaks the composition/gauge filters.
     */
    public function __construct(
        private readonly EntityRepository $productRepository,
        private readonly \Doctrine\DBAL\Connection $connection
    ) {
    }

    /**
     * Find in-stock parent yarns that pass the shared compatibility gates.
     * Uses Admin context (system) so customFields are visible in all locales.
     *
     * @param ProductEntity $source The yarn to find substitutes for
     * @param int $limit Max number of substitutes to return
     * @return ProductCollection
     */
    /**
     * Kept for callers that only need "is there anything at all" — the sitemap subscriber
     * and the hub both ask that question. Both tiers share the same ranking.
     */
    public function findSubstitutes(ProductEntity $source, int $limit = 6): ProductCollection
    {
        if ($limit <= 0) {
            return new ProductCollection();
        }

        return $this->mergeTiers($source, $this->findTiers($source, $limit, true), $limit);
    }

    /**
     * One ranked list out of findSubstituteTiers(). Each tier holds its best $limit yarns, so the
     * best $limit of both are among them: a page that shows the tiers gets findSubstitutes()
     * without reading the candidate pool a second time.
     *
     * @param array{exact: ProductCollection, close: ProductCollection} $tiers
     */
    public function mergeTiers(ProductEntity $source, array $tiers, int $limit = 6): ProductCollection
    {
        $fields = $source->getTranslated()['customFields'] ?? $source->getCustomFields() ?? [];
        $fields = $this->fillMissingSpecs($fields, $this->loadSpecsFromPropertyGroups($source->getParentId() ?? $source->getId()));
        $fields['name'] = $source->getTranslated()['name'] ?? $source->getName() ?? '';
        $ranked = [];
        foreach ([$tiers['exact'], $tiers['close']] as $collection) {
            foreach ($collection as $entity) {
                $ranked[] = ['entity' => $entity, 'rank' => $this->classifyCandidate($fields, $entity->getCustomFields() ?? [])['rank']];
            }
        }
        usort($ranked, static fn(array $a, array $b) => ($a['rank'] <=> $b['rank'])
            ?: strcmp($a['entity']->getProductNumber(), $b['entity']->getProductNumber()));
        return new ProductCollection(array_map(static fn(array $row) => $row['entity'], array_slice($ranked, 0, $limit)));
    }

    /**
     * Substitutes split by how much the shop is willing to claim about them.
     *
     * @return array{exact: ProductCollection, close: ProductCollection, differsBy: array<string, list<array<string, mixed>>>}
     */
    public function findSubstituteTiers(ProductEntity $source, int $limit = 6): array
    {
        return $this->findTiers($source, $limit, false);
    }

    /** @return array<string, mixed>|null null when the source has no comparable facts */
    private function comparableSourceFields(ProductEntity $source): ?array
    {
        $translated = $source->getTranslated();
        $fields = $translated['customFields'] ?? $source->getCustomFields() ?? [];
        $fields = $this->fillMissingSpecs($fields, $this->loadSpecsFromPropertyGroups($source->getParentId() ?? $source->getId()));
        $fields['name'] = $translated['name'] ?? $source->getName() ?? '';
        $invariants = $this->extractInvariants($fields);

        return $invariants === null || $this->extractFiberList($invariants['composition']) === [] ? null : $fields;
    }

    /** @return array<string, mixed> */
    private function candidateFields(ProductEntity $candidate): array
    {
        $cFields = $candidate->getCustomFields() ?? [];
        $cFields = $this->fillMissingSpecs($cFields, $this->loadSpecsFromPropertyGroups($candidate->getId()));
        $cFields['name'] = $candidate->getTranslated()['name'] ?? $candidate->getName() ?? '';

        return $cFields;
    }

    /** Page the entire eligible pool: a limit before ranking hides better matches. */
    private function loadCandidatePool(?ProductEntity $source): ProductCollection
    {
        $candidateLimit = 200;
        $criteria = $this->buildCandidateCriteria($source, $candidateLimit);
        $collection = new ProductCollection();
        for ($offset = 0; ; $offset += $candidateLimit) {
            $criteria->setOffset($offset);
            $batch = $this->productRepository->search($criteria, Context::createDefaultContext())->getEntities();
            foreach ($batch as $candidate) {
                $collection->add($candidate);
            }
            if ($batch->count() < $candidateLimit) {
                break;
            }
        }
        $this->loadSpecsFromPropertyGroupsBatch(array_values($collection->getIds()));

        return $collection;
    }

    protected function findTiers(ProductEntity $source, int $limit, bool $combinedLimit): array
    {
        if ($limit <= 0) {
            return $this->emptyTiers();
        }
        $sourceFields = $this->comparableSourceFields($source);
        if ($sourceFields === null) {
            return $this->emptyTiers();
        }

        $collection = $this->loadCandidatePool($source);
        $graded = [];
        $differsBy = [];

        foreach ($collection as $candidate) {
            $cFields = $this->candidateFields($candidate);
            $verdict = $this->classifyCandidate($sourceFields, $cFields);
            if ($verdict === null) {
                continue;
            }

            $translated = $candidate->getTranslated();
            $translated['customFields'] = $cFields;
            $candidate->setTranslated($translated);
            $candidate->setCustomFields($cFields);

            $graded[] = ['entity' => $candidate, 'verdict' => $verdict];
            $differsBy[$candidate->getId()] = $verdict['differsBy'];
        }

        usort($graded, static fn(array $a, array $b) => ($a['verdict']['rank'] <=> $b['verdict']['rank'])
            ?: strcmp($a['entity']->getProductNumber(), $b['entity']->getProductNumber()));

        $exact = new ProductCollection();
        $close = new ProductCollection();
        foreach ($graded as $row) {
            $isExact = $row['verdict']['tier'] === 'exact';
            $target = $isExact ? $exact : $close;
            if ($combinedLimit && $exact->count() + $close->count() >= $limit) {
                break;
            }
            if ($target->count() >= $limit) {
                continue;
            }
            $target->add($row['entity']);
        }

        $ids = array_merge(array_values($exact->getIds()), array_values($close->getIds()));
        if ($ids !== []) {
            $criteria = $this->buildCriteria($source, count($ids));
            $criteria->setIds($ids);
            $hydrated = $this->productRepository->search($criteria, Context::createDefaultContext())->getEntities();
            foreach ([$exact, $close] as $tier) {
                foreach ($tier as $candidate) {
                    $entity = $hydrated->get($candidate->getId());
                    if ($entity !== null) {
                        $translated = $entity->getTranslated();
                        $translated['customFields'] = $candidate->getCustomFields();
                        $entity->setTranslated($translated);
                        $entity->setCustomFields($candidate->getCustomFields());
                        $tier->set($entity->getId(), $entity);
                    } else {
                        $tier->remove($candidate->getId());
                    }
                }
            }
        }

        return ['exact' => $exact, 'close' => $close, 'differsBy' => $differsBy];
    }

    /**
     * Whether findSubstitutes() would return anything, without ranking or loading cards.
     * The sitemap asks this for every yarn of every language. A yarn sold out within the
     * seconds of one pass stays listed until the next daily sitemap; the page itself
     * re-checks and answers noindex.
     */
    public function hasSubstitutes(ProductEntity $source): bool
    {
        $sourceFields = $this->comparableSourceFields($source);
        if ($sourceFields === null) {
            return false;
        }

        $pool = $this->sharedPool;
        if ($pool === null) {
            $pool = [];
            foreach ($this->loadCandidatePool($this->sharedPoolEnabled ? null : $source) as $candidate) {
                $pool[$candidate->getId()] = $this->candidateFields($candidate);
            }
            if ($this->sharedPoolEnabled) {
                $this->sharedPool = $pool;
            }
        }

        foreach ($pool as $id => $candidateFields) {
            // The shared pool holds every yarn, so the source line is excluded here.
            if ((string) $id === $source->getId() || (string) $id === $source->getParentId()) {
                continue;
            }
            if ($this->classifyCandidate($sourceFields, $candidateFields) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read the candidate pool once for all hasSubstitutes() calls made by $build. The pool is
     * dropped afterwards: a queue worker lives for hours and must see fresh stock next time.
     */
    public function withSharedPool(callable $build): mixed
    {
        $this->sharedPoolEnabled = true;
        $this->sharedPool = null;
        try {
            return $build();
        } finally {
            $this->sharedPoolEnabled = false;
            $this->sharedPool = null;
        }
    }

    public function computeYardage50g(array $customFields): float
    {
        $yardage = (float) ($customFields['hollywool_yarn_specs_yardage_meters'] ?? 0);
        $weight = $this->ballWeight($customFields) ?? 0.0;

        if ($yardage > 0 && $weight > 0) {
            return ($yardage / $weight) * 50.0;
        }

        return 0.0;
    }

    public function ballWeight(array $fields): ?float
    {
        foreach (['ball_weight_grams', 'skein_weight_grams', 'weight_grams'] as $key) {
            $value = $this->scalarFloat($fields, 'hollywool_yarn_specs_' . $key);
            if ($value !== null && $value > 0) {
                return $value;
            }
        }
        return null;
    }

    public function cyc(array $fields): ?int
    {
        $value = $this->scalarFloat($fields, 'hollywool_yarn_specs_yarn_weight');
        return $value !== null && $value >= 0 && $value <= 7 && floor($value) === $value ? (int) $value : null;
    }

    /**
     * Alias hit on a word boundary, not anywhere inside a word: "Baumwolle" contains
     * "wolle" and is cotton, not wool. Naive substring matching filed it as both.
     */
    private function mentionsFiber(string $haystack, string $alias): bool
    {
        return preg_match('/\b' . preg_quote($alias, '/') . '\b/u', $haystack) === 1;
    }

    public function extractFiberList(string $composition): array
    {
        $compLower = $this->normalizeFrenchFibers($composition);
        $fibers = [];

        foreach (self::FIBER_ALIASES as $canonical => $aliases) {
            foreach ($aliases as $alias) {
                if ($this->mentionsFiber($compLower, $alias)) {
                    $fibers[] = $canonical;
                    break;
                }
            }
        }

        return $fibers;
    }

    /**
     * @return array{exact: ProductCollection, close: ProductCollection, differsBy: array<string, list<array<string, mixed>>>}
     */
    private function emptyTiers(): array
    {
        return ['exact' => new ProductCollection(), 'close' => new ProductCollection(), 'differsBy' => []];
    }

    /**
     * Fibre shares as percentages, keyed by canonical fibre.
     * Returns [] when the string cannot be read as a full composition — a blend we cannot
     * parse must never be presented as an exact match on the strength of a guess.
     *
     * @return array<string, float>
     */
    public function compositionShares(string $composition): array
    {
        $composition = $this->normalizeFrenchFibers($composition);
        if (!preg_match_all('/(\d{1,3}(?:[.,]\d+)?)\s*%\s*([\p{L}\/™()\- ]{2,25})/u', $composition, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $shares = [];
        foreach ($matches as $match) {
            $percent = (float) str_replace(',', '.', $match[1]);
            $word = mb_strtolower(trim($match[2]));
            foreach (self::FIBER_ALIASES as $canonical => $aliases) {
                foreach ($aliases as $alias) {
                    if ($this->mentionsFiber($word, $alias)) {
                        $shares[$canonical] = ($shares[$canonical] ?? 0.0) + $percent;
                        continue 3;
                    }
                }
            }
        }

        $sum = array_sum($shares);
        if ($shares === [] || $sum < 95.0 || $sum > 105.0) {
            return [];
        }

        return $shares;
    }

    /**
     * Largest gap between the two compositions, in percentage points, or null when either
     * side cannot be parsed into shares.
     */
    public function fiberShareDistance(array $sourceShares, array $candidateShares): ?float
    {
        if ($sourceShares === [] || $candidateShares === []) {
            return null;
        }

        $worst = 0.0;
        foreach (array_unique(array_merge(array_keys($sourceShares), array_keys($candidateShares))) as $fiber) {
            $worst = max($worst, abs(($sourceShares[$fiber] ?? 0.0) - ($candidateShares[$fiber] ?? 0.0)));
        }

        return $worst;
    }

    /** Diagnostic total; -1 marks an invalid percentage token. */
    public function compositionPercentageTotal(string $composition): ?float
    {
        $composition = $this->normalizeFrenchFibers($composition);
        if (!preg_match_all('/([\\p{L}\\p{N}_+\\-]*\\d+(?:[.,]\\d+)?)\\s*%/u', $composition, $matches)) {
            return null;
        }
        $total = 0.0;
        foreach ($matches[1] as $token) {
            if (!preg_match('/^\\d+(?:[.,]\\d+)?$/D', $token)) {
                return -1.0;
            }
            $percent = (float) str_replace(',', '.', $token);
            if ($percent > 100) {
                return -1.0;
            }
            $total += $percent;
        }
        return $total;
    }

    /**
     * Shares keyed by the RAW matched fibre word, lowercased and sorted — the exact tier’s
     * identity test (fixup #1619): the alias table folds the viscose family (viscose,
     * lyocell, tencel, modal, rayon) into one substitution class, so comparing canonical
     * shares alone calls «50% Viscose, 50% Lyocell» identical to «90% Viscose, 10%
     * Lyocell». The page promises an identical fiber composition: each distinct label
     * must carry the same share.
     *
     * @return array<string, float>
     */
    public function fiberWordShares(string $composition): array
    {
        $composition = $this->normalizeFrenchFibers($composition);
        if (!preg_match_all('/(\d{1,3}(?:[.,]\d+)?)\s*%\s*([\p{L}\/™()\- ]{2,25})/u', $composition, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $shares = [];
        foreach ($matches as $match) {
            $percent = (float) str_replace(',', '.', $match[1]);
            $word = mb_strtolower(trim($match[2]));
            foreach (self::FIBER_ALIASES as $aliases) {
                foreach ($aliases as $alias) {
                    if ($this->mentionsFiber($word, $alias)) {
                        $shares[$alias] = ($shares[$alias] ?? 0.0) + $percent;
                        break 2;
                    }
                }
            }
        }

        ksort($shares);

        return $shares;
    }

    /** Resolve compounds before generic laine; keep unsupported lambswool unsupported. */
    private function normalizeFrenchFibers(string $composition): string
    {
        // Invalid UTF-8 is unreadable too; check before mb_strtolower, which replaces bad
        // bytes with "?" and would hide them.
        if (!mb_check_encoding($composition, 'UTF-8')) {
            return '';
        }
        $text = mb_strtolower($composition);
        // A format control (\p{Cf}) or any Unicode Default_Ignorable_Code_Point (including
        // unassigned reserved ones) makes the composition ambiguous: deleting it glues
        // "merino<ZWSP>wool", turning it into a space splits "mé<ZWSP>rinos" into wool.
        // Treat such a composition as unreadable: no fibres, so never a substitute.
        // Catalogue check 07.11.2026: 0 of 6256 compositions contain one.
        $invisible = preg_match(
            '/[\p{Cf}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}'
            . '\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}'
            . '\x{FFA0}\x{FFF0}-\x{FFF8}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]/u',
            $text
        );
        if ($invisible !== 0) {
            // 1 = found, false = invalid UTF-8: both unreadable.
            return '';
        }
        // Allow-list instead of chasing more deny-lists: letters, marks, digits, Unicode
        // White_Space and the punctuation a composition uses. Anything else (U+FFFD, NUL,
        // other controls, symbols, private use) makes the parser keep a prefix such as
        // "laine mé" and read it as wool. Catalogue 07.11.2026 uses only % , ( ) [ ] " ™.
        $foreign = preg_match(
            '/[^\p{L}\p{M}\p{N}\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}'
            . '\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}%,.;:\/()\[\]"\x{0027}\x{2019}+&\-\x{2122}\x{00AE}]/u',
            $text
        );
        if ($foreign !== 0) {
            return '';
        }
        $text = preg_replace('/[\p{Zs}\t]+/u', ' ', $text) ?? $text;

        // Any whitespace or control character between the words must not split
        // "laine mérinos" into wool + merino.
        return preg_replace_callback(
            '/\b(?:laine[\s\p{Z}\p{Cc}]+m[ée]rinos|m[ée]rinos|laine[\s\p{Z}\p{Cc}]+d[\x{0027}\x{2019}]agneau)\b/u',
            static fn(array $match): string => str_contains($match[0], 'agneau') ? 'lambswool' : 'merino',
            $text
        ) ?? $text;
    }

    /**
     * Decide whether a candidate is an exact substitute, a close one, or neither, and say
     * what differs. Lower score is better inside a tier.
     *
     * @param array<string, mixed> $sourceFields
     * @param array<string, mixed> $candidateFields
     * @return array{tier: string, score: float, rank: list<float>, differsBy: list<array<string, mixed>>}|null
     */
    public function classifyCandidate(array $sourceFields, array $candidateFields): ?array
    {
        if (($sourceFields['conflicts'] ?? []) !== [] || ($candidateFields['conflicts'] ?? []) !== []) {
            return null;
        }
        $source = $this->extractInvariants($sourceFields);
        $candidate = $this->extractInvariants($candidateFields);
        if ($source === null || $candidate === null) {
            return null;
        }
        $sourceShares = $this->compositionShares($source['composition']);
        $candidateShares = $this->compositionShares($candidate['composition']);
        $shareDistance = $this->fiberShareDistance($sourceShares, $candidateShares);
        if ($shareDistance === null || $shareDistance > self::FIBRE_SHARE_GAP_PP) {
            return null;
        }
        $union = array_unique(array_merge(array_keys($sourceShares), array_keys($candidateShares)));
        $intersection = array_intersect(array_keys($sourceShares), array_keys($candidateShares));
        if (count($intersection) / count($union) < self::FIBRE_JACCARD_MIN) {
            return null;
        }
        $sourceClass = $this->dominantClass($sourceShares);
        $candidateClass = $this->dominantClass($candidateShares);
        if ($sourceClass !== null && $candidateClass !== null && $sourceClass !== $candidateClass) {
            return null;
        }
        if ($this->hasCharacter($sourceFields, $sourceShares) !== $this->hasCharacter($candidateFields, $candidateShares)) {
            return null;
        }
        $sourceWeight = $this->cyc($sourceFields);
        $candidateWeight = $this->cyc($candidateFields);
        if ($sourceWeight !== null && $candidateWeight !== null && $sourceWeight !== $candidateWeight) {
            return null;
        }
        $sourceMeters = $this->computeYardage50g($sourceFields) * 2.0;
        $candidateMeters = $this->computeYardage50g($candidateFields) * 2.0;
        if (abs($candidateMeters - $sourceMeters) > $sourceMeters * self::METERS_PER_100G_TOLERANCE + 1e-9) {
            return null;
        }
        $gaugeDistance = null;
        if ($source['gauge_min'] > 0 && $source['gauge_max'] > 0) {
            if ($candidate['gauge_min'] <= 0 || $candidate['gauge_max'] <= 0
                || !$this->gaugeRangesOverlap($source['gauge_min'], $source['gauge_max'], $candidate['gauge_min'], $candidate['gauge_max'])) {
                return null;
            }
            $gaugeDistance = abs(($source['gauge_min'] + $source['gauge_max'] - $candidate['gauge_min'] - $candidate['gauge_max']) / 2.0);
        }
        $sourceNeedles = $this->needleRange($sourceFields);
        $candidateNeedles = $this->needleRange($candidateFields);
        if ($sourceNeedles !== null && $candidateNeedles !== null
            && !$this->gaugeRangesOverlap(...array_merge($sourceNeedles, $candidateNeedles))) {
            return null;
        }
        $wordsDiffer = $this->fiberWordShares($source['composition']) !== $this->fiberWordShares($candidate['composition']);
        $exact = $shareDistance <= self::EXACT_FIBER_TOLERANCE_PP && !$wordsDiffer;
        return [
            'tier' => $exact ? 'exact' : 'close',
            'score' => $gaugeDistance ?? 0.0,
            'rank' => [$gaugeDistance ?? 0.0, abs($candidateMeters - $sourceMeters), $shareDistance],
            'differsBy' => $exact ? [] : [[
                'code' => 'composition', 'from' => $source['composition'], 'to' => $candidate['composition'],
            ]],
        ];
    }

    public function dominantClass(array $shares): ?string
    {
        foreach (self::FIBRE_CLASSES as $class => $fibres) {
            $total = 0.0;
            foreach ($fibres as $fibre) {
                $total += $shares[$fibre] ?? 0.0;
            }
            if ($total > self::DOMINANT_SHARE_PP) {
                return $class;
            }
        }
        return null;
    }

    private function hasCharacter(array $fields, array $shares): bool
    {
        return $this->yarnCharacter($fields, $shares) !== 'smooth';
    }

    public function yarnCharacter(array $fields, array $shares): string
    {
        if (preg_match('/\b(?:boucl[eé]|chenille|eyelash|fur|fell|букле|шенилл)\b/iu', (string) ($fields['name'] ?? '')) === 1) {
            return 'novelty';
        }
        return ($shares['mohair'] ?? 0) >= self::CHARACTER_SHARE_PP
            || ($shares['angora'] ?? 0) >= self::CHARACTER_SHARE_PP ? 'fluffy' : 'smooth';
    }

    public function needleRange(array $fields): ?array
    {
        $min = $this->scalarFloat($fields, self::NEEDLE_MIN_FIELD);
        $max = $this->scalarFloat($fields, self::NEEDLE_MAX_FIELD);
        if ($min === null && $max === null) {
            return null;
        }
        $min ??= $max;
        $max ??= $min;
        return $min > 0 && $max >= $min ? [$min, $max] : null;
    }

    /**
     * Returns a lower-is-better compatibility score, or null when a hard gate fails.
     *
     * @param array<string, mixed> $sourceFields
     * @param array<string, mixed> $candidateFields
     */
    public function scoreCandidateSpecs(array $sourceFields, array $candidateFields): ?float
    {
        return $this->classifyCandidate($sourceFields, $candidateFields)['score'] ?? null;
    }

    /**
     * Public for unit testing the source eligibility contract (ADR-0012 §1).
     *
     * @param array<string, mixed> $customFields
     * @return array{composition: string, gauge_min: float, gauge_max: float}|null
     */
    public function extractInvariants(array $customFields): ?array
    {
        if (($customFields['conflicts'] ?? []) !== []) {
            return null;
        }
        $composition = $this->scalarString($customFields, self::COMPOSITION_FIELD);
        $gaugeMin = $this->scalarFloat($customFields, self::GAUGE_MIN_FIELD) ?? 0.0;
        $gaugeMax = $this->scalarFloat($customFields, self::GAUGE_MAX_FIELD) ?? 0.0;

        if ($composition === null || $composition === '' || $this->computeYardage50g($customFields) <= 0) {
            return null;
        }

        return [
            'composition' => $composition,
            'gauge_min' => $gaugeMin,
            'gauge_max' => $gaugeMax,
        ];
    }

    /**
     * Public for unit testing the gauge-overlap invariant.
     * Two ranges [aMin,aMax] and [bMin,bMax] overlap iff
     * aMin <= bMax AND bMin <= aMax.
     */
    public function gaugeRangesOverlap(float $aMin, float $aMax, float $bMin, float $bMax): bool
    {
        return $aMin <= $bMax && $bMin <= $aMax;
    }

    /**
     * @param array{composition: string, gauge_min: float, gauge_max: float} $invariants
     */
    /**
     * @param list<string> $sourceFibers
     */
    private function buildCandidateCriteria(?ProductEntity $source, int $limit): Criteria
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('active', true));
        $criteria->addFilter(new EqualsFilter('parentId', null));
        $criteria->addFilter(new EqualsFilter('categoryTree', self::YARN_CATEGORY_ID));
        $criteria->addFilter(new OrFilter([
            new RangeFilter('availableStock', [RangeFilter::GT => 0]),
            new AndFilter([
                new EqualsFilter('children.active', true),
                new RangeFilter('children.availableStock', [RangeFilter::GT => 0]),
            ]),
        ]));

        // Exclude the source product itself and its parent product (prevent self-matching).
        if ($source !== null) {
            $excludeIds = array_values(array_unique(array_filter([$source->getId(), $source->getParentId()])));
            $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [
                new EqualsAnyFilter('id', $excludeIds),
            ]));
        }

        $criteria->addSorting(new FieldSorting('productNumber', FieldSorting::ASCENDING));
        $criteria->setLimit($limit);

        return $criteria;
    }

    private function buildCriteria(ProductEntity $source, int $limit): Criteria
    {
        $criteria = $this->buildCandidateCriteria($source, $limit);
        $criteria->addAssociation('manufacturer');
        $criteria->addAssociation('properties.group');
        $criteria->addAssociation('cover.media');

        $settings = $criteria->getAssociation('configuratorSettings');
        $settings->setLimit(8);
        $settings->addSorting(new FieldSorting('position', FieldSorting::ASCENDING));
        $settings->addAssociation('media');
        $settings->addAssociation('option.media');
        $settings->addAssociation('option.group');

        $children = $criteria->getAssociation('children');
        $children->setLimit(8);
        $children->addFilter(new EqualsFilter('active', true));
        $children->addSorting(new FieldSorting('availableStock', FieldSorting::DESCENDING));
        $children->addSorting(new FieldSorting('stock', FieldSorting::DESCENDING));
        $children->addAssociation('cover.media');
        $children->addAssociation('options.media');
        $children->addAssociation('options.group');
        $children->addAssociation('properties.group');

        return $criteria;
    }

    private function fillMissingSpecs(array $fields, array $properties): array
    {
        $conflicts = [];
        $factNames = [self::GAUGE_MIN_FIELD => 'gauge', self::GAUGE_MAX_FIELD => 'gauge',
            self::NEEDLE_MIN_FIELD => 'needles', self::NEEDLE_MAX_FIELD => 'needles',
            'hollywool_yarn_specs_yarn_weight' => 'cyc',
            'hollywool_yarn_specs_yardage_meters' => 'meterage',
            'hollywool_yarn_specs_skein_weight_grams' => 'weight',
            'hollywool_yarn_specs_composition' => 'composition'];
        foreach ($properties['conflicts'] ?? [] as $key) {
            $current = $fields[$key] ?? null;
            if ($key === 'hollywool_yarn_specs_skein_weight_grams' && $this->ballWeight($fields) !== null) {
                continue;
            }
            if ($current === null || $current === '' || (is_numeric($current) && (float) $current <= 0 && $key !== 'hollywool_yarn_specs_yarn_weight')) {
                $conflicts[$factNames[$key]] = true;
            }
        }
        unset($properties['conflicts']);
        $fields['conflicts'] = array_keys($conflicts);
        foreach ($properties as $key => $value) {
            $current = $fields[$key] ?? null;
            if ($current === null || $current === '' || ($key !== 'hollywool_yarn_specs_yarn_weight' && is_numeric($current) && (float) $current <= 0)) {
                $fields[$key] = $value;
            }
        }
        return $fields;
    }

    public function scalarString(array $customFields, string $key): ?string
    {
        if (!isset($customFields[$key])) {
            return null;
        }
        $value = $customFields[$key];

        return \is_string($value) ? trim($value) : null;
    }

    public function scalarFloat(array $customFields, string $key): ?float
    {
        if (!isset($customFields[$key])) {
            return null;
        }
        $value = $customFields[$key];
        if (\is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }

    /**
     * Rehydrate a cached substitute verdict: one DAL search by id with the
     * associations the storefront cards render (cover + manufacturer), keeping
     * the cached ordering. Inactive ids drop out silently; the caller treats a
     * shrunk collection the same as a shorter verdict.
     *
     * @param list<string> $ids
     */
    public function hydrateSubstitutes(array $ids): ProductCollection
    {
        $criteria = new Criteria($ids);
        $criteria->addAssociation('manufacturer');
        $criteria->addAssociation('cover.media');

        /** @var ProductCollection $collection */
        $collection = $this->productRepository->search($criteria, Context::createDefaultContext())->getEntities();

        $ordered = new ProductCollection();
        foreach ($ids as $id) {
            $entity = $collection->get($id);
            if ($entity !== null) {
                $ordered->add($entity);
            }
        }

        return $ordered;
    }

    /**
     * @return array<string, mixed>
     */
    public function parsePropertyRange(string $value, string $kind): ?array
    {
        $suffix = $kind === 'gauge' ? '(?:\\s*(?:sts?|stitches|M|п[.]?)\\s*[/]\\s*10\\s*cm)?' : '(?:\\s*mm)?';
        if (preg_match('#^\\s*(\\d+(?:[.,]\\d+)?)(?:\\s*[-–—]\\s*(\\d+(?:[.,]\\d+)?))?' . $suffix . '\\s*$#iu', $value, $match) !== 1) {
            return null;
        }
        $min = (float) str_replace(',', '.', $match[1]);
        $max = isset($match[2]) && $match[2] !== '' ? (float) str_replace(',', '.', $match[2]) : $min;
        return $min > 0 && $max >= $min ? [$min, $max] : null;
    }

    public function loadSpecsFromPropertyGroups(string $id): array
    {
        if (isset($this->propertySpecsCache[$id])) {
            return $this->propertySpecsCache[$id];
        }
        $this->loadSpecsFromPropertyGroupsBatch([$id]);
        return $this->propertySpecsCache[$id];
    }

    public function loadSpecsFromPropertyGroupsBatch(array $ids): void
    {
        $ids = array_values(array_filter(array_unique($ids), fn(string $id) => !isset($this->propertySpecsCache[$id])));
        if ($ids === []) {
            return;
        }

        // PHP trim() strips exactly " \t\n\r\0\x0B"; SQL TRIM() strips only spaces. The pattern is
        // bound (not inlined) so it does not depend on the connection's backslash-escape mode.
        $params = ['ws_trim_re' => '^[ \t\n\r\x00\x0B]+|[ \t\n\r\x00\x0B]+$'];
        $placeholders = [];
        foreach ($ids as $index => $id) {
            $params['id' . $index] = $id;
            $placeholders[] = 'UNHEX(:id' . $index . ')';
        }
        $in = implode(',', $placeholders);
        $groupsIn = implode(',', array_map(static fn(string $g): string => '"' . $g . '"', self::SPEC_PROPERTY_GROUPS));
        $liveVersion = 'UNHEX("' . self::LIVE_VERSION_HEX . '")';
        // Enforce LIVE_VERSION on both parent and child branches (unlike the pre-change
        // SQL, which omitted version filters) so draft/non-live property rows cannot
        // leak into live specs and MariaDB uses the versioned indexes.
        // LOWER(REGEXP_REPLACE(pgt.name, :ws_trim_re, '')) mirrors PHP trim() so names like
        // ' Gauge' or "\tGauge\n" are not dropped before PHP parsing (MariaDB 11.8 PCRE).
        $rows = $this->connection->fetchAllAssociative(
            '(SELECT LOWER(HEX(pp.product_id)) as product_id, pgt.name as group_name, got.name as option_value
              FROM product_property pp
              INNER JOIN property_group_option pgo ON pp.property_group_option_id = pgo.id
              INNER JOIN property_group pg ON pgo.property_group_id = pg.id
              INNER JOIN property_group_translation pgt ON pg.id = pgt.property_group_id AND pgt.language_id = UNHEX("2fbb5fe2e29a4d70aa5854ce7ce3e20b")
              INNER JOIN property_group_option_translation got ON pgo.id = got.property_group_option_id AND got.language_id = UNHEX("2fbb5fe2e29a4d70aa5854ce7ce3e20b")
              WHERE pp.product_id IN (' . $in . ') AND pp.product_version_id = ' . $liveVersion . ' AND LOWER(REGEXP_REPLACE(pgt.name, :ws_trim_re, \'\')) IN (' . $groupsIn . '))
             UNION
             (SELECT LOWER(HEX(child.parent_id)) as product_id, pgt.name as group_name, got.name as option_value
              FROM product child
              INNER JOIN product_property pp ON pp.product_id = child.id AND pp.product_version_id = child.version_id
              INNER JOIN property_group_option pgo ON pp.property_group_option_id = pgo.id
              INNER JOIN property_group pg ON pgo.property_group_id = pg.id
              INNER JOIN property_group_translation pgt ON pg.id = pgt.property_group_id AND pgt.language_id = UNHEX("2fbb5fe2e29a4d70aa5854ce7ce3e20b")
              INNER JOIN property_group_option_translation got ON pgo.id = got.property_group_option_id AND got.language_id = UNHEX("2fbb5fe2e29a4d70aa5854ce7ce3e20b")
              WHERE child.parent_id IN (' . $in . ') AND child.version_id = ' . $liveVersion . ' AND LOWER(REGEXP_REPLACE(pgt.name, :ws_trim_re, \'\')) IN (' . $groupsIn . '))',
            $params
        );

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['product_id']][] = $row;
        }
        foreach ($ids as $id) {
            $this->propertySpecsCache[$id] = $this->parsePropertySpecs($grouped[$id] ?? []);
        }
    }

    /** Property identity preserves distinct fibres, unlike pair substitution classes. */
    private function propertyCompositionIdentity(string $value): string
    {
        $text = $this->normalizeFrenchFibers($value);
        if (!preg_match_all('/(\d+(?:[.,]\d+)?)\s*%\s*([^%\d]+)/u', $text, $matches, PREG_SET_ORDER)
            || trim(preg_replace('/\d+(?:[.,]\d+)?\s*%\s*[^%\d]+/u', '', $text), " ,;/+") !== '') {
            return preg_replace('/\s+/u', ' ', trim($text));
        }
        $shares = [];
        foreach ($matches as $match) {
            $name = preg_replace('/\s+/u', ' ', trim($match[2], " ,;/+"));
            // These aliases are substitution-class members, not proven fibre synonyms.
            if (!\in_array($name, ['lyocell', 'tencel', 'modal', 'rayon', 'лиоцелл', 'модал',
                'polybutylenterephthalat', 'elastodien'], true)) {
                foreach (self::FIBER_ALIASES as $canonical => $aliases) {
                    if (\in_array($name, $aliases, true)) {
                        $name = $canonical;
                        break;
                    }
                }
            }
            $shares[$name] = ($shares[$name] ?? 0.0) + (float) str_replace(',', '.', $match[1]);
        }
        ksort($shares);
        return json_encode($shares);
    }

    private function parsePropertySpecs(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            $values[strtolower(trim($row['group_name']))][trim($row['option_value'])] = true;
        }
        // Read preferred composition groups last, independent of SQL row order.
        $compositionPriority = ['material' => 1, 'материал' => 1,
            'composition' => 2, 'zusammensetzung' => 2, 'состав' => 2];
        uksort($values, static fn (string $a, string $b): int =>
            (($compositionPriority[$a] ?? 0) <=> ($compositionPriority[$b] ?? 0)) ?: strcmp($a, $b));
        $specs = [];
        $observed = [];
        $ranks = [];
        foreach ($values as $group => $options) {
          foreach (array_keys($options) as $option) {
            $parsed = [];
            $row = ['group_name' => $group, 'option_value' => (string) $option];
            $group = strtolower(trim($row['group_name']));
            $val = trim($row['option_value']);
            if (\in_array($group, ['composition', 'zusammensetzung', 'состав', 'material', 'материал'], true)) {
                $parsed['hollywool_yarn_specs_composition'] = ucwords(strtolower($val));
            }
            // Supplier import emits this name: yarn specs:15.
            if (\in_array($group, ['gauge', 'yarn gauge', 'maschenprobe', 'плотность вязания', 'плотность пряжи', 'maschenprobe (10x10 cm)'], true)) {
                $range = $this->parsePropertyRange($val, 'gauge');
                if ($range !== null) {
                    $parsed[self::GAUGE_MIN_FIELD] = $range[0];
                    $parsed[self::GAUGE_MAX_FIELD] = $range[1];
                }
            }
            if (\in_array($group, ['needle size', 'nadelstärke', 'размер спиц', 'needles', 'спицы', 'спицы, мм'], true)) {
                $range = $this->parsePropertyRange($val, 'needle');
                if ($range !== null) {
                    $parsed[self::NEEDLE_MIN_FIELD] = $range[0];
                    $parsed[self::NEEDLE_MAX_FIELD] = $range[1];
                }
            }
            if ($group === 'yarn weight (cyc)') {
                $weights = ['lace' => 0, 'light fingering' => 0, 'fingering' => 1, 'super fine' => 1,
                    'sport' => 2, 'fine' => 2, 'dk' => 3, 'light' => 3, 'worsted' => 4,
                    'aran' => 4, 'medium' => 4, 'bulky' => 5, 'chunky' => 5, 'super bulky' => 6, 'super chunky' => 6, 'jumbo' => 7];
                $weight = $weights[strtolower($val)] ?? (ctype_digit($val) && (int) $val <= 7 ? (int) $val : null);
                if ($weight !== null) {
                    $parsed['hollywool_yarn_specs_yarn_weight'] = $weight;
                }
            }
            if (\in_array($group, ['yarn meterage', 'lauflänge', 'метраж пряжи', 'length', 'длина нити', 'метраж'], true)) {
                if (preg_match('/^\s*([0-9]+)\s*(?:m)?\s*$/iu', $val, $m)) {
                    $parsed['hollywool_yarn_specs_yardage_meters'] = (int) $m[1];
                }
            }
            if (\in_array($group, ['sales unit', 'yarn ball weight', 'gewicht', 'вес мотка', 'вес', 'масса', 'unit weight', 'weight per ball'], true)) {
                if (preg_match('/^\s*([0-9]+)\s*g\s*$/iu', $val, $m)) {
                    $parsed['hollywool_yarn_specs_skein_weight_grams'] = (int) $m[1];
                }
            }
            foreach ($parsed as $field => $value) {
                $rank = $field === 'hollywool_yarn_specs_composition' ? $compositionPriority[$group] : 0;
                if ($rank > ($ranks[$field] ?? -1)) {
                    $observed[$field] = [];
                    $ranks[$field] = $rank;
                }
                $identity = $field === 'hollywool_yarn_specs_composition'
                    ? $this->propertyCompositionIdentity($value) : (string) $value;
                $observed[$field][$identity] = $value;
            }
          }
        }
        $conflicts = [];
        foreach ($observed as $field => $options) {
            if (count($options) > 1) {
                $conflicts[$field] = true;
            }
        }
        // A disagreement in either endpoint conflicts the entire range.
        foreach ([[self::GAUGE_MIN_FIELD, self::GAUGE_MAX_FIELD],
                  [self::NEEDLE_MIN_FIELD, self::NEEDLE_MAX_FIELD]] as $rangeFields) {
            if (count($observed[$rangeFields[0]] ?? []) > 1 || count($observed[$rangeFields[1]] ?? []) > 1) {
                $conflicts[$rangeFields[0]] = $conflicts[$rangeFields[1]] = true;
                unset($observed[$rangeFields[0]], $observed[$rangeFields[1]]);
            }
        }
        foreach ($observed as $field => $options) {
            if (count($options) === 1) {
                $specs[$field] = reset($options);
            }
        }

        $specs['conflicts'] = array_keys($conflicts);
        return $specs;
    }
}
