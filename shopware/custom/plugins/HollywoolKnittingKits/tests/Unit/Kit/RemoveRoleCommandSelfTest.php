<?php declare(strict_types=1);
/**
 * Self-test for hollywool:kit:remove-role, the rollback of add-role: only an optional
 * needle/marker/other role goes, with its variants (cascade), and the revision is bumped;
 * yarn and required roles, unknown roles and recipes change nothing.
 */
namespace Doctrine\DBAL {
    if (!class_exists(Connection::class)) {
        class Connection
        {
            /** @var array<string, array{id: string}> */
            public array $recipes = [];
            /** @var array<string, array{id: string, kind: string, optional: int}> "recipeId|role" => role */
            public array $roles = [];
            /** @var list<array{sql: string, params: array<string, mixed>}> */
            public array $statements = [];
            public int $transactionalCalls = 0;
            /** @var list<string> */
            public array $fetches = [];
            public function transactional(callable $func): mixed
            {
                ++$this->transactionalCalls;
                return $func($this);
            }
            /** @param array<string, mixed> $params @return array<string, mixed>|false */
            public function fetchAssociative(string $sql, array $params = []): array|false
            {
                $this->fetches[] = $sql;
                if (str_contains($sql, 'FROM hollywool_kit_recipe_role')) {
                    return $this->roles[($params['recipeId'] ?? '') . '|' . ($params['role'] ?? '')] ?? false;
                }
                return $this->recipes[(string) ($params['key'] ?? '')] ?? false;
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
    use Hollywool\KnittingKits\Command\RemoveRoleCommand;
    use Symfony\Component\Console\Command\Command;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;
    $root = dirname(__DIR__, 3);
    require_once $root . '/src/Command/RemoveRoleCommand.php';
    $failures = [];
    $check = static function (bool $cond, string $msg) use (&$failures): void {
        if (!$cond) {
            $failures[] = $msg;
            fwrite(STDERR, "ПРОВАЛ: $msg\n");
        }
    };
    /** @param array<string, mixed> $args @param array<string, mixed> $options */
    $run = static function (Connection $conn, array $args, array $options): array {
        $cmd = new RemoveRoleCommand($conn);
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

    $fresh = static function (): Connection {
        $c = new Connection();
        $c->recipes['kit:M'] = ['id' => 'r1'];
        $c->roles['r1|needle_main'] = ['id' => 'n1', 'kind' => 'needle', 'optional' => 1];
        $c->roles['r1|markers'] = ['id' => 'm1', 'kind' => 'marker', 'optional' => 1];
        $c->roles['r1|main'] = ['id' => 'y1', 'kind' => 'yarn', 'optional' => 0];
        $c->roles['r1|needle_req'] = ['id' => 'n2', 'kind' => 'needle', 'optional' => 0];
        // An optional yarn role: only the kind check stops it, not the optional flag.
        $c->roles['r1|contrast_1'] = ['id' => 'y2', 'kind' => 'yarn', 'optional' => 1];
        return $c;
    };

    $conn = $fresh();
    $res = $run($conn, ['recipe' => 'kit:M', 'role' => 'needle_main'], []);
    $check($res['status'] === Command::SUCCESS, 'optional needle role removed');
    $check(count($conn->statements) === 2 && str_contains($conn->statements[0]['sql'], 'DELETE FROM hollywool_kit_recipe_role')
        && $conn->statements[0]['params']['id'] === 'n1', 'delete hits exactly that role');
    $check(str_contains($conn->statements[1]['sql'], 'revision = revision + 1'), 'revision bumped');
    $check($conn->transactionalCalls === 1, 'one transaction');
    $check(isset($conn->fetches[0]) && str_contains($conn->fetches[0], 'FROM hollywool_kit_recipe ')
        && preg_match('/\\bFOR UPDATE\\b/', $conn->fetches[0]) === 1, 'recipe row locked FOR UPDATE before the delete');

    $conn = $fresh();
    $check($run($conn, ['recipe' => 'kit:M', 'role' => 'markers'], [])['status'] === Command::SUCCESS, 'marker role removed');

    foreach ([
        ['main', 'role_not_removable', 'yarn role is never removed'],
        ['contrast_1', 'role_not_removable', 'optional yarn role is never removed'],
        ['needle_req', 'role_not_removable', 'required role is never removed'],
        ['ghost', 'role_not_found', 'unknown role'],
    ] as [$role, $code, $label]) {
        $conn = $fresh();
        $res = $run($conn, ['recipe' => 'kit:M', 'role' => $role], []);
        $check($res['status'] === Command::FAILURE && $res['lines'] === ['<error>' . $code . '</error>'] && $conn->statements === [], $label);
    }
    $conn = $fresh();
    $res = $run($conn, ['recipe' => 'nope:M', 'role' => 'markers'], []);
    $check($res['lines'] === ['<error>recipe_not_found</error>'] && $conn->statements === [], 'unknown recipe changes nothing');
    $conn = $fresh();
    $res = $run($conn, ['recipe' => 'kit:M', 'role' => '42'], []);
    $check($res['status'] === Command::INVALID && $conn->transactionalCalls === 0, 'bad role key refused before the transaction');

    if ($failures !== []) {
        exit(1);
    }
    echo "OK\n";
}
