<?php declare(strict_types=1);

namespace Hollywool\Engage\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * One opening row per customer and calendar day, written when a door opens.
 * The primary key owns the once-per-day rule; the row dies with its customer.
 */
class Migration1793001000EngageCalendarOpening extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1793001000;
    }

    public function update(Connection $connection): void
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `engage_calendar_opening` (
                `customer_id` BINARY(16) NOT NULL,
                `day_date` DATE NOT NULL,
                `streak_after` INT NOT NULL DEFAULT 0,
                `prize_type` VARCHAR(16) NOT NULL,
                `prize_value` INT NOT NULL DEFAULT 0,
                `prize_key` VARCHAR(64) NULL,
                `prize_payload` JSON NULL,
                `issued_at` DATETIME(3) NULL,
                `bonus_points` INT NOT NULL DEFAULT 0,
                `bonus_issued_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`customer_id`, `day_date`),
                CONSTRAINT `fk.engage_calendar_opening_customer`
                    FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`) ON DELETE CASCADE
            )' . $tail,
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
