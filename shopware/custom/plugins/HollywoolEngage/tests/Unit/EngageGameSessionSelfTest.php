<?php declare(strict_types=1);

/**
 * Engage game session self-test (order S6-A): the server dealt pairs game on stubs,
 * no Shopware vendor needed. Framework classes come from FrameworkStubs.php plus
 * CalendarStubs.php; the connection, the config store, the award port and the
 * channel context are this file's own doubles.
 *
 * G1. Games flag off: start answers notConfigured without a row; finish answers
 *     notConfigured without reading the session table.
 * G2. Unknown game type: InvalidArgumentException before any write.
 * G3. deal(12): 12 positions, every pair number 0 to 5 exactly twice. The always
 *     zero substitute turns the Fisher and Yates pass into a one step rotation; the
 *     coordinator's position order [1,2,3,4,5,6,7,8,9,10,11,0] halved into pair
 *     numbers gives exactly [0,1,1,2,2,3,3,4,4,5,5,0] and that literal list is
 *     pinned here, not computed by deal. The always maximum substitute leaves the
 *     deck in place. 200 real deals bring at least two different orders. 4 and 40
 *     cards work. Config clamps: odd, small and big card counts fall back to 12.
 * G4. score: best at pairs moves or fewer, worst at double pairs or more, linear in
 *     between (pairs 6, best 80, worst 20, 9 moves give 50), never above best and
 *     never below worst, best 0 gives 0, worst above best gives 0. Config clamps:
 *     negative points read as 0.
 * G5. start with the flag on: one row; the token is 64 hex digits; the row stores
 *     the sha256 of the token and never the token; started_at is now; expires_at is
 *     now plus the ttl; the stored deck and the answer deck agree; the answer
 *     carries cards, showMs, minSeconds and expiresInSeconds.
 * G6. Two starts in a row: different tokens, two rows.
 * G7. Limit 3 with three sessions in the last hour: limit, no new row. A session
 *     one hour and one second old does not count. Another game type and another
 *     customer do not count. A limit of 0 answers notConfigured.
 * G8. Unknown token: unknownSession, rows untouched, no port call. An existing
 *     token with another customer and with another game type argument:
 *     unknownSession.
 * G9. Two acceptances: the first succeeds, the second answers alreadyAccepted; the
 *     port ran exactly once and the UPDATE ran once over both requests.
 * G10. One millisecond past expires_at: expired without a write; exactly on
 *      expires_at: success.
 * G11. One millisecond before started_at plus the minimum seconds: tooFast and the
 *      session stays open; the same journal later succeeds. Exactly on the boundary:
 *      success.
 * G12. A bad journal answers badJournal without a write and without a port call,
 *      each case on its own: not JSON; an object instead of a list; a move of two
 *      elements; a float; a out of range; a equals b; t below zero; t below the
 *      previous move; t past the elapsed time; 1001 moves.
 * G13. Replay: a move over different pair numbers removes nothing; a move over an
 *      already removed card does not count; a full party in pairs moves gives
 *      matched pairs and best points; an incomplete party is accepted with 0 points
 *      and no port call.
 * G14. Awarding off with positive points: the session is accepted with points 0
 *      and no port call; the scored coins are still credited and the day streak is
 *      recorded; with the flag on a session earns the scored points.
 * G15. The port refuses: awardingOff, the row stays open, the port ran exactly once
 *      with game_pairs, game:<session id hex>, the scored points and the three
 *      field payload.
 * G16. The port throws a RuntimeException: awardingOff, one error log line, the port
 *      ran once, the row stays open, the transaction log ends with a rollback; a
 *      DeadlockException climbs out unchanged with no error log.
 * G17. Best 0: acceptance succeeds with points 0 and no port call; the success
 *      answer carries points, moves, matched and seconds.
 * G18. Statement order: the first transaction statement of finish reads
 *      engage_game_session with FOR UPDATE; start holds no plain SELECT before its
 *      first locking read (only INSERT IGNORE into the profile).
 * G19. Controller, called directly: flag off, guest and null customer give
 *      NotFoundHttpException (in the shop _loginRequired on the JSON routes makes
 *      the core answer HTTP 403 "Customer is not logged in." before the controller
 *      runs); a missing or foreign Origin gives 403 with reason origin and no
 *      service call; a long or non string parameter gives badRequest; route
 *      attributes by reflection: storefront scope, login required, no store on the
 *      class, paths, names and POST on both methods; the controller file passes
 *      the live clock.
 * G20. Migration: the name number equals the returned number and is newer than
 *      every other plugin migration; the text carries the customer cascade and the
 *      unique token key.
 * G21. Hygiene: src/ names no loyalty plugin; services.xml registers the new
 *      service and controller and names no loyalty anywhere.
 * H1 and H3 to H13 (orders S6-B and S6-B2): the pairs game page. Route and
 *      controller guards by reflection; the engine and the game script stay on
 *      the pairs page template only; the pairs script hygiene; the games snippet
 *      group over four locales; the page template route names, reason texts and
 *      deferred scripts; the pinned sums of the two vendored files; the pairs
 *      script draws with numeric colours and object points, its click area sits
 *      on the card and the play again button appears only after the answer; the
 *      club card styles live in their own stylesheet and the club template links
 *      each stylesheet exactly once; the page controller answers 404 without a
 *      page loader and refuses flag off, guest and non member by behaviour; the
 *      word scan of the plugin tree skips exactly the two pinned vendor files.
 *      The old file read H2 moved to H12, the page controller by behaviour.
 *
 * G22 to G30 (order S6-A2): game sessions after the hole search. The awarding
 *      master switch no longer needs the tasks flag; the daily session limit over
 *      the calendar day in the setting zone and the no limit value 0; the session
 *      life raised above the minimum seconds; session times stored and read in
 *      UTC; the channel of a session row compared to the request channel; the
 *      alreadyAccepted answer carrying the saved result; the housekeeping of old
 *      unaccepted sessions; the journal position bounds; the controller body read
 *      through all() with the token shape rule.
 *
 * Order S6-C: the pairs game became a class behind the shared rules interface, so
 * the pairs numbers arrive through the game numbers (the clamps keep their
 * assertions), the deal travels under the deal key and is stored as one JSON
 * field, the found pairs read stats.matched, the routes are the shared {game}
 * routes with a raised journal length limit, and the ttl raise runs in the engine.
 * The registry itself, the config and snippet mirrors, the club list state and the
 * page refusals live in EngageGameRulesSelfTest.php.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageGameSessionSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\Game\PairsGame;
use Hollywool\Engage\Service\Game\QuizRules;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\GameSessionService;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\PairsRules;
use Hollywool\Engage\Storefront\Controller\GameController;
use Shopware\Core\Defaults;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
    'Migration/Migration1793004000EngageGameSession.php',
    'Service/EngageConfig.php',
    'Service/GameResult.php',
    'Service/GameRules.php',
    'Service/Game/ReadyCheck.php',
    'Service/GameRulesRegistry.php',
    'Service/Game/DealFilter.php',
    'Service/Game/PairsGame.php',
    'Service/Game/DealHints.php',
    'Service/Game/DealReveal.php',
    'Service/Game/QuizRules.php',
    'Service/GameSessionRefused.php',
    'Service/GameSessionService.php',
    'Service/OriginGuard.php',
    'Service/PairsRules.php',
    'Service/ProfileStore.php',
    'Service/StreakService.php',
    'Storefront/Controller/GameController.php',
    'Storefront/Twig/EngageTwigExtension.php',
] as $file) {
    require $src . '/' . $file;
}

$checks = 0;

// --- Doubles -------------------------------------------------------------------------

/** System config stand-in with the string and int reads the game settings need. */
final class GameConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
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

/** Award port stand-in: records every call, answers with a settable yes or no. */
final class GamePortDouble implements AwardPort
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
 * Connection double without a database: session rows live in a map keyed by the
 * stored token hash. The count query reads its conditions out of the SQL text, so a
 * removed WHERE condition really changes the answer. Every statement is logged with
 * its transaction flag; transactional() rolls the map back when the closure throws.
 */
class GameConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];
    /** @var list<array{sql: string, params: array<string, mixed>, tx: bool}> */
    public array $statements = [];
    public bool $inTransaction = false;
    /** begin/commit/rollback trail of transactional(), read by the port exception check. */
    public array $txLog = [];

    public function __construct()
    {
    }

    public function transactional(\Closure $closure): mixed
    {
        $backup = $this->rows;
        $this->inTransaction = true;
        try {
            $result = $closure($this);
            $this->txLog[] = 'commit';

            return $result;
        } catch (\Throwable $error) {
            $this->rows = $backup;
            $this->txLog[] = 'rollback';
            throw $error;
        } finally {
            $this->inTransaction = false;
        }
    }

    private function log(string $sql, array $params): void
    {
        $this->statements[] = ['sql' => $sql, 'params' => $params, 'tx' => $this->inTransaction];
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        $this->log($sql, $params);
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
                'coins' => 0,
            ];

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_game_session`')) {
            foreach ($this->rows as $hash => $candidate) {
                if ($candidate['id'] !== (string) $params['id']) {
                    continue;
                }
                // Conditions apply only when the query text carries them, so a
                // removed guard really changes the answer.
                if ($candidate['accepted_at'] !== null && str_contains($sql, '`accepted_at` IS NULL')) {
                    return 0;
                }
                $this->rows[$hash]['accepted_at'] = (string) $params['n'];
                $this->rows[$hash]['result_points'] = (int) $params['p'];
                $this->rows[$hash]['result_moves'] = (int) $params['m'];
                $this->rows[$hash]['coins'] = (int) $params['coins'];

                return 1;
            }

            return 0;
        }
        if (str_starts_with($sql, 'DELETE FROM `engage_game_session`')) {
            $removed = 0;
            foreach ($this->rows as $hash => $candidate) {
                if (str_contains($sql, '`customer_id` = :c') && (string) ($candidate['customer_id'] ?? '') !== (string) $params['c']) {
                    continue;
                }
                if (str_contains($sql, '`accepted_at` IS NULL') && $candidate['accepted_at'] !== null) {
                    continue;
                }
                if (str_contains($sql, '`expires_at` < :stale') && (string) ($candidate['expires_at'] ?? '') >= (string) $params['stale']) {
                    continue;
                }
                unset($this->rows[$hash]);
                $removed++;
            }

            return $removed;
        }

        return 1;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        $this->log($query, $params);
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
        $this->log($query, $params);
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

    /** Seeds one session row and returns the token hash key it lives under. */
    public function seedRow(array $fields): string
    {
        $hash = (string) ($fields['token_hash'] ?? bin2hex(random_bytes(32)));
        $this->rows[$hash] = $fields + [
            'id' => random_bytes(16),
            'customer_id' => '',
            'game_type' => 'pairs',
            'deal' => '{"deck":[0,0,1,1,2,2,3,3,4,4,5,5],"cards":12,"showMs":3250}',
            'started_at' => '2026-03-01 11:00:00.000',
            'expires_at' => '2026-03-01 12:05:00.000',
            'accepted_at' => null,
            'result_points' => 0,
            'result_moves' => 0,
            'coins' => 0,
        ];

        return $hash;
    }
}

final class GameCustomerDouble
{
    public function __construct(private readonly string $id, private readonly bool $guest)
    {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getGuest(): bool
    {
        return $this->guest;
    }
}

final class GameChannelContextDouble extends SalesChannelContext
{
    public function __construct(string $salesChannelId, ?object $customer = null)
    {
        parent::__construct($salesChannelId, $customer);
    }

    public function getContext(): \Shopware\Core\Framework\Context
    {
        return new \Shopware\Core\Framework\Context();
    }
}

/**
 * Request double with just what OriginGuard, the controller and the service may
 * touch: the host, the Origin header and the form bag.
 */
final class GameRequestDouble extends \Symfony\Component\HttpFoundation\Request
{
    public array $query;
    public $headers;
    public $request;

    public function __construct(private readonly string $host, private readonly ?string $origin, array $post = [])
    {
        $this->query = [];
        $this->request = new class($post) {
            public function __construct(private readonly array $values)
            {
            }

            public function all(): array
            {
                return $this->values;
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $value = $this->values[$key] ?? $default;
                // The real Symfony bag refuses arrays on get(): only all() carries them.
                if (\is_array($value)) {
                    throw new \UnexpectedValueException('only scalars pass get()');
                }

                return $value;
            }
        };
        $this->headers = new class($origin) {
            public function __construct(private readonly ?string $origin)
            {
            }

            public function get(string $name): ?string
            {
                return strcasecmp($name, 'Origin') === 0 ? $this->origin : null;
            }
        };
    }

    public function getHost(): string
    {
        return $this->host;
    }
}

/** Game service stand-in for controller wiring checks: records, never computes. */
final class GameServiceDouble extends GameSessionService
{
    /** @var list<array<string, string>> */
    public array $startCalls = [];
    /** @var list<array<string, mixed>> */
    public array $finishCalls = [];

    public function __construct()
    {
        parent::__construct(
            new EngageConfig(new GameConfigDouble()),
            new \Hollywool\Engage\Service\ProfileStore(new GameConnectionDouble()),
            new GamePortDouble(),
            new GameConnectionDouble(),
            new GameRulesRegistry([new PairsGame()]),
        );
    }

    public function start(string $customerId, string $salesChannelId, string $gameType, \DateTimeImmutable $now, ?string $locale = null, array $options = []): array
    {
        $this->startCalls[] = ['customer' => $customerId, 'channel' => $salesChannelId, 'game' => $gameType, 'locale' => $locale, 'options' => $options];

        return ['ok' => true, 'token' => str_repeat('a', 64), 'deck' => [0, 0, 1, 1], 'cards' => 4, 'showMs' => 1, 'minSeconds' => 1, 'expiresInSeconds' => 300];
    }

    public function finish(string $customerId, string $gameType, string $token, string $journal, string $salesChannelId, \Shopware\Core\Framework\Context $context, \DateTimeImmutable $now, ?string $locale = null): array
    {
        $this->finishCalls[] = ['customer' => $customerId, 'game' => $gameType, 'token' => $token, 'journal' => $journal, 'channel' => $salesChannelId, 'locale' => $locale];

        return ['ok' => true, 'points' => 5, 'moves' => 2, 'matched' => 2, 'seconds' => 11, 'repeat' => false];
    }
}

// --- Helpers -------------------------------------------------------------------------

$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);
$other = str_repeat('c', 32);
$customerBytes = hex2bin($customer);

$flags = static function (array $overrides = []) use ($channel): EngageConfig {
    $values = array_merge([
        'HollywoolEngage.config.club' => true,
        'HollywoolEngage.config.games' => true,
        'HollywoolEngage.config.tasks' => true,
        'HollywoolEngage.config.awarding' => true,
        'HollywoolEngage.config.gamesPairsCards' => 12,
        'HollywoolEngage.config.gamesPairsShowMs' => 3250,
        'HollywoolEngage.config.gamesPairsMinSeconds' => 10,
        'HollywoolEngage.config.gamesSessionTtlSeconds' => 300,
        'HollywoolEngage.config.gamesSessionsPerHour' => 10,
        'HollywoolEngage.config.gamesPairsPointsBest' => 80,
        'HollywoolEngage.config.gamesPairsPointsWorst' => 20,
    ], $overrides);

    return new EngageConfig(new GameConfigDouble([$channel => $values]));
};

final class GameLoggerDouble implements \Psr\Log\LoggerInterface
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    private function record(string $level, string|\Stringable $message, array $context): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }

    public function emergency(string|\Stringable $message, array $context = []): void { $this->record('emergency', $message, $context); }
    public function alert(string|\Stringable $message, array $context = []): void { $this->record('alert', $message, $context); }
    public function critical(string|\Stringable $message, array $context = []): void { $this->record('critical', $message, $context); }
    public function error(string|\Stringable $message, array $context = []): void { $this->record('error', $message, $context); }
    public function warning(string|\Stringable $message, array $context = []): void { $this->record('warning', $message, $context); }
    public function notice(string|\Stringable $message, array $context = []): void { $this->record('notice', $message, $context); }
    public function info(string|\Stringable $message, array $context = []): void { $this->record('info', $message, $context); }
    public function debug(string|\Stringable $message, array $context = []): void { $this->record('debug', $message, $context); }
    public function log(mixed $level, string|\Stringable $message, array $context = []): void { $this->record((string) $level, $message, $context); }
}

$service = static function (EngageConfig $config, ?GamePortDouble $port = null, ?GameConnectionDouble $connection = null, ?GameRulesRegistry $rules = null, ?GameLoggerDouble $logger = null): GameSessionService {
    $connection = $connection ?? new GameConnectionDouble();

    return new GameSessionService($config, new \Hollywool\Engage\Service\ProfileStore($connection), $port ?? new GamePortDouble(), $connection, $rules ?? new GameRulesRegistry([new PairsGame()]), $logger);
};

$now = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment);
$utc = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

$rowsOf = static fn (GameConnectionDouble $connection): int => \count($connection->rows);

/** The full party journal over the default seeded deck, six matching moves. */
$fullJournal = json_encode([[0, 1, 1000], [2, 3, 2000], [4, 5, 3000], [6, 7, 4000], [8, 9, 5000], [10, 11, 6000]]);

/** The full party journal over a dealt deck: one matching move per pair number. */
$journalFor = static function (array $deck): string {
    $byPair = [];
    foreach ($deck as $position => $pair) {
        $byPair[$pair][] = $position;
    }
    $moves = [];
    $t = 1000;
    foreach ($byPair as $positions) {
        $moves[] = [$positions[0], $positions[1], $t];
        $t += 1000;
    }

    return (string) json_encode($moves);
};

/** The full v2 party journal over a dealt deck: one opening per card, the two
 * positions of every pair number opened one after another. */
$openingsFor = static function (array $deck): string {
    $byPair = [];
    foreach ($deck as $position => $pair) {
        $byPair[$pair][] = $position;
    }
    $moves = [];
    $t = 1000;
    foreach ($byPair as $positions) {
        $moves[] = [$positions[0], $t];
        $moves[] = [$positions[1], $t + 100];
        $t += 1000;
    }

    return (string) json_encode($moves);
};

$token64 = static fn (): string => bin2hex(random_bytes(32));

/** Seeds one open session of the customer and returns the token that unlocks it. */
$seedOpen = static function (GameConnectionDouble $connection, array $fields = []) use ($customerBytes, $channel): string {
    $token = bin2hex(random_bytes(32));
    $connection->seedRow($fields + [
        'token_hash' => hash('sha256', $token),
        'customer_id' => $customerBytes,
        'sales_channel_id' => hex2bin($channel),
        'started_at' => '2026-03-01 11:00:00.000',
        'expires_at' => '2026-03-01 12:05:00.000',
    ]);

    return $token;
};

$updateCount = static fn (GameConnectionDouble $connection): int => \count(array_filter(
    $connection->statements,
    static fn (array $statement): bool => str_starts_with($statement['sql'], 'UPDATE `engage_game_session`'),
));

// --- G1: games flag off --------------------------------------------------------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g1 = $service($flags(['HollywoolEngage.config.games' => false]), $port, $connection)
    ->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
check(($g1['ok'] ?? null) === false && ($g1['reason'] ?? '') === 'notConfigured', 'G1: the flag off answers notConfigured from start');
check($rowsOf($connection) === 0, 'G1: the flag off writes no session row');
$g1f = $service($flags(['HollywoolEngage.config.games' => false]), $port, $connection)
    ->finish($customer, 'pairs', $token64(), $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 12:00:00'));
check(($g1f['ok'] ?? null) === false && ($g1f['reason'] ?? '') === 'notConfigured', 'G1: the flag off answers notConfigured from finish');
$readSession = array_filter($connection->statements, static fn (array $s): bool => str_contains($s['sql'], 'FROM `engage_game_session`'));
check($readSession === [], 'G1: the flag off never reads the session table');
check($port->calls === [], 'G1: the flag off never calls the port');
$checks++;

// --- G2: unknown game type -----------------------------------------------------------

$connection = new GameConnectionDouble();
$g2 = null;
try {
    $service($flags(), null, $connection)->start($customer, $channel, 'quiz', $now('2026-03-01 12:00:00'));
} catch (\InvalidArgumentException $g2Error) {
    $g2 = $g2Error;
}
check($g2 instanceof \InvalidArgumentException, 'G2: an unknown game type throws InvalidArgumentException from start');
check($rowsOf($connection) === 0, 'G2: start writes nothing for an unknown game type');
$checks++;

// --- G3: deal ------------------------------------------------------------------------

$deck = PairsRules::deal(12);
check(\count($deck) === 12, 'G3: deal(12) returns 12 positions');
$counts = array_count_values($deck);
$everyTwice = true;
for ($pair = 0; $pair < 6; $pair++) {
    $everyTwice = $everyTwice && ($counts[$pair] ?? 0) === 2;
}
check($everyTwice, 'G3: every pair number 0 to 5 appears exactly twice');

// The always zero substitute pins j to 0, which turns the Fisher and Yates pass into
// a one step rotation. The coordinator computed the rotation over the positions:
// [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 0]; halved into pair numbers this is exactly
// the literal list below.
$alwaysZero = static fn (int $min, int $max): int => $min;
check(PairsRules::deal(12, $alwaysZero) === [0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 0], 'G3: the always zero substitute gives the pinned pair number order');
$alwaysMax = static fn (int $min, int $max): int => $max;
check(PairsRules::deal(12, $alwaysMax) === [0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5], 'G3: the always maximum substitute leaves the deck in place');
$orders = [];
for ($deal = 0; $deal < 200; $deal++) {
    $orders[implode(',', PairsRules::deal(12))] = true;
}
check(\count($orders) >= 2, 'G3: 200 real deals bring at least two different orders');
$deck4 = PairsRules::deal(4);
$deck40 = PairsRules::deal(40);
check(\count($deck4) === 4 && \count(array_count_values($deck4)) === 2, 'G3: 4 cards make 2 pairs');
check(\count($deck40) === 40 && \count(array_count_values($deck40)) === 20, 'G3: 40 cards make 20 pairs');
$checks++;

// Config clamps of the pairs card count (odd, small and big fall back to 12), read
// through the game numbers since order S6-C.
$pairsNumbers = static fn (EngageConfig $config): array => (new PairsGame())->numbers($config, $channel);
check($pairsNumbers($flags(['HollywoolEngage.config.gamesPairsCards' => 12]))['cards'] === 12, 'G3: the card count 12 stays 12');
check($pairsNumbers($flags(['HollywoolEngage.config.gamesPairsCards' => 5]))['cards'] === 12, 'G3: an odd card count falls back to 12');
check($pairsNumbers($flags(['HollywoolEngage.config.gamesPairsCards' => 2]))['cards'] === 12, 'G3: a card count below 4 falls back to 12');
check($pairsNumbers($flags(['HollywoolEngage.config.gamesPairsCards' => 42]))['cards'] === 12, 'G3: a card count above 40 falls back to 12');
check($pairsNumbers($flags(['HollywoolEngage.config.gamesPairsCards' => 4]))['cards'] === 4, 'G3: the card count 4 stays 4');
check($pairsNumbers($flags(['HollywoolEngage.config.gamesPairsCards' => 40]))['cards'] === 40, 'G3: the card count 40 stays 40');
$checks++;

// --- G4: score -----------------------------------------------------------------------

check(PairsRules::score(6, 6, 80, 20) === 80, 'G4: moves at the pair count give best');
check(PairsRules::score(1, 6, 80, 20) === 80, 'G4: fewer moves than pairs still give best');
check(PairsRules::score(12, 6, 80, 20) === 20, 'G4: moves at double pairs give worst');
check(PairsRules::score(30, 6, 80, 20) === 20, 'G4: moves past double pairs still give worst');
check(PairsRules::score(9, 6, 80, 20) === 50, 'G4: the middle is linear, 9 moves give 50');
$clamped = true;
for ($moves = 0; $moves <= 40; $moves++) {
    $points = PairsRules::score($moves, 6, 80, 20);
    $clamped = $clamped && $points <= 80 && $points >= 20;
}
check($clamped, 'G4: no move count leaves the best to worst band');
check(PairsRules::score(5, 6, 0, 0) === 0, 'G4: best 0 keeps the score at 0');
check(PairsRules::score(5, 6, 10, 20) === 0, 'G4: a worst above best keeps the score at 0');
$checks++;

// Config clamps of the point settings, show time and minimum, read through the
// game numbers; the ttl keeps its 300 fallback on the shared config, and the raise
// above the minimum moved into the engine.
$pairsOf = static fn (array $overrides): array => (new PairsGame())->numbers($flags($overrides), $channel);
check($pairsOf(['HollywoolEngage.config.gamesPairsPointsBest' => -3])['pointsBest'] === 0, 'G4: a negative best reads as 0');
check($pairsOf(['HollywoolEngage.config.gamesPairsPointsWorst' => -1])['pointsWorst'] === 0, 'G4: a negative worst reads as 0');
check($pairsOf(['HollywoolEngage.config.gamesPairsShowMs' => -1])['showMs'] === 0, 'G4: a negative show time reads as 0');
check($pairsOf(['HollywoolEngage.config.gamesPairsShowMs' => 20000])['showMs'] === 10000, 'G4: a show time above 10000 is clamped');
check($flags(['HollywoolEngage.config.gamesSessionTtlSeconds' => 0])->gamesSessionTtlSeconds($channel) === 300, 'G4: a ttl of 0 falls back to 300');
check($flags(['HollywoolEngage.config.gamesSessionTtlSeconds' => -5])->gamesSessionTtlSeconds($channel) === 300, 'G4: a negative ttl falls back to 300');
check($pairsOf(['HollywoolEngage.config.gamesPairsMinSeconds' => 700])['minSeconds'] === 700, 'G4: the minimum keeps its configured value');
$g4raised = $service($flags(['HollywoolEngage.config.gamesPairsShowMs' => 0, 'HollywoolEngage.config.gamesPairsMinSeconds' => 700]), null, new GameConnectionDouble())
    ->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
check(($g4raised['expiresInSeconds'] ?? null) === 705, 'G4: a life at or below the minimum is raised to the minimum plus one second plus the level preview');
$g4raised = $service($flags(['HollywoolEngage.config.gamesPairsShowMs' => 0, 'HollywoolEngage.config.gamesSessionTtlSeconds' => 60, 'HollywoolEngage.config.gamesPairsMinSeconds' => 700]), null, new GameConnectionDouble())
    ->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
check(($g4raised['expiresInSeconds'] ?? null) === 705, 'G4: a short configured life is raised above the minimum and the preview too');
check($flags(['HollywoolEngage.config.gamesSessionsPerHour' => -2])->gamesSessionsPerHour($channel) === -2, 'G4: the hourly limit passes through and stays a service decision');
check($flags(['HollywoolEngage.config.gamesSessionsPerDay' => -5])->gamesSessionsPerDay($channel) === 0, 'G4: a negative day limit reads as 0');
check($flags(['HollywoolEngage.config.gamesSessionsPerDay' => 0])->gamesSessionsPerDay($channel) === 0, 'G4: a day limit of 0 stays 0');
check($flags(['HollywoolEngage.config.gamesSessionsPerDay' => 5])->gamesSessionsPerDay($channel) === 5, 'G4: the day limit passes through');
$checks++;

// --- G5: start with the flag on ------------------------------------------------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$moment = $now('2026-03-01 12:00:00');
$g5 = $service($flags(), $port, $connection)->start($customer, $channel, 'pairs', $moment);
check(($g5['ok'] ?? null) === true, 'G5: start succeeds with the flag on');
check(is_string($g5['token'] ?? null) && preg_match('/^[0-9a-f]{64}$/', (string) $g5['token']) === 1, 'G5: the token is 64 hex digits');
$storedHash = hash('sha256', (string) $g5['token']);
check(isset($connection->rows[$storedHash]), 'G5: the row stores the sha256 of the token');
check(!isset($connection->rows[(string) $g5['token']]), 'G5: the token itself is never stored');
check($rowsOf($connection) === 1, 'G5: exactly one session row');
$row = $connection->rows[$storedHash];
check(($row['started_at'] ?? '') === $moment->format(Defaults::STORAGE_DATE_TIME_FORMAT), 'G5: started_at is now');
check(($row['expires_at'] ?? '') === $moment->modify('+300 seconds')->format(Defaults::STORAGE_DATE_TIME_FORMAT), 'G5: expires_at is now plus the ttl');
check((json_decode((string) $row['deal'], true)['deck'] ?? null) === ($g5['deal']['deck'] ?? null), 'G5: the stored deal and the answer deck agree');
check(($g5['game'] ?? null) === 'pairs', 'G5: the answer names the game type');
check(($g5['deal']['cards'] ?? null) === 12, 'G5: the answer carries the card count');
check(($g5['deal']['showMs'] ?? null) === 3250, 'G5: the answer carries showMs');
check(($g5['deal']['rulesVersion'] ?? null) === 2, 'G5: the answer carries the v2 rules version');
check(($g5['deal']['levelId'] ?? null) === 1, 'G5: a start without a level deals the first level');
check(($g5['deal']['errorLimit'] ?? null) === 0, 'G5: the first level carries no error limit');
check(($g5['minSeconds'] ?? null) === 10, 'G5: the answer carries minSeconds');
check(($g5['expiresInSeconds'] ?? null) === 300, 'G5: the answer carries expiresInSeconds');
$checks++;

// --- G6: two starts ------------------------------------------------------------------

$connection = new GameConnectionDouble();
$games = $service($flags(), null, $connection);
$first = $games->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
$second = $games->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:01'));
check((string) $first['token'] !== (string) $second['token'], 'G6: two starts bring different tokens');
check($rowsOf($connection) === 2, 'G6: two starts write two rows');
$checks++;

// --- G7: the hourly limit ------------------------------------------------------------

$connection = new GameConnectionDouble();
for ($recent = 0; $recent < 3; $recent++) {
    $connection->seedRow([
        'customer_id' => $customerBytes,
        'game_type' => 'pairs',
        'started_at' => '2026-03-01 11:59:00.000',
        'expires_at' => '2026-03-01 12:04:00.000',
    ]);
}
$g7 = $service($flags(['HollywoolEngage.config.gamesSessionsPerHour' => 3]), null, $connection)
    ->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
check(($g7['ok'] ?? null) === false && ($g7['reason'] ?? '') === 'limit', 'G7: three sessions in the hour answer limit');
check($rowsOf($connection) === 3, 'G7: the refused start writes no row');

// The three not counted cases sit at the limit: three own recent sessions and a
// limit of 4 let an intact count through, while a count that wrongly includes the
// foreign or old session reaches the limit.
$g7 = $service($flags(['HollywoolEngage.config.gamesSessionsPerHour' => 4]), null, $connection)
    ->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
check(($g7['ok'] ?? null) === true, 'G7: three sessions under a limit of four start');

$connection = new GameConnectionDouble();
for ($recent = 0; $recent < 3; $recent++) {
    $connection->seedRow([
        'customer_id' => $customerBytes,
        'game_type' => 'pairs',
        'started_at' => '2026-03-01 11:59:00.000',
        'expires_at' => '2026-03-01 12:04:00.000',
    ]);
}
$connection->seedRow([
    'customer_id' => $customerBytes,
    'game_type' => 'pairs',
    'started_at' => '2026-03-01 10:59:59.000',
    'expires_at' => '2026-03-01 11:04:59.000',
]);
$g7 = $service($flags(['HollywoolEngage.config.gamesSessionsPerHour' => 4]), null, $connection)
    ->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
check(($g7['ok'] ?? null) === true, 'G7: a session one hour and one second old does not count');

$connection = new GameConnectionDouble();
for ($recent = 0; $recent < 3; $recent++) {
    $connection->seedRow([
        'customer_id' => $customerBytes,
        'game_type' => 'pairs',
        'started_at' => '2026-03-01 11:59:00.000',
        'expires_at' => '2026-03-01 12:04:00.000',
    ]);
}
$connection->seedRow(['customer_id' => $customerBytes, 'game_type' => 'quiz']);
$g7 = $service($flags(['HollywoolEngage.config.gamesSessionsPerHour' => 4]), null, $connection)
    ->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
check(($g7['ok'] ?? null) === true, 'G7: a session of another game type does not count');

$connection = new GameConnectionDouble();
for ($recent = 0; $recent < 3; $recent++) {
    $connection->seedRow([
        'customer_id' => $customerBytes,
        'game_type' => 'pairs',
        'started_at' => '2026-03-01 11:59:00.000',
        'expires_at' => '2026-03-01 12:04:00.000',
    ]);
}
$connection->seedRow(['customer_id' => hex2bin($other), 'game_type' => 'pairs']);
$g7 = $service($flags(['HollywoolEngage.config.gamesSessionsPerHour' => 4]), null, $connection)
    ->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
check(($g7['ok'] ?? null) === true, 'G7: a session of another customer does not count');

$g7 = $service($flags(['HollywoolEngage.config.gamesSessionsPerHour' => 0]), null, $connection)
    ->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
check(($g7['ok'] ?? null) === false && ($g7['reason'] ?? '') === 'notConfigured', 'G7: a limit of 0 answers notConfigured');
$checks++;

// --- G8: unknown session -------------------------------------------------------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$seedOpen($connection);
$rowsBefore = $rowsOf($connection);
$g8 = $service($flags(), $port, $connection)
    ->finish($customer, 'pairs', $token64(), $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
check(($g8['ok'] ?? null) === false && ($g8['reason'] ?? '') === 'unknownSession', 'G8: an unknown token answers unknownSession');
check($rowsOf($connection) === $rowsBefore, 'G8: an unknown token leaves the rows untouched');
check($port->calls === [], 'G8: an unknown token never calls the port');

$knownToken = $seedOpen($connection);
$g8 = $service($flags(), $port, $connection)
    ->finish($other, 'pairs', $knownToken, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
check(($g8['ok'] ?? null) === false && ($g8['reason'] ?? '') === 'unknownSession', 'G8: an existing token with another customer answers unknownSession');
$g8 = $service($flags(), $port, $connection)
    ->finish($customer, 'quiz', $knownToken, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
check(($g8['ok'] ?? null) === false && ($g8['reason'] ?? '') === 'unknownSession', 'G8: another game type argument answers unknownSession');
check($port->calls === [], 'G8: no refused acceptance called the port');
$checks++;

// --- G9: two acceptances -------------------------------------------------------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g9token = $seedOpen($connection);
$games = $service($flags(), $port, $connection);
$g9first = $games->finish($customer, 'pairs', $g9token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
check(($g9first['ok'] ?? null) === true && ($g9first['repeat'] ?? null) === false, 'G9: the first acceptance succeeds');
$g9second = $games->finish($customer, 'pairs', $g9token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:02:00.000'));
check(($g9second['ok'] ?? null) === false && ($g9second['reason'] ?? '') === 'alreadyAccepted', 'G9: the second acceptance answers alreadyAccepted');
check(\count($port->calls) === 1, 'G9: the port ran exactly once over both requests');
check($updateCount($connection) === 1, 'G9: the UPDATE ran exactly once over both requests');
$g9Guarded = true;
foreach ($connection->statements as $g9Statement) {
    if (str_starts_with($g9Statement['sql'], 'UPDATE `engage_game_session`')) {
        $g9Guarded = $g9Guarded && str_contains($g9Statement['sql'], '`accepted_at` IS NULL');
    }
}
check($g9Guarded, 'G9: the acceptance UPDATE guards accepted_at IS NULL');
$checks++;

// --- G10: the session life -----------------------------------------------------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g10token = $seedOpen($connection, [
    'started_at' => '2026-03-01 11:00:00.000',
    'expires_at' => '2026-03-01 11:05:00.000',
]);
$g10 = $service($flags(), $port, $connection)
    ->finish($customer, 'pairs', $g10token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:05:00.001'));
check(($g10['ok'] ?? null) === false && ($g10['reason'] ?? '') === 'expired', 'G10: one millisecond past the life answers expired');
$rowValues = array_values($connection->rows);
check(($rowValues[0]['accepted_at'] ?? null) === null, 'G10: the expired acceptance leaves the row open');
$g10 = $service($flags(), $port, $connection)
    ->finish($customer, 'pairs', $g10token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:05:00.000'));
check(($g10['ok'] ?? null) === true, 'G10: exactly on the life boundary the acceptance succeeds');
$checks++;

// --- G11: the minimum time -----------------------------------------------------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g11token = $seedOpen($connection, [
    'started_at' => '2026-03-01 11:00:00.000',
    'expires_at' => '2026-03-01 11:05:00.000',
]);
$games = $service($flags(), $port, $connection);
$g11 = $games->finish($customer, 'pairs', $g11token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:00:09.999'));
check(($g11['ok'] ?? null) === false && ($g11['reason'] ?? '') === 'tooFast', 'G11: one millisecond before the minimum answers tooFast');
$rowValues = array_values($connection->rows);
check(($rowValues[0]['accepted_at'] ?? null) === null, 'G11: the too fast acceptance leaves the session open');
$g11 = $games->finish($customer, 'pairs', $g11token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:00:10.000'));
check(($g11['ok'] ?? null) === true, 'G11: the same journal later succeeds');
$connection = new GameConnectionDouble();
$seedOpen($connection, [
    'started_at' => '2026-03-01 11:00:00.000',
    'expires_at' => '2026-03-01 11:05:00.000',
]);
$g11 = $service($flags(), null, $connection)
    ->finish($customer, 'pairs', $token64(), $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:00:10.000'));
check(($g11['ok'] ?? null) === false, 'G11: a foreign token stays unknown even on the boundary');
$checks++;

// --- G12: the bad journal ------------------------------------------------------------

$badJournals = [
    'not JSON' => 'not json at all',
    'object instead of a list' => '{"a":1}',
    'move of two elements' => '[[0,1]]',
    'float in a move' => '[[0.5,1,100]]',
    'a out of range' => '[[12,1,100]]',
    'a equals b' => '[[3,3,100]]',
    't below zero' => '[[0,1,-5]]',
    't below the previous move' => '[[0,1,500],[2,3,400]]',
    't past the elapsed time' => '[[0,1,60001]]',
    '1001 moves' => json_encode(array_fill(0, 1001, [0, 1, 0])),
];
$g12Ok = true;
$g12Written = true;
$g12Port = true;
foreach ($badJournals as $label => $journal) {
    $port = new GamePortDouble();
    $connection = new GameConnectionDouble();
    $g12token = $seedOpen($connection, [
        'started_at' => '2026-03-01 11:00:00.000',
        'expires_at' => '2026-03-01 12:05:00.000',
    ]);
    $answer = $service($flags(), $port, $connection)
        ->finish($customer, 'pairs', $g12token, $journal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
    $g12Ok = $g12Ok && ($answer['ok'] ?? null) === false && ($answer['reason'] ?? '') === 'badJournal';
    $rowValues = array_values($connection->rows);
    $g12Written = $g12Written && ($rowValues[0]['accepted_at'] ?? null) === null;
    $g12Port = $g12Port && $port->calls === [];
}
check($g12Ok, 'G12: every bad journal answers badJournal');
check($g12Written, 'G12: no bad journal writes the row');
check($g12Port, 'G12: no bad journal calls the port');
$checks++;

// --- G13: the party replay -----------------------------------------------------------

$deck = [0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5];
$g13 = PairsRules::simulate($deck, [[0, 2, 0]]);
check(($g13['matched'] ?? null) === 0 && ($g13['moves'] ?? null) === 1, 'G13: a move over different pair numbers removes nothing');
$g13 = PairsRules::simulate($deck, [[0, 1, 0], [0, 1, 1]]);
check(($g13['matched'] ?? null) === 1 && ($g13['moves'] ?? null) === 2, 'G13: a move over a removed card does not count');

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g13token = $seedOpen($connection);
$g13 = $service($flags(), $port, $connection)
    ->finish($customer, 'pairs', $g13token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
check(($g13['ok'] ?? null) === true && ($g13['stats']['matched'] ?? null) === 6 && ($g13['points'] ?? null) === 80, 'G13: a full party in six moves gives matched 6 and best points');

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g13token = $seedOpen($connection);
$hash = hash('sha256', $g13token);
$g13 = $service($flags(), $port, $connection)
    ->finish($customer, 'pairs', $g13token, '[[0,1,1000]]', $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
check(($g13['ok'] ?? null) === true && ($g13['points'] ?? null) === 0, 'G13: an incomplete party is accepted with 0 points');
check($port->calls === [], 'G13: an incomplete party never calls the port');
check(($connection->rows[$hash]['result_points'] ?? null) === 0, 'G13: the row stores 0 points for the incomplete party');
$checks++;

// --- G14: awarding off keeps the game running without points -------------------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g14token = $seedOpen($connection);
$g14 = $service($flags(['HollywoolEngage.config.awarding' => false]), $port, $connection)
    ->finish($customer, 'pairs', $g14token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
check(($g14['ok'] ?? null) === true && ($g14['points'] ?? null) === 0 && ($g14['capped'] ?? null) === false, 'G14: awarding off accepts the session with points 0 and capped false');
$rowValues = array_values($connection->rows);
check(($rowValues[0]['accepted_at'] ?? null) !== null && ($rowValues[0]['result_points'] ?? null) === 0, 'G14: the awarding off acceptance closes the row with points 0');
check($port->calls === [], 'G14: awarding off never calls the port');
$g14Coins = $service($flags(['HollywoolEngage.config.awarding' => false, 'HollywoolEngage.config.gamesCoinsBest' => 9]), $port, $connection)
    ->finish($customer, 'pairs', $seedOpen($connection), $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:02:00.000'));
check(($g14Coins['ok'] ?? null) === true && ($g14Coins['coins'] ?? null) === 9, 'G14: awarding off still earns the scored coins');
$g14Empty = $service($flags(['HollywoolEngage.config.awarding' => false]), $port, $connection)
    ->finish($customer, 'pairs', $seedOpen($connection), '[]', $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:02:30.000'));
check(($g14Empty['ok'] ?? null) === true && ($g14Empty['points'] ?? null) === 0, 'G14: awarding off accepts an empty party with points 0');
$service($flags(['HollywoolEngage.config.awarding' => false, 'HollywoolEngage.config.streak' => true, 'HollywoolEngage.config.timeZone' => 'UTC']), $port, $connection)
    ->finish($customer, 'pairs', $seedOpen($connection), $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:03:00.000'));
$g14StreakWrites = array_values(array_filter($connection->statements, static fn (array $s): bool => str_contains($s['sql'], 'INTO `engage_day_streak`')));
check($port->calls === [], 'G14: no awarding off case ever calls the port');
check(\count($g14StreakWrites) === 1, 'G14: awarding off still records the day streak');
$g14 = $service($flags(), $port, $connection)
    ->finish($customer, 'pairs', $seedOpen($connection), $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:04:00.000'));
check(($g14['ok'] ?? null) === true && ($g14['points'] ?? null) === 80, 'G14: with the flag on a session earns the scored points');
$checks++;

// --- G15: the port refuses -----------------------------------------------------------

$port = new GamePortDouble();
$port->answer = false;
$connection = new GameConnectionDouble();
$idBytes = random_bytes(16);
$g15token = $seedOpen($connection, ['id' => $idBytes]);
$hash = hash('sha256', $g15token);
$g15 = $service($flags(), $port, $connection)
    ->finish($customer, 'pairs', $g15token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:00:11.500'));
check(($g15['ok'] ?? null) === false && ($g15['reason'] ?? '') === 'awardingOff', 'G15: a refused port answers awardingOff');
check(\count($port->calls) === 1, 'G15: the port ran exactly once');
$call = $port->calls[0] ?? [];
check(($call['action'] ?? '') === 'game_pairs', 'G15: the port call names game_pairs');
check(($call['reference'] ?? '') === 'game:' . bin2hex($idBytes), 'G15: the port call references the session id in hex');
check(($call['points'] ?? null) === 80, 'G15: the port call carries the scored points');
check(($call['payload'] ?? null) === ['moves' => 6, 'seconds' => 11, 'matched' => 6], 'G15: the port call carries the moves, seconds and matched payload');
check(($connection->rows[$hash]['accepted_at'] ?? null) === null, 'G15: the refused acceptance leaves the row open');
$checks++;

// --- G16 / I3 / J4 / I4 / J5: the port throws ----------------------------------------

$port = new GamePortDouble();
$port->thrown = new \RuntimeException('boom');
$connection = new GameConnectionDouble();
$g16Logger = new GameLoggerDouble();
$g16token = $seedOpen($connection);
$hash = hash('sha256', $g16token);
$g16 = $service($flags(), $port, $connection, null, $g16Logger)
    ->finish($customer, 'pairs', $g16token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
check(($g16['ok'] ?? null) === false && ($g16['reason'] ?? '') === 'awardingOff',
    'G16/I3/J4: a port RuntimeException answers awardingOff');
check(\count($port->calls) === 1, 'G16/I3/J4: the port ran once');
check(\count($g16Logger->records) === 1 && ($g16Logger->records[0]['level'] ?? '') === 'error',
    'G16/I3/J4: the port error writes exactly one error line');
check(($g16Logger->records[0]['context']['source'] ?? '') === 'game_pairs'
    && ($g16Logger->records[0]['context']['exception'] ?? '') === \RuntimeException::class
    && !isset($g16Logger->records[0]['context']['customer']),
    'G16/I3/J4: the error line carries source and exception class without customer data');
check(($connection->rows[$hash]['accepted_at'] ?? null) === null, 'G16/I3/J4: a port exception leaves the row open');
check($connection->txLog !== [] && end($connection->txLog) === 'rollback', 'G16/I3/J4: the transaction log ends with a rollback');
$checks++;

$j5Port = new GamePortDouble();
$j5Port->thrown = new \Doctrine\DBAL\Exception\DeadlockException('deadlock');
$j5Connection = new GameConnectionDouble();
$j5Logger = new GameLoggerDouble();
$j5token = $seedOpen($j5Connection);
$j5hash = hash('sha256', $j5token);
$j5Caught = false;
try {
    $service($flags(), $j5Port, $j5Connection, null, $j5Logger)
        ->finish($customer, 'pairs', $j5token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
} catch (\Doctrine\DBAL\Exception\DeadlockException) {
    $j5Caught = true;
}
check($j5Caught && $j5Logger->records === [] && \count($j5Port->calls) === 1,
    'I4/J5: a game DeadlockException climbs out with no error log');
check(($j5Connection->rows[$j5hash]['accepted_at'] ?? null) === null,
    'I4/J5: a game DeadlockException leaves the session open');
$checks++;

// --- G17: best 0 ---------------------------------------------------------------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g17token = $seedOpen($connection);
$g17 = $service($flags(['HollywoolEngage.config.gamesPairsPointsBest' => 0]), $port, $connection)
    ->finish($customer, 'pairs', $g17token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
check(($g17['ok'] ?? null) === true && ($g17['points'] ?? null) === 0, 'G17: best 0 accepts the full party with 0 points');
check($port->calls === [], 'G17: a zero point acceptance never calls the port');
check(array_key_exists('points', $g17) && array_key_exists('moves', $g17) && array_key_exists('stats', $g17) && array_key_exists('matched', (array) ($g17['stats'] ?? [])) && array_key_exists('seconds', $g17), 'G17: the success answer carries points, moves, stats.matched and seconds');
check(\count(array_filter($connection->statements, static fn (array $s): bool => str_starts_with($s['sql'], 'UPDATE `engage_game_session`'))) === 1, 'G17: the zero point acceptance writes its row');
$checks++;

// --- G18: statement order ------------------------------------------------------------

$connection = new GameConnectionDouble();
$g18token = $seedOpen($connection);
$service($flags(), null, $connection)
    ->finish($customer, 'pairs', $g18token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-01 11:01:00.000'));
$txStatements = array_values(array_filter($connection->statements, static fn (array $s): bool => $s['tx']));
check($txStatements !== [] && str_contains($txStatements[0]['sql'], 'FROM `engage_game_session`') && str_contains($txStatements[0]['sql'], 'FOR UPDATE'), 'G18: the first statement of finish locks the session row FOR UPDATE');

$connection = new GameConnectionDouble();
$service($flags(), null, $connection)->start($customer, $channel, 'pairs', $now('2026-03-01 12:00:00'));
$txStatements = array_values(array_filter($connection->statements, static fn (array $s): bool => $s['tx']));
$nonProfileInserts = array_values(array_filter(
    $txStatements,
    static fn (array $s): bool => !str_starts_with($s['sql'], 'INSERT IGNORE INTO `engage_profile`'),
));
check($nonProfileInserts !== []
    && str_contains($nonProfileInserts[0]['sql'], 'FROM `engage_profile`')
    && str_contains($nonProfileInserts[0]['sql'], 'FOR UPDATE'), 'G18: start locks the profile row first');
$plainSelectsBeforeLock = [];
foreach ($txStatements as $statement) {
    if (str_contains($statement['sql'], 'FOR UPDATE')) {
        break;
    }
    if (str_starts_with($statement['sql'], 'SELECT')) {
        $plainSelectsBeforeLock[] = $statement['sql'];
    }
}
check($plainSelectsBeforeLock === [], 'G18: no plain SELECT runs before the first locking read');
check(isset($txStatements[0]) && str_starts_with($txStatements[0]['sql'], 'INSERT IGNORE INTO `engage_profile`'), 'G18: only the profile INSERT IGNORE runs before the lock');
$checks++;

// --- G19: the controller -------------------------------------------------------------

$serviceDouble = new GameServiceDouble();
$controllerWith = static fn (EngageConfig $config): GameController => new GameController($config, $serviceDouble, new OriginGuard());
$flagOn = $flags();
$member = new GameCustomerDouble($customer, false);
$channelContext = static fn (): GameChannelContextDouble => new GameChannelContextDouble($channel, $member);
$ownOrigin = static fn (array $post = []): GameRequestDouble => new GameRequestDouble('shop.example', 'https://shop.example', $post);
$contextArg = new \Shopware\Core\Framework\Context();

foreach (['start' => $ownOrigin(), 'finish' => $ownOrigin(['token' => $token64(), 'moves' => $fullJournal])] as $route => $request) {
    try {
        $controllerWith($flags(['HollywoolEngage.config.games' => false]))->{$route}($request, $channelContext(), 'pairs');
        check(false, "G19: the flag off must throw NotFoundHttpException on $route");
    } catch (NotFoundHttpException) {
        check(true, "G19: the flag off throws NotFoundHttpException on $route");
    }
}
check($serviceDouble->startCalls === [] && $serviceDouble->finishCalls === [], 'G19: the flag off stops before the service');
$checks++;

try {
    $controllerWith($flagOn)->start($ownOrigin(), new GameChannelContextDouble($channel, new GameCustomerDouble($customer, true)), 'pairs');
    check(false, 'G19: a guest must get NotFoundHttpException');
} catch (NotFoundHttpException) {
    check($serviceDouble->startCalls === [], 'G19: a guest stops before the service');
}
$checks++;
try {
    $controllerWith($flagOn)->finish(new GameRequestDouble('shop.example', 'https://shop.example', ['token' => $token64(), 'moves' => $fullJournal]), new GameChannelContextDouble($channel, null), 'pairs');
    check(false, 'G19: a null customer must get NotFoundHttpException');
} catch (NotFoundHttpException) {
    check($serviceDouble->finishCalls === [], 'G19: a null customer stops before the service');
}
$checks++;

$originService = new GameServiceDouble();
$originController = new GameController($flagOn, $originService, new OriginGuard());
$missing = $originController->start(new GameRequestDouble('shop.example', null), $channelContext(), 'pairs');
check($missing->status === 403 && ($missing->payload['reason'] ?? '') === 'origin', 'G19: a missing Origin answers 403 with reason origin');
$foreign = $originController->finish(new GameRequestDouble('shop.example', 'https://evil.example', ['token' => $token64(), 'moves' => $fullJournal]), $channelContext(), 'pairs');
check($foreign->status === 403 && ($foreign->payload['reason'] ?? '') === 'origin', 'G19: a foreign Origin answers 403 with reason origin');
check($originService->startCalls === [] && $originService->finishCalls === [], 'G19: a refused Origin never reaches the service');
$checks++;

$badParams = [
    'a 65 digit token' => ['token' => str_repeat('a', 65), 'moves' => $fullJournal],
    'a non string token' => ['token' => 5, 'moves' => $fullJournal],
    'a 60001 digit journal' => ['token' => $token64(), 'moves' => str_repeat('x', 60001)],
    'a non string journal' => ['token' => $token64(), 'moves' => ['not', 'a', 'string']],
];
$badOk = true;
foreach ($badParams as $label => $post) {
    $answer = $originController->finish($ownOrigin($post), $channelContext(), 'pairs');
    $badOk = $badOk && ($answer->payload['ok'] ?? null) === false && ($answer->payload['reason'] ?? '') === 'badRequest';
}
check($badOk, 'G19: long or non string parameters answer badRequest');
check($originService->finishCalls === [], 'G19: bad parameters never reach the service');
$checks++;

$goodStart = $originController->start($ownOrigin(), $channelContext(), 'pairs');
check(($goodStart->payload['ok'] ?? null) === true, 'G19: a good start request reaches the service');
check(($originService->startCalls[0]['game'] ?? '') === 'pairs', 'G19: the controller asks for the pairs game');
$token = $token64();
$originController->finish($ownOrigin(['token' => $token, 'moves' => $fullJournal]), $channelContext(), 'pairs');
check(($originService->finishCalls[0]['token'] ?? '') === $token && ($originService->finishCalls[0]['journal'] ?? '') === $fullJournal, 'G19: the finish request hands token and journal to the service');
$checks++;

$g19Class = new \ReflectionClass(GameController::class);
$g19Routes = $g19Class->getAttributes(\Symfony\Component\Routing\Attribute\Route::class);
check(\count($g19Routes) === 1, 'G19: the controller class carries one Route attribute');
$g19Route = $g19Routes[0]->newInstance();
$g19Defaults = method_exists($g19Route, 'getDefaults') ? $g19Route->getDefaults() : $g19Route->defaults;
check(($g19Defaults[\Shopware\Core\PlatformRequest::ATTRIBUTE_ROUTE_SCOPE] ?? null) === [\Shopware\Storefront\Framework\Routing\StorefrontRouteScope::ID], 'G19: the route scope is storefront');
check(($g19Defaults['_loginRequired'] ?? null) === true, 'G19: the route requires a login');
check(($g19Defaults[\Shopware\Core\PlatformRequest::ATTRIBUTE_NO_STORE] ?? null) === true, 'G19: the route forbids caching');
foreach ([
    'start' => ['/account/club/games/{game}/start', 'frontend.hollywool.engage.games.start'],
    'finish' => ['/account/club/games/{game}/finish', 'frontend.hollywool.engage.games.finish'],
] as $method => [$path, $name]) {
    $g19MethodRoutes = $g19Class->getMethod((string) $method)->getAttributes(\Symfony\Component\Routing\Attribute\Route::class);
    check(\count($g19MethodRoutes) === 1, "G19: the $method method carries one Route attribute");
    $g19MethodRoute = $g19MethodRoutes[0]->newInstance();
    check($g19MethodRoute->path === $path, "G19: the $method path is the shared game endpoint");
    check($g19MethodRoute->name === $name, "G19: the $method route name is the shared game name");
    check($g19MethodRoute->methods === ['POST'], "G19: the $method route accepts only POST");
}
$checks++;

$g19Source = (string) file_get_contents($src . '/Storefront/Controller/GameController.php');
check(substr_count($g19Source, "new \\DateTimeImmutable('now')") === 2, 'G19: both controller methods pass the live clock now');
$checks++;

// --- G20: the migration --------------------------------------------------------------

$migrationFiles = glob($src . '/Migration/*.php') ?: [];
$g20File = $src . '/Migration/Migration1793004000EngageGameSession.php';
check(is_file($g20File), 'G20: the game session migration exists');
$g20Digits = preg_match('/Migration(\d+)/', basename($g20File), $m) ? (int) $m[1] : 0;
$g20Content = (string) file_get_contents($g20File);
$g20Returns = preg_match('/return (\d+);/', $g20Content, $m) ? (int) $m[1] : 0;
check($g20Digits === 1793004000 && $g20Returns === $g20Digits, 'G20: the name number equals the returned number');
$previousMigration = 0;
$g20OrderOk = true;
foreach ($migrationFiles as $file) {
    $digits = preg_match('/Migration(\d+)/', basename($file), $m) ? (int) $m[1] : 0;
    $returns = preg_match('/return (\d+);/', (string) file_get_contents($file), $m) ? (int) $m[1] : 0;
    $g20OrderOk = $g20OrderOk && $digits > 0 && $returns === $digits && $digits > $previousMigration;
    $previousMigration = $digits;
}
check($g20OrderOk && $g20Digits > 1793002000, 'G20: plugin migrations rise strictly and 1793004000 follows the earlier slices');
check(is_file($src . '/Migration/Migration1793005000EngageWallet.php') && 1793005000 > $g20Digits, 'G20: the wallet migration follows sessions');
$s13Migration = $src . '/Migration/Migration1793007000EngageStreakChallenge.php';
$s13Content = is_file($s13Migration) ? (string) file_get_contents($s13Migration) : '';
check(str_contains($s13Content, 'return 1793007000;'), 'G20: the later S13 migration keeps its pinned timestamp');
check(str_contains($g20Content, 'REFERENCES `customer` (`id`) ON DELETE CASCADE'), 'G20: the rows die with the customer');
check(str_contains($g20Content, 'UNIQUE `uniq.engage_game_session_token` (`token_hash`)'), 'G20: the token hash carries the unique key');
$migrationClass = 'Hollywool\\Engage\\Migration\\Migration1793004000EngageGameSession';
$migration = new $migrationClass();
$migration->update(new GameConnectionDouble());
$migration->updateDestructive(new GameConnectionDouble());
check(true, 'G20: the migration runs against the stub connection');
$checks++;

// --- G21: hygiene --------------------------------------------------------------------

$loyaltyNeedle = 'Hollywool' . 'Loyalty';
$offenders = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $loyaltyNeedle)) {
        $offenders[] = $file->getPathname();
    }
}
check($offenders === [], 'G21: src/ names no loyalty plugin');
$checks++;
$servicesXml = (string) file_get_contents($src . '/Resources/config/services.xml');
check(str_contains($servicesXml, 'Hollywool\Engage\Service\GameSessionService'), 'G21: services.xml registers the game session service');
check(str_contains($servicesXml, 'Hollywool\Engage\Storefront\Controller\GameController'), 'G21: services.xml registers the game controller');
check(!str_contains($servicesXml, 'Loyalty'), 'G21: services.xml names no loyalty anywhere');
$checks++;

// --- H1: the game page route (order S6-B, shared route since S6-C) ----------------

$h1MethodRoutes = (new \ReflectionMethod(GameController::class, 'page'))->getAttributes(\Symfony\Component\Routing\Attribute\Route::class);
check(\count($h1MethodRoutes) === 1, 'H1: the page method carries one Route attribute');
$h1Route = $h1MethodRoutes[0]->newInstance();
check($h1Route->path === '/account/club/games/{game}', 'H1: the page path is the shared game page');
check($h1Route->name === 'frontend.hollywool.engage.games.page', 'H1: the page route name is the shared game name');
check($h1Route->methods === ['GET'], 'H1: the page route accepts only GET');
$h1ClassRoutes = (new \ReflectionClass(GameController::class))->getAttributes(\Symfony\Component\Routing\Attribute\Route::class);
check(\count($h1ClassRoutes) === 1, 'H1: the controller class carries one Route attribute');
$h1ClassRoute = $h1ClassRoutes[0]->newInstance();
$h1Defaults = method_exists($h1ClassRoute, 'getDefaults') ? $h1ClassRoute->getDefaults() : $h1ClassRoute->defaults;
check(($h1Defaults['_loginRequired'] ?? null) === true, 'H1: the page route requires a login');
check(($h1Defaults[\Shopware\Core\PlatformRequest::ATTRIBUTE_NO_STORE] ?? null) === true, 'H1: the page route forbids caching');
check(($h1Defaults[\Shopware\Core\PlatformRequest::ATTRIBUTE_ROUTE_SCOPE] ?? null) === [\Shopware\Storefront\Framework\Routing\StorefrontRouteScope::ID], 'H1: the page route scope is storefront');
$checks++;

// --- H2: the pairs page controller by file read ----------------------------------------

$gameSource = (string) file_get_contents($src . '/Storefront/Controller/GameController.php');
$pairsPagePos = strpos($gameSource, "name: 'frontend.hollywool.engage.games.page'");
$pageSource = $pairsPagePos === false ? '' : substr($gameSource, $pairsPagePos);
check($pairsPagePos !== false, 'H2: the game page route lives in the game controller');
check(str_contains($pageSource, '$this->config->games('), 'H2: the page checks the games flag');
check(str_contains($pageSource, 'getGuest()'), 'H2: the page refuses a guest');
check(str_contains($pageSource, 'NotFoundHttpException'), 'H2: the page answers 404 without a member');
check(str_contains($pageSource, "'noindex,nofollow'"), 'H2: the page marks itself noindex,nofollow');
check(str_contains($pageSource, 'ensureProfile'), 'H2: the page creates the member profile');
$checks++;

// --- H3: the game scripts stay on the game page templates only ------------------------

// All five games use HwGameShell. No game loads Phaser.
$h3PairsRel = 'storefront/page/account/club/games/pairs.html.twig';
$h3JumpsRel = 'storefront/page/account/club/games/jumps.html.twig';
$h3Match3Rel = 'storefront/page/account/club/games/match3.html.twig';
$h3CatchRel = 'storefront/page/account/club/games/catch.html.twig';
$h3Holders = [];
$h3Iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src . '/Resources/views', FilesystemIterator::SKIP_DOTS));
foreach ($h3Iterator as $h3File) {
    if (!$h3File->isFile() || $h3File->getExtension() !== 'twig') {
        continue;
    }
    $h3Content = (string) file_get_contents($h3File->getPathname());
    $h3Rel = str_replace('\\', '/', substr($h3File->getPathname(), strlen($src . '/Resources/views/')));
    foreach (['vendor/phaser.min.js', 'vendor/pixi.min.js', 'vendor/gsap.min.js', 'vendor/howler.core.min.js', 'hollywool-engage-shell.js', 'hollywool-engage-pairs.js', 'hollywool-engage-pairs-engine.js', 'hollywool-engage-pairs-art.js', 'hollywool-engage-catch.js'] as $h3Needle) {
        if (str_contains($h3Content, $h3Needle)) {
            $h3Holders[$h3Needle][] = $h3Rel;
        }
    }
}
$h3PhaserHolders = $h3Holders['vendor/phaser.min.js'] ?? [];
sort($h3PhaserHolders);
check($h3PhaserHolders === [], 'H3: the vendor/phaser.min.js script is absent from all templates');
foreach (['vendor/pixi.min.js', 'vendor/gsap.min.js', 'vendor/howler.core.min.js', 'hollywool-engage-shell.js'] as $h3ShellNeedle) {
    $h3ShellHolders = $h3Holders[$h3ShellNeedle] ?? [];
    sort($h3ShellHolders);
    $expectedHolders = \in_array($h3ShellNeedle, ['vendor/pixi.min.js', 'hollywool-engage-shell.js'], true)
        ? [$h3CatchRel, $h3JumpsRel, $h3Match3Rel, $h3PairsRel] : [$h3CatchRel, $h3Match3Rel, $h3PairsRel];
    if ($h3ShellNeedle === 'hollywool-engage-shell.js') {
        $expectedHolders[] = 'storefront/page/account/club/games/quiz.html.twig';
    }
    check($h3ShellHolders === $expectedHolders, 'H3: the ' . $h3ShellNeedle . ' script stays on the shell game page templates only');
}
check(($h3Holders['hollywool-engage-pairs.js'] ?? []) === [$h3PairsRel], 'H3: the hollywool-engage-pairs.js script stays on the pairs page template only');
check(($h3Holders['hollywool-engage-pairs-engine.js'] ?? []) === [$h3PairsRel], 'H3: the hollywool-engage-pairs-engine.js script stays on the pairs page template only');
check(($h3Holders['hollywool-engage-pairs-art.js'] ?? []) === [$h3PairsRel], 'H3: the hollywool-engage-pairs-art.js script stays on the pairs page template only');
check(($h3Holders['hollywool-engage-catch.js'] ?? []) === [$h3CatchRel], 'H3: the hollywool-engage-catch.js script stays on the catch page template only');
$h3PairsTwigCheck = (string) file_get_contents($src . '/Resources/views/' . $h3PairsRel);
check(!str_contains($h3PairsTwigCheck, 'phaser.min.js'), 'H3: the pairs template carries no phaser');

$h3Match3Twig = (string) file_get_contents($src . '/Resources/views/' . $h3Match3Rel);
check(!str_contains($h3Match3Twig, 'phaser.min.js'), 'H3: the match3 template carries no phaser');
foreach (['vendor/pixi.min.js', 'vendor/gsap.min.js', 'vendor/howler.core.min.js', 'hollywool-engage-shell.js'] as $h3Match3Script) {
    check(str_contains($h3Match3Twig, $h3Match3Script), "H3: the match3 template loads $h3Match3Script");
}
$h3ShellDeferred = true;
foreach (preg_split('/\r?\n/', $h3Match3Twig) as $h3Line) {
    if (str_contains($h3Line, 'hollywool-engage-shell.js')) {
        $h3ShellDeferred = $h3ShellDeferred && str_contains($h3Line, 'defer');
    }
}
check($h3ShellDeferred, 'H3: the hollywool-engage-shell.js script loads with defer');
$checks++;

// --- H4: hygiene of the pairs scripts (game, engine and art) --------------------------

// The pairs game runs on the shared shell: the requests live in the shared api
// helper, the input and the stage host in the shell, so the game script, the
// pairs engine and the pairs art module stay pure front end files.
$pairsJsPath = $src . '/Resources/public/hollywool-engage-pairs.js';
$pairsJs = (string) file_get_contents($pairsJsPath);
check(filesize($pairsJsPath) < 30000, 'H4: the pairs script stays under 30000 bytes');
check(!str_contains($pairsJs, 'innerHTML'), 'H4: the pairs script builds text only through textContent');
check(preg_match('/[\x{0410}-\x{044F}\x{0401}\x{0451}]/u', $pairsJs) !== 1, 'H4: the pairs script carries no Cyrillic');
check(!str_contains($pairsJs, 'http://') && !str_contains($pairsJs, 'https://'), 'H4: the pairs script requests no foreign hosts');
check(str_contains($pairsJs, 'window.HwEngageApi'), 'H4: the pairs script plays its requests through the shared game api');
check(str_contains($pairsJs, 'window.HwGameShell'), 'H4: the pairs script runs on the shared shell');
check(!str_contains($pairsJs, 'window.fetch') && !str_contains($pairsJs, 'fetch('), 'H4: the pairs script owns no fetch call of its own');
foreach (['hollywool-engage-pairs-engine.js' => 8000, 'hollywool-engage-pairs-art.js' => 22000] as $h4Module => $h4Limit) {
    $h4Path = $src . '/Resources/public/' . $h4Module;
    $h4Source = (string) file_get_contents($h4Path);
    check(filesize($h4Path) < $h4Limit, 'H4: the ' . $h4Module . ' module stays under ' . $h4Limit . ' bytes');
    check(!str_contains($h4Source, 'innerHTML'), 'H4: the ' . $h4Module . ' module builds no markup');
    check(preg_match('/[\x{0410}-\x{044F}\x{0401}\x{0451}]/u', $h4Source) !== 1, 'H4: the ' . $h4Module . ' module carries no Cyrillic');
    check(!str_contains($h4Source, 'http://') && !str_contains($h4Source, 'https://'), 'H4: the ' . $h4Module . ' module requests no foreign hosts');
    check(str_contains($h4Source, 'module.exports'), 'H4: the ' . $h4Module . ' module loads in node for the twin test');
}
$checks++;

// --- H5: the games snippet group over the four locales ---------------------------------

$h5Expected = [
    'title', 'intro', 'playAgain', 'boardLabel', 'cardsLabel', 'cardClosed',
    'cardOpen', 'cardFound', 'announce', 'resultPoints', 'resultZero', 'wait',
    'engineMissing', 'limit', 'tooFast', 'expired', 'unknownSession',
    'alreadyAccepted', 'badJournal', 'badRequest', 'awardingOff',
    'notConfigured', 'originDenied', 'error',
];
$h5KeySets = [];
foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $h5Locale) {
    $h5Data = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $h5Locale . '.json'), true);
    $h5Games = is_array($h5Data) ? ($h5Data['hollywool']['engage']['games'] ?? null) : null;
    check(is_array($h5Games), 'H5: the games group exists in ' . $h5Locale);
    $h5Keys = is_array($h5Games) ? array_keys($h5Games) : [];
    sort($h5Keys);
    $h5KeySets[$h5Locale] = serialize($h5Keys);
    foreach ($h5Expected as $h5Key) {
        check(in_array($h5Key, $h5Keys, true), 'H5: ' . $h5Locale . ' carries games.' . $h5Key);
    }
    foreach ($h5Games ?: [] as $h5Value) {
        check(is_string($h5Value) && trim($h5Value) !== '', 'H5: ' . $h5Locale . ' carries only non empty games texts');
    }
}
check(count(array_unique($h5KeySets)) === 1, 'H5: all four locales carry the same games keys');
$checks++;

// --- H6: the pairs page template --------------------------------------------------------

$pairsTwigPath = $src . '/Resources/views/storefront/page/account/club/games/pairs.html.twig';
$pairsTwig = (string) file_get_contents($pairsTwigPath);
check(str_contains($pairsTwig, "path('frontend.hollywool.engage.games.start', {game: 'pairs'})"), 'H6: the page template names the shared start route');
check(str_contains($pairsTwig, "path('frontend.hollywool.engage.games.finish', {game: 'pairs'})"), 'H6: the page template names the shared finish route');
foreach (['not-configured', 'limit', 'bad-request', 'bad-journal', 'unknown-session', 'already-accepted', 'expired', 'too-fast', 'awarding-off', 'origin-denied', 'error'] as $h6Reason) {
    check(str_contains($pairsTwig, 'data-text-' . $h6Reason), 'H6: the page template carries data-text-' . $h6Reason);
}
$h6Order = [
    'vendor/pixi.min.js', 'vendor/gsap.min.js', 'vendor/howler.core.min.js',
    'hollywool-engage-shell.js', 'hollywool-engage-pairs-engine.js', 'hollywool-engage-pairs-art.js',
    'hollywool-engage-api.js', 'hollywool-engage-pairs.js',
];
preg_match_all("~<script src=\"\{\{ asset\('bundles/hollywoolengage/([^']+)'\) \}\}\" defer></script>~", $pairsTwig, $h6Scripts);
check($h6Scripts[1] === $h6Order, 'H6: the pairs scripts load in dependency order with defer');
$checks++;

// --- H7: the vendored files keep their pinned sums --------------------------------------

foreach (['phaser.min.js', 'phaser-LICENSE.md'] as $removedArtifact) {
    check(!file_exists($src . '/Resources/public/vendor/' . $removedArtifact), 'H7: the unused Phaser files are absent');
}
foreach ([
    'pixi.min.js' => 'f049bd1ae2a586a7eb5c66ade02636149e02215f8c524d7863cdbbc5a17efbe1',
    'pixi-LICENSE.md' => '5ce7447bc57f7349ffc48338782fbcabe613696e00712b20d66bc58e780f9473',
    'gsap.min.js' => '3d1bea374ab1b703cc5c4105358eec63c4465efdc573931dc116e34a0a190c1b',
    'gsap-LICENSE.md' => '932911f6655bc8dfb980f161a4053bba32bdee308747f12409c11d9066a650f6',
    'howler.core.min.js' => 'e7b836445d8c44bddc99b7678fa336a9d5c5ede27cc709c5fae8b1748ba7431b',
    'howler-LICENSE.md' => '0ad5aef7beeb552832fe01db1c46933f948dfe5da35017bd0efa0006ffd2ced9',
] as $h7Name => $h7Sum) {
    check(hash_file('sha256', $src . '/Resources/public/vendor/' . $h7Name) === $h7Sum, 'H7: the vendored ' . $h7Name . ' keeps its pinned sum');
}
$checks++;

// --- G22: the awarding master switch needs no tasks flag (order S6-A2) ----------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g22token = $seedOpen($connection);
$g22 = $service($flags(['HollywoolEngage.config.tasks' => false]), $port, $connection)
    ->finish($customer, 'pairs', $g22token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
check(($g22['ok'] ?? null) === true && ($g22['points'] ?? null) === 80, 'G22: a full party scores while the tasks flag is off');
check(\count($port->calls) === 1 && ($port->calls[0]['action'] ?? '') === 'game_pairs', 'G22: the port was called once with game_pairs');
$checks++;

// --- G23: the daily limit over the calendar day in the setting zone -------------------

$connection = new GameConnectionDouble();
$g23flags = $flags(['HollywoolEngage.config.gamesSessionsPerDay' => 2, 'HollywoolEngage.config.timeZone' => 'Europe/Berlin']);
$games = $service($g23flags, null, $connection);
$g23a = $games->start($customer, $channel, 'pairs', $utc('2026-03-01 12:00:00'));
$g23b = $games->start($customer, $channel, 'pairs', $utc('2026-03-01 12:01:00'));
check(($g23a['ok'] ?? null) === true && ($g23b['ok'] ?? null) === true, 'G23: the first two starts of the day pass');
$g23c = $games->start($customer, $channel, 'pairs', $utc('2026-03-01 12:02:00'));
check(($g23c['ok'] ?? null) === false && ($g23c['reason'] ?? '') === 'limit', 'G23: the third start of the day answers limit');
check($rowsOf($connection) === 2, 'G23: the refused start writes no row');
$g23d = $games->start($customer, $channel, 'pairs', $utc('2026-03-01 23:30:00'));
check(($g23d['ok'] ?? null) === true, 'G23: the first start of the next day in the setting zone passes');
$checks++;

// --- G24: a day limit of 0 means no day limit -----------------------------------------

$connection = new GameConnectionDouble();
$games = $service($flags(['HollywoolEngage.config.gamesSessionsPerDay' => 0]), null, $connection);
$g24ok = true;
for ($g24 = 0; $g24 < 10; $g24++) {
    $g24answer = $games->start($customer, $channel, 'pairs', $utc('2026-03-01 12:00:00'));
    $g24ok = $g24ok && ($g24answer['ok'] ?? null) === true;
}
check($g24ok, 'G24: a day limit of 0 brings no day limit, ten starts pass under the hourly limit of ten');
check($rowsOf($connection) === 10, 'G24: ten session rows');
$g24over = $games->start($customer, $channel, 'pairs', $utc('2026-03-01 12:00:00'));
check(($g24over['ok'] ?? null) === false && ($g24over['reason'] ?? '') === 'limit', 'G24: the eleventh start hits the hourly limit');
$checks++;

// --- G25: the session life stays above the minimum, times live in UTC -------------------

$g25flags = $flags(['HollywoolEngage.config.gamesSessionTtlSeconds' => 10, 'HollywoolEngage.config.gamesPairsMinSeconds' => 10]);
$g25raised = $service($g25flags, null, new GameConnectionDouble())->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00'));
check(($g25raised['expiresInSeconds'] ?? null) === 15, 'G25: the life covers the minimum seconds plus the level preview of 3250 ms');
$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$games = $service($g25flags, $port, $connection);
$g25start = $games->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00'));
check(($g25start['expiresInSeconds'] ?? null) === 15, 'G25: start answers the raised life');
$g25first = $games->finish($customer, 'pairs', (string) $g25start['token'], $openingsFor((array) $g25start['deal']['deck']), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:10.500'));
check(($g25first['ok'] ?? null) === true, 'G25: at 10.5 seconds the party is accepted, past the minimum and inside the raised life');
$g25second = $games->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00'));
$g25late = $games->finish($customer, 'pairs', (string) $g25second['token'], $openingsFor((array) $g25second['deal']['deck']), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:15.500'));
check(($g25late['ok'] ?? null) === false && ($g25late['reason'] ?? '') === 'expired', 'G25: at 15.5 seconds the session answers expired');
$g25connection = new GameConnectionDouble();
$service($g25flags, null, $g25connection)
    ->start($customer, $channel, 'pairs', new \DateTimeImmutable('2026-03-01 13:00:00', new \DateTimeZone('Europe/Berlin')));
$g25row = array_values($g25connection->rows);
check(($g25row[0]['started_at'] ?? '') === '2026-03-01 12:00:00.000', 'G25: session times are stored in UTC, not in the wall clock of the zone');
$checks++;

// --- G26: the channel of the session row is compared to the request channel ------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g26token = $seedOpen($connection, ['sales_channel_id' => hex2bin($other)]);
$g26 = $service($flags(), $port, $connection)
    ->finish($customer, 'pairs', $g26token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
check(($g26['ok'] ?? null) === false && ($g26['reason'] ?? '') === 'unknownSession', 'G26: a session of another channel answers unknownSession');
$rowValues = array_values($connection->rows);
check(($rowValues[0]['accepted_at'] ?? null) === null, 'G26: the foreign channel acceptance writes nothing');
check($port->calls === [], 'G26: the foreign channel acceptance never calls the port');
$checks++;

// --- G27: alreadyAccepted carries the saved result --------------------------------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g27token = $seedOpen($connection);
$games = $service($flags(), $port, $connection);
$g27first = $games->finish($customer, 'pairs', $g27token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
check(($g27first['ok'] ?? null) === true && ($g27first['points'] ?? null) === 80 && ($g27first['moves'] ?? null) === 6 && ($g27first['seconds'] ?? null) === 60, 'G27: the first acceptance carries its result');
$g27 = $games->finish($customer, 'pairs', $g27token, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:02:00.000'));
check(($g27['ok'] ?? null) === false && ($g27['reason'] ?? '') === 'alreadyAccepted', 'G27: the repeat answers alreadyAccepted');
check(($g27['points'] ?? null) === 80 && ($g27['moves'] ?? null) === 6 && ($g27['seconds'] ?? null) === 60, 'G27: alreadyAccepted carries the saved result numbers');
$checks++;

// --- G28: the housekeeping of old unaccepted sessions -----------------------------------

$port = new GamePortDouble();
$connection = new GameConnectionDouble();
$g28stale = $connection->seedRow([
    'customer_id' => $customerBytes,
    'game_type' => 'pairs',
    'started_at' => '2026-02-21 11:00:00.000',
    'expires_at' => '2026-02-21 11:05:00.000',
]);
$g28fresh = $connection->seedRow([
    'customer_id' => $customerBytes,
    'game_type' => 'pairs',
    'started_at' => '2026-02-23 11:00:00.000',
    'expires_at' => '2026-02-23 11:30:00.000',
]);
$g28accepted = $connection->seedRow([
    'customer_id' => $customerBytes,
    'game_type' => 'pairs',
    'started_at' => '2026-02-20 11:00:00.000',
    'expires_at' => '2026-02-20 11:05:00.000',
    'accepted_at' => '2026-02-20 11:01:00.000',
]);
$g28foreign = $connection->seedRow([
    'customer_id' => hex2bin($other),
    'game_type' => 'pairs',
    'started_at' => '2026-02-21 11:00:00.000',
    'expires_at' => '2026-02-21 11:05:00.000',
]);
$service($flags(), $port, $connection)->start($customer, $channel, 'pairs', $utc('2026-03-01 12:00:00'));
check(!isset($connection->rows[$g28stale]), 'G28: an unaccepted session expired 8 days ago is removed on the next start');
check(isset($connection->rows[$g28fresh]), 'G28: an unaccepted session expired 6 days ago stays');
check(isset($connection->rows[$g28accepted]), 'G28: an accepted session stays');
check(isset($connection->rows[$g28foreign]), 'G28: a session of another customer stays');
$checks++;

// --- G29: journal positions outside the deck give badJournal ----------------------------

foreach (['a position of minus one' => '[[-1,1,1000]]', 'a position at the card count' => '[[12,1,1000]]'] as $g29label => $g29journal) {
    $port = new GamePortDouble();
    $connection = new GameConnectionDouble();
    $g29token = $seedOpen($connection);
    $g29 = $service($flags(), $port, $connection)
        ->finish($customer, 'pairs', $g29token, $g29journal, $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
    check(($g29['ok'] ?? null) === false && ($g29['reason'] ?? '') === 'badJournal', "G29: $g29label gives badJournal");
}
$checks++;

// --- G30: the controller reads the body through all() with the token shape rule ---------

$g30Service = new GameServiceDouble();
$g30Controller = new GameController($flagOn, $g30Service, new OriginGuard());
try {
    $g30 = $g30Controller->finish($ownOrigin(['token' => $token64(), 'moves' => ['x']]), $channelContext(), 'pairs');
    check(($g30->payload['ok'] ?? null) === false && ($g30->payload['reason'] ?? '') === 'badRequest', 'G30: a moves array answers badRequest');
} catch (\Throwable) {
    check(false, 'G30: a moves array must answer badRequest without an exception');
}
check($g30Service->finishCalls === [], 'G30: a moves array never reaches the service');
try {
    $g30 = $g30Controller->finish($ownOrigin(['token' => str_repeat('a', 63), 'moves' => $fullJournal]), $channelContext(), 'pairs');
    check(($g30->payload['ok'] ?? null) === false && ($g30->payload['reason'] ?? '') === 'badRequest', 'G30: a token of 63 digits answers badRequest');
} catch (\Throwable) {
    check(false, 'G30: a token of 63 digits must answer badRequest without an exception');
}
try {
    $g30Controller->finish($ownOrigin(['token' => $token64(), 'moves' => $fullJournal]), new GameChannelContextDouble($channel, new GameCustomerDouble($customer, true)), 'pairs');
    check(false, 'G30: a direct guest call must get NotFoundHttpException from the finish route');
} catch (NotFoundHttpException) {
    check(true, 'G30: a direct guest call gets 404 (the core answers 403 on JSON routes with _loginRequired)');
}
$checks++;

// --- G31: DealFilter and locale forwarding in GameSessionService (order S10) ---------

$g31filteredRule = new class implements \Hollywool\Engage\Service\GameRules, \Hollywool\Engage\Service\Game\DealFilter {
    /** @var list<array<string, mixed>> */
    public array $seenDealNumbers = [];
    /** @var list<array<string, mixed>> */
    public array $seenJudgeNumbers = [];

    public function type(): string { return 'filtered'; }
    public function page(): ?string { return null; }
    public function defaults(): array { return []; }
    public function numbers(EngageConfig $config, ?string $salesChannelId): array { return ['pointsBest' => 10, 'minSeconds' => 5]; }
    public function deal(array $numbers, \Closure $random): array
    {
        $this->seenDealNumbers[] = $numbers;
        return ['shown' => 'yes', 'answerKey' => [1, 2]];
    }
    public function publicDeal(array $deal): array
    {
        unset($deal['answerKey']);
        return $deal;
    }
    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?\Hollywool\Engage\Service\GameResult
    {
        $this->seenJudgeNumbers[] = $numbers;
        return new \Hollywool\Engage\Service\GameResult(isset($deal['answerKey']) ? 10 : 0, 0, []);
    }
};
$g31conn = new GameConnectionDouble();
$g31port = new GamePortDouble();
$g31service = $service($flags(['HollywoolEngage.config.gamesSessionTtlSeconds' => 1]), $g31port, $g31conn, new GameRulesRegistry([$g31filteredRule]));
$g31start = $g31service->start($customer, $channel, 'filtered', $utc('2026-03-01 11:00:00.000'), 'de-DE');
check(($g31start['deal'] ?? null) === ['shown' => 'yes'], 'G31: start returns publicDeal() when DealFilter is implemented');
check(($g31start['expiresInSeconds'] ?? null) === 6, 'G31: a game without a timed deal still gets the minimum play time plus one second');
$g31row = array_values($g31conn->rows)[0] ?? [];
$g31stored = json_decode((string) ($g31row['deal'] ?? ''), true);
check($g31stored === ['shown' => 'yes', 'answerKey' => [1, 2], 'numbers' => ['pointsBest' => 10, 'minSeconds' => 5, 'locale' => 'de-DE', 'coinsBest' => 0]], 'G31: session row stores the full deal with numbers');
$g31finish = $g31service->finish($customer, 'filtered', (string) $g31start['token'], '[]', $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:05.000'), 'de-DE');
check(($g31finish['points'] ?? null) === 10, 'G31: judge receives full stored deal');
check(($g31filteredRule->seenDealNumbers[0]['locale'] ?? null) === 'de-DE'
    && ($g31filteredRule->seenJudgeNumbers[0]['locale'] ?? null) === 'de-DE',
    'G31: locale reaches numbers in deal() and judge()');
$g31service->start($customer, $channel, 'filtered', $utc('2026-03-01 11:01:00.000'));
check(($g31filteredRule->seenDealNumbers[1]['locale'] ?? null) === 'en-GB', 'G31: omitted locale defaults to en-GB');
$checks++;

// --- G32: deal-time numbers and legacy row fallback (order S10-A3) -------------------

$g32conn = new GameConnectionDouble();
$g32port = new GamePortDouble();
$g32startFlags = $flags([
    'HollywoolEngage.config.gamesPairsMinSeconds' => 5,
    'HollywoolEngage.config.gamesPairsPointsBest' => 40,
    'HollywoolEngage.config.gamesPairsPointsWorst' => 10,
]);
$g32start = $service($g32startFlags, $g32port, $g32conn)
    ->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00.000'), 'en-GB');
check(!array_key_exists('numbers', (array) ($g32start['deal'] ?? [])), 'G32: public deal carries no numbers key');
$g32row = $g32conn->rows[hash('sha256', (string) $g32start['token'])] ?? [];
$g32stored = json_decode((string) ($g32row['deal'] ?? ''), true);
check(($g32stored['numbers']['pointsBest'] ?? null) === 40 && ($g32stored['numbers']['minSeconds'] ?? null) === 5,
    'G32: stored deal saves deal-time numbers');

$g32finishFlags = $flags([
    'HollywoolEngage.config.gamesPairsMinSeconds' => 30,
    'HollywoolEngage.config.gamesPairsPointsBest' => 10,
    'HollywoolEngage.config.gamesPairsPointsWorst' => 5,
]);
$g32finish = $service($g32finishFlags, $g32port, $g32conn)
    ->finish($customer, 'pairs', (string) $g32start['token'], $openingsFor((array) $g32start['deal']['deck']), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:10.000'), 'en-GB');
check(($g32finish['ok'] ?? null) === true && ($g32finish['points'] ?? null) === 40,
    'G32: finish uses stored minSeconds and pointsBest after config change');

$g32legacyConn = new GameConnectionDouble();
$g32legacyToken = $seedOpen($g32legacyConn);
$g32legacy = $service($flags(['HollywoolEngage.config.gamesPairsPointsBest' => 35]), new GamePortDouble(), $g32legacyConn)
    ->finish($customer, 'pairs', $g32legacyToken, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'), 'en-GB');
check(($g32legacy['ok'] ?? null) === true && ($g32legacy['points'] ?? null) === 35,
    'G32: legacy row without numbers falls back to current config');
$checks++;

// --- G33: quiz session life covers questionCount * (questionMs + transport) + questionMs + minSeconds + 1 (S10-A5)

$g33QuizDir = $src . '/Resources/quiz';
if (!is_file($g33QuizDir . '/en-GB.json')) {
    $g33OpenQuizDir = sys_get_temp_dir() . '/hw-engage-g33-quiz-' . bin2hex(random_bytes(6));
    mkdir($g33OpenQuizDir, 0777, true);
    register_shutdown_function(static function () use ($g33OpenQuizDir): void {
        @unlink($g33OpenQuizDir . '/en-GB.json');
        @rmdir($g33OpenQuizDir);
    });
    $g33Items = [];
    for ($i = 1; $i <= 30; $i++) {
        $g33Items[] = [
            'id' => sprintf('q%02d', $i),
            'q' => sprintf('Question %d?', $i),
            'a' => [sprintf('A%d', $i), sprintf('B%d', $i), sprintf('C%d', $i), sprintf('D%d', $i)],
        ];
    }
    file_put_contents($g33OpenQuizDir . '/en-GB.json', json_encode($g33Items));
    $g33QuizDir = $g33OpenQuizDir;
}
$g33registry = new GameRulesRegistry([new PairsGame(), new QuizRules($g33QuizDir)]);
$g33conn = new GameConnectionDouble();
$g33defaultFlags = $flags([
    'HollywoolEngage.config.gamesSessionTtlSeconds' => 30,
    'HollywoolEngage.config.gamesQuizQuestionCount' => 8,
    'HollywoolEngage.config.gamesQuizQuestionMs' => 15000,
]);
$g33default = $service($g33defaultFlags, null, $g33conn, $g33registry)
    ->start($customer, $channel, 'quiz', $utc('2026-03-01 11:00:00.000'), 'en-GB');
$g33defaultMinTtl = intdiv(8 * (15000 + 12000) + 15000 + 999, 1000) + 5 + 1;
check(($g33default['expiresInSeconds'] ?? 0) >= $g33defaultMinTtl && ($g33default['expiresInSeconds'] ?? null) === 237,
    'G33: default quiz session life is raised to 237s including 96s for transport and feedback');
$g33defaultRow = $g33conn->rows[hash('sha256', (string) ($g33default['token'] ?? ''))] ?? [];
check(($g33defaultRow['expires_at'] ?? '') === '2026-03-01 11:03:57.000',
    'G33: default quiz session expires_at matches raised 237s life');

$g33ceilConn = new GameConnectionDouble();
$g33ceilFlags = $flags([
    'HollywoolEngage.config.gamesSessionTtlSeconds' => 10,
    'HollywoolEngage.config.gamesQuizQuestionCount' => 3,
    'HollywoolEngage.config.gamesQuizQuestionMs' => 5100,
]);
$g33ceil = $service($g33ceilFlags, null, $g33ceilConn, $g33registry)
    ->start($customer, $channel, 'quiz', $utc('2026-03-01 11:00:00.000'), 'en-GB');
$g33ceilMinTtl = intdiv(3 * (5100 + 12000) + 5100 + 999, 1000) + 5 + 1;
check(($g33ceil['expiresInSeconds'] ?? 0) >= $g33ceilMinTtl && ($g33ceil['expiresInSeconds'] ?? null) === 63,
    'G33: fractional quiz duration rounds up in seconds (ceil(56.4s) + 5s + 1s = 63s)');
$g33ceilRow = $g33ceilConn->rows[hash('sha256', (string) ($g33ceil['token'] ?? ''))] ?? [];
check(($g33ceilRow['expires_at'] ?? '') === '2026-03-01 11:01:03.000',
    'G33: fractional quiz session expires_at matches 63s life');

$g33longConn = new GameConnectionDouble();
$g33longFlags = $flags([
    'HollywoolEngage.config.gamesSessionTtlSeconds' => 300,
    'HollywoolEngage.config.gamesQuizQuestionCount' => 8,
    'HollywoolEngage.config.gamesQuizQuestionMs' => 15000,
]);
$g33long = $service($g33longFlags, null, $g33longConn, $g33registry)
    ->start($customer, $channel, 'quiz', $utc('2026-03-01 11:00:00.000'), 'en-GB');
check(($g33long['expiresInSeconds'] ?? 0) >= $g33defaultMinTtl && ($g33long['expiresInSeconds'] ?? null) === 300,
    'G33: configured TTL above quiz minimum stays 300s');
$checks++;

// --- H8: the pairs art module and the drawing contracts --------------------------------

// The art module draws the twenty motifs by code with numeric colours in the
// PixiJS v8 fill and stroke objects; the game script takes every motif through
// the skin loader by its snake_case name, keeps the stable card index in the
// journal and closes a missed pair on the third tap without a timer.
$h8JsPath = $src . '/Resources/public/hollywool-engage-pairs.js';
$h8Js = (string) file_get_contents($h8JsPath);
$h8ArtPath = $src . '/Resources/public/hollywool-engage-pairs-art.js';
$h8Art = (string) file_get_contents($h8ArtPath);
check(preg_match_all('/fill\(\{\s*color:\s*[\x27\x22]/', $h8Art) === 0, 'H8: no fill call takes a string colour');
check(preg_match_all('/stroke\(\{[^}]*color:\s*[\x27\x22]/', $h8Art) === 0, 'H8: no stroke call takes a string colour');
check(preg_match_all('/key:\s*[\x27\x22][a-z0-9_]+[\x27\x22]/', $h8Art) === 20, 'H8: the art module carries exactly twenty snake_case motif keys');
check(substr_count($h8Art, 'g.ellipse(0, r * 0.92, r * 0.8, r * 0.16);') === 1, 'H8: every motif stands on the shared grounded shadow');
check(substr_count($h8Art, 'g.roundRect(-half, -half, size, size, size * 0.12);') >= 2, 'H8: the card back and face share the rounded card shape');
check(substr_count($h8Art, 'g.moveTo(x - size * 0.085, y);') === 1 && substr_count($h8Art, 'g.lineTo(x, y + size * 0.075);') === 1, 'H8: the card back knits the stockinette chevron columns');
check(str_contains($h8Js, 'createAssetSkinLoader'), 'H8: the pairs script loads its motifs through the shared skin loader');
check(str_contains($h8Js, 'skinSprite(MOTIFS[motifIndex].key'), 'H8: a motif texture is looked up by its snake_case name');
check(str_contains($h8Js, 'journal.push([index, Math.max(0, Math.floor(now - game.startAt))]);'), 'H8: the v2 journal records every opening with its stable card index');
check(str_contains($h8Js, 'game.journal.push([a, b, Math.max(0, Math.floor(now - game.startAt))]);'), 'H8: an old v1 deal keeps the v1 pair journal');
check(str_contains($h8Js, "if (game.openCard === -1) {\n            for (var i = 0; i < game.state.length; i++) {\n                if (game.state[i] === 1) {"), 'H8: the third tap closes the open mismatched pair without a timer');
check(preg_match_all('/\bsetTimeout\s*\(/', $h8Js) === 2
    && str_contains($h8Js, 'window.setTimeout(sendFinish, ms);')
    && str_contains($h8Js, 'timer = window.setTimeout(function () {'),
    'H8: only the shared finish wait and the preview stay on timers');
check(str_contains($h8Js, 'name === \'enter\' || name === \'space\''), 'H8: Enter and Space open the card under the cursor');
check(str_contains($h8Js, 'neighborOf(game.cursor, name)'), 'H8: the arrows walk the grid cell by cell');
check(str_contains($h8Js, 'gridOf(cards, portrait)'), 'H8: the grid follows the card count and the screen orientation');
check(str_contains($h8Js, 'portrait ? [rows, cols] : [cols, rows]'), 'H8: a narrow phone transposes the grid, the card indices stay stable');
check(str_contains($h8Js, 'errorLimit > 0 && game.errors > game.errorLimit'), 'H8: the round ends when the misses pass the level error limit');
$checks++;

// --- H9: the club card styles live in their own stylesheet -------------------------------

$h9ClubCss = (string) file_get_contents($src . '/Resources/public/hollywool-engage-club.css');
check(str_contains($h9ClubCss, '.hw-club__games-list'), 'H9: the club stylesheet styles the games list');
check(str_contains($h9ClubCss, '.hw-club__games-card'), 'H9: the club stylesheet styles the games card');
$h9PairsCss = (string) file_get_contents($src . '/Resources/public/hollywool-engage-pairs.css');
check(!str_contains($h9PairsCss, '.hw-club__games-card'), 'H9: the pairs stylesheet keeps no club card style');
check(!str_contains($h9PairsCss, '.hw-club__games-list'), 'H9: the pairs stylesheet keeps no club games list style');
check(str_contains($h9PairsCss, 'overflow: hidden;'), 'H9: the pairs board never scrolls: the grid always fits');
check(str_contains($h9PairsCss, 'touch-action: pinch-zoom'), 'H9: the pairs board allows browser magnification');
check(str_contains($h9PairsCss, 'min-height: 44px;'), 'H9: the pairs buttons keep the 44px touch target');
$checks++;

// --- H10: the club template links each stylesheet exactly once ---------------------------

$h10ClubTwig = (string) file_get_contents($src . '/Resources/views/storefront/page/account/club/index.html.twig');
check(substr_count($h10ClubTwig, 'hollywool-engage-club.css') === 1, 'H10: the club template links the club stylesheet once');
check(substr_count($h10ClubTwig, 'hollywool-engage-calendar.css') === 1, 'H10: the club template links the calendar stylesheet once');
check(str_contains($h10ClubTwig, '<ul class="hw-club__games-list">'), 'H10: the games list is a real list');
$checks++;

// --- H11: the page controller survives a missing page loader -----------------------------

// Twig engine stand-in for the page checks: the aliased engine answers
// getLoader() with the fixed loader, so the controller type check passes without
// the twig vendor.
if (!class_exists(\Twig\Environment::class)) {
    final class PairsTwigEngine
    {
        public function __construct(private readonly object $loader)
        {
        }

        public function getLoader(): object
        {
            return $this->loader;
        }
    }

    class_alias(PairsTwigEngine::class, 'Twig\Environment');
}

/** Loader stand-in: answers exists() out of a fixed template name list. */
final class PairsExistsLoader
{
    public function __construct(private readonly array $names = [])
    {
    }

    public function exists(string $name): bool
    {
        return \in_array($name, $this->names, true);
    }
}

$h11rules = new GameRulesRegistry([new PairsGame()]);
$h11twig = new PairsTwigEngine(new PairsExistsLoader([
    '@HollywoolEngage/storefront/page/account/club/games/pairs.html.twig',
]));
$h11controller = new GameController($flags(), new GameServiceDouble(), new OriginGuard(), $h11rules, null, null, $h11twig);
$h11context = new GameChannelContextDouble($channel, new GameCustomerDouble($customer, false));
try {
    $h11controller->page(new GameRequestDouble('shop.example', null), $h11context, 'pairs');
    check(false, 'H11: a missing page loader must answer 404');
} catch (NotFoundHttpException) {
    check(true, 'H11: a missing page loader answers 404');
} catch (\Throwable $h11error) {
    check(false, 'H11: a missing page loader must answer 404, got ' . $h11error::class);
}
$checks++;

// --- H12: the page controller by behaviour ------------------------------------------------

$h12rules = new GameRulesRegistry([new PairsGame()]);
$h12twig = new PairsTwigEngine(new PairsExistsLoader([
    '@HollywoolEngage/storefront/page/account/club/games/pairs.html.twig',
]));
$h12connection = new GameConnectionDouble();
$h12profiles = new \Hollywool\Engage\Service\ProfileStore($h12connection);
$h12page = new \Shopware\Storefront\Page\GenericPage();
$h12page->metaInformation = new \Shopware\Storefront\Page\MetaInformation();
$h12loader = new \Shopware\Storefront\Page\GenericPageLoader($h12page);
$h12context = new GameChannelContextDouble($channel, new GameCustomerDouble($customer, false));

$h12off = new GameController($flags(['HollywoolEngage.config.games' => false]), new GameServiceDouble(), new OriginGuard(), $h12rules, $h12loader, $h12profiles, $h12twig);
try {
    $h12off->page(new GameRequestDouble('shop.example', null), $h12context, 'pairs');
    check(false, 'H12: a flag off page must answer 404');
} catch (NotFoundHttpException) {
    check(true, 'H12: a flag off page answers 404');
}

$h12guest = new GameChannelContextDouble($channel, new GameCustomerDouble($customer, true));
$h12on = new GameController($flags(), new GameServiceDouble(), new OriginGuard(), $h12rules, $h12loader, $h12profiles, $h12twig);
try {
    $h12on->page(new GameRequestDouble('shop.example', null), $h12guest, 'pairs');
    check(false, 'H12: a guest page must answer 404');
} catch (NotFoundHttpException) {
    check(true, 'H12: a guest page answers 404');
}

$h12answer = $h12on->page(new GameRequestDouble('shop.example', null), $h12context, 'pairs');
check($h12answer instanceof \Symfony\Component\HttpFoundation\Response, 'H12: the member page answers a response');
check(($h12on->rendered[0]['template'] ?? '') === '@HollywoolEngage/storefront/page/account/club/games/pairs.html.twig', 'H12: the member page renders the pairs template');
check($h12page->metaInformation->robots === 'noindex,nofollow', 'H12: the page marks itself noindex,nofollow');
$h12found = false;
foreach ($h12connection->statements as $h12statement) {
    if (str_starts_with($h12statement['sql'], 'INSERT IGNORE INTO `engage_profile`')) {
        $h12found = true;
    }
}
check($h12found, 'H12: the page creates the member profile with INSERT IGNORE');
$checks++;

// --- H13: the word scan reaches the vendor directory -------------------------

$h13Needle = 'pass' . 'word';
$h13Pinned = ['pixi.min.js', 'pixi-LICENSE.md'];
$h13Scan = static function (string $root) use ($h13Needle, $h13Pinned): array {
    $hits = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $content = (string) file_get_contents($file->getPathname());
        if (!str_contains(strtolower($content), $h13Needle)) {
            continue;
        }
        // The two pinned vendor files carry the word as a third party library.
        // The probe in the temporary copy proves the scan reaches the vendor
        // directory. Any other hit is a real leak.
        if (in_array($file->getFilename(), $h13Pinned, true)) {
            continue;
        }
        $hits[] = $file->getPathname();
    }

    return $hits;
};
$h13Offenders = array_map('basename', $h13Scan($plugin));
$h13TempRoot = rtrim(sys_get_temp_dir(), '/\\') . '/hw-engage-h13-' . bin2hex(random_bytes(8));
$h13TempVendor = $h13TempRoot . '/src/Resources/public/vendor';
$h13ProbePath = $h13TempVendor . '/__word_probe.txt';
$h13ProbeHits = [];
try {
    mkdir($h13TempVendor, 0700, true);
    foreach ($h13Pinned as $h13Name) {
        $h13CopyPath = $h13TempVendor . '/' . $h13Name;
        file_put_contents($h13CopyPath, (string) file_get_contents($src . '/Resources/public/vendor/' . $h13Name));
    }
    file_put_contents($h13ProbePath, 'the probe carries ' . $h13Needle . ' on purpose');
    $h13ProbeHits = $h13Scan($h13TempRoot);
} finally {
    if (is_file($h13ProbePath)) {
        unlink($h13ProbePath);
    }
    foreach ($h13Pinned as $h13Name) {
        $h13CopyPath = $h13TempVendor . '/' . $h13Name;
        if (is_file($h13CopyPath)) {
            unlink($h13CopyPath);
        }
    }
    foreach ([
        $h13TempVendor,
        $h13TempRoot . '/src/Resources/public',
        $h13TempRoot . '/src/Resources',
        $h13TempRoot . '/src',
        $h13TempRoot,
    ] as $h13Dir) {
        if (is_dir($h13Dir)) {
            rmdir($h13Dir);
        }
    }
}
check($h13ProbeHits === [$h13ProbePath], 'H13: the word probe inside the temporary vendor directory is found');
check($h13Offenders === [], 'H13: the word scan leaks nothing outside the pinned vendor files');
$checks++;

// --- B21: session TTL, unknown game 404, origin reasonText, Twig tag (order S6-B3) -----

$b21Connection = new GameConnectionDouble();
$b21ShowOnly = $service(
    $flags([
        'HollywoolEngage.config.gamesSessionTtlSeconds' => 1,
        'HollywoolEngage.config.gamesPairsMinSeconds' => 0,
    ]),
    null,
    $b21Connection,
)->start($customer, $channel, 'pairs', $utc('2026-03-01 12:00:00'));
check(($b21ShowOnly['ok'] ?? null) === true && ($b21ShowOnly['expiresInSeconds'] ?? 0) >= 5, 'B21: the level showMs 3250 with minSeconds 0 gives session life of at least 5 seconds');
check(($b21ShowOnly['expiresInSeconds'] ?? 0) === 5, 'B21: the level showMs 3250 with minSeconds 0 raises session life to 5 seconds');
$b21Row = array_values($b21Connection->rows);
check(($b21Row[0]['expires_at'] ?? '') === '2026-03-01 12:00:05.000', 'B21: stored expires_at matches the raised showMs life');

$b21Rules = new GameRulesRegistry([
    new class implements \Hollywool\Engage\Service\GameRules {
        public function type(): string { return 'timed'; }
        public function page(): ?string { return null; }
        public function defaults(): array { return ['MinSeconds' => 5, 'PointsBest' => 10]; }
        public function numbers(EngageConfig $config, ?string $salesChannelId): array { return ['minSeconds' => 5, 'pointsBest' => 10]; }
        public function deal(array $numbers, \Closure $random): array { return ['durationMs' => 25001]; }
        public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?\Hollywool\Engage\Service\GameResult { return new \Hollywool\Engage\Service\GameResult(0, 0, []); }
    },
    new class implements \Hollywool\Engage\Service\GameRules {
        public function type(): string { return 'both'; }
        public function page(): ?string { return null; }
        public function defaults(): array { return ['MinSeconds' => 2, 'PointsBest' => 10]; }
        public function numbers(EngageConfig $config, ?string $salesChannelId): array { return ['minSeconds' => 2, 'pointsBest' => 10]; }
        public function deal(array $numbers, \Closure $random): array { return ['durationMs' => 10000, 'showMs' => 3250]; }
        public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?\Hollywool\Engage\Service\GameResult { return new \Hollywool\Engage\Service\GameResult(0, 0, []); }
    },
]);
$b21Duration = $service($flags(['HollywoolEngage.config.gamesSessionTtlSeconds' => 10]), null, new GameConnectionDouble(), $b21Rules)
    ->start($customer, $channel, 'timed', $utc('2026-03-01 12:00:00'));
check(($b21Duration['expiresInSeconds'] ?? 0) === 32, 'B21: deal durationMs 25001 with minSeconds 5 gives life 32 seconds');
$b21Both = $service($flags(['HollywoolEngage.config.gamesSessionTtlSeconds' => 5]), null, new GameConnectionDouble(), $b21Rules)
    ->start($customer, $channel, 'both', $utc('2026-03-01 12:00:00'));
check(($b21Both['expiresInSeconds'] ?? 0) === 17, 'B21: deal durationMs 10000 plus showMs 3250 with minSeconds 2 gives life 17 seconds');

$b21Service = new GameServiceDouble();
$b21Controller = new GameController($flags(), $b21Service, new OriginGuard(), new GameRulesRegistry([new PairsGame()]));
$b21Member = new GameChannelContextDouble($channel, new GameCustomerDouble($customer, false));
foreach ([
    'start own origin' => ['start', new GameRequestDouble('shop.example', 'https://shop.example')],
    'start foreign origin' => ['start', new GameRequestDouble('shop.example', 'https://evil.example')],
    'finish own origin' => ['finish', new GameRequestDouble('shop.example', 'https://shop.example', ['token' => $token64(), 'moves' => $fullJournal])],
    'finish foreign origin' => ['finish', new GameRequestDouble('shop.example', 'https://evil.example', ['token' => $token64(), 'moves' => $fullJournal])],
] as $b21Label => [$b21Method, $b21Req]) {
    try {
        $b21Controller->{$b21Method}($b21Req, $b21Member, 'unknown_game');
        check(false, 'B21: unknown game must answer 404 on ' . $b21Label);
    } catch (NotFoundHttpException) {
        check(true, 'B21: unknown game answers 404 on ' . $b21Label);
    }
}
check($b21Service->startCalls === [] && $b21Service->finishCalls === [], 'B21: unknown game stops before the service');

$b21ApiPath = $src . '/Resources/public/hollywool-engage-api.js';
$b21ApiProbe = 'globalThis.window = {}; require(' . json_encode($b21ApiPath) . ');'
    . ' const api = window.HwEngageApi;'
    . ' const mk = (m) => ({ getAttribute: (k) => (k in m ? m[k] : null) });'
    . ' console.log(JSON.stringify({'
    . '   denied: api.reasonText(mk({"data-text-origin-denied": "denied text", "data-text-origin": "origin text", "data-text-error": "err"}), {ok: false, reason: "origin"}),'
    . '   fallback: api.reasonText(mk({"data-text-origin-denied": "", "data-text-origin": "origin text", "data-text-error": "err"}), {ok: false, reason: "origin"}),'
    . '   error: api.reasonText(mk({"data-text-error": "err"}), {ok: false, reason: "origin"})'
    . ' }));';
$b21ApiOut = [];
$b21ApiRc = 1;
exec('node -e ' . escapeshellarg($b21ApiProbe), $b21ApiOut, $b21ApiRc);
$b21ApiJson = $b21ApiRc === 0 && $b21ApiOut !== [] ? json_decode((string) end($b21ApiOut), true) : null;
check($b21ApiRc === 0 && is_array($b21ApiJson), 'B21: node probe of hollywool-engage-api.js runs cleanly');
check(($b21ApiJson['denied'] ?? null) === 'denied text', 'B21: reasonText for origin returns data-text-origin-denied');
check(($b21ApiJson['fallback'] ?? null) === 'origin text', 'B21: reasonText for origin falls back to data-text-origin when origin-denied is empty');
check(($b21ApiJson['error'] ?? null) === 'err', 'B21: reasonText for origin falls back to data-text-error when both are absent');

check(
    is_subclass_of(\Hollywool\Engage\Storefront\Twig\EngageTwigExtension::class, \Twig\Extension\AbstractExtension::class)
    && is_subclass_of(\Hollywool\Engage\Storefront\Twig\EngageTwigExtension::class, \Twig\Extension\ExtensionInterface::class),
    'B21: EngageTwigExtension extends AbstractExtension and implements Twig ExtensionInterface',
);
$b21Dom = new \DOMDocument();
$b21Dom->loadXML((string) file_get_contents($src . '/Resources/config/services.xml'));
$b21Xpath = new \DOMXPath($b21Dom);
$b21Xpath->registerNamespace('s', 'http://symfony.com/schema/dic/services');
$b21Tags = $b21Xpath->query('//s:service[@id="Hollywool\Engage\Storefront\Twig\EngageTwigExtension"]/s:tag[@name="twig.extension"]');
check($b21Tags !== false && $b21Tags->length === 1, 'B21: services.xml carries exactly one twig.extension tag on EngageTwigExtension');
$checks++;

// --- G34: coins use deal-time coinsBest (S-INT3) ------------------------------------

$g34conn = new GameConnectionDouble();
$g34port = new GamePortDouble();
$g34startFlags = $flags([
    'HollywoolEngage.config.gamesCoinsBest' => 0,
    'HollywoolEngage.config.gamesPairsMinSeconds' => 5,
    'HollywoolEngage.config.gamesPairsPointsBest' => 80,
    'HollywoolEngage.config.gamesPairsPointsWorst' => 20,
]);
$g34start = $service($g34startFlags, $g34port, $g34conn)
    ->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00.000'), 'en-GB');
$g34finishFlags = $flags([
    'HollywoolEngage.config.gamesCoinsBest' => 9,
    'HollywoolEngage.config.gamesPairsMinSeconds' => 5,
    'HollywoolEngage.config.gamesPairsPointsBest' => 80,
    'HollywoolEngage.config.gamesPairsPointsWorst' => 20,
]);
$g34svc = $service($g34finishFlags, $g34port, $g34conn);
$g34journal = $openingsFor((array) $g34start['deal']['deck']);
$g34first = $g34svc->finish($customer, 'pairs', (string) $g34start['token'], $g34journal, $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:10.000'), 'en-GB');
$g34repeat = $g34svc->finish($customer, 'pairs', (string) $g34start['token'], $g34journal, $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:11.000'), 'en-GB');
check(($g34first['ok'] ?? null) === true && ($g34first['coins'] ?? null) === 0,
    'G34: finish uses deal-time coinsBest=0 even after config changed to 9');
check(($g34repeat['reason'] ?? '') === 'alreadyAccepted' && ($g34repeat['coins'] ?? null) === 0,
    'G34: repeat finish also returns coins 0');
$checks++;

// --- G35: the v2 opening journal, the levels and the error limit ------------------------

// The level table: five levels, the grid grows 4x3, 4x4, 5x4, the preview
// shortens 3250 to 1800 ms and only the fifth level carries the error limit.
$g35AllMotifs = [];
for ($g35Offset = 0; $g35Offset < 20; $g35Offset++) {
    $g35MotifDeck = (new PairsGame())->deal(
        ['levelId' => 5],
        static fn (int $min, int $max): int => $max === 19 ? $g35Offset : $max,
    )['deck'];
    $g35MotifCounts = array_count_values($g35MotifDeck);
    check(count($g35MotifCounts) === 10 && array_unique(array_values($g35MotifCounts)) === [2], 'G35: each deal shows ten distinct motifs in pairs');
    $g35AllMotifs += $g35MotifCounts;
}
check(count($g35AllMotifs) === 20, 'G35: deals can display all twenty motifs');

$g35level = PairsRules::levelConfig(1);
check(($g35level['cards'] ?? null) === 12 && ($g35level['showMs'] ?? null) === 3250 && ($g35level['errorLimit'] ?? null) === 0, 'G35: level 1 is 12 cards, 3250 ms, no error limit');
$g35level = PairsRules::levelConfig(2);
check(($g35level['cards'] ?? null) === 16 && ($g35level['showMs'] ?? null) === 2750, 'G35: level 2 is 16 cards at 2750 ms');
$g35level = PairsRules::levelConfig(3);
check(($g35level['cards'] ?? null) === 20 && ($g35level['showMs'] ?? null) === 2250 && ($g35level['errorLimit'] ?? null) === 0, 'G35: level 3 is 20 cards at 2250 ms');
check(PairsRules::levelConfig(4)['showMs'] === 2000 && PairsRules::levelConfig(5)['showMs'] === 1800, 'G35: the preview shortens to 2000 and 1800 ms');
check(PairsRules::levelConfig(5)['errorLimit'] === 7, 'G35: level 5 carries the error limit 7');
check(PairsRules::levelConfig(0)['id'] === 1 && PairsRules::levelConfig(9)['id'] === 5, 'G35: a level outside the ladder clamps to the nearest level');

// The opening replay: attempts of two openings, a match removes both cards,
// a mismatch closes both and counts one error, a broken journal answers null.
$g35deck = [0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5];
$g35replay = PairsRules::simulateOpenings($g35deck, [[0, 100], [2, 200]]);
check(($g35replay['matched'] ?? null) === 0 && ($g35replay['errors'] ?? null) === 1 && ($g35replay['moves'] ?? null) === 1, 'G35: a mismatch counts one error and no match');
$g35replay = PairsRules::simulateOpenings($g35deck, [[0, 100], [2, 200], [4, 300], [6, 400]]);
check(($g35replay['errors'] ?? null) === 2 && ($g35replay['matched'] ?? null) === 0, 'G35: a reopened card counts as a new attempt');
$g35replay = PairsRules::simulateOpenings($g35deck, [[0, 100], [1, 200]]);
check(($g35replay['matched'] ?? null) === 1 && ($g35replay['errors'] ?? null) === 0, 'G35: two equal pair numbers match');
foreach ([
    'an opening of the open card' => [[0, 100], [0, 200]],
    'an opening of a found card' => [[0, 100], [1, 200], [0, 300]],
    'a card outside the deck' => [[12, 100]],
    'a move of one element' => [[0]],
    'a float card' => [[0.5, 100]],
    '1001 openings' => array_fill(0, 1001, [0, 1]),
] as $g35label => $g35journal) {
    check(PairsRules::simulateOpenings($g35deck, $g35journal) === null, 'G35: ' . $g35label . ' answers null');
}

// A v2 full party over the level sheet earns the best points; the start
// options fold the level into the numbers before the deal.
$g35conn = new GameConnectionDouble();
$g35port = new GamePortDouble();
$g35games = $service($flags(), $g35port, $g35conn);
$g35start = $g35games->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00.000'), 'en-GB', ['level' => 3]);
check(($g35start['deal']['levelId'] ?? null) === 3 && ($g35start['deal']['cards'] ?? null) === 20, 'G35: the start option level 3 deals 20 cards');
$g35start = $g35games->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00.000'), 'en-GB', ['level' => 99]);
check(($g35start['deal']['levelId'] ?? null) === 5, 'G35: a level above the ladder clamps to the fifth level');
$g35finish = $g35games->finish($customer, 'pairs', (string) $g35start['token'], $openingsFor((array) $g35start['deal']['deck']), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:12.000'), 'en-GB');
check(($g35finish['ok'] ?? null) === true && ($g35finish['points'] ?? null) === 80
    && ($g35finish['stats']['matched'] ?? null) === 10 && ($g35finish['stats']['errors'] ?? null) === 0
    && ($g35finish['stats']['levelId'] ?? null) === 5, 'G35: a v2 full party earns best points and carries the level stats');

// A larger level must keep the actual card count in the score snapshot.
$g35coinConn = new GameConnectionDouble();
$g35coinGames = $service($flags([
    'HollywoolEngage.config.gamesCoinsBest' => 9,
    'HollywoolEngage.config.gamesPairsPointsBest' => 0,
    'HollywoolEngage.config.gamesPairsPointsWorst' => 0,
]), null, $g35coinConn);
$g35coinStart = $g35coinGames->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00.000'), 'en-GB', ['level' => 3]);
$g35coinFinish = $g35coinGames->finish($customer, 'pairs', (string) $g35coinStart['token'], $openingsFor((array) $g35coinStart['deal']['deck']), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:15.000'), 'en-GB');
check(($g35coinFinish['ok'] ?? null) === true && ($g35coinFinish['coins'] ?? null) === 9, 'G35: completing level 3 earns the configured coins when points are off');

// Level five ends on the eighth miss. A journal that continues past it is invalid.
$g35lostStart = $g35games->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00.000'), 'en-GB', ['level' => 5]);
$g35lostDeck = (array) $g35lostStart['deal']['deck'];
$g35byPair = [];
foreach ($g35lostDeck as $g35position => $g35pair) {
    $g35byPair[$g35pair][] = $g35position;
}
// Eight misses over two closed cards of different pair numbers, then the full
// party: the misses return both cards to the closed state, so the same two
// positions may miss again, and the full party still finds every pair.
$g35lost = [];
$g35t = 100;
[$g35missA, $g35missB] = array_map(
    static fn (array $positions): int => $positions[0],
    array_slice(array_values($g35byPair), 0, 2),
);
for ($g35miss = 0; $g35miss < 8; $g35miss++) {
    $g35lost[] = [$g35missA, $g35t];
    $g35lost[] = [$g35missB, $g35t + 100];
    $g35t += 200;
}
$g35t += 1000;
foreach ($g35byPair as $g35positions) {
    $g35lost[] = [$g35positions[0], $g35t];
    $g35lost[] = [$g35positions[1], $g35t + 100];
    $g35t += 1000;
}
$g35lostFinish = $g35games->finish($customer, 'pairs', (string) $g35lostStart['token'], (string) json_encode($g35lost), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:12.000'), 'en-GB');
check(($g35lostFinish['ok'] ?? null) === false && ($g35lostFinish['reason'] ?? null) === 'badJournal', 'G35: openings after the error limit are rejected');
$g35lostFinish = $g35games->finish($customer, 'pairs', (string) $g35lostStart['token'], (string) json_encode(array_slice($g35lost, 0, 16)), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:12.000'), 'en-GB');
check(($g35lostFinish['ok'] ?? null) === true && ($g35lostFinish['points'] ?? null) === 0
    && ($g35lostFinish['stats']['errors'] ?? null) === 8, 'G35: eight misses over the limit of seven lose the points');

// A forged v2 deal with a sheet that disagrees with the level table answers
// badJournal, and the v1 rows of sessions started before the switch keep the
// v1 pair journal and the v1 stats.
$g35v1conn = new GameConnectionDouble();
$g35v1token = $seedOpen($g35v1conn);
$g35v1answer = $service($flags(), null, $g35v1conn)
    ->finish($customer, 'pairs', $g35v1token, (string) json_encode([[0, 1, 1000]]), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
check(($g35v1answer['ok'] ?? null) === true && ($g35v1answer['stats']['matched'] ?? null) === 1, 'G35: a v1 row still replays the v1 pair journal');
$g35forgedConn = new GameConnectionDouble();
$g35forgedToken = $seedOpen($g35forgedConn, [
    'deal' => (string) json_encode(['rulesVersion' => 2, 'levelId' => 5, 'deck' => $g35deck, 'cards' => 12, 'showMs' => 1800, 'errorLimit' => 0]),
]);
$g35forgedAnswer = $service($flags(), null, $g35forgedConn)
    ->finish($customer, 'pairs', $g35forgedToken, $openingsFor($g35deck), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
check(($g35forgedAnswer['ok'] ?? null) === false && ($g35forgedAnswer['reason'] ?? '') === 'badJournal', 'G35: a deal sheet that disagrees with the level table answers badJournal');
$checks++;

if (!defined('HW_EMBEDDED_SELFTEST')) {
    report($checks);
}
