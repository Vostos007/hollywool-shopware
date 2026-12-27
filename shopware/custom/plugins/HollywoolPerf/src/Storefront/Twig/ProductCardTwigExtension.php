<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Doctrine\DBAL\Connection;
use Hollywool\Perf\Storefront\Locale\LocaleSurfacePolicy;
use Hollywool\Perf\Storefront\ProductCard\ProductCardVariantPresenter;
use Hollywool\Perf\Storefront\ProductCard\RestockBadgeWindow;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class ProductCardTwigExtension extends AbstractExtension
{
    private const GROUP_WEIGHT = ['Yarn weight (CYC)', 'Yarn weight', 'Weight'];
    private const GROUP_MATERIAL = ['Fiber', 'Fibre', 'Material'];
    private const GROUP_COMPOSITION = ['Composition', 'Zusammensetzung'];
    /** Group names of the English shop, where supplier values can still be German. */
    private const GROUP_FIBRE_ENGLISH = ['Composition', 'Fiber', 'Fibre', 'Material'];
    private const GROUP_LENGTH = ['Length', 'Laenge', 'Länge'];
    private const GROUP_UNIT = ['Sales unit', 'Verkaufseinheit'];
    private const GROUP_NEEDLE = ['Needle size', 'Needles', 'Recommended needle size'];
    /** The same groups by id: their names are translated, the ids are not. */
    private const GROUP_ID_SLOTS = [
        'e88ee0e8a5a258bcbe908e8f2af24b9f' => 'yarnWeight', // Yarn weight (CYC)
        'b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5' => 'composition', // Composition
        'd51c4e23e205586d91eb205a24a1507d' => 'material', // Material
        '5061da15efef5209a6feb2700cdbd719' => 'yardage', // Length
        '4e19006c87455a9cb5ec9e0884e7ca25' => 'salesUnit', // Sales unit
        'b34141c763ed51e895a854c21e7fdffb' => 'needleSize', // Needle size
        // Yarn-only groups: used when Length or Sales unit is missing.
        '2dc597c47c435dfcadd62da644cbd0b8' => 'yarnMeterage', // Yarn meterage
        '07eb34c7ba315d29b46738d79ba68f8d' => 'ballWeight', // Yarn ball weight
    ];
    /** Only yarn and thread carry these; tools share just Material, Length, Sales unit and Needle size. */
    private const YARN_ONLY_SLOTS = ['yarnWeight', 'composition', 'yarnMeterage', 'ballWeight'];
    private const LISTING_AVAILABLE_FIELD = 'hollywool_listing_available';
    private const YARN_YARDAGE_METERS_FIELD = 'hollywool_yarn_specs_yardage_meters';
    private const YARN_BALL_WEIGHT_GRAMS_FIELD = 'hollywool_yarn_specs_ball_weight_grams';
    private readonly ProductCardVariantPresenter $variantPresenter;

    public function __construct(
        private readonly Connection $connection,
        private readonly SystemConfigService $systemConfigService,
        private readonly LocaleSurfacePolicy $localeSurfacePolicy,
    ) {
        $this->variantPresenter = new ProductCardVariantPresenter();
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('hollywool_product_card', [$this, 'buildCardData']),
            new TwigFunction('hollywool_restock_badge', [$this, 'buildRestockBadge']),
            new TwigFunction('hollywool_sitemap_allowed', [$this, 'sitemapAllowed']),
            new TwigFunction('hollywool_card_sale_basis', [$this, 'cardSaleBasis']),
        ];
    }

    /**
     * STOREFRONT_PRICE_OVERLAYS — the single permitted price overlay
     * (STOREFRONT PRICE OVERLAYS, owner decision 2026-10-09).
     *
     * A parent card has no price-rule rows of its own (WYS Signature: every
     * colour sells at 9.35 with listPrice 11, the parent carries 0 rows), so
     * the card adopts the sale basis (list price, percentage, former price)
     * from a LOADED variant selling at EXACTLY the displayed unit price.
     * Variant availability is never consulted; ranges (displayFrom) are out of
     * scope. Returns the displayed offer itself when it carries its own list
     * price, null when nothing displayed carries one — then every surface
     * stays native. Display guard shared by both card templates (see badges
     * and price-unit): the mark pair renders only on an honest rounded
     * percent, so a sub-half-percent basis shows neither badge nor former
     * price.
     */
    public function cardSaleBasis(mixed $product): mixed
    {
        if (!\is_object($product)) {
            return null;
        }

        $offer = $this->displayedOffer($product);
        if ($offer === null) {
            return null;
        }
        if ($this->hasListPrice($offer)) {
            // The displayed offer (on a displayed parent: the family cheapest
            // price) carries its own basis. Native Storefront reads the
            // parent's own price there and would drop the badge, so the
            // displayed offer is the basis (live 09.10: all Sock Yarn badges
            // vanished when this returned null).
            return $offer;
        }

        $children = $this->call($product, 'getChildren');
        if ($children === null || !\is_iterable($children)) {
            return null;
        }

        $unitPrice = $this->call($offer, 'getUnitPrice');
        foreach ($children as $child) {
            $childOffer = $this->displayedOffer($child);
            if ($childOffer === null || $this->call($childOffer, 'getUnitPrice') != $unitPrice) {
                continue;
            }
            if ($this->hasListPrice($childOffer)) {
                return $childOffer;
            }
        }

        return null;
    }

    /**
     * The offer the card displays: the advanced prices' last when present,
     * the family cheapest on a displayed parent, else the own price — the
     * same source the native card templates show.
     */
    private function displayedOffer(mixed $product): mixed
    {
        $offer = $this->call($product, 'getCalculatedPrice');
        $prices = $this->call($product, 'getCalculatedPrices');
        if ($prices !== null && \method_exists($prices, 'count') && $prices->count() > 0) {
            $offer = $prices->last();
        }

        $config = $this->call($product, 'getVariantListingConfig');
        $displayParent = $config !== null
            && (bool) $this->call($config, 'getDisplayParent')
            && $this->call($product, 'getParentId') === null;
        if ($displayParent) {
            $cheapest = $this->call($product, 'getCalculatedCheapestPrice');
            if ($cheapest !== null) {
                $offer = $cheapest;
            }
        }

        return $offer;
    }

    private function hasListPrice(mixed $offer): bool
    {
        $listPrice = $this->call($offer, 'getListPrice');

        return $listPrice !== null && (float) ($this->call($listPrice, 'getPercentage') ?? 0) > 0;
    }

    public function sitemapAllowed(string $sitemapUrl): bool
    {
        return $this->localeSurfacePolicy->sitemapAllowed($sitemapUrl);
    }

    /**
     * @return array{windowStart: string, windowEnd: string}|array{}
     */
    public function buildRestockBadge(mixed $product): array
    {
        return RestockBadgeWindow::forProduct($product);
    }

    public function buildCardData(mixed $product, mixed $activeFilterProperties = null): array
    {
        if (!\is_object($product)) {
            return $this->emptyCard();
        }

        $brand = $this->entityName($this->call($product, 'getManufacturer'));
        $name = $this->lineName($this->entityName($product), $brand);
        $facts = $this->extractFacts($product);
        // Deliberately narrower than $isYarn below: tools carry a generic
        // Material property too, so only a yarn-only property earns the yarn
        // fact labels. $isYarn keeps governing swatch behaviour as-is.
        $primaryFacts = $this->primaryFacts(
            $facts,
            $facts['weight'] !== '' || $this->hasYarnGroup($this->call($product, 'getProperties'))
        );
        $isYarn = $facts['weight'] !== '' || $facts['fibre'] !== '';
        $optionPreview = $this->extractOptionPreview($product, $isYarn);
        $swatches = $optionPreview['swatches'] ?: ($isYarn ? $this->extractSwatches($product) : []);
        $restockBadge = $this->buildRestockBadge($product);
        if ($restockBadge === []) {
            foreach ($swatches as $swatch) {
                if (($swatch['restockBadge'] ?? []) !== []) {
                    $restockBadge = $swatch['restockBadge'];
                    break;
                }
            }
        }
        $filterPropertyIds = $this->variantPresenter->filterPropertyIds($activeFilterProperties);
        $filterVariant = $filterPropertyIds === [] ? [] : $this->filterMatchingChild($product, $filterPropertyIds);
        // With an active listing property filter the card must not link to an
        // arbitrary in-stock child: prefer the child the buyer filtered for, and
        // fall back to the parent (no child) instead of a wrong size when that
        // child is not among the loaded children.
        $preferredVariant = $filterPropertyIds === []
            ? ($this->preferredOrderableSwatch($swatches) ?: $this->preferredOrderableChild($product))
            : $filterVariant;
        $fallbackVariant = $preferredVariant ?: ($filterPropertyIds === []
            ? ($this->firstVariantSwatch($swatches) ?: $this->firstVariantChild($product))
            : []);
        $colourCount = (int) ($this->call($product, 'getChildCount') ?? 0);
        $optionCount = $colourCount > 0 ? $colourCount : $optionPreview['count'];
        $isColourOptions = $optionPreview['isColour'] || ($isYarn && $optionCount > 0);
        // D6: tray wording follows the winning visual group's REAL name. A colour
        // label needs a colour group name; anything else (needle sizes, generic
        // "Product option" groups) labels as options even when the swatches carry
        // images. The cover-fallback swatch path has no configurator group name,
        // so a yarn keeps its colour wording there.
        $optionGroupName = $optionPreview['groupName'];
        $isColourGroup = $optionGroupName !== ''
            ? $this->variantPresenter->isColourOptionGroup($optionGroupName, $isYarn)
            : ($isYarn && $optionPreview['swatches'] !== []);
        $availableStock = (int) ($this->call($product, 'getAvailableStock') ?? $this->call($product, 'getStock') ?? 0);
        $stock = (int) ($this->call($product, 'getStock') ?? $availableStock);
        $hasChildren = $colourCount > 0;
        $isActive = (bool) ($this->call($product, 'getActive') ?? true);
        $customFields = $this->call($product, 'getCustomFields');
        $listingAvailable = \is_array($customFields) && (int) ($customFields[self::LISTING_AVAILABLE_FIELD] ?? 0) > 0;
        $isOrderable = $hasChildren
            ? (($preferredVariant['productId'] ?? '') !== '' || $listingAvailable)
            : ($isActive && $availableStock > 0);

        // Single-purchase cards (one variant or none) buy directly on the card:
        // no swatch tray, the buy controls render inline with this payload.
        $directVariant = [];
        if ($optionCount <= 1 && $isOrderable) {
            $directVariant = $hasChildren
                ? ($preferredVariant ?: $fallbackVariant ?: [])
                : $this->variantPayload($product);
            if (($directVariant['productId'] ?? '') === '' || !($directVariant['orderable'] ?? false)) {
                $directVariant = [];
            }
        }

        return [
            'brand' => $brand,
            'name' => $name,
            'facts' => $primaryFacts,
            'pills' => array_column($primaryFacts, 'value'),
            'swatches' => $swatches,
            'optionLabels' => $optionPreview['labels'],
            'optionCount' => $optionCount,
            'isColourOptions' => $isColourOptions,
            'optionGroupName' => $optionGroupName,
            'isColourGroup' => $isColourGroup,
            'colourCount' => $colourCount,
            'isYarn' => $isYarn,
            'isOrderable' => $isOrderable,
            'directVariant' => $directVariant,
            'preferredProductId' => $preferredVariant['productId'] ?? '',
            'preferredProductNumber' => $preferredVariant['productNumber'] ?? '',
            'fallbackProductId' => $fallbackVariant['productId'] ?? '',
            'fallbackProductNumber' => $fallbackVariant['productNumber'] ?? '',
            'stockState' => $isOrderable ? 'in-stock' : 'out-of-stock',
            'stockSnippet' => $isOrderable
                ? 'hollywool.stock.inStock'
                : 'hollywool.stock.soldOut',
            'restockBadge' => $restockBadge,
        ];
    }

    private function emptyCard(): array
    {
        return [
            'brand' => '',
            'name' => '',
            'facts' => [],
            'pills' => [],
            'swatches' => [],
            'optionLabels' => [],
            'optionCount' => 0,
            'isColourOptions' => false,
            'optionGroupName' => '',
            'isColourGroup' => false,
            'colourCount' => 0,
            'isYarn' => false,
            'isOrderable' => false,
            'preferredProductId' => '',
            'preferredProductNumber' => '',
            'fallbackProductId' => '',
            'fallbackProductNumber' => '',
            'stockState' => 'unknown',
            'stockSnippet' => '',
            'restockBadge' => [],
        ];
    }

    /**
     * Yarn groups are recognised by id, because their names are translated (the
     * Russian catalogue showed no facts at all). Other products keep the lookup
     * by name: a new fact there would also change the variant the card offers.
     */
    private function factSlot(mixed $group, string $name, bool $isYarn): ?string
    {
        return ($isYarn ? $this->slotById($group) : null) ?? match (true) {
            \in_array($name, self::GROUP_WEIGHT, true) => 'yarnWeight',
            \in_array($name, self::GROUP_COMPOSITION, true) => 'composition',
            \in_array($name, self::GROUP_MATERIAL, true) => 'material',
            \in_array($name, self::GROUP_LENGTH, true) => 'yardage',
            \in_array($name, self::GROUP_UNIT, true) => 'salesUnit',
            \in_array($name, self::GROUP_NEEDLE, true) => 'needleSize',
            default => null,
        };
    }

    private function slotById(mixed $group): ?string
    {
        $id = \is_object($group) ? $this->call($group, 'getId') : null;

        return \is_string($id) ? self::GROUP_ID_SLOTS[$id] ?? null : null;
    }

    private function hasYarnGroup(mixed $properties): bool
    {
        foreach (is_iterable($properties) ? $properties : [] as $option) {
            $group = \is_object($option) ? $this->call($option, 'getGroup') : null;
            if (\in_array($this->slotById($group), self::YARN_ONLY_SLOTS, true)) {
                return true;
            }
        }

        return false;
    }

    private function extractFacts(object $product): array
    {
        $facts = [
            'weight' => '',
            'fibre' => '',
            'length' => '',
            'unit' => '',
            'needle' => '',
        ];
        $meterage = '';
        $ballWeight = '';

        $properties = $this->call($product, 'getProperties');
        if (is_iterable($properties)) {
            $isYarn = $this->hasYarnGroup($properties);
            foreach ($properties as $option) {
                if (!\is_object($option)) {
                    continue;
                }

                $groupEntity = $this->call($option, 'getGroup');
                $group = $this->entityName($groupEntity);
                $value = $this->entityName($option);
                $slot = $this->factSlot($groupEntity, $group, $isYarn);
                if ($slot === null || $value === '') {
                    continue;
                }

                if ($facts['weight'] === '' && $slot === 'yarnWeight') {
                    $facts['weight'] = $value;
                    continue;
                }

                if ($slot === 'composition' || $slot === 'material') {
                    // EU-UI-07 (owner 2026-10-07): a yarn line can carry both a
                    // generic Material option («cotton») and the exact
                    // Composition («60% viscose, 40% cotton»); property order
                    // must not decide which one the card shows. The exact
                    // composition axis wins; Material only fills the gap when
                    // the product carries no composition axis at all.
                    $fibre = $this->normaliseFibre($value, \in_array($group, self::GROUP_FIBRE_ENGLISH, true));
                    if ($slot === 'composition' || $facts['fibre'] === '') {
                        $facts['fibre'] = $fibre;
                    }
                    continue;
                }

                if ($facts['length'] === '' && $slot === 'yardage') {
                    $facts['length'] = $this->normaliseLength($value);
                    continue;
                }

                if ($facts['unit'] === '' && $slot === 'salesUnit') {
                    $facts['unit'] = $this->normaliseUnit($value);
                    continue;
                }

                if ($slot === 'yarnMeterage') {
                    $meterage = $meterage ?: $this->normaliseLength($value);
                    continue;
                }

                if ($slot === 'ballWeight') {
                    $ballWeight = $ballWeight ?: $this->normaliseUnit($value);
                    continue;
                }

                if ($facts['needle'] === '' && $slot === 'needleSize') {
                    $facts['needle'] = trim($value);
                }
            }
        }
        if ($facts['length'] === '') {
            $facts['length'] = $meterage;
        }
        if ($facts['unit'] === '') {
            $facts['unit'] = $ballWeight;
        }

        $facts = $this->applyYarnSpecCustomFieldFallbacks($product, $facts);

        return $facts;
    }

    /**
     * Keep one compact, translation-ready fact contract for every storefront
     * presentation. Missing source values are omitted rather than inferred.
     *
     * @param array{weight: string, fibre: string, length: string, unit: string, needle: string} $facts
     * @return list<array{slot: string, value: string}>
     */
    private function primaryFacts(array $facts, bool $yarnLabels): array
    {
        if (!$yarnLabels) {
            // Non-yarn cards (needles, hooks, notions) reuse the same fact grid
            // with type-correct labels instead of yarn wording.
            $items = [
                ['slot' => 'size', 'value' => $facts['needle']],
                ['slot' => 'yardage', 'value' => $facts['length']],
                ['slot' => 'material', 'value' => $facts['fibre']],
                ['slot' => 'unit', 'value' => $facts['unit']],
            ];

            return array_values(array_filter(
                $items,
                static fn(array $item): bool => $item['value'] !== ''
            ));
        }

        $measureSlot = $facts['length'] !== '' && $facts['unit'] !== ''
            ? 'yardageUnit'
            : ($facts['length'] !== '' ? 'yardage' : 'salesUnit');
        $items = [
            ['slot' => 'yarnWeight', 'value' => $facts['weight']],
            ['slot' => $measureSlot, 'value' => $this->joinLengthUnit($facts['length'], $facts['unit'])],
            ['slot' => 'composition', 'value' => $facts['fibre']],
            ['slot' => 'needleSize', 'value' => $facts['needle']],
        ];

        return array_values(array_filter(
            $items,
            static fn(array $item): bool => $item['value'] !== ''
        ));
    }

    /**
     * @return array{swatches: list<array{image: string, swatchSrcset: string, label: string, productId?: string, productNumber?: string, stock?: int, availableStock?: int, minPurchase?: int, maxPurchase?: int, purchaseSteps?: int, orderable?: bool}>, labels: list<string>, count: int, isColour: bool, groupName: string}
     */
    private function extractOptionPreview(object $product, bool $isYarn): array
    {
        $groups = [];
        $settings = $this->call($product, 'getConfiguratorSettings');
        if (!is_iterable($settings)) {
            return $this->emptyOptionPreview();
        }

        foreach ($settings as $setting) {
            if (!\is_object($setting)) {
                continue;
            }

            $option = $this->call($setting, 'getOption');
            if (!\is_object($option)) {
                continue;
            }

            $group = $this->entityName($this->call($option, 'getGroup')) ?: 'Options';
            $label = $this->entityName($option);
            $optionId = (string) ($this->call($option, 'getId') ?? '');
            $media = $this->call($setting, 'getMedia');
            if ($this->mediaUrl($media) === '') {
                $media = $this->call($option, 'getMedia');
            }
            $isVisualGroup = $this->isVisualOptionGroup($group);
            $children = $isVisualGroup ? $this->childrenForOption($product, $group, $label, $optionId) : [];
            $child = $children[0] ?? null;
            $mediaUrl = $this->mediaUrl($media);
            if ($isVisualGroup && $mediaUrl === '' && \is_object($child)) {
                $media = $this->swatchMedia($child);
                $mediaUrl = $this->mediaUrl($media);
            }

            $groups[$group] ??= [
                'swatches' => [],
                'labels' => [],
                'isColour' => $this->variantPresenter->isColourOptionGroup($group, $isYarn),
                'isVisual' => $isVisualGroup,
                'hasAmbiguousVisual' => false,
            ];

            if ($isVisualGroup && $mediaUrl !== '') {
                if (\count($children) > 1) {
                    $groups[$group]['hasAmbiguousVisual'] = true;
                }

                $swatch = [
                    'image' => $mediaUrl,
                    'swatchSrcset' => $this->variantPresenter->mediaSwatchSrcset($media, 44),
                    'label' => $label,
                    'optionId' => $optionId,
                ];

                if (\is_object($child)) {
                    $swatch['disambiguator'] = $this->variantDisambiguator($child, $label);
                    $swatch += $this->variantPayload($child);
                }

                $groups[$group]['swatches'][] = $swatch;
            }

            if ($label !== '' && !\in_array($label, $groups[$group]['labels'], true)) {
                $groups[$group]['labels'][] = $label;
            }
        }

        if ($groups === []) {
            return $this->emptyOptionPreview();
        }

        foreach ($groups as $groupName => $group) {
            if ($group['isVisual'] && $group['swatches'] !== [] && !$group['hasAmbiguousVisual']) {
                $swatches = $this->sortOptionItems($this->disambiguateDuplicateOptionItems($group['swatches']));

                return [
                    'swatches' => \array_slice($swatches, 0, 8),
                    'labels' => [],
                    'count' => \count($group['labels']),
                    'isColour' => $group['isColour'],
                    'groupName' => $groupName,
                ];
            }
        }

        $childCount = (int) ($this->call($product, 'getChildCount') ?? 0);
        $childLabels = $this->sortedChildVariantLabels($product, $childCount);
        if ($childLabels !== []) {
            // EU-UI-11 (#1606 review): a single named non-visual axis (Weight,
            // Size) must keep its group name so the card wording follows the axis
            // instead of the yarn fallback. Ambiguous multi-group stays empty.
            $axisName = \count($groups) === 1 ? (string) \array_key_first($groups) : '';
            return [
                'swatches' => [],
                'labels' => \array_slice(array_column($childLabels, 'label'), 0, 3),
                'count' => \count($childLabels),
                'isColour' => $axisName !== '' && ($groups[$axisName]['isColour'] ?? false),
                'groupName' => $axisName,
            ];
        }
        if ($childCount > 0) {
            return $this->emptyOptionPreview();
        }

        foreach ($groups as $groupName => $group) {
            if ($group['labels'] !== []) {
                $labels = $this->sortPlainOptionLabels($group['labels']);

                return [
                    'swatches' => [],
                    'labels' => \array_slice($labels, 0, 3),
                    'count' => \count($group['labels']),
                    'isColour' => $group['isColour'],
                    'groupName' => $groupName,
                ];
            }
        }

        return $this->emptyOptionPreview();
    }

    /**
     * @return array{swatches: list<array{image: string, swatchSrcset: string, label: string, productId?: string, productNumber?: string, stock?: int, availableStock?: int, minPurchase?: int, maxPurchase?: int, purchaseSteps?: int, orderable?: bool}>, labels: list<string>, count: int, isColour: bool, groupName: string}
     */
    private function emptyOptionPreview(): array
    {
        return [
            'swatches' => [],
            'labels' => [],
            'count' => 0,
            'isColour' => false,
            'groupName' => '',
        ];
    }

    /**
     * @return list<array{image: string, swatchSrcset: string, label: string, productId?: string, productNumber?: string, stock?: int, availableStock?: int, minPurchase?: int, maxPurchase?: int, purchaseSteps?: int, orderable?: bool}>
     */
    private function extractSwatches(object $product): array
    {
        $swatches = [];
        $children = $this->call($product, 'getChildren');
        if (!is_iterable($children)) {
            return $swatches;
        }

        foreach ($children as $child) {
            if (!\is_object($child)) {
                continue;
            }

            $media = $this->swatchMedia($child);
            $url = $this->mediaUrl($media);
            if ($url === '' || $this->hasSwatch($swatches, $url)) {
                continue;
            }

            $swatches[] = [
                'image' => $url,
                'swatchSrcset' => $this->variantPresenter->mediaSwatchSrcset($media, 44),
                'label' => $this->firstOptionLabel($child),
            ] + $this->variantPayload($child);
            if (\count($swatches) >= 8) {
                break;
            }
        }

        return $swatches;
    }

    /**
     * @return list<array{label: string, orderable: bool}>
     */
    private function sortedChildVariantLabels(object $product, int $childCount): array
    {
        $items = [];
        $children = $this->call($product, 'getChildren');
        if (!is_iterable($children)) {
            return $items;
        }

        $loadedChildren = 0;
        foreach ($children as $child) {
            if (!\is_object($child)) {
                continue;
            }

            ++$loadedChildren;
            $label = $this->variantLabel($child);
            if ($label === '') {
                continue;
            }

            $payload = $this->variantPayload($child);
            $items[] = [
                'label' => $label,
                'disambiguator' => $this->variantDisambiguator($child, $label),
                'orderable' => $payload['orderable'],
                'productNumber' => $payload['productNumber'],
            ];
        }

        if ($childCount > 0 && $loadedChildren < $childCount) {
            return [];
        }

        return $this->sortOptionItems($this->disambiguateDuplicateOptionItems($items));
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function disambiguateDuplicateOptionItems(array $items): array
    {
        return $this->variantPresenter->disambiguateDuplicateOptionItems($items);
    }

    /**
     * @param list<string> $labels
     * @return list<string>
     */
    private function sortPlainOptionLabels(array $labels): array
    {
        return $this->variantPresenter->sortPlainOptionLabels($labels);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function sortOptionItems(array $items): array
    {
        return $this->variantPresenter->sortOptionItems($items);
    }

    private function variantLabel(object $product): string
    {
        return $this->variantPresenter->variantLabel($product);
    }

    private function normaliseVariantLabel(string $label): string
    {
        return $this->variantPresenter->normaliseVariantLabel($label);
    }

    /**
     * @param list<array{image: string, swatchSrcset: string, label: string, productId?: string, productNumber?: string, stock?: int, availableStock?: int, minPurchase?: int, maxPurchase?: int, purchaseSteps?: int, orderable?: bool}> $swatches
     * @return array{productId?: string, productNumber?: string}
     */
    private function preferredOrderableSwatch(array $swatches): array
    {
        foreach ($swatches as $swatch) {
            if (($swatch['orderable'] ?? false) && ($swatch['productId'] ?? '') !== '') {
                return $swatch;
            }
        }

        return [];
    }

    /**
     * @param list<array{image: string, swatchSrcset: string, label: string, productId?: string, productNumber?: string, stock?: int, availableStock?: int, minPurchase?: int, maxPurchase?: int, purchaseSteps?: int, orderable?: bool}> $swatches
     * @return array{productId?: string, productNumber?: string}
     */
    private function firstVariantSwatch(array $swatches): array
    {
        foreach ($swatches as $swatch) {
            if (($swatch['productId'] ?? '') !== '') {
                return $swatch;
            }
        }

        return [];
    }

    /**
     * @return array{productId?: string, productNumber?: string}
     */
    private function preferredOrderableChild(object $product): array
    {
        $children = $this->call($product, 'getChildren');
        if (!is_iterable($children)) {
            return [];
        }

        foreach ($children as $child) {
            if (!\is_object($child)) {
                continue;
            }

            $payload = $this->variantPayload($child);
            if ($payload['orderable'] && $payload['productId'] !== '') {
                return $payload;
            }
        }

        return [];
    }

    /**
     * The child the active listing property filter points at: only a loaded
     * child that carries one of the filtered property options can win. No match
     * (e.g. the matching child is outside the loaded window) returns [] so the
     * card falls back to the parent instead of an arbitrary in-stock size.
     *
     * @param list<string> $filterPropertyIds
     * @return array{productId?: string, productNumber?: string}
     */
    private function filterMatchingChild(object $product, array $filterPropertyIds): array
    {
        $children = $this->call($product, 'getChildren');
        if (!is_iterable($children)) {
            return [];
        }

        $candidates = [];
        foreach ($children as $child) {
            if (!\is_object($child)) {
                continue;
            }

            $payload = $this->variantPayload($child);
            if (($payload['productId'] ?? '') === '') {
                continue;
            }
            $payload['propertyIds'] = $this->childPropertyIds($child);
            $candidates[] = $payload;
        }

        return $this->variantPresenter->selectFilterMatchingVariant($candidates, $filterPropertyIds);
    }

    /**
     * @return list<string>
     */
    private function childPropertyIds(object $child): array
    {
        $ids = [];
        $properties = $this->call($child, 'getProperties');
        if (is_iterable($properties)) {
            foreach ($properties as $property) {
                if (!\is_object($property)) {
                    continue;
                }
                $id = (string) ($this->call($property, 'getId') ?? '');
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * @return array{productId?: string, productNumber?: string}
     */
    private function firstVariantChild(object $product): array
    {
        $children = $this->call($product, 'getChildren');
        if (!is_iterable($children)) {
            return [];
        }

        foreach ($children as $child) {
            if (!\is_object($child)) {
                continue;
            }

            $payload = $this->variantPayload($child);
            if ($payload['productId'] !== '') {
                return $payload;
            }
        }

        return [];
    }

    private function swatchMedia(object $product): mixed
    {
        $cover = $this->call($product, 'getCover');
        $media = \is_object($cover) ? $this->call($cover, 'getMedia') : null;
        if ($this->mediaUrl($media) !== '') {
            return $media;
        }

        $options = $this->call($product, 'getOptions');
        if (!is_iterable($options)) {
            return null;
        }

        foreach ($options as $option) {
            if (!\is_object($option)) {
                continue;
            }

            $media = $this->call($option, 'getMedia');
            if ($this->mediaUrl($media) !== '') {
                return $media;
            }
        }

        return null;
    }

    private function firstOptionLabel(object $product): string
    {
        $options = $this->call($product, 'getOptions');
        if (!is_iterable($options)) {
            return '';
        }

        foreach ($options as $option) {
            if (!\is_object($option)) {
                continue;
            }

            $label = $this->entityName($option);
            if ($label !== '') {
                return $label;
            }
        }

        return '';
    }

    private function isVisualOptionGroup(string $group): bool
    {
        return $this->variantPresenter->isVisualOptionGroup($group);
    }

    private function childForOption(object $product, string $group, string $label, string $optionId): ?object
    {
        $children = $this->childrenForOption($product, $group, $label, $optionId);

        return $children[0] ?? null;
    }

    /**
     * @return list<object>
     */
    private function childrenForOption(object $product, string $group, string $label, string $optionId): array
    {
        $matches = [];
        $children = $this->call($product, 'getChildren');
        if (!is_iterable($children)) {
            return $matches;
        }

        foreach ($children as $child) {
            if (!\is_object($child)) {
                continue;
            }

            $options = $this->call($child, 'getOptions');
            if (!is_iterable($options)) {
                continue;
            }

            foreach ($options as $option) {
                if (!\is_object($option)) {
                    continue;
                }

                $currentGroup = $this->entityName($this->call($option, 'getGroup'));
                if ($currentGroup !== $group) {
                    continue;
                }

                $currentId = (string) ($this->call($option, 'getId') ?? '');
                $currentLabel = $this->entityName($option);
                if (($optionId !== '' && $currentId === $optionId) || ($optionId === '' && $currentLabel === $label)) {
                    $matches[] = $child;
                    break;
                }
            }
        }

        return $matches;
    }

    private function variantDisambiguator(object $product, string $label): string
    {
        return $this->variantPresenter->variantDisambiguator($product, $label);
    }

    /**
     * @param list<array{image: string, swatchSrcset: string, label: string, productId?: string, productNumber?: string, stock?: int, availableStock?: int, minPurchase?: int, maxPurchase?: int, purchaseSteps?: int, orderable?: bool}> $swatches
     */
    private function hasSwatch(array $swatches, string $url): bool
    {
        foreach ($swatches as $swatch) {
            if (($swatch['image'] ?? '') === $url) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{productId: string, productNumber: string, stock: int, availableStock: int, minPurchase: int, maxPurchase: int, purchaseSteps: int, orderable: bool, unitPrice?: float}
     */
    private function variantPayload(object $child): array
    {
        $availableStock = (int) ($this->call($child, 'getAvailableStock') ?? $this->call($child, 'getStock') ?? 0);
        $stock = (int) ($this->call($child, 'getStock') ?? $availableStock);
        $minPurchase = max(1, (int) ($this->call($child, 'getMinPurchase') ?? 1));
        $purchaseSteps = max(1, (int) ($this->call($child, 'getPurchaseSteps') ?? 1));
        $calculatedMaxPurchase = (int) ($this->call($child, 'getCalculatedMaxPurchase') ?? $availableStock);
        $maxPurchase = $calculatedMaxPurchase > 0 ? $calculatedMaxPurchase : max($availableStock, $minPurchase);
        if ($availableStock > 0 && $availableStock < $maxPurchase) {
            $maxPurchase = $availableStock;
        }

        $active = (bool) ($this->call($child, 'getActive') ?? true);
        $orderable = $active && $availableStock >= $minPurchase;
        $unitPrice = $this->unitPrice($child);

        $payload = [
            'productId' => (string) ($this->call($child, 'getId') ?? ''),
            'productNumber' => (string) ($this->call($child, 'getProductNumber') ?? ''),
            'stock' => $stock,
            'availableStock' => $availableStock,
            'minPurchase' => $minPurchase,
            'maxPurchase' => max($minPurchase, $maxPurchase),
            'purchaseSteps' => $purchaseSteps,
            'orderable' => $orderable,
            'restockBadge' => $this->buildRestockBadge($child),
        ];

        if ($unitPrice !== null) {
            $payload['unitPrice'] = $unitPrice;
        }

        return $payload;
    }

    private function unitPrice(object $product): ?float
    {
        $calculatedPrice = $this->call($product, 'getCalculatedPrice');
        if (\is_object($calculatedPrice)) {
            $unitPrice = $this->call($calculatedPrice, 'getUnitPrice');
            if (\is_numeric($unitPrice)) {
                return round((float) $unitPrice, 2);
            }
        }

        $prices = $this->call($product, 'getPrice');
        if (!is_iterable($prices)) {
            return null;
        }

        foreach ($prices as $price) {
            if (!\is_object($price)) {
                continue;
            }

            $gross = $this->call($price, 'getGross');
            if (\is_numeric($gross)) {
                return round((float) $gross, 2);
            }
        }

        return null;
    }

    private function mediaUrl(mixed $media): string
    {
        return \is_object($media) ? (string) ($this->call($media, 'getUrl') ?? '') : '';
    }

    private function joinLengthUnit(string $length, string $unit): string
    {
        $parts = array_values(array_filter([$length, $unit]));

        return implode(' / ', $parts);
    }

    private function lineName(string $name, string $brand): string
    {
        $name = trim($name);
        $brand = trim($brand);
        if ($brand !== '' && stripos($name, $brand) === 0) {
            $name = trim((string) substr($name, \strlen($brand)));
            $name = ltrim($name, "- \t\n\r\0\x0B");
        }

        return $name !== '' ? $name : $brand;
    }

    private function normaliseFibre(string $value, bool $english): string
    {
        if ($english) {
            $value = str_replace(
                ['Seide', 'Kaschmir', 'Alpaka', 'Baumwolle', 'Leinen', 'Viskose'],
                ['silk', 'cashmere', 'alpaca', 'cotton', 'linen', 'viscose'],
                $value
            );
            // Do not replace the German spelling inside an already translated term.
            $value = preg_replace('/\bPolyamid\b/u', 'polyamide', $value) ?? $value;
        }
        $value = preg_replace('/\s*\/\s*/', ' / ', $value) ?? $value;

        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }

    private function normaliseLength(string $value): string
    {
        // "approx." in every shop language: the card shows the bare number.
        return trim(preg_replace('/(?<!\pL)(?:approx\.|ca\.|env\.|ок\.)\s*/iu', '', $value) ?? $value);
    }

    private function normaliseUnit(string $value): string
    {
        $value = preg_replace('/(\d)(g|kg)\b/i', '$1 $2', $value) ?? $value;

        return trim($value);
    }

    /**
     * @param array{weight: string, fibre: string, length: string, unit: string, needle: string} $facts
     * @return array{weight: string, fibre: string, length: string, unit: string, needle: string}
     */
    private function applyYarnSpecCustomFieldFallbacks(object $product, array $facts): array
    {
        $customFields = $this->call($product, 'getCustomFields');
        if (!\is_array($customFields)) {
            return $facts;
        }

        if ($facts['length'] === '') {
            $facts['length'] = $this->formatPositiveMetricValue(
                $customFields[self::YARN_YARDAGE_METERS_FIELD] ?? null,
                'm'
            );
        }

        if ($facts['unit'] === '') {
            $facts['unit'] = $this->formatPositiveMetricValue(
                $customFields[self::YARN_BALL_WEIGHT_GRAMS_FIELD] ?? null,
                'g'
            );
        }

        return $facts;
    }

    private function formatPositiveMetricValue(mixed $value, string $unit): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (\is_string($value)) {
            $value = \str_replace(',', '.', \trim($value));
        }

        if (!\is_numeric($value)) {
            return '';
        }

        $number = (float) $value;
        if ($number <= 0) {
            return '';
        }

        $display = \abs($number - \round($number)) < 0.001
            ? (string) (int) \round($number)
            : \rtrim(\rtrim(\number_format($number, 2, '.', ''), '0'), '.');

        return $display . ' ' . $unit;
    }

    private function entityName(mixed $entity): string
    {
        if (!\is_object($entity)) {
            return '';
        }

        $translated = $this->call($entity, 'getTranslated');
        if (\is_array($translated) && isset($translated['name']) && \is_string($translated['name']) && trim($translated['name']) !== '') {
            return trim($translated['name']);
        }

        $name = $this->call($entity, 'getName');

        return \is_string($name) ? trim($name) : '';
    }

    private function call(object $entity, string $method): mixed
    {
        if (!method_exists($entity, $method)) {
            return null;
        }

        return $entity->{$method}();
    }
}
