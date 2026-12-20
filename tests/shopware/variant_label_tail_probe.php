<?php declare(strict_types=1);

/**
 * Offline regression for the instant variant-switch preview label (owner
 * plan: «Option N» must not flash when switching). The preview label is
 * prepared server-side from known option data: a supplier placeholder
 * («Option 20») resolves to the real colour tail carried by the variant
 * name; anything missing or ambiguous stays raw — no label is ever
 * fabricated.
 *
 * Modes (run from the repository root):
 *   php tests/shopware/variant_label_tail_probe.php               — VariantColorLabel::resolve
 *     parity cases (positive, whitespace, missing-data).
 *   php tests/shopware/variant_label_tail_probe.php --twig        — configurator.html.twig label
 *     regressions through the real vendored Twig chain (PR1474 review finding 2:
 *     a whitespace placeholder « Option 20 » must match after trimming, while
 *     title stays bound to the raw option name).
 *   php tests/shopware/variant_label_tail_probe.php --preview-map — previewMapJson safety on a
 *     bare REAL-shape Shopware ProductPage whose typed product property is not
 *     initialized (PR1474 review finding 1: method_exists() alone fatals),
 *     plus the kg long/short reference-unit semantics.
 */

namespace Shopware\Core\Framework\Struct {
    /**
     * Minimal Struct base: extensions storage only — the surface the preview
     * path (addExtension/getExtension) touches.
     */
    class Struct
    {
        /** @var array<string, mixed> */
        private array $extensions = [];

        public function addExtension(string $name, mixed $extension): void
        {
            $this->extensions[$name] = $extension;
        }

        public function getExtension(string $name): mixed
        {
            return $this->extensions[$name] ?? null;
        }
    }

    /**
     * Minimal ArrayEntity for the offline twig render: the plugin template
     * reads the preview extension through ->get().
     *
     * @param array<string, mixed> $data
     */
    class ArrayEntity
    {
        public function __construct(private array $data = []) {}

        public function get(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }
    }
}

namespace Shopware\Core\Framework {
    class Context
    {
        public function getLanguageId(): string
        {
            return 'en-GB';
        }
    }
}

namespace Symfony\Contracts\Translation {
    interface TranslatorInterface
    {
        public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string;
    }
}

namespace Shopware\Core\System\Currency {
    /**
     * Deterministic offline formatter with the exact storefront shapes the
     * render harness (php_stubs.php / HwCurrency) mirrors from ICU.
     */
    class CurrencyFormatter
    {
        public const LOCALE_SHAPES = [
            'en-GB' => ['€', '', '.', ','],
            'de-DE' => ['', ' €', ',', '.'],
            'fr-FR' => ['', ' €', ',', ' '],
            'ru-RU' => ['', ' €', ',', ' '],
        ];

        public function formatCurrencyByLanguage(float $price, string $currency, string $languageId, object $context = null, ?int $decimals = null): string
        {
            [$prefix, $suffix, $decimal, $thousands] = self::LOCALE_SHAPES[$languageId] ?? self::LOCALE_SHAPES['de-DE'];

            return $prefix . number_format($price, $decimals ?? 2, $decimal, $thousands) . $suffix;
        }
    }

    /** @param array<string, mixed> $data */
    class CurrencyEntity
    {
        public function __construct(private array $data = []) {}

        public function getIsoCode(): ?string
        {
            return $this->data['isoCode'] ?? null;
        }
    }
}

namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext
    {
        public function __construct(
            private \Shopware\Core\Framework\Context $context,
            private \Shopware\Core\System\Currency\CurrencyEntity $currency,
        ) {}

        public function getContext(): \Shopware\Core\Framework\Context
        {
            return $this->context;
        }

        public function getCurrency(): \Shopware\Core\System\Currency\CurrencyEntity
        {
            return $this->currency;
        }
    }
}

namespace Shopware\Core\Checkout\Cart\Tax\Struct {
    class CalculatedTaxCollection {}
    class TaxRuleCollection {}
}

namespace Shopware\Core\Checkout\Cart\Price\Struct {
    class ReferencePrice
    {
        public function __construct(
            private float $price,
            private float $purchaseUnit,
            private float $referenceUnit,
            private string $unitName,
        ) {}

        public function getPrice(): float
        {
            return $this->price;
        }

        public function getReferenceUnit(): float
        {
            return $this->referenceUnit;
        }

        public function getUnitName(): string
        {
            return $this->unitName;
        }
    }

    class CalculatedPrice
    {
        public function __construct(
            private float $unitPrice,
            private float $totalPrice,
            private \Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection $taxes,
            private \Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection $rules,
            private int $quantity = 1,
            private ?ReferencePrice $referencePrice = null,
        ) {}

        public function getUnitPrice(): float
        {
            return $this->unitPrice;
        }

        public function getReferencePrice(): ?ReferencePrice
        {
            return $this->referencePrice;
        }
    }

    class PriceCollection implements \Countable, \IteratorAggregate
    {
        /** @param list<mixed> $items */
        public function __construct(private array $items = []) {}

        public function count(): int
        {
            return \count($this->items);
        }

        public function getIterator(): \Traversable
        {
            return new \ArrayIterator($this->items);
        }
    }
}

namespace Shopware\Core\System\Unit {
    class UnitEntity
    {
        public function __construct(private ?string $shortCode = null) {}

        public function getShortCode(): ?string
        {
            return $this->shortCode;
        }
    }
}

namespace Shopware\Core\Content\Product {
    class ProductEntity
    {
        public function __construct(private ?\Shopware\Core\System\Unit\UnitEntity $unit = null) {}

        public function getUnit(): ?\Shopware\Core\System\Unit\UnitEntity
        {
            return $this->unit;
        }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel {
    use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
    use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
    use Shopware\Core\Checkout\Cart\Price\Struct\ReferencePrice;
    use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
    use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;

    /**
     * Offline stand-in carrying the translated/price/stock surface the real
     * SalesChannelProductEntity exposes on the preview path.
     *
     * @param array<string, mixed> $variant
     */
    class SalesChannelProductEntity
    {
        public function __construct(private array $variant) {}

        /** @return array<string, mixed> */
        public function getTranslated(): array
        {
            return $this->variant['translated'] ?? ['name' => $this->variant['name'] ?? ''];
        }

        public function getName(): ?string
        {
            return $this->variant['name'] ?? null;
        }

        public function getCalculatedPrice(): CalculatedPrice
        {
            $reference = $this->variant['referencePrice'];
            $ref = $reference === null ? null : new ReferencePrice(
                (float) $reference['price'],
                0.05,
                (float) $reference['referenceUnit'],
                (string) $reference['unitName'],
            );

            return new CalculatedPrice(
                (float) $this->variant['unitPrice'],
                (float) $this->variant['unitPrice'],
                new CalculatedTaxCollection([]),
                new TaxRuleCollection([]),
                1,
                $ref,
            );
        }

        public function getCalculatedPrices(): PriceCollection
        {
            return new PriceCollection([]);
        }

        public function getAvailableStock(): int
        {
            return (int) ($this->variant['availableStock'] ?? 0);
        }

        public function getStock(): int
        {
            return (int) ($this->variant['availableStock'] ?? 0);
        }

        public function getRestockTime(): int
        {
            return 0;
        }

        /** @return array<string, mixed>|null */
        public function getCustomFields(): ?array
        {
            return null;
        }
    }
}

namespace Shopware\Storefront\Page\Product {
    use Shopware\Core\Content\Product\ProductEntity;
    use Shopware\Core\Framework\Struct\Struct;

    /**
     * REAL-shape Shopware 6.7 ProductPage: the typed product property is NOT
     * initialized until the page loader sets it, exactly like production. A
     * bare `new ProductPage()` therefore fatals on getProduct() — the state
     * ConfiguratorPreviewCurrencyFormatTest constructs at lines 53/108 and
     * PR1474 review finding 1 describes.
     */
    class ProductPage extends Struct
    {
        protected ProductEntity $product;

        public function getProduct(): ProductEntity
        {
            return $this->product;
        }

        public function setProduct(ProductEntity $product): void
        {
            $this->product = $product;
        }
    }
}

namespace {
    $PLUGIN_SRC = dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src';

    $failures = 0;
    $mode = $argv[1] ?? '';

    if ($mode === '--twig') {
        // PR1474 review finding 2: whitespace placeholder must resolve in the
        // real template chain; raw name stays in title; no fabrication on
        // missing preview data; html_attr escaping intact.
        require_once __DIR__ . '/pdp_v2_render/hw_twig.php';
        require_once $PLUGIN_SRC . '/Storefront/ProductCard/ProductCardVariantPresenter.php';
        require_once $PLUGIN_SRC . '/Storefront/Twig/ConfiguratorPreviewTwigExtension.php';

        // The harness HwRenderer pins the product-detail render context, so the
        // probe builds the same environment directly to render the component
        // template with its own minimal variables.
        $twigLoader = new \HwPdpRender\HwLoader(
            $PLUGIN_SRC . '/Resources/views',
            __DIR__ . '/pdp_v2_render/core_views',
        );
        $twigEnvironment = new \Twig\Environment($twigLoader, [
            'cache' => false,
            'strict_variables' => false,
            'autoescape' => 'html',
        ]);
        $twigEnvironment->addExtension(new \HwPdpRender\HwExtensions(
            new \HwPdpRender\HwTranslations([]),
            ['localeCode' => 'en-GB', 'configuratorPreviewMap' => '{}'],
        ));

        $renderOption = static function (string $optionName, ?array $previewVariant) use ($twigEnvironment): string {
            $option = [
                'id' => 'opt-1',
                'groupId' => 'grp-1',
                'combinable' => true,
                'translated' => ['name' => $optionName],
                'configuratorSetting' => null,
            ];

            $context = [
                'context' => ['languageInfo' => ['localeCode' => 'en-GB']],
                'page' => [
                    'product' => [
                        'id' => 'p1',
                        'parentId' => 'p0',
                        'optionIds' => ['opt-1'],
                    ],
                    'extensions' => [],
                ],
                'configuratorSettings' => [[
                    'id' => 'grp-1',
                    'displayType' => 'text',
                    'translated' => ['name' => 'Colour'],
                    'options' => [$option],
                ]],
            ];

            if ($previewVariant !== null) {
                $context['page']['extensions']['hollywoolConfiguratorPreviewByCombination'] =
                    new \Shopware\Core\Framework\Struct\ArrayEntity([
                        'byCombinationKey' => ['opt-1' => $previewVariant],
                    ]);
            }

            return $twigEnvironment->render(
                '@HwPlugin/storefront/component/buy-widget/configurator.html.twig',
                $context,
            );
        };

        $variant = static fn (string $name): array => [
            'translated' => ['name' => $name, 'customFields' => []],
            'availableStock' => 5,
            'calculatedPrice' => [
                'unitPrice' => 8.5,
                'referencePrice' => ['price' => 17.0, 'referenceUnit' => 1.0, 'unitName' => 'kg'],
            ],
            'calculatedPrices' => [],
        ];

        $label = static function (string $html): string {
            preg_match('/data-hw-variant-preview-label="([^"]*)"/', $html, $m);

            // html_attr escaping encodes spaces (&#x20;) and quotes
            // (&quot;); assertions compare the decoded value.
            return html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5);
        };

        $cases = [
            // Whitespace supplier placeholder resolves to the real tail.
            [' Option 20 ', $variant('BC Garn Bio Shetland GOTS - 20 Indigoblau'), '20 Indigoblau', 'whitespace-placeholder-resolves'],
            // Positive: plain placeholder resolves too.
            ['Option 20', $variant('BC Garn Bio Shetland GOTS - 20 Indigoblau'), '20 Indigoblau', 'placeholder-resolves'],
            // Missing preview variant → raw label, nothing fabricated.
            [' Option 20 ', null, ' Option 20 ', 'missing-preview-keeps-raw'],
            // Real colour option passes through untouched.
            ['Indigoblau', $variant('BC Garn Bio Shetland GOTS - 20 Indigoblau'), 'Indigoblau', 'real-colour-untouched'],
        ];

        foreach ($cases as [$optionName, $preview, $expected, $name]) {
            $actual = $label($renderOption($optionName, $preview));
            if ($actual === $expected) {
                printf("ok %s\n", $name);

                continue;
            }

            fwrite(STDERR, sprintf(
                "ПРОВАЛ: %s — ожидалось %s, получено %s\n",
                $name,
                var_export($expected, true),
                var_export($actual, true)
            ));
            ++$failures;
        }

        // Raw option name stays bound to title, resolved label to the data
        // attribute, and html_attr escaping survives the resolution path.
        $html = $renderOption(' Option 20 ', $variant('BC Garn Bio Shetland GOTS - 20 Indigoblau'));
        if (str_contains($html, 'title=" Option 20 "')) {
            printf("ok raw-title-kept\n");
        } else {
            fwrite(STDERR, "ПРОВАЛ: raw-title-kept — title больше не содержит сырой label\n");
            ++$failures;
        }

        $html = $renderOption('20 "Indigo" & Co', $variant('BC Garn Bio Shetland GOTS - 20 Indigo'));
        $escaped = $label($html);
        if ($escaped === '20 "Indigo" & Co' && str_contains($html, '&quot;')) {
            printf("ok html-attr-escaping-kept\n");
        } else {
            fwrite(STDERR, sprintf("ПРОВАЛ: html-attr-escaping-kept — получено %s\n", var_export($escaped, true)));
            ++$failures;
        }

        exit($failures === 0 ? 0 : 1);
    }

    if ($mode === '--preview-map') {
        // PR1474 review finding 1: previewMapJson must survive a bare real
        // ProductPage (typed product property uninitialized) and keep the
        // reference-price semantics (kg short form only for kg, basis kept).
        // Twig autoloading is needed for the extension's AbstractExtension
        // parent — the same vendored copy the render harness uses.
        require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
        require_once $PLUGIN_SRC . '/Storefront/ProductCard/ProductCardVariantPresenter.php';
        require_once $PLUGIN_SRC . '/Storefront/Twig/ConfiguratorPreviewTwigExtension.php';

        $translator = new class implements \Symfony\Contracts\Translation\TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }
        };
        $extension = new \Hollywool\Perf\Storefront\Twig\ConfiguratorPreviewTwigExtension(
            $translator,
            new \Shopware\Core\System\Currency\CurrencyFormatter(),
        );
        $channelContext = new \Shopware\Core\System\SalesChannel\SalesChannelContext(
            new \Shopware\Core\Framework\Context(),
            new \Shopware\Core\System\Currency\CurrencyEntity(['isoCode' => 'EUR']),
        );

        $pageWithVariant = static function (float $referenceUnit = 1.0, string $unitName = 'kg'): \Shopware\Storefront\Page\Product\ProductPage {
            $page = new \Shopware\Storefront\Page\Product\ProductPage();
            $page->addExtension('hollywoolConfiguratorPreviewByCombination', new \Shopware\Core\Framework\Struct\ArrayEntity([
                'byCombinationKey' => [
                    'a|small' => new \Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity([
                        'name' => 'Color B',
                        'unitPrice' => 8.5,
                        'referencePrice' => ['price' => 17.0, 'referenceUnit' => $referenceUnit, 'unitName' => $unitName],
                        'availableStock' => 3,
                    ]),
                ],
            ]));

            return $page;
        };
        $productWithUnit = static fn (?string $shortCode): \Shopware\Core\Content\Product\ProductEntity => new \Shopware\Core\Content\Product\ProductEntity(
            new \Shopware\Core\System\Unit\UnitEntity($shortCode)
        );

        $referenceOf = static function (string $json): string {
            $map = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

            return (string) ($map['a|small']['referencePrice'] ?? '');
        };

        $cases = [
            // Bare real page (product property uninitialized): must not fatal,
            // degrades to the long unit form.
            [
                static function () use ($pageWithVariant, $extension, $channelContext): string {
                    return $extension->previewMapJson($pageWithVariant(), $channelContext);
                },
                '€17.00 / 1 kg',
                'bare-page-no-fatal-long-form',
            ],
            // Page product unit kg, basis 1 → short form drops the «1».
            [
                static function () use ($pageWithVariant, $productWithUnit, $extension, $channelContext): string {
                    $page = $pageWithVariant();
                    $page->setProduct($productWithUnit('kg'));

                    return $extension->previewMapJson($page, $channelContext);
                },
                '€17.00 / kg',
                'kg-unit-drops-one',
            ],
            // Page product unit kg, basis 0.1 → the true basis is never dropped.
            [
                static function () use ($pageWithVariant, $productWithUnit, $extension, $channelContext): string {
                    $page = $pageWithVariant(0.1);
                    $page->setProduct($productWithUnit('kg'));

                    return $extension->previewMapJson($page, $channelContext);
                },
                '€17.00 / 0.1 kg',
                'kg-fraction-keeps-basis',
            ],
            // Metre stays long per the owner decision.
            [
                static function () use ($pageWithVariant, $productWithUnit, $extension, $channelContext): string {
                    $page = $pageWithVariant(1.0, 'Meter');
                    $page->setProduct($productWithUnit('m'));

                    return $extension->previewMapJson($page, $channelContext);
                },
                '€17.00 / 1 Meter',
                'metre-stays-long',
            ],
        ];

        foreach ($cases as $index => [$producer, $expected, $name]) {
            try {
                $actual = $referenceOf($producer());
            } catch (\Throwable $e) {
                fwrite(STDERR, sprintf(
                    "ПРОВАЛ: %s — необработанное исключение: %s: %s\n",
                    $name,
                    $e::class,
                    $e->getMessage()
                ));
                ++$failures;

                continue;
            }

            if ($actual === $expected) {
                printf("ok %s\n", $name);

                continue;
            }

            fwrite(STDERR, sprintf(
                "ПРОВАЛ: %s — ожидалось %s, получено %s\n",
                $name,
                var_export($expected, true),
                var_export($actual, true)
            ));
            ++$failures;
        }

        exit($failures === 0 ? 0 : 1);
    }

    // Default mode: VariantColorLabel::resolve parity (the semantics the
    // template must express). Positive, whitespace, missing and ambiguous.
    require_once $PLUGIN_SRC . '/Storefront/StructuredData/VariantColorLabel.php';

    use Hollywool\Perf\Storefront\StructuredData\VariantColorLabel;

    /**
     * @var list<array{0: string, 1: string, 2: string, 3: string}> $cases
     */
    $cases = [
        // Placeholder + real colour tail in the variant name → tail.
        ['Option 20', 'BC Garn Bio Shetland GOTS - 20 Indigoblau', '20 Indigoblau', 'placeholder-resolves-to-variant-tail'],
        // Hyphenated family name still yields the last segment as the tail.
        ['Option 8', 'Sandnes Sunday - 4321 Kiwi', '4321 Kiwi', 'hyphenated-family-tail'],
        // Real colour option name passes through untouched.
        ['Indigoblau', 'BC Garn Bio Shetland GOTS - 20 Indigoblau', 'Indigoblau', 'real-colour-tail-untouched'],
        // No tail after the family name → raw placeholder kept, nothing invented.
        ['Option 20', 'BC Garn Bio Shetland GOTS', 'Option 20', 'missing-tail-keeps-raw'],
        // Multi-axis placeholder label is ambiguous → raw, never fabricated.
        ['Option 8 / Option 3', 'BC Garn Sarma - 10 Gras', 'Option 8 / Option 3', 'ambiguous-multi-axis-keeps-raw'],
        // Tail that is itself a placeholder must not mask the check.
        ['Option 20', 'BC Garn Bio Shetland - Option 20', 'Option 20', 'placeholder-tail-does-not-mask'],
        // Empty option name → empty label.
        ['', 'BC Garn Bio Shetland GOTS - 20 Indigoblau', '', 'empty-option-name-empty-label'],
        // Whitespace placeholder still matches after trimming (PR1474 review
        // finding 2: resolve() trims the input before matching).
        [' Option 20 ', 'BC Garn Bio Shetland GOTS - 20 Indigoblau', '20 Indigoblau', 'whitespace-placeholder-resolves'],
        // Whitespace placeholder without a tail keeps the trimmed raw label.
        ['  Option 8  ', 'BC Garn Bio Shetland GOTS', 'Option 8', 'whitespace-missing-tail-keeps-trimmed-raw'],
    ];

    foreach ($cases as [$optionName, $variantName, $expected, $name]) {
        $actual = VariantColorLabel::resolve($optionName, $variantName);
        if ($actual === $expected) {
            printf("ok %s\n", $name);

            continue;
        }

        fwrite(STDERR, sprintf(
            "ПРОВАЛ: %s — ожидалось %s, получено %s\n",
            $name,
            var_export($expected, true),
            var_export($actual, true)
        ));
        ++$failures;
    }

    exit($failures === 0 ? 0 : 1);
}
