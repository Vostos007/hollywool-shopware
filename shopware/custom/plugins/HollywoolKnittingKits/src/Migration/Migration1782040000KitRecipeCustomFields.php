<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Migration;

use Doctrine\DBAL\Connection;
use Hollywool\KnittingKits\Kit\KitCustomFieldSchema;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Idempotently registers and reconciles the native Shopware 6.7.12.1 CustomFieldSet
 * `hollywool_kit_recipe` on `product` with `store_api_aware = 0` on all 12 internal
 * recipe/provenance fields in a single transaction.
 *
 * Rollback note: DO NOT delete these `custom_field` / `custom_field_set` privacy
 * definitions while any `product_translation.custom_fields` rows still hold
 * `hollywool_kit_*` values. Removing the definitions does not delete stored JSON values
 * and risks re-creating fields with Shopware's default `store_api_aware = 1`. To roll
 * back safely, keep `store_api_aware = 0` (optionally set `active = 0`) and only drop
 * the definitions after all `hollywool_kit_*` keys have been purged from `product_translation`.
 */
final class Migration1782040000KitRecipeCustomFields extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1782040000;
    }

    public function update(Connection $connection): void
    {
        $def = KitCustomFieldSchema::definition();
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');

        $connection->transactional(static function (Connection $conn) use ($def, $now): void {
            // 1. Preflight existing set and every field before making any writes.
            $existingSetId = $conn->fetchOne(
                'SELECT LOWER(HEX(id)) FROM custom_field_set WHERE name = :name LIMIT 1',
                ['name' => $def['name']],
            );
            $setIdHex = (\is_string($existingSetId) && $existingSetId !== '') ? $existingSetId : null;

            /** @var array<string, array{id: string, type: string, store_api_aware: int, set_id: ?string}> $existingFields */
            $existingFields = [];
            foreach ($def['customFields'] as $field) {
                $row = $conn->fetchAssociative(
                    'SELECT LOWER(HEX(id)) AS id, type, store_api_aware, LOWER(HEX(set_id)) AS set_id
                     FROM custom_field
                     WHERE name = :name
                     LIMIT 1',
                    ['name' => $field['name']],
                );
                if ($row === false) {
                    continue;
                }

                $fieldSetId = $row['set_id'] !== null && $row['set_id'] !== '' ? (string) $row['set_id'] : null;
                if ($fieldSetId !== null && ($setIdHex === null || $fieldSetId !== $setIdHex)) {
                    throw new \RuntimeException(sprintf(
                        'Cannot reconcile custom field "%s": owned by foreign custom_field_set %s.',
                        $field['name'],
                        $fieldSetId,
                    ));
                }

                if ((string) $row['type'] !== $field['type']) {
                    throw new \RuntimeException(sprintf(
                        'Cannot reconcile custom field "%s": conflicting type "%s" (expected "%s").',
                        $field['name'],
                        (string) $row['type'],
                        $field['type'],
                    ));
                }

                $existingFields[$field['name']] = [
                    'id' => (string) $row['id'],
                    'type' => (string) $row['type'],
                    'store_api_aware' => (int) $row['store_api_aware'],
                    'set_id' => $fieldSetId,
                ];
            }

            // 2. Register or reconcile set, relations, and fields.
            if ($setIdHex === null) {
                $setIdHex = Uuid::randomHex();
                $conn->insert('custom_field_set', [
                    'id' => Uuid::fromHexToBytes($setIdHex),
                    'name' => $def['name'],
                    'config' => json_encode($def['config'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
                    'active' => 1,
                    'global' => 0,
                    'position' => 20,
                    'created_at' => $now,
                ]);
            }

            $setIdBytes = Uuid::fromHexToBytes($setIdHex);

            foreach ($def['relations'] as $relation) {
                $exists = (bool) $conn->fetchOne(
                    'SELECT 1 FROM custom_field_set_relation WHERE set_id = :setId AND entity_name = :entity LIMIT 1',
                    ['setId' => $setIdBytes, 'entity' => $relation['entityName']],
                );
                if (!$exists) {
                    $conn->insert('custom_field_set_relation', [
                        'id' => Uuid::randomBytes(),
                        'set_id' => $setIdBytes,
                        'entity_name' => $relation['entityName'],
                        'created_at' => $now,
                    ]);
                }
            }

            foreach ($def['customFields'] as $field) {
                $desiredAware = $field['storeApiAware'] ? 1 : 0;
                if (isset($existingFields[$field['name']])) {
                    $existing = $existingFields[$field['name']];
                    if ($existing['store_api_aware'] !== $desiredAware || $existing['set_id'] !== $setIdHex) {
                        $conn->executeStatement(
                            'UPDATE custom_field
                             SET store_api_aware = :aware, set_id = :setId, updated_at = :now
                             WHERE id = UNHEX(:id)',
                            [
                                'aware' => $desiredAware,
                                'setId' => $setIdBytes,
                                'now' => $now,
                                'id' => $existing['id'],
                            ],
                        );
                    }
                    continue;
                }

                $conn->insert('custom_field', [
                    'id' => Uuid::randomBytes(),
                    'name' => $field['name'],
                    'type' => $field['type'],
                    'config' => json_encode($field['config'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
                    'active' => $field['active'] ? 1 : 0,
                    'store_api_aware' => $desiredAware,
                    'set_id' => $setIdBytes,
                    'created_at' => $now,
                ]);
            }
        });
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
