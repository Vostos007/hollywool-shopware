<?php declare(strict_types=1);

/**
 * Self-test for hollywool:kit:list: read-only listing of kit recipes with an optional
 * exact pattern_key filter. One SELECT (no writes, no transaction, no FOR UPDATE),
 * typed JSON output, a human table with the same columns, empty result = success with
 * count 0, and the empty --pattern-key refusal.
 */

namespace Doctrine\DBAL {
    if (!class_exists(Connection::class)) {
        class Connection
        {
            /** @var list<array<string, mixed>> */
            public array $rows = [];
            /** @var list<array{sql: string, params: array<string, mixed>}> */
            public array $queries = [];
            /** @var list<array{sql: string, params: array<string, mixed>}> */
            public array $statements = [];
            public int $transactionalCalls = 0;

            /**
             * @param array<string, mixed> $params
             * @return list<array<string, mixed>>
             */
            public function fetchAllAssociative(string $sql, array $params = []): array
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];

                return $this->rows;
            }

            public function transactional(callable $func): mixed
            {
                ++$this->transactionalCalls;

                return $func($this);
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

namespace Symfony\Component\Console\Helper {
    use Symfony\Component\Console\Output\OutputInterface;

    if (!class_exists(Table::class)) {
        class Table
        {
            /** @var list<self> every table the command built (the test inspects them) */
            public static array $instances = [];
            /** @var list<string> */
            public array $headers = [];
            /** @var list<list<string>> */
            public array $rows = [];

            public function __construct(private readonly OutputInterface $output)
            {
                self::$instances[] = $this;
            }

            /** @param list<string> $headers */
            public function setHeaders(array $headers): self
            {
                $this->headers = $headers;

                return $this;
            }

            /** @param list<list<string>> $rows */
            public function setRows(array $rows): self
            {
                $this->rows = $rows;

                return $this;
            }

            public function render(): void {}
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
            public const OUTPUT_NORMAL = 1;
            public const OUTPUT_RAW = 2;

            public function writeln(string|iterable $messages, int $options = 0): void;
        }
    }
}

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\KnittingKits\Command\ListCommand;
    use Symfony\Component\Console\Command\Command;
    use Symfony\Component\Console\Helper\Table;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;

    $root = dirname(__DIR__, 3);
    $commandFile = $root . '/src/Command/ListCommand.php';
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

    /** @param array<string, mixed> $options */
    $run = static function (Connection $conn, array $options): array {
        $cmd = new ListCommand($conn);
        $ref = new \ReflectionMethod($cmd, 'execute');
        $in = new class($options) implements InputInterface {
            /** @param array<string, mixed> $options */
            public function __construct(private readonly array $options) {}
            public function getArgument(string $name): mixed
            {
                return null;
            }
            public function getOption(string $name): mixed
            {
                return $this->options[$name] ?? null;
            }
        };
        $lines = [];
        $modes = [];
        $out = new class($lines, $modes) implements OutputInterface {
            /** @param list<string> $lines @param list<int> $modes */
            public function __construct(public array &$lines, public array &$modes) {}
            public function writeln(string|iterable $messages, int $options = 0): void
            {
                $this->lines[] = (string) $messages;
                $this->modes[] = $options;
            }
        };
        Table::$instances = [];

        return [
            'status' => $ref->invoke($cmd, $in, $out),
            'lines' => $lines,
            'modes' => $modes,
            'table' => Table::$instances[0] ?? null,
        ];
    };

    /** Collapse SQL whitespace so the canonical query shape can be compared exactly. */
    $flat = static function (string $sql): string {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    };

    $baseSelect = 'SELECT r.recipe_key, r.pattern_key, r.size_key, r.active, r.revision,'
        . ' LOWER(HEX(r.pattern_product_id)) AS pattern_product_id,'
        . ' (SELECT COUNT(*) FROM hollywool_kit_recipe_role ro WHERE ro.recipe_id = r.id) AS role_count'
        . ' FROM hollywool_kit_recipe r';

    // String values for revision/role_count: the casts must turn them into real ints.
    $rows = [
        ['recipe_key' => 'sweater-01:S', 'pattern_key' => 'sweater-01', 'size_key' => 'S',
            'active' => 1, 'revision' => '3', 'pattern_product_id' => 'aabbccdd', 'role_count' => '2'],
        ['recipe_key' => 'свитер-02:M', 'pattern_key' => 'свитер/02', 'size_key' => 'M',
            'active' => 0, 'revision' => '1', 'pattern_product_id' => null, 'role_count' => '0'],
        ['recipe_key' => 'hat-03:OneSize', 'pattern_key' => null, 'size_key' => 'onesize',
            'active' => 1, 'revision' => '2', 'pattern_product_id' => '11223344', 'role_count' => '1'],
    ];

    // 1. No filter, table output: exactly one read-only SELECT with no WHERE, table + count line.
    $conn = new Connection();
    $conn->rows = $rows;
    $res = $run($conn, []);
    $check($res['status'] === Command::SUCCESS, 'listing succeeds');
    $check(\count($conn->queries) === 1, 'listing runs exactly one query');
    $sql = $flat($conn->queries[0]['sql'] ?? '');
    $check($sql === $baseSelect . ' ORDER BY r.pattern_key, r.size_key, r.recipe_key',
        'without a filter the SQL is the canonical SELECT with no WHERE');
    $check(($conn->queries[0]['params'] ?? 'x') === [], 'without a filter no params are sent');
    $check(!preg_match('/\b(UPDATE|INSERT|DELETE|REPLACE)\b/i', $sql) && !str_contains($sql, 'FOR UPDATE'),
        'the query is a pure read');
    $check($conn->statements === [] && $conn->transactionalCalls === 0,
        'listing calls no executeStatement and no transactional');
    $check($res['table'] !== null, 'table mode renders a table');
    $table = $res['table'];
    if ($table !== null) {
        $check($table->headers === ['recipe_key', 'pattern_key', 'size_key', 'active', 'revision', 'pattern_product_id', 'role_count'],
            'table columns are the same as the JSON keys');
        $check($table->rows === [
            ['sweater-01:S', 'sweater-01', 'S', 'yes', '3', 'aabbccdd', '2'],
            ['свитер-02:M', 'свитер/02', 'M', 'no', '1', '', '0'],
            ['hat-03:OneSize', '', 'onesize', 'yes', '2', '11223344', '1'],
        ], 'table rows carry the fields, null renders as an empty cell');
    }
    $check($res['lines'] === ['3 recipe(s)'], 'table mode ends with the count line');

    // 2. Filter: exact WHERE with the :pk placeholder, value only as a parameter.
    $conn = new Connection();
    $conn->rows = [$rows[0]];
    $res = $run($conn, ['pattern-key' => 'sweater-01']);
    $check($res['status'] === Command::SUCCESS, 'filtered listing succeeds');
    $sql = $flat($conn->queries[0]['sql'] ?? '');
    $check($sql === $baseSelect . ' WHERE r.pattern_key = :pk ORDER BY r.pattern_key, r.size_key, r.recipe_key',
        'the filter is the canonical WHERE r.pattern_key = :pk');
    $check(($conn->queries[0]['params'] ?? 'x') === ['pk' => 'sweater-01'],
        'the filter value travels as the :pk parameter, never concatenated');
    $check($res['lines'] === ['1 recipe(s)'], 'filtered table mode counts the returned rows');
    $check($conn->statements === [] && $conn->transactionalCalls === 0, 'filtered listing writes nothing');

    // 3. JSON without filter: one line, null pattern_key, count, typed recipes, unescaped output.
    $conn = new Connection();
    $conn->rows = $rows;
    $res = $run($conn, ['json' => true]);
    $check($res['status'] === Command::SUCCESS, 'json listing succeeds');
    $check(\count($res['lines']) === 1, 'json mode prints exactly one line');
    $check((($res['modes'][0] ?? 0) & OutputInterface::OUTPUT_RAW) === OutputInterface::OUTPUT_RAW, 'json line is written raw, not through the console formatter');
    $check($res['table'] === null, 'json mode renders no table');
    $json = json_decode($res['lines'][0] ?? '', true);
    $check(\is_array($json), 'json output is valid JSON');
    $check(\is_array($json) && \array_key_exists('pattern_key', $json) && $json['pattern_key'] === null, 'json pattern_key is null without a filter');
    $check(\is_array($json) && ($json['count'] ?? 'x') === 3, 'json count is the number of rows');
    if (\is_array($json)) {
        $r0 = $json['recipes'][0] ?? null;
        $r1 = $json['recipes'][1] ?? null;
        $r2 = $json['recipes'][2] ?? null;
        $check($r0 === [
            'recipe_key' => 'sweater-01:S', 'pattern_key' => 'sweater-01', 'size_key' => 'S',
            'active' => true, 'revision' => 3, 'pattern_product_id' => 'aabbccdd', 'role_count' => 2,
        ], 'json types: active bool, revision and role_count int, keys string');
        $check(\is_array($r1) && $r1['active'] === false && $r1['revision'] === 1 && $r1['role_count'] === 0,
            'an inactive row keeps the same json types');
        $check(\is_array($r1) && $r1['pattern_product_id'] === null && \is_array($r2) && $r2['pattern_key'] === null,
            'null columns stay null in json');
        $check(str_contains($res['lines'][0], 'свитер-02:M') && str_contains($res['lines'][0], 'свитер/02')
            && !str_contains($res['lines'][0], '\\'), 'json keeps unicode and slashes unescaped');
    }
    $check($conn->statements === [] && $conn->transactionalCalls === 0, 'json listing writes nothing');

    // 4. JSON with filter: the filter is echoed and still the :pk parameter.
    $conn = new Connection();
    $conn->rows = [$rows[0]];
    $res = $run($conn, ['json' => true, 'pattern-key' => 'sweater-01']);
    $json = json_decode($res['lines'][0] ?? '', true);
    $check(\is_array($json) && ($json['pattern_key'] ?? 'x') === 'sweater-01', 'json echoes the filter as pattern_key');
    $check(\is_array($json) && ($json['count'] ?? 'x') === 1, 'json counts the filtered rows');
    $check(($conn->queries[0]['params'] ?? 'x') === ['pk' => 'sweater-01'], 'json filter travels as :pk too');

    // 5. Empty result: success with count 0, in both output forms.
    $conn = new Connection();
    $conn->rows = [];
    $res = $run($conn, ['json' => true]);
    $json = json_decode($res['lines'][0] ?? '', true);
    $check($res['status'] === Command::SUCCESS, 'an empty result is not an error');
    $check(\is_array($json) && ($json['count'] ?? 'x') === 0 && ($json['recipes'] ?? 'x') === [],
        'an empty json result is count 0 with an empty list');

    $conn = new Connection();
    $conn->rows = [];
    $res = $run($conn, ['pattern-key' => 'no-such-pattern']);
    $check($res['status'] === Command::SUCCESS, 'an empty filtered result is not an error either');
    $check($res['lines'] === ['0 recipe(s)'], 'an empty filtered result prints 0 recipe(s)');
    $check($res['table'] !== null && $res['table']->rows === [], 'an empty filtered result renders an empty table');

    // 6. Empty --pattern-key: FAILURE, no database access at all.
    $conn = new Connection();
    $conn->rows = $rows;
    $res = $run($conn, ['pattern-key' => '']);
    $check($res['status'] === Command::FAILURE, 'an empty --pattern-key is a failure');
    $check($res['lines'] === ['<error>empty_pattern_key</error>'], 'empty_pattern_key error code');
    $check($conn->queries === [], 'an empty --pattern-key never reaches the database');

    if ($failures !== []) {
        fwrite(STDERR, \count($failures) . " провал(ов)\n");
        exit(1);
    }
    echo "OK\n";
}
