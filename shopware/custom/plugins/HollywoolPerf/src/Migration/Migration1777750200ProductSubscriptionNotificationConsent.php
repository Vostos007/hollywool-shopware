<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1777750200ProductSubscriptionNotificationConsent extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1777750200;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
ALTER TABLE `hollywool_product_subscription`
    ADD COLUMN IF NOT EXISTS `notification_consent_version` VARCHAR(32) NULL AFTER `language_id`,
    ADD COLUMN IF NOT EXISTS `notification_consent_text` VARCHAR(2048) NULL AFTER `notification_consent_version`,
    ADD COLUMN IF NOT EXISTS `notification_consented_at` DATETIME(3) NULL AFTER `notification_consent_text`;
SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
