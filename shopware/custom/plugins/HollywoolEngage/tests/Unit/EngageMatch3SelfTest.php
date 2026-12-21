<?php declare(strict_types=1);

/**
 * Engage match three self-test (order S8-A): pure board math, rules, scoring,
 * session service wiring, registry, snippets and config defaults, on stubs.
 * Framework classes come from FrameworkStubs.php plus CalendarStubs.php.
 *
 * M1. generate(): 64 kinds from 1 to 6; no ready runs; same seed gives same
 *     board and state; different seeds give different boards.
 * M2. Neighbours: swap of cells one apart (even when it would form a run),
 *     diagonal, row wrap and out of bounds all give null and leave board intact.
 * M3. Move without a run gives null and leaves the board intact; two equal
 *     adjacent tiles do not count as a run.
 * M4. Valid move on a hand-built board: three tiles clear, gravity preserves
 *     column order, units 3, cascades 1.
 * M5. Cascade on a hand-built board: second run appears after fall, cascades 2,
 *     units 3 + 3 * 2 = 9.
 * M6. Run of four and intersection of two runs count unique tiles without repeats.
 * M7. Refill from top: column order left to right and top to bottom inside a
 *     column match exact expected kinds and final state from a known state.
 * M8. Match3Rules: config clamps, MinUnits > TargetUnits clamped to TargetUnits,
 *     minSeconds 5, deal() uses random closure seed, page() is match3.
 * M9. judge(): non-list journal, > 500 moves, 2 or 4 ints per move, index 64 or
 *     -1, negative time give null; mixed valid and invalid moves give expected
 *     moves, valid, units, cascades, best.
 * M10. Points: units < MinUnits gives 0; TargetUnits gives PointsBest; half gives
 *      rounded half; PointsBest 0 gives 0.
 * M11. Service: match3 session passes start and finish with connection double,
 *      port called once with game_match3 and game:<hex id>; match3 session is
 *      refused on pairs finish route.
 * M12. Registry: get('match3') finds the rule, withPages() includes it, title
 *      key is present in all four locales, config.xml carries the four fields
 *      with defaults() starting values.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageMatch3SelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\Game\Match3Engine;
use Hollywool\Engage\Service\Game\Match3Rules;
use Hollywool\Engage\Service\Game\PairsGame;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\GameSessionService;
use Hollywool\Engage\Service\ProfileStore;

ini_set('display_errors', 'stderr');
date_default_timezone_set('UTC');

require __DIR__ . '/FrameworkStubs.php';
require __DIR__ . '/CalendarStubs.php';

$plugin = dirname(__DIR__, 2);
$src = $plugin . '/src';

foreach ([
    'Award/AwardCall.php',
    'Award/AwardPort.php',
    'Service/EngageConfig.php',
    'Service/GameResult.php',
    'Service/GameRules.php',
    'Service/Game/ReadyCheck.php',
    'Service/GameRulesRegistry.php',
    'Service/Game/Match3Engine.php',
    'Service/Game/Match3Rules.php',
    'Service/Game/PairsGame.php',
    'Service/GameSessionRefused.php',
    'Service/GameSessionService.php',
    'Service/PairsRules.php',
    'Service/ProfileStore.php',
] as $file) {
    require $src . '/' . $file;
}

$GLOBALS['hw_failures'] = [];

function check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    $GLOBALS['hw_failures'][] = $message;
    fwrite(STDERR, "ПРОВАЛ: $message\n");
}

function report(int $checks): void
{
    if ($GLOBALS['hw_failures'] !== []) {
        fwrite(STDERR, \count($GLOBALS['hw_failures']) . " провал(ов)\n");
        exit(1);
    }
    echo "OK ($checks checks)\n";
}

$checks = 0;

// --- Doubles -------------------------------------------------------------------------

final class Match3ConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
{
    public function __construct(private readonly array $values = [])
    {
        parent::__construct($values);
    }

    public function getString(string $key, ?string $salesChannelId): string
    {
        return (string) ($this->values[$salesChannelId][$key] ?? $this->values['global'][$key] ?? '');
    }

    public function getInt(string $key, ?string $salesChannelId): int
    {
        return (int) ($this->values[$salesChannelId][$key] ?? $this->values['global'][$key] ?? 0);
    }
}

final class Match3PortDouble implements AwardPort
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];
    public bool $answer = true;

    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, \Shopware\Core\Framework\Context $context, array $payload = []): bool
    {
        $this->calls[] = [
            'customer' => $customerId,
            'action' => $actionKey,
            'reference' => $referenceId,
            'points' => $points,
            'channel' => $salesChannelId,
            'payload' => $payload,
        ];

        return $this->answer;
    }
}

final class Match3ConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];

    public function __construct()
    {
    }

    public function transactional(\Closure $closure): mixed
    {
        $backup = $this->rows;
        try {
            return $closure($this);
        } catch (\Throwable $error) {
            $this->rows = $backup;
            throw $error;
        }
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        if (str_starts_with($sql, 'INSERT INTO `engage_game_session`')) {
            $hash = (string) $params['h'];
            if (isset($this->rows[$hash])) {
                return 0;
            }
            $this->rows[$hash] = [
                'id' => (string) $params['id'],
                'customer_id' => (string) $params['c'],
                'sales_channel_id' => (string) $params['s'],
                'game_type' => (string) $params['g'],
                'deal' => (string) $params['deal'],
                'started_at' => (string) $params['started'],
                'expires_at' => (string) $params['expires'],
                'accepted_at' => null,
                'result_points' => 0,
                'result_moves' => 0,
            ];

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_game_session`')) {
            foreach ($this->rows as $hash => $candidate) {
                if ($candidate['id'] !== (string) $params['id']) {
                    continue;
                }
                if ($candidate['accepted_at'] !== null && str_contains($sql, '`accepted_at` IS NULL')) {
                    return 0;
                }
                $this->rows[$hash]['accepted_at'] = (string) $params['n'];
                $this->rows[$hash]['result_points'] = (int) $params['p'];
                $this->rows[$hash]['result_moves'] = (int) $params['m'];

                return 1;
            }

            return 0;
        }

        return 1;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM `engage_profile`')) {
            return ['customer_id' => (string) ($params['c'] ?? '')];
        }
        if (str_contains($query, 'FROM `engage_game_session`')) {
            $row = $this->rows[(string) ($params['h'] ?? '')] ?? false;
            if ($row !== false && str_contains($query, '`customer_id` = :c')
                && (string) ($row['customer_id'] ?? '') !== (string) ($params['c'] ?? '')) {
                return false;
            }

            return $row;
        }

        return false;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'COUNT(*)')) {
            $count = 0;
            foreach ($this->rows as $row) {
                if ($row['customer_id'] !== (string) $params['c']) {
                    continue;
                }
                if (str_contains($query, '`game_type` = :g') && $row['game_type'] !== (string) $params['g']) {
                    continue;
                }
                if (str_contains($query, '`started_at` >= :since') && (string) $row['started_at'] < (string) $params['since']) {
                    continue;
                }
                $count++;
            }

            return (string) $count;
        }

        return false;
    }
}

// --- Helpers -------------------------------------------------------------------------

/** Neutral 8x8 board with zero matches: (row * 2 + col) % 6 + 1. */
$neutralBoard = static function (): array {
    $board = [];
    for ($r = 0; $r < 8; $r++) {
        for ($c = 0; $c < 8; $c++) {
            $board[] = (($r * 2 + $c) % 6) + 1;
        }
    }

    return $board;
};

/** Finds valid adjacent swaps on the current board, advancing state as moves happen. */
$findValidMoves = static function (int $seed, int $limit): array {
    $gen = Match3Engine::generate($seed);
    $board = $gen['board'];
    $state = $gen['state'];
    $found = [];
    while (\count($found) < $limit) {
        $picked = null;
        for ($r = 0; $r < 8 && $picked === null; $r++) {
            for ($c = 0; $c < 8 && $picked === null; $c++) {
                $idx = $r * 8 + $c;
                if ($c + 1 < 8) {
                    $try = Match3Engine::play($board, $state, $idx, $idx + 1);
                    if ($try !== null) {
                        $picked = [$idx, $idx + 1, $try];
                        break;
                    }
                }
                if ($r + 1 < 8) {
                    $try = Match3Engine::play($board, $state, $idx, $idx + 8);
                    if ($try !== null) {
                        $picked = [$idx, $idx + 8, $try];
                        break;
                    }
                }
            }
        }
        if ($picked === null) {
            break;
        }
        $found[] = $picked;
        $board = $picked[2]['board'];
        $state = $picked[2]['state'];
    }

    return $found;
};

$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);

$makeConfig = static function (array $overrides = []) use ($channel): EngageConfig {
    $values = array_merge([
        'HollywoolEngage.config.club' => true,
        'HollywoolEngage.config.games' => true,
        'HollywoolEngage.config.awarding' => true,
        'HollywoolEngage.config.gamesSessionTtlSeconds' => 300,
        'HollywoolEngage.config.gamesSessionsPerHour' => 10,
        'HollywoolEngage.config.gamesSessionsPerDay' => 10,
        'HollywoolEngage.config.gamesMatch3DurationSeconds' => 60,
        'HollywoolEngage.config.gamesMatch3TargetUnits' => 40,
        'HollywoolEngage.config.gamesMatch3MinUnits' => 8,
        'HollywoolEngage.config.gamesMatch3PointsBest' => 50,
    ], $overrides);

    return new EngageConfig(new Match3ConfigDouble([$channel => $values]));
};

$utc = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

// --- M1: generate() ------------------------------------------------------------------

$g1a = Match3Engine::generate(1);
$g1b = Match3Engine::generate(1);
$g2 = Match3Engine::generate(2);
$g3 = Match3Engine::generate(99999);
$m1kindsOk = \count($g1a['board']) === 64;
foreach ($g1a['board'] as $tile) {
    if (!\is_int($tile) || $tile < 1 || $tile > 6) {
        $m1kindsOk = false;
    }
}
check($m1kindsOk, 'M1: generate() returns 64 integers from 1 to 6');
check(Match3Engine::findMatches($g1a['board']) === [], 'M1: generated board for seed 1 has no ready runs');
check(Match3Engine::findMatches($g2['board']) === [], 'M1: generated board for seed 2 has no ready runs');
check(Match3Engine::findMatches($g3['board']) === [], 'M1: generated board for seed 99999 has no ready runs');
check($g1a === $g1b, 'M1: same seed produces identical board and state');
check($g1a['board'] !== $g2['board'] && $g2['board'] !== $g3['board'], 'M1: different seeds produce different boards');
$checks++;

// --- M2: adjacency check -------------------------------------------------------------

// Row 0: [1, 2, 3, 1, 1, 4, 5, 6] so swapping (0, 2) would form [3, 2, 1, 1, 1, ...]
// if adjacency were skipped.
$m2Board = $neutralBoard();
$m2Board[0] = 1;
$m2Board[1] = 2;
$m2Board[2] = 3;
$m2Board[3] = 1;
$m2Board[4] = 1;
$m2Board[5] = 4;
$m2Board[6] = 5;
$m2Board[7] = 6;
// Also make (7, 8) row wrap form a run if adjacency were skipped: col 0 row 1 gets 6,
// col 1 row 1 gets 6, col 2 row 1 gets 2 -> swapping 7 (6) and 8 (2) makes [6,6,6] at row 1 if wrapped?
// Better: set row 1 cols 0,1,2 to [2, 6, 6], cell 7 is 6 -> swapping 7 and 8 makes row 1 start [6, 6, 6].
$m2Board[8] = 2;
$m2Board[9] = 6;
$m2Board[10] = 6;
$m2Board[11] = 5;
$m2Board[12] = 2;
$m2Board[17] = 3;
$m2Copy = $m2Board;
check(Match3Engine::findMatches($m2Board) === [], 'M2: hand-built board starts with no runs');
check(Match3Engine::play($m2Board, 12345, 0, 2) === null, 'M2: swap of cells one apart gives null even when it would form a run');
check(Match3Engine::play($m2Board, 12345, 7, 8) === null, 'M2: swap across row wrap (7, 8) gives null');
check(Match3Engine::play($m2Board, 12345, 0, 9) === null, 'M2: diagonal swap gives null');
check(Match3Engine::play($m2Board, 12345, 0, 0) === null, 'M2: same cell swap gives null');
check(Match3Engine::play($m2Board, 12345, -1, 0) === null, 'M2: negative index gives null');
check(Match3Engine::play($m2Board, 12345, 63, 64) === null, 'M2: index 64 gives null');
check($m2Board === $m2Copy, 'M2: rejected moves leave the board intact');
$checks++;

// --- M3: move without a run ----------------------------------------------------------

// Row 0 starts [1, 2, 1, 4, 5, 6, 1, 2]: swapping (0, 1) puts two 1s next to each other
// [2, 1, 1, 4, ...] with no run of 3. This also catches a broken run length of 2.
$m3Board = $neutralBoard();
$m3Board[0] = 1;
$m3Board[1] = 2;
$m3Board[2] = 1;
$m3Board[3] = 4;
$m3Copy = $m3Board;
check(Match3Engine::findMatches($m3Board) === [], 'M3: starting board has no runs');
check(Match3Engine::play($m3Board, 12345, 0, 1) === null, 'M3: adjacent swap without a run of 3 gives null');
check($m3Board === $m3Copy, 'M3: board is unchanged after move without a run');
// Also check findMatches directly on a pair of 2 identical tiles.
$m3Pair = $neutralBoard();
$m3Pair[0] = 5;
$m3Pair[1] = 5;
check(Match3Engine::findMatches($m3Pair) === [], 'M3: run of two identical tiles is not a match');
$checks++;

// --- M4: valid move, clear 3, gravity preserves order, units 3, cascades 1 -----------

// Place a horizontal 3-in-a-row trigger at row 5, cols 0, 1, 2 by swapping (4, 2) and (5, 2).
// Above row 5 in cols 0, 1, 2 put distinct non-repeating kinds so any broken gravity order
// (reversed or sorted) is immediately caught.
$m4Board = $neutralBoard();
// Set row 5 cols 0, 1 to kind 6, row 4 col 2 to kind 6, row 5 col 2 to kind 2.
// Check columns 0, 1, 2 above row 5:
// col 0 rows 0..4: 1, 3, 5, 1, 3 (from neutralBoard: r*2+0 % 6 + 1 -> 1, 3, 5, 1, 3)
// Make rows 0..4 in col 0 strictly distinct: [5, 2, 4, 1, 3]
// Make rows 0..4 in col 1 strictly distinct: [4, 1, 3, 5, 2]
// Make rows 0..4 in col 2: [2, 5, 1, 4, 6] (row 4 col 2 is 6, swaps down to row 5 col 2!)
$col0Above = [5, 2, 4, 1, 3];
$col1Above = [4, 1, 3, 5, 2];
$col2Above = [2, 5, 1, 4, 6];
for ($r = 0; $r < 5; $r++) {
    $m4Board[$r * 8 + 0] = $col0Above[$r];
    $m4Board[$r * 8 + 1] = $col1Above[$r];
    $m4Board[$r * 8 + 2] = $col2Above[$r];
}
$m4Board[5 * 8 + 0] = 6;
$m4Board[5 * 8 + 1] = 6;
$m4Board[5 * 8 + 2] = 2; // swaps with row 4 col 2 (6), so after swap row 4 col 2 holds 2
$m4Board[5 * 8 + 3] = 5; // prevents accidental 2-2-2 cascade with row 5 cols 1 and 2
// Ensure row 6 & 7 cols 0..2 don't collide with 6 or 2
$m4Board[6 * 8 + 0] = 1;
$m4Board[6 * 8 + 1] = 3;
$m4Board[6 * 8 + 2] = 4;
$m4Board[7 * 8 + 0] = 3;
$m4Board[7 * 8 + 1] = 5;
$m4Board[7 * 8 + 2] = 1;
check(Match3Engine::findMatches($m4Board) === [], 'M4: hand-built board starts with no runs');
// Swap (4,2) = 34 and (5,2) = 42. State 12345 gives refill kinds 3, 4, 5 at (0,0), (0,1), (0,2).
$m4Res = Match3Engine::play($m4Board, 12345, 4 * 8 + 2, 5 * 8 + 2);
check($m4Res !== null, 'M4: valid move returns non-null');
check(($m4Res['units'] ?? null) === 3, 'M4: clearing three tiles in one step gives 3 units');
check(($m4Res['cascades'] ?? null) === 1, 'M4: single clear gives 1 cascade');
$m4Next = $m4Res['board'] ?? [];
// Expected columns 0, 1, 2 after gravity (refill at row 0, then survivors in original order rows 1..5):
$m4Col0 = array_map(static fn (int $r): int => $m4Next[$r * 8 + 0], range(0, 5));
$m4Col1 = array_map(static fn (int $r): int => $m4Next[$r * 8 + 1], range(0, 5));
$m4Col2 = array_map(static fn (int $r): int => $m4Next[$r * 8 + 2], range(0, 5));
check($m4Col0 === [3, 5, 2, 4, 1, 3], 'M4: col 0 fell down with order preserved and refilled at top');
check($m4Col1 === [4, 4, 1, 3, 5, 2], 'M4: col 1 fell down with order preserved and refilled at top');
check($m4Col2 === [5, 2, 5, 1, 4, 2], 'M4: col 2 fell down with order preserved and refilled at top');
$checks++;

// --- M5: cascade (2 cascades, units 3 + 3 * 2 = 9) -----------------------------------

// After clearing row 5 cols 0, 1, 2 (kind 6), row 4 cols 0, 1, 2 fall to row 5.
// Put kind 4 at (4, 0), (4, 1), and (5, 2) (which moves to (4, 2) on swap!).
// Wait: before swap, (4, 0) = 4, (4, 1) = 4, (4, 2) = 6, (5, 0) = 6, (5, 1) = 6, (5, 2) = 4.
// When we swap (4, 2) and (5, 2):
//   row 4 becomes [4, 4, 4, ...] -> wait, that would match immediately in cascade 1!
// Instead, make the second match form ONLY AFTER gravity drops row 4 into row 5!
// Put kind 4 at (4, 0), (5, 3) = 4, (5, 4) = 4! No, even cleaner:
// Clear row 5 cols 0, 1, 2 (kind 6). Put kind 4 at (4, 2) -> after swap (5, 2) = 6, (4, 2) = 4.
// Wait: after clear of (5,0),(5,1),(5,2), (4,2)=4 falls to (5,2)=4!
// And if (5,3)=4 and (5,4)=4 were ALREADY sitting at row 5 cols 3,4, then BEFORE gravity
// (5,2) was 6 (no match with cols 3,4), and AFTER gravity (5,2) becomes 4 -> [4,4,4] at row 5 cols 2,3,4!
$m5Board = $neutralBoard();
// Keep cols 0..4 clean of accidental matches:
// row 4 cols 0..4: [2, 3, 6, 1, 2]
// row 5 cols 0..4: [6, 6, 4, 4, 4]? No, (5,2),(5,3),(5,4) would be 4,4,4 before swap!
// Put (5,2) = 1, (4,2) = 6, (3,2) = 4? No, when (4,2)=6 swaps with (5,2)=1:
// row 4 col 2 becomes 1, row 5 col 2 becomes 6 (matches (5,0)=6, (5,1)=6).
// After clearing row 5 cols 0,1,2, row 4 col 2 (=1) falls to row 5 col 2!
// So put (5,3) = 1 and (5,4) = 1!
// Before swap: row 5 is [6, 6, 1, 1, 1, ...] -> still 3 ones!
// Fix: make (5,2) = 2 (NOT 1), (4,2) = 6, and make the second match vertical in col 0 or horizontal at row 5!
// Even simpler: swap (6, 2) and (5, 2)!
// Row 4: [2, 3, 4, 5, 1, ...]
// Row 5: [6, 6, 2, 4, 4, ...] -> no matches!
// Row 6: [1, 3, 6, 2, 3, ...] -> no matches!
// Swap (5, 2) and (6, 2):
//   Row 5 becomes [6, 6, 6, 4, 4, ...] -> cascade 1 clears (5,0),(5,1),(5,2) (3 tiles, units = 3).
//   Row 6 col 2 becomes 2.
//   Now gravity drops row 4 cols 0,1,2 down to row 5:
//   (4, 2) = 4 falls to (5, 2) = 4 -> row 5 becomes [2, 3, 4, 4, 4, ...] -> cascade 2 clears (5,2),(5,3),(5,4) (3 tiles, units += 3*2 = 6)!
$m5Board[4 * 8 + 0] = 2;
$m5Board[4 * 8 + 1] = 3;
$m5Board[4 * 8 + 2] = 4;
$m5Board[4 * 8 + 3] = 5;
$m5Board[4 * 8 + 4] = 1;
$m5Board[5 * 8 + 0] = 6;
$m5Board[5 * 8 + 1] = 6;
$m5Board[5 * 8 + 2] = 2;
$m5Board[5 * 8 + 3] = 4;
$m5Board[5 * 8 + 4] = 4;
$m5Board[5 * 8 + 5] = 5;
$m5Board[6 * 8 + 0] = 1;
$m5Board[6 * 8 + 1] = 3;
$m5Board[6 * 8 + 2] = 6;
$m5Board[6 * 8 + 3] = 2;
$m5Board[6 * 8 + 4] = 3;
// Avoid accidental matches in rows 0..3 cols 0..4 with refill from state 12345:
$m5Board[3 * 8 + 2] = 1;
$m5Board[3 * 8 + 3] = 2;
$m5Board[3 * 8 + 4] = 5;
check(Match3Engine::findMatches($m5Board) === [], 'M5: cascade board starts with no runs');
$m5Res = Match3Engine::play($m5Board, 12345, 5 * 8 + 2, 6 * 8 + 2);
check($m5Res !== null, 'M5: cascade move returns non-null');
check(($m5Res['cascades'] ?? null) === 2, 'M5: cascade move runs exactly 2 cascades');
check(($m5Res['units'] ?? null) === 9, 'M5: 2 cascades of 3 tiles give 3 + 3 * 2 = 9 units');
$checks++;

// --- M6: run of 4 and intersection of two runs (no duplicates) -----------------------

// Run of 4 horizontal at row 3 cols 1..4:
$m6Four = $neutralBoard();
$m6Four[3 * 8 + 1] = 5;
$m6Four[3 * 8 + 2] = 5;
$m6Four[3 * 8 + 3] = 5;
$m6Four[3 * 8 + 4] = 5;
check(Match3Engine::findMatches($m6Four) === [25, 26, 27, 28], 'M6: horizontal run of 4 returns 4 ascending indices');

// Intersection (T/L shape): horizontal run at row 4 cols 2,3,4 and vertical run at col 2 rows 2,3,4 (kind 6).
// Shared corner is (4,2) = 34; total 5 unique indices: 18, 26, 34, 35, 36.
$m6Cross = $neutralBoard();
$m6Cross[2 * 8 + 2] = 6;
$m6Cross[3 * 8 + 2] = 6;
$m6Cross[4 * 8 + 2] = 6;
$m6Cross[4 * 8 + 3] = 6;
$m6Cross[4 * 8 + 4] = 6;
check(Match3Engine::findMatches($m6Cross) === [18, 26, 34, 35, 36], 'M6: intersecting horizontal and vertical runs return 5 unique ascending indices');

// Trigger the same 5-tile L-shape via a swap of (4, 2) and (5, 2) and verify play() counts 5 units (not 6).
$m6Play = $m6Cross;
$m6Play[1 * 8 + 1] = 2; // prevents accidental 4-4-4 cascade after refill in row 1
$m6Play[4 * 8 + 2] = 1;
$m6Play[5 * 8 + 2] = 6;
check(Match3Engine::findMatches($m6Play) === [], 'M6: intersection play board starts with no runs');
$m6Res = Match3Engine::play($m6Play, 12345, 4 * 8 + 2, 5 * 8 + 2);
check($m6Res !== null && ($m6Res['cascades'] ?? null) === 1 && ($m6Res['units'] ?? null) === 5, 'M6: play() counts intersecting runs as 5 unique tiles');
$checks++;

// --- M7: refill order (left to right by column, top to bottom inside column) ---------

// Reuse the 5-tile L-shape from M6!
// Clearing (2,2), (3,2), (4,2), (4,3), (4,4) creates:
//   col 2: 3 missing slots at rows 0, 1, 2
//   col 3: 1 missing slot at row 0
//   col 4: 1 missing slot at row 0
// With starting state 12345, exact 5 steps:
$s1 = Match3Engine::step(12345);
$s2 = Match3Engine::step($s1);
$s3 = Match3Engine::step($s2);
$s4 = Match3Engine::step($s3);
$s5 = Match3Engine::step($s4);
$k1 = 1 + ($s1 % 6);
$k2 = 1 + ($s2 % 6);
$k3 = 1 + ($s3 % 6);
$k4 = 1 + ($s4 % 6);
$k5 = 1 + ($s5 % 6);
// Sanity: kinds differ enough so wrong order (bottom-up or right-to-left) must fail!
check($k1 !== $k3 && $k4 !== $k5, 'M7: known state produces distinct kinds for order proof');
$m7Res = Match3Engine::play($m6Play, 12345, 4 * 8 + 2, 5 * 8 + 2);
$m7Board = $m7Res['board'] ?? [];
check(($m7Board[0 * 8 + 2] ?? null) === $k1, 'M7: col 2 row 0 gets step 1');
check(($m7Board[1 * 8 + 2] ?? null) === $k2, 'M7: col 2 row 1 gets step 2');
check(($m7Board[2 * 8 + 2] ?? null) === $k3, 'M7: col 2 row 2 gets step 3');
check(($m7Board[0 * 8 + 3] ?? null) === $k4, 'M7: col 3 row 0 gets step 4');
check(($m7Board[0 * 8 + 4] ?? null) === $k5, 'M7: col 4 row 0 gets step 5');
check(($m7Res['state'] ?? null) === $s5, 'M7: final state equals step 5');
$checks++;

// --- M8: Match3Rules clamps, minSeconds, deal(), page() ------------------------------

$rules = new Match3Rules();
check($rules->type() === 'match3', 'M8: type is match3');
check($rules->page() === 'match3', 'M8: page is match3');
check($rules->defaults() === [
    'DurationSeconds' => 60,
    'TargetUnits' => 40,
    'MinUnits' => 8,
    'PointsBest' => 0,
], 'M8: defaults match the order');

$lowNumbers = $rules->numbers($makeConfig([
    'HollywoolEngage.config.gamesMatch3DurationSeconds' => 5,
    'HollywoolEngage.config.gamesMatch3TargetUnits' => 0,
    'HollywoolEngage.config.gamesMatch3MinUnits' => -4,
    'HollywoolEngage.config.gamesMatch3PointsBest' => -10,
]), $channel);
check($lowNumbers === [
    'durationSeconds' => 30,
    'targetUnits' => 1,
    'minUnits' => 0,
    'pointsBest' => 0,
    'minSeconds' => 5,
], 'M8: low config values clamp to lower bounds and minSeconds is 5');

$highNumbers = $rules->numbers($makeConfig([
    'HollywoolEngage.config.gamesMatch3DurationSeconds' => 999,
    'HollywoolEngage.config.gamesMatch3TargetUnits' => 5000,
    'HollywoolEngage.config.gamesMatch3MinUnits' => 25,
    'HollywoolEngage.config.gamesMatch3PointsBest' => 120,
]), $channel);
check($highNumbers === [
    'durationSeconds' => 180,
    'targetUnits' => 1000,
    'minUnits' => 25,
    'pointsBest' => 120,
    'minSeconds' => 5,
], 'M8: high config values clamp to upper bounds');

$minAboveTarget = $rules->numbers($makeConfig([
    'HollywoolEngage.config.gamesMatch3TargetUnits' => 20,
    'HollywoolEngage.config.gamesMatch3MinUnits' => 50,
]), $channel);
check($minAboveTarget['minUnits'] === 20, 'M8: MinUnits above TargetUnits clamps to TargetUnits');

$randomBounds = [];
$deal = $rules->deal($highNumbers, static function (int $min, int $max) use (&$randomBounds): int {
    $randomBounds = [$min, $max];

    return 424242;
});
check($randomBounds === [1, 2147483647], 'M8: deal() asks random closure for 1..2147483647');
check($deal === ['durationMs' => 180000, 'seed' => 424242], 'M8: deal() carries durationMs and seed from closure');
$checks++;

// --- M9: judge() validation and replay stats -----------------------------------------

$m9Numbers = ['durationSeconds' => 60, 'targetUnits' => 40, 'minUnits' => 8, 'pointsBest' => 100, 'minSeconds' => 5];
$m9Deal = ['durationMs' => 60000, 'seed' => 7];

check($rules->judge($m9Deal, ['x' => [0, 1, 100]], 10000, $m9Numbers) === null, 'M9: non-list journal gives null');
$tooMany = array_fill(0, 501, [0, 1, 100]);
check($rules->judge($m9Deal, $tooMany, 10000, $m9Numbers) === null, 'M9: journal with 501 moves gives null');
$atLimit = array_fill(0, 500, [0, 1, 100]);
check($rules->judge($m9Deal, $atLimit, 10000, $m9Numbers) !== null, 'M9: journal with 500 moves is accepted');
check($rules->judge($m9Deal, [[0, 1]], 10000, $m9Numbers) === null, 'M9: move with two ints gives null');
check($rules->judge($m9Deal, [[0, 1, 2, 100]], 10000, $m9Numbers) === null, 'M9: move with four ints gives null');
check($rules->judge($m9Deal, [[0, 1, '100']], 10000, $m9Numbers) === null, 'M9: move with string element gives null');
check($rules->judge($m9Deal, [[64, 63, 100]], 10000, $m9Numbers) === null, 'M9: index 64 in a gives null');
check($rules->judge($m9Deal, [[63, 64, 100]], 10000, $m9Numbers) === null, 'M9: index 64 in b gives null');
check($rules->judge($m9Deal, [[-1, 0, 100]], 10000, $m9Numbers) === null, 'M9: index -1 in a gives null');
check($rules->judge($m9Deal, [[0, -1, 100]], 10000, $m9Numbers) === null, 'M9: index -1 in b gives null');
check($rules->judge($m9Deal, [[0, 1, -1]], 10000, $m9Numbers) === null, 'M9: negative time gives null');
check($rules->judge(['durationMs' => 60000, 'seed' => 0], [], 10000, $m9Numbers) === null, 'M9: seed 0 in deal gives null');

// Build a mixed journal with valid moves (from seed 7) and invalid moves (non-neighbour + no-match).
$m9Valid = $findValidMoves(7, 4);
check(\count($m9Valid) === 4, 'M9: found 4 valid moves for seed 7');
$expectedUnits = 0;
$expectedCascades = 0;
$expectedBest = 0;
foreach ($m9Valid as $step) {
    $expectedUnits += $step[2]['units'];
    $expectedCascades += $step[2]['cascades'];
    $expectedBest = max($expectedBest, $step[2]['units']);
}
$m9Journal = [
    [0, 2, 500],                             // invalid: not neighbours
    [$m9Valid[0][0], $m9Valid[0][1], 1000],  // valid #1
    [7, 8, 1500],                            // invalid: row wrap
    [$m9Valid[1][0], $m9Valid[1][1], 2000],  // valid #2
    [$m9Valid[2][0], $m9Valid[2][1], 3000],  // valid #3
    [$m9Valid[3][0], $m9Valid[3][1], 4000],  // valid #4
];
$m9Result = $rules->judge($m9Deal, $m9Journal, 10000, $m9Numbers);
check($m9Result !== null, 'M9: mixed valid and invalid journal is judged');
check($m9Result->moves === \count($m9Journal), 'M9: moves equals total journal length');
check($m9Result->stats === [
    'valid' => 4,
    'units' => $expectedUnits,
    'cascades' => $expectedCascades,
    'best' => $expectedBest,
], 'M9: stats carry expected valid, units, cascades and best');
$checks++;

// --- M10: scoring formula ------------------------------------------------------------

// Reuse $m9Journal with known $expectedUnits (> 0).
check($expectedUnits >= 12, 'M10: seed 7 replay collects enough units for threshold checks');
$belowMin = $rules->judge($m9Deal, $m9Journal, 10000, [
    'durationSeconds' => 60,
    'targetUnits' => $expectedUnits * 2,
    'minUnits' => $expectedUnits + 1,
    'pointsBest' => 100,
    'minSeconds' => 5,
]);
check($belowMin !== null && $belowMin->points === 0, 'M10: units below MinUnits gives 0 points');

$atMin = $rules->judge($m9Deal, $m9Journal, 10000, [
    'durationSeconds' => 60,
    'targetUnits' => $expectedUnits * 2,
    'minUnits' => $expectedUnits,
    'pointsBest' => 100,
    'minSeconds' => 5,
]);
check($atMin !== null && $atMin->points === 50, 'M10: units equal to MinUnits and half TargetUnits gives half PointsBest');

$halfOdd = $rules->judge($m9Deal, $m9Journal, 10000, [
    'durationSeconds' => 60,
    'targetUnits' => $expectedUnits * 2,
    'minUnits' => 0,
    'pointsBest' => 25,
    'minSeconds' => 5,
]);
check($halfOdd !== null && $halfOdd->points === 13, 'M10: half of odd PointsBest rounds up (25 * 0.5 = 13)');

$atTarget = $rules->judge($m9Deal, $m9Journal, 10000, [
    'durationSeconds' => 60,
    'targetUnits' => $expectedUnits,
    'minUnits' => 1,
    'pointsBest' => 80,
    'minSeconds' => 5,
]);
check($atTarget !== null && $atTarget->points === 80, 'M10: units equal to TargetUnits gives full PointsBest');

$overTarget = $rules->judge($m9Deal, $m9Journal, 10000, [
    'durationSeconds' => 60,
    'targetUnits' => max(1, $expectedUnits - 3),
    'minUnits' => 1,
    'pointsBest' => 80,
    'minSeconds' => 5,
]);
check($overTarget !== null && $overTarget->points === 80, 'M10: units above TargetUnits caps at PointsBest');

$zeroBest = $rules->judge($m9Deal, $m9Journal, 10000, [
    'durationSeconds' => 60,
    'targetUnits' => $expectedUnits,
    'minUnits' => 1,
    'pointsBest' => 0,
    'minSeconds' => 5,
]);
check($zeroBest !== null && $zeroBest->points === 0, 'M10: PointsBest 0 gives 0 points');
$checks++;

// --- M11: GameSessionService start/finish and cross-type refusal ---------------------

$m11Conn = new Match3ConnectionDouble();
$m11Port = new Match3PortDouble();
$m11Registry = new GameRulesRegistry([new PairsGame(), new Match3Rules()]);
$m11Service = new GameSessionService(
    $makeConfig(['HollywoolEngage.config.gamesMatch3PointsBest' => 60, 'HollywoolEngage.config.gamesMatch3MinUnits' => 3, 'HollywoolEngage.config.gamesMatch3TargetUnits' => 6]),
    new ProfileStore($m11Conn),
    $m11Port,
    $m11Conn,
    $m11Registry,
);
$m11Start = $m11Service->start($customer, $channel, 'match3', $utc('2026-03-01 11:00:00.000'));
check(($m11Start['ok'] ?? null) === true && ($m11Start['game'] ?? null) === 'match3', 'M11: start succeeds for match3');
check(($m11Start['minSeconds'] ?? null) === 5, 'M11: start returns minSeconds 5');
$m11Seed = (int) ($m11Start['deal']['seed'] ?? 0);
check($m11Seed >= 1 && $m11Seed <= 2147483647, 'M11: start deal carries valid seed');
check(($m11Start['deal']['durationMs'] ?? null) === 60000, 'M11: start deal carries durationMs');

$m11Moves = $findValidMoves($m11Seed, 2);
check(\count($m11Moves) >= 1, 'M11: dealt seed has playable moves');
$m11JournalArr = [];
$t = 2000;
foreach ($m11Moves as $step) {
    $m11JournalArr[] = [$step[0], $step[1], $t];
    $t += 2000;
}
$m11JournalJson = (string) json_encode($m11JournalArr);

// Cross-type refusal: match3 token on pairs route must fail and leave session open.
$m11WrongType = $m11Service->finish(
    $customer,
    'pairs',
    (string) $m11Start['token'],
    $m11JournalJson,
    $channel,
    new \Shopware\Core\Framework\Context(),
    $utc('2026-03-01 11:00:15.000'),
);
check(($m11WrongType['ok'] ?? null) === false && ($m11WrongType['reason'] ?? null) === 'unknownSession', 'M11: match3 session is refused on pairs route');
check($m11Port->calls === [], 'M11: refused cross-type call never calls award port');

// Now finish on match3 route.
$m11Finish = $m11Service->finish(
    $customer,
    'match3',
    (string) $m11Start['token'],
    $m11JournalJson,
    $channel,
    new \Shopware\Core\Framework\Context(),
    $utc('2026-03-01 11:00:15.000'),
);
$m11Row = $m11Conn->rows[hash('sha256', (string) $m11Start['token'])] ?? [];
check(($m11Finish['ok'] ?? null) === true && ($m11Finish['game'] ?? null) === 'match3', 'M11: finish succeeds for match3');
check(($m11Finish['points'] ?? 0) > 0, 'M11: finish awards positive points');
check(\count($m11Port->calls) === 1, 'M11: award port is called once');
check(($m11Port->calls[0]['action'] ?? null) === 'game_match3', 'M11: award port action is game_match3');
check(($m11Port->calls[0]['reference'] ?? null) === 'game:' . bin2hex((string) ($m11Row['id'] ?? '')), 'M11: award port reference is game:<hex id>');
$checks++;

// --- M12: registry, snippets, config.xml and services.xml ----------------------------

check($m11Registry->get('match3') instanceof Match3Rules, 'M12: registry get(match3) returns Match3Rules');
$m12PageTypes = array_map(static fn ($rule): string => $rule->type(), $m11Registry->withPages());
check(\in_array('match3', $m12PageTypes, true), 'M12: withPages() returns match3');
check($m12PageTypes === ['pairs', 'match3'], 'M12: withPages() returns every game with a page');

$m12Titles = [];
foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $locale) {
    $data = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $locale . '.json'), true);
    $title = $data['hollywool']['engage']['game']['match3']['title'] ?? null;
    check(\is_string($title) && trim($title) !== '', "M12: snippet hollywool.engage.game.match3.title present in $locale");
    $m12Titles[$locale] = (string) $title;
}
foreach (['de-DE', 'fr-FR', 'ru-RU'] as $locale) {
    check($m12Titles[$locale] !== $m12Titles['en-GB'], "M12: $locale title differs from en-GB");
}

$configXml = (string) file_get_contents($src . '/Resources/config/config.xml');
foreach ($rules->defaults() as $key => $default) {
    $field = 'gamesMatch3' . $key;
    $matched = preg_match('/<input-field type="int">\s*<name>' . $field . '<\/name>(.*?)<\/input-field>/s', $configXml, $found) === 1;
    check($matched, "M12: config.xml carries $field");
    $defaultOk = $matched && preg_match('/<defaultValue>(-?\d+)<\/defaultValue>/', $found[1], $val) === 1 && (int) $val[1] === $default;
    check($defaultOk, "M12: config.xml $field default equals $default");
}

$servicesXml = (string) file_get_contents($src . '/Resources/config/services.xml');
check(
    preg_match('/<service id="Hollywool\\\\Engage\\\\Service\\\\Game\\\\Match3Rules">\s*<tag name="hollywool\.engage\.game_rules"\s*\/>\s*<\/service>/s', $servicesXml) === 1,
    'M12: services.xml registers Match3Rules with hollywool.engage.game_rules tag',
);
$checks++;

// --- M13: generator seed bounds ------------------------------------------------------

$invalidSeeds = [0, -5, 2147483648];
foreach ($invalidSeeds as $seed) {
    $rejected = false;
    try {
        Match3Engine::generate($seed);
    } catch (\InvalidArgumentException) {
        $rejected = true;
    }
    check($rejected, "M13: generate rejects seed $seed");
}
check(Match3Engine::generate(1)['board'] !== [], 'M13: generate accepts seed 1');
check(Match3Engine::generate(2147483647)['board'] !== [], 'M13: generate accepts the largest seed');
$checks++;

// --- M14: invalid play inputs --------------------------------------------------------

$m14Short = array_fill(0, 63, 1);
$m14Zero = $neutralBoard();
$m14Zero[0] = 0;
$m14Seven = array_fill(0, 64, 7);
check(Match3Engine::play($m14Short, 1, 0, 1) === null, 'M14: short board gives null');
check(Match3Engine::play($m14Zero, 1, 0, 1) === null, 'M14: kind 0 gives null');
check(Match3Engine::play($m14Seven, 1, 0, 1) === null, 'M14: kind 7 gives null');
check(Match3Engine::findMatches($m14Seven) === [], 'M14: kind 7 has no matches');
check(Match3Engine::play($m4Board, 0, 34, 42) === null, 'M14: state 0 gives null');
check(Match3Engine::play($m4Board, 12345, 34, 64) === null, 'M14: index 64 gives null');
check(Match3Engine::play($m4Board, 12345, 34, 42) !== null, 'M14: valid board still plays');
$checks++;

// --- M15: invalid match fields -------------------------------------------------------

check(Match3Engine::findMatches(array_fill(0, 63, 1)) === [], 'M15: short board has no matches');
$checks++;

// --- M16: dealt seed bounds ----------------------------------------------------------

foreach ([0 => 1, 2147483648 => 2147483647, -5 => 1] as $returned => $expected) {
    $bounded = $rules->deal($highNumbers, static fn (int $min, int $max): int => $returned);
    check(($bounded['seed'] ?? null) === $expected, "M16: deal bounds seed $returned");
}
$checks++;

// --- M17: deal and journal times -----------------------------------------------------

check($rules->judge($m9Deal, [[0, 1, 60001]], 10000, $m9Numbers) === null, 'M17: move after duration gives null');
check($rules->judge($m9Deal, [[0, 1, 60000]], 10000, $m9Numbers) !== null, 'M17: move at duration is accepted');
check($rules->judge($m9Deal, [[0, 1, 500], [1, 2, 499]], 10000, $m9Numbers) === null, 'M17: decreasing times give null');
check($rules->judge(['durationMs' => -1, 'seed' => 7], [], 10000, $m9Numbers) === null, 'M17: negative duration gives null');
check($rules->judge(['durationMs' => 60000.0, 'seed' => 7], [], 10000, $m9Numbers) === null, 'M17: non integer duration gives null');
$checks++;

// --- M18: whole number scoring -------------------------------------------------------

$scoreDeal = ['durationMs' => 60000, 'seed' => 65];
$scoreJournal = [[26, 34, 0]];
$score32 = $rules->judge($scoreDeal, $scoreJournal, 10000, [
    'durationSeconds' => 60,
    'targetUnits' => 10,
    'minUnits' => 0,
    'pointsBest' => 45,
    'minSeconds' => 5,
]);
check($score32 !== null && ($score32->stats['units'] ?? null) === 7 && $score32->points === 32, 'M18: 45 points, 7 units and target 10 gives 32');
$scoreMax = $rules->judge($scoreDeal, $scoreJournal, 10000, [
    'durationSeconds' => 60,
    'targetUnits' => 6,
    'minUnits' => 0,
    'pointsBest' => PHP_INT_MAX,
    'minSeconds' => 5,
]);
check($scoreMax !== null && $scoreMax->points === PHP_INT_MAX, 'M18: units over target keep the largest points value');
$scoreLarge = $rules->judge($scoreDeal, $scoreJournal, 10000, [
    'durationSeconds' => 60,
    'targetUnits' => 10,
    'minUnits' => 0,
    'pointsBest' => PHP_INT_MAX,
    'minSeconds' => 5,
]);
check($scoreLarge !== null && $scoreLarge->points === 6456360425798343065, 'M18: partial largest points value uses whole number scoring');
$checks++;

report($checks);
