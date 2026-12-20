<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1777746600ProductSubscription extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1777746600;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `hollywool_product_subscription` (
    `id` BINARY(16) NOT NULL,
    `product_id` BINARY(16) NOT NULL,
    `product_number` VARCHAR(255) NOT NULL,
    `product_name` VARCHAR(1024) NULL,
    `product_url` VARCHAR(2048) NULL,
    `email` VARCHAR(255) NOT NULL,
    `sales_channel_id` BINARY(16) NOT NULL,
    `language_id` BINARY(16) NOT NULL,
    `status` VARCHAR(32) NOT NULL DEFAULT 'active',
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NULL,
    `notified_at` DATETIME(3) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq.hw_product_subscription.product_email` (`product_id`, `email`),
    KEY `idx.hw_product_subscription.status_product` (`status`, `product_id`),
    CONSTRAINT `fk.hw_product_subscription.product_id`
        FOREIGN KEY (`product_id`) REFERENCES `product` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk.hw_product_subscription.sales_channel_id`
        FOREIGN KEY (`sales_channel_id`) REFERENCES `sales_channel` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk.hw_product_subscription.language_id`
        FOREIGN KEY (`language_id`) REFERENCES `language` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
