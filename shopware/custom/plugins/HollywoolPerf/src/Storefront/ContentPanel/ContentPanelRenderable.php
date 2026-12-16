<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\ContentPanel;

use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\ProductCollection;

final class ContentPanelRenderable
{
    public static function hasContent(
        ?string $eyebrow,
        ?string $heading,
        ?string $body,
        ?string $ctaLabel,
        ?string $ctaUrl,
        ?MediaEntity $desktopMedia,
        ?MediaEntity $mobileMedia,
        ProductCollection $products,
    ): bool {
        if (self::hasText($eyebrow) || self::hasText($heading) || self::hasText($body)) {
            return true;
        }

        if ($desktopMedia !== null || $mobileMedia !== null) {
            return true;
        }

        if ($products->count() > 0) {
            return true;
        }

        if (self::hasText($ctaLabel) && ContentPanelNavigableUrl::accept($ctaUrl) !== null) {
            return true;
        }

        return false;
    }

    private static function hasText(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}