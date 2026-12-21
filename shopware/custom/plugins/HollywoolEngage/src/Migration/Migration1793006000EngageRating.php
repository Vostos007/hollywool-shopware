<?php declare(strict_types=1);

namespace Hollywool\Engage\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Daily awarded points per customer, written by PointsLedger when the award port
 * accepts an award. Weekly ratings aggregate over the Monday..Sunday window of
 * day_date; rows cascade on customer deletion.
 */
class Migration1793006000EngageRating extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1793006000;
    }

    public function update(Connection $connection): void
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `engage_points_day` (
                `customer_id` BINARY(16) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `day_date` DATE NOT NULL,
                `points` INT NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`customer_id`, `sales_channel_id`, `day_date`),
                KEY `idx.engage_points_day_channel_date` (`sales_channel_id`, `day_date`),
                CONSTRAINT `fk.engage_points_day_customer`
                    FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`) ON DELETE CASCADE
            )' . $tail,
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
