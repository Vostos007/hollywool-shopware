<?php declare(strict_types=1);

namespace Hollywool\Engage\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * One completion row per customer, task and event reference, written by the server
 * handlers only. The unique key owns the once-per-event rule (INSERT IGNORE);
 * the row dies with its customer. The participation row gains the daily attempt
 * counter of the code word task, each column only when it is not there yet.
 */
class Migration1793002000EngageTaskCompletion extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1793002000;
    }

    public function update(Connection $connection): void
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `engage_task_completion` (
                `id` BINARY(16) NOT NULL,
                `customer_id` BINARY(16) NOT NULL,
                `task_key` VARCHAR(32) NOT NULL,
                `reference` VARCHAR(64) NOT NULL,
                `reward_status` VARCHAR(16) NOT NULL,
                `reward_key` VARCHAR(100) NULL,
                `completed_at` DATETIME(3) NOT NULL,
                `claimed_at` DATETIME(3) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE `uniq.engage_task_completion_once` (`customer_id`, `task_key`, `reference`),
                CONSTRAINT `fk.engage_task_completion_customer`
                    FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`) ON DELETE CASCADE
            )' . $tail,
        );

        if (!$this->engageColumnExists($connection, 'engage_profile', 'code_attempts')) {
            $connection->executeStatement(
                'ALTER TABLE `engage_profile` ADD COLUMN `code_attempts` INT NOT NULL DEFAULT 0',
            );
        }
        if (!$this->engageColumnExists($connection, 'engage_profile', 'code_attempts_on')) {
            $connection->executeStatement(
                'ALTER TABLE `engage_profile` ADD COLUMN `code_attempts_on` DATE NULL',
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
