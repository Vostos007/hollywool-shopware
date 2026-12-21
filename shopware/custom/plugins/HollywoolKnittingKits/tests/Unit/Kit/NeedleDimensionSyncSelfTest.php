<?php declare(strict_types=1);

/**
 * Self-test for Finding 6: synced needle options resolve and persist verified diameter/length
 * from product data (same dimensions NeedleMatcher expects); unresolved dimensions block readiness.
 */

namespace Doctrine\DBAL {
    if (!class_exists(Connection::class)) {
        class Connection
        {
            /** @var array<string, list<string>> */
            public array $optionLabelsByVariant = [];
            /** @var array<string, string> */
            public array $namesByVariant = [];
            /** @var list<array{sql: string, params: array<string, mixed>}> */
            public array $statements = [];

            public function transactional(callable $func): mixed
            {
                return $func($this);
            }

            /**
             * @param array<string, mixed> $params
             * @return array<string, mixed>|false
             */
            public function fetchAssociative(string $sql, array $params = []): array|false
            {
                if (str_contains($sql, 'FROM product') && isset($params['pid'])) {
                    return ['id' => (string) $params['pid'], 'active' => 1, 'child_count' => 0];
                }

                return false;
            }

            /**
             * @param array<string, mixed> $params
             * @return list<mixed>
             */
            public function fetchFirstColumn(string $sql, array $params = []): array
            {
                if (str_contains($sql, 'FROM product_option')) {
                    return $this->optionLabelsByVariant[(string) ($params['id'] ?? '')] ?? [];
                }

                return [];
            }

            /** @param array<string, mixed> $params */
            public function fetchOne(string $sql, array $params = []): mixed
            {
                return $this->namesByVariant[(string) ($params['id'] ?? '')] ?? false;
            }

            /** @param array<string, mixed> $params */
            public function executeStatement(string $sql, array $params = []): int
            {
                $this->statements[] = ['sql' => $sql, 'params' => $params];

                return 1;
            }
        }
    }
}

namespace League\Flysystem {
    if (!interface_exists(FilesystemOperator::class)) {
        interface FilesystemOperator {}
    }
}

namespace Shopware\Core {
    if (!class_exists(Defaults::class)) {
        final class Defaults
        {
            public const LANGUAGE_SYSTEM = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
            public const LIVE_VERSION = '0fa91ce3e96a4bc2be4bd9ce752c3425';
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

            public static function isValid(string $id): bool
            {
                return preg_match('/^[0-9a-f]{32}$/i', $id) === 1;
            }
        }
    }
}

namespace Symfony\Component\Console\Attribute {
    if (!class_exists(AsCommand::class)) {
        #[\Attribute(\Attribute::TARGET_CLASS)]
        class AsCommand
        {
            public function __construct(public string $name = '', public string $description = '') {}
        }
    }
}

namespace Symfony\Component\Console\Command {
    if (!class_exists(Command::class)) {
        class Command
        {
            public const SUCCESS = 0;
            public const FAILURE = 1;
            public const INVALID = 2;
            public function __construct() {}
        }
    }
}

namespace Symfony\Component\Console\Input {
    if (!interface_exists(InputInterface::class)) {
        interface InputInterface {}
    }
    if (!class_exists(InputOption::class)) {
        class InputOption
        {
            public const VALUE_REQUIRED = 2;
            public const VALUE_NONE = 1;
        }
    }
}

namespace Symfony\Component\Console\Output {
    if (!interface_exists(OutputInterface::class)) {
        interface OutputInterface {}
    }
}

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\KnittingKits\Command\SyncCustomFieldRecipesCommand;
    use Hollywool\KnittingKits\Import\PatternImportPreflight;
    use Hollywool\KnittingKits\Kit\DraftReadiness;
    use Hollywool\KnittingKits\Kit\KitCustomFieldRecipeMapper;
    use Hollywool\KnittingKits\Kit\NeedleDimensionResolver;
    use League\Flysystem\FilesystemOperator;

    $root = dirname(__DIR__, 3);
    require_once $root . '/src/Import/PatternImportPreflight.php';
    require_once $root . '/src/Kit/DraftReadiness.php';
    require_once $root . '/src/Kit/KitCustomFieldSchema.php';
    require_once $root . '/src/Kit/KitCustomFieldRecipeMapper.php';
    require_once $root . '/src/Kit/KitOptionVariantExpander.php';
    require_once $root . '/src/Kit/NeedleDimensionResolver.php';
    require_once $root . '/src/Kit/NeedleMatcher.php';
    require_once $root . '/src/Command/SyncCustomFieldRecipesCommand.php';

    $failures = [];
    $check = static function (bool $cond, string $msg) use (&$failures): void {
        if (!$cond) {
            $failures[] = $msg;
            fwrite(STDERR, "FAIL: $msg\n");
        }
    };

    // 1. Parser unit checks
    $check(NeedleDimensionResolver::parseFromProductData(['4,5 mm', '80 cm']) === ['mm' => 4.5, 'length' => 80], 'parses comma decimal mm and cm from option labels');
    $check(NeedleDimensionResolver::parseFromProductData([], 'ChiaoGoo Red Lace 3.5mm 60cm') === ['mm' => 3.5, 'length' => 60], 'falls back to product name');
    $check(NeedleDimensionResolver::parseFromProductData(['Silver']) === ['mm' => null, 'length' => null], 'returns null when unresolved');

    // 2. Resolved needle variant persists needle_mm and needle_length_cm
    $goodNeedleId = str_repeat('1', 32);
    $badNeedleId = str_repeat('2', 32);
    $conn = new Connection();
    $conn->optionLabelsByVariant = [
        $goodNeedleId => ['4.0 mm', '80 cm'],
        $badNeedleId => ['Bamboo'],
    ];

    $fs = new class implements FilesystemOperator {};
    $cmd = new SyncCustomFieldRecipesCommand(
        $conn,
        $fs,
        new PatternImportPreflight(),
        new KitCustomFieldRecipeMapper(new DraftReadiness()),
    );

    $makeRecipe = static fn (string $needleId): array => [
        'recipe_key' => 'sweater:S',
        'pattern_product_id' => str_repeat('a', 32),
        'size_key' => 'S',
        'size_label' => 'S',
        'pattern_key' => 'sweater',
        'sort' => 1,
        'source_sha256' => str_repeat('b', 64),
        'source_download_id' => str_repeat('c', 32),
        'roles' => [
            [
                'key' => 'needle_main',
                'kind' => 'needle',
                'quantity' => 1,
                'optional' => false,
                'sort' => 1,
                'needleMm' => 4.0,
                'needleLengthCm' => 80,
                'optionProductIds' => [$needleId],
            ],
        ],
    ];

    $resolved = $cmd->resolveNeedleOptions([$makeRecipe($goodNeedleId)]);
    $check($resolved['problems'] === [], 'resolved matching needle has no problems');

    $cmd->persistRecipes($resolved['recipes']);
    $optionInserts = array_values(array_filter(
        $conn->statements,
        static fn (array $st): bool => str_contains($st['sql'], 'hollywool_kit_recipe_role_option'),
    ));
    $check(\count($optionInserts) === 1, 'persisted one needle option row');
    $check(($optionInserts[0]['params']['mm'] ?? null) === 4.0, 'persisted needle_mm=4.0');
    $check(($optionInserts[0]['params']['len'] ?? null) === 80, 'persisted needle_length_cm=80');

    // 3. Unresolved needle variant blocks readiness
    $blocked = $cmd->resolveNeedleOptions([$makeRecipe($badNeedleId)]);
    $check($blocked['problems'] !== [], 'unresolved needle variant blocks readiness');
    $check(
        \in_array('needle_dimensions_unresolved:needle_main:' . $badNeedleId, $blocked['problems'], true),
        'reports needle_dimensions_unresolved with role and product id',
    );

    // 4. 4 mm recipe with both 4 mm and 5 mm variants persists ONLY the 4 mm variant
    $needle4mm = str_repeat('4', 32);
    $needle5mm = str_repeat('5', 32);
    $connMix = new Connection();
    $connMix->optionLabelsByVariant = [
        $needle4mm => ['4.0 mm', '80 cm'],
        $needle5mm => ['5.0 mm', '80 cm'],
    ];
    $cmdMix = new SyncCustomFieldRecipesCommand(
        $connMix,
        $fs,
        new PatternImportPreflight(),
        new KitCustomFieldRecipeMapper(new DraftReadiness()),
    );
    $mixRecipe = $makeRecipe($needle4mm);
    $mixRecipe['roles'][0]['optionProductIds'] = [$needle4mm, $needle5mm];
    $resolvedMix = $cmdMix->resolveNeedleOptions([$mixRecipe]);
    $check($resolvedMix['problems'] === [], 'mixed 4mm+5mm recipe with 4mm requirement has no problems');
    $cmdMix->persistRecipes($resolvedMix['recipes']);
    $mixInserts = array_values(array_filter(
        $connMix->statements,
        static fn (array $st): bool => str_contains($st['sql'], 'hollywool_kit_recipe_role_option'),
    ));
    $check(\count($mixInserts) === 1, 'only exact-match needle variant is persisted');
    $check(($mixInserts[0]['params']['prod'] ?? null) === $needle4mm, '4mm variant is persisted, 5mm variant is excluded');

    if ($failures !== []) {
        exit(1);
    }
    echo "OK\n";
}
