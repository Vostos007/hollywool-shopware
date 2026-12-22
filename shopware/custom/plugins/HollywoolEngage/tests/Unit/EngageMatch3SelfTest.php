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
 * M19. The 25 v2 level sheets: sizes 6x6/7x7/8x8 in bands, kinds, move budget,
 *      unit target, star thresholds, one booster each; generateV2 deals the
 *      right cell count with kinds in range, no ready runs, a playable move,
 *      reproducible per seed, and rejects out of range seeds and levels.
 * M20. v2 specials: runs of four spawn row/col beams, five a color bomb, a
 *      crossing a bomb; playV2 fires the special swap combos (bomb+normal,
 *      row+col, color+color, color+normal, bomb+bomb) with deterministic unit
 *      counts, a plain swap without a run stays null.
 * M21. v2 boosters: the hammer smashes one tile, the shuffle is a permutation
 *      with no ready runs and a playable move, bad cells, unknown boosters and
 *      unknown journal ops are refused; the v2 judge accepts a journal with
 *      swaps and all three boosters, refuses a booster twice, past the move
 *      budget (the extra moves grant lifts it by five) and a tampered sheet.
 * M22. v2 stars count the thresholds reached (zero, three and the exact count
 *      in between); GameSessionService::start(['level' => 10]) deals level 10
 *      on a 7x7 field, out of range levels clamp to 1 and 25, and the level 10
 *      round trip finishes with positive points and level stats.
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
    'Service/StreakService.php',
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

/** Finds valid adjacent swaps on the current v2 board, advancing state as moves happen. */
$findValidMovesV2 = static function (int $seed, int $levelId, int $limit): array {
    $gen = Match3Engine::generateV2($seed, $levelId);
    $board = $gen['board'];
    $specials = $gen['specials'];
    $state = $gen['state'];
    $size = $gen['size'];
    $kinds = $gen['kinds'];
    $found = [];
    while (\count($found) < $limit) {
        $picked = null;
        for ($r = 0; $r < $size && $picked === null; $r++) {
            for ($c = 0; $c < $size && $picked === null; $c++) {
                $idx = $r * $size + $c;
                if ($c + 1 < $size) {
                    $try = Match3Engine::playV2($board, $specials, $state, $size, $kinds, $idx, $idx + 1);
                    if ($try !== null) {
                        $picked = [$idx, $idx + 1, $try];
                        break;
                    }
                }
                if ($r + 1 < $size) {
                    $try = Match3Engine::playV2($board, $specials, $state, $size, $kinds, $idx, $idx + $size);
                    if ($try !== null) {
                        $picked = [$idx, $idx + $size, $try];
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
        $specials = $picked[2]['specials'];
        $state = $picked[2]['state'];
    }

    return $found;
};

/** Neutral v2 board with zero matches: (row * 2 + col) % kinds + 1. */
$neutralBoardV2 = static function (int $size, int $kinds): array {
    $board = [];
    for ($r = 0; $r < $size; $r++) {
        for ($c = 0; $c < $size; $c++) {
            $board[] = (($r * 2 + $c) % $kinds) + 1;
        }
    }

    return $board;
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
$m8Level1 = Match3Engine::levelConfig(1);
check($deal === [
    'rulesVersion' => 2,
    'levelId' => 1,
    'size' => $m8Level1['size'],
    'kinds' => $m8Level1['kinds'],
    'movesLimit' => $m8Level1['moves'],
    'targetUnits' => $m8Level1['targetUnits'],
    'stars' => $m8Level1['stars'],
    'boosters' => $m8Level1['boosters'],
    'durationMs' => 180000,
    'seed' => 424242,
], 'M8: deal() carries the v2 level sheet with durationMs and seed from closure');
check($deal['levelId'] === 1 && $deal['size'] === 6 && $deal['kinds'] === 5, 'M8: the default deal is level 1 on a 6x6 field with 5 kinds');
check($deal['movesLimit'] === 20 && $deal['targetUnits'] === 24, 'M8: the default deal carries the level 1 move budget and unit target');
check($deal['stars'] === [24, 33, 42], 'M8: the default deal carries the level 1 star thresholds');
check($deal['boosters'] === ['hammer' => 1, 'shuffle' => 1, 'extraMoves' => 1], 'M8: the default deal carries one piece of each booster');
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
check(($m11Start['deal']['rulesVersion'] ?? null) === 2, 'M11: start deal carries rulesVersion 2');
$m11Level = (int) ($m11Start['deal']['levelId'] ?? 0);
check($m11Level === 1, 'M11: start deal carries levelId 1 by default');
check(($m11Start['deal']['size'] ?? null) === 6, 'M11: start deal carries the 6x6 level 1 field');

$m11Moves = $findValidMovesV2($m11Seed, $m11Level, 2);
check(\count($m11Moves) >= 1, 'M11: dealt v2 seed has playable moves');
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

// --- M19: v2 level sheets 1..25 and generateV2 ----------------------------------------

// The handcrafted progression: sizes 6, 7, 8 in bands, kinds, move budget, unit target.
$m19Expected = [
    [6, 5, 20, 24], [6, 5, 20, 27], [6, 5, 19, 31], [6, 5, 19, 34],
    [6, 5, 18, 38], [6, 5, 18, 42],
    [7, 6, 20, 48], [7, 6, 20, 52], [7, 6, 20, 56], [7, 6, 19, 60],
    [7, 6, 19, 64], [7, 6, 19, 68], [7, 6, 18, 72], [7, 6, 18, 76], [7, 6, 18, 80],
    [8, 6, 22, 85], [8, 6, 22, 90], [8, 6, 22, 95], [8, 6, 21, 100], [8, 6, 21, 105],
    [8, 6, 21, 110], [8, 6, 21, 115], [8, 6, 20, 120], [8, 6, 20, 128], [8, 6, 20, 135],
];
foreach (range(1, Match3Engine::LEVEL_COUNT) as $m19Level) {
    [$m19Size, $m19Kinds, $m19Moves, $m19Target] = $m19Expected[$m19Level - 1];
    $m19Cfg = Match3Engine::levelConfig($m19Level);
    check($m19Cfg === [
        'id' => $m19Level,
        'size' => $m19Size,
        'kinds' => $m19Kinds,
        'moves' => $m19Moves,
        'targetUnits' => $m19Target,
        'stars' => [$m19Target, (int) ceil($m19Target * 1.35), (int) ceil($m19Target * 1.75)],
        'boosters' => ['hammer' => 1, 'shuffle' => 1, 'extraMoves' => 1],
    ], "M19: level $m19Level carries its handcrafted sheet");
    $m19Gen = Match3Engine::generateV2(90210, $m19Level);
    check(\count($m19Gen['board']) === $m19Size * $m19Size, "M19: level $m19Level deals a {$m19Size}x{$m19Size} board");
    $m19KindsOk = true;
    foreach ($m19Gen['board'] as $m19Tile) {
        if (!\is_int($m19Tile) || $m19Tile < 1 || $m19Tile > $m19Kinds) {
            $m19KindsOk = false;
        }
    }
    check($m19KindsOk, "M19: level $m19Level board draws kinds 1..$m19Kinds");
    check($m19Gen['specials'] === array_fill(0, $m19Size * $m19Size, 0), "M19: level $m19Level board starts without specials");
    check(Match3Engine::findMatchesV2($m19Gen['board'], $m19Size, $m19Kinds)['groups'] === [], "M19: level $m19Level board has no ready runs");
    check(Match3Engine::findHintV2($m19Gen['board'], $m19Gen['specials'], $m19Size, $m19Kinds) !== null, "M19: level $m19Level board has a playable move");
}
check(Match3Engine::generateV2(90210, 1) === Match3Engine::generateV2(90210, 1), 'M19: the same seed and level deal the same board');
check(Match3Engine::generateV2(90210, 1)['board'] !== Match3Engine::generateV2(90211, 1)['board'], 'M19: different seeds deal different boards');
foreach ([0, -5, 2147483648] as $m19Seed) {
    $m19SeedRejected = false;
    try {
        Match3Engine::generateV2($m19Seed, 1);
    } catch (\InvalidArgumentException) {
        $m19SeedRejected = true;
    }
    check($m19SeedRejected, "M19: generateV2 rejects seed $m19Seed");
}
foreach ([0, 26] as $m19BadLevel) {
    $m19LevelRejected = false;
    try {
        Match3Engine::levelConfig($m19BadLevel);
    } catch (\InvalidArgumentException) {
        $m19LevelRejected = true;
    }
    check($m19LevelRejected, "M19: levelConfig rejects level $m19BadLevel");
}
$checks++;

// --- M20: v2 specials, spawning and swap combos ---------------------------------------

$m20Board = $neutralBoardV2(6, 5);
$m20NoSpecials = array_fill(0, 36, 0);

$m20Run4 = $m20Board;
$m20Run4[13] = 2;
$m20Run4[14] = 2;
$m20Run4[15] = 2;
$m20Run4[16] = 2;
check(Match3Engine::findMatchesV2($m20Run4, 6, 5) === [
    'matched' => [13, 14, 15, 16],
    'groups' => [['cells' => [13, 14, 15, 16], 'kind' => 2, 'special' => Match3Engine::SPECIAL_ROW]],
], 'M20: a horizontal run of four earns a row beam');

$m20VRun4 = $m20Board;
$m20VRun4[10] = 1;
$m20VRun4[16] = 1;
$m20VRun4[22] = 1;
$m20VRun4[28] = 1;
check(Match3Engine::findMatchesV2($m20VRun4, 6, 5)['groups'] === [
    ['cells' => [10, 16, 22, 28], 'kind' => 1, 'special' => Match3Engine::SPECIAL_COL],
], 'M20: a vertical run of four earns a column beam');

$m20Run5 = $m20Board;
for ($m20I = 0; $m20I < 5; $m20I++) {
    $m20Run5[18 + $m20I] = 5;
}
check(Match3Engine::findMatchesV2($m20Run5, 6, 5)['groups'] === [
    ['cells' => [18, 19, 20, 21, 22], 'kind' => 5, 'special' => Match3Engine::SPECIAL_COLOR],
], 'M20: a run of five earns a color bomb');

$m20Cross = $m20Board;
$m20Cross[20] = 3;
$m20Cross[26] = 3;
$m20Cross[27] = 3;
$m20Cross[28] = 3;
$m20Cross[32] = 3;
check(Match3Engine::findMatchesV2($m20Cross, 6, 5) === [
    'matched' => [20, 26, 27, 28, 32],
    'groups' => [['cells' => [20, 26, 27, 28, 32], 'kind' => 3, 'special' => Match3Engine::SPECIAL_BOMB]],
], 'M20: a crossing of two runs of three earns a bomb');

$m20Spawn4 = Match3Engine::playV2($m20Run4, $m20NoSpecials, 12345, 6, 5, 0, 1);
check($m20Spawn4 !== null && ($m20Spawn4['units'] ?? null) === 3 && ($m20Spawn4['spawned'] ?? null) === 1
    && ($m20Spawn4['specials'][13] ?? null) === Match3Engine::SPECIAL_ROW, 'M20: clearing a run of four spawns its row beam on the board');
$m20Spawn5 = Match3Engine::playV2($m20Run5, $m20NoSpecials, 12345, 6, 5, 0, 1);
check($m20Spawn5 !== null && ($m20Spawn5['units'] ?? null) === 4 && ($m20Spawn5['spawned'] ?? null) === 1
    && ($m20Spawn5['specials'][18] ?? null) === Match3Engine::SPECIAL_COLOR, 'M20: clearing a run of five spawns its color bomb on the board');

check(Match3Engine::playV2($m20Board, $m20NoSpecials, 12345, 6, 5, 0, 1) === null, 'M20: a plain swap without a run and without specials stays null');
check(Match3Engine::playV2($m20Board, $m20NoSpecials, 12345, 6, 5, 0, 2) === null, 'M20: a swap of non neighbours stays null');
$m20Bomb = $m20NoSpecials;
$m20Bomb[7] = Match3Engine::SPECIAL_BOMB;
$m20BombPlay = Match3Engine::playV2($m20Board, $m20Bomb, 12345, 6, 5, 7, 8);
check($m20BombPlay !== null && ($m20BombPlay['units'] ?? null) === 27, 'M20: a bomb swapped with a normal tile sweeps the triple cross');
$m20LinePair = $m20NoSpecials;
$m20LinePair[7] = Match3Engine::SPECIAL_ROW;
$m20LinePair[8] = Match3Engine::SPECIAL_COL;
$m20LinePlay = Match3Engine::playV2($m20Board, $m20LinePair, 12345, 6, 5, 7, 8);
check($m20LinePlay !== null && ($m20LinePlay['units'] ?? null) === 11, 'M20: a row beam and a column beam swapped together sweep a full cross');
$m20BothColor = $m20NoSpecials;
$m20BothColor[7] = Match3Engine::SPECIAL_COLOR;
$m20BothColor[8] = Match3Engine::SPECIAL_COLOR;
$m20AllPlay = Match3Engine::playV2($m20Board, $m20BothColor, 12345, 6, 5, 7, 8);
check($m20AllPlay !== null && ($m20AllPlay['units'] ?? null) === 36, 'M20: two color bombs swapped together clear the whole field');
$m20OneColor = $m20NoSpecials;
$m20OneColor[7] = Match3Engine::SPECIAL_COLOR;
$m20ColorPlay = Match3Engine::playV2($m20Board, $m20OneColor, 12345, 6, 5, 7, 8);
check($m20ColorPlay !== null && ($m20ColorPlay['units'] ?? null) === 8, 'M20: a color bomb swapped with a normal tile clears its whole kind');
$m20BothBomb = $m20NoSpecials;
$m20BothBomb[7] = Match3Engine::SPECIAL_BOMB;
$m20BothBomb[8] = Match3Engine::SPECIAL_BOMB;
$m20SquarePlay = Match3Engine::playV2($m20Board, $m20BothBomb, 12345, 6, 5, 7, 8);
check($m20SquarePlay !== null && ($m20SquarePlay['units'] ?? null) === 32, 'M20: two bombs swapped together clear the big square');
$checks++;

// --- M21: v2 boosters and the v2 journal ----------------------------------------------

$m21Hammer = Match3Engine::applyBoosterV2($m20Board, $m20NoSpecials, 12345, 6, 5, 'hammer', 7);
check($m21Hammer !== null, 'M21: the hammer smashes one tile');
check(($m21Hammer['units'] ?? 0) >= 1, 'M21: the hammer counts its smashed tile');
check(($m21Hammer['board'] ?? null) !== null && $m21Hammer['board'] !== $m20Board, 'M21: the hammer changes the board');
check(Match3Engine::applyBoosterV2($m20Board, $m20NoSpecials, 12345, 6, 5, 'hammer', -1) === null, 'M21: the hammer refuses a negative cell');
check(Match3Engine::applyBoosterV2($m20Board, $m20NoSpecials, 12345, 6, 5, 'hammer', 36) === null, 'M21: the hammer refuses a cell outside the field');
check(Match3Engine::applyBoosterV2($m20Board, $m20NoSpecials, 12345, 6, 5, 'magnet', 5) === null, 'M21: an unknown booster is refused');

$m21Shuffle = Match3Engine::applyBoosterV2($m20Board, $m20NoSpecials, 12345, 6, 5, 'shuffle', -1);
check($m21Shuffle !== null, 'M21: the shuffle mixes the board');
$m21Before = $m20Board;
sort($m21Before);
$m21After = $m21Shuffle['board'] ?? [];
sort($m21After);
check($m21Before === $m21After, 'M21: the shuffle is a permutation of the same tiles');
check(($m21Shuffle['board'] ?? null) !== $m20Board, 'M21: the shuffle actually moves tiles');
check(Match3Engine::findMatchesV2($m21Shuffle['board'], 6, 5)['groups'] === [], 'M21: the shuffled board has no ready runs');
check(Match3Engine::findHintV2($m21Shuffle['board'], $m21Shuffle['specials'], 6, 5) !== null, 'M21: the shuffled board keeps a playable move');

$m21Numbers = ['durationSeconds' => 60, 'targetUnits' => 40, 'minUnits' => 0, 'pointsBest' => 100, 'minSeconds' => 5, 'levelId' => 1];
$m21Deal = $rules->deal($m21Numbers, static fn (int $min, int $max): int => 7);
$m21Moves = $findValidMovesV2(7, 1, 3);
check(\count($m21Moves) === 3, 'M21: seed 7 on level 1 chains three moves');
$m21Journal = [
    [$m21Moves[0][0], $m21Moves[0][1], 1000],
    [$m21Moves[1][0], $m21Moves[1][1], 2000],
    [$m21Moves[2][0], $m21Moves[2][1], 3000],
    [-1, 5, 4000],
    [-2, 0, 5000],
    [-3, 0, 6000],
];
$m21Result = $rules->judge($m21Deal, $m21Journal, 10000, $m21Numbers);
check($m21Result !== null, 'M21: a v2 journal with swaps and all three boosters is judged');
check(($m21Result->stats['levelId'] ?? null) === 1, 'M21: the v2 stats carry the level');
check(($m21Result->stats['boostersUsed'] ?? null) === 3, 'M21: the v2 stats count the three booster uses');
check(($m21Result->stats['valid'] ?? null) === 3, 'M21: the v2 stats count the valid swaps');
check($m21Result->points > 0, 'M21: the boosted party earns points');
check($rules->judge($m21Deal, [[-1, 5, 1000], [-1, 6, 2000]], 10000, $m21Numbers) === null, 'M21: a second hammer beyond the stock is refused');
check($rules->judge($m21Deal, [[-2, 0, 1000], [-2, 0, 2000]], 10000, $m21Numbers) === null, 'M21: a second shuffle beyond the stock is refused');
check($rules->judge($m21Deal, [[-3, 0, 1000], [-3, 0, 2000]], 10000, $m21Numbers) === null, 'M21: a second extra moves beyond the stock is refused');
check($rules->judge($m21Deal, [[-4, 0, 1000]], 10000, $m21Numbers) === null, 'M21: an unknown negative journal op is refused');
check($rules->judge($m21Deal, [[-1, 36, 1000]], 10000, $m21Numbers) === null, 'M21: a hammer op outside the field is refused');
check($rules->judge($m21Deal, [[-2, 3, 1000]], 10000, $m21Numbers) === null, 'M21: a shuffle op with a non zero argument is refused');

$m21Level5Numbers = ['durationSeconds' => 60, 'targetUnits' => 40, 'minUnits' => 0, 'pointsBest' => 100, 'minSeconds' => 5, 'levelId' => 5];
$m21Level5Deal = $rules->deal($m21Level5Numbers, static fn (int $min, int $max): int => 7);
$m21Level5Moves = $findValidMovesV2(7, 5, 24);
check(\count($m21Level5Moves) === 24, 'M21: seed 7 on level 5 chains twenty four moves');
$m21BudgetJournal = [];
$m21Stamp = 1000;
for ($m21I = 0; $m21I < 18; $m21I++) {
    $m21BudgetJournal[] = [$m21Level5Moves[$m21I][0], $m21Level5Moves[$m21I][1], $m21Stamp];
    $m21Stamp += 1000;
}
check($rules->judge($m21Level5Deal, $m21BudgetJournal, 10000, $m21Level5Numbers) !== null, 'M21: a journal at the move budget is accepted');
$m21BudgetJournal[] = [$m21Level5Moves[18][0], $m21Level5Moves[18][1], $m21Stamp];
check($rules->judge($m21Level5Deal, $m21BudgetJournal, 10000, $m21Level5Numbers) === null, 'M21: a journal past the move budget is refused');
$m21GrantJournal = [[-3, 0, 500]];
for ($m21I = 0; $m21I < 23; $m21I++) {
    $m21GrantJournal[] = [$m21Level5Moves[$m21I][0], $m21Level5Moves[$m21I][1], $m21Stamp];
    $m21Stamp += 1000;
}
check($rules->judge($m21Level5Deal, $m21GrantJournal, 10000, $m21Level5Numbers) !== null, 'M21: the extra moves grant lifts the move budget by five');
$m21GrantJournal[] = [$m21Level5Moves[23][0], $m21Level5Moves[23][1], $m21Stamp];
check($rules->judge($m21Level5Deal, $m21GrantJournal, 10000, $m21Level5Numbers) === null, 'M21: a journal past the granted budget is refused');
$m21Tampered = $m21Deal;
$m21Tampered['movesLimit'] = 99;
check($rules->judge($m21Tampered, [], 10000, $m21Numbers) === null, 'M21: a tampered level sheet is refused');
check($rules->judge(['rulesVersion' => 2, 'durationMs' => 60000, 'seed' => 7], [], 10000, $m21Numbers) === null, 'M21: a v2 deal without a level sheet is refused');
$checks++;

// --- M22: stars, the level option and the level 10 round trip -------------------------

$m22Numbers = ['durationSeconds' => 60, 'targetUnits' => 999, 'minUnits' => 0, 'pointsBest' => 100, 'minSeconds' => 5, 'levelId' => 1];
$m22Deal = $rules->deal($m22Numbers, static fn (int $min, int $max): int => 7);
$m22Moves = $findValidMovesV2(7, 1, 12);
check(\count($m22Moves) === 12, 'M22: seed 7 on level 1 chains twelve moves');
$m22Units = 0;
foreach ($m22Moves as $m22Step) {
    $m22Units += $m22Step[2]['units'];
}
$m22Stars = 0;
foreach ($m22Deal['stars'] as $m22Threshold) {
    if ($m22Units >= $m22Threshold) {
        $m22Stars++;
    }
}
$m22Journal = [];
$m22Stamp = 1000;
foreach ($m22Moves as $m22Step) {
    $m22Journal[] = [$m22Step[0], $m22Step[1], $m22Stamp];
    $m22Stamp += 1000;
}
$m22Result = $rules->judge($m22Deal, $m22Journal, 10000, $m22Numbers);
check($m22Result !== null, 'M22: the v2 replay is judged');
check(($m22Result->stats['stars'] ?? null) === $m22Stars, 'M22: stars count exactly the thresholds reached');
check(($m22Result->stats['units'] ?? null) === $m22Units, 'M22: units below the target stay uncapped');
$m22Few = $rules->judge($m22Deal, [[$m22Moves[0][0], $m22Moves[0][1], 1000]], 10000, $m22Numbers);
check($m22Few !== null && ($m22Few->stats['stars'] ?? null) === 0, 'M22: units below every threshold give zero stars');
$m22ManyMoves = $findValidMovesV2(7, 1, 23);
check(\count($m22ManyMoves) === 23, 'M22: seed 7 chains twenty three moves');
$m22ManyUnits = 0;
foreach ($m22ManyMoves as $m22Step) {
    $m22ManyUnits += $m22Step[2]['units'];
}
check($m22ManyUnits >= 42, 'M22: seed 7 chains enough units for three stars');
$m22ManyJournal = [[-3, 0, 500]];
$m22Stamp = 1000;
foreach ($m22ManyMoves as $m22Step) {
    $m22ManyJournal[] = [$m22Step[0], $m22Step[1], $m22Stamp];
    $m22Stamp += 1000;
}
$m22Three = $rules->judge($m22Deal, $m22ManyJournal, 10000, $m22Numbers);
check($m22Three !== null && ($m22Three->stats['stars'] ?? null) === 3, 'M22: units over the top threshold give three stars');

$m22Conn = new Match3ConnectionDouble();
$m22Port = new Match3PortDouble();
$m22Service = new GameSessionService(
    $makeConfig(['HollywoolEngage.config.gamesMatch3PointsBest' => 60, 'HollywoolEngage.config.gamesMatch3MinUnits' => 3, 'HollywoolEngage.config.gamesMatch3TargetUnits' => 6]),
    new ProfileStore($m22Conn),
    $m22Port,
    $m22Conn,
    $m11Registry,
);
$m22Start10 = $m22Service->start($customer, $channel, 'match3', $utc('2026-03-01 12:00:00.000'), null, ['level' => 10]);
check(($m22Start10['ok'] ?? null) === true, 'M22: start with the level option succeeds');
check(($m22Start10['deal']['levelId'] ?? null) === 10, 'M22: the level option picks level 10');
check(($m22Start10['deal']['size'] ?? null) === 7, 'M22: level 10 deals a 7x7 field');
check(($m22Start10['deal']['kinds'] ?? null) === 6, 'M22: level 10 deals six kinds');
$m22ClampHigh = $m22Service->start($customer, $channel, 'match3', $utc('2026-03-01 12:00:01.000'), null, ['level' => 99]);
check(($m22ClampHigh['deal']['levelId'] ?? null) === 25, 'M22: a level above the table clamps to 25');
$m22ClampLow = $m22Service->start($customer, $channel, 'match3', $utc('2026-03-01 12:00:02.000'), null, ['level' => 0]);
check(($m22ClampLow['deal']['levelId'] ?? null) === 1, 'M22: a level below the table clamps to 1');

$m22Seed10 = (int) ($m22Start10['deal']['seed'] ?? 0);
$m22Level10Moves = $findValidMovesV2($m22Seed10, 10, 2);
check(\count($m22Level10Moves) >= 1, 'M22: the dealt level 10 seed has playable moves');
$m22Journal10 = [];
$m22Stamp = 2000;
foreach ($m22Level10Moves as $m22Step) {
    $m22Journal10[] = [$m22Step[0], $m22Step[1], $m22Stamp];
    $m22Stamp += 2000;
}
$m22Finish10 = $m22Service->finish(
    $customer,
    'match3',
    (string) $m22Start10['token'],
    (string) json_encode($m22Journal10),
    $channel,
    new \Shopware\Core\Framework\Context(),
    $utc('2026-03-01 12:00:15.000'),
);
check(($m22Finish10['ok'] ?? null) === true && ($m22Finish10['points'] ?? 0) > 0, 'M22: the level 10 round trip finishes with positive points');
check(($m22Finish10['stats']['levelId'] ?? null) === 10, 'M22: the level 10 finish stats carry the level');
$checks++;

report($checks);
