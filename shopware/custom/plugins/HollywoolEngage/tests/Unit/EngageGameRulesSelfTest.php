<?php declare(strict_types=1);

/**
 * Engage game rules self-test (order S6-C): the registry of game rules, the shared
 * engine answers, the generic routes and the club games list, on stubs. Framework
 * classes come from FrameworkStubs.php plus CalendarStubs.php; the twig engine is
 * this file's own stand-in.
 *
 * R1. Registry: get of an unknown type throws InvalidArgumentException; two rules
 *     with one type give LogicException at creation; types follows the hand in
 *     order; withPages leaves out a game with the page null; the constructor
 *     takes the handed in iteration, the shape the tagged iterator delivers.
 * R2. For every rule of the registry and every key of defaults() the config.xml
 *     carries a field named games plus the type in StudlyCase plus the key, with
 *     the starting value of defaults(); gameInt reads those field names.
 * R3. For every rule with a page the snippet key hollywool.engage.game.<type>.title
 *     exists in all four locale files, and the page template file exists.
 * R4. The engine clamp: a fake rule returning points above pointsBest gets the
 *     pointsBest into the port, negative points count as 0 without a port call,
 *     and the award carries the action key game_<type> and the reference
 *     game:<hex id>.
 * R5. The engine time check runs over the last element of a move: a move time
 *     below the previous one or above the duration gives badJournal; a move of a
 *     single element (the time only) passes the shared time check.
 * R6. Storage: the migration holds the deal JSON column and no deck and no
 *     card_count column; the INSERT text of the service carries the deal column;
 *     the stored deal decodes to the deal of the start answer.
 * R7. Routes: exactly three methods with a Route attribute, the shared paths and
 *     names, every {game} requirement present; no old pairs route remains.
 * R8. Page: an unknown game type, a game with the page null and a game without a
 *     template file each answer 404.
 * R9. The body limit: a moves parameter of 60000 characters reaches the service,
 *     60001 answers badRequest.
 * R10. The hw_engage_games state: a guest gets enabled false and an empty list, a
 *      member gets only the games with a page, each with its title key and its
 *      best points; the club template loops over the list and links the shared
 *      page route.
 * R11. The start and finish answers carry the keys of the order.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageGameRulesSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\Game\PairsGame;
use Hollywool\Engage\Service\GameResult;
use Hollywool\Engage\Service\GameRules;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\GameSessionService;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Storefront\Controller\GameController;
use Hollywool\Engage\Storefront\Twig\EngageTwigExtension;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

ini_set('display_errors', 'stderr');
date_default_timezone_set('UTC');

require __DIR__ . '/FrameworkStubs.php';
require __DIR__ . '/CalendarStubs.php';

// Twig engine stand-in for the page refusals: the aliased engine answers
// getLoader() with the fixed loader, so the controller type check passes without
// the twig vendor.
if (!class_exists(\Twig\Environment::class)) {
    final class RulesTwigEngine
    {
        public function __construct(private readonly object $loader)
        {
        }

        public function getLoader(): object
        {
            return $this->loader;
        }
    }

    class_alias(RulesTwigEngine::class, 'Twig\Environment');
}

/** Loader stand-in: answers exists() out of a fixed template name list. */
final class RulesExistsLoader
{
    public function __construct(private readonly array $names = [])
    {
    }

    public function exists(string $name): bool
    {
        return \in_array($name, $this->names, true);
    }
}

$plugin = dirname(__DIR__, 2);
$src = $plugin . '/src';

foreach ([
    'Award/AwardCall.php',
    'Award/AwardPort.php',
    'Award/PromotionPrizeIssuer.php',
    'Migration/Migration1793004000EngageGameSession.php',
    'Service/CalendarPlan.php',
    'Service/CalendarOpeningRefused.php',
    'Service/CalendarService.php',
    'Service/EngageConfig.php',
    'Service/GameResult.php',
    'Service/GameRules.php',
    'Service/Game/ReadyCheck.php',
    'Service/GameRulesRegistry.php',
    'Service/Game/PairsGame.php',
    'Service/GameSessionRefused.php',
    'Service/GameSessionService.php',
    'Service/OriginGuard.php',
    'Service/PairsRules.php',
    'Service/ProfileStore.php',
    'Service/StreakService.php',
    'Service/TaskCatalog.php',
    'Service/TaskClaimRefused.php',
    'Service/TaskService.php',
    'Storefront/Controller/GameController.php',
    'Storefront/Twig/EngageTwigExtension.php',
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

/** System config stand-in with the string and int reads the game settings need. */
final class RulesConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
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
final class RulesPortDouble implements AwardPort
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

/**
 * Connection double without a database: session rows live in a map keyed by the
 * stored token hash. The INSERT, the acceptance UPDATE and the housekeeping DELETE
 * behave like the session self-test double, only smaller.
 */
final class RulesConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];
    /** @var list<array{sql: string, params: array<string, mixed>}> */
    public array $statements = [];
    public bool $inTransaction = false;

    public function __construct()
    {
    }

    public function transactional(\Closure $closure): mixed
    {
        $backup = $this->rows;
        $this->inTransaction = true;
        try {
            return $closure($this);
        } catch (\Throwable $error) {
            $this->rows = $backup;
            throw $error;
        } finally {
            $this->inTransaction = false;
        }
    }

    private function log(string $sql, array $params): void
    {
        $this->statements[] = ['sql' => $sql, 'params' => $params];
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
                if ($candidate['accepted_at'] !== null && str_contains($sql, '`accepted_at` IS NULL')) {
                    return 0;
                }
                $this->rows[$hash]['accepted_at'] = (string) $params['n'];
                $this->rows[$hash]['result_points'] = (int) $params['p'];
                $this->rows[$hash]['result_moves'] = (int) $params['m'];
                $this->rows[$hash]['coins'] = (int) ($params['coins'] ?? 0);

                return 1;
            }

            return 0;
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

/** A game of the tests: its judge answers with the settable result, never null. */
final class RulesFakeGame implements GameRules
{
    public GameResult $answer;
    /** @var array<string, int> */
    public array $numberValues;

    public function __construct(
        private readonly string $kind = 'fake',
        private readonly ?string $page = null,
        ?GameResult $answer = null,
        array $numberValues = ['pointsBest' => 50, 'minSeconds' => 0],
    ) {
        $this->answer = $answer ?? new GameResult(500, 3, ['matched' => 2]);
        $this->numberValues = $numberValues;
    }

    public function type(): string
    {
        return $this->kind;
    }

    public function page(): ?string
    {
        return $this->page;
    }

    public function defaults(): array
    {
        return [];
    }

    public function numbers(EngageConfig $config, ?string $salesChannelId): array
    {
        return $this->numberValues + ['pointsBest' => 0, 'minSeconds' => 0];
    }

    public function deal(array $numbers, \Closure $random): array
    {
        return ['deck' => []];
    }

    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult
    {
        return $this->answer;
    }
}

final class RulesCustomerDouble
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

final class RulesChannelContextDouble extends SalesChannelContext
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
final class RulesRequestDouble extends \Symfony\Component\HttpFoundation\Request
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

/** Game service stand-in for the controller body limit check: records, never computes. */
final class RulesServiceDouble extends GameSessionService
{
    /** @var list<array<string, mixed>> */
    public array $finishCalls = [];

    public function __construct()
    {
        parent::__construct(
            new EngageConfig(new RulesConfigDouble()),
            new ProfileStore(new RulesConnectionDouble()),
            new RulesPortDouble(),
            new RulesConnectionDouble(),
            new GameRulesRegistry([new PairsGame()]),
        );
    }

    public function start(string $customerId, string $salesChannelId, string $gameType, \DateTimeImmutable $now, ?string $locale = null, array $options = []): array
    {
        return ['ok' => true, 'token' => str_repeat('a', 64), 'game' => $gameType, 'deal' => ['deck' => [0, 0]], 'minSeconds' => 1, 'expiresInSeconds' => 300];
    }

    public function finish(string $customerId, string $gameType, string $token, string $journal, string $salesChannelId, \Shopware\Core\Framework\Context $context, \DateTimeImmutable $now, ?string $locale = null): array
    {
        $this->finishCalls[] = ['customer' => $customerId, 'game' => $gameType, 'token' => $token, 'journal' => $journal, 'channel' => $salesChannelId];

        return ['ok' => true, 'game' => $gameType, 'points' => 5, 'moves' => 2, 'seconds' => 11, 'stats' => ['matched' => 1], 'repeat' => false];
    }
}

// --- Helpers -------------------------------------------------------------------------

$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);
$other = str_repeat('c', 32);

$flags = static function (array $overrides = []) use ($channel): EngageConfig {
    $values = array_merge([
        'HollywoolEngage.config.club' => true,
        'HollywoolEngage.config.games' => true,
        'HollywoolEngage.config.awarding' => true,
        'HollywoolEngage.config.gamesPairsCards' => 12,
        'HollywoolEngage.config.gamesPairsShowMs' => 3250,
        'HollywoolEngage.config.gamesPairsMinSeconds' => 10,
        'HollywoolEngage.config.gamesSessionTtlSeconds' => 300,
        'HollywoolEngage.config.gamesSessionsPerHour' => 10,
        'HollywoolEngage.config.gamesPairsPointsBest' => 80,
        'HollywoolEngage.config.gamesPairsPointsWorst' => 20,
    ], $overrides);

    return new EngageConfig(new RulesConfigDouble([$channel => $values]));
};

$service = static function (EngageConfig $config, ?RulesPortDouble $port = null, ?RulesConnectionDouble $connection = null, ?GameRulesRegistry $rules = null): GameSessionService {
    $connection = $connection ?? new RulesConnectionDouble();

    return new GameSessionService($config, new ProfileStore($connection), $port ?? new RulesPortDouble(), $connection, $rules ?? new GameRulesRegistry([new PairsGame()]));
};

$utc = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

$token64 = static fn (): string => bin2hex(random_bytes(32));

/** The full party journal over the default seeded deck, six matching moves. */
$fullJournal = json_encode([[0, 1, 1000], [2, 3, 2000], [4, 5, 3000], [6, 7, 4000], [8, 9, 5000], [10, 11, 6000]]);

/** Seeds one open session of the customer and returns the token that unlocks it. */
$seedOpen = static function (RulesConnectionDouble $connection, array $fields = []) use ($customer, $channel): string {
    $token = bin2hex(random_bytes(32));
    $connection->seedRow($fields + [
        'token_hash' => hash('sha256', $token),
        'customer_id' => hex2bin($customer),
        'sales_channel_id' => hex2bin($channel),
        'started_at' => '2026-03-01 11:00:00.000',
        'expires_at' => '2026-03-01 12:05:00.000',
    ]);

    return $token;
};

/** The full party journal over a dealt deck: two matching openings per pair. */
$journalFor = static function (array $deck): string {
    $byPair = [];
    foreach ($deck as $position => $pair) {
        $byPair[$pair][] = $position;
    }
    $moves = [];
    $t = 1000;
    foreach ($byPair as $positions) {
        $moves[] = [$positions[0], $t - 100];
        $moves[] = [$positions[1], $t];
        $t += 1000;
    }

    return (string) json_encode($moves);
};

// --- R1: the registry ----------------------------------------------------------------

$pairs = new PairsGame();
$fake = new RulesFakeGame();
$registry = new GameRulesRegistry([$pairs, $fake]);
check($registry->types() === ['pairs', 'fake'], 'R1: types follows the hand in order');
check($registry->get('pairs') === $pairs && $registry->get('fake') === $fake, 'R1: get returns the rule of the type');
$g1unknown = null;
try {
    $registry->get('quiz');
} catch (\InvalidArgumentException $error) {
    $g1unknown = $error;
}
check($g1unknown instanceof \InvalidArgumentException, 'R1: get of an unknown type throws InvalidArgumentException');
check($registry->withPages() === [$pairs], 'R1: withPages leaves out a game with the page null');
$duplicate = null;
try {
    new GameRulesRegistry([new PairsGame(), new PairsGame()]);
} catch (\LogicException $error) {
    $duplicate = $error;
}
check($duplicate instanceof \LogicException, 'R1: two rules with one type give LogicException at creation');
$iteratorRegistry = new GameRulesRegistry(new \ArrayIterator([$pairs, $fake]));
check($iteratorRegistry->get('pairs') === $pairs && $iteratorRegistry->types() === ['pairs', 'fake'], 'R1: the constructor takes the handed in iteration, not a spread of arguments');
$checks++;

// --- R2: config.xml mirrors the defaults ---------------------------------------------

$configXml = (string) file_get_contents($src . '/Resources/config/config.xml');
$r2ok = true;
foreach (['pairs' => new PairsGame()] as $type => $rule) {
    foreach ($rule->defaults() as $key => $default) {
        $field = 'games' . ucfirst($type) . ucfirst($key);
        if (preg_match('/<input-field type="int">\s*<name>' . $field . '<\/name>(.*?)<\/input-field>/s', $configXml, $found) !== 1) {
            $r2ok = false;
            continue;
        }
        if (preg_match('/<defaultValue>(-?\d+)<\/defaultValue>/', $found[1], $value) !== 1 || (int) $value[1] !== $default) {
            $r2ok = false;
        }
    }
}
check($r2ok, 'R2: config.xml carries every default field of every rule with its starting value');
$configStore = new EngageConfig(new RulesConfigDouble([$channel => [
    'HollywoolEngage.config.gamesPairsShowMs' => 4000,
    'HollywoolEngage.config.gamesMatch3TargetUnits' => 7,
]]));
check($configStore->gameInt('pairs', 'ShowMs', $channel) === 4000, 'R2: gameInt reads gamesPairsShowMs');
check($configStore->gameInt('match3', 'TargetUnits', $channel) === 7, 'R2: gameInt names the field games plus StudlyCase plus key');
$checks++;

// --- R3: snippets and template files of the games with a page ------------------------

$r3ok = true;
foreach ($registry->withPages() as $rule) {
    $key = 'hollywool.engage.game.' . $rule->type() . '.title';
    foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $locale) {
        $data = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $locale . '.json'), true);
        $value = $data['hollywool']['engage']['game'][$rule->type()]['title'] ?? null;
        if (!\is_string($value) || trim($value) === '') {
            $r3ok = false;
        }
    }
    if (!is_file($src . '/Resources/views/storefront/page/account/club/games/' . $rule->page() . '.html.twig')) {
        $r3ok = false;
    }
}
check($r3ok, 'R3: every game with a page carries its title key in four locales and its template file');
$checks++;

// --- R4: the engine clamp of the points ---------------------------------------------

$fakeBest = new RulesFakeGame('fake', null, new GameResult(500, 3, ['matched' => 2]));
$r4rules = new GameRulesRegistry([new PairsGame(), $fakeBest]);
$r4port = new RulesPortDouble();
$r4connection = new RulesConnectionDouble();
$r4token = $seedOpen($r4connection, ['game_type' => 'fake']);
$r4 = $service($flags(), $r4port, $r4connection, $r4rules)
    ->finish($customer, 'fake', $r4token, '[[1000]]', $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
check(($r4['ok'] ?? null) === true && ($r4['points'] ?? null) === 50, 'R4: points above pointsBest are clamped to pointsBest');
check(\count($r4port->calls) === 1 && ($r4port->calls[0]['points'] ?? null) === 50, 'R4: the port receives the clamped points');
check(($r4port->calls[0]['action'] ?? '') === 'game_fake', 'R4: the award action key names the game type');
check(($r4port->calls[0]['reference'] ?? '') === 'game:' . bin2hex((string) $r4connection->rows[hash('sha256', $r4token)]['id']), 'R4: the award reference is the session id in hex');

$fakeNegative = new RulesFakeGame('fake', null, new GameResult(-7, 3, []));
$r4rules = new GameRulesRegistry([new PairsGame(), $fakeNegative]);
$r4port = new RulesPortDouble();
$r4connection = new RulesConnectionDouble();
$r4token = $seedOpen($r4connection, ['game_type' => 'fake']);
$r4 = $service($flags(), $r4port, $r4connection, $r4rules)
    ->finish($customer, 'fake', $r4token, '[[1000]]', $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
check(($r4['ok'] ?? null) === true && ($r4['points'] ?? null) === 0, 'R4: negative points count as 0');
check($r4port->calls === [], 'R4: a zero point acceptance never calls the port');
$checks++;

// --- R5: the shared time check over the last move element ---------------------------

$r5rules = new GameRulesRegistry([new PairsGame(), new RulesFakeGame()]);
foreach ([
    'a time below the previous move' => '[[100],[200],[150]]',
    'a time past the duration' => '[[60001]]',
    'a last element past the duration' => '[[300, 60001]]',
] as $r5label => $r5journal) {
    $r5connection = new RulesConnectionDouble();
    $r5token = $seedOpen($r5connection, ['game_type' => 'fake']);
    $r5 = $service($flags(), null, $r5connection, $r5rules)
        ->finish($customer, 'fake', $r5token, $r5journal, $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
    check(($r5['ok'] ?? null) === false && ($r5['reason'] ?? '') === 'badJournal', "R5: $r5label gives badJournal");
}
$r5connection = new RulesConnectionDouble();
$r5token = $seedOpen($r5connection, ['game_type' => 'fake']);
$r5 = $service($flags(), null, $r5connection, $r5rules)
    ->finish($customer, 'fake', $r5token, '[[500]]', $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
check(($r5['ok'] ?? null) === true, 'R5: a move of a single element passes the shared time check');
$r5connection = new RulesConnectionDouble();
$r5token = $seedOpen($r5connection);
$r5 = $service($flags(), null, $r5connection)
    ->finish($customer, 'pairs', $r5token, '[[0,1]]', $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
check(($r5['ok'] ?? null) === false && ($r5['reason'] ?? '') === 'badJournal', 'R5: a structurally broken journal gives badJournal through the game judge');
$checks++;

// --- R6: the deal storage ------------------------------------------------------------

$migrationText = (string) file_get_contents($src . '/Migration/Migration1793004000EngageGameSession.php');
check(str_contains($migrationText, '`deal` JSON NOT NULL'), 'R6: the migration holds the deal JSON column');
check(!str_contains($migrationText, 'deck') && !str_contains($migrationText, 'card_count'), 'R6: the migration holds no deck and no card_count column');
$serviceText = (string) file_get_contents($src . '/Service/GameSessionService.php');
check(str_contains($serviceText, "`token_hash`, `deal`,") && str_contains($serviceText, ':deal'), 'R6: the INSERT text of the service carries the deal column');
$r6connection = new RulesConnectionDouble();
$r6port = new RulesPortDouble();
$r6 = $service($flags(), $r6port, $r6connection)->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00.000'));
$r6row = array_values($r6connection->rows)[0] ?? [];
$r6stored = is_string($r6row['deal'] ?? null) ? json_decode((string) $r6row['deal'], true) : null;
check(\is_array($r6stored) && \is_array($r6stored['numbers'] ?? null) && array_diff_key($r6stored, ['numbers' => true]) === ($r6['deal'] ?? null), 'R6: the stored deal carries the start answer deal plus numbers');
$checks++;

// --- R7: the shared routes -----------------------------------------------------------

$controllerClass = new \ReflectionClass(GameController::class);
$r7Methods = [];
foreach ($controllerClass->getMethods() as $method) {
    if (\count($method->getAttributes(\Symfony\Component\Routing\Attribute\Route::class)) > 0) {
        $r7Methods[$method->getName()] = $method->getAttributes(\Symfony\Component\Routing\Attribute\Route::class)[0]->newInstance();
    }
}
check(\count($r7Methods) === 3, 'R7: exactly three methods carry a Route attribute');
$r7Expected = [
    'start' => ['/account/club/games/{game}/start', 'frontend.hollywool.engage.games.start', ['POST']],
    'finish' => ['/account/club/games/{game}/finish', 'frontend.hollywool.engage.games.finish', ['POST']],
    'page' => ['/account/club/games/{game}', 'frontend.hollywool.engage.games.page', ['GET']],
];
$r7ok = \count(array_diff(array_keys($r7Methods), array_keys($r7Expected))) === 0;
foreach ($r7Expected as $method => [$path, $name, $verbs]) {
    $route = $r7Methods[$method] ?? null;
    $r7ok = $r7ok && $route !== null
        && $route->path === $path
        && $route->name === $name
        && $route->methods === $verbs
        && ($route->requirements['game'] ?? null) === '[a-z0-9_]{1,32}';
}
check($r7ok, 'R7: every route carries the shared path, name, verb and the game requirement');
$controllerText = (string) file_get_contents($src . '/Storefront/Controller/GameController.php');
check(!str_contains($controllerText, 'frontend.hollywool.engage.games.pairs'), 'R7: no old pairs route name remains in the controller');
$checks++;

// --- R8: the page refusals -----------------------------------------------------------

$ghost = new RulesFakeGame('ghost', 'ghost');
$r8rules = new GameRulesRegistry([new PairsGame(), $fake, $ghost]);
$r8twig = new RulesTwigEngine(new RulesExistsLoader([
    '@HollywoolEngage/storefront/page/account/club/games/pairs.html.twig',
]));
$r8config = $flags();
// The page loader and the profile store are real stands here: since order S6-B2
// a missing page loader answers 404 on its own, so the template guard must stay
// the only source of the ghost refusal for the M12 mutation to kill it.
$r8controller = new GameController($r8config, new RulesServiceDouble(), new OriginGuard(), $r8rules, new \Shopware\Storefront\Page\GenericPageLoader(), new \Hollywool\Engage\Service\ProfileStore(new RulesConnectionDouble()), $r8twig);
$member = new RulesCustomerDouble($customer, false);
$r8context = new RulesChannelContextDouble($channel, $member);
foreach ([
    'an unknown game type' => 'quiz',
    'a game with the page null' => 'fake',
    'a game without a template file' => 'ghost',
] as $r8label => $r8game) {
    try {
        $r8controller->page(new RulesRequestDouble('shop.example', null), $r8context, $r8game);
        check(false, "R8: $r8label must answer 404");
    } catch (NotFoundHttpException) {
        check(true, "R8: $r8label answers 404");
    }
}
$checks++;

// --- R9: the journal length limit ----------------------------------------------------

$r9Service = new RulesServiceDouble();
$r9Controller = new GameController($flags(), $r9Service, new OriginGuard());
$r9Context = new RulesChannelContextDouble($channel, new RulesCustomerDouble($customer, false));
$r9Origin = static fn (array $post = []): RulesRequestDouble => new RulesRequestDouble('shop.example', 'https://shop.example', $post);
$r9Inside = $r9Controller->finish($r9Origin(['token' => $token64(), 'moves' => str_repeat('x', 60000)]), $r9Context, 'pairs');
check(($r9Inside->payload['ok'] ?? null) === true && \strlen((string) ($r9Service->finishCalls[0]['journal'] ?? '')) === 60000, 'R9: a journal of 60000 characters reaches the service');
$r9Over = $r9Controller->finish($r9Origin(['token' => $token64(), 'moves' => str_repeat('x', 60001)]), $r9Context, 'pairs');
check(($r9Over->payload['ok'] ?? null) === false && ($r9Over->payload['reason'] ?? '') === 'badRequest', 'R9: a journal of 60001 characters answers badRequest');
check(\count($r9Service->finishCalls) === 1, 'R9: the overlong journal never reaches the service');
$checks++;

// --- R10: the club games list --------------------------------------------------------

$r10Registry = new GameRulesRegistry([new PairsGame(), new RulesFakeGame('hidden')]);
$r10Extension = new EngageTwigExtension($flags(['HollywoolEngage.config.gamesEnergyCost' => 0]), new \Hollywool\Engage\Service\CalendarService($flags(), new RulesPortDouble(), new RulesConnectionDouble(), new \Hollywool\Engage\Award\PromotionPrizeIssuer(new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository())), new \Hollywool\Engage\Service\TaskService(
    $flags(),
    new \Hollywool\Engage\Service\TaskCatalog($flags()),
    new ProfileStore(new RulesConnectionDouble()),
    new RulesPortDouble(),
    new RulesConnectionDouble(),
    new class implements \Symfony\Contracts\Translation\TranslatorInterface {
        public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
        {
            return $id;
        }
    },
), null, $r10Registry);
$r10Functions = [];
foreach ($r10Extension->getFunctions() as $function) {
    $r10Functions[$function->name] = $function->callable;
}
$r10Guest = ($r10Functions['hw_engage_games'])(new RulesChannelContextDouble($channel));
check(($r10Guest['enabled'] ?? null) === false && ($r10Guest['list'] ?? null) === [], 'R10: a guest gets enabled false and an empty list');
$r10Member = ($r10Functions['hw_engage_games'])(new RulesChannelContextDouble($channel, new RulesCustomerDouble($customer, false)));
check(($r10Member['enabled'] ?? null) === true, 'R10: a member with the flag on gets enabled true');
check(($r10Member['list'] ?? null) === [['type' => 'pairs', 'title' => 'hollywool.engage.game.pairs.title', 'pointsBest' => 80]], 'R10: the list carries only the games with a page, with title key and best points');
check(($r10Member['pointsBest'] ?? null) === 80, 'R10: pointsBest outside the list is the highest among the games');
check(($r10Member['energyCost'] ?? null) === 0, 'R10: the configured zero game energy cost reaches Twig');
$clubTwig = (string) file_get_contents($src . '/Resources/views/storefront/page/account/club/index.html.twig');
check(str_contains($clubTwig, '{% for game in games.list %}'), 'R10: the club template loops over the list');
check(str_contains($clubTwig, "path('frontend.hollywool.engage.games.page', {game: game.type})"), 'R10: the club template links the shared page route');
check(str_contains($clubTwig, '{{ game.title|trans|sw_sanitize }}'), 'R10: the club template names every game by its title key');
$checks++;

// --- R11: the answer shapes ----------------------------------------------------------

$r11connection = new RulesConnectionDouble();
$r11port = new RulesPortDouble();
$r11games = $service($flags(), $r11port, $r11connection);
$r11start = $r11games->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00.000'));
foreach (['ok', 'token', 'game', 'deal', 'minSeconds', 'expiresInSeconds'] as $key) {
    check(array_key_exists($key, $r11start), "R11: the start answer carries $key");
}
check(($r11start['game'] ?? null) === 'pairs', 'R11: the start answer names the game type');
$r11finish = $r11games->finish($customer, 'pairs', (string) $r11start['token'], $journalFor((array) ($r11start['deal']['deck'] ?? [])), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:01:00.000'));
foreach (['ok', 'game', 'points', 'moves', 'seconds', 'stats', 'repeat'] as $key) {
    check(array_key_exists($key, $r11finish), "R11: the finish answer carries $key");
}
check(($r11finish['points'] ?? null) === 80 && ($r11finish['stats']['matched'] ?? null) === 6 && ($r11finish['repeat'] ?? null) === false, 'R11: the finish answer carries the party result');
$checks++;

report($checks);
