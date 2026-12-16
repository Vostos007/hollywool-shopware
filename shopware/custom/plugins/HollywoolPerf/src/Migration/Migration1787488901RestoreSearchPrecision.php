<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1787488901RestoreSearchPrecision extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1787488901;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'UPDATE `product_search_config_field`
                SET `ranking` = CASE `field`
                    WHEN :properties THEN 30
                    WHEN :options THEN 25
                    WHEN :categories THEN 20
                END
              WHERE `field` IN (:properties, :options, :categories)',
            [
                'properties' => 'properties.name',
                'options' => 'options.name',
                'categories' => 'categories.name',
            ]
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
