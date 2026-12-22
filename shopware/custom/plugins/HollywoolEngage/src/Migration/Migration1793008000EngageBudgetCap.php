<?php declare(strict_types=1);

namespace Hollywool\Engage\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Monthly club point budget per sales channel, written by BudgetCapService when
 * the award port accepts an award: one row per channel and month key, so the
 * stop-cock of the whole club reads a single counter under lock. The table holds
 * no customer data, so nothing here needs to cascade on customer deletion.
 */
class Migration1793008000EngageBudgetCap extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1793008000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `engage_budget_month` (
                `sales_channel_id` BINARY(16) NOT NULL,
                `month_key` CHAR(7) NOT NULL,
                `points` INT NOT NULL DEFAULT 0,
                `updated_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`sales_channel_id`, `month_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
