<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Garment types of the /kits/ list (`?type=socks`), the same six sections as the Patterns menu.
 * A kit belongs to a type when its PDF pattern product sits in that Patterns sub-category, so
 * the shop keeps one place to say what a pattern is. Pure logic.
 */
final class KitTypes
{
    /** slug => Patterns sub-category id */
    public const CATEGORY_BY_SLUG = [
        'socks' => '347a6833c28d4542b2ebee3855a882e1',
        'hats' => '10831aabc69f43aba776ba90213719a4',
        'sweaters' => '2f61907c16fc4cde848bca4d914fa072',
        'cardigans-tops' => '0c3f4870ae545517881ecd8b428d9e85',
        'shawls-scarves' => '73c75867e2ab4d6cb557adaa2324186f',
        'gloves-mittens' => '0c45c9f5a53c463fb07ae9358e893932',
    ];

    /** A known slug, or null for anything else (the full list is shown). */
    public static function slug(mixed $raw): ?string
    {
        return \is_string($raw) && isset(self::CATEGORY_BY_SLUG[$raw]) ? $raw : null;
    }

    /**
     * @param list<array{pattern: object}> $items
     *
     * @return list<array{pattern: object}>
     */
    public static function filter(array $items, ?string $slug): array
    {
        if ($slug === null) {
            return $items;
        }
        $categoryId = self::CATEGORY_BY_SLUG[$slug];

        return array_values(array_filter($items, static fn (array $item): bool => \in_array($categoryId, self::categoryIds($item['pattern']), true)));
    }

    /**
     * Types that have at least one kit, in menu order, with their counts.
     *
     * @param list<array{pattern: object}> $items
     *
     * @return array<string, int>
     */
    public static function counts(array $items): array
    {
        $counts = [];
        foreach (self::CATEGORY_BY_SLUG as $slug => $categoryId) {
            $n = 0;
            foreach ($items as $item) {
                if (\in_array($categoryId, self::categoryIds($item['pattern']), true)) {
                    ++$n;
                }
            }
            if ($n > 0) {
                $counts[$slug] = $n;
            }
        }

        return $counts;
    }

    /**
     * The garment type of one PDF pattern product (first match in menu order), or null when it
     * sits in none of the six sections. The kit page words its size hint by it (owner 19.12:
     * a hat is measured round the head, not against a sweater's chest).
     */
    public static function typeOf(?object $product): ?string
    {
        if ($product === null) {
            return null;
        }
        $ids = self::categoryIds($product);
        foreach (self::CATEGORY_BY_SLUG as $slug => $categoryId) {
            if (\in_array($categoryId, $ids, true)) {
                return $slug;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function categoryIds(object $product): array
    {
        $ids = method_exists($product, 'getCategoryIds') ? $product->getCategoryIds() : null;

        return \is_array($ids) ? array_values(array_map('strval', $ids)) : [];
    }
}
