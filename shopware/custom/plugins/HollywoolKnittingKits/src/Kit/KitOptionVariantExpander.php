<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;

/**
 * Resolves role source product IDs to live sellable leaf variants. Shared by the
 * custom-field recipe sync and the shade refresher so both expand identical sources
 * (the SQL and the active-inheritance semantics live here exactly once).
 */
final class KitOptionVariantExpander
{
    /**
     * Resolve product IDs to live sellable leaf variants:
     * - missing UUID -> omitted
     * - parent product (child_count > 0) -> only its effectively active live children (COALESCE(child.active, parent.active) = 1)
     * - leaf product -> only if active = 1 or (active IS NULL and parent.active = 1)
     *
     * @param list<string> $productIds
     *
     * @return list<string>
     */
    public function expand(Connection $conn, array $productIds): array
    {
        $expanded = [];
        foreach ($productIds as $pid) {
            $product = $conn->fetchAssociative(
                'SELECT LOWER(HEX(p.id)) AS id, p.active, p.child_count, parent.active AS parent_active
                 FROM product p
                 LEFT JOIN product parent ON parent.id = p.parent_id AND parent.version_id = p.version_id
                 WHERE p.id = UNHEX(:pid) AND p.version_id = UNHEX(:ver)
                 LIMIT 1',
                ['pid' => $pid, 'ver' => Defaults::LIVE_VERSION],
            );
            if ($product === false) {
                continue;
            }
            if ((int) ($product['child_count'] ?? 0) > 0) {
                $children = $conn->fetchFirstColumn(
                    'SELECT LOWER(HEX(c.id))
                     FROM product c
                     JOIN product parent ON parent.id = c.parent_id AND parent.version_id = c.version_id
                     WHERE c.parent_id = UNHEX(:pid) AND c.version_id = UNHEX(:ver)
                       AND COALESCE(c.active, parent.active) = 1',
                    ['pid' => $pid, 'ver' => Defaults::LIVE_VERSION],
                );
                foreach ($children as $cid) {
                    $expanded[] = (string) $cid;
                }
            } else {
                $effectiveActive = $product['active'] !== null
                    ? (int) $product['active'] === 1
                    : (int) ($product['parent_active'] ?? 0) === 1;
                if ($effectiveActive) {
                    $expanded[] = (string) $product['id'];
                }
            }
        }

        return array_values(array_unique($expanded));
    }

    /**
     * Child variant count of one product: > 0 marks a parent whose children are the
     * pickable shades; 0 for a leaf or a missing product.
     */
    public function childCount(Connection $conn, string $productId): int
    {
        $count = $conn->fetchOne(
            'SELECT COALESCE(p.child_count, 0)
             FROM product p
             WHERE p.id = UNHEX(:pid) AND p.version_id = UNHEX(:ver)
             LIMIT 1',
            ['pid' => $productId, 'ver' => Defaults::LIVE_VERSION],
        );

        return \is_numeric($count) ? (int) $count : 0;
    }
}
