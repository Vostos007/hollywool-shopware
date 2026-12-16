<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1787491500EnableBoundedPropertySearch extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1787491500;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'UPDATE `product_search_config_field`
                SET `searchable` = CASE `field`
                    WHEN :properties THEN 1
                    ELSE 0
                END,
                    `ranking` = CASE `field`
                    WHEN :properties THEN 300
                    ELSE `ranking`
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
