<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

final class Migration1790000000CatalogMediaEvidence extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1790000000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `hollywool_catalog_media_evidence` (
    `operation_id` BINARY(16) NOT NULL,
    `media_id` BINARY(16) NOT NULL,
    `request_fingerprint` BINARY(32) NOT NULL,
    `sha256` BINARY(32) NOT NULL,
    `media_revision_fingerprint` BINARY(32) NOT NULL,
    `created_at` DATETIME(3) NOT NULL,
    PRIMARY KEY (`operation_id`, `media_id`),
    KEY `idx.hollywool_catalog_media_evidence.media_id` (`media_id`),
    CONSTRAINT `fk.hollywool_catalog_media_evidence.media_id`
        FOREIGN KEY (`media_id`) REFERENCES `media` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
