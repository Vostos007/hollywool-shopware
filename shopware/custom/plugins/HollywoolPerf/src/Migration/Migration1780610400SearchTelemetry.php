<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1780610400SearchTelemetry extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1780610400;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `hollywool_search_telemetry` (
    `id` BINARY(16) NOT NULL,
    `event_type` VARCHAR(24) NOT NULL,
    `query` VARCHAR(120) NOT NULL,
    `canonical_query` VARCHAR(120) NULL,
    `result_count` INT UNSIGNED NULL,
    `product_id` BINARY(16) NULL,
    `product_number` VARCHAR(128) NULL,
    `result_position` SMALLINT UNSIGNED NULL,
    `source` VARCHAR(64) NULL,
    `sales_channel_id` BINARY(16) NOT NULL,
    `language_id` BINARY(16) NOT NULL,
    `created_at` DATETIME(3) NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx.hw_search_telemetry.created_at` (`created_at`),
    KEY `idx.hw_search_telemetry.query_event` (`query`, `event_type`),
    KEY `idx.hw_search_telemetry.product_id` (`product_id`),
    CONSTRAINT `fk.hw_search_telemetry.product_id`
        FOREIGN KEY (`product_id`) REFERENCES `product` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk.hw_search_telemetry.sales_channel_id`
        FOREIGN KEY (`sales_channel_id`) REFERENCES `sales_channel` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk.hw_search_telemetry.language_id`
        FOREIGN KEY (`language_id`) REFERENCES `language` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
