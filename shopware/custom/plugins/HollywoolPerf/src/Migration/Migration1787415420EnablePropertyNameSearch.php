<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1787415420EnablePropertyNameSearch extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1787415420;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'UPDATE `product_search_config_field`
                SET `searchable` = 1,
                    `tokenize` = 1,
                    `ranking` = CASE `field`
                        WHEN :properties THEN 300
                        WHEN :categories THEN 200
                    END
              WHERE `field` IN (:properties, :categories)',
            [
                'properties' => 'properties.name',
                'categories' => 'categories.name',
            ]
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
