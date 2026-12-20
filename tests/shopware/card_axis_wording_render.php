<?php declare(strict_types=1);

/**
 * EU-UI-11 (#1606 review) behavioral harness: runs the REAL
 * ProductCardTwigExtension::buildCardData over stub products whose variants
 * use named axes, and prints the wording-relevant flags per case.
 *
 * Usage: php card_axis_wording_render.php
 * Output: {"<case>": {"optionGroupName": "...", "isColourGroup": bool, "isColourOptions": bool}}
 */

namespace Twig\Extension {
    class AbstractExtension {}
}

namespace Doctrine\DBAL {
    class Connection {}
}

namespace Shopware\Core\System\SystemConfig {
    interface SystemConfigService {}
}

namespace Psr\Log {
    interface LoggerInterface {}
}

namespace HwCardAxisRender {

    use Hollywool\Perf\Storefront\Twig\ProductCardTwigExtension;

    require_once __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Locale/LocaleSurfacePolicy.php';
    require_once __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/ProductCard/ProductCardVariantPresenter.php';
    require_once __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/ProductCard/RestockBadgeWindow.php';
    require_once __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ProductCardTwigExtension.php';

    final class StubGroup
    {
        public function __construct(private readonly string $name) {}
        public function getTranslated(): array { return ['name' => $this->name]; }
        public function getName(): string { return $this->name; }
    }

    final class StubOption
    {
        public function __construct(private readonly string $group, private readonly string $name) {}
        public function getGroup(): StubGroup { return new StubGroup($this->group); }
        public function getTranslated(): array { return ['name' => $this->name]; }
        public function getName(): string { return $this->name; }
    }

    final class StubSetting
    {
        public function __construct(private readonly StubOption $option) {}
        public function getOption(): StubOption { return $this->option; }
        public function getMedia(): ?object { return null; }
    }

    final class StubPrice
    {
        public function __construct(private readonly float $unitPrice) {}
        public function getUnitPrice(): float { return $this->unitPrice; }
    }

    final class StubChild
    {
        public function __construct(
            private readonly string $id,
            private readonly string $number,
            private readonly array $options,
            private readonly float $price,
            private readonly int $stock = 9,
        ) {}
        public function getId(): string { return $this->id; }
        public function getProductNumber(): string { return $this->number; }
        public function getOptions(): array { return $this->options; }
        public function getCalculatedPrice(): StubPrice { return new StubPrice($this->price); }
        public function getPrice(): array { return []; }
        public function getAvailableStock(): int { return $this->stock; }
        public function getStock(): int { return $this->stock; }
        public function getMinPurchase(): int { return 1; }
        public function getPurchaseSteps(): int { return 1; }
        public function getCalculatedMaxPurchase(): int { return $this->stock; }
        public function getActive(): bool { return true; }
        public function getTranslated(): array { return ['name' => $this->number]; }
        public function getName(): string { return $this->number; }
        public function getProperties(): array { return []; }
        public function getParentId(): ?string { return 'parent'; }
    }

    final class StubProduct
    {
        public function __construct(
            private readonly string $name,
            private readonly array $settings,
            private readonly array $children,
            private readonly array $properties = [],
        ) {}
        public function getName(): string { return $this->name; }
        public function getTranslated(): array { return ['name' => $this->name]; }
        public function getManufacturer(): ?object { return null; }
        public function getProperties(): array { return $this->properties; }
        public function getConfiguratorSettings(): array { return $this->settings; }
        public function getChildCount(): int { return \count($this->children); }
        public function getChildren(): array { return $this->children; }
        public function getCustomFields(): ?array { return null; }
        public function getActive(): bool { return true; }
        public function getAvailableStock(): int { return 50; }
        public function getStock(): int { return 50; }
    }

    $ref = new \ReflectionClass(ProductCardTwigExtension::class);
    $extension = $ref->newInstanceWithoutConstructor();
    $prop = $ref->getProperty('variantPresenter');
    $prop->setValue($extension, new \Hollywool\Perf\Storefront\ProductCard\ProductCardVariantPresenter());

    $childrenFor = static function (string $group, array $labels, float $price) {
        $out = [];
        foreach ($labels as $i => $label) {
            $option = new StubOption($group, $label);
            $out[] = new StubChild('c-' . $group . '-' . $i, 'SN-' . $group . '-' . $i, [$option], $price);
        }
        return $out;
    };

    // 1. Yarn whose single axis is the named non-visual group "Weight" (a 100 g
    //    weight property makes the yarn heuristic TRUE — the legacy fallback
    //    would print colours; the axis rule must win).
    $weightYarn = new StubProduct(
        'Yarn Weight Axis',
        [new StubSetting(new StubOption('Weight', '100 g'))],
        $childrenFor('Weight', ['DK', 'Lace', 'Worsted'], 6.79),
        [new StubOption('Weight', '100 g')],
    );

    // 2. Yarn whose single axis is "Colour" without swatch media: the real
    //    colour group must keep the colour wording.
    $colourYarn = new StubProduct(
        'Yarn Colour Axis',
        [new StubSetting(new StubOption('Colour', 'Cappuccino'))],
        $childrenFor('Colour', ['Cappuccino', 'Black'], 3.30),
    );

    // 3. Ambiguous two-group variant: the axis cannot be resolved -> legacy fallback.
    $twoGroups = new StubProduct(
        'Yarn Two Groups',
        [new StubSetting(new StubOption('Weight', '100 g')), new StubSetting(new StubOption('Colour', 'Red'))],
        $childrenFor('Weight', ['DK', 'Lace'], 5.50),
    );

    $out = [];
    foreach (['weight_axis' => $weightYarn, 'colour_axis' => $colourYarn, 'two_groups' => $twoGroups] as $case => $product) {
        $card = $extension->buildCardData($product);
        $out[$case] = [
            'optionGroupName' => (string) ($card['optionGroupName'] ?? ''),
            'isColourGroup' => (bool) ($card['isColourGroup'] ?? false),
            'isColourOptions' => (bool) ($card['isColourOptions'] ?? false),
            'optionCount' => (int) ($card['optionCount'] ?? 0),
        ];
    }

    echo json_encode($out), "\n";
}
