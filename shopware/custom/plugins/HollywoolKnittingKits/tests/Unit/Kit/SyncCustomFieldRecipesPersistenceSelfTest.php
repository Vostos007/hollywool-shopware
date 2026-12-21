<?php declare(strict_types=1);

/**
 * Self-test for Finding 2: hollywool:kit:sync-custom-fields --apply writes new/changed
 * revisions as INACTIVE (active=0) and never modifies or deactivates an already-published
 * (active=1) revision or its roles/options.
 */

namespace Doctrine\DBAL {
    if (!class_exists(Connection::class)) {
        class Connection
        {
            /** @var array<string, array{id: string, pattern_product_id?: string, source_sha256?: string, size_key?: string, revision: int, active: int}> */
            public array $existingByKey = [];
            /** @var array<string, array{id: string, pattern_product_id?: string, revision: int, active: int}> */
            public array $existingByProductSize = [];
            /** @var array<string, array{id: string, pattern_product_id?: string, revision: int, active: int}> */
            public array $existingByProductShaSize = [];
            /** @var list<array{sql: string, params: array<string, mixed>}> */
            public array $statements = [];
            /** @var list<array{sql: string, params: array<string, mixed>}> */
            public array $queries = [];
            public int $transactionalCalls = 0;
            /** @var array<string, array{id: string, active: ?int, child_count: int, parent_active?: ?int}> */
            public array $productsById = [];
            /** @var array<string, list<string>> */
            public array $activeChildrenByParent = [];
            /** @var array<string, list<array{id: string, active: ?int}>> */
            public array $childrenRowsByParent = [];
            /** @var array<string, int> */
            public array $updateAffectedById = [];
            /** @var list<array<string, mixed>> */
            public array $publishRoleRows = [];

            public function transactional(callable $func): mixed
            {
                ++$this->transactionalCalls;

                return $func($this);
            }

            /**
             * @param array<string, mixed> $params
             * @return array<string, mixed>|false
             */
            public function fetchAssociative(string $sql, array $params = []): array|false
            {
                if (str_contains($sql, 'FROM product') && isset($params['pid'])) {
                    $pid = strtolower((string) $params['pid']);

                    return $this->productsById[$pid] ?? false;
                }
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                if (isset($params['product'], $params['sha'], $params['size'])) {
                    $pssKey = strtolower((string) $params['product']) . ':' . strtolower((string) $params['sha']) . ':' . (string) $params['size'];
                    if (array_key_exists($pssKey, $this->existingByProductShaSize)) {
                        return $this->existingByProductShaSize[$pssKey];
                    }
                    $psKey = strtolower((string) $params['product']) . ':' . (string) $params['size'];

                    return $this->existingByProductSize[$psKey] ?? false;
                }
                if (isset($params['product'], $params['size'])) {
                    $psKey = strtolower((string) $params['product']) . ':' . (string) $params['size'];

                    return $this->existingByProductSize[$psKey] ?? false;
                }
                $key = (string) ($params['key'] ?? '');

                return $this->existingByKey[$key] ?? false;
            }

            /**
             * @param array<string, mixed> $params
             */
            public function fetchOne(string $sql, array $params = []): mixed
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'SELECT 1 FROM product')) {
                    return 1;
                }
                if (str_contains($sql, 'FROM hollywool_kit_recipe_role')) {
                    return str_repeat('f', 32);
                }
                $key = (string) ($params['k'] ?? '');

                return isset($this->existingByKey[$key]) ? $this->existingByKey[$key]['id'] : false;
            }

            /**
             * @param array<string, mixed> $params
             * @return list<array<string, mixed>>
             */
            public function fetchAllAssociative(string $sql, array $params = []): array
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];

                return $this->publishRoleRows;
            }

            /**
             * @param array<string, mixed> $params
             * @return list<mixed>
             */
            public function fetchFirstColumn(string $sql, array $params = []): array
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'parent_id = UNHEX(:pid)') && isset($params['pid'])) {
                    $pid = strtolower((string) $params['pid']);
                    if (isset($this->childrenRowsByParent[$pid])) {
                        $parentActive = (int) ($this->productsById[$pid]['active'] ?? 0);
                        $out = [];
                        foreach ($this->childrenRowsByParent[$pid] as $child) {
                            $eff = $child['active'] !== null ? (int) $child['active'] : $parentActive;
                            if ($eff === 1) {
                                $out[] = $child['id'];
                            }
                        }

                        return $out;
                    }

                    return $this->activeChildrenByParent[$pid] ?? [];
                }

                return [];
            }

            /** @param array<string, mixed> $params */
            public function executeStatement(string $sql, array $params = []): int
            {
                $this->statements[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'UPDATE hollywool_kit_recipe') && isset($params['id']) && isset($this->updateAffectedById[(string) $params['id']])) {
                    return $this->updateAffectedById[(string) $params['id']];
                }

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
        interface InputInterface
        {
            public function getArgument(string $name): mixed;
            public function getOption(string $name): mixed;
        }
    }
    if (!class_exists(InputArgument::class)) {
        class InputArgument
        {
            public const REQUIRED = 1;
        }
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
        interface OutputInterface
        {
            public function writeln(string $messages): void;
        }
    }
}

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\KnittingKits\Command\AddOptionCommand;
    use Hollywool\KnittingKits\Command\PublishCommand;
    use Hollywool\KnittingKits\Command\SyncCustomFieldRecipesCommand;
    use Hollywool\KnittingKits\Import\PatternImportPreflight;
    use Hollywool\KnittingKits\Kit\DraftReadiness;
    use Hollywool\KnittingKits\Kit\KitCustomFieldRecipeMapper;
    use League\Flysystem\FilesystemOperator;
    use Symfony\Component\Console\Command\Command;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;

    $root = dirname(__DIR__, 3);
    require_once $root . '/src/Import/PatternImportPreflight.php';
    require_once $root . '/src/Kit/DraftReadiness.php';
    require_once $root . '/src/Kit/KitCustomFieldSchema.php';
    require_once $root . '/src/Kit/KitCustomFieldRecipeMapper.php';
    require_once $root . '/src/Kit/KitOptionVariantExpander.php';
    require_once $root . '/src/Kit/NeedleMatcher.php';
    require_once $root . '/src/Command/SyncCustomFieldRecipesCommand.php';
    require_once $root . '/src/Command/PublishCommand.php';
    require_once $root . '/src/Command/AddOptionCommand.php';

    $failures = [];
    $check = static function (bool $cond, string $msg) use (&$failures): void {
        if (!$cond) {
            $failures[] = $msg;
            fwrite(STDERR, "FAIL: $msg\n");
        }
    };

    $ownerA = str_repeat('a', 32);
    $conn = new Connection();
    $conn->existingByKey = [
        'pub-sweater:S' => ['id' => str_repeat('1', 32), 'pattern_product_id' => $ownerA, 'revision' => 3, 'active' => 1],
        'draft-sweater:M' => ['id' => str_repeat('2', 32), 'pattern_product_id' => $ownerA, 'revision' => 2, 'active' => 0],
    ];
    $conn->existingByProductSize = [
        $ownerA . ':S' => ['id' => str_repeat('1', 32), 'pattern_product_id' => $ownerA, 'revision' => 3, 'active' => 1],
        $ownerA . ':M' => ['id' => str_repeat('2', 32), 'pattern_product_id' => $ownerA, 'revision' => 2, 'active' => 0],
    ];

    $fs = new class implements FilesystemOperator {};
    $cmd = new SyncCustomFieldRecipesCommand(
        $conn,
        $fs,
        new PatternImportPreflight(),
        new KitCustomFieldRecipeMapper(new DraftReadiness()),
    );

    $makeRecipe = static fn (string $key, string $size = 'S', ?string $productId = null): array => [
        'recipe_key' => $key,
        'pattern_product_id' => $productId ?? $ownerA,
        'size_key' => $size,
        'size_label' => $size,
        'pattern_key' => 'sweater',
        'sort' => 1,
        'source_sha256' => str_repeat('b', 64),
        'source_download_id' => str_repeat('c', 32),
        'roles' => [
            [
                'key' => 'main',
                'kind' => 'yarn',
                'quantity' => 5,
                'optional' => false,
                'sort' => 1,
                'needleMm' => null,
                'needleLengthCm' => null,
                'optionProductIds' => [str_repeat('d', 32)],
            ],
        ],
    ];

    $res = $cmd->persistRecipes([
        $makeRecipe('pub-sweater:S', 'S'),
        $makeRecipe('draft-sweater:M', 'M'),
        $makeRecipe('new-sweater:L', 'L'),
    ]);

    $check($res['skippedPublished'] === ['pub-sweater:S'], 'published recipe is skipped and reported');
    $check($res['updated'] === 1, 'inactive draft is updated');
    $check($res['inserted'] === 1, 'new recipe is inserted');

    // Verify published recipe id was never touched by any statement
    $pubId = str_repeat('1', 32);
    foreach ($conn->statements as $st) {
        $check(!\in_array($pubId, $st['params'], true), 'published recipe and its roles/options must never be modified: ' . $st['sql']);
        if (str_contains($st['sql'], 'INSERT INTO hollywool_kit_recipe ')) {
            $check(str_contains($st['sql'], ':sort, 1, 0, :sha'), 'new recipe INSERT must write active = 0');
        }
        if (str_contains($st['sql'], 'UPDATE hollywool_kit_recipe')) {
            $check(str_contains($st['sql'], 'active = 0') && str_contains($st['sql'], 'AND active = 0'), 'draft UPDATE must keep active = 0 and guard WHERE active = 0');
            $check(($st['params']['rev'] ?? null) === 3, 'draft UPDATE increments revision');
        }
    }

    // Verify sync locks recipe rows with FOR UPDATE inside a transaction
    $check($conn->transactionalCalls === 1, 'persistRecipes runs in one transaction');
    $check($conn->queries !== [], 'persistRecipes queries recipe rows');
    foreach ($conn->queries as $q) {
        $check(str_contains($q['sql'], 'FOR UPDATE'), 'sync SELECT must lock recipe row with FOR UPDATE: ' . $q['sql']);
    }

    // Verify zero-row guarded UPDATE never touches roles or options
    $raceId = str_repeat('3', 32);
    $connRace = new Connection();
    $connRace->existingByKey = [
        'race-sweater:S' => ['id' => $raceId, 'pattern_product_id' => $ownerA, 'revision' => 1, 'active' => 0],
    ];
    $connRace->existingByProductSize = [
        $ownerA . ':S' => ['id' => $raceId, 'pattern_product_id' => $ownerA, 'revision' => 1, 'active' => 0],
    ];
    $connRace->updateAffectedById = [$raceId => 0];
    $cmdRace = new SyncCustomFieldRecipesCommand(
        $connRace,
        $fs,
        new PatternImportPreflight(),
        new KitCustomFieldRecipeMapper(new DraftReadiness()),
    );
    $resRace = $cmdRace->persistRecipes([$makeRecipe('race-sweater:S', 'S')]);
    $check($resRace['skippedPublished'] === ['race-sweater:S'], 'zero-row guarded UPDATE reports recipe as skippedPublished');
    $check($resRace['updated'] === 0, 'zero-row guarded UPDATE does not increment updated count');
    foreach ($connRace->statements as $st) {
        $check(!str_contains($st['sql'], 'hollywool_kit_recipe_role'), 'zero-row guarded UPDATE must never touch roles/options: ' . $st['sql']);
    }

    // Verify recipe_key collision across different pattern_product_id fails without modifying product A
    $ownerB = str_repeat('e', 32);
    $connCollision = new Connection();
    $connCollision->existingByKey = [
        'shared-slug-deadbeef:S' => ['id' => str_repeat('4', 32), 'pattern_product_id' => $ownerA, 'revision' => 1, 'active' => 0],
    ];
    $cmdCollision = new SyncCustomFieldRecipesCommand(
        $connCollision,
        $fs,
        new PatternImportPreflight(),
        new KitCustomFieldRecipeMapper(new DraftReadiness()),
    );
    $collisionError = null;
    try {
        $cmdCollision->persistRecipes([$makeRecipe('shared-slug-deadbeef:S', 'S', $ownerB)]);
    } catch (\RuntimeException $e) {
        $collisionError = $e->getMessage();
    }
    $check($collisionError !== null && str_starts_with($collisionError, 'recipe_key_collision:shared-slug-deadbeef:S:owned_by:' . $ownerA), 'recipe_key collision throws clear error naming owner');
    $check($connCollision->statements === [], 'recipe_key collision modifies NO rows');

    // Verify dry-run readiness resolves every role to live sellable leaf variants
    $missingId = str_repeat('5', 32);
    $emptyParentId = str_repeat('6', 32);
    $goodParentId = str_repeat('7', 32);
    $activeChild1 = str_repeat('8', 32);
    $activeChild2 = str_repeat('9', 32);

    $connReady = new Connection();
    $connReady->productsById = [
        $emptyParentId => ['id' => $emptyParentId, 'active' => 1, 'child_count' => 2],
        $goodParentId => ['id' => $goodParentId, 'active' => 1, 'child_count' => 2],
    ];
    $connReady->activeChildrenByParent = [
        $emptyParentId => [],
        $goodParentId => [$activeChild1, $activeChild2],
    ];
    $cmdReady = new SyncCustomFieldRecipesCommand(
        $connReady,
        $fs,
        new PatternImportPreflight(),
        new KitCustomFieldRecipeMapper(new DraftReadiness()),
    );

    $missingRecipe = $makeRecipe('missing-yarn:S', 'S');
    $missingRecipe['roles'][0]['optionProductIds'] = [$missingId];
    $resMissing = $cmdReady->resolveRoleOptions([$missingRecipe]);
    $check(\in_array('role_no_sellable_variants:missing-yarn:S:main', $resMissing['problems'], true), 'missing option UUID is reported not-ready');

    $emptyParentRecipe = $makeRecipe('empty-parent:S', 'S');
    $emptyParentRecipe['roles'][0]['optionProductIds'] = [$emptyParentId];
    $resEmptyParent = $cmdReady->resolveRoleOptions([$emptyParentRecipe]);
    $check(\in_array('role_no_sellable_variants:empty-parent:S:main', $resEmptyParent['problems'], true), 'parent with no active children is reported not-ready');

    $goodParentRecipe = $makeRecipe('good-parent:S', 'S');
    $goodParentRecipe['roles'][0]['optionProductIds'] = [$goodParentId];
    $resGood = $cmdReady->resolveRoleOptions([$goodParentRecipe]);
    $check($resGood['problems'] === [], 'parent with active children is ready');
    $check($resGood['recipes'][0]['roles'][0]['resolvedOptionProductIds'] === [$activeChild1, $activeChild2], 'dry-run resolves parent to active leaf children');

    $cmdReady->persistRecipes($resGood['recipes']);
    $persistedOptions = [];
    foreach ($connReady->statements as $st) {
        if (str_contains($st['sql'], 'INSERT IGNORE INTO hollywool_kit_recipe_role_option')) {
            $persistedOptions[] = $st['params']['prod'] ?? null;
        }
    }
    $check($persistedOptions === [$activeChild1, $activeChild2], 'apply persists the exact validated leaf variant set');

    // Verify PublishCommand validates and updates under FOR UPDATE in one transaction
    $connPub = new Connection();
    $connPub->existingByKey = [
        'draft-sweater:M' => ['id' => str_repeat('2', 32), 'revision' => 2, 'active' => 0],
    ];
    $connPub->publishRoleRows = [
        ['role_key' => 'main', 'kind' => 'yarn', 'quantity' => 5, 'optional' => 0, 'needle_mm' => null, 'option_count' => 1],
    ];
    $pubCmd = new PublishCommand($connPub, new DraftReadiness());
    $pubRef = new \ReflectionMethod($pubCmd, 'execute');
    $pubIn = new class implements InputInterface {
        public function getArgument(string $name): mixed
        {
            return 'draft-sweater:M';
        }
        public function getOption(string $name): mixed
        {
            return null;
        }
    };
    $pubLines = [];
    $pubOut = new class($pubLines) implements OutputInterface {
        /** @param list<string> $lines */
        public function __construct(public array &$lines) {}
        public function writeln(string $messages): void
        {
            $this->lines[] = $messages;
        }
    };
    $pubStatus = $pubRef->invoke($pubCmd, $pubIn, $pubOut);
    $check($pubStatus === Command::SUCCESS, 'PublishCommand succeeds for ready draft');
    $check($connPub->transactionalCalls === 1, 'PublishCommand runs in one transaction');
    $check(isset($connPub->queries[0]) && str_contains($connPub->queries[0]['sql'], 'FOR UPDATE'), 'PublishCommand locks recipe row with FOR UPDATE before validation');

    // Verify AddOptionCommand locks recipe row with FOR UPDATE, writes option, and bumps revision in one transaction
    $connAddOpt = new Connection();
    $connAddOpt->existingByKey = [
        'draft-sweater:M' => ['id' => str_repeat('2', 32), 'revision' => 2, 'active' => 0],
    ];
    $addOptCmd = new AddOptionCommand($connAddOpt);
    $addOptRef = new \ReflectionMethod($addOptCmd, 'execute');
    $addOptIn = new class implements InputInterface {
        public function getArgument(string $name): mixed
        {
            return match ($name) {
                'recipe' => 'draft-sweater:M',
                'role' => 'main',
                'variant' => str_repeat('d', 32),
                default => null,
            };
        }
        public function getOption(string $name): mixed
        {
            return null;
        }
    };
    $addOptLines = [];
    $addOptOut = new class($addOptLines) implements OutputInterface {
        /** @param list<string> $lines */
        public function __construct(public array &$lines) {}
        public function writeln(string $messages): void
        {
            $this->lines[] = $messages;
        }
    };
    $addOptStatus = $addOptRef->invoke($addOptCmd, $addOptIn, $addOptOut);
    $check($addOptStatus === Command::SUCCESS, 'AddOptionCommand succeeds');
    $check($connAddOpt->transactionalCalls === 1, 'AddOptionCommand runs in one transaction');
    $check(
        isset($connAddOpt->queries[1]) && str_contains($connAddOpt->queries[1]['sql'], 'FROM hollywool_kit_recipe WHERE recipe_key = :key LIMIT 1 FOR UPDATE'),
        'AddOptionCommand locks recipe row with FOR UPDATE before role lookup and writes',
    );
    $check(
        \count($connAddOpt->statements) === 2
        && str_contains($connAddOpt->statements[0]['sql'], 'INSERT INTO hollywool_kit_recipe_role_option')
        && str_contains($connAddOpt->statements[1]['sql'], 'UPDATE hollywool_kit_recipe SET revision = revision + 1'),
        'AddOptionCommand writes option and bumps revision together in order',
    );

    // Round-5 P1: match on (pattern_product_id, source_sha256, size_key); published row for another source is untouched
    $shaOld = str_repeat('a', 64);
    $shaNew = str_repeat('b', 64);
    $connMultiSrc = new Connection();
    $connMultiSrc->existingByKey = [
        'draft-sweater-aaaaaaaa-S' => [
            'id' => str_repeat('1', 32),
            'pattern_product_id' => $ownerA,
            'source_sha256' => $shaOld,
            'size_key' => 'S',
            'revision' => 3,
            'active' => 1,
        ],
    ];
    $connMultiSrc->existingByProductShaSize = [
        $ownerA . ':' . $shaOld . ':S' => [
            'id' => str_repeat('1', 32),
            'pattern_product_id' => $ownerA,
            'revision' => 3,
            'active' => 1,
        ],
    ];
    $cmdMultiSrc = new SyncCustomFieldRecipesCommand($connMultiSrc, $fs, new PatternImportPreflight(), new KitCustomFieldRecipeMapper());
    $newSrcRecipe = [
        'recipe_key' => 'draft-sweater-bbbbbbbb-S',
        'pattern_product_id' => $ownerA,
        'size_key' => 'S',
        'size_label' => 'S',
        'pattern_key' => 'sweater',
        'sort' => 0,
        'source_sha256' => $shaNew,
        'source_download_id' => str_repeat('d', 32),
        'roles' => [],
    ];
    $check($cmdMultiSrc->checkRecipeKeyCollisions([$newSrcRecipe]) === [], 'dry-run collision check passes for new source key');
    $multiRes = $cmdMultiSrc->persistRecipes([$newSrcRecipe]);
    $check($multiRes['inserted'] === 1 && $multiRes['updated'] === 0 && $multiRes['skippedPublished'] === [], 'new source inserts new draft without touching published old-source row');
    $hasUpdateOrDelete = false;
    foreach ($connMultiSrc->statements as $st) {
        if (str_starts_with(trim($st['sql']), 'UPDATE') || str_starts_with(trim($st['sql']), 'DELETE')) {
            $hasUpdateOrDelete = true;
        }
    }
    $check(!$hasUpdateOrDelete, 'published row for another source is never updated or deleted');

    // Round-5 P1+P2: reject recipe_key belonging to a different row in both dry-run and apply (under lock)
    $collidingRecipe = $newSrcRecipe;
    $collidingRecipe['recipe_key'] = 'draft-sweater-aaaaaaaa-S'; // belongs to old-source row
    $dryCollisions = $cmdMultiSrc->checkRecipeKeyCollisions([$collidingRecipe]);
    $check(\count($dryCollisions) === 1 && str_starts_with($dryCollisions[0], 'recipe_key_collision:draft-sweater-aaaaaaaa-S:'), 'dry-run reports recipe_key collision when key belongs to a different row');
    $applyThrew = false;
    try {
        $cmdMultiSrc->persistRecipes([$collidingRecipe]);
    } catch (\RuntimeException $e) {
        $applyThrew = str_starts_with($e->getMessage(), 'recipe_key_collision:draft-sweater-aaaaaaaa-S:');
    }
    $check($applyThrew, 'apply rejects recipe_key belonging to a different row under FOR UPDATE lock');

    // Round-5 P2: option resolution treats active IS NULL as inheriting parent's active (direct IDs + expanded children)
    $connInherit = new Connection();
    $activeParent = str_repeat('1', 32);
    $inactiveParent = str_repeat('2', 32);
    $nullChildOfActive = str_repeat('3', 32);
    $nullChildOfInactive = str_repeat('4', 32);
    $disabledChildOfActive = str_repeat('5', 32);
    $connInherit->productsById = [
        $activeParent => ['id' => $activeParent, 'active' => 1, 'child_count' => 2, 'parent_active' => null],
        $inactiveParent => ['id' => $inactiveParent, 'active' => 0, 'child_count' => 1, 'parent_active' => null],
        $nullChildOfActive => ['id' => $nullChildOfActive, 'active' => null, 'child_count' => 0, 'parent_active' => 1],
        $nullChildOfInactive => ['id' => $nullChildOfInactive, 'active' => null, 'child_count' => 0, 'parent_active' => 0],
        $disabledChildOfActive => ['id' => $disabledChildOfActive, 'active' => 0, 'child_count' => 0, 'parent_active' => 1],
    ];
    $connInherit->childrenRowsByParent = [
        $activeParent => [
            ['id' => $nullChildOfActive, 'active' => null],
            ['id' => $disabledChildOfActive, 'active' => 0],
        ],
        $inactiveParent => [
            ['id' => $nullChildOfInactive, 'active' => null],
        ],
    ];
    $cmdInherit = new SyncCustomFieldRecipesCommand($connInherit, $fs, new PatternImportPreflight(), new KitCustomFieldRecipeMapper());
    $expandRef = new \ReflectionMethod($cmdInherit, 'expandOptionProductIds');

    $directRes = $expandRef->invoke($cmdInherit, $connInherit, [$nullChildOfActive, $nullChildOfInactive, $disabledChildOfActive]);
    $check($directRes === [$nullChildOfActive], 'direct IDs: NULL-active child of active parent included; NULL-active child of inactive parent and active=0 child excluded');

    $expandedRes = $expandRef->invoke($cmdInherit, $connInherit, [$activeParent, $inactiveParent]);
    $check($expandedRes === [$nullChildOfActive], 'expanded children: NULL-active child of active parent included; NULL-active child of inactive parent and active=0 child excluded');
    $usedCoalesce = false;
    foreach ($connInherit->queries as $q) {
        if (str_contains($q['sql'], 'COALESCE(c.active, parent.active) = 1')) {
            $usedCoalesce = true;
        }
    }
    $check($usedCoalesce, 'expanded children SQL uses COALESCE(c.active, parent.active) = 1');

    if ($failures !== []) {
        exit(1);
    }
    echo "OK\n";
}
