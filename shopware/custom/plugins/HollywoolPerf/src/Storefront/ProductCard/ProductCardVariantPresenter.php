<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\ProductCard;

final class ProductCardVariantPresenter
{
    private const GROUP_COLOR = ['Color', 'Colour', 'Farbe', 'Couleur', 'Цвет'];
    private const GROUP_VISUAL = ['Color', 'Colour', 'Farbe', 'Couleur', 'Цвет', 'Shade', 'Product option', 'Options', 'Option', 'Design', 'Motif', 'Produktoption', 'Option du produit', 'Вариант товара'];
    private const GROUP_TEXT = ['Needle size', 'Needle length', 'Hook size', 'Hook length', 'Size', 'Length', 'Laenge', 'Länge', 'Material', 'Sales unit'];
    private const GROUP_DISAMBIGUATOR_PRIORITY = [
        'Color',
        'Colour',
        'Farbe',
        'Couleur',
        'Цвет',
        'Item size',
        'Size',
        'Length',
        'Laenge',
        'Länge',
        'Needle length',
        'Hook length',
        'Sales unit',
        'Material',
    ];
    private const GROUP_OPTION_PRIORITY = [
        'Needle size',
        'Needle length',
        'Hook size',
        'Hook length',
        'Size',
        'Length',
        'Laenge',
        'Länge',
        'Color',
        'Colour',
        'Farbe',
        'Couleur',
        'Цвет',
    ];

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public function disambiguateDuplicateOptionItems(array $items): array
    {
        $items = $this->appendDuplicateDisambiguator($items, 'disambiguator');

        return $this->appendDuplicateDisambiguator($items, 'productNumber', true);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public function sortOptionItems(array $items): array
    {
        usort($items, function (array $left, array $right): int {
            $stockRank = (($left['orderable'] ?? false) ? 0 : 1)
                <=> (($right['orderable'] ?? false) ? 0 : 1);
            if ($stockRank !== 0) {
                return $stockRank;
            }

            return $this->compareOptionLabels(
                (string) ($left['label'] ?? ''),
                (string) ($right['label'] ?? '')
            );
        });

        return $items;
    }

    /**
     * @param list<string> $labels
     * @return list<string>
     */
    public function sortPlainOptionLabels(array $labels): array
    {
        usort($labels, fn (string $left, string $right): int => $this->compareOptionLabels($left, $right));

        return $labels;
    }

    /**
     * Normalise the listing `properties` query value into a lowercase,
     * de-duplicated set of property-option ids. Shopware serialises several
     * selected options pipe- OR comma-separated, and the request may carry a
     * list. Empty means "no property filter", and every filter decision then
     * keeps the old path.
     *
     * @return list<string>
     */
    public function filterPropertyIds(mixed $raw): array
    {
        if (\is_string($raw)) {
            $raw = trim($raw) === "" ? [] : (preg_split("/[|,]/", $raw) ?: []);
        }
        if (!\is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $value) {
            if (!\is_scalar($value)) {
                continue;
            }
            $id = strtolower(trim((string) $value));
            if ($id !== "") {
                $ids[$id] = true;
            }
        }

        return array_map("strval", array_keys($ids));
    }

    /**
     * Pick the child whose own properties carry EVERY active filter option —
     * a filtered listing must lead to the variant the buyer asked for, not to
     * whatever child happens to have the most stock. With several selections a
     * child matching only one of them is a different variant, so a partial
     * match never qualifies. An orderable match wins; when only an unavailable
     * child carries the whole filter, that child's identity is still returned
     * for navigation (the card itself keeps the sale restriction).
     *
     * @param list<array{productId?: string, productNumber?: string, orderable?: bool, propertyIds?: list<string>}> $candidates
     * @param list<string> $filterPropertyIds
     * @return array{productId?: string, productNumber?: string}
     */
    public function selectFilterMatchingVariant(array $candidates, array $filterPropertyIds): array
    {
        if ($filterPropertyIds === []) {
            return [];
        }

        $wanted = array_fill_keys(array_map("strtolower", $filterPropertyIds), true);
        $unavailableMatch = [];
        foreach ($candidates as $candidate) {
            if (($candidate["productId"] ?? "") === "") {
                continue;
            }

            $carried = [];
            foreach (($candidate["propertyIds"] ?? []) as $propertyId) {
                $carried[strtolower((string) $propertyId)] = true;
            }
            foreach (array_keys($wanted) as $wantedId) {
                if (!isset($carried[$wantedId])) {
                    continue 2;
                }
            }

            $match = [
                "productId" => (string) $candidate["productId"],
                "productNumber" => (string) ($candidate["productNumber"] ?? ""),
            ];
            if ($candidate["orderable"] ?? false) {
                return $match;
            }
            if ($unavailableMatch === []) {
                $unavailableMatch = $match;
            }
        }

        return $unavailableMatch;
    }

    public function variantLabel(object $product): string
    {
        $labelsByGroup = [];
        $options = $this->call($product, 'getOptions');
        if (!is_iterable($options)) {
            return '';
        }

        foreach ($options as $option) {
            if (!\is_object($option)) {
                continue;
            }

            $group = $this->entityName($this->call($option, 'getGroup'));
            $label = $this->entityName($option);
            if ($label !== '') {
                $labelsByGroup[$group !== '' ? $group : 'Options'] = $label;
            }
        }

        if ($labelsByGroup === []) {
            return '';
        }

        $ordered = [];
        foreach (self::GROUP_OPTION_PRIORITY as $group) {
            if (isset($labelsByGroup[$group])) {
                $ordered[] = $labelsByGroup[$group];
                unset($labelsByGroup[$group]);
            }
        }

        return $this->normaliseVariantLabel(implode(
            ' / ',
            array_values(array_unique([...$ordered, ...array_values($labelsByGroup)]))
        ));
    }

    public function normaliseVariantLabel(string $label): string
    {
        $parts = array_values(array_filter(array_map(
            fn (string $part): string => $this->collapseRepeatedVariantLabelPart($part),
            array_map('trim', preg_split('/\s*\/\s*/', trim($label)) ?: [])
        )));
        if (\count($parts) <= 1) {
            return trim($label);
        }

        $unique = [];
        $seen = [];
        foreach ($parts as $part) {
            $key = mb_strtolower((string) preg_replace('/\s+/', ' ', $part));
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $unique[] = $part;
            }
        }

        return implode(' / ', $unique);
    }

    /**
     * @return array{optionId: string, label: string}|array{}
     */
    public function visualChildOption(object $product): array
    {
        $options = $this->call($product, 'getOptions');
        if (!is_iterable($options)) {
            return [];
        }

        $visual = [];
        foreach ($options as $option) {
            if (!\is_object($option)) {
                continue;
            }

            $group = $this->entityName($this->call($option, 'getGroup'));
            if (\in_array($group, self::GROUP_TEXT, true)) {
                return [];
            }
            if ($visual === [] && $this->isVisualOptionGroup($group)) {
                $visual = [
                    'optionId' => (string) ($this->call($option, 'getId') ?? ''),
                    'label' => $this->entityName($option),
                ];
            }
        }

        return $visual;
    }

    public function isVisualOptionGroup(string $group): bool
    {
        return !\in_array($group, self::GROUP_TEXT, true)
            && \in_array($group, self::GROUP_VISUAL, true);
    }

    /**
     * D6: "Colour" is earned by the REAL property-group name, never by the yarn
     * heuristic. Visual option groups on tools (needle sizes with images) must
     * classify as options, so the (isYarn && isVisual) shortcut is gone; the
     * $isYarn parameter stays for call-site compatibility and is deliberately
     * unused.
     */
    public function isColourOptionGroup(string $group, bool $isYarn): bool
    {
        return \in_array($group, self::GROUP_COLOR, true);
    }

    public function variantDisambiguator(object $product, string $label): string
    {
        $valuesByGroup = [];
        $properties = $this->call($product, 'getProperties');
        if (!is_iterable($properties)) {
            return '';
        }

        foreach ($properties as $property) {
            if (!\is_object($property)) {
                continue;
            }

            $group = $this->entityName($this->call($property, 'getGroup'));
            $value = $this->normaliseVariantLabel($this->entityName($property));
            if ($group === '' || $value === '' || $this->labelContainsPart($label, $value)) {
                continue;
            }

            $valuesByGroup[$group] ??= [];
            if (!\in_array($value, $valuesByGroup[$group], true)) {
                $valuesByGroup[$group][] = $value;
            }
        }

        foreach (self::GROUP_DISAMBIGUATOR_PRIORITY as $group) {
            if (!empty($valuesByGroup[$group])) {
                return implode(' / ', $valuesByGroup[$group]);
            }
        }

        foreach ($valuesByGroup as $values) {
            if ($values !== []) {
                return implode(' / ', $values);
            }
        }

        return '';
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function appendDuplicateDisambiguator(array $items, string $field, bool $productNumber = false): array
    {
        $counts = array_count_values(array_filter(array_map(
            static fn (array $item): string => (string) ($item['label'] ?? ''),
            $items
        )));

        foreach ($items as &$item) {
            $label = (string) ($item['label'] ?? '');
            if (($counts[$label] ?? 0) <= 1) {
                continue;
            }

            $suffix = (string) ($item[$field] ?? '');
            if ($productNumber) {
                $suffix = $this->productNumberSuffix($suffix);
            }
            if ($suffix === '' || $this->labelContainsPart($label, $suffix)) {
                continue;
            }

            $item['label'] = $this->normaliseVariantLabel($label . ' / ' . $suffix);
        }
        unset($item);

        return $items;
    }

    private function compareOptionLabels(string $left, string $right): int
    {
        preg_match_all('/\d+(?:[,.]\d+)?/', $left, $leftMatches);
        preg_match_all('/\d+(?:[,.]\d+)?/', $right, $rightMatches);
        $leftNumbers = array_map(static fn (string $value): float => (float) str_replace(',', '.', $value), $leftMatches[0] ?? []);
        $rightNumbers = array_map(static fn (string $value): float => (float) str_replace(',', '.', $value), $rightMatches[0] ?? []);

        for ($index = 0, $length = max(\count($leftNumbers), \count($rightNumbers)); $index < $length; ++$index) {
            if (!isset($leftNumbers[$index])) {
                return 1;
            }
            if (!isset($rightNumbers[$index])) {
                return -1;
            }
            if ($leftNumbers[$index] !== $rightNumbers[$index]) {
                return $leftNumbers[$index] <=> $rightNumbers[$index];
            }
        }

        return strnatcasecmp($left, $right);
    }

    private function collapseRepeatedVariantLabelPart(string $part): string
    {
        $tokens = array_values(array_filter(preg_split('/\s+/', trim($part)) ?: []));
        $length = \count($tokens);
        if ($length < 2 || $length % 2 !== 0) {
            return trim($part);
        }

        $half = (int) ($length / 2);
        for ($index = 0; $index < $half; ++$index) {
            if (mb_strtolower($tokens[$index]) !== mb_strtolower($tokens[$index + $half])) {
                return trim($part);
            }
        }

        return implode(' ', \array_slice($tokens, 0, $half));
    }

    private function productNumberSuffix(string $productNumber): string
    {
        $parts = array_values(array_filter(explode('-', $productNumber), static fn (string $part): bool => $part !== ''));

        return \count($parts) >= 2 ? $parts[1] : $productNumber;
    }

    private function labelContainsPart(string $label, string $part): bool
    {
        return str_contains(
            mb_strtolower((string) preg_replace('/\s+/', ' ', $label)),
            mb_strtolower((string) preg_replace('/\s+/', ' ', $part))
        );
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

    public function mediaSwatchSrcset(mixed $media, int $minSize = 108): string
    {
        if (!\is_object($media) || (string) $this->call($media, 'getUrl') === '') {
            return '';
        }
        $thumbnails = $this->call($media, 'getThumbnails');
        $candidates = [];
        foreach (is_iterable($thumbnails) ? $thumbnails : [] as $thumbnail) {
            if (!\is_object($thumbnail)) {
                continue;
            }
            $width = (int) $this->call($thumbnail, 'getWidth');
            $height = (int) $this->call($thumbnail, 'getHeight');
            $url = (string) ($this->call($thumbnail, 'getUrl') ?? '');
            if ($width >= $minSize && $height >= $minSize && $url !== '') {
                $candidates[$width] = $url . ' ' . $width . 'w';
            }
        }
        ksort($candidates, SORT_NUMERIC);
        return implode(', ', $candidates);
    }

    private function call(object $entity, string $method): mixed
    {
        if (method_exists($entity, $method)) {
            return $entity->{$method}();
        }

        // PartialEntity (light variant read) has no typed getters; read the
        // loaded field instead, e.g. getOptions -> options.
        $field = lcfirst(substr($method, 3));
        if (str_starts_with($method, 'get') && method_exists($entity, 'has') && method_exists($entity, 'get') && $entity->has($field)) {
            return $entity->get($field);
        }

        return null;
    }
}
