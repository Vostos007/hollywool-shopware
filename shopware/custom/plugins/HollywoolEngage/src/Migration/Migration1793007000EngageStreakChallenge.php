<?php declare(strict_types=1);

namespace Hollywool\Engage\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1793007000EngageStreakChallenge extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1793007000;
    }

    public function update(Connection $connection): void
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `engage_day_streak` (
                `customer_id` BINARY(16) NOT NULL,
                `day_date` DATE NOT NULL,
                `streak` INT NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`customer_id`, `day_date`),
                CONSTRAINT `fk.engage_day_streak_customer`
                    FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`) ON DELETE CASCADE
            )' . $tail,
        );
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `engage_challenge_claim` (
                `customer_id` BINARY(16) NOT NULL,
                `day_date` DATE NOT NULL,
                `challenge_key` VARCHAR(32) NOT NULL,
                `points` INT NOT NULL DEFAULT 0,
                `claimed_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`customer_id`, `day_date`, `challenge_key`),
                CONSTRAINT `fk.engage_challenge_claim_customer`
                    FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`) ON DELETE CASCADE
            )' . $tail,
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
