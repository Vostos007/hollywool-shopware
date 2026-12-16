<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1787474629EnableVariantColorSearch extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1787474629;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'UPDATE `product_search_config_field`
                SET `searchable` = 1,
                    `tokenize` = 1,
                    `ranking` = 250
              WHERE `field` = :options',
            ['options' => 'options.name']
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
