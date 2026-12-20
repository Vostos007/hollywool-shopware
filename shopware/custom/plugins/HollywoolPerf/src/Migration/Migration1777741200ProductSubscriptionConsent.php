<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1777741200ProductSubscriptionConsent extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1777741200;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
ALTER TABLE `hollywool_product_subscription`
    ADD COLUMN IF NOT EXISTS `customer_id` BINARY(16) NULL AFTER `email`,
    ADD COLUMN IF NOT EXISTS `marketing_opt_in` TINYINT(1) NOT NULL DEFAULT 0 AFTER `language_id`,
    ADD COLUMN IF NOT EXISTS `marketing_source` VARCHAR(64) NULL AFTER `marketing_opt_in`,
    ADD COLUMN IF NOT EXISTS `marketing_consent_version` VARCHAR(32) NULL AFTER `marketing_source`,
    ADD COLUMN IF NOT EXISTS `marketing_consent_text` VARCHAR(2048) NULL AFTER `marketing_consent_version`,
    ADD COLUMN IF NOT EXISTS `marketing_consented_at` DATETIME(3) NULL AFTER `marketing_consent_text`,
    ADD INDEX IF NOT EXISTS `idx.hw_product_subscription.customer_id` (`customer_id`),
    ADD INDEX IF NOT EXISTS `idx.hw_product_subscription.marketing_opt_in` (`marketing_opt_in`, `marketing_source`);
SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
