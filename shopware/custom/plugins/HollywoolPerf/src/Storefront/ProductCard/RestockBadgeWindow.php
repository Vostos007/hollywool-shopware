<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\ProductCard;

final class RestockBadgeWindow
{
    private const MAX_STOCK = 2;

    /**
     * @return array{windowStart: string, windowEnd: string}|array{}
     */
    public static function forProduct(mixed $product): array
    {
        if (!\is_object($product) || !(self::call($product, 'getActive') ?? true)) {
            return [];
        }

        $availableStock = (int) (self::call($product, 'getAvailableStock') ?? self::call($product, 'getStock') ?? 0);
        if ($availableStock > self::MAX_STOCK) {
            return [];
        }

        $customFields = self::call($product, 'getCustomFields');
        if (!\is_array($customFields) || ($customFields['plus_h_bestellt'] ?? false) !== true) {
            return [];
        }

        $week = (int) ($customFields['plus_h_lieferkw'] ?? 0);
        $year = (int) ($customFields['plus_h_lieferkw_year'] ?? 0);
        if ($week < 1 || $week > 53 || $year < 1) {
            return [];
        }

        $monday = (new \DateTimeImmutable())->setISODate($year, $week, 1)->setTime(0, 0);
        if ((int) $monday->format('o') !== $year || (int) $monday->format('W') !== $week) {
            return [];
        }

        return [
            'windowStart' => $monday->format('Y-m-d'),
            'windowEnd' => $monday->modify('+6 days')->format('Y-m-d'),
        ];
    }

    private static function call(object $object, string $method): mixed
    {
        return \method_exists($object, $method) ? $object->{$method}() : null;
    }
}
