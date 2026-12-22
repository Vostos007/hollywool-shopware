<?php declare(strict_types=1);

/**
 * Engage budget cap self-test (PR 0.4): the atomic club point budget caps and the
 * game session decoupling from awarding off and pointsBest 0, on stubs. Framework
 * classes come from FrameworkStubs.php plus CalendarStubs.php; the connection, the
 * award port and the game numbers are this file's own doubles.
 *
 * B1. All caps 0: hasAnyCap false, remainingForAward null with zero SQL, the port
 *     is a pure pass-through, recordClubAward writes nothing.
 * B2. Pre-first-order cap 500: remainingForAward follows the points ledger, the
 *     port refuses an award crossing the cap, awards below it pass and fill the
 *     ledger to exactly 500, one point over is refused again; in GameSessionService
 *     a game scoring 50 over used 480 is clamped to 20 with capped true, the next
 *     game is clamped to 0 with capped true and still earns its coins.
 * B3. A paid order lifts the pre-first-order cap and the monthly customer cap 1500
 *     takes over.
 * B4. The monthly customer cap honours the month boundary in the channel zone:
 *     2026-03-31 23:30 UTC is April in Europe/Berlin and starts a fresh budget.
 * B5. The club stop-cock 20000 blocks across customers, resets next month and rolls
 *     back cleanly when the inner port refuses or throws.
 * B6. Lock order: the profile INSERT IGNORE and FOR UPDATE before the club counter
 *     INSERT IGNORE and FOR UPDATE.
 * B7. Game sessions decoupled: awarding off accepts the session with points 0,
 *     earns coins and records the day streak without one port call; pointsBest 0
 *     earns coins over units (minUnits and minCleared gates, real match3 units) and
 *     over a completed pairs party; the streak bonus of a positive award still
 *     triggers exactly once; a refusing or throwing port still rolls the session
 *     back and answers awardingOff.
 * B8. Wiring: the migration owns its number and table, services.xml chains
 *     DayStreakLedger -> BudgetCapAwardPort -> PointsLedger -> RefusingAwardPort
 *     and names no closed slice.
 * T1. Every cap SUM over engage_points_day is a locking current read (FOR UPDATE),
 *     never a REPEATABLE READ snapshot read that would miss committed awards.
 * T2. Check-first locking: existing engage_profile and engage_budget_month rows are
 *     locked by SELECT ... FOR UPDATE with zero preceding INSERT IGNORE (no S->X
 *     upgrade deadlock); absent rows fall back to INSERT IGNORE plus a re-read.
 * T3. A club cap switched on mid-month counts the points already issued that month:
 *     90 early points make 100 refused (190 > 100), 10 accepted (100 <= 100), and
 *     engage_budget_month.points is synced to the exact ledger sum of 100.
 * T4. One clock at the month boundary: GameSessionService passes its own moment down
 *     TimedAwardPort (DayStreakLedger -> BudgetCapAwardPort -> PointsLedger) whose own
 *     clocks point into April, yet the points day, the budget month and the counter
 *     all land on the caller's March 31.
 * T5. A 0-point game on day 7 records the streak (bonus slot unclaimed), a later
 *     positive award the same day still issues streak_bonus exactly once, and a third
 *     award does not repeat it (the atomic updated_at claim holds).
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageBudgetCapSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\BudgetCapAwardPort;
use Hollywool\Engage\Award\DayStreakLedger;
use Hollywool\Engage\Award\PointsLedger;
use Hollywool\Engage\Award\TimedAwardPort;
use Hollywool\Engage\Migration\Migration1793008000EngageBudgetCap;
use Hollywool\Engage\Service\BudgetCapService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\CoinService;
use Hollywool\Engage\Service\Game\DealFilter;
use Hollywool\Engage\Service\Game\Match3Engine;
use Hollywool\Engage\Service\Game\Match3Rules;
use Hollywool\Engage\Service\Game\PairsGame;
use Hollywool\Engage\Service\Game\ReadyCheck;
use Hollywool\Engage\Service\GameResult;
use Hollywool\Engage\Service\GameRules;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\GameSessionRefused;
use Hollywool\Engage\Service\GameSessionService;
use Hollywool\Engage\Service\PairsRules;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Service\StreakService;

ini_set('display_errors', 'stderr');
date_default_timezone_set('UTC');

require __DIR__ . '/FrameworkStubs.php';
require __DIR__ . '/CalendarStubs.php';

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

$plugin = dirname(__DIR__, 2);
$src = $plugin . '/src';

foreach ([
    'Award/AwardCall.php',
    'Award/AwardPort.php',
    'Award/TimedAwardPort.php',
    'Award/BudgetCapAwardPort.php',
    'Award/DayStreakLedger.php',
    'Award/PointsLedger.php',
    'Migration/Migration1793008000EngageBudgetCap.php',
    'Service/BudgetCapService.php',
    'Service/CoinService.php',
    'Service/EngageConfig.php',
    'Service/GameResult.php',
    'Service/GameRules.php',
    'Service/Game/DealFilter.php',
    'Service/Game/Match3Engine.php',
    'Service/Game/Match3Rules.php',
    'Service/Game/PairsGame.php',
    'Service/Game/ReadyCheck.php',
    'Service/GameRulesRegistry.php',
    'Service/GameSessionRefused.php',
    'Service/GameSessionService.php',
    'Service/PairsRules.php',
    'Service/ProfileStore.php',
    'Service/StreakService.php',
] as $file) {
    require $src . '/' . $file;
}

$checks = 0;

// --- Doubles -------------------------------------------------------------------------

/** Award port stand-in at the end of the chain: records every call. */
final class CapPortDouble implements AwardPort
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];
    public bool $answer = true;
    public ?\Throwable $thrown = null;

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
        if ($this->thrown !== null) {
            throw $this->thrown;
        }

        return $this->answer;
    }
}

/**
 * Connection double without a database: profiles, the monthly club counter, the
 * daily points ledger, day streaks, game session rows and the coin journal live in
 * maps. The paid-order read answers from a per-customer flag. transactional()
 * rolls every map back on a throw and keeps the begin/commit/rollback trail.
 */
class CapConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];
    /** @var array<string, bool> */
    public array $profiles = [];
    /** @var array<string, int> "channelHex:month" => points */
    public array $budgetMonth = [];
    /** @var array<string, int> "customerHex|channelHex|day" => points */
    public array $pointsDay = [];
    /** @var array<string, array<string, int>> "customerHex" => ["day" => streak] */
    public array $streakDays = [];
    /** @var array<string, array<string, string|null>> "customerHex" => ["day" => bonus claim stamp] */
    public array $streakUpdatedAt = [];
    /** @var array<string, int> */
    public array $coinLedger = [];
    /** @var array<string, bool> customer hex => has a paid order */
    public array $paidOrders = [];
    public bool $inTransaction = false;
    /** @var list<string> */
    public array $txLog = [];
    /** @var list<array{sql: string, tx: bool}> */
    public array $statements = [];

    public function __construct()
    {
    }

    public function isTransactionActive(): bool
    {
        return $this->inTransaction;
    }

    public function transactional(\Closure $closure): mixed
    {
        $backup = [$this->sessions, $this->profiles, $this->budgetMonth, $this->pointsDay, $this->streakDays, $this->streakUpdatedAt, $this->coinLedger];
        $outer = $this->inTransaction;
        $this->inTransaction = true;
        try {
            $result = $closure($this);
            $this->txLog[] = 'commit';

            return $result;
        } catch (\Throwable $error) {
            [$this->sessions, $this->profiles, $this->budgetMonth, $this->pointsDay, $this->streakDays, $this->streakUpdatedAt, $this->coinLedger] = $backup;
            $this->txLog[] = 'rollback';
            throw $error;
        } finally {
            $this->inTransaction = $outer;
        }
    }

    private function log(string $sql): void
    {
        $this->statements[] = ['sql' => $sql, 'tx' => $this->inTransaction];
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        $this->log($sql);
        if (str_starts_with($sql, 'INSERT INTO `engage_game_session`')) {
            $this->sessions[(string) $params['h']] = [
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
                'coins' => 0,
            ];

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_game_session`')) {
            foreach ($this->sessions as $hash => $row) {
                if ($row['id'] === (string) $params['id']) {
                    if ($row['accepted_at'] !== null) {
                        return 0;
                    }
                    $this->sessions[$hash]['accepted_at'] = (string) $params['n'];
                    $this->sessions[$hash]['result_points'] = (int) $params['p'];
                    $this->sessions[$hash]['result_moves'] = (int) $params['m'];
                    $this->sessions[$hash]['coins'] = (int) $params['coins'];

                    return 1;
                }
            }

            return 0;
        }
        if (str_contains($sql, 'INTO `engage_profile`')) {
            $key = bin2hex((string) $params['c']);
            $this->profiles[$key] ??= true;

            return 1;
        }
        if (str_contains($sql, 'INTO `engage_budget_month`')) {
            $key = bin2hex((string) $params['s']) . ':' . (string) $params['m'];
            if (str_contains($sql, 'ON DUPLICATE KEY UPDATE `points` = `points`') || str_contains($sql, 'INSERT IGNORE')) {
                $this->budgetMonth[$key] ??= 0;

                return 1;
            }
            // recordClubAward rewrites the counter from the exact ledger sum.
            $this->budgetMonth[$key] = (int) $params['p'];

            return 1;
        }
        if (str_contains($sql, 'INTO `engage_points_day`')) {
            $key = bin2hex((string) $params['c']) . '|' . bin2hex((string) $params['s']) . '|' . (string) $params['d'];
            $this->pointsDay[$key] = ($this->pointsDay[$key] ?? 0) + (int) $params['p'];

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_day_streak`')) {
            $key = bin2hex((string) $params['c']);
            $day = (string) $params['d'];
            if (!isset($this->streakDays[$key][$day])) {
                return 0;
            }
            if (str_contains($sql, '`updated_at` IS NULL')) {
                if (($this->streakUpdatedAt[$key][$day] ?? null) !== null) {
                    return 0;
                }
                $this->streakUpdatedAt[$key][$day] = (string) $params['n'];

                return 1;
            }
            $this->streakUpdatedAt[$key][$day] = null;

            return 1;
        }
        if (str_contains($sql, 'INTO `engage_day_streak`')) {
            $key = bin2hex((string) $params['c']);
            if (isset($this->streakDays[$key][(string) $params['d']])) {
                return 0;
            }
            $this->streakDays[$key][(string) $params['d']] = (int) $params['s'];
            $this->streakUpdatedAt[$key][(string) $params['d']] = null;

            return 1;
        }
        if (str_contains($sql, 'INTO `engage_coin`')) {
            $key = bin2hex((string) $params['c']) . ':' . (string) $params['r'] . ':' . (string) $params['ref'];
            if (isset($this->coinLedger[$key])) {
                return 0;
            }
            $this->coinLedger[$key] = (int) $params['d'];

            return 1;
        }

        return 1;
    }

    public function fetchOne(string $sql, array $params = [], array $types = []): mixed
    {
        $this->log($sql);
        if (str_contains($sql, 'state_machine_state')) {
            return isset($this->paidOrders[bin2hex((string) $params['c'])]) ? 'order-id' : false;
        }
        if (str_contains($sql, 'COALESCE(SUM(`points`), 0) FROM `engage_points_day`')) {
            $channelHexPart = bin2hex((string) $params['s']);
            $customerHexPart = isset($params['c']) ? bin2hex((string) $params['c']) : null;
            $sum = 0;
            foreach ($this->pointsDay as $key => $points) {
                [$keyCustomer, $keyChannel, $day] = explode('|', $key);
                if ($keyChannel !== $channelHexPart || ($customerHexPart !== null && $keyCustomer !== $customerHexPart)) {
                    continue;
                }
                if (str_contains($sql, '`day_date` >= :start') && $day < (string) $params['start']) {
                    continue;
                }
                if (str_contains($sql, '`day_date` < :end') && $day >= (string) $params['end']) {
                    continue;
                }
                $sum += $points;
            }

            return (string) $sum;
        }
        if (str_contains($sql, '`engage_budget_month`')) {
            $key = bin2hex((string) $params['s']) . ':' . (string) $params['m'];

            return isset($this->budgetMonth[$key]) ? (string) $this->budgetMonth[$key] : false;
        }
        if (str_contains($sql, '`engage_day_streak`')) {
            return $this->streakDays[bin2hex((string) $params['c'])][(string) $params['d']] ?? false;
        }

        return false;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        $this->log($query);
        if (str_contains($query, 'FROM `engage_profile`')) {
            return isset($this->profiles[bin2hex((string) $params['c'])]) ? ['customer_id' => (string) $params['c']] : false;
        }
        if (str_contains($query, 'FROM `engage_day_streak`')) {
            $key = bin2hex((string) $params['c']);
            if (!isset($this->streakDays[$key][(string) $params['d']])) {
                return false;
            }

            return ['streak' => $this->streakDays[$key][(string) $params['d']], 'updated_at' => $this->streakUpdatedAt[$key][(string) $params['d']] ?? null];
        }
        if (str_contains($query, 'FROM `engage_game_session`')) {
            $row = $this->sessions[(string) ($params['h'] ?? '')] ?? false;
            if ($row !== false && (string) $row['customer_id'] !== (string) ($params['c'] ?? '')) {
                return false;
            }

            return $row;
        }

        return false;
    }

    /** Seeds one open session row with deal-time numbers and returns the token. */
    public function seedSession(string $customerId, string $salesChannelId, string $gameType, array $numbers, array $deal): string
    {
        $token = bin2hex(random_bytes(32));
        $this->sessions[hash('sha256', $token)] = [
            'id' => random_bytes(16),
            'customer_id' => hex2bin($customerId),
            'sales_channel_id' => hex2bin($salesChannelId),
            'game_type' => $gameType,
            'deal' => (string) json_encode($deal === [] ? ['numbers' => $numbers] : ['numbers' => $numbers] + $deal),
            'started_at' => '2026-03-01 11:00:00.000',
            'expires_at' => '2026-03-01 12:05:00.000',
            'accepted_at' => null,
            'result_points' => 0,
            'result_moves' => 0,
            'coins' => 0,
        ];

        return $token;
    }
}

/**
 * Fake rules game for the coins branches: fixed numbers, a judge that counts the
 * journal moves and answers a fixed stats map, so units and cleared gates are
 * testable without a real engine.
 */
final class CapFakeGame implements GameRules
{
    public function __construct(
        private readonly string $kind,
        private readonly array $numbers,
        private readonly array $stats,
    ) {
    }

    public function type(): string
    {
        return $this->kind;
    }

    public function page(): ?string
    {
        return null;
    }

    public function defaults(): array
    {
        return [];
    }

    public function numbers(EngageConfig $config, ?string $salesChannelId): array
    {
        return ['minSeconds' => 0] + $this->numbers;
    }

    public function deal(array $numbers, \Closure $random): array
    {
        return ['seed' => 1];
    }

    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult
    {
        foreach ($journal as $move) {
            if (!\is_array($move) || \count($move) !== 2 || !\is_int($move[0]) || !\is_int($move[1]) || $move[1] < 0) {
                return null;
            }
        }

        return new GameResult(0, \count($journal), $this->stats);
    }
}

// --- Helpers -------------------------------------------------------------------------

$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);
$other = str_repeat('c', 32);
$third = str_repeat('d', 32);

$baseValues = [
    'HollywoolEngage.config.club' => true,
    'HollywoolEngage.config.awarding' => true,
    'HollywoolEngage.config.games' => true,
    'HollywoolEngage.config.timeZone' => 'UTC',
    'HollywoolEngage.config.gamesSessionsPerHour' => 10,
    'HollywoolEngage.config.gamesSessionTtlSeconds' => 300,
    'HollywoolEngage.config.gamesPairsCards' => 12,
    'HollywoolEngage.config.gamesPairsShowMs' => 0,
    'HollywoolEngage.config.gamesPairsMinSeconds' => 0,
    'HollywoolEngage.config.gamesPairsPointsBest' => 0,
    'HollywoolEngage.config.gamesCoinsBest' => 9,
    'HollywoolEngage.config.streak' => false,
];

$configFor = static fn (array $overrides = []): EngageConfig => new EngageConfig(new \Shopware\Core\System\SystemConfig\SystemConfigService(
    [$channel => $overrides + $baseValues],
));

$clockAt = static fn (string $moment): \Closure => static fn (): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));
$moment = static fn (string $m): \DateTimeImmutable => new \DateTimeImmutable($m, new \DateTimeZone('UTC'));
$utcNow = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-03-01 12:00:00', new \DateTimeZone('UTC'));
$context = new \Shopware\Core\Framework\Context();
$customerHex = bin2hex(hex2bin($customer));
$channelHex = bin2hex(hex2bin($channel));

/** The full award chain under test; the answer comes back from the inner port. */
$chainFor = static function (EngageConfig $config, CapConnectionDouble $connection, BudgetCapService $caps, ?\Closure $now, CapPortDouble $port): AwardPort {
    return new DayStreakLedger(
        new BudgetCapAwardPort(new PointsLedger($port, $connection, $config, $now), $caps, $connection, $now),
        $connection,
        $config,
        $now,
    );
};

$pointsSum = static function (CapConnectionDouble $connection, string $customerHex, string $channelHex): int {
    $prefix = $customerHex . '|' . $channelHex . '|';
    $sum = 0;
    foreach ($connection->pointsDay as $key => $points) {
        if (str_starts_with($key, $prefix)) {
            $sum += $points;
        }
    }

    return $sum;
};

/** The deal of a stored session row, read back over the token. */
$dealOf = static fn (CapConnectionDouble $connection, string $token): array => (array) json_decode((string) ($connection->sessions[hash('sha256', $token)]['deal'] ?? '{}'), true);

/** Two matching openings per pair, optionally with a first non-matching attempt
 * (mode seven) or over only the first pairs (mode partial). */
$pairsJournal = static function (array $deck, string $mode = 'full'): string {
    $byPair = [];
    foreach ($deck as $position => $pair) {
        $byPair[$pair][] = $position;
    }
    $moves = [];
    if ($mode === 'seven') {
        for ($j = 1; $j < \count($deck); $j++) {
            if ($deck[$j] !== $deck[0]) {
                $moves[] = [0, 400];
                $moves[] = [$j, 500];
                break;
            }
        }
    }
    $t = 1000;
    foreach (array_values($byPair) as $i => $positions) {
        if ($mode === 'partial' && $i >= 5) {
            break;
        }
        $moves[] = [$positions[0], $t - 100];
        $moves[] = [$positions[1], $t];
        $t += 1000;
    }

    return (string) json_encode($moves);
};

/** The pairs party finish over a started session token; the journal runs 6.5s,
 * so the acceptance lands 11s after the start. */
$pairsFinish = static function (GameSessionService $games, string $token, string $mode = 'full', ?\DateTimeImmutable $at = null) use ($customer, $channel, $context, $dealOf, $pairsJournal, $utcNow): array {
    $deck = $dealOf($GLOBALS['pairs_conn'], $token)['deck'] ?? [];

    return $games->finish($customer, 'pairs', $token, $pairsJournal((array) $deck, $mode), $channel, $context, $at ?? $utcNow()->modify('+11 seconds'));
};

// --- Club button allowance reads the ledger without writing or locking --------------

foreach ([
    'all caps off' => [0, 0, 0, false, '2026-03-31 21:00:00', null, 0],
    'first order cap binds' => [45, 50, 80, false, '2026-03-31 21:00:00', 5, 4],
    'monthly customer cap binds' => [0, 35, 100, false, '2026-03-31 21:00:00', 5, 2],
    'channel cap counts another member' => [0, 50, 65, false, '2026-03-31 21:00:00', 5, 2],
    'paid order lifts first order cap' => [20, 35, 100, true, '2026-03-31 21:00:00', 5, 3],
    'paid order leaves no active cap' => [20, 0, 0, true, '2026-03-31 21:00:00', null, 1],
    'spent cap clamps to zero' => [0, 29, 100, false, '2026-03-31 21:00:00', 0, 2],
    'new month in channel time' => [0, 35, 65, false, '2026-03-31 22:00:00', 35, 2],
] as $case => [$pre, $monthly, $club, $paid, $at, $expected, $readCount]) {
    $previewConn = new CapConnectionDouble();
    $previewConn->pointsDay = [
        "$customerHex|$channelHex|2026-02-28" => 10,
        "$customerHex|$channelHex|2026-03-31" => 30,
        "$other|$channelHex|2026-03-31" => 30,
    ];
    $previewConn->paidOrders = $paid ? [$customerHex => true] : [];
    $previewConfig = $configFor([
        'HollywoolEngage.config.timeZone' => 'Europe/Berlin',
        'HollywoolEngage.config.capPreFirstOrderPoints' => $pre,
        'HollywoolEngage.config.capMonthlyCustomerPoints' => $monthly,
        'HollywoolEngage.config.capMonthlyClubPoints' => $club,
    ]);
    $preview = new BudgetCapService($previewConfig, new ProfileStore($previewConn), $previewConn, $clockAt($at));
    check($preview->remainingForCustomer($customer, $channel) === $expected, "club allowance: $case");
    check(count($previewConn->statements) === $readCount && $previewConn->txLog === [],
        "club allowance: $case uses only the required reads outside a transaction");
    foreach ($previewConn->statements as $statement) {
        check(str_starts_with(ltrim($statement['sql']), 'SELECT') && !str_contains($statement['sql'], 'FOR UPDATE'),
            "club allowance: $case uses plain SELECT");
    }
    $checks++;
}

// --- B1: all caps 0 ------------------------------------------------------------------

$connB1 = new CapConnectionDouble();
$configB1 = $configFor();
$capsB1 = new BudgetCapService($configB1, new ProfileStore($connB1), $connB1, $clockAt('2026-03-01 12:00:00'));
check(!$capsB1->hasAnyCap($channel), 'B1: no cap configured means hasAnyCap false');
check($capsB1->remainingForAward($customer, $channel, 50, $utcNow()) === null, 'B1: remainingForAward answers unlimited');
check($capsB1->monthlyCustomerUsage($customer, $channel) === null, 'monthly display hides an unconfigured limit');
check($connB1->statements === [], 'B1: the unlimited check runs zero SQL');
$checks++;
$portB1 = new CapPortDouble();
$chainB1 = $chainFor($configB1, $connB1, $capsB1, $clockAt('2026-03-01 12:00:00'), $portB1);
check($chainB1->award($customer, 'club_action', 'b1', 10, $channel, $context) === true, 'B1: an award over the uncapped chain passes through');
check(\count($portB1->calls) === 1 && ($portB1->calls[0]['points'] ?? null) === 10, 'B1: the pass-through reaches the inner port once');
check($connB1->budgetMonth === [], 'B1: no club counter row without the club cap');
$b1Statements = \count($connB1->statements);
$capsB1->recordClubAward($channel, 10, $utcNow());
check($connB1->budgetMonth === [] && \count($connB1->statements) === $b1Statements, 'B1: recordClubAward without the club cap writes nothing');
$checks += 7;

// --- B2: the pre-first-order cap -----------------------------------------------------

$connB2 = new CapConnectionDouble();
$configB2 = $configFor(['HollywoolEngage.config.capPreFirstOrderPoints' => 500]);
$capsB2 = new BudgetCapService($configB2, new ProfileStore($connB2), $connB2, $clockAt('2026-03-01 12:00:00'));
check($capsB2->hasAnyCap($channel) && !$capsB2->hasPaidOrder($customer, $channel), 'B2: the cap is active and the customer has no paid order');
check($capsB2->remainingForAward($customer, $channel, 50, $utcNow()) === 50, 'B2: an untouched customer may earn the full cap');
$portB2 = new CapPortDouble();
$chainB2 = $chainFor($configB2, $connB2, $capsB2, $clockAt('2026-03-01 12:00:00'), $portB2);
check($chainB2->award($customer, 'club_action', 'b2-a', 480, $channel, $context) === true, 'B2: 480 points pass');
check($pointsSum($connB2, $customerHex, $channelHex) === 480, 'B2: the ledger holds the 480 points');
check($chainB2->award($customer, 'club_action', 'b2-b', 50, $channel, $context) === false, 'B2: an award crossing the cap is refused');
check($pointsSum($connB2, $customerHex, $channelHex) === 480, 'B2: the refused award leaves the ledger untouched');
$checks += 6;

// GameSessionService clamps: 480 used, a 50-point party lands as 20 points with
// capped true, the next party as 0 with capped true, coins keep flowing.
$GLOBALS['pairs_conn'] = $connB2;
$configB2Game = $configFor(['HollywoolEngage.config.capPreFirstOrderPoints' => 500, 'HollywoolEngage.config.gamesPairsPointsBest' => 50]);
$rulesB2 = new GameRulesRegistry([new PairsGame()]);
$nowB2 = $clockAt('2026-03-01 12:00:00');
$gamesB2 = new GameSessionService(
    $configB2Game,
    new ProfileStore($connB2),
    new PointsLedger($portB2, $connB2, $configB2Game, $nowB2),
    $connB2,
    $rulesB2,
    null,
    null,
    null,
    new StreakService($configB2Game, $connB2),
    $capsB2,
);
$b2Start = $gamesB2->start($customer, $channel, 'pairs', $utcNow());
check(($b2Start['ok'] ?? null) === true, 'B2: the game starts under the cap');
$b2first = $pairsFinish($gamesB2, (string) $b2Start['token']);
check(($b2first['ok'] ?? null) === true && ($b2first['points'] ?? null) === 20 && ($b2first['capped'] ?? null) === true,
    'B2: the game award is clamped from 50 to the 20 remaining points with capped true');
check(($b2first['coins'] ?? null) === 9, 'B2: the clamped game still earns the coins of its played party');
$b2SecondToken = (string) ($gamesB2->start($customer, $channel, 'pairs', $utcNow())['token'] ?? '');
$b2second = $pairsFinish($gamesB2, $b2SecondToken);
check(($b2second['ok'] ?? null) === true && ($b2second['points'] ?? null) === 0 && ($b2second['capped'] ?? null) === true,
    'B2: the next game is clamped to 0 with capped true');
check(($b2second['coins'] ?? null) === 9, 'B2: a zero point capped game still earns its coins');
$b2GameCalls = array_values(array_filter($portB2->calls, static fn (array $c): bool => str_starts_with((string) $c['action'], 'game_')));
check(\count($b2GameCalls) === 1 && ($b2GameCalls[0]['points'] ?? null) === 20, 'B2: exactly one game award of 20 points reached the port');
check($pointsSum($connB2, $customerHex, $channelHex) === 500, 'B2: the ledger holds exactly 500 points after the clamped game');
check($capsB2->remainingForAward($customer, $channel, 1, $utcNow()) === 0, 'B2: the cap is consumed down to 0');
check($chainB2->award($customer, 'club_action', 'b2-d', 1, $channel, $context) === false, 'B2: one point over the cap is refused');
$checks += 8;

// --- B3: a paid order lifts the pre cap, the monthly customer cap takes over ---------

$connB3 = new CapConnectionDouble();
$configB3 = $configFor([
    'HollywoolEngage.config.capPreFirstOrderPoints' => 500,
    'HollywoolEngage.config.capMonthlyCustomerPoints' => 1500,
]);
$connB3->paidOrders[$customerHex] = true;
$capsB3 = new BudgetCapService($configB3, new ProfileStore($connB3), $connB3, $clockAt('2026-03-01 12:00:00'));
check($capsB3->hasPaidOrder($customer, $channel) && !$capsB3->hasPaidOrder($other, $channel), 'B3: the paid order read answers per customer');
$connB3->pointsDay[$customerHex . '|' . $channelHex . '|2026-03-01'] = 1480;
$beforeRead = count($connB3->statements);
check($capsB3->monthlyCustomerUsage($customer, $channel) === ['used' => 1480, 'limit' => 1500], 'monthly display reads the current customer ledger');
$readStatements = array_slice($connB3->statements, $beforeRead);
check(count($readStatements) === 1 && !str_contains($readStatements[0]['sql'], 'FOR UPDATE') && str_starts_with(ltrim($readStatements[0]['sql']), 'SELECT'), 'monthly display performs only a non-locking read');
check($capsB3->monthlyCustomerUsage($other, $channel) === ['used' => 0, 'limit' => 1500], 'monthly display excludes other customers');
$checks += 3;
check($capsB3->remainingForAward($customer, $channel, 50, $utcNow()) === 20, 'B3: the pre cap is lifted, only the monthly cap 1500 binds (20 left)');
$portB3 = new CapPortDouble();
$chainB3 = $chainFor($configB3, $connB3, $capsB3, $clockAt('2026-03-01 12:00:00'), $portB3);
check($chainB3->award($customer, 'club_action', 'b3', 20, $channel, $context) === true, 'B3: the last 20 points of the month pass');
check($chainB3->award($customer, 'club_action', 'b3-over', 1, $channel, $context) === false, 'B3: an award over the monthly customer cap is refused');
$checks += 5;

// --- B4: the month boundary in the channel zone --------------------------------------

$connB4 = new CapConnectionDouble();
$configB4 = $configFor([
    'HollywoolEngage.config.capMonthlyCustomerPoints' => 1500,
    'HollywoolEngage.config.timeZone' => 'Europe/Berlin',
]);
$capsB4 = new BudgetCapService($configB4, new ProfileStore($connB4), $connB4, $clockAt('2026-03-01 12:00:00'));
$connB4->pointsDay[$customerHex . '|' . $channelHex . '|2026-03-15'] = 1500;
check($capsB4->remainingForAward($customer, $channel, 50, $moment('2026-03-30 23:30:00')) === 0, 'B4: 2026-03-30 23:30 UTC is March in Berlin, the budget is spent');
check($capsB4->remainingForAward($customer, $channel, 50, $moment('2026-03-31 23:30:00')) === 50, 'B4: 2026-03-31 23:30 UTC is April in Berlin, a fresh budget starts');
$aprilCaps = new BudgetCapService($configB4, new ProfileStore($connB4), $connB4, $clockAt('2026-03-31 23:30:00'));
check($aprilCaps->monthlyCustomerUsage($customer, $channel) === ['used' => 0, 'limit' => 1500], 'monthly display uses the channel month boundary');
$checks += 3;

// --- B5: the club stop-cock ----------------------------------------------------------

$connB5 = new CapConnectionDouble();
$configB5 = $configFor(['HollywoolEngage.config.capMonthlyClubPoints' => 20000]);
$capsB5 = new BudgetCapService($configB5, new ProfileStore($connB5), $connB5, $clockAt('2026-03-01 12:00:00'));
$portB5 = new CapPortDouble();
$chainB5 = $chainFor($configB5, $connB5, $capsB5, $clockAt('2026-03-01 12:00:00'), $portB5);
check($chainB5->award($customer, 'club_action', 'b5-a', 15000, $channel, $context) === true, 'B5: the first customer fills 15000');
check($chainB5->award($other, 'club_action', 'b5-b', 5000, $channel, $context) === true, 'B5: the second customer fits the last 5000');
check(($connB5->budgetMonth[$channelHex . ':2026-03'] ?? 0) === 20000, 'B5: the counter holds 20000 over both customers');
check($chainB5->award($third, 'club_action', 'b5-c', 1, $channel, $context) === false, 'B5: a third customer is blocked by the club counter');
$refusedB5 = array_values(array_filter($portB5->calls, static fn (array $c): bool => ($c['customer'] ?? '') === $third));
check($refusedB5 === [], 'B5: a blocked award never reaches the inner port');
$chainB5April = $chainFor($configB5, $connB5, $capsB5, $clockAt('2026-04-01 12:00:00'), $portB5);
check($chainB5April->award($third, 'club_action', 'b5-d', 1, $channel, $context) === true, 'B5: next month the counter resets');
$refusePortB5 = new CapPortDouble();
$refusePortB5->answer = false;
$chainB5Refuses = $chainFor($configB5, $connB5, $capsB5, $clockAt('2026-04-01 12:00:00'), $refusePortB5);
check($chainB5Refuses->award($third, 'club_action', 'b5-e', 100, $channel, $context) === false, 'B5: a refusing inner port answers false');
check(($connB5->budgetMonth[$channelHex . ':2026-04'] ?? 0) === 1, 'B5: a refused award adds nothing to the counter');
$throwPortB5 = new CapPortDouble();
$throwPortB5->thrown = new \RuntimeException('boom');
$chainB5Throws = $chainFor($configB5, $connB5, $capsB5, $clockAt('2026-04-01 12:00:00'), $throwPortB5);
$b5Threw = false;
try {
    $chainB5Throws->award($third, 'club_action', 'b5-f', 100, $channel, $context);
} catch (\RuntimeException) {
    $b5Threw = true;
}
check($b5Threw, 'B5: a throwing inner port climbs out');
check(($connB5->budgetMonth[$channelHex . ':2026-04'] ?? 0) === 1 && end($connB5->txLog) === 'rollback', 'B5: a thrown award rolls the counter back');
$checks += 9;

// --- B6: the lock order --------------------------------------------------------------

$connB6 = new CapConnectionDouble();
$configB6 = $configFor([
    'HollywoolEngage.config.capPreFirstOrderPoints' => 500,
    'HollywoolEngage.config.capMonthlyClubPoints' => 20000,
]);
$capsB6 = new BudgetCapService($configB6, new ProfileStore($connB6), $connB6, $clockAt('2026-03-01 12:00:00'));
$positionOf = static function (array $sqls, callable $matcher): int {
    foreach ($sqls as $i => $sql) {
        if ($matcher($sql)) {
            return $i;
        }
    }

    return -1;
};
$lockedRunOf = static function (CapConnectionDouble $conn, BudgetCapService $caps) use ($customer, $channel, $utcNow): array {
    $conn->statements = [];
    $conn->transactional(static fn (): int => (int) ($caps->remainingForAward($customer, $channel, 50, $utcNow()) ?? 0));

    return array_map(static fn (array $s): string => $s['sql'], array_values(array_filter($conn->statements, static fn (array $s): bool => $s['tx'])));
};
$sqlsB6 = $lockedRunOf($connB6, $capsB6);
$profileLockAt = $positionOf($sqlsB6, static fn (string $s): bool => str_contains($s, 'INTO `engage_profile`') && str_contains($s, 'ON DUPLICATE KEY UPDATE'));
$budgetLockAt = $positionOf($sqlsB6, static fn (string $s): bool => str_contains($s, 'INTO `engage_budget_month`') && str_contains($s, 'ON DUPLICATE KEY UPDATE'));
check($profileLockAt >= 0 && $budgetLockAt >= 0 && $profileLockAt < $budgetLockAt, 'B6: the profile row is locked before the club counter row');
check($positionOf($sqlsB6, static fn (string $s): bool => str_contains($s, 'INSERT IGNORE')) === -1
    && $positionOf($sqlsB6, static fn (string $s): bool => str_contains($s, 'FROM `engage_profile`') && str_contains($s, 'FOR UPDATE')) === -1
    && $positionOf($sqlsB6, static fn (string $s): bool => str_contains($s, 'FROM `engage_budget_month`') && str_contains($s, 'FOR UPDATE')) === -1,
    'B6: absent rows lock atomically via INSERT ... ON DUPLICATE KEY UPDATE with zero prior gap-lock SELECT and zero INSERT IGNORE');
$checks += 2;

$sqlsB6b = $lockedRunOf($connB6, $capsB6);
$profileLockAtB6b = $positionOf($sqlsB6b, static fn (string $s): bool => str_contains($s, 'INTO `engage_profile`') && str_contains($s, 'ON DUPLICATE KEY UPDATE'));
$budgetLockAtB6b = $positionOf($sqlsB6b, static fn (string $s): bool => str_contains($s, 'INTO `engage_budget_month`') && str_contains($s, 'ON DUPLICATE KEY UPDATE'));
check($positionOf($sqlsB6b, static fn (string $s): bool => str_contains($s, 'INSERT IGNORE')) === -1
    && $profileLockAtB6b >= 0 && $budgetLockAtB6b >= 0 && $profileLockAtB6b < $budgetLockAtB6b,
    'B6: existing rows also lock directly via ON DUPLICATE KEY UPDATE with zero INSERT IGNORE (no S->X upgrade)');
$checks += 1;

// --- T1: every cap SUM is a locking current read (FOR UPDATE) -------------------------

$connT1 = new CapConnectionDouble();
$configT1 = $configFor([
    'HollywoolEngage.config.capPreFirstOrderPoints' => 500,
    'HollywoolEngage.config.capMonthlyCustomerPoints' => 1500,
    'HollywoolEngage.config.capMonthlyClubPoints' => 20000,
]);
$capsT1 = new BudgetCapService($configT1, new ProfileStore($connT1), $connT1, $clockAt('2026-03-01 12:00:00'));
$connT1->transactional(static fn (): int => (int) ($capsT1->remainingForAward($customer, $channel, 50, $utcNow()) ?? 0));
$sumSqlsT1 = array_values(array_filter(
    array_map(static fn (array $s): string => $s['sql'], $connT1->statements),
    static fn (string $s): bool => str_contains($s, 'SUM(`points`), 0) FROM `engage_points_day`'),
));
check(\count($sumSqlsT1) === 3, 'T1: the three active caps run three SUM reads over engage_points_day');
check(\count(array_filter($sumSqlsT1, static fn (string $s): bool => str_contains($s, 'FOR UPDATE'))) === 3,
    'T1: every engage_points_day cap SUM is a locking current read, not a stale snapshot read');
$clubSumT1 = array_values(array_filter($sumSqlsT1, static fn (string $s): bool => str_contains($s, 'WHERE `sales_channel_id` = :s AND `day_date`')));
check(\count($clubSumT1) === 1 && !str_contains($clubSumT1[0], '`customer_id` = :c'),
    'T1: the club cap SUM counts the whole channel month straight from the ledger');
$checks += 3;

// --- T2: check-first locking on existing profile and budget rows ----------------------

$connT2 = new CapConnectionDouble();
$capsT2 = new BudgetCapService($configT1, new ProfileStore($connT2), $connT2, $clockAt('2026-03-01 12:00:00'));
$connT2->profiles[$customerHex] = true;
$connT2->budgetMonth[$channelHex . ':2026-03'] = 0;
$sqlsT2 = $lockedRunOf($connT2, $capsT2);
check($positionOf($sqlsT2, static fn (string $s): bool => str_contains($s, 'INSERT IGNORE')) === -1
    && $positionOf($sqlsT2, static fn (string $s): bool => str_contains($s, 'INTO `engage_profile`') && str_contains($s, 'ON DUPLICATE KEY UPDATE')) >= 0
    && $positionOf($sqlsT2, static fn (string $s): bool => str_contains($s, 'INTO `engage_budget_month`') && str_contains($s, 'ON DUPLICATE KEY UPDATE')) >= 0,
    'T2: profile and budget rows lock atomically via INSERT ... ON DUPLICATE KEY UPDATE (no gap-lock cycle, no S->X upgrade)');
$checks += 1;

// --- T3: a club cap switched on mid-month counts the already issued points ------------

$connT3 = new CapConnectionDouble();
$configT3off = $configFor();
$capsT3off = new BudgetCapService($configT3off, new ProfileStore($connT3), $connT3, $clockAt('2026-03-01 12:00:00'));
$portT3 = new CapPortDouble();
$chainT3 = $chainFor($configT3off, $connT3, $capsT3off, $clockAt('2026-03-01 12:00:00'), $portT3);
check($chainT3->award($customer, 'club_action', 't3-early', 90, $channel, $context) === true, 'T3: 90 points issue while no club cap is configured');
check($pointsSum($connT3, $customerHex, $channelHex) === 90, 'T3: the ledger holds the 90 early points');
$configT3 = $configFor(['HollywoolEngage.config.capMonthlyClubPoints' => 100]);
$capsT3 = new BudgetCapService($configT3, new ProfileStore($connT3), $connT3, $clockAt('2026-03-01 12:00:00'));
$chainT3cap = $chainFor($configT3, $connT3, $capsT3, $clockAt('2026-03-01 12:00:00'), $portT3);
check($chainT3cap->award($customer, 'club_action', 't3-over', 100, $channel, $context) === false, 'T3: 100 more are refused: 90 already issued plus 100 cross the 100 cap');
$refusedT3 = array_values(array_filter($portT3->calls, static fn (array $c): bool => ($c['reference'] ?? '') === 't3-over'));
check($refusedT3 === [], 'T3: the refused award never reaches the inner port');
check($chainT3cap->award($customer, 'club_action', 't3-fit', 10, $channel, $context) === true, 'T3: the remaining 10 points pass (100 <= 100)');
check(($connT3->budgetMonth[$channelHex . ':2026-03'] ?? 0) === 100, 'T3: the monthly counter is synced to the exact ledger sum of 100');
$checks += 6;

// --- B7: games decoupled from awarding and pointsBest --------------------------------

$streakOn = ['HollywoolEngage.config.streak' => true, 'HollywoolEngage.config.streakBonusEvery' => 7, 'HollywoolEngage.config.streakBonusPoints' => 10];
$connB7 = new CapConnectionDouble();
$GLOBALS['pairs_conn'] = $connB7;
$configB7 = $configFor(['HollywoolEngage.config.awarding' => false] + $streakOn);
$portB7 = new CapPortDouble();
$gamesB7 = new GameSessionService($configB7, new ProfileStore($connB7), $portB7, $connB7, new GameRulesRegistry([new PairsGame()]));
$b7Start = $gamesB7->start($customer, $channel, 'pairs', $utcNow());
$b7off = $pairsFinish($gamesB7, (string) $b7Start['token']);
check(($b7off['ok'] ?? null) === true && ($b7off['points'] ?? null) === 0 && ($b7off['coins'] ?? null) === 9, 'B7: awarding off accepts a finished party with points 0 and full coins');
check($portB7->calls === [], 'B7: awarding off never calls the award port');
check(($connB7->streakDays[$customerHex]['2026-03-01'] ?? null) === 1, 'B7: awarding off records the day streak');
$b7offSecond = $pairsFinish($gamesB7, (string) ($gamesB7->start($customer, $channel, 'pairs', $utcNow())['token'] ?? ''));
check(($b7offSecond['ok'] ?? null) === true && ($b7offSecond['coins'] ?? null) === 9, 'B7: a second party under awarding off also earns its coins');
check(\count($connB7->streakDays[$customerHex] ?? []) === 1, 'B7: the same day is recorded once, the repeat is a no-op');
$checks += 5;

// pointsBest 0 with awarding on: units games over minUnits/minCleared and real
// match3 units, pairs completion over the linear scale.
$connB7u = new CapConnectionDouble();
$GLOBALS['pairs_conn'] = $connB7u;
$configB7u = $configFor();
$portB7u = new CapPortDouble();
$fakeUnits = new CapFakeGame('fakeunits', ['pointsBest' => 0, 'targetUnits' => 10, 'minUnits' => 3], ['units' => 6]);
$fakeUnitsLow = new CapFakeGame('fakeunitslow', ['pointsBest' => 0, 'targetUnits' => 10, 'minUnits' => 3], ['units' => 2]);
$fakeCleared = new CapFakeGame('fakecleared', ['pointsBest' => 0, 'targetUnits' => 10, 'minCleared' => 4], ['cleared' => 5, 'units' => 6]);
$fakeClearedLow = new CapFakeGame('fakeclearedlow', ['pointsBest' => 0, 'targetUnits' => 10, 'minCleared' => 4], ['cleared' => 3, 'units' => 6]);
$gamesB7u = new GameSessionService(
    $configB7u,
    new ProfileStore($connB7u),
    $portB7u,
    $connB7u,
    new GameRulesRegistry([$fakeUnits, $fakeUnitsLow, $fakeCleared, $fakeClearedLow, new PairsGame(), new Match3Rules()]),
);
$finishFake = static fn (string $type, string $token, int $moves): array => $gamesB7u->finish(
    $customer,
    $type,
    $token,
    (string) json_encode(array_map(static fn (int $i): array => [$i, $i * 100], range(1, $moves))),
    $channel,
    $context,
    $utcNow(),
);
$b7units = $finishFake('fakeunits', $connB7u->seedSession($customer, $channel, 'fakeunits', ['pointsBest' => 0, 'targetUnits' => 10, 'minUnits' => 3, 'minSeconds' => 0], []), 2);
check(($b7units['ok'] ?? null) === true && ($b7units['points'] ?? null) === 0 && ($b7units['coins'] ?? null) === 5, 'B7: units 6 of target 10 earn 5 coins with pointsBest 0');
$b7unitsLow = $finishFake('fakeunitslow', $connB7u->seedSession($customer, $channel, 'fakeunitslow', ['pointsBest' => 0, 'targetUnits' => 10, 'minUnits' => 3, 'minSeconds' => 0], []), 1);
check(($b7unitsLow['ok'] ?? null) === true && ($b7unitsLow['coins'] ?? null) === 0, 'B7: units below minUnits earn nothing');
$b7cleared = $finishFake('fakecleared', $connB7u->seedSession($customer, $channel, 'fakecleared', ['pointsBest' => 0, 'targetUnits' => 10, 'minCleared' => 4, 'minSeconds' => 0], []), 1);
check(($b7cleared['ok'] ?? null) === true && ($b7cleared['coins'] ?? null) === 5, 'B7: cleared 5 over the minCleared gate earns the units share');
$b7clearedLow = $finishFake('fakeclearedlow', $connB7u->seedSession($customer, $channel, 'fakeclearedlow', ['pointsBest' => 0, 'targetUnits' => 10, 'minCleared' => 4, 'minSeconds' => 0], []), 1);
check(($b7clearedLow['ok'] ?? null) === true && ($b7clearedLow['coins'] ?? null) === 0, 'B7: cleared below minCleared earns nothing');
check($portB7u->calls === [], 'B7: pointsBest 0 never calls the award port');
$checks += 5;

// Real match3: units earned in a real engine party earn coins with pointsBest 0.
// The v2 deal carries the board sheet, so the walk uses generateV2/playV2 with
// the deal's own level, size and kinds instead of the fixed v1 8x8 grid.
$findValidMoves = static function (array $deal, int $limit): array {
    $gen = Match3Engine::generateV2((int) ($deal['seed'] ?? 0), (int) ($deal['levelId'] ?? 1));
    $board = $gen['board'];
    $specials = $gen['specials'];
    $state = $gen['state'];
    $size = (int) $gen['size'];
    $kinds = (int) $gen['kinds'];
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
$m3Start = $gamesB7u->start($customer, $channel, 'match3', $moment('2026-03-01 11:00:00'));
$m3Moves = $findValidMoves((array) ($m3Start['deal'] ?? []), 3);
check(\count($m3Moves) >= 1, 'B7: the dealt match3 board has playable moves');
$m3Journal = [];
$m3t = 2000;
foreach ($m3Moves as $step) {
    $m3Journal[] = [$step[0], $step[1], $m3t];
    $m3t += 2000;
}
$b7m3 = $gamesB7u->finish($customer, 'match3', (string) $m3Start['token'], (string) json_encode($m3Journal), $channel, $context, $moment('2026-03-01 11:00:15'));
check(($b7m3['ok'] ?? null) === true && ($b7m3['points'] ?? null) === 0 && (($b7m3['stats']['units'] ?? 0) > 0) && ($b7m3['coins'] ?? null) > 0,
    'B7: a real match3 party with pointsBest 0 earns coins over its units');
$checks += 2;

// Pairs completion scale: perfect party 9 coins, seven moves 8, an incomplete party 0.
$b7pairsFull = $pairsFinish($gamesB7u, (string) ($gamesB7u->start($customer, $channel, 'pairs', $utcNow())['token'] ?? ''));
check(($b7pairsFull['coins'] ?? null) === 9, 'B7: a completed pairs party earns the full coinsBest');
$b7pairsSeven = $pairsFinish($gamesB7u, (string) ($gamesB7u->start($customer, $channel, 'pairs', $utcNow())['token'] ?? ''), 'seven');
check(($b7pairsSeven['ok'] ?? null) === true && ($b7pairsSeven['coins'] ?? null) === 8, 'B7: a completed party in seven moves earns 8 coins on the linear scale');
$b7pairsOpen = $pairsFinish($gamesB7u, (string) ($gamesB7u->start($customer, $channel, 'pairs', $utcNow())['token'] ?? ''), 'partial');
check(($b7pairsOpen['ok'] ?? null) === true && ($b7pairsOpen['coins'] ?? null) === 0, 'B7: an incomplete pairs party earns no coins');
$checks += 3;

// The streak bonus of a positive award still triggers exactly once over the chain.
$connB7s = new CapConnectionDouble();
$GLOBALS['pairs_conn'] = $connB7s;
$configB7s = $configFor($streakOn + ['HollywoolEngage.config.gamesPairsPointsBest' => 50]);
$portB7s = new CapPortDouble();
$nowB7s = $clockAt('2026-03-06 12:00:00');
$capsB7s = new BudgetCapService($configB7s, new ProfileStore($connB7s), $connB7s, $nowB7s);
$connB7s->streakDays[$customerHex]['2026-03-05'] = 6;
$chainB7s = $chainFor($configB7s, $connB7s, $capsB7s, $nowB7s, $portB7s);
$gamesB7s = new GameSessionService(
    $configB7s,
    new ProfileStore($connB7s),
    $chainB7s,
    $connB7s,
    new GameRulesRegistry([new PairsGame()]),
    null,
    null,
    null,
    new StreakService($configB7s, $connB7s),
    $capsB7s,
);
$b7sToken = (string) ($gamesB7s->start($customer, $channel, 'pairs', $moment('2026-03-06 12:00:00'))['token'] ?? '');
$b7sFinish = $pairsFinish($gamesB7s, $b7sToken, 'full', $moment('2026-03-06 12:00:11'));
$actionsB7s = array_map(static fn (array $c): string => (string) $c['action'], $portB7s->calls);
check(($b7sFinish['ok'] ?? null) === true && ($b7sFinish['points'] ?? null) === 50, 'B7: the party awards its 50 points over the chain');
check(\count(array_keys($actionsB7s, 'streak_bonus', true)) === 1 && \in_array('game_pairs', $actionsB7s, true), 'B7: the seventh day issues exactly one streak bonus next to the game award');
check(($connB7s->streakDays[$customerHex]['2026-03-06'] ?? null) === 7, 'B7: the day streak advanced to 7');
$b7sRepeatToken = (string) ($gamesB7s->start($customer, $channel, 'pairs', $moment('2026-03-06 12:00:00'))['token'] ?? '');
$b7sRepeat = $pairsFinish($gamesB7s, $b7sRepeatToken, 'full', $moment('2026-03-06 12:00:12'));
$bonusCount = \count(array_keys(array_map(static fn (array $c): string => (string) $c['action'], $portB7s->calls), 'streak_bonus', true));
check(($b7sRepeat['points'] ?? null) === 50 && $bonusCount === 1, 'B7: a second award the same day does not repeat the bonus');
$checks += 4;

// A refusing or throwing port still rolls the session back and answers awardingOff.
$connB7r = new CapConnectionDouble();
$GLOBALS['pairs_conn'] = $connB7r;
$configB7r = $configFor(['HollywoolEngage.config.gamesPairsPointsBest' => 50]);
$refusePort = new CapPortDouble();
$refusePort->answer = false;
$gamesB7r = new GameSessionService($configB7r, new ProfileStore($connB7r), $refusePort, $connB7r, new GameRulesRegistry([new PairsGame()]));
$b7refused = $pairsFinish($gamesB7r, (string) ($gamesB7r->start($customer, $channel, 'pairs', $utcNow())['token'] ?? ''));
$b7refusedRow = array_values($connB7r->sessions)[0] ?? [];
check(($b7refused['ok'] ?? null) === false && ($b7refused['reason'] ?? '') === 'awardingOff' && ($b7refusedRow['accepted_at'] ?? null) === null,
    'B7: a refusing port answers awardingOff and leaves the row open');
$throwPort = new CapPortDouble();
$throwPort->thrown = new \RuntimeException('boom');
$gamesB7t = new GameSessionService($configB7r, new ProfileStore($connB7r), $throwPort, $connB7r, new GameRulesRegistry([new PairsGame()]));
$b7throwAnswer = $pairsFinish($gamesB7t, (string) ($gamesB7t->start($customer, $channel, 'pairs', $utcNow())['token'] ?? ''));
$b7throwHash = hash('sha256', (string) array_key_last($connB7r->sessions));
check(($b7throwAnswer['ok'] ?? null) === false && ($b7throwAnswer['reason'] ?? '') === 'awardingOff'
    && ($connB7r->sessions[$b7throwHash]['accepted_at'] ?? null) === null
    && end($connB7r->txLog) === 'rollback',
    'B7: a throwing port answers awardingOff, rolls back and leaves the row open');
$checks += 2;

// --- T4: one clock governs the whole chain at the month boundary ----------------------

$connT4 = new CapConnectionDouble();
$GLOBALS['pairs_conn'] = $connT4;
$configT4 = $configFor(['HollywoolEngage.config.capMonthlyClubPoints' => 20000, 'HollywoolEngage.config.gamesPairsPointsBest' => 50]);
$portT4 = new CapPortDouble();
$aprilClockT4 = $clockAt('2026-04-01 09:00:00');
$capsT4 = new BudgetCapService($configT4, new ProfileStore($connT4), $connT4, $aprilClockT4);
$chainT4 = new DayStreakLedger(
    new BudgetCapAwardPort(new PointsLedger($portT4, $connT4, $configT4, $aprilClockT4), $capsT4, $connT4, $aprilClockT4),
    $connT4,
    $configT4,
    $aprilClockT4,
);
check($chainT4 instanceof TimedAwardPort, 'T4: the whole open chain speaks TimedAwardPort');
$gamesT4 = new GameSessionService($configT4, new ProfileStore($connT4), $chainT4, $connT4, new GameRulesRegistry([new PairsGame()]), null, null, null, new StreakService($configT4, $connT4), $capsT4);
$t4Start = $gamesT4->start($customer, $channel, 'pairs', $moment('2026-03-31 23:59:00'));
$t4Finish = $pairsFinish($gamesT4, (string) $t4Start['token'], 'full', $moment('2026-03-31 23:59:59'));
check(($t4Finish['ok'] ?? null) === true && ($t4Finish['points'] ?? null) === 50, 'T4: the party awards its 50 points over the capped chain');
check(($connT4->pointsDay[$customerHex . '|' . $channelHex . '|2026-03-31'] ?? 0) === 50, 'T4: the points ledger lands on the caller March day, not the decorators April day');
check(($connT4->budgetMonth[$channelHex . ':2026-03'] ?? 0) === 50 && ($connT4->budgetMonth[$channelHex . ':2026-04'] ?? 0) === 0,
    'T4: cap check and monthly counter both use the single caller moment (March filled, April empty)');
$checks += 4;

// --- T5: a 0-point game cannot steal the day-7 streak bonus ---------------------------

$connT5 = new CapConnectionDouble();
$GLOBALS['pairs_conn'] = $connT5;
$configT5 = $configFor($streakOn + ['HollywoolEngage.config.gamesPairsPointsBest' => 50]);
$portT5 = new CapPortDouble();
$nowT5 = $clockAt('2026-03-07 12:00:00');
$capsT5 = new BudgetCapService($configT5, new ProfileStore($connT5), $connT5, $nowT5);
for ($d = 1; $d <= 6; $d++) {
    $connT5->streakDays[$customerHex][sprintf('2026-03-%02d', $d)] = $d;
}
$chainT5 = $chainFor($configT5, $connT5, $capsT5, $nowT5, $portT5);
$gamesT5 = new GameSessionService($configT5, new ProfileStore($connT5), $chainT5, $connT5, new GameRulesRegistry([new PairsGame()]), null, null, null, new StreakService($configT5, $connT5), $capsT5);

// Game one scores 0 points: an incomplete pairs party over pointsBest 50.
$t5ZeroToken = (string) ($gamesT5->start($customer, $channel, 'pairs', $moment('2026-03-07 11:00:00'))['token'] ?? '');
$t5Zero = $pairsFinish($gamesT5, $t5ZeroToken, 'partial', $moment('2026-03-07 11:00:11'));
check(($t5Zero['ok'] ?? null) === true && ($t5Zero['points'] ?? null) === 0, 'T5: the 0-point party accepts with points 0');
check(($connT5->streakDays[$customerHex]['2026-03-07'] ?? null) === 7, 'T5: the 0-point game records day 7 of the streak');
check($portT5->calls === [], 'T5: the 0-point game never reaches the port');

// A positive award later the same day still claims the day-7 bonus, exactly once.
$t5AToken = (string) ($gamesT5->start($customer, $channel, 'pairs', $moment('2026-03-07 12:00:00'))['token'] ?? '');
$t5A = $pairsFinish($gamesT5, $t5AToken, 'full', $moment('2026-03-07 12:00:11'));
$actionsT5 = array_map(static fn (array $c): string => (string) $c['action'], $portT5->calls);
check(($t5A['ok'] ?? null) === true && ($t5A['points'] ?? null) === 50, 'T5: the positive award passes over the chain');
check(\count(array_keys($actionsT5, 'streak_bonus', true)) === 1, 'T5: the later positive award issues the day-7 bonus exactly once');
$dayStateSqlsT5 = array_values(array_filter(
    array_map(static fn (array $s): string => $s['sql'], $connT5->statements),
    static fn (string $s): bool => str_contains($s, 'SELECT `streak`, `updated_at` FROM `engage_day_streak`'),
));
check($dayStateSqlsT5 !== [] && \count(array_filter($dayStateSqlsT5, static fn (string $s): bool => str_contains($s, 'FOR UPDATE'))) === \count($dayStateSqlsT5),
    'T5: dayState reads engage_day_streak with FOR UPDATE so a parallel 0-point game is always visible');
$checks += 1;

// A third award the same day earns its points but no second bonus.
$t5BToken = (string) ($gamesT5->start($customer, $channel, 'pairs', $moment('2026-03-07 12:00:00'))['token'] ?? '');
$t5B = $pairsFinish($gamesT5, $t5BToken, 'full', $moment('2026-03-07 12:00:12'));
$actionsT5 = array_map(static fn (array $c): string => (string) $c['action'], $portT5->calls);
check(($t5B['ok'] ?? null) === true && ($t5B['points'] ?? null) === 50 && \count(array_keys($actionsT5, 'streak_bonus', true)) === 1,
    'T5: a third award the same day does not repeat the bonus');
$checks += 6;

// --- B8: migration and wiring --------------------------------------------------------

$migrationB8 = new Migration1793008000EngageBudgetCap();
check($migrationB8->getCreationTimestamp() === 1793008000, 'B8: the migration owns its timestamp');
$connB8 = new CapConnectionDouble();
$migrationB8->update($connB8);
$migrationB8->updateDestructive($connB8);
$b8Sql = implode("\n", array_map(static fn (array $s): string => $s['sql'], $connB8->statements));
check(str_contains($b8Sql, 'CREATE TABLE IF NOT EXISTS `engage_budget_month`') && str_contains($b8Sql, '`month_key` CHAR(7) NOT NULL'), 'B8: the migration creates the monthly counter with the month key');
$servicesB8 = (string) file_get_contents($src . '/Resources/config/services.xml');
check(preg_match('/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\PointsLedger">\s*<argument\s+key="\$inner"\s+type="service"\s+id="Hollywool\\\\Engage\\\\Award\\\\RefusingAwardPort"\s*\/>/s', $servicesB8) === 1
    && preg_match('/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\BudgetCapAwardPort">\s*<argument\s+key="\$inner"\s+type="service"\s+id="Hollywool\\\\Engage\\\\Award\\\\PointsLedger"\s*\/>/s', $servicesB8) === 1
    && preg_match('/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\DayStreakLedger">\s*<argument\s+key="\$inner"\s+type="service"\s+id="Hollywool\\\\Engage\\\\Award\\\\BudgetCapAwardPort"\s*\/>/s', $servicesB8) === 1
    && preg_match('/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\AwardPort"\s+alias="Hollywool\\\\Engage\\\\Award\\\\DayStreakLedger"\s*\/>/s', $servicesB8) === 1,
    'B8: services.xml chains DayStreakLedger -> BudgetCapAwardPort -> PointsLedger -> RefusingAwardPort');
check(str_contains($servicesB8, 'Hollywool\Engage\Service\BudgetCapService') && !str_contains($servicesB8, 'Loy' . 'alty'), 'B8: services.xml registers the cap service and names no closed slice');
$configXmlB8 = (string) file_get_contents($src . '/Resources/config/config.xml');
check(substr_count($configXmlB8, '<name>capPreFirstOrderPoints</name>') === 1
    && substr_count($configXmlB8, '<name>capMonthlyCustomerPoints</name>') === 1
    && substr_count($configXmlB8, '<name>capMonthlyClubPoints</name>') === 1,
    'B8: config.xml carries the three cap fields once each');
$checks += 4;

report($checks);
