<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Specs;

class ProductSpecsBuilder
{
    private const DEFINITIONS = [
        'yarnWeight' => [
            'order' => 10,
            'label' => 'Yarn weight',
            'aliases' => ['yarn weight', 'yarn weight cyc', 'weight class'],
        ],
        'composition' => [
            'order' => 20,
            'label' => 'Composition',
            'aliases' => ['composition', 'fiber', 'fibre'],
        ],
        'yardage' => [
            'order' => 30,
            'label' => 'Length',
            'aliases' => ['yardage', 'length', 'meterage', 'metrage', 'yarn meterage'],
        ],
        'salesUnit' => [
            'order' => 40,
            'label' => 'Ball weight',
            'aliases' => ['sales unit', 'ball size', 'skein weight', 'unit', 'yarn ball weight'],
        ],
        'needleSize' => [
            'order' => 50,
            'label' => 'Needles',
            'aliases' => ['needle size', 'needles', 'recommended needle size'],
        ],
        'hookSize' => [
            'order' => 55,
            'label' => 'Hook',
            'aliases' => ['hook size', 'hooks', 'recommended hook size'],
        ],
        'gauge' => [
            'order' => 60,
            'label' => 'Gauge',
            'aliases' => ['gauge', 'tension', 'knitting gauge'],
        ],
        'care' => [
            'order' => 70,
            'label' => 'Care',
            'aliases' => ['care', 'care instructions', 'washing instructions'],
        ],
        'certification' => [
            'order' => 80,
            'label' => 'Certified',
            'aliases' => ['certification', 'certificate', 'certified'],
        ],
        'origin' => [
            'order' => 90,
            'label' => 'Made in',
            'aliases' => ['origin', 'country of origin', 'made in'],
        ],
        'needleLength' => [
            'order' => 110,
            'label' => 'Length',
            'aliases' => ['needle length'],
        ],
        'needleMaterial' => [
            'order' => 120,
            'label' => 'Material',
            'aliases' => ['needle material'],
        ],
        'needleType' => [
            'order' => 130,
            'label' => 'Type',
            'aliases' => ['needle type'],
        ],
        'hookLength' => [
            'order' => 140,
            'label' => 'Length',
            'aliases' => ['hook length'],
        ],
        'hookMaterial' => [
            'order' => 150,
            'label' => 'Material',
            'aliases' => ['hook material'],
        ],
        'hookType' => [
            'order' => 160,
            'label' => 'Type',
            'aliases' => ['hook type'],
        ],
        'material' => [
            'order' => 170,
            'label' => 'Material',
            'aliases' => ['material'],
        ],
        'craft' => [
            'order' => 210,
            'label' => 'Craft',
            'aliases' => ['craft'],
        ],
        'format' => [
            'order' => 220,
            'label' => 'Format',
            'aliases' => ['format'],
        ],
        'language' => [
            'order' => 230,
            'label' => 'Language',
            'aliases' => ['language'],
        ],
    ];

    private const GROUP_ID_SLOTS = [
        'e88ee0e8a5a258bcbe908e8f2af24b9f' => 'yarnWeight',
        'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4' => 'yarnWeight',
        'b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5' => 'composition',
        '2dc597c47c435dfcadd62da644cbd0b8' => 'yardage',
        '5061da15efef5209a6feb2700cdbd719' => 'yardage',
        'e7d7f006f5ee52639a44b3852389625d' => 'yardage',
        '07eb34c7ba315d29b46738d79ba68f8d' => 'salesUnit',
        '4e19006c87455a9cb5ec9e0884e7ca25' => 'salesUnit',
        'f06ae85d9e3956c790680b95baa55b4e' => 'salesUnit',
        'b34141c763ed51e895a854c21e7fdffb' => 'needleSize',
        '30de3d33df515809ac6fc715dea86b49' => 'hookSize',
        'da055cdff4155437ac1a0d8a1a361e3d' => 'gauge',
        'bf4289cae882557dad0e6dc84f2380eb' => 'care',
        'f7f31356363e58d88babefd5e7daba3b' => 'certification',
        '59feec8126dc5dfbbc9e57967b820fe9' => 'origin',
        '5ad06864488c5e498600ef5385622c01' => 'needleLength',
        '3c139618a13259d29435da43ed426085' => 'needleMaterial',
        '47318cd7b4055d3e8cf3128983ad0e22' => 'needleType',
        'ee8d3caf3e2853f88542df205cccda18' => 'hookLength',
        'a7db604827925710a2c7d31550165d31' => 'hookMaterial',
        '7bb0bd832c5c5bc197d2f180255a9137' => 'hookType',
        'd51c4e23e205586d91eb205a24a1507d' => 'material',
        '29255767fc8f5fe6a7ff513b354ad994' => 'craft',
        'd4715d43ac62564286d8e13b472765b9' => 'format',
        '7daf0026bd7653538b17bc19b7fd7819' => 'language',
    ];

    /**
     * Owner decision #2 (OWNER-DECISIONS-text-hygiene.md): Color and Shade
     * render LAST on the properties tab (300/310) because they already sit in
     * the variant name. Everything the registry does not know falls back to
     * 240 + loop index in the template: after the known slots (max 230) and
     * BEFORE Color/Shade — 1000+ pushed unranked groups behind the tail and
     * broke the "Color and Shade last" contract (Codex #870, kPq).
     */
    private const TAB_GROUP_ID_ORDER = [
        '210ac956196f5200a5371b17105b8dfd' => 300, // Color
        '461793d65d2654e98369be7582d06912' => 300, // Color (supplier duplicate)
        'd2496415b009598b8922229474baa36a' => 310, // Shade
    ];

    /**
     * The properties tab and the buy-widget spec strip must agree on order on
     * every locale, so the tab reads the same registry: group id -> order.
     *
     * @return array<string, int>
     */
    public static function groupOrderTable(): array
    {
        $table = [];
        foreach (self::GROUP_ID_SLOTS as $groupId => $slot) {
            $table[$groupId] = self::DEFINITIONS[$slot]['order'];
        }
        foreach (self::TAB_GROUP_ID_ORDER as $groupId => $order) {
            $table[$groupId] = $order;
        }

        return $table;
    }

    /**
     * Every Care option by id, so the icon is the same in all languages.
     * A number is shown only when the option itself names a temperature.
     */
    private const CARE_ICON_TOKENS = [
        '4430e15f33ac5559b2db955664663f5d' => ['class' => 'wash', 'text' => '30'],
        'a67714fc54cf5829835e596f8c9d264c' => ['class' => 'wash', 'text' => '40'],
        'f358c47e6b675edb874eeefedfa95237' => ['class' => 'wash', 'text' => '60'],
        'fd932a78cc95295ea61335b23d455fd1' => ['class' => 'wash', 'text' => '60'],
        '1f4a4ddfe16156daa216d961ae1f4ed6' => ['class' => 'wash', 'text' => ''],
        'f233b60a1cc35f479bcf9dd42b4da1fe' => ['class' => 'wash', 'text' => ''],
        '189e089b283155aa87fb49eb41eb095b' => ['class' => 'wash', 'text' => '30'],
        '6df4174484c950c2b58928ff2dd301db' => ['class' => 'wash', 'text' => '30'],
        '29f2759a10685c899f944ce6c4bbb65d' => ['class' => 'wash', 'text' => '60'],
        '8da4275401ac3e293ffbf83827453671' => ['class' => 'wash', 'text' => '95'],
        '72f27afaff06516fb213c2a3620aaab5' => ['class' => 'wash', 'text' => '40'],
        '7a6a823607565c62a8c25767cd07f750' => ['class' => 'wash', 'text' => ''],
        'a6cccbdc9d8c57c9be7f86f1e7b64e82' => ['class' => 'wash', 'text' => '30'],
        'ac0f6582faeb5bfe86ffcc1d35a14966' => ['class' => 'wash', 'text' => '30'],
        'cca2c4a2f3485073b87e459abae9d805' => ['class' => 'wash', 'text' => '40'],
        'd53e5f2c387d52d48511b047fb1c589c' => ['class' => 'no-bleach', 'text' => ''],
        'f93e57db51af5bf0b93fbe2c8169204a' => ['class' => 'no-iron', 'text' => ''],
        '349eb92fc8b05a1490523c6a01b797f8' => ['class' => 'no-tumble', 'text' => ''],
        '1ecc6303c68353f7b3e53c7d85c8a92f' => ['class' => 'care', 'text' => 'i'],
        '31c223f242e8512e92fff63d03670911' => ['class' => 'care', 'text' => 'i'],
        '95cf5bab01ec58c6baab0f00699724e0' => ['class' => 'care', 'text' => 'i'],
        'a8614e21a4833d0eb17dfc5628786b05' => ['class' => 'dry-clean', 'text' => 'P'],
        '320ab4fd5cba52e182058f6809a073d6' => ['class' => 'dry-clean', 'text' => 'P'],
        '07d5e8ec853a544a9b8964b06a1fe568' => ['class' => 'dry-flat', 'text' => ''],
        'b72ea4d109c65b8182474d8629957a2a' => ['class' => 'dry-flat', 'text' => ''],
        'ec76c6cc923053c29dc9e84fedee1e63' => ['class' => 'iron', 'text' => '•'],
        '06bf81fe76b8a2077d59c20f68c47efb' => ['class' => 'iron', 'text' => '••'],
        'f33ef03b090b59549d7cc0697a123c0d' => ['class' => 'iron', 'text' => '••'],
        '7ead86504963f99c34638d13375e3431' => ['class' => 'iron', 'text' => '•••'],
        '68ab1528197454c9bb2030d55d94ad25' => ['class' => 'iron', 'text' => '•••'],
    ];

    private const HIDDEN_OPTION_IDS = [
        'cecf89d13a775d10ae340d896d8778d6',
        'eda64964269c507ba3e1aef753b3817c',
    ];

    /**
     * Fiber names across the shop languages (en/de/fr/ru) mapped to one
     * canonical token. BL 29.09 Peer Gynt: the supplier syncs the SAME
     * composition into the Composition group («100% wool») and the Material
     * group («100% Wolle»); the key-facts line rendered both — a language
     * duplicate, not two fibers. Only these pairs may ever be collapsed;
     * percentages and unknown fibers compare as written.
     */
    private const FIBER_TOKENS = [
        'wool' => 'wool', 'wolle' => 'wool', 'laine' => 'wool', 'шерсть' => 'wool',
        'schurwolle' => 'wool', 'merino' => 'merino', 'меринос' => 'merino',
        'cotton' => 'cotton', 'baumwolle' => 'cotton', 'coton' => 'cotton', 'хлопок' => 'cotton',
        'silk' => 'silk', 'seide' => 'silk', 'soie' => 'silk', 'шёлк' => 'silk', 'шелк' => 'silk',
        'linen' => 'linen', 'leinen' => 'linen', 'lin' => 'linen', 'лён' => 'linen', 'лен' => 'linen',
        'mohair' => 'mohair', 'мохер' => 'mohair',
        'viscose' => 'viscose', 'viskose' => 'viscose', 'вискоза' => 'viscose',
        'polyamide' => 'polyamide', 'polyamid' => 'polyamide', 'полиамид' => 'polyamide', 'nylon' => 'polyamide',
        'acrylic' => 'acrylic', 'acryl' => 'acrylic', 'acrylique' => 'acrylic', 'акрил' => 'acrylic',
        'alpaca' => 'alpaca', 'alpaka' => 'alpaca', 'альпака' => 'alpaca',
        'cashmere' => 'cashmere', 'kaschmir' => 'cashmere', 'cachemire' => 'cashmere', 'кашемир' => 'cashmere',
        'polyester' => 'polyester', 'полиэстер' => 'polyester',
        'elastane' => 'elastane', 'elastan' => 'elastane', 'élasthanne' => 'elastane', 'эластан' => 'elastane',
    ];

    private const DENYLIST = [
        'color',
        'colour',
        'farbe',
        'couleur',
        'shade',
        'manufacturer',
        'product option',
        'test',
    ];

    /**
     * @param list<array{group: string, value: string, groupId?: string, optionId?: string}> $rows
     * @return list<array{slot: string, label: string, values: list<string>, order: int, tokens?: list<array{class: string, text: string}|null>}>
     */
    public function buildFromRows(array $rows): array
    {
        $buckets = [];
        $seen = [];
        $exactYarnMeterageGroupId = '2dc597c47c435dfcadd62da644cbd0b8';
        $hasExactYarnMeterage = \in_array(
            $exactYarnMeterageGroupId,
            array_map(
                static fn (array $row): string => strtolower(trim($row['groupId'] ?? '')),
                $rows
            ),
            true
        );

        foreach ($rows as $row) {
            $groupId = strtolower(trim($row['groupId'] ?? ''));
            $optionId = strtolower(trim($row['optionId'] ?? ''));
            $group = trim($row['group'] ?? '');
            $value = trim($row['value'] ?? '');
            if (($groupId === '' && $group === '') || $value === '') {
                continue;
            }
            if (\in_array($optionId, self::HIDDEN_OPTION_IDS, true)) {
                continue;
            }

            $groupKey = $this->normalise($group);
            if (\in_array($groupKey, self::DENYLIST, true) || str_starts_with($groupKey, 'kategorienr')) {
                continue;
            }

            $idSlot = self::GROUP_ID_SLOTS[$groupId] ?? null;
            $slot = $this->slotFor($groupId, $groupKey, $value);
            if ($slot === null) {
                continue;
            }
            if ($slot === 'yardage' && $hasExactYarnMeterage && $groupId !== $exactYarnMeterageGroupId) {
                continue;
            }

            $definition = self::DEFINITIONS[$slot];
            $buckets[$slot] ??= [
                'slot' => $slot,
                'label' => $definition['label'],
                'values' => [],
                'order' => $definition['order'],
            ];
            if ($slot === 'care') {
                $buckets[$slot]['tokens'] ??= [];
            }
            if ($slot === 'composition') {
                $buckets[$slot]['sources'] ??= [];
            }

            $valueKey = $this->valueKey($value);
            if (!isset($seen[$slot][$valueKey])) {
                $seen[$slot][$valueKey] = true;
                $buckets[$slot]['values'][] = $value;
                if ($slot === 'composition') {
                    $buckets[$slot]['sources'][] = (($idSlot ?? null) === 'material' || $groupKey === 'material') ? 'material' : 'canonical';
                }
                if ($slot === 'care') {
                    $buckets[$slot]['tokens'][] = self::CARE_ICON_TOKENS[$optionId] ?? null;
                }
            }
        }

        foreach (['needleSize', 'hookSize'] as $rangeSlot) {
            if (isset($buckets[$rangeSlot])) {
                $buckets[$rangeSlot]['values'] = $this->mergeMetricRanges($buckets[$rangeSlot]['values']);
            }
        }
        if (isset($buckets['composition'], $buckets['material'])) {
            unset($buckets['material']);
        }
        if (isset($buckets['composition'])) {
            $buckets['composition']['values'] = $this->dropCompositionLanguageDuplicates(
                $buckets['composition']['values'],
                $buckets['composition']['sources'] ?? []
            );
            unset($buckets['composition']['sources']);
        }

        // DIAG-hanabi: 'Sales unit' means ball weight only on yarn; on fabric
        // (and on needles/hooks — a needle has no ball weight) it is the number
        // of units per sales pack. Yarn is recognised by its yarnWeight bucket;
        // needleSize/hookSize alone do NOT make a product yarn. Anything else
        // gets the neutral slot whose label comes from the salesUnitNeutral
        // snippet key (Twig falls back to 'label' when the key is missing).
        $isYarn = isset($buckets['yarnWeight']);
        if (!$isYarn && isset($buckets['salesUnit'])) {
            $buckets['salesUnit']['slot'] = 'salesUnitNeutral';
            $buckets['salesUnit']['label'] = 'Sales unit';
        }

        $specs = array_values($buckets);
        usort($specs, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);

        return $specs;
    }

    private function slotFor(string $groupId, string $groupKey, string $value): ?string
    {
        $idSlot = self::GROUP_ID_SLOTS[$groupId] ?? null;
        if (($idSlot === 'material' || $groupKey === 'material') && str_contains($value, '%')) {
            return 'composition';
        }
        if ($idSlot !== null) {
            return $idSlot;
        }

        foreach (self::DEFINITIONS as $slot => $definition) {
            foreach ($definition['aliases'] as $alias) {
                if ($groupKey === $this->normalise($alias)) {
                    return $slot;
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function mergeMetricRanges(array $values): array
    {
        if (\count($values) < 2) {
            return $values;
        }

        $min = null;
        $max = null;

        foreach ($values as $value) {
            if (!preg_match('/^([0-9]+(?:[.,][0-9]+)?)\\s*[-–]\\s*([0-9]+(?:[.,][0-9]+)?)\\s*mm$/i', $value, $matches)) {
                return $values;
            }

            $from = (float) str_replace(',', '.', $matches[1]);
            $to = (float) str_replace(',', '.', $matches[2]);
            $min = $min === null ? $from : min($min, $from);
            $max = $max === null ? $to : max($max, $to);
        }

        return [$this->formatNumber($min) . '-' . $this->formatNumber($max) . ' mm'];
    }

    private function formatNumber(float $value): string
    {
        $formatted = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');

        return $formatted === '' ? '0' : $formatted;
    }

    /**
     * Dedupe key for a rendered value: whitespace- and case-insensitive, so
     * "165m" and "165 m" from duplicate property options collapse to one chip.
     */
    private function valueKey(string $value): string
    {
        return preg_replace('/\\s+/u', '', mb_strtolower($value)) ?? $value;
    }

    /**
     * BL 29.09 Peer Gynt (191-0001100-005223): the key-facts line showed
     * «100% Wolle · 100% wool» — the same composition synced twice, once into
     * the Material group (German text, no EN translation) and once into the
     * canonical Composition group. Values collapse only when their
     * percentage+fiber fingerprints match (a proven language duplicate).
     * A canonical label wins over an equivalent Material label, but a
     * genuinely different composition (other percentages or fibers) is kept.
     *
     * @param list<string> $values
     * @param list<string> $sources parallel to $values ('canonical'|'material')
     * @return list<string>
     */
    private function dropCompositionLanguageDuplicates(array $values, array $sources): array
    {
        $kept = [];
        $seenFingerprints = [];
        foreach ($values as $index => $value) {
            $fingerprint = $this->compositionFingerprint($value);
            if ($fingerprint === null) {
                $kept[] = $value;
                continue;
            }

            $source = $sources[$index] ?? 'canonical';
            if (!isset($seenFingerprints[$fingerprint])) {
                $seenFingerprints[$fingerprint] = ['index' => count($kept), 'source' => $source];
                $kept[] = $value;
                continue;
            }

            // Equivalent Material text is a fallback. If it arrived before the
            // canonical label, replace its display text without changing order.
            $existing = $seenFingerprints[$fingerprint];
            if ($source === 'canonical' && $existing['source'] === 'material') {
                $kept[$existing['index']] = $value;
                $seenFingerprints[$fingerprint]['source'] = 'canonical';
            }
        }

        return $kept;
    }

    /**
     * Language-neutral composition fingerprint: sorted "percent|fiber" pairs.
     * Fiber words are mapped through FIBER_TOKENS so «100% Wolle» and
     * «100% wool» collapse, while «53% cotton, 33% viscose, 14% linen» stays
     * distinct from any other blend. Unknown fiber words compare verbatim.
     */
    private function compositionFingerprint(string $value): ?string
    {
        $normalized = mb_strtolower(trim($value));
        if ($normalized === '') {
            return null;
        }
        if (!preg_match_all('/([0-9]+(?:[.,][0-9]+)?)\s*%\s*([^%]+?)(?=(?:[0-9]+(?:[.,][0-9]+)?\s*%)|$)/u', $normalized, $matches, PREG_SET_ORDER)) {
            return 'fiber:' . $this->fiberToken($normalized);
        }

        $pairs = [];
        foreach ($matches as $match) {
            $percent = str_replace(',', '.', $match[1]);
            if (str_contains($percent, '.')) {
                $percent = rtrim(rtrim($percent, '0'), '.');
            }
            if ($percent === '' || $percent === '0') {
                $percent = '0';
            }
            $pairs[] = $percent . '|' . $this->fiberToken($match[2]);
        }
        sort($pairs);

        return implode(';', $pairs);
    }

    /** Strip separators/punctuation and map every fiber word to its canonical token. */
    private function fiberToken(string $text): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim($text))) ?: [];
        $tokens = [];
        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            $tokens[] = self::FIBER_TOKENS[$word] ?? $word;
        }
        sort($tokens);

        return implode(' ', $tokens);
    }

    private function normalise(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/\\([^)]*\\)/', '', $value) ?? $value;
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\\s+/', ' ', $value) ?? $value);
    }
}
