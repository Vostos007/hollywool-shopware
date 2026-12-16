<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1782010000KitCartStockHold extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1782010000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_kit_cart_stock_hold` (
                `cart_token` VARCHAR(255) NOT NULL,
                `product_id` BINARY(16) NOT NULL,
                `quantity` INT UNSIGNED NOT NULL,
                `updated_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`cart_token`, `product_id`),
                KEY `idx.hollywool_kit_cart_stock_hold_product` (`product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}