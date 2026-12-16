<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\CategorySignal;

use DateTimeImmutable;
use Throwable;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\Translation\TranslatorInterface;

class CategorySignalService
{
    private const MAX_DISCOUNT_PRODUCTS = 120;

    public function __construct(
        private readonly SalesChannelRepository $productRepository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public function build(
        CategoryEntity $category,
        SalesChannelContext $context,
        array $config,
    ): CategorySignalStruct {
        $mode = $this->stringValue($config, 'mode', 'seo_fallback');

        if ($mode === 'manual') {
            return $this->buildManualSignal($config) ?? new CategorySignalStruct('default', 'manual', '', '');
        }

        if ($mode === 'auto' && $this->autoSignalEnabled($config, 'discounted_products')) {
            $discount = $this->buildDiscountSignal($category, $context, $config);
            if ($discount !== null) {
                return $discount;
            }
        }

        return $this->buildSeoFallbackSignal($category);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function buildManualSignal(array $config): ?CategorySignalStruct
    {
        if (!$this->isWithinWindow($this->stringValue($config, 'validFrom'), $this->stringValue($config, 'validUntil'))) {
            return null;
        }

        $headline = $this->stringValue($config, 'headline');
        $body = $this->stringValue($config, 'body');
        if ($headline === '' && $body === '') {
            return null;
        }

        return new CategorySignalStruct(
            $this->allowedVariant($this->stringValue($config, 'manualVariant', 'default')),
            'manual',
            $headline,
            $body,
            $this->stringValue($config, 'eyebrow') ?: null,
            $this->stringValue($config, 'code') ?: null,
            $this->stringValue($config, 'ctaLabel') ?: null,
            $this->stringValue($config, 'ctaUrl') ?: null,
            null,
            $this->stringValue($config, 'validUntil') ?: null,
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function buildDiscountSignal(CategoryEntity $category, SalesChannelContext $context, array $config): ?CategorySignalStruct
    {
        $categoryId = $category->getId();
        if ($categoryId === null) {
            return null;
        }

        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('active', true))
            ->addFilter(new EqualsAnyFilter('categoryTree', [$categoryId]))
            ->setLimit(self::MAX_DISCOUNT_PRODUCTS);

        $products = $this->productRepository->search($criteria, $context);
        $maxDiscountPercent = 0;

        foreach ($products as $product) {
            if (!$product instanceof SalesChannelProductEntity) {
                continue;
            }

            $discountPercent = $this->discountPercent($product->getCalculatedPrice());
            if ($discountPercent > $maxDiscountPercent) {
                $maxDiscountPercent = $discountPercent;
            }
        }

        if ($maxDiscountPercent <= 0) {
            return null;
        }

        $categoryName = $this->categoryName($category);
        $currentPath = $this->stringValue($config, '_currentPath');
        $ctaUrl = $this->saleFilterUrl($currentPath !== '' ? $currentPath : ($this->categoryUrl($category) ?? ''));
        if ($ctaUrl === '') {
            $ctaUrl = null;
        }

        return new CategorySignalStruct(
            'promo',
            'discounted_products',
            $this->translate('hollywool.categorySignal.autoDiscount.headline', 'Save up to %percent%% on selected %category%', [
                '%percent%' => (string) $maxDiscountPercent,
                '%category%' => $categoryName,
            ]),
            $this->translate('hollywool.categorySignal.autoDiscount.body', 'Discounted products are pulled from current storefront prices for this category.'),
            $this->translate('hollywool.categorySignal.autoDiscount.eyebrow', 'Current offer'),
            null,
            $this->translate('hollywool.categorySignal.autoDiscount.cta', 'Shop selected offers'),
            $ctaUrl,
            $maxDiscountPercent,
        );
    }

    private function discountPercent(CalculatedPrice $price): int
    {
        $listPrice = $price->getListPrice();
        $regulationPrice = $price->getRegulationPrice();
        $unitPrice = $price->getUnitPrice();

        if ($listPrice === null || $regulationPrice === null || $unitPrice <= 0.0) {
            return 0;
        }

        $listUnitPrice = $listPrice->getPrice();
        if ($listUnitPrice <= $unitPrice) {
            return 0;
        }

        return (int) round((($listUnitPrice - $unitPrice) / $listUnitPrice) * 100);
    }

    private function buildSeoFallbackSignal(CategoryEntity $category): CategorySignalStruct
    {
        return new CategorySignalStruct(
            'default',
            'seo_fallback',
            $this->categoryName($category),
            $this->excerpt((string) ($category->getTranslated()['description'] ?? $category->getDescription() ?? '')),
            null,
            null,
            null,
            null,
        );
    }

    private function categoryName(CategoryEntity $category): string
    {
        $translated = $category->getTranslated();

        return trim((string) ($translated['name'] ?? $category->getName() ?? 'Category'));
    }

    private function categoryUrl(CategoryEntity $category): ?string
    {
        $seoUrls = $category->getSeoUrls();
        if ($seoUrls !== null && $seoUrls->first() !== null) {
            return '/' . ltrim((string) $seoUrls->first()->getSeoPathInfo(), '/');
        }

        return null;
    }

    private function saleFilterUrl(?string $url): string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'hw-sale=1';
    }

    private function excerpt(string $html): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
        if (mb_strlen($text) <= 260) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, 257)) . '...';
    }

    /**
     * @param array<string, mixed> $config
     */
    private function stringValue(array $config, string $key, string $default = ''): string
    {
        $value = $config[$key]['value'] ?? $config[$key] ?? $default;

        return trim((string) $value);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function autoSignalEnabled(array $config, string $signal): bool
    {
        $value = $config['autoSignals']['value'] ?? $config['autoSignals'] ?? [];
        if (is_string($value)) {
            return $value === $signal || str_contains($value, $signal);
        }
        if (!is_array($value)) {
            return false;
        }

        return in_array($signal, $value, true);
    }

    private function allowedVariant(string $variant): string
    {
        return in_array($variant, ['promo', 'featured', 'tip', 'event', 'default'], true) ? $variant : 'default';
    }

    private function isWithinWindow(string $validFrom = '', string $validUntil = ''): bool
    {
        try {
            $now = new DateTimeImmutable();

            if ($validFrom !== '' && $now < new DateTimeImmutable($validFrom)) {
                return false;
            }

            return !($validUntil !== '' && $now >= new DateTimeImmutable($validUntil));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param array<string, string> $parameters
     */
    private function translate(string $key, string $fallback, array $parameters = []): string
    {
        $translated = $this->translator->trans($key, $parameters);
        if ($translated === $key) {
            return strtr($fallback, $parameters);
        }

        return $translated;
    }
}
