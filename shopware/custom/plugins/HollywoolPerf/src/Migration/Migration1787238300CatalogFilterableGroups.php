<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1787238300CatalogFilterableGroups extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1787238300;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
UPDATE `property_group`
SET `filterable` = 1,
    `updated_at` = NOW(3)
WHERE `id` IN (
    UNHEX('d4715d43ac62564286d8e13b472765b9'),
    UNHEX('7daf0026bd7653538b17bc19b7fd7819')
)
  AND `filterable` = 0
SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
