<?php declare(strict_types=1);

/**
 * Self-test for hollywool:kit:add-role: one optional role (needle|marker|other) added to a
 * draft or published recipe inside a FOR UPDATE transaction, revision bumped, and the
 * refusals (yarn kind, duplicate role, needle options on marker) change nothing.
 */

namespace Doctrine\DBAL {
    if (!class_exists(Connection::class)) {
        class Connection
        {
            /** @var array<string, array{id: string}> */
            public array $recipes = [];
            /** @var array<string, array<string, true>> recipe id => existing role keys */
            public array $rolesByRecipe = [];
            /** @var array<string, int> recipe id => current max sort */
            public array $maxSortByRecipe = [];
            /** @var list<array{sql: string, params: array<string, mixed>}> */
            public array $statements = [];
            /** @var list<array{sql: string, params: array<string, mixed>}> */
            public array $queries = [];
            public int $transactionalCalls = 0;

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
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                $key = (string) ($params['key'] ?? '');

                return $this->recipes[$key] ?? false;
            }

            /**
             * @param array<string, mixed> $params
             */
            public function fetchOne(string $sql, array $params = []): mixed
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'COALESCE(MAX(sort)')) {
                    $recipeId = strtolower((string) ($params['recipeId'] ?? ''));

                    // The SQL is COALESCE(MAX(sort) + 1, 0): no roles yet -> 0, else max + 1.
                    return ($this->maxSortByRecipe[$recipeId] ?? -1) + 1;
                }
                if (str_contains($sql, 'FROM hollywool_kit_recipe_role')) {
                    $recipeId = strtolower((string) ($params['recipeId'] ?? ''));
                    $role = (string) ($params['role'] ?? '');

                    return isset($this->rolesByRecipe[$recipeId][$role]) ? 1 : false;
                }

                return false;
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

namespace Shopware\Core\Framework\Uuid {
    if (!class_exists(Uuid::class)) {
        final class Uuid
        {
            private static int $seq = 0;

            public static function randomHex(): string
            {
                return str_pad(dechex(++self::$seq), 32, '0', STR_PAD_LEFT);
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
    use Hollywool\KnittingKits\Command\AddRoleCommand;
    use Symfony\Component\Console\Command\Command;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;

    $root = dirname(__DIR__, 3);
    $commandFile = $root . '/src/Command/AddRoleCommand.php';
    if (!is_file($commandFile)) {
        fwrite(STDERR, "ПРОВАЛ: нет команды: $commandFile\n");
        exit(1);
    }
    require_once $commandFile;

    $failures = [];
    $check = static function (bool $cond, string $msg) use (&$failures): void {
        if (!$cond) {
            $failures[] = $msg;
            fwrite(STDERR, "ПРОВАЛ: $msg\n");
        }
    };

    /** @param array<string, mixed> $args @param array<string, mixed> $options */
    $run = static function (Connection $conn, array $args, array $options): array {
        $cmd = new AddRoleCommand($conn);
        $ref = new \ReflectionMethod($cmd, 'execute');
        $in = new class($args, $options) implements InputInterface {
            /** @param array<string, mixed> $args @param array<string, mixed> $options */
            public function __construct(private readonly array $args, private readonly array $options) {}
            public function getArgument(string $name): mixed
            {
                return $this->args[$name] ?? null;
            }
            public function getOption(string $name): mixed
            {
                return $this->options[$name] ?? null;
            }
        };
        $lines = [];
        $out = new class($lines) implements OutputInterface {
            /** @param list<string> $lines */
            public function __construct(public array &$lines) {}
            public function writeln(string $messages): void
            {
                $this->lines[] = $messages;
            }
        };

        return ['status' => $ref->invoke($cmd, $in, $out), 'lines' => $lines];
    };

    $pubId = str_repeat('1', 32);
    $pubKey = 'pub-sweater:S';

    // Success needle on a published recipe: FOR UPDATE lock, optional=1, sort = max+1, revision +1.
    $conn = new Connection();
    $conn->recipes = [$pubKey => ['id' => $pubId]];
    $conn->maxSortByRecipe = [$pubId => 3];
    $res = $run($conn, ['recipe' => $pubKey, 'role' => 'needles', 'kind' => 'needle'],
        ['quantity' => '2', 'needle-mm' => '4.5', 'needle-length' => '80']);
    $check($res['status'] === Command::SUCCESS, 'needle role is added');
    $check($res['lines'] === ['role added'], 'needle success output');
    $check($conn->transactionalCalls === 1, 'needle add runs in one transaction');
    $check(
        isset($conn->queries[0]) && str_contains($conn->queries[0]['sql'], 'FROM hollywool_kit_recipe WHERE recipe_key = :key LIMIT 1 FOR UPDATE'),
        'recipe row is locked with FOR UPDATE before anything is written',
    );
    $check(\count($conn->statements) === 2, 'needle add writes exactly role INSERT and revision UPDATE');
    $insert = $conn->statements[0]['sql'] ?? '';
    $p = $conn->statements[0]['params'] ?? [];
    $check(str_contains($insert, 'INSERT INTO hollywool_kit_recipe_role'), 'needle add inserts a role');
    $check(
        str_contains($insert, ':kind, 1, :sort'),
        'role INSERT writes optional = 1 (never part of the base kit price)',
    );
    $check($p['role'] === 'needles' && $p['kind'] === 'needle', 'role INSERT carries key and kind');
    $check(($p['qty'] ?? 0) === 2, 'role INSERT carries quantity');
    $check(($p['mm'] ?? null) === 4.5 && ($p['len'] ?? null) === 80, 'role INSERT carries needle mm and length');
    $check(($p['sort'] ?? -1) === 4, 'role sort is max(sort) + 1');
    $check(($p['recipe'] ?? '') === $pubId, 'role INSERT targets the locked recipe');
    $check(
        isset($conn->statements[1]) && str_contains($conn->statements[1]['sql'], 'UPDATE hollywool_kit_recipe SET revision = revision + 1'),
        'role add bumps the recipe revision like add-option',
    );

    // Success marker with default quantity: no needle columns, quantity 1.
    $conn = new Connection();
    $conn->recipes = [$pubKey => ['id' => $pubId]];
    $res = $run($conn, ['recipe' => $pubKey, 'role' => 'markers', 'kind' => 'marker'], []);
    $check($res['status'] === Command::SUCCESS, 'marker role is added');
    $check($res['lines'] === ['role added'], 'marker success output');
    $p = $conn->statements[0]['params'] ?? [];
    $check($p['kind'] === 'marker', 'marker INSERT carries kind');
    $check(($p['qty'] ?? 0) === 1, 'marker defaults to quantity 1');
    $check(\array_key_exists('mm', $p) && $p['mm'] === null && \array_key_exists('len', $p) && $p['len'] === null, 'marker INSERT leaves needle columns NULL');
    $check(\count($conn->statements) === 2, 'marker add writes exactly role INSERT and revision UPDATE');

    // role_exists: refused, nothing written.
    $conn = new Connection();
    $conn->recipes = [$pubKey => ['id' => $pubId]];
    $conn->rolesByRecipe = [$pubId => ['needles' => true]];
    $res = $run($conn, ['recipe' => $pubKey, 'role' => 'needles', 'kind' => 'needle'], ['needle-mm' => '5']);
    $check($res['status'] === Command::FAILURE, 'existing role is refused');
    $check($res['lines'] === ['<error>role_exists</error>'], 'role_exists error code');
    $check($conn->statements === [], 'role_exists writes nothing');

    // yarn kind: refused before any query.
    $conn = new Connection();
    $conn->recipes = [$pubKey => ['id' => $pubId]];
    $res = $run($conn, ['recipe' => $pubKey, 'role' => 'yarn2', 'kind' => 'yarn'], []);
    $check($res['status'] === Command::INVALID, 'yarn kind is refused');
    $check($res['lines'] === ['<error>invalid_kind</error>'], 'invalid_kind error code');
    $check($conn->transactionalCalls === 0 && $conn->statements === [], 'yarn refusal touches no transaction and writes nothing');

    // needle without --needle-mm.
    $conn = new Connection();
    $conn->recipes = [$pubKey => ['id' => $pubId]];
    $res = $run($conn, ['recipe' => $pubKey, 'role' => 'needles', 'kind' => 'needle'], []);
    $check($res['status'] === Command::INVALID, 'needle without --needle-mm is refused');
    $check($res['lines'] === ['<error>invalid_needle_mm</error>'], 'invalid_needle_mm error code');
    $check($conn->transactionalCalls === 0 && $conn->statements === [], 'missing needle-mm writes nothing');

    // marker with --needle-mm.
    $conn = new Connection();
    $conn->recipes = [$pubKey => ['id' => $pubId]];
    $res = $run($conn, ['recipe' => $pubKey, 'role' => 'markers', 'kind' => 'marker'], ['needle-mm' => '4']);
    $check($res['status'] === Command::INVALID, 'marker with --needle-mm is refused');
    $check($res['lines'] === ['<error>invalid_needle_option</error>'], 'invalid_needle_option error code');
    $check($conn->transactionalCalls === 0 && $conn->statements === [], 'needle option on marker writes nothing');

    // marker with --needle-length.
    $conn = new Connection();
    $conn->recipes = [$pubKey => ['id' => $pubId]];
    $res = $run($conn, ['recipe' => $pubKey, 'role' => 'markers', 'kind' => 'marker'], ['needle-length' => '40']);
    $check($res['status'] === Command::INVALID, 'marker with --needle-length is refused');

    // unknown recipe.
    $conn = new Connection();
    $res = $run($conn, ['recipe' => 'no-such-recipe:S', 'role' => 'needles', 'kind' => 'needle'], ['needle-mm' => '5']);
    $check($res['status'] === Command::FAILURE, 'unknown recipe is refused');
    $check($res['lines'] === ['<error>recipe_not_found</error>'], 'recipe_not_found error code');
    $check($conn->statements === [], 'unknown recipe writes nothing');

    // quantity below 1.
    $conn = new Connection();
    $conn->recipes = [$pubKey => ['id' => $pubId]];
    $res = $run($conn, ['recipe' => $pubKey, 'role' => 'needles', 'kind' => 'needle'], ['needle-mm' => '5', 'quantity' => '0']);
    $check($res['status'] === Command::INVALID, 'quantity 0 is refused');
    $check($conn->transactionalCalls === 0, 'quantity 0 starts no transaction');

    // role key outside ^[a-z0-9_]{1,64}$.
    $conn = new Connection();
    $conn->recipes = [$pubKey => ['id' => $pubId]];
    // Review 10.12: values the page or the columns cannot keep are refused before the transaction.
    foreach ([
        [['role' => '42', 'kind' => 'marker'], [], 'invalid_role', 'numeric role key'],
        [['role' => "markers\n", 'kind' => 'marker'], [], 'invalid_role', 'role key with a trailing newline'],
        [['role' => 'needles', 'kind' => 'needle'], ['needle-mm' => '5', 'quantity' => '100'], 'invalid_quantity', 'quantity above 99'],
        [['role' => 'needles', 'kind' => 'needle'], ['needle-mm' => '0.001'], 'invalid_needle_mm', 'needle 0.001 mm'],
        [['role' => 'needles', 'kind' => 'needle'], ['needle-mm' => '1e309'], 'invalid_needle_mm', 'infinite needle size'],
        [['role' => 'needles', 'kind' => 'needle'], ['needle-mm' => '4.33'], 'invalid_needle_mm', 'needle size off the 0.05 grid'],
        [['role' => 'needles', 'kind' => 'needle'], ['needle-mm' => '5', 'needle-length' => '65536'], 'invalid_needle_length', 'needle length 65536 cm'],
    ] as [$args, $opts, $code, $label]) {
        $res = $run($conn, ['recipe' => $pubKey] + $args, $opts);
        $check($res['lines'] === ['<error>' . $code . '</error>'], $label . ' refused with ' . $code);
    }

    $res = $run($conn, ['recipe' => $pubKey, 'role' => 'Bad-Role', 'kind' => 'marker'], []);
    $check($res['status'] === Command::INVALID, 'invalid role key is refused');
    $check($res['lines'] === ['<error>invalid_role</error>'], 'invalid_role error code');

    if ($failures !== []) {
        fwrite(STDERR, \count($failures) . " провал(ов)\n");
        exit(1);
    }
    echo "OK\n";
}
