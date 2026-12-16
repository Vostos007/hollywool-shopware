<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Hollywool\Perf\Storefront\ProductCard\ProductCardVariantPresenter;
use Hollywool\Perf\Storefront\Subscriber\ConfiguratorVariantPreviewSubscriber;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\Currency\CurrencyFormatter;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Product\ProductPage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class ConfiguratorPreviewTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly CurrencyFormatter $currencyFormatter,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('hollywool_configurator_combination_key', [$this, 'combinationKeyForOption']),
            new TwigFunction('hollywool_configurator_is_generic_visual_group', [self::class, 'isGenericVisualGroup']),
            new TwigFunction('hollywool_configurator_verified_color_label', [self::class, 'labelWithVerifiedColorCode']),
            new TwigFunction('hollywool_configurator_preview_map_json', [$this, 'previewMapJson'], ['is_safe' => ['html']]),
        ];
    }

    /** Add only explicitly verified product-context metadata; never infer from a SKU. */
    public static function labelWithVerifiedColorCode(string $label, mixed $customFields): string
    {
        if (!\is_array($customFields) || trim($label) === '') {
            return $label;
        }
        $code = $customFields['hollywool_variant_color_code'] ?? null;
        if (!\is_string($code) || !preg_match('/^[0-9]{1,8}$/D', $code)) {
            return $label;
        }
        $label = trim($label);
        if (preg_match('/^(?:col\\.\\s*)?' . preg_quote($code, '/') . '(?:\\s|$)/i', $label)) {
            return $label;
        }

        return $code . ' ' . $label;
    }

    public static function isGenericVisualGroup(string $group): bool
    {
        $presenter = new ProductCardVariantPresenter();

        return $presenter->isVisualOptionGroup($group) && !$presenter->isColourOptionGroup($group, false);
    }

    /**
     * @param iterable<PropertyGroupOptionEntity> $selectedOptions
     */
    public function combinationKeyForOption(PropertyGroupOptionEntity $option, iterable $selectedOptions): string
    {
        $selectedByGroup = [];
        foreach ($selectedOptions as $selected) {
            if (!$selected instanceof PropertyGroupOptionEntity) {
                continue;
            }
            $groupId = $selected->getGroupId();
            if ($groupId !== null) {
                $selectedByGroup[$groupId] = $selected->getId();
            }
        }

        $groupId = $option->getGroupId();
        if ($groupId !== null) {
            $selectedByGroup[$groupId] = $option->getId();
        }

        return ConfiguratorVariantPreviewSubscriber::combinationKey(array_values($selectedByGroup));
    }

    public function previewMapJson(ProductPage $page, SalesChannelContext $context): string
    {
        $extension = $page->getExtension('hollywoolConfiguratorPreviewByCombination');
        if (!$extension instanceof ArrayEntity) {
            return '{}';
        }

        /** @var array<string, SalesChannelProductEntity> $byKey */
        $byKey = $extension->get('byCombinationKey');
        if (!\is_array($byKey) || $byKey === []) {
            return '{}';
        }

        $map = [];
        // Preview variants carry no unit association (the hydrating subscriber
        // does not request one), so the unit short code comes from the hydrated
        // page product — same fallback chain the template data attributes use.
        // method_exists() is not a value check: on a bare real ProductPage
        // (offline currency-format tests construct exactly that) the accessor
        // exists while the typed product property is still uninitialized, and
        // getProduct() fatals before the JSON is returned (PR1474 review
        // finding 1). The native availability check is property_exists() plus
        // ReflectionProperty::isInitialized(); a bare page degrades to the
        // long unit form — no exception is hidden, production keeps the short
        // code path.
        $unitShortCode = null;
        if (\property_exists($page, 'product')) {
            $productProperty = new \ReflectionProperty($page, 'product');
            if ($productProperty->isInitialized($page)) {
                $unitShortCode = $productProperty->getValue($page)?->getUnit()?->getShortCode();
            }
        }
        foreach ($byKey as $key => $variant) {
            if (!$variant instanceof SalesChannelProductEntity && !$variant instanceof PartialEntity) {
                continue;
            }
            $map[$key] = $this->previewPayloadFromVariant($variant, $context, $unitShortCode);
        }

        return json_encode($map, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{
     *     label: string,
     *     price: string,
     *     referencePrice: string,
     *     stockLine: string,
     *     stockMeta: string,
     *     stockState: string
     * }
     */
    private function previewPayloadFromVariant(
        SalesChannelProductEntity|PartialEntity $variant,
        SalesChannelContext $context,
        ?string $unitShortCode
    ): array {
        $translated = $variant->getTranslated();
        $label = (new ProductCardVariantPresenter())->variantLabel($variant);

        $price = self::field($variant, 'calculatedPrice');
        $prices = self::field($variant, 'calculatedPrices');
        if ($prices !== null && $prices->count() === 1) {
            $price = $prices->first();
        }

        // Same formatter the storefront `currency` Twig filter uses, with the
        // sales channel's currency and language, so the instant preview payload
        // can never diverge from the server-rendered price (en-GB shows €8.50,
        // de-DE shows 8,50 €). Manual number_format is forbidden here.
        $priceFormatted = '';
        $referenceFormatted = '';
        if ($price !== null) {
            $priceFormatted = $this->formatPrice($price->getUnitPrice(), $context);
            $reference = $price->getReferencePrice();
            if ($reference !== null) {
                $referenceFormatted = sprintf(
                    '%s / %s',
                    $this->formatPrice($reference->getPrice(), $context),
                    $this->formatReferenceUnit($reference, $unitShortCode)
                );
            }
        }

        $customFields = $translated['customFields'] ?? self::field($variant, 'customFields') ?? [];
        if (!\is_array($customFields)) {
            $customFields = [];
        }

        $rawLabelFields = self::field($variant, 'customFields');
        $labelFields = array_replace(\is_array($rawLabelFields) ? $rawLabelFields : [], $customFields);
        $label = self::labelWithVerifiedColorCode($label, $labelFields);

        $stockState = (string) ($customFields['hollywool_variant_stock_state'] ?? '');
        if ($stockState === '') {
            $available = (int) (self::field($variant, 'availableStock') ?? self::field($variant, 'stock') ?? 0);
            if ($available > 0) {
                $stockState = 'in-stock';
            } elseif ((int) (self::field($variant, 'restockTime') ?? 0) > 0) {
                $stockState = 'restock';
            } else {
                $stockState = 'sold-out';
            }
        }

        $availableStock = (int) ($customFields['hollywool_variant_available_stock'] ?? self::field($variant, 'availableStock') ?? 0);
        $restockTime = (int) ($customFields['hollywool_variant_restock_time'] ?? self::field($variant, 'restockTime') ?? 0);

        $stockLine = '';
        $stockMeta = '';
        if ($stockState === 'in-stock') {
            $stockLine = $this->translator->trans('hollywool.stock.inStock');
            $stockMeta = $availableStock > 0
                ? $availableStock . ' ' . mb_strtolower($this->translator->trans('hollywool.delivery.available'))
                : '';
        } elseif ($stockState === 'restock') {
            $stockLine = $this->translator->trans('hollywool.stock.restockExpected');
            $stockMeta = $restockTime > 0
                ? $this->translator->trans(
                    $restockTime === 1 ? 'hollywool.stock.restockDay' : 'hollywool.stock.restockDays',
                    ['%days%' => (string) $restockTime]
                )
                : '';
        } elseif ($stockState === 'sold-out') {
            $stockLine = $this->translator->trans('hollywool.stock.soldOut');
        }

        return [
            'label' => $label,
            'price' => $priceFormatted,
            'referencePrice' => $referenceFormatted,
            'stockLine' => $stockLine,
            'stockMeta' => $stockMeta,
            'stockState' => $stockState,
        ];
    }

    /**
     * The light variant read (ProductGroupJsonLdSubscriber::addFields) yields
     * PartialEntity without typed getters; read its loaded field instead.
     */
    private static function field(SalesChannelProductEntity|PartialEntity $variant, string $field): mixed
    {
        return $variant instanceof PartialEntity ? $variant->get($field) : $variant->{'get' . ucfirst($field)}();
    }

    private function formatPrice(float $price, SalesChannelContext $context): string
    {
        return $this->currencyFormatter->formatCurrencyByLanguage(
            $price,
            (string) $context->getCurrency()->getIsoCode(),
            $context->getContext()->getLanguageId(),
            $context->getContext()
        );
    }

    /**
     * Same unit contract as the buy-widget/configurator reference lines:
     * short «kg» form only for kg (1 kg → «kg», 0.1 kg → «0.1 kg» — the true
     * basis is never dropped); every other unit keeps the long upstream form.
     */
    private function formatReferenceUnit(object $reference, ?string $unitShortCode): string
    {
        if (\is_string($unitShortCode) && $unitShortCode === 'kg') {
            return $reference->getReferenceUnit() == 1
                ? 'kg'
                : ((string) $reference->getReferenceUnit()) . ' kg';
        }

        return ((string) $reference->getReferenceUnit()) . ' ' . (string) $reference->getUnitName();
    }
}
