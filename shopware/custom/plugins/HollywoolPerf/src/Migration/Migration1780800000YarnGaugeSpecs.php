<?php declare(strict_types=1);

namespace Hollywool\Perf\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Registers the gauge invariant custom fields in the hollywool_yarn_specs set.
 *
 * The set itself is created by setup hollywool custom fields (Admin API);
 * this migration is idempotent against that: it finds the set by name and adds the
 * three gauge fields (min, max, label) the strict-equality matcher keys on.
 * Conforms to the field schema used by enrich yarn needle gauge from ravelry
 * so the Python enrichment and the PHP matcher agree on field names and types.
 *
 * Decision source: ADR-0012 Amendment A §A1, §A2 (gauge invariant is the min/max range pair).
 */
class Migration1780800000YarnGaugeSpecs extends MigrationStep
{
    private const FIELD_SET_NAME = 'hollywool_yarn_specs';
    private const FIELDS = [
        [
            'name' => 'hollywool_yarn_specs_gauge_stitches_min_per_10cm',
            'type' => 'float',
            'config' => [
                'label' => ['en-GB' => 'Gauge min (stitches / 10 cm)'],
                'componentName' => 'sw-field',
                'customFieldType' => 'number',
                'type' => 'number',
                'numberType' => 'float',
            ],
        ],
        [
            'name' => 'hollywool_yarn_specs_gauge_stitches_max_per_10cm',
            'type' => 'float',
            'config' => [
                'label' => ['en-GB' => 'Gauge max (stitches / 10 cm)'],
                'componentName' => 'sw-field',
                'customFieldType' => 'number',
                'type' => 'number',
                'numberType' => 'float',
            ],
        ],
        [
            'name' => 'hollywool_yarn_specs_gauge_label',
            'type' => 'text',
            'config' => [
                'label' => ['en-GB' => 'Gauge label'],
                'componentName' => 'sw-field',
                'customFieldType' => 'text',
                'type' => 'text',
            ],
        ],
        [
            'name' => 'hollywool_yarn_specs_composition',
            'type' => 'text',
            'config' => [
                'label' => ['en-GB' => 'Composition (match key)'],
                'componentName' => 'sw-field',
                'customFieldType' => 'text',
                'type' => 'text',
            ],
        ],
    ];

    public function getCreationTimestamp(): int
    {
        return 1780800000;
    }

    public function update(Connection $connection): void
    {
        $fieldSetId = $this->findFieldSetId($connection);
        if ($fieldSetId === null) {
            // The Python setup script has not run yet. The fields will be
            // registered when it does, or by a re-run of this migration.
            // Do not fail the migration — the matcher falls back gracefully.
            return;
        }

        foreach (self::FIELDS as $field) {
            if ($this->fieldExists($connection, $field['name'])) {
                continue;
            }

            $connection->insert('custom_field', [
                'id' => Uuid::randomBytes(),
                'name' => $field['name'],
                'type' => $field['type'],
                'config' => json_encode($field['config'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'active' => 1,
                'set_id' => Uuid::fromHexToBytes($fieldSetId),
                'created_at' => (new \DateTime())->format('Y-m-d H:i:s'),
            ]);
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }

    private function findFieldSetId(Connection $connection): ?string
    {
        $id = $connection->fetchOne(
            'SELECT LOWER(HEX(id)) FROM custom_field_set WHERE name = :name AND active = 1 LIMIT 1',
            ['name' => self::FIELD_SET_NAME]
        );

        return \is_string($id) && $id !== '' ? $id : null;
    }

    private function fieldExists(Connection $connection, string $name): bool
    {
        return (bool) $connection->fetchOne(
            'SELECT 1 FROM custom_field WHERE name = :name AND active = 1',
            ['name' => $name]
        );
    }

}
