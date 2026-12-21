<?php declare(strict_types=1);

/**
 * Self-test for hollywool:kit:refresh-shades input guards: a given but empty or malformed
 * --pattern-key is refused before the refresher runs, so it can never widen --apply to
 * every recipe; a valid key and no key reach the refresher unchanged. --verify-colours
 * is a read-only re-measurement: it must be a positive number, must not combine with
 * --apply, and prints the verification report instead of refreshing.
 */

namespace Hollywool\KnittingKits\Kit {
    if (!class_exists(KitShadeRefresher::class)) {
        final class KitShadeRefresher
        {
            /** @var list<array{apply: bool, patternKey: ?string}> */
            public array $calls = [];

            /** @var list<int> */
            public array $verifyCalls = [];

            /** @return array{items: list<array<string, mixed>>, errors: list<array<string, mixed>>, stats: array<string, int>} */
            public function refresh(bool $apply = false, ?string $patternKey = null): array
            {
                $this->calls[] = ['apply' => $apply, 'patternKey' => $patternKey];

                return ['items' => [], 'errors' => [], 'stats' => ['recipes' => 1, 'role_source_mismatch' => 1]];
            }

            /** @return array{rows: list<array<string, mixed>>, summary: array<string, mixed>} */
            public function verifyColours(int $limit): array
            {
                $this->verifyCalls[] = $limit;

                return [
                    'rows' => [['id' => 'abc', 'saved' => [0.5, 0.0, 0.0], 'measured' => [0.5, 0.0, 0.0], 'delta_ok' => 0.0, 'path' => 'chroma', 'confidence' => 'high', 'needs_review' => false, 'reason' => null]],
                    'summary' => ['count' => 1, 'with_delta' => 1, 'median_delta_ok' => 0.0, 'max_delta_ok' => 0.0, 'needs_review' => 0],
                ];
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
            public function getOption(string $name): mixed;
        }
    }
    if (!class_exists(InputOption::class)) {
        class InputOption
        {
            public const VALUE_NONE = 1;
            public const VALUE_REQUIRED = 2;
        }
    }
}

namespace Symfony\Component\Console\Output {
    if (!interface_exists(OutputInterface::class)) {
        interface OutputInterface
        {
            public const OUTPUT_RAW = 2;
            public function writeln(string $messages, int $options = 0): void;
        }
    }
}

namespace {
    use Hollywool\KnittingKits\Command\RefreshShadesCommand;
    use Hollywool\KnittingKits\Kit\KitShadeRefresher;
    use Symfony\Component\Console\Command\Command;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;

    require_once dirname(__DIR__, 3) . '/src/Command/RefreshShadesCommand.php';

    $failures = [];
    $check = static function (bool $cond, string $msg) use (&$failures): void {
        if (!$cond) {
            $failures[] = $msg;
            fwrite(STDERR, "FAIL: $msg\n");
        }
    };

    /** @param array<string, mixed> $options */
    $run = static function (array $options): array {
        $refresher = new KitShadeRefresher();
        $cmd = new RefreshShadesCommand($refresher);
        $in = new class($options) implements InputInterface {
            /** @param array<string, mixed> $options */
            public function __construct(private readonly array $options) {}
            public function getOption(string $name): mixed
            {
                return $this->options[$name] ?? null;
            }
        };
        $out = new class implements OutputInterface {
            /** @var list<string> */
            public array $lines = [];
            public function writeln(string $messages, int $options = 0): void
            {
                $this->lines[] = $messages;
            }
        };
        $status = (new \ReflectionMethod($cmd, 'execute'))->invoke($cmd, $in, $out);

        return ['status' => $status, 'calls' => $refresher->calls, 'verifyCalls' => $refresher->verifyCalls, 'lines' => $out->lines];
    };

    foreach (['', 'Bad Key', "sweater\n", '-sweater', str_repeat('a', 65)] as $bad) {
        $r = $run(['apply' => true, 'pattern-key' => $bad]);
        $label = json_encode($bad);
        $check($r['status'] === Command::INVALID, "pattern key $label is refused");
        $check($r['calls'] === [], "pattern key $label never reaches the refresher");
    }

    $ok = $run(['apply' => true, 'pattern-key' => 'semiprecious']);
    $check($ok['status'] === Command::SUCCESS, 'a valid pattern key runs');
    $check($ok['calls'] === [['apply' => true, 'patternKey' => 'semiprecious']], 'a valid key is passed unchanged with --apply');
    // PR #2423: the stats line carries every counter, including the new
    // role_source_mismatch (roles left untouched because they diverged from the draft).
    $okLines = implode("\n", $ok['lines']);
    $check(str_contains($okLines, 'role_source_mismatch=1'), 'the stats line shows the role_source_mismatch counter');

    $all = $run([]);
    $check($all['status'] === Command::SUCCESS, 'no pattern key runs');
    $check($all['calls'] === [['apply' => false, 'patternKey' => null]], 'no options means a dry run over all recipes');

    // --verify-colours: read-only re-measurement instead of a refresh.
    $verify = $run(['verify-colours' => '3']);
    $check($verify['status'] === Command::SUCCESS, 'verify-colours runs');
    $check($verify['calls'] === [] && ($verify['verifyCalls'] ?? null) === [3], 'verify-colours calls verifyColours(3) and never refreshes');
    $verifyJson = implode("\n", $verify['lines']);
    $decoded = json_decode($verifyJson, true);
    $check(\is_array($decoded) && isset($decoded['rows'][0]['delta_ok']), 'verify-colours prints the JSON verification report');

    foreach (['0', '-1', 'abc', '2.5', ''] as $badN) {
        $r = $run(['verify-colours' => $badN]);
        $label = json_encode($badN);
        $check($r['status'] === Command::INVALID, "verify-colours $label is refused");
        $check(($r['verifyCalls'] ?? []) === [], "verify-colours $label never reaches the refresher");
    }

    $rApply = $run(['verify-colours' => '5', 'apply' => true]);
    $check($rApply['status'] === Command::INVALID, 'verify-colours with --apply is refused');
    $check(in_array('<error>verify_colours_is_read_only</error>', $rApply['lines'], true), 'the refusal names the read-only guard');
    $check(($rApply['verifyCalls'] ?? []) === [], 'a refused combination never reaches the refresher');

    if ($failures !== []) {
        exit(1);
    }
    echo "OK\n";
}
