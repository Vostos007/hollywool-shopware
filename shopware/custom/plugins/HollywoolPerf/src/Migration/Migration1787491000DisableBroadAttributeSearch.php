<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1787491000DisableBroadAttributeSearch extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1787491000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'UPDATE `product_search_config_field`
                SET `searchable` = 0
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
