<?php declare(strict_types=1);

namespace Hollywool\Projects\Service;

/**
 * Which of the matcher's candidates the sold-out card shows: in the order the matcher gave them,
 * only those the storefront can sell right now, at most $limit. The candidates arrive from the
 * sales-channel repository, so inactive products and products outside the channel are already
 * gone; this keeps the stock rule in one testable place.
 *
 * The yarn matcher hands over parent products. The card must lead to something the shopper can
 * buy, so a candidate is replaced by its sellable variant of this channel ($sellableVariants,
 * keyed by the parent id): the link and the price then belong to that variant, not to a parent
 * whose pinned main colour may be sold out. A candidate without such a variant stays only when
 * it is sellable itself (Shopware's `available` flag: stock, minimum purchase and closeout).
 */
final class RestockAnalogs
{
    public const LIMIT = 3;

    /**
     * @param list<string>         $orderedIds       candidate ids in display order
     * @param array<string,object> $byId             loaded entities by id
     * @param array<string,object> $sellableVariants the sellable variant of the channel by parent (candidate) id
     *
     * @return list<object>
     */
    public static function pick(array $orderedIds, array $byId, int $limit = self::LIMIT, array $sellableVariants = []): array
    {
        $out = [];
        foreach ($orderedIds as $id) {
            $entity = $byId[$id] ?? null;
            if ($entity === null) {
                continue;
            }
            $variant = $sellableVariants[$id] ?? null;
            if ($variant !== null) {
                $entity = $variant;
            } elseif (!self::sellable($entity)) {
                continue;
            }
            $out[] = $entity;
            if (\count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * "In stock" as Shopware decides it: the stored `available` flag, which already respects the
     * minimum purchase and the closeout (no overselling). Only an entity without the flag falls
     * back to the stock count.
     */
    public static function sellable(object $entity): bool
    {
        $flag = method_exists($entity, 'getAvailable') ? $entity->getAvailable() : (method_exists($entity, 'isAvailable') ? $entity->isAvailable() : null);

        return $flag !== null ? (bool) $flag : self::stock($entity) > 0;
    }

    public static function stock(object $entity): int
    {
        $available = method_exists($entity, 'getAvailableStock') ? $entity->getAvailableStock() : null;

        return (int) ($available ?? (method_exists($entity, 'getStock') ? $entity->getStock() : 0));
    }
}
