<?php declare(strict_types=1);

/**
 * Self-test for Finding 5: Migration1782040000KitRecipeCustomFields runs in one transaction,
 * reconciles existing owned store_api_aware=1 fields to 0, fails closed on foreign/conflicting
 * definitions, and is idempotent on rerun.
 */

namespace Shopware\Core\Framework\Migration {
    if (!class_exists(MigrationStep::class)) {
        abstract class MigrationStep
        {
            abstract public function getCreationTimestamp(): int;
        }
    }
}

namespace Shopware\Core\Framework\Uuid {
    if (!class_exists(Uuid::class)) {
        final class Uuid
        {
            private static int $seq = 0;

            public static function randomHex(): string
            {
                return str_pad(dechex(++self::$seq), 32, '0', STR_PAD_LEFT);
            }

            public static function randomBytes(): string
            {
                return hex2bin(self::randomHex()) ?: str_repeat("\0", 16);
            }

            public static function fromHexToBytes(string $hex): string
            {
                return hex2bin($hex) ?: str_repeat("\0", 16);
            }

            public static function fromBytesToHex(string $bytes): string
            {
                return bin2hex($bytes);
            }
        }
    }
}

namespace Doctrine\DBAL {
    if (!class_exists(Connection::class)) {
        class Connection
        {
            public int $transactions = 0;
            public int $writes = 0;
            /** @var array<string, string> name => hex id */
            public array $sets = [];
            /** @var array<string, bool> "setHex:entity" => true */
            public array $relations = [];
            /** @var array<string, array{id: string, type: string, store_api_aware: int, set_id: ?string}> */
            public array $fields = [];

            public function transactional(callable $func): mixed
            {
                ++$this->transactions;

                return $func($this);
            }

            /** @param array<string, mixed> $params */
            public function fetchOne(string $sql, array $params = []): mixed
            {
                if (str_contains($sql, 'FROM custom_field_set ')) {
                    return $this->sets[(string) $params['name']] ?? false;
                }
                if (str_contains($sql, 'FROM custom_field_set_relation')) {
                    $key = bin2hex((string) $params['setId']) . ':' . (string) $params['entity'];

                    return isset($this->relations[$key]) ? 1 : false;
                }

                return false;
            }

            /**
             * @param array<string, mixed> $params
             * @return array<string, mixed>|false
             */
            public function fetchAssociative(string $sql, array $params = []): array|false
            {
                if (str_contains($sql, 'FROM custom_field')) {
                    return $this->fields[(string) $params['name']] ?? false;
                }

                return false;
            }

            /** @param array<string, mixed> $data */
            public function insert(string $table, array $data): int
            {
                ++$this->writes;
                if ($table === 'custom_field_set') {
                    $this->sets[(string) $data['name']] = bin2hex((string) $data['id']);
                } elseif ($table === 'custom_field_set_relation') {
                    $key = bin2hex((string) $data['set_id']) . ':' . (string) $data['entity_name'];
                    $this->relations[$key] = true;
                } elseif ($table === 'custom_field') {
                    $this->fields[(string) $data['name']] = [
                        'id' => bin2hex((string) $data['id']),
                        'type' => (string) $data['type'],
                        'store_api_aware' => (int) $data['store_api_aware'],
                        'set_id' => bin2hex((string) $data['set_id']),
                    ];
                }

                return 1;
            }

            /** @param array<string, mixed> $params */
            public function executeStatement(string $sql, array $params = []): int
            {
                ++$this->writes;
                if (str_contains($sql, 'UPDATE custom_field')) {
                    foreach ($this->fields as $name => $row) {
                        if ($row['id'] === (string) $params['id']) {
                            $this->fields[$name]['store_api_aware'] = (int) $params['aware'];
                            $this->fields[$name]['set_id'] = bin2hex((string) $params['setId']);
                        }
                    }
                }

                return 1;
            }
        }
    }
}

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\KnittingKits\Kit\KitCustomFieldSchema;
    use Hollywool\KnittingKits\Migration\Migration1782040000KitRecipeCustomFields;

    $root = dirname(__DIR__, 3);
    require_once $root . '/src/Kit/KitCustomFieldSchema.php';
    require_once $root . '/src/Migration/Migration1782040000KitRecipeCustomFields.php';

    $failures = [];
    $check = static function (bool $cond, string $msg) use (&$failures): void {
        if (!$cond) {
            $failures[] = $msg;
            fwrite(STDERR, "FAIL: $msg\n");
        }
    };

    $migration = new Migration1782040000KitRecipeCustomFields();

    // 1. Fresh run in one transaction
    $conn = new Connection();
    $migration->update($conn);
    $check($conn->transactions === 1, 'fresh run uses one transaction');
    $check(\count($conn->fields) === \count(KitCustomFieldSchema::fieldNames()), 'all 12 fields inserted');
    foreach ($conn->fields as $name => $f) {
        $check($f['store_api_aware'] === 0, "fresh field $name has store_api_aware=0");
    }

    // 2. Idempotent rerun -> zero writes
    $writesBefore = $conn->writes;
    $migration->update($conn);
    $check($conn->writes === $writesBefore, 'idempotent rerun performs zero writes');

    // 3. Reconciles existing owned field with store_api_aware=1 back to 0
    $conn->fields[KitCustomFieldSchema::FIELD_REVIEW_NOTES]['store_api_aware'] = 1;
    $migration->update($conn);
    $check($conn->fields[KitCustomFieldSchema::FIELD_REVIEW_NOTES]['store_api_aware'] === 0, 'existing store_api_aware=1 field reconciled to 0');

    // 4. Foreign custom_field_set fails closed with zero writes
    $foreignConn = new Connection();
    $foreignConn->sets[KitCustomFieldSchema::SET_NAME] = str_repeat('a', 32);
    $foreignConn->fields[KitCustomFieldSchema::FIELD_REVIEW_NOTES] = [
        'id' => str_repeat('b', 32),
        'type' => 'text',
        'store_api_aware' => 1,
        'set_id' => str_repeat('f', 32),
    ];
    $threwForeign = false;
    try {
        $migration->update($foreignConn);
    } catch (\RuntimeException) {
        $threwForeign = true;
    }
    $check($threwForeign && $foreignConn->writes === 0, 'foreign set field fails closed before any write');

    // 5. Conflicting field type fails closed with zero writes
    $conflictConn = new Connection();
    $conflictConn->sets[KitCustomFieldSchema::SET_NAME] = str_repeat('a', 32);
    $conflictConn->fields[KitCustomFieldSchema::FIELD_ENABLED] = [
        'id' => str_repeat('c', 32),
        'type' => 'text', // expected bool
        'store_api_aware' => 0,
        'set_id' => str_repeat('a', 32),
    ];
    $threwConflict = false;
    try {
        $migration->update($conflictConn);
    } catch (\RuntimeException) {
        $threwConflict = true;
    }
    $check($threwConflict && $conflictConn->writes === 0, 'conflicting type fails closed before any write');

    if ($failures !== []) {
        exit(1);
    }
    echo "OK\n";
}
