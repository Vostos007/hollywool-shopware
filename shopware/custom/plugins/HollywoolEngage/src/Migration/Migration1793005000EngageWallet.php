<?php declare(strict_types=1);

namespace Hollywool\Engage\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1793005000EngageWallet extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1793005000;
    }

    public function update(Connection $connection): void
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `engage_coin` (
                `id` BINARY(16) NOT NULL,
                `customer_id` BINARY(16) NOT NULL,
                `delta` INT NOT NULL,
                `reason` VARCHAR(32) NOT NULL,
                `reference` VARCHAR(64) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE `uniq.engage_coin_reference` (`customer_id`, `reason`, `reference`),
                CONSTRAINT `fk.engage_coin_customer`
                    FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`) ON DELETE CASCADE
            )' . $tail,
        );
        if (!$this->engageColumnExists($connection, 'engage_profile', 'energy')) {
            $connection->executeStatement(
                'ALTER TABLE `engage_profile` ADD COLUMN `energy` INT NOT NULL DEFAULT 0',
            );
        }
        if (!$this->engageColumnExists($connection, 'engage_profile', 'energy_updated_at')) {
            $connection->executeStatement(
                'ALTER TABLE `engage_profile` ADD COLUMN `energy_updated_at` DATETIME(3) NULL',
            );
        }
        if (!$this->engageColumnExists($connection, 'engage_profile', 'energy_regen_minutes')) {
            $connection->executeStatement(
                'ALTER TABLE `engage_profile` ADD COLUMN `energy_regen_minutes` INT NOT NULL DEFAULT 0',
            );
        }
    }

    private function engageColumnExists(Connection $connection, string $table, string $column): bool
    {
        $row = $connection->fetchOne(
            'SELECT 1 FROM `information_schema`.`columns`
             WHERE `table_schema` = DATABASE() AND `table_name` = ? AND `column_name` = ?',
            [$table, $column],
        );

        return $row !== false;
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
