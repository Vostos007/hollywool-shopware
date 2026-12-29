<?php declare(strict_types=1);

/**
 * EU-UI-07 runtime proof: the card composition fact must show the exact
 * Composition axis, never a generic Material option that merely happens to
 * come first (myboshi Bamboo card shrank «60% viscose, 40% cotton» to
 * «cotton» on the myboshi PLP while the PDP showed the exact blend).
 *
 * Instantiates the real ProductCardTwigExtension without its (container)
 * constructor and drives the real extractFacts() over stub property options
 * in the LIVE failing order (Material first). Prints JSON: {case: fibre}.
 *
 * Run: php card_composition_facts_runtime.php
 */

require __DIR__ . '/pdp_v2_render/autoload_twig.php';

require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/ProductCard/ProductCardVariantPresenter.php';
require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ProductCardTwigExtension.php';
require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/ProductCard/RestockBadgeWindow.php';

use Hollywool\Perf\Storefront\Twig\ProductCardTwigExtension;

final class FakeGroup
{
    public function __construct(private string $name, private string $id = '')
    {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTranslated(): array
    {
        return ['name' => $this->name];
    }
}

final class FakeOption
{
    public function __construct(private FakeGroup $group, private string $name)
    {
    }

    public function getGroupId(): string
    {
        return $this->group->getId();
    }

    public function getGroup(): FakeGroup
    {
        return $this->group;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTranslated(): array
    {
        return ['name' => $this->name];
    }
}

final class FakeProduct
{
    /** @param list<FakeOption> $properties */
    public function __construct(private array $properties)
    {
    }

    public function getProperties(): array
    {
        return $this->properties;
    }

    public function getCustomFields(): ?array
    {
        return null;
    }
}

final class FakeCover
{
    public function __construct(private string $url)
    {
    }

    public function getMedia(): self
    {
        return $this;
    }

    public function getUrl(): string
    {
        return $this->url;
    }
}

final class FakeChild
{
    public function __construct(private string $id, private ?FakeCover $cover)
    {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getProductNumber(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->id;
    }

    public function getCover(): ?FakeCover
    {
        return $this->cover;
    }

    public function getActive(): bool
    {
        return true;
    }

    public function getStock(): int
    {
        return 9;
    }

    public function getAvailableStock(): int
    {
        return 9;
    }

    public function getCalculatedMaxPurchase(): int
    {
        return 9;
    }
}

final class FakeParent
{
    /**
     * @param list<FakeOption> $properties
     * @param list<FakeChild> $children
     */
    public function __construct(private array $properties, private array $children)
    {
    }

    public function getName(): string
    {
        return 'Aiguilles';
    }

    public function getProperties(): array
    {
        return $this->properties;
    }

    public function getConfiguratorSettings(): array
    {
        return [];
    }

    public function getChildren(): array
    {
        return $this->children;
    }

    public function getChildCount(): int
    {
        return \count($this->children);
    }
}

$extension = (new \ReflectionClass(ProductCardTwigExtension::class))->newInstanceWithoutConstructor();
(new \ReflectionProperty(ProductCardTwigExtension::class, 'variantPresenter'))
    ->setValue($extension, new \Hollywool\Perf\Storefront\ProductCard\ProductCardVariantPresenter());
$method = new \ReflectionMethod(ProductCardTwigExtension::class, 'extractFacts');
$method->setAccessible(true);

$cases = [
    // The live myboshi Bamboo parent: generic Material BEFORE the exact
    // Composition — iteration order must not shrink the blend to one fibre.
    // fixup #1609 (бот): translated group names reach extractFacts() — German
    // sales channels carry «Zusammensetzung», which must both enter the
    // recognized set and win the composition priority over generic Material.
    "composition_german_translated_group" => new FakeProduct([
        new FakeOption(new FakeGroup('Material'), 'Baumwolle'),
        new FakeOption(new FakeGroup('Zusammensetzung'), '60% Viskose, 40% Baumwolle'),
    ]),
    'material_first_beats_composition' => new FakeProduct([
        new FakeOption(new FakeGroup('Material'), 'cotton'),
        new FakeOption(new FakeGroup('Composition'), '60% viscose, 40% cotton'),
    ]),
    'material_only' => new FakeProduct([
        new FakeOption(new FakeGroup('Material'), 'cotton'),
    ]),
    'composition_only' => new FakeProduct([
        new FakeOption(new FakeGroup('Composition'), '60% viscose, 40% cotton'),
    ]),
    // Composition already first: a later generic Material must not overwrite it.
    'composition_first_stays' => new FakeProduct([
        new FakeOption(new FakeGroup('Composition'), '60% viscose, 40% cotton'),
        new FakeOption(new FakeGroup('Material'), 'cotton'),
    ]),
];

// Live group ids with their live translated names; values in the live format.
$groups = [
    'e88ee0e8a5a258bcbe908e8f2af24b9f' => ['ru' => 'Толщина пряжи (CYC)', 'de' => 'Garnstärke (CYC)', 'fr' => 'Épaisseur du fil (CYC)'],
    'd51c4e23e205586d91eb205a24a1507d' => ['ru' => 'Материал', 'de' => 'Material', 'fr' => 'Matière'],
    'b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5' => ['ru' => 'Состав', 'de' => 'Zusammensetzung', 'fr' => 'Composition'],
    '5061da15efef5209a6feb2700cdbd719' => ['ru' => 'Длина', 'de' => 'Länge', 'fr' => 'Longueur'],
    '4e19006c87455a9cb5ec9e0884e7ca25' => ['ru' => 'Единица продажи', 'de' => 'Verkaufseinheit', 'fr' => 'Unité de vente'],
    'b34141c763ed51e895a854c21e7fdffb' => ['ru' => 'Размер спиц', 'de' => 'Nadelstärke', 'fr' => 'Diamètre des aiguilles'],
];
$values = [
    'ru' => ['DK', 'альпака', '55 % альпака, 45 % шерсть', "ок. 110\u{00A0}м", '50 г', '6 мм'],
    'de' => ['DK', 'Alpaka', '55 % Alpaka, 45 % Wolle', "ca. 110\u{00A0}m", '50 g', '6 mm'],
    'fr' => ['DK', 'alpaga', '55 % alpaga, 45 % laine', "env. 110\u{00A0}m", '50 g', '6 mm'],
];
$primary = new \ReflectionMethod(ProductCardTwigExtension::class, 'primaryFacts');
$primary->setAccessible(true);
$locales = [];
foreach ($values as $locale => $row) {
    $options = [];
    foreach (array_keys($groups) as $i => $id) {
        $options[] = new FakeOption(new FakeGroup($groups[$id][$locale], $id), $row[$i]);
    }
    $facts = $method->invoke($extension, new FakeProduct($options));
    $locales[$locale] = array_column($primary->invoke($extension, $facts, $facts['weight'] !== ''), 'value', 'slot');
}

// Length and Sales unit win over the yarn-only groups in any order; those fill gaps.
$meterage = new FakeOption(new FakeGroup('Метраж пряжи', '2dc597c47c435dfcadd62da644cbd0b8'), '110 м');
$ball = new FakeOption(new FakeGroup('Вес мотка', '07eb34c7ba315d29b46738d79ba68f8d'), '50 г');
$length = new FakeOption(new FakeGroup('Длина', '5061da15efef5209a6feb2700cdbd719'), '100 м');
$unit = new FakeOption(new FakeGroup('Единица продажи', '4e19006c87455a9cb5ec9e0884e7ca25'), '10x50 г');
$measures = static function (FakeOption ...$options) use ($method, $extension): array {
    $facts = $method->invoke($extension, new FakeProduct($options));

    return [$facts['length'], $facts['unit']];
};

// Needles in the French shop: size 4 alone has a photo. Knowing the groups by id
// must not add facts or move the card to another size.
$needles = static function (bool $withIds, bool $asYarn) use ($extension): array {
    $id = static fn (string $value): string => $withIds ? $value : '';
    $properties = [
        new FakeOption(new FakeGroup('Matière', $id('d51c4e23e205586d91eb205a24a1507d')), 'acier'),
        new FakeOption(new FakeGroup('Longueur', $id('5061da15efef5209a6feb2700cdbd719')), '15 cm'),
        new FakeOption(new FakeGroup('Unité de vente', $id('4e19006c87455a9cb5ec9e0884e7ca25')), '5 pièces'),
    ];
    if ($asYarn) {
        $properties[] = new FakeOption(new FakeGroup('Composition', $id('b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5')), '100 % laine');
    }

    return $extension->buildCardData(new FakeParent($properties, [
        new FakeChild('size-3', null),
        new FakeChild('size-4', new FakeCover('https://example.test/4.jpg')),
    ]));
};

$out = [
    'needles' => [
        'withIds' => $needles(true, false),
        'withoutIds' => $needles(false, false),
        'yarnFacts' => array_column($needles(true, true)['facts'], 'value', 'slot'),
    ],
    'locales' => $locales,
    'measures' => [
        'both' => $measures($meterage, $ball, $length, $unit),
        'fallback' => $measures($meterage, $ball),
        'asInMain' => $measures(
            new FakeOption(new FakeGroup('Length'), '100 cm (ca. 40 in)'),
            new FakeOption(new FakeGroup('Sales unit'), '0'),
        ),
    ],
];
foreach ($cases as $name => $product) {
    $facts = $method->invoke($extension, $product);
    $out[$name] = $facts['fibre'];
}

// Non-EN/DE locales (RU, FR, DE): group names are localized, so recognition
// must succeed via canonical Shopware property group IDs with zero extra queries.
$localized = [
    'ru_by_group_id' => new FakeProduct([
        new FakeOption(new FakeGroup('Толщина пряжи', 'e88ee0e8a5a258bcbe908e8f2af24b9f'), 'DK'),
        new FakeOption(new FakeGroup('Материал', 'd51c4e23e205586d91eb205a24a1507d'), 'шерсть'),
        new FakeOption(new FakeGroup('Состав', 'b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5'), '55% альпака, 23% шерсть, 22% полиамид'),
        new FakeOption(new FakeGroup('Метраж', '2dc597c47c435dfcadd62da644cbd0b8'), '110 м'),
        new FakeOption(new FakeGroup('Вес мотка', '07eb34c7ba315d29b46738d79ba68f8d'), '50 г'),
        new FakeOption(new FakeGroup('Спицы', 'b34141c763ed51e895a854c21e7fdffb'), '6 мм'),
    ]),
    'fr_by_group_id' => new FakeProduct([
        new FakeOption(new FakeGroup('Épaisseur', 'e88ee0e8a5a258bcbe908e8f2af24b9f'), 'DK'),
        new FakeOption(new FakeGroup('Composition', 'b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5'), '55% alpaga, 23% laine, 22% polyamide'),
        new FakeOption(new FakeGroup('Métrage', '5061da15efef5209a6feb2700cdbd719'), '110 m'),
        new FakeOption(new FakeGroup('Unité de vente', '4e19006c87455a9cb5ec9e0884e7ca25'), '50 g'),
        new FakeOption(new FakeGroup('Aiguilles', 'b34141c763ed51e895a854c21e7fdffb'), '6 mm'),
    ]),
];
foreach ($localized as $name => $product) {
    $out[$name] = $method->invoke($extension, $product);
}

echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
