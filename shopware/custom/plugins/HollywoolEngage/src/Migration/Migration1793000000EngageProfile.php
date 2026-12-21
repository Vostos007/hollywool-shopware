<?php declare(strict_types=1);

namespace Hollywool\Engage\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * One participation row per customer, created on the first club visit.
 * Nothing else is stored in this slice: tasks, calendar and games attach to this
 * skeleton later.
 */
class Migration1793000000EngageProfile extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1793000000;
    }

    public function update(Connection $connection): void
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `engage_profile` (
                `customer_id` BINARY(16) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `joined_at` DATETIME(3) NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`customer_id`),
                CONSTRAINT `fk.engage_profile_customer`
                    FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`) ON DELETE CASCADE
            )' . $tail,
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
