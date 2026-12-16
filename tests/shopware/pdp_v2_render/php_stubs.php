<?php declare(strict_types=1);

/**
 * Namespace stubs that let the REAL plugin PHP (subscriber + Twig extension)
 * execute under php CLI without a Shopware installation. The real formatting
 * path is exercised: ConfiguratorPreviewTwigExtension calls
 * CurrencyFormatter::formatCurrencyByLanguage with the sales channel context.
 */

namespace Shopware\Core\System\Currency {
    if (!class_exists(CurrencyFormatter::class)) {
    class CurrencyFormatter
    {
        public const LOCALE_SHAPES = [
            'en-GB' => ['€', '', '.', ','],
            'de-DE' => ['', ' €', ',', '.'],
            'fr-FR' => ['', ' €', ',', ' '],
            'ru-RU' => ['', ' €', ',', ' '],
        ];

        public static ?string $lastLanguageId = null;
        public static ?string $lastIso = null;
        public static ?float $lastPrice = null;

        public function formatCurrencyByLanguage(float $price, string $currency, string $languageId, $context = null, ?int $decimals = null): string
        {
            self::$lastLanguageId = $languageId;
            self::$lastIso = $currency;
            self::$lastPrice = $price;
            [$prefix, $suffix, $decimal, $thousands] = self::LOCALE_SHAPES[$languageId] ?? self::LOCALE_SHAPES['de-DE'];
            $formatted = number_format($price, $decimals ?? 2, $decimal, $thousands);

            return $prefix . $formatted . $suffix;
        }
    }

    }

    class CurrencyEntity
    {
        /** @param array<string, mixed> $data */
        public function __construct(private array $data = []) {}

        public function setIsoCode(string $iso): void { $this->data['isoCode'] = $iso; }

        public function getIsoCode(): ?string { return $this->data['isoCode'] ?? null; }
    }
}

namespace Shopware\Core\Framework {
    class Context
    {
        public function __construct(private string $languageId = 'de-DE', private array $rounding = ['decimals' => 2]) {}

        public function getLanguageId(): string { return $this->languageId; }

        public function getRounding(): \Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig
        {
            return new \Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig((int) ($this->rounding['decimals'] ?? 2), 0.01, true);
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Pricing {
    class CashRoundingConfig {
        public function __construct(private int $decimals, private float $interval, private bool $roundForNet) {}
        public function getDecimals(): int { return $this->decimals; }
    }
}

namespace Shopware\Core\Framework\Struct {
    class Struct {}
    class ArrayEntity extends Struct
    {
        /** @param array<string, mixed> $data */
        public function __construct(private array $data = []) {}
        public function get(string $key): mixed { return $this->data[$key] ?? null; }
        public function has(string $key): bool { return isset($this->data[$key]); }
    }
}

namespace Symfony\Contracts\Translation {
    interface TranslatorInterface
    {
        public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string;
    }
}

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}

namespace Shopware\Storefront\Page\Product {
    use Shopware\Core\Framework\Struct\Struct;

    class ProductPageLoadedEvent extends Struct {}

    class ProductPage extends Struct
    {
        /** @var array<string, mixed> */
        private array $extensions = [];

        public function addExtension(string $name, $extension): void { $this->extensions[$name] = $extension; }
        public function getExtension(string $name): ?\Shopware\Core\Framework\Struct\ArrayEntity { return $this->extensions[$name] ?? null; }
    }
}

namespace Shopware\Core\System\SalesChannel {
    use Shopware\Core\Framework\Context;
    use Shopware\Core\System\Currency\CurrencyEntity;

    class SalesChannelContext
    {
        public function __construct(private Context $context, private CurrencyEntity $currency) {}
        public function getContext(): Context { return $this->context; }
        public function getCurrency(): CurrencyEntity { return $this->currency; }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel {
    use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
    use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;

    class SalesChannelProductEntity
    {
        /** @param array<string, mixed> $variant */
        public function __construct(private array $variant) {}

        public function getTranslated(): array
        {
            return [
                'name' => $this->variant['name'],
                'customFields' => $this->variant['customFields'] ?? [
                    'hollywool_variant_stock_state' => $this->variant['stockState'],
                    'hollywool_variant_available_stock' => $this->variant['stock'],
                    'hollywool_variant_restock_time' => $this->variant['restockTime'] ?? 0,
                ],
            ];
        }

        public function getName(): string { return $this->variant['name']; }

        /** Mirror Shopware's cover property access for the real Twig renderer fixture. */
        public function getCover(): ?array { return $this->variant['cover'] ?? null; }
        public function getCoverId(): ?string { return $this->variant['coverId'] ?? null; }

        public function getOptions(): array
        {
            return array_map(
                static fn (array $option) => new \Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity($option),
                $this->variant['options'] ?? [],
            );
        }

        public function getCalculatedPrice(): CalculatedPrice
        {
            $reference = $this->variant['referencePrice'];
            $ref = $reference === null ? null : new \Shopware\Core\Checkout\Cart\Price\Struct\ReferencePrice(
                (float) $reference,
                0.05,
                (float) ($this->variant['referenceUnit'] ?? 1.0),
                (string) ($this->variant['unitName'] ?? 'kg'),
            );

            return new CalculatedPrice(
                (float) $this->variant['unitPrice'],
                (float) $this->variant['unitPrice'],
                new \Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection([]),
                new \Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection([]),
                1,
                $ref,
            );
        }

        public function getCalculatedPrices(): PriceCollection { return new PriceCollection([]); }
        public function getAvailableStock(): int { return (int) $this->variant['stock']; }
        public function getStock(): int { return (int) $this->variant['stock']; }
        public function getRestockTime(): int { return (int) ($this->variant['restockTime'] ?? 0); }
        public function getCustomFields(): array { return []; }
    }
}

namespace Shopware\Core\Checkout\Cart\Tax\Struct {
    class CalculatedTaxCollection
    {
        /** @param array<int, mixed> $items */
        public function __construct(private array $items = []) {}
        /** @return array<int, mixed> */
        public function getElements(): array { return $this->items; }
    }
    class TaxRuleCollection
    {
        /** @param array<int, mixed> $items */
        public function __construct(private array $items = []) {}
        /** @return array<int, mixed> */
        public function getElements(): array { return $this->items; }
    }
}

namespace Shopware\Core\Checkout\Cart\Price\Struct {
    use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
    use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;

    class CalculatedPrice
    {
        public function __construct(
            private float $unitPrice,
            private float $totalPrice,
            private CalculatedTaxCollection $taxes,
            private TaxRuleCollection $rules,
            private int $quantity = 1,
            private ?ReferencePrice $referencePrice = null,
        ) {}

        public function getUnitPrice(): float { return $this->unitPrice; }
        public function getReferencePrice(): ?ReferencePrice { return $this->referencePrice; }
    }

    class ReferencePrice
    {
        public function __construct(private float $price, private float $purchaseUnit, private float $referenceUnit, private string $unitName) {}
        public function getPrice(): float { return $this->price; }
        public function getReferenceUnit(): float { return $this->referenceUnit; }
        public function getUnitName(): string { return $this->unitName; }
    }

    class PriceCollection implements \Countable, \IteratorAggregate
    {
        /** @param array<int, mixed> $items */
        public function __construct(private array $items = []) {}
        public function count(): int { return \count($this->items); }
        public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
    }
}

namespace Shopware\Core\Content\Property {
    class PropertyGroupOptionEntity {}

    class PropertyGroupEntity
    {
        public function __construct(private array $data) {}
        public function getTranslated(): array { return $this->data['translated'] ?? []; }
        public function getName(): ?string { return $this->data['name'] ?? null; }
    }
}

namespace Shopware\Core\Content\Property\Aggregate\PropertyGroupOption {
    class PropertyGroupOptionEntity
    {
        public function __construct(private array $data) {}
        public function getTranslated(): array { return $this->data['translated'] ?? []; }
        public function getName(): ?string { return $this->data['name'] ?? null; }
        public function getGroup(): \Shopware\Core\Content\Property\PropertyGroupEntity
        {
            return new \Shopware\Core\Content\Property\PropertyGroupEntity($this->data['group'] ?? []);
        }
    }
}

namespace Shopware\Core\Content\Category\Tree {
    /** Minimal navigation-tree stub so the offcanvas templates render with the
     * real Twig chain; payload comes from the test's `__navigation` context. */
    class Tree
    {
        /** @param array<string, mixed> $data */
        public function __construct(private array $data) {}

        public function getChildren(string $categoryId): TreeCollection
        {
            $children = $this->data['childrenByParent'][$categoryId] ?? ['tree' => []];

            return new TreeCollection($children);
        }

        public function getActiveCategory(): ?array
        {
            return $this->data['active'] ?? null;
        }
    }

    class TreeCollection
    {
        /** @var array<int, mixed> */
        public array $tree = [];

        /** @param array<string, mixed> $data */
        public function __construct(array $data)
        {
            $this->tree = $data['tree'] ?? [];
        }
    }
}

namespace HwPdpRender {
    /** Stub of Shopware's MediaCollection: get(id) over a fixture map. The
     * call counter guards "one searchMedia per rendered list" in tests. */
    class HwMediaCollection
    {
        public static int $searchMediaCalls = 0;

        /** @param array<string, mixed> $mediaById */
        public function __construct(private array $mediaById) {}

        public function get(string $id): ?array
        {
            return $this->mediaById[$id] ?? null;
        }
    }
}
