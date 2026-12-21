<?php declare(strict_types=1);

namespace Hollywool\Engage\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * One row per issued game session, keyed by the session id; the token hash is
 * unique, so an acceptance finds exactly one row and never sees the token itself.
 * The deal of the session is stored as one JSON field: every game brings its own
 * shape, and the row dies with its customer.
 */
class Migration1793004000EngageGameSession extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1793004000;
    }

    public function update(Connection $connection): void
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `engage_game_session` (
                `id` BINARY(16) NOT NULL,
                `customer_id` BINARY(16) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `game_type` VARCHAR(32) NOT NULL,
                `token_hash` CHAR(64) NOT NULL,
                `deal` JSON NOT NULL,
                `started_at` DATETIME(3) NOT NULL,
                `expires_at` DATETIME(3) NOT NULL,
                `accepted_at` DATETIME(3) NULL,
                `result_points` INT NOT NULL DEFAULT 0,
                `result_moves` INT NOT NULL DEFAULT 0,
                `coins` INT NOT NULL DEFAULT 0,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE `uniq.engage_game_session_token` (`token_hash`),
                KEY `idx.engage_game_session_customer_type_started` (`customer_id`, `game_type`, `started_at`),
                CONSTRAINT `fk.engage_game_session_customer`
                    FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`) ON DELETE CASCADE
            )' . $tail,
        );
        if (!$this->engageColumnExists($connection, 'engage_game_session', 'coins')) {
            $connection->executeStatement(
                'ALTER TABLE `engage_game_session` ADD COLUMN `coins` INT NOT NULL DEFAULT 0',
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
