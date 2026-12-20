<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Removes the soft-hold table rejected in sf-35 review round 1: without TTL and
 * cleanup it could block buyers forever. Stock is resolved at checkout (native
 * Shopware), not by cart-time holds.
 *
 * Migration1782010000KitCartStockHold (already committed) still creates the table;
 * this migration removes it again on install. The creating migration cannot be
 * edited (pre_edit_guard blocks committed migrations).
 */
final class Migration1782020000RemoveKitCartStockHold extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1782020000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'DROP TABLE IF EXISTS `hollywool_kit_cart_stock_hold`',
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
