<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\YarnSubstitute;

use Shopware\Core\Content\Product\ProductEntity;

final class YarnGuideSlug
{
    /**
     * Build the public guide slug from a product name.
     *
     * PetiteKnit collabs keep "by PetiteKnit" in the slug: same density/yardage
     * as the base Sandnes line, but exclusive colours → separate Answer_First_Guide.
     * Colourway / pack suffixes are stripped so variant URLs canonicalize to the line guide.
     */
    public static function fromProduct(ProductEntity $product, string $fallback = ''): string
    {
        $name = trim((string) ($product->getTranslated()['name'] ?? $product->getName()));

        foreach ([' col.', ' Col.', ' Farbe', ' цвет', ' цв.', ' ca.', ' Art.'] as $separator) {
            $position = mb_strpos($name, $separator);
            if ($position !== false && $position > 0) {
                $name = mb_substr($name, 0, $position);
            }
        }

        $name = self::trimBoundarySeparators($name);
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($name));

        return trim((string) $slug, '-') ?: $fallback;
    }

    public static function trimBoundarySeparators(string $name): string
    {
        return preg_replace('/\\A[ \\-;,–]+|[ \\-;,–]+\\z/u', '', $name) ?? $name;
    }
}
