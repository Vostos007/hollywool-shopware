<?php declare(strict_types=1);

namespace Hollywool\Engage\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * One spin row per customer and day, written when the wheel spins. The primary key
 * owns the once-per-day rule; the row dies with its customer.
 */
class Migration1793003000EngageWheelSpin extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1793003000;
    }

    public function update(Connection $connection): void
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `engage_wheel_spin` (
                `customer_id` BINARY(16) NOT NULL,
                `day_date` DATE NOT NULL,
                `sector_key` VARCHAR(32) NOT NULL,
                `prize_type` VARCHAR(16) NOT NULL,
                `prize_value` INT NOT NULL DEFAULT 0,
                `prize_key` VARCHAR(100) NULL,
                `prize_payload` JSON NULL,
                `issued_at` DATETIME(3) NULL,
                `processed_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`customer_id`, `day_date`),
                CONSTRAINT `fk.engage_wheel_spin_customer`
                    FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`) ON DELETE CASCADE
            )' . $tail,
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
