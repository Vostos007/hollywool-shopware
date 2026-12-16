<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1780653600SearchTelemetryContext extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1780653600;
    }

    public function update(Connection $connection): void
    {
        $this->addTelemetryColumn($connection, 'visitor_context', 'VARCHAR(64) NULL');
        $this->addTelemetryColumn($connection, 'page_context', 'VARCHAR(64) NULL');
        $this->addTelemetryColumn($connection, 'referrer_host', 'VARCHAR(120) NULL');
        $this->addTelemetryColumn($connection, 'utm_source', 'VARCHAR(80) NULL');
        $this->addTelemetryColumn($connection, 'device_type', 'VARCHAR(24) NULL');
        $this->addTelemetryIndex($connection, 'idx.hw_search_telemetry.visitor_context', '(`visitor_context`, `event_type`, `created_at`)');
        $this->addTelemetryIndex($connection, 'idx.hw_search_telemetry.page_context', '(`page_context`, `event_type`, `created_at`)');
    }

    public function updateDestructive(Connection $connection): void
    {
    }

    private function addTelemetryColumn(Connection $connection, string $column, string $definition): void
    {
        $exists = (bool) $connection->fetchOne(
            <<<'SQL'
SELECT 1
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'hollywool_search_telemetry'
  AND COLUMN_NAME = :column
SQL,
            ['column' => $column]
        );

        if ($exists) {
            return;
        }

        $connection->executeStatement(sprintf(
            'ALTER TABLE `hollywool_search_telemetry` ADD COLUMN `%s` %s',
            $column,
            $definition
        ));
    }

    private function addTelemetryIndex(Connection $connection, string $index, string $definition): void
    {
        $exists = (bool) $connection->fetchOne(
            <<<'SQL'
SELECT 1
FROM INFORMATION_SCHEMA.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'hollywool_search_telemetry'
  AND INDEX_NAME = :index
SQL,
            ['index' => $index]
        );

        if ($exists) {
            return;
        }

        $connection->executeStatement(sprintf(
            'ALTER TABLE `hollywool_search_telemetry` ADD KEY `%s` %s',
            $index,
            $definition
        ));
    }
}
