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

use Hollywool\Perf\Storefront\Twig\ProductCardTwigExtension;

final class FakeGroup
{
    public function __construct(private string $name)
    {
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

$extension = (new \ReflectionClass(ProductCardTwigExtension::class))->newInstanceWithoutConstructor();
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

$out = [];
foreach ($cases as $name => $product) {
    $facts = $method->invoke($extension, $product);
    $out[$name] = $facts['fibre'];
}

echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
