<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1782000000KitRecipe extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1782000000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_kit_recipe` (
                `id` BINARY(16) NOT NULL,
                `recipe_key` VARCHAR(64) NOT NULL,
                `pattern_product_id` BINARY(16) NULL,
                `size_key` VARCHAR(32) NOT NULL,
                `revision` INT UNSIGNED NOT NULL DEFAULT 1,
                `active` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.hollywool_kit_recipe_key` (`recipe_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_kit_recipe_role` (
                `id` BINARY(16) NOT NULL,
                `recipe_id` BINARY(16) NOT NULL,
                `role_key` VARCHAR(64) NOT NULL,
                `quantity` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx.hollywool_kit_recipe_role_recipe` (`recipe_id`),
                CONSTRAINT `fk.hollywool_kit_recipe_role_recipe`
                    FOREIGN KEY (`recipe_id`) REFERENCES `hollywool_kit_recipe` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `hollywool_kit_cart_idempotency` (
                `cart_token` VARCHAR(255) NOT NULL,
                `idempotency_key` VARCHAR(128) NOT NULL,
                `recipe_key` VARCHAR(64) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`cart_token`, `idempotency_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}