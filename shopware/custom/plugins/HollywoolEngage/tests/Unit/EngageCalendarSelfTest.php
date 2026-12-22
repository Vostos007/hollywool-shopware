<?php declare(strict_types=1);

/**
 * Engage calendar self-test (order S4-A): the 24 door mechanism on stubs, no Shopware
 * vendor needed. Framework classes come from FrameworkStubs.php plus CalendarStubs.php;
 * the connection, the config store, the award port and the channel context are this
 * file's own doubles.
 *
 * K1. Calendar flag off: NotFoundHttpException.
 * K2. Guest and null customer, called directly: NotFoundHttpException (in the shop
 *     the core's _loginRequired guard answers HTTP 403 "Customer is not logged in."
 *     on this JSON route before the controller runs).
 * K3. Origin missing and foreign: 403 with reason origin and no service call; the shop
 *     host passes whatever the scheme says (host only).
 * K4. A door parameter in the query is never read: on day 3, door 3 opens.
 * K5. Day 25: noDoor, no row.
 * K6. Plan not configured (empty field; invalid entry; duplicate day; unknown type):
 *     notConfigured, no row.
 * K7. Door none, prizes off: ok, row with type none, streak 1, issued_at filled.
 * K8. Door points, prizes off: awardingOff, port untouched, no row stays behind,
 *     including the pending row after the transaction rolls back.
 * K9. Door points, prizes on, port refuses: awardingOff, the port was called exactly
 *     once with calendar_door and calendar:date, no row.
 * K10. Same, port awards: ok, issued true, row with type points, value and key.
 * K11. Same day twice: repeat true with the same result, one port call over two
 *      requests, one row.
 * K12. Race: INSERT IGNORE touched 0 rows (another writer owns the row): answer from
 *      the stored row, no award.
 * K13. Streak 1, 2, 3 over three days; a missed day restarts at 1; the 1st after an
 *      opened 24th continues the run; doorless days in between do not break it.
 * K14. Bonus: a streak divisible by the setting fires a second port call with
 *      calendar_streak and calendar-streak:date; a refused bonus keeps the door
 *      open; the setting 0 never calls the bonus.
 * K15. Time zone: 23:30 UTC on the 4th is door 5 in Europe/Berlin, door 4 in UTC;
 *      an unknown or empty zone behaves as UTC.
 * K16. Plugin migrations: numbers rise, each file name's number equals the number its
 *      class returns, the new table cascades with the customer.
 * K17. Hygiene: src/ names no loyalty plugin, services.xml names no loyalty at all.
 *
 * Order S4-A edit, holes from the independent search:
 * K18. Calendar flag off in the service: open() answers notConfigured, no row, no port
 *      call.
 * K19. Insert ignored and no stored row (foreign key refusal): awardingOff. Stored row
 *      still pending: awardingOff too, the row stays one and no prize is issued.
 * K20. state() with a pending row on today: the door shows today, not opened.
 * K21. Origin with user info or a javascript scheme is refused; a port on the origin
 *      and upper case scheme and host pass.
 * K22. Route attributes: storefront scope, login required, no store on the class;
 *      path, name and POST on the method.
 * K23. The controller opens with the live clock now, never a fixed date.
 * K24. Page state on the 7th: 24 doors, 4 missed, 5 opened points 30, 6 opened none,
 *      7 today, 8 future, streak 2; another customer's row stays out.
 * K25. A plain port exception answers awardingOff for a points door (no row, rollback)
 *      and points 0 issued false for a streak bonus, writing one error log line and
 *      calling the port once; a DeadlockException climbs out unchanged with no error log.
 *
 * Order S4-A edit 2, the strict review findings:
 * K26. The opening row stores the bonus: first open issues 10 points, the repeat the
 *      same day answers the stored bonus, the port ran once, one row with
 *      bonus_points 10 and bonus_issued_at filled.
 * K27. A refused bonus at the first open: both the first answer and the repeat report
 *      points 0 and issued false; the door still opens.
 * K28. The door left the plan after the opening: the repeat answers the stored ok,
 *      repeat true, door 7, one row; the plan emptied: the repeat still answers.
 * K29. No stored row and no door in the plan: notConfigured; the calendar flag off
 *      answers notConfigured even with a stored row.
 *
 * C1 to C5: promotion doors cover flags, successful issue, refusal and logging.
 * K30 to K46: calendar date, plan, repeat, master issuing switch and its config gate.

 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageCalendarSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\PointsLedger;
use Hollywool\Engage\Award\PromotionPrizeIssuer;
use Hollywool\Engage\Service\CalendarService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Storefront\Controller\CalendarController;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

ini_set('display_errors', 'stderr');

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
    'Award/PointsLedger.php',
    'Award/PromotionPrizeIssuer.php',
    'Award/RefusingAwardPort.php',
    'Service/CalendarPlan.php',
    'Service/CalendarOpeningRefused.php',
    'Service/CalendarService.php',
    'Service/EngageConfig.php',
    'Service/ProfileStore.php',
    'Service/TaskCatalog.php',
    'Service/TaskClaimRefused.php',
    'Service/TaskService.php',
    'Service/OriginGuard.php',
    'Service/PromotionPrizePlan.php',
    'Migration/Migration1793001000EngageCalendarOpening.php',
    'Storefront/Controller/CalendarController.php',
    'Storefront/Twig/EngageTwigExtension.php',
] as $file) {
    require $src . '/' . $file;
}

$checks = 0;

// --- Doubles -------------------------------------------------------------------------

/** System config stand-in with the string and int reads the calendar settings need. */
final class CalendarConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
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
final class CalendarPortDouble implements AwardPort
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];
    public bool $answer = true;
    /** When set, award() throws this instead of answering (infrastructure failure). */
    public ?\Throwable $thrown = null;

    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, \Shopware\Core\Framework\Context $context, array $payload = []): bool
    {
        $this->calls[] = [
            'customer' => $customerId,
            'action' => $actionKey,
            'reference' => $referenceId,
            'points' => $points,
            'channel' => $salesChannelId,
        ];
        if ($this->thrown !== null) {
            throw $this->thrown;
        }

        return $this->answer;
    }
}

/**
 * Connection double without a database: opening rows live in a map keyed by the
 * customer bytes and the date. transactional() rolls the map back when the closure
 * throws, so a refused prize provably leaves no pending row behind.
 */
final class CalendarConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];
    /** When 0, the next INSERT IGNORE behaves as if another writer owns the row. */
    public int $nextInsertAffected = 1;
    public int $insertCalls = 0;
    /** When set, that number's read of an opening row answers false (row vanished). */
    public int $emptyOnNthFetch = 0;
    public int $fetchCalls = 0;
    /** begin/commit/rollback trail of transactional(), read by the port exception check. */
    public array $txLog = [];
    /** @var list<array{action: string, points: int}> */
    public array $loyaltyLedger = [];
    /** @var array<string, int> */
    public array $pointsDay = [];
    public bool $failRatingOnBonus = false;

    public function __construct()
    {
    }

    private static function key(array $params): string
    {
        return $params['c'] . '|' . $params['d'];
    }

    public function transactional(\Closure $closure): mixed
    {
        $backup = [$this->rows, $this->loyaltyLedger, $this->pointsDay];
        try {
            $result = $closure($this);
            $this->txLog[] = 'commit';

            return $result;
        } catch (\Throwable $error) {
            [$this->rows, $this->loyaltyLedger, $this->pointsDay] = $backup;
            $this->txLog[] = 'rollback';
            throw $error;
        }
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        if (str_contains($sql, 'INSERT INTO `engage_points_day`')) {
            $points = (int) ($params['p'] ?? 0);
            if ($this->failRatingOnBonus && $points === 10) {
                throw new \RuntimeException('rating write failed');
            }
            $dayKey = (string) ($params['c'] ?? '') . '|' . (string) ($params['d'] ?? '');
            $this->pointsDay[$dayKey] = ($this->pointsDay[$dayKey] ?? 0) + $points;

            return 1;
        }
        if (str_starts_with($sql, 'INSERT IGNORE INTO `engage_calendar_opening`')) {
            $this->insertCalls++;
            if ($this->nextInsertAffected === 0) {
                $this->nextInsertAffected = 1;

                return 0;
            }
            $key = self::key($params);
            if (isset($this->rows[$key])) {
                return 0;
            }
            $this->rows[$key] = [
                'streak_after' => 0,
                'prize_type' => 'pending',
                'prize_value' => 0,
                'prize_key' => null,
                'issued_at' => null,
                'bonus_points' => 0,
                'bonus_issued_at' => null,
            ];

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_calendar_opening`')) {
            $key = self::key($params);
            if (!isset($this->rows[$key])) {
                return 0;
            }
            if (str_contains($sql, '`bonus_issued_at` IS NULL')) {
                if ($this->rows[$key]['bonus_issued_at'] !== null) {
                    return 0;
                }
                $this->rows[$key]['bonus_points'] = (int) ($params['bonusPoints'] ?? 0);
                $this->rows[$key]['bonus_issued_at'] = $params['bonusIssuedAt'] ?? null;

                return 1;
            }
            $this->rows[$key]['streak_after'] = (int) $params['streak'];
            $this->rows[$key]['prize_type'] = (string) $params['type'];
            $this->rows[$key]['prize_value'] = (int) $params['value'];
            $this->rows[$key]['prize_key'] = $params['prizeKey'];
            $this->rows[$key]['issued_at'] = (string) $params['n'];
            $this->rows[$key]['bonus_points'] = (int) ($params['bonusPoints'] ?? 0);
            $this->rows[$key]['bonus_issued_at'] = $params['bonusIssuedAt'] ?? null;

            return 1;
        }

        return 0;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM `engage_calendar_opening`')) {
            $this->fetchCalls++;
            if ($this->emptyOnNthFetch > 0 && $this->fetchCalls === $this->emptyOnNthFetch) {
                return false;
            }

            return $this->rows[self::key($params)] ?? false;
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $out = [];
        $prefix = $params['c'] . '|';
        foreach ($this->rows as $key => $row) {
            if (str_starts_with($key, $prefix)) {
                $out[] = ['day_date' => substr($key, \strlen($prefix))] + $row;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $fields */
    public function seedRow(string $customerBytes, string $date, array $fields): void
    {
        $this->rows[$customerBytes . '|' . $date] = $fields + [
            'streak_after' => 0,
            'prize_type' => 'pending',
            'prize_value' => 0,
            'prize_key' => null,
            'issued_at' => null,
            'bonus_points' => 0,
            'bonus_issued_at' => null,
        ];
    }
}

/**
 * Promotion repository stand-in for the real issuer: records every create payload
 * and can be told to throw, which must roll the opening back (C3).
 */
final class CalendarPromotionRepositoryDouble extends \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository
{
    /** @var list<array<string, mixed>> */
    public array $creates = [];
    public ?\Throwable $thrown = null;

    public function create(array $data, \Shopware\Core\Framework\Context $context): void
    {
        if ($this->thrown !== null) {
            throw $this->thrown;
        }
        foreach ($data as $payload) {
            $this->creates[] = $payload;
        }
    }

    public function search(\Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $criteria, \Shopware\Core\Framework\Context $context): array
    {
        return [];
    }
}

/** Logger stand-in for the service checks: collects every record with its level and context. */
final class CalendarLoggerDouble implements \Psr\Log\LoggerInterface
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    private function record(string $level, string|\Stringable $message, array $context): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }

    public function emergency(string|\Stringable $message, array $context = []): void
    {
        $this->record('emergency', $message, $context);
    }

    public function alert(string|\Stringable $message, array $context = []): void
    {
        $this->record('alert', $message, $context);
    }

    public function critical(string|\Stringable $message, array $context = []): void
    {
        $this->record('critical', $message, $context);
    }

    public function error(string|\Stringable $message, array $context = []): void
    {
        $this->record('error', $message, $context);
    }

    public function warning(string|\Stringable $message, array $context = []): void
    {
        $this->record('warning', $message, $context);
    }

    public function notice(string|\Stringable $message, array $context = []): void
    {
        $this->record('notice', $message, $context);
    }

    public function info(string|\Stringable $message, array $context = []): void
    {
        $this->record('info', $message, $context);
    }

    public function debug(string|\Stringable $message, array $context = []): void
    {
        $this->record('debug', $message, $context);
    }

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->record((string) $level, $message, $context);
    }
}

final class CalendarCustomerDouble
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

final class CalendarChannelContextDouble extends SalesChannelContext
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
 * Request double with just what OriginGuard and the controller may touch: the host,
 * the Origin header and the query bag. The calendar never reads the query; it exists
 * so that a door parameter can ride along and be ignored (K4).
 */
final class CalendarRequestDouble extends \Symfony\Component\HttpFoundation\Request
{
    public array $query;
    public $headers;

    public function __construct(private readonly string $host, private readonly ?string $origin, array $query = [])
    {
        $this->query = $query;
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

/** Calendar service stand-in for controller wiring checks: records, never computes. */
final class CalendarServiceDouble extends CalendarService
{
    /** @var list<array<string, string>> */
    public array $openCalls = [];
    /** @var array<string, mixed> */
    public array $answer = [
        'ok' => true,
        'date' => '2000-01-01',
        'door' => 1,
        'repeat' => false,
        'streak' => 1,
        'prize' => ['type' => 'none', 'value' => 0, 'issued' => true],
        'bonus' => ['points' => 0, 'issued' => false],
    ];

    public function __construct()
    {
        parent::__construct(
            new EngageConfig(new CalendarConfigDouble()),
            new CalendarPortDouble(),
            new CalendarConnectionDouble(),
            new PromotionPrizeIssuer(new CalendarPromotionRepositoryDouble()),
            new CalendarLoggerDouble(),
        );
    }

    public function open(string $customerId, string $salesChannelId, \Shopware\Core\Framework\Context $context, \DateTimeImmutable $now): array
    {
        $this->openCalls[] = ['customer' => $customerId, 'channel' => $salesChannelId];

        return $this->answer;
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
        'HollywoolEngage.config.awarding' => true,
        'HollywoolEngage.config.calendar' => true,
        'HollywoolEngage.config.calendarPrizes' => false,
        'HollywoolEngage.config.calendarPromotionPrizes' => false,
        'HollywoolEngage.config.promotionPrizes' => '',
        'HollywoolEngage.config.calendarDoors' => '',
        'HollywoolEngage.config.calendarStreakBonusEvery' => 0,
        'HollywoolEngage.config.calendarStreakBonusPoints' => 0,
        'HollywoolEngage.config.timeZone' => 'UTC',
    ], $overrides);

    return new EngageConfig(new CalendarConfigDouble([$channel => $values]));
};

$service = static function (EngageConfig $config, ?AwardPort $port = null, ?CalendarConnectionDouble $connection = null, ?CalendarPromotionRepositoryDouble $promotions = null, ?CalendarLoggerDouble $logger = null): CalendarService {
    return new CalendarService(
        $config,
        $port ?? new CalendarPortDouble(),
        $connection ?? new CalendarConnectionDouble(),
        new PromotionPrizeIssuer($promotions ?? new CalendarPromotionRepositoryDouble()),
        $logger ?? new CalendarLoggerDouble(),
    );
};

$controllerWith = static function (EngageConfig $config, CalendarService $calendars): CalendarController {
    return new CalendarController($config, $calendars, new OriginGuard());
};

$now = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

$rowsOf = static fn (CalendarConnectionDouble $connection): int => \count($connection->rows);

// --- K1: flag off --------------------------------------------------------------------

$serviceDouble = new CalendarServiceDouble();
try {
    $controllerWith($flags(['HollywoolEngage.config.calendar' => false]), $serviceDouble)
        ->open(new CalendarRequestDouble('shop.example', 'https://shop.example'),
            new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, false)));
    check(false, 'K1: calendar flag off must throw NotFoundHttpException');
} catch (NotFoundHttpException) {
    check($serviceDouble->openCalls === [], 'K1: the flag off stops before the service');
}
$checks++;

// --- K2: guest and null customer -----------------------------------------------------

$flagOn = $flags();
try {
    $controllerWith($flagOn, $serviceDouble)
        ->open(new CalendarRequestDouble('shop.example', 'https://shop.example'),
            new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, true)));
    check(false, 'K2: a guest must get NotFoundHttpException');
} catch (NotFoundHttpException) {
    check($serviceDouble->openCalls === [], 'K2: a guest stops before the service');
}
$checks++;
try {
    $controllerWith($flagOn, $serviceDouble)
        ->open(new CalendarRequestDouble('shop.example', 'https://shop.example'),
            new CalendarChannelContextDouble($channel, null));
    check(false, 'K2: a null customer must get NotFoundHttpException');
} catch (NotFoundHttpException) {
    check($serviceDouble->openCalls === [], 'K2: a null customer stops before the service');
}
$checks++;

// --- K3: origin ----------------------------------------------------------------------

$originChecks = new CalendarServiceDouble();
$missing = $controllerWith($flagOn, $originChecks)
    ->open(new CalendarRequestDouble('shop.example', null), new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, false)));
check($missing->status === 403, 'K3: a missing Origin must answer 403');
check(($missing->payload['reason'] ?? '') === 'origin', 'K3: a missing Origin answers reason origin');
check($originChecks->openCalls === [], 'K3: a missing Origin never reaches the service');
$checks++;
$foreign = $controllerWith($flagOn, $originChecks)
    ->open(new CalendarRequestDouble('shop.example', 'https://evil.example'), new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, false)));
check($foreign->status === 403, 'K3: a foreign Origin must answer 403');
check(($foreign->payload['reason'] ?? '') === 'origin', 'K3: a foreign Origin answers reason origin');
check(\count($originChecks->openCalls) === 0, 'K3: a foreign Origin never reaches the service');
$checks++;
$own = $controllerWith($flagOn, $originChecks)
    ->open(new CalendarRequestDouble('shop.example', 'https://shop.example'), new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, false)));
check($own->status === 200 && ($own->payload['ok'] ?? null) === true, 'K3: the shop host passes');
check(\count($originChecks->openCalls) === 1, 'K3: the shop host reaches the service once');
$sameHostOtherScheme = $controllerWith($flagOn, $originChecks)
    ->open(new CalendarRequestDouble('shop.example', 'http://shop.example'), new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, false)));
check($sameHostOtherScheme->status === 200, 'K3: the host is compared without the scheme');
check(\count($originChecks->openCalls) === 2, 'K3: both same-host requests reach the service');
$checks++;

// --- K4: the door parameter is never read -------------------------------------------

$serviceDouble = new CalendarServiceDouble();
$controllerWith($flagOn, $serviceDouble)
    ->open(new CalendarRequestDouble('shop.example', 'https://shop.example', ['door' => '24']),
        new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, false)));
check(\count($serviceDouble->openCalls) === 1, 'K4: the request reaches the service');
check(array_keys($serviceDouble->openCalls[0] ?? []) === ['customer', 'channel'], 'K4: the service receives only customer and channel');
// If a door parameter ever leaks into the day resolution, this open on the pinned day
// answers from door 24 instead of door 3 (the mutation proof reads the same global).
$GLOBALS['hw_query_door'] = 24;
$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$k4 = $service($flags(['HollywoolEngage.config.calendarDoors' => '3:none']), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
unset($GLOBALS['hw_query_door']);
check(($k4['ok'] ?? null) === true && ($k4['door'] ?? null) === 3, 'K4: on day 3 door 3 opens, never a query door');
check($rowsOf($connection) === 1, 'K4: exactly one opening row');
$checks++;

// --- K5: day 25 ----------------------------------------------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$k5 = $service($flags(['HollywoolEngage.config.calendarDoors' => '3:none']), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-25 12:00:00'));
check(($k5['ok'] ?? null) === false && ($k5['reason'] ?? '') === 'noDoor', 'K5: the 25th answers noDoor');
check($rowsOf($connection) === 0, 'K5: the 25th writes no row');
check($port->calls === [], 'K5: the 25th never calls the port');
$checks++;

// --- K6: plan not configured ---------------------------------------------------------

foreach ([
    'empty field' => '',
    'day outside 1 to 24' => '30:none',
    'duplicate day' => "1:none\n1:points:5",
    'unknown type' => '3:mystery',
    'invalid entry next to a valid one' => "3:none\n30:none",
] as $label => $rawPlan) {
    $connection = new CalendarConnectionDouble();
    $k6 = $service($flags(['HollywoolEngage.config.calendarDoors' => $rawPlan]))
        ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
    check(($k6['ok'] ?? null) === false && ($k6['reason'] ?? '') === 'notConfigured', "K6: $label must answer notConfigured");
    check($rowsOf($connection) === 0, "K6: $label writes no row");
    $checks++;
}

// --- K7: door none, prizes off -------------------------------------------------------

$connection = new CalendarConnectionDouble();
$k7 = $service($flags(['HollywoolEngage.config.calendarDoors' => '5:none']), null, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-05 12:00:00'));
check(($k7['ok'] ?? null) === true, 'K7: a none door opens with prizes off');
check(($k7['streak'] ?? null) === 1, 'K7: the first door holds streak 1');
check(($k7['prize']['type'] ?? '') === 'none' && ($k7['prize']['issued'] ?? null) === true, 'K7: the none prize counts as issued');
$row = $connection->rows[$customerBytes . '|2026-12-05'] ?? null;
check($row !== null && $row['prize_type'] === 'none' && $row['prize_value'] === 0, 'K7: the row stores the none prize');
check($row !== null && $row['issued_at'] !== null, 'K7: issued_at is filled');
$checks++;

// --- K8: door points, prizes off -----------------------------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$k8 = $service($flags(['HollywoolEngage.config.calendarDoors' => '6:points:10']), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-06 12:00:00'));
check(($k8['ok'] ?? null) === false && ($k8['reason'] ?? '') === 'awardingOff', 'K8: prizes off answers awardingOff');
check($port->calls === [], 'K8: the port is never called');
check($rowsOf($connection) === 0, 'K8: no row stays behind, pending included');
$checks++;

// --- K9: door points, prizes on, port refuses ----------------------------------------

$port = new CalendarPortDouble();
$port->answer = false;
$connection = new CalendarConnectionDouble();
$k9 = $service($flags(['HollywoolEngage.config.calendarDoors' => '6:points:10', 'HollywoolEngage.config.calendarPrizes' => true]), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-06 12:00:00'));
check(($k9['ok'] ?? null) === false && ($k9['reason'] ?? '') === 'awardingOff', 'K9: a refused port answers awardingOff');
check(\count($port->calls) === 1, 'K9: the port was called exactly once');
$call = $port->calls[0] ?? [];
check(($call['action'] ?? '') === 'calendar_door', 'K9: the port call names calendar_door');
check(($call['reference'] ?? '') === 'calendar:2026-12-06', 'K9: the port call references calendar:date');
check(($call['points'] ?? 0) === 10 && ($call['customer'] ?? '') === $customer && ($call['channel'] ?? '') === $channel, 'K9: the port call carries points, customer and channel');
check($rowsOf($connection) === 0, 'K9: no row stays behind, pending included');
$checks++;

// --- K10: door points, prizes on, port awards ----------------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$k10 = $service($flags(['HollywoolEngage.config.calendarDoors' => '6:points:10', 'HollywoolEngage.config.calendarPrizes' => true]), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-06 12:00:00'));
check(($k10['ok'] ?? null) === true && ($k10['prize']['issued'] ?? null) === true, 'K10: an awarded door opens with issued true');
check(($k10['prize']['type'] ?? '') === 'points' && ($k10['prize']['value'] ?? 0) === 10, 'K10: the prize is points 10');
$row = $connection->rows[$customerBytes . '|2026-12-06'] ?? null;
check($row !== null && $row['prize_type'] === 'points' && $row['prize_value'] === 10, 'K10: the row stores the points prize');
check(($row['prize_key'] ?? '') === 'calendar:2026-12-06', 'K10: the row stores the prize key calendar:date');
check($row !== null && $row['issued_at'] !== null, 'K10: issued_at is filled');
$checks++;

// --- K11: same day twice -------------------------------------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$config = $flags(['HollywoolEngage.config.calendarDoors' => '9:points:7', 'HollywoolEngage.config.calendarPrizes' => true]);
$calendar = $service($config, $port, $connection);
$first = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-09 09:00:00'));
$second = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-09 17:00:00'));
check(($first['ok'] ?? null) === true && ($first['repeat'] ?? null) === false, 'K11: the first open is no repeat');
check(($second['ok'] ?? null) === true && ($second['repeat'] ?? null) === true, 'K11: the second open answers repeat');
check(($second['prize'] ?? null) === ($first['prize'] ?? null), 'K11: the repeat reports the same prize');
check(($second['streak'] ?? null) === ($first['streak'] ?? null), 'K11: the repeat reports the same streak');
check(\count($port->calls) === 1, 'K11: the port ran once over two requests');
check($rowsOf($connection) === 1, 'K11: one row for the day');
$checks++;

// --- K12: race, another writer owns the row ------------------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$connection->seedRow($customerBytes, '2026-12-11', [
    'streak_after' => 4,
    'prize_type' => 'none',
    'prize_value' => 0,
    'prize_key' => null,
    'issued_at' => '2026-12-11 08:00:00.000',
]);
$connection->nextInsertAffected = 0;
$k12 = $service($flags(['HollywoolEngage.config.calendarDoors' => '11:none']), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-11 12:00:00'));
check(($k12['ok'] ?? null) === true && ($k12['repeat'] ?? null) === true, 'K12: the lost race answers repeat');
check(($k12['streak'] ?? null) === 4, 'K12: the repeat reads the stored streak');
check($port->calls === [], 'K12: the lost race awards nothing');
check($rowsOf($connection) === 1, 'K12: no second row appeared');
$checks++;

// --- K13: streaks --------------------------------------------------------------------

$connection = new CalendarConnectionDouble();
$calendar = $service($flags(['HollywoolEngage.config.calendarDoors' => "3:none\n4:none\n5:none"]), null, $connection);
$streak3 = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
$streak4 = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-04 12:00:00'));
$streak5 = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-05 12:00:00'));
check(($streak3['streak'] ?? null) === 1 && ($streak4['streak'] ?? null) === 2 && ($streak5['streak'] ?? null) === 3,
    'K13: three days in a row hold streaks 1, 2, 3');
$checks++;

$connection = new CalendarConnectionDouble();
$calendar = $service($flags(['HollywoolEngage.config.calendarDoors' => "3:none\n4:none\n5:none"]), null, $connection);
$calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
$afterGap = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-05 12:00:00'));
check(($afterGap['streak'] ?? null) === 1, 'K13: a missed door day of the plan restarts the streak at 1');
$checks++;

$connection = new CalendarConnectionDouble();
$connection->seedRow($customerBytes, '2026-11-24', [
    'streak_after' => 7,
    'prize_type' => 'none',
    'prize_value' => 0,
    'prize_key' => null,
    'issued_at' => '2026-11-24 09:00:00.000',
]);
$calendar = $service($flags(['HollywoolEngage.config.calendarDoors' => "24:none\n1:none"]), null, $connection);
$acrossMonths = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-01 12:00:00'));
check(($acrossMonths['streak'] ?? null) === 8, 'K13: the 1st after an opened 24th continues the run');
$checks++;
$afterDoorless = $calendar->open(str_repeat('d', 32), $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-26 12:00:00'));
check(($afterDoorless['ok'] ?? null) === false && ($afterDoorless['reason'] ?? '') === 'noDoor',
    'K13: doorless days answer noDoor and do not touch the streak');
$stateRows = $calendar->state($customer, $channel, $now('2026-12-02 12:00:00'));
check(($stateRows['streak'] ?? null) === 8, 'K13: the page state carries the continuing streak');
$checks++;

// --- K14: streak bonus ---------------------------------------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$config = $flags([
    'HollywoolEngage.config.calendarDoors' => "7:none\n8:none\n9:none\n10:none",
    'HollywoolEngage.config.calendarStreakBonusEvery' => 2,
    'HollywoolEngage.config.calendarStreakBonusPoints' => 5,
]);
$calendar = $service($config, $port, $connection);
$day7 = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($day7['bonus'] ?? null) === ['points' => 0, 'issued' => false] && $port->calls === [],
    'K14: streak 1 with every 2 grants no bonus');
$day8 = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-08 12:00:00'));
check(($day8['bonus'] ?? null) === ['points' => 5, 'issued' => true], 'K14: streak 2 grants the bonus');
check(\count($port->calls) === 1
    && ($port->calls[0]['action'] ?? '') === 'calendar_streak'
    && ($port->calls[0]['reference'] ?? '') === 'calendar-streak:2026-12-08'
    && ($port->calls[0]['points'] ?? 0) === 5,
    'K14: the bonus is a second port call with calendar_streak and calendar-streak:date');
$checks++;
$port->answer = false;
$day9 = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-09 12:00:00'));
$day10 = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-10 12:00:00'));
check(($day9['ok'] ?? null) === true && ($day10['ok'] ?? null) === true, 'K14: the doors keep opening');
check(($day10['bonus'] ?? null) === ['points' => 0, 'issued' => false], 'K14: a refused bonus reports issued false');
$row = $connection->rows[$customerBytes . '|2026-12-10'] ?? null;
check($row !== null && $row['issued_at'] !== null && $row['streak_after'] === 4,
    'K14: the refused bonus leaves the opened door with its streak');
check(\count($port->calls) === 2, 'K14: exactly two bonus calls happened');
$checks++;

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$config = $flags([
    'HollywoolEngage.config.calendarDoors' => "13:none\n14:none",
    'HollywoolEngage.config.calendarStreakBonusEvery' => 0,
    'HollywoolEngage.config.calendarStreakBonusPoints' => 5,
]);
$calendar = $service($config, $port, $connection);
$calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-13 12:00:00'));
$day14 = $calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-14 12:00:00'));
check(($day14['streak'] ?? null) === 2 && $port->calls === [], 'K14: the setting 0 never calls the bonus');
$checks++;

// --- K15: time zone ------------------------------------------------------------------

$berlin = $service($flags(['HollywoolEngage.config.calendarDoors' => '5:none', 'HollywoolEngage.config.timeZone' => 'Europe/Berlin']))
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-04 23:30:00'));
check(($berlin['ok'] ?? null) === true && ($berlin['door'] ?? null) === 5, 'K15: 23:30 UTC is door 5 in Europe/Berlin');
$checks++;
$utc = $service($flags(['HollywoolEngage.config.calendarDoors' => '4:none', 'HollywoolEngage.config.timeZone' => 'UTC']))
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-04 23:30:00'));
check(($utc['ok'] ?? null) === true && ($utc['door'] ?? null) === 4, 'K15: 23:30 UTC is door 4 in UTC');
$checks++;
$unknown = $service($flags(['HollywoolEngage.config.calendarDoors' => '4:none', 'HollywoolEngage.config.timeZone' => 'Mars/Olympus']))
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-04 23:30:00'));
check(($unknown['ok'] ?? null) === true && ($unknown['door'] ?? null) === 4, 'K15: an unknown zone behaves as UTC');
$emptyZone = $service($flags(['HollywoolEngage.config.calendarDoors' => '4:none', 'HollywoolEngage.config.timeZone' => '']))
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-04 23:30:00'));
check(($emptyZone['ok'] ?? null) === true && ($emptyZone['door'] ?? null) === 4, 'K15: an empty zone behaves as UTC');
$checks++;

// --- K16: migrations -----------------------------------------------------------------

$migrationFiles = glob($src . '/Migration/*.php') ?: [];
check(\count($migrationFiles) >= 2, 'K16: the plugin carries the skeleton and the calendar migration');
$previous = 0;
foreach ($migrationFiles as $file) {
    $content = (string) file_get_contents($file);
    $digits = preg_match('/Migration(\d+)/', basename($file), $m) ? (int) $m[1] : 0;
    $returns = preg_match('/return (\d+);/', $content, $m) ? (int) $m[1] : 0;
    check($digits > 0 && $returns === $digits, "K16: $file must return the number in its name");
    check($digits > $previous, "K16: $file must be newer than the migration before it");
    $previous = $digits;
}
$checks++;
$calendarMigration = (string) file_get_contents($src . '/Migration/Migration1793001000EngageCalendarOpening.php');
check(str_contains($calendarMigration, 'CREATE TABLE IF NOT EXISTS `engage_calendar_opening`'), 'K16: the table is guarded by IF NOT EXISTS');
check(str_contains($calendarMigration, 'PRIMARY KEY (`customer_id`, `day_date`)'), 'K16: customer and day own the primary key');
check(str_contains($calendarMigration, 'ON DELETE CASCADE'), 'K16: openings die with their customer');
check(str_contains($calendarMigration, 'REFERENCES `customer` (`id`)'), 'K16: the foreign key references the customer');
check(str_contains($calendarMigration, '`customer_id` BINARY(16) NOT NULL'), 'K16: customer_id is BINARY(16) NOT NULL');
check(str_contains($calendarMigration, '`day_date` DATE NOT NULL'), 'K16: day_date is DATE NOT NULL');
$checks++;
$migrationClass = 'Hollywool\\Engage\\Migration\\Migration1793001000EngageCalendarOpening';
$migration = new $migrationClass();
$migrationConnection = new CalendarConnectionDouble();
$migration->update($migrationConnection);
check($migrationConnection->insertCalls === 0 && $migrationConnection->rows === [], 'K16: the migration creates the table outside the row map');
$migration->updateDestructive(new CalendarConnectionDouble());
check(true, '');
$checks++;

// --- K17: hygiene --------------------------------------------------------------------

$loyaltyNeedle = 'Hollywool' . 'Loyalty';
$offenders = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $loyaltyNeedle)) {
        $offenders[] = $file->getPathname();
    }
}
check($offenders === [], 'K17: src/ names no loyalty plugin');
$checks++;
$servicesXml = (string) file_get_contents($src . '/Resources/config/services.xml');
check(!str_contains($servicesXml, 'Loyalty'), 'K17: services.xml names no loyalty anywhere');
$checks++;

// --- K18: the service checks the calendar flag itself --------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$k18 = $service($flags(['HollywoolEngage.config.calendar' => false, 'HollywoolEngage.config.calendarDoors' => '7:none']), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k18['ok'] ?? null) === false && ($k18['reason'] ?? '') === 'notConfigured', 'K18: the flag off answers notConfigured from the service itself');
check($rowsOf($connection) === 0, 'K18: the flag off writes no row');
check($port->calls === [], 'K18: the flag off never calls the port');
$checks++;

// --- K19: a lost insert is a refusal, not a repeat -----------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$connection->nextInsertAffected = 0;
$k19a = $service($flags(['HollywoolEngage.config.calendarDoors' => '7:none']), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k19a['ok'] ?? null) === false && ($k19a['reason'] ?? '') === 'awardingOff', 'K19: a lost insert with no stored row answers awardingOff');
check($rowsOf($connection) === 0, 'K19: a lost insert with no stored row leaves no row');
check($port->calls === [], 'K19: a lost insert never calls the port');
$checks++;
$connection->seedRow($customerBytes, '2026-12-07', []);
$k19b = $service($flags(['HollywoolEngage.config.calendarDoors' => '7:none']), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k19b['ok'] ?? null) === false && ($k19b['reason'] ?? '') === 'awardingOff', 'K19: a pending stored row answers awardingOff');
check($rowsOf($connection) === 1, 'K19: the pending row stays exactly one');
check($port->calls === [], 'K19: no prize is issued over a pending row');
$checks++;

// --- K20: a pending row is not an opened door in the page state ----------------------

$connection = new CalendarConnectionDouble();
$connection->seedRow($customerBytes, '2026-12-07', []);
$k20 = $service($flags(['HollywoolEngage.config.calendarDoors' => '7:none']), null, $connection)
    ->state($customer, $channel, $now('2026-12-07 12:00:00'));
$k20Door7 = null;
foreach ($k20['doors'] as $k20Door) {
    if ($k20Door['day'] === 7) {
        $k20Door7 = $k20Door;
    }
}
check(($k20Door7['status'] ?? '') === 'today', 'K20: a pending row on today keeps the door status today');
check(($k20['streak'] ?? null) === 0, 'K20: a pending row holds no streak');
$checks++;

// --- K21: origin scheme and user info ------------------------------------------------

$k21Service = new CalendarServiceDouble();
$k21Controller = $controllerWith($flagOn, $k21Service);
foreach (['https://x@shop.example', 'http://user:pass@shop.example', 'javascript://shop.example'] as $k21Bad) {
    $k21Answer = $k21Controller->open(new CalendarRequestDouble('shop.example', $k21Bad), new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, false)));
    check($k21Answer->status === 403, "K21: the origin $k21Bad must be refused with 403");
    check($k21Service->openCalls === [], "K21: the origin $k21Bad never reaches the service");
}
$checks++;
$k21Port = $k21Controller->open(new CalendarRequestDouble('shop.example', 'https://shop.example:8443'), new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, false)));
check($k21Port->status === 200, 'K21: the origin port is not compared');
$k21Upper = $k21Controller->open(new CalendarRequestDouble('shop.example', 'HTTPS://SHOP.EXAMPLE'), new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, false)));
check($k21Upper->status === 200, 'K21: scheme and host compare case insensitively');
check(\count($k21Service->openCalls) === 2, 'K21: both passing origins reach the service');
$checks++;

// --- K22: route attributes of the controller -----------------------------------------

$k22Class = new \ReflectionClass(CalendarController::class);
$k22Routes = $k22Class->getAttributes(\Symfony\Component\Routing\Attribute\Route::class);
check(\count($k22Routes) === 1, 'K22: the controller class carries one Route attribute');
$k22Route = $k22Routes[0]->newInstance();
$k22Defaults = method_exists($k22Route, 'getDefaults') ? $k22Route->getDefaults() : $k22Route->defaults;
check(($k22Defaults[\Shopware\Core\PlatformRequest::ATTRIBUTE_ROUTE_SCOPE] ?? null) === [\Shopware\Storefront\Framework\Routing\StorefrontRouteScope::ID], 'K22: the route scope is storefront');
check(($k22Defaults['_loginRequired'] ?? null) === true, 'K22: the route requires a login');
check(($k22Defaults[\Shopware\Core\PlatformRequest::ATTRIBUTE_NO_STORE] ?? null) === true, 'K22: the route forbids caching');
$k22Method = $k22Class->getMethod('open');
$k22MethodRoutes = $k22Method->getAttributes(\Symfony\Component\Routing\Attribute\Route::class);
check(\count($k22MethodRoutes) === 1, 'K22: the open method carries one Route attribute');
$k22MethodRoute = $k22MethodRoutes[0]->newInstance();
check($k22MethodRoute->path === '/account/club/calendar/open', 'K22: the path is the account calendar open endpoint');
check($k22MethodRoute->name === 'frontend.hollywool.engage.calendar.open', 'K22: the route name is the calendar open name');
check($k22MethodRoute->methods === ['POST'], 'K22: the route accepts only POST');
$checks++;

// --- K23: the controller opens with the live clock -----------------------------------

$k23Source = (string) file_get_contents($src . '/Storefront/Controller/CalendarController.php');
check(str_contains($k23Source, 'new \DateTimeImmutable(\'now\')'), 'K23: the controller passes live clock now, never a fixed date');
$checks++;

// --- K24: the page state on the 7th --------------------------------------------------

$connection = new CalendarConnectionDouble();
$connection->seedRow($customerBytes, '2026-12-05', [
    'streak_after' => 1,
    'prize_type' => 'points',
    'prize_value' => 30,
    'prize_key' => 'calendar:2026-12-05',
    'issued_at' => '2026-12-05 12:00:00.000',
]);
$connection->seedRow($customerBytes, '2026-12-06', [
    'streak_after' => 2,
    'prize_type' => 'none',
    'prize_value' => 0,
    'prize_key' => null,
    'issued_at' => '2026-12-06 12:00:00.000',
]);
$connection->seedRow(hex2bin($other), '2026-12-06', [
    'streak_after' => 9,
    'prize_type' => 'none',
    'prize_value' => 0,
    'prize_key' => null,
    'issued_at' => '2026-12-06 08:00:00.000',
]);
$k24 = $service($flags(['HollywoolEngage.config.calendarDoors' => "4:none\n5:points:30\n6:none\n7:none\n8:none"]), null, $connection)
    ->state($customer, $channel, $now('2026-12-07 12:00:00'));
check(\count($k24['doors']) === 24, 'K24: the state carries 24 doors');
$k24ByDay = [];
foreach ($k24['doors'] as $k24Door) {
    $k24ByDay[$k24Door['day']] = $k24Door;
}
check(($k24ByDay[4]['status'] ?? '') === 'missed', 'K24: door 4 before the run shows missed');
check(($k24ByDay[5]['status'] ?? '') === 'opened' && ($k24ByDay[5]['prizeType'] ?? '') === 'points' && ($k24ByDay[5]['prizeValue'] ?? 0) === 30,
    'K24: door 5 shows opened with points 30');
check(($k24ByDay[6]['status'] ?? '') === 'opened' && ($k24ByDay[6]['prizeType'] ?? '') === 'none',
    'K24: door 6 shows opened with none');
check(($k24ByDay[7]['status'] ?? '') === 'today', 'K24: door 7 shows today');
check(($k24ByDay[8]['status'] ?? '') === 'future', 'K24: door 8 shows future');
check(($k24['today'] ?? null) === 7, 'K24: today is door 7');
check(($k24['streak'] ?? null) === 2, 'K24: the streak after the gap is 2');
check(($k24ByDay[6]['prizeValue'] ?? null) === 0 && ($k24['streak'] ?? null) !== 9, 'K24: the other customer row stays out of the state');
$checks++;

// --- K25 / J4 / J5: port errors follow the shared AwardCall rule ---------------------

$port = new CalendarPortDouble();
$port->thrown = new \RuntimeException('boom');
$connection = new CalendarConnectionDouble();
$k25Logger = new CalendarLoggerDouble();
$k25Answer = $service(
    $flags(['HollywoolEngage.config.calendarDoors' => '7:points:30', 'HollywoolEngage.config.calendarPrizes' => true]),
    $port,
    $connection,
    null,
    $k25Logger,
)->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k25Answer['ok'] ?? null) === false && ($k25Answer['reason'] ?? '') === 'awardingOff',
    'K25/J4: a points door port RuntimeException answers awardingOff');
check(\count($port->calls) === 1, 'K25/J4: the points door port ran exactly once');
check(\count($k25Logger->records) === 1 && ($k25Logger->records[0]['level'] ?? '') === 'error',
    'K25/J4: the points door port error writes exactly one error line');
check(($k25Logger->records[0]['context']['source'] ?? '') === 'calendar_door'
    && ($k25Logger->records[0]['context']['exception'] ?? '') === \RuntimeException::class
    && !isset($k25Logger->records[0]['context']['customer']),
    'K25/J4: the error line carries source and exception class without customer data');
check($rowsOf($connection) === 0, 'K25/J4: a prize port exception leaves no row');
check($connection->txLog !== [] && end($connection->txLog) === 'rollback', 'K25/J4: the transaction log ends with a rollback');
$checks++;

$port = new CalendarPortDouble();
$port->thrown = new \RuntimeException('boom');
$connection = new CalendarConnectionDouble();
$k25BonusLogger = new CalendarLoggerDouble();
$k25BonusConfig = $flags(['HollywoolEngage.config.calendarDoors' => '7:none', 'HollywoolEngage.config.calendarStreakBonusEvery' => 1, 'HollywoolEngage.config.calendarStreakBonusPoints' => 5]);
$k25BonusService = $service($k25BonusConfig, $port, $connection, null, $k25BonusLogger);
$k25BonusAnswer = $k25BonusService->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k25BonusAnswer['ok'] ?? null) === true && ($k25BonusAnswer['bonus'] ?? null) === ['points' => 0, 'issued' => false],
    'K25/J4: a bonus port RuntimeException keeps the door open without issuing the bonus');
check(\count($port->calls) === 1, 'K25/J4: the bonus port ran exactly once');
check(\count($k25BonusLogger->records) === 1 && ($k25BonusLogger->records[0]['level'] ?? '') === 'error',
    'K25/J4: the bonus port error writes exactly one error line');
check(($k25BonusLogger->records[0]['context']['source'] ?? '') === 'calendar_streak',
    'K25/J4: the bonus error line names calendar_streak');
$k25BonusRow = $connection->rows[$customerBytes . '|2026-12-07'] ?? null;
check($k25BonusRow !== null && (int) $k25BonusRow['bonus_points'] === 0 && $k25BonusRow['bonus_issued_at'] === null,
    'K25/J4: the row stores no bonus on a port error');
$port->thrown = null;
$k25RetryAnswer = $k25BonusService->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 13:00:00'));
check(($k25RetryAnswer['ok'] ?? null) === true
    && ($k25RetryAnswer['repeat'] ?? null) === true
    && ($k25RetryAnswer['bonus'] ?? null) === ['points' => 5, 'issued' => true],
    'K25: repeat after port recovery issues the missing streak bonus');
check(\count($port->calls) === 2 && ($port->calls[1]['reference'] ?? '') === 'calendar-streak:2026-12-07',
    'K25: repeat calls the port once with the same streak reference');
$k25ThirdAnswer = $k25BonusService->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 14:00:00'));
check(($k25ThirdAnswer['ok'] ?? null) === true
    && ($k25ThirdAnswer['bonus'] ?? null) === ['points' => 5, 'issued' => true]
    && \count($port->calls) === 2,
    'K25: third open does not call the port again');
$checks++;

$j5DoorPort = new CalendarPortDouble();
$j5DoorPort->thrown = new \Doctrine\DBAL\Exception\DeadlockException('deadlock');
$j5DoorConnection = new CalendarConnectionDouble();
$j5DoorLogger = new CalendarLoggerDouble();
$j5DoorCaught = false;
try {
    $service(
        $flags(['HollywoolEngage.config.calendarDoors' => '7:points:30', 'HollywoolEngage.config.calendarPrizes' => true]),
        $j5DoorPort,
        $j5DoorConnection,
        null,
        $j5DoorLogger,
    )->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
} catch (\Doctrine\DBAL\Exception\DeadlockException) {
    $j5DoorCaught = true;
}
check($j5DoorCaught && $j5DoorLogger->records === [] && $rowsOf($j5DoorConnection) === 0,
    'J5: a calendar points DeadlockException climbs out with no error log and no row');
$j5BonusPort = new CalendarPortDouble();
$j5BonusPort->thrown = new \Doctrine\DBAL\Exception\DeadlockException('deadlock');
$j5BonusConnection = new CalendarConnectionDouble();
$j5BonusLogger = new CalendarLoggerDouble();
$j5BonusCaught = false;
try {
    $service(
        $flags(['HollywoolEngage.config.calendarDoors' => '7:none', 'HollywoolEngage.config.calendarStreakBonusEvery' => 1, 'HollywoolEngage.config.calendarStreakBonusPoints' => 5]),
        $j5BonusPort,
        $j5BonusConnection,
        null,
        $j5BonusLogger,
    )->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
} catch (\Doctrine\DBAL\Exception\DeadlockException) {
    $j5BonusCaught = true;
}
check($j5BonusCaught && $j5BonusLogger->records === [] && $rowsOf($j5BonusConnection) === 0,
    'J5: a calendar bonus DeadlockException climbs out with no error log and no row');
$checks++;

// --- K26: the row stores the bonus, the repeat answers it ----------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$k26Config = $flags([
    'HollywoolEngage.config.calendarDoors' => '7:none',
    'HollywoolEngage.config.calendarStreakBonusEvery' => 1,
    'HollywoolEngage.config.calendarStreakBonusPoints' => 10,
]);
$k26Calendar = $service($k26Config, $port, $connection);
$k26First = $k26Calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
$k26Repeat = $k26Calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 18:00:00'));
check(($k26First['ok'] ?? null) === true && ($k26First['bonus'] ?? null) === ['points' => 10, 'issued' => true],
    'K26: the first open issues the bonus');
check(($k26Repeat['ok'] ?? null) === true && ($k26Repeat['repeat'] ?? null) === true, 'K26: the repeat answers ok as a repeat');
check(($k26Repeat['bonus'] ?? null) === ['points' => 10, 'issued' => true], 'K26: the repeat keeps the issued bonus');
check(\count($port->calls) === 1, 'K26: the port ran once over two requests');
$k26Row = $connection->rows[$customerBytes . '|2026-12-07'] ?? null;
check($k26Row !== null && (int) $k26Row['bonus_points'] === 10 && $k26Row['bonus_issued_at'] !== null,
    'K26: the row stores bonus_points and bonus_issued_at');
check($rowsOf($connection) === 1, 'K26: exactly one opening row');
$checks++;

// --- K27: a refused bonus answers points 0 issued false, also on a repeat ------------

$port = new CalendarPortDouble();
$port->answer = false;
$connection = new CalendarConnectionDouble();
$k27Config = $flags([
    'HollywoolEngage.config.calendarDoors' => '7:none',
    'HollywoolEngage.config.calendarStreakBonusEvery' => 1,
    'HollywoolEngage.config.calendarStreakBonusPoints' => 10,
]);
$k27Calendar = $service($k27Config, $port, $connection);
$k27First = $k27Calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k27First['ok'] ?? null) === true, 'K27: the door opens over a refused bonus');
check(($k27First['bonus'] ?? null) === ['points' => 0, 'issued' => false], 'K27: the first answer reports points 0 issued false');
$k27Repeat = $k27Calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 17:00:00'));
check(($k27Repeat['ok'] ?? null) === true && ($k27Repeat['repeat'] ?? null) === true, 'K27: the repeat answers ok');
check(($k27Repeat['bonus'] ?? null) === ['points' => 0, 'issued' => false], 'K27: the repeat keeps points 0 issued false');
$checks++;

// --- K28: the stored result wins over the plan ---------------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$k28First = $service($flags(['HollywoolEngage.config.calendarDoors' => '7:none']), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k28First['ok'] ?? null) === true, 'K28: the door opens while it is in the plan');
$k28Moved = $service($flags(['HollywoolEngage.config.calendarDoors' => '8:none']), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 18:00:00'));
check(($k28Moved['ok'] ?? null) === true && ($k28Moved['repeat'] ?? null) === true && ($k28Moved['door'] ?? null) === 7,
    'K28: the door left the plan, the repeat answers the stored result');
check($rowsOf($connection) === 1, 'K28: no second row appeared');
$k28Empty = $service($flags(['HollywoolEngage.config.calendarDoors' => '']), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 20:00:00'));
check(($k28Empty['ok'] ?? null) === true && ($k28Empty['repeat'] ?? null) === true && ($k28Empty['door'] ?? null) === 7,
    'K28: the plan emptied, the repeat still answers the stored result');
$checks++;

// --- K29: no stored row keeps the plan in charge, the flag off wins over a row -------

$connection = new CalendarConnectionDouble();
$k29a = $service($flags(['HollywoolEngage.config.calendarDoors' => '8:none']), null, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k29a['ok'] ?? null) === false && ($k29a['reason'] ?? '') === 'noDoor' && ($k29a['date'] ?? null) === '2026-12-07',
    'K29: no stored row and no door in the plan answers noDoor with date');
check($rowsOf($connection) === 0, 'K29: a plan day without a door writes no row');
$checks++;

$connection = new CalendarConnectionDouble();
$connection->seedRow($customerBytes, '2026-12-07', [
    'streak_after' => 3,
    'prize_type' => 'none',
    'prize_value' => 0,
    'prize_key' => null,
    'issued_at' => '2026-12-07 09:00:00.000',
]);
$k29b = $service($flags(['HollywoolEngage.config.calendar' => false, 'HollywoolEngage.config.calendarDoors' => '7:none']), null, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k29b['ok'] ?? null) === false && ($k29b['reason'] ?? '') === 'notConfigured',
    'K29: the flag off answers notConfigured even with a stored row');
$checks++;

// Preview uses the same configured eligibility as opening today's door.
foreach ([
    'normal' => [[], true],
    'awarding' => [['awarding' => false], false],
    'calendarPrizes' => [['calendarPrizes' => false], false],
    'calendarPromotionPrizes' => [['calendarDoors' => '3:promotion:winter10', 'calendarPromotionPrizes' => false], false],
    'promotionOpen' => [['calendarDoors' => '3:promotion:winter10'], true],
    'missingPrize' => [['calendarDoors' => '3:promotion:missing'], false],
    'noDoor' => [['calendarDoors' => '4:none'], false],
    'noPrize' => [['calendarDoors' => '3:none', 'calendarPrizes' => false, 'awarding' => false], true],
] as $case => [$overrides, $expected]) {
    $values = $overrides + [
        'calendarDoors' => '3:points:10',
        'calendarPrizes' => true,
        'calendarPromotionPrizes' => true,
        'promotionPrizes' => 'winter10|percent|10|14',
    ];
    $calendar = $service($flags(array_combine(
        array_map(static fn (string $key): string => 'HollywoolEngage.config.' . $key, array_keys($values)),
        array_values($values),
    )));
    $at = $now('2026-12-03 12:00:00');
    $preview = $calendar->state($customer, $channel, $at);
    check(($preview['canClaim'] ?? null) === $expected, 'R6 calendar ' . $case);
    if ($expected) {
        check(($preview['claimPoints'] ?? null) === ($case === 'normal' ? 10 : 0), 'R6 calendar claim points ' . $case);
    }
    check($calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $at)['ok'] === $expected, 'R6 open ' . $case);
    check(($calendar->state($customer, $channel, $at)['canClaim'] ?? null) === false, 'R6 calendar after ' . $case);
}

// --- C1: promotion door, the money flag off -----------------------------------------

$c1Repo = new CalendarPromotionRepositoryDouble();
$c1Connection = new CalendarConnectionDouble();
$c1 = $service(
    $flags([
        'HollywoolEngage.config.calendarPrizes' => true,
        'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
        'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
        'HollywoolEngage.config.calendarPromotionPrizes' => false,
    ]),
    null,
    $c1Connection,
    $c1Repo,
)->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
check(($c1['ok'] ?? null) === false && ($c1['reason'] ?? '') === 'awardingOff', 'C1: a promotion door with the money flag off answers awardingOff');
check(\count($c1Connection->rows) === 0, 'C1: the refused promotion door writes no opening row');
check($c1Repo->creates === [], 'C1: the money flag off never calls the issuer');
$checks++;

// --- C2: promotion door, the money flag on ------------------------------------------

$c2Repo = new CalendarPromotionRepositoryDouble();
$c2Connection = new CalendarConnectionDouble();
$c2 = $service(
    $flags([
        'HollywoolEngage.config.calendarPrizes' => true,
        'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
        'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
        'HollywoolEngage.config.calendarPromotionPrizes' => true,
    ]),
    null,
    $c2Connection,
    $c2Repo,
)->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
check(($c2['ok'] ?? null) === true, 'C2: a promotion door with the money flag on opens');
check(\count($c2Repo->creates) === 1, 'C2: exactly one promotion create call');
$c2Payload = $c2Repo->creates[0] ?? [];
check(is_string($c2Payload['id'] ?? null) && preg_match('/^[0-9a-f]{32}$/', (string) ($c2Payload['id'] ?? '')) === 1,
    'C2: the promotion id is a 32 character hex');
check(\count($c2Payload['discounts'] ?? []) === 1
    && ($c2Payload['discounts'][0]['scope'] ?? '') === 'cart'
    && ($c2Payload['discounts'][0]['type'] ?? '') === 'percentage',
    'C2: the create payload carries one cart percentage discount');
$c2Row = $c2Connection->rows[$customerBytes . '|2026-12-03'] ?? null;
check($c2Row !== null && $c2Row['prize_type'] === 'promotion' && (int) $c2Row['prize_value'] === 0,
    'C2: the row stores the promotion type with value 0');
check(($c2Row['prize_key'] ?? '') === 'promotion:winter10:' . ($c2Payload['id'] ?? ''),
    'C2: the row stores the key promotion:<id>:<hex>');
check(($c2['prize']['type'] ?? '') === 'promotion' && ($c2['prize']['id'] ?? '') === 'winter10',
    'C2: the answer names the promotion prize type and id');
check(($c2['prize']['validUntil'] ?? '') === '2026-12-17' && ($c2['prize']['issued'] ?? null) === true,
    'C2: the answer carries the last day and issued true');
$checks++;

// --- C3: an issuing failure rolls the opening back ----------------------------------

$c3Repo = new CalendarPromotionRepositoryDouble();
$c3Repo->thrown = new \RuntimeException('boom');
$c3Connection = new CalendarConnectionDouble();
$c3 = $service(
    $flags([
        'HollywoolEngage.config.calendarPrizes' => true,
        'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
        'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
        'HollywoolEngage.config.calendarPromotionPrizes' => true,
    ]),
    null,
    $c3Connection,
    $c3Repo,
)->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
check(($c3['ok'] ?? null) === false && ($c3['reason'] ?? '') === 'awardingOff', 'C3: a failing issuer answers awardingOff');
check(\count($c3Connection->rows) === 0, 'C3: the failed opening leaves no opening row');
check($c3Connection->txLog !== [] && end($c3Connection->txLog) === 'rollback', 'C3: the transaction ends with a rollback');
$checks++;

// --- C4: a promotion door with an unknown prize id is not configured ----------------

$c4Repo = new CalendarPromotionRepositoryDouble();
$c4Connection = new CalendarConnectionDouble();
$c4 = $service(
    $flags([
        'HollywoolEngage.config.calendarPrizes' => true,
        'HollywoolEngage.config.calendarDoors' => '3:promotion:mystery',
        'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
        'HollywoolEngage.config.calendarPromotionPrizes' => true,
    ]),
    null,
    $c4Connection,
    $c4Repo,
)->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
check(($c4['ok'] ?? null) === false && ($c4['reason'] ?? '') === 'notConfigured', 'C4: a door with an unknown prize id answers notConfigured');
check(\count($c4Connection->rows) === 0 && $c4Repo->creates === [], 'C4: an unknown prize id writes nothing');
$checks++;

// --- C5: an issuing failure writes one error line into the log -----------------------

$c5Repo = new CalendarPromotionRepositoryDouble();
$c5Repo->thrown = new \Doctrine\DBAL\Exception\DriverException('SQLSTATE[23503]: constraint violation: Cannot add or update a child row');
$c5Connection = new CalendarConnectionDouble();
$c5Logger = new CalendarLoggerDouble();
$c5 = $service(
    $flags([
        'HollywoolEngage.config.calendarPrizes' => true,
        'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
        'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
        'HollywoolEngage.config.calendarPromotionPrizes' => true,
    ]),
    null,
    $c5Connection,
    $c5Repo,
    $c5Logger,
)->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
check(($c5['ok'] ?? null) === false && ($c5['reason'] ?? '') === 'awardingOff', 'C5: a constraint failure from the issuing answers awardingOff');
check(\count($c5Logger->records) === 1 && ($c5Logger->records[0]['level'] ?? '') === 'error',
    'C5: the refusal writes exactly one error record');
check(($c5Logger->records[0]['context']['date'] ?? '') === '2026-12-03'
    && ($c5Logger->records[0]['context']['door'] ?? null) === 3
    && ($c5Logger->records[0]['context']['prize'] ?? '') === 'winter10',
    'C5: the record carries the date, the door and the prize id');
check(($c5Logger->records[0]['context']['exception'] ?? '') === \Doctrine\DBAL\Exception\DriverException::class,
    'C5: the record carries the exception class');
check(!array_key_exists('message', $c5Logger->records[0]['context'] ?? []), 'C5: the record omits the exception text');
check(\count($c5Connection->rows) === 0, 'C5: the failed opening leaves no row');
$checks++;

// --- K30: state carries the date the grid was built for ------------------------------

$k30 = $service($flags(['HollywoolEngage.config.calendarDoors' => '7:none', 'HollywoolEngage.config.timeZone' => 'Europe/Berlin']), null, new CalendarConnectionDouble())
    ->state($customer, $channel, $now('2026-12-07 12:00:00'));
check(($k30['date'] ?? null) === '2026-12-07', 'K30: noon UTC on the 7th is date 2026-12-07 in Berlin');
$checks++;
$k30Off = $service($flags(['HollywoolEngage.config.calendar' => false]), null, new CalendarConnectionDouble())
    ->state($customer, $channel, $now('2026-12-07 12:00:00'));
check(($k30Off['date'] ?? null) === null, 'K30: the calendar off carries date null');
$checks++;
$k30Config = $flags(['HollywoolEngage.config.calendarDoors' => '7:none']);
$k30Extension = new \Hollywool\Engage\Storefront\Twig\EngageTwigExtension(
    $k30Config,
    $service($k30Config, null, new CalendarConnectionDouble()),
    new \Hollywool\Engage\Service\TaskService(
        $k30Config,
        new \Hollywool\Engage\Service\TaskCatalog($k30Config),
        new \Hollywool\Engage\Service\ProfileStore(new \Doctrine\DBAL\Connection()),
        new \Hollywool\Engage\Award\RefusingAwardPort(),
        new \Doctrine\DBAL\Connection(),
        new class implements \Symfony\Contracts\Translation\TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }
        },
    ),
);
$k30Callable = null;
foreach ($k30Extension->getFunctions() as $k30Function) {
    if ($k30Function->name === 'hw_engage_calendar') {
        $k30Callable = $k30Function->callable;
    }
}
$k30Guest = $k30Callable(new CalendarChannelContextDouble($channel, new CalendarCustomerDouble($customer, true)));
check(($k30Guest['date'] ?? null) === null, 'K30: a guest state through the extension carries date null');
$checks++;

// --- K31: a repeat whose row vanished between the reads answers awardingOff ----------

$k31Port = new CalendarPortDouble();
$k31Connection = new CalendarConnectionDouble();
$k31Connection->seedRow($customerBytes, '2026-12-07', [
    'streak_after' => 2,
    'prize_type' => 'none',
    'prize_value' => 0,
    'prize_key' => null,
    'issued_at' => '2026-12-07 09:00:00.000',
]);
$k31Connection->emptyOnNthFetch = 2;
$k31Escaped = false;
$k31 = [];
try {
    $k31 = $service($flags(['HollywoolEngage.config.calendarDoors' => '7:none']), $k31Port, $k31Connection)
        ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
} catch (\Hollywool\Engage\Service\CalendarOpeningRefused) {
    $k31Escaped = true;
}
check($k31Escaped === false, 'K31: the vanished repeat row never leaves open() as an exception');
check(($k31['ok'] ?? null) === false && ($k31['reason'] ?? '') === 'awardingOff', 'K31: a repeat whose row vanished answers awardingOff');
check($rowsOf($k31Connection) === 1, 'K31: the vanished repeat writes nothing');
check($k31Port->calls === [], 'K31: the vanished repeat never calls the port');
$checks++;

// --- K32: noDoor carries the server day ----------------------------------------------

$k32 = $service($flags(['HollywoolEngage.config.calendarDoors' => '24:none', 'HollywoolEngage.config.timeZone' => 'Europe/Berlin']), null, new CalendarConnectionDouble())
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-24 23:30:00'));
check(($k32['ok'] ?? null) === false && ($k32['reason'] ?? '') === 'noDoor' && ($k32['date'] ?? null) === '2026-12-25',
    'K32: 23:30 UTC on the 24th is 25 December in Berlin, noDoor carries date 2026-12-25');
$checks++;

// --- K33: the plan owns the door days -------------------------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$k33Config = $flags([
    'HollywoolEngage.config.calendarDoors' => "6:none\n8:none",
    'HollywoolEngage.config.calendarStreakBonusEvery' => 2,
    'HollywoolEngage.config.calendarStreakBonusPoints' => 5,
]);
$k33Calendar = $service($k33Config, $port, $connection);
$k33a = $k33Calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-06 12:00:00'));
check(($k33a['ok'] ?? null) === true && ($k33a['streak'] ?? null) === 1 && ($k33a['bonus'] ?? null) === ['points' => 0, 'issued' => false],
    'K33: the 6th opens streak 1 with no bonus');
$k33b = $k33Calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k33b['ok'] ?? null) === false && ($k33b['reason'] ?? '') === 'noDoor' && ($k33b['date'] ?? null) === '2026-12-07',
    'K33: the doorless 7th answers noDoor with date');
check($rowsOf($connection) === 1, 'K33: the doorless day writes no row');
$k33c = $k33Calendar->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-08 12:00:00'));
check(($k33c['ok'] ?? null) === true && ($k33c['streak'] ?? null) === 2 && ($k33c['bonus'] ?? null) === ['points' => 5, 'issued' => true],
    'K33: the 8th opens streak 2 over the doorless 7th and takes the bonus');
check(\count($port->calls) === 1 && ($port->calls[0]['action'] ?? '') === 'calendar_streak',
    'K33: the port ran exactly once with calendar_streak');
$checks++;

// --- K34: a sparse plan still finds its previous door day -----------------------------

$connection = new CalendarConnectionDouble();
$k34a = $service($flags(['HollywoolEngage.config.calendarDoors' => '8:none']), null, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-08 12:00:00'));
check(($k34a['ok'] ?? null) === true && ($k34a['streak'] ?? null) === 1,
    'K34: January 8 without an opened December 8 holds streak 1');
$checks++;

$connection = new CalendarConnectionDouble();
$connection->seedRow($customerBytes, '2026-12-08', [
    'streak_after' => 1,
    'prize_type' => 'none',
    'prize_value' => 0,
    'prize_key' => null,
    'issued_at' => '2026-12-08 09:00:00.000',
]);
$k34b = $service($flags(['HollywoolEngage.config.calendarDoors' => '8:none']), null, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-08 12:00:00'));
check(($k34b['ok'] ?? null) === true && ($k34b['streak'] ?? null) === 2,
    'K34: January 8 over the opened December 8 holds streak 2, the search terminates');
$checks++;

// --- K35: the page state over a plan with gaps -----------------------------------------

$connection = new CalendarConnectionDouble();
$connection->seedRow($customerBytes, '2026-12-06', [
    'streak_after' => 1,
    'prize_type' => 'none',
    'prize_value' => 0,
    'prize_key' => null,
    'issued_at' => '2026-12-06 12:00:00.000',
]);
$k35 = $service($flags(['HollywoolEngage.config.calendarDoors' => "6:none\n8:none"]), null, $connection)
    ->state($customer, $channel, $now('2026-12-07 12:00:00'));
$k35ByDay = [];
foreach ($k35['doors'] as $k35Door) {
    $k35ByDay[$k35Door['day']] = $k35Door;
}
check(\count($k35['doors']) === 24, 'K35: the grid still carries 24 doors');
check(($k35['today'] ?? null) === null, 'K35: the doorless day carries today null');
check(($k35ByDay[6]['status'] ?? '') === 'opened', 'K35: door 6 shows opened');
check(($k35ByDay[7]['status'] ?? '') === 'none', 'K35: the doorless 7th shows none');
check(($k35ByDay[8]['status'] ?? '') === 'future', 'K35: door 8 shows future');
check(($k35['streak'] ?? null) === 1, 'K35: the streak follows the opened door 6');
$checks++;

$k35Fresh = $service($flags(['HollywoolEngage.config.calendarDoors' => "6:none\n8:none"]), null, new CalendarConnectionDouble())
    ->state($customer, $channel, $now('2026-12-07 12:00:00'));
$k35FreshByDay = [];
foreach ($k35Fresh['doors'] as $k35Door) {
    $k35FreshByDay[$k35Door['day']] = $k35Door;
}
check(($k35FreshByDay[6]['status'] ?? '') === 'missed', 'K35: the unopened door 6 shows missed');
check(($k35Fresh['streak'] ?? null) === 0, 'K35: without the opened door 6 the streak holds 0');
$checks++;

// --- K36: a plan that is not configured hides the calendar -----------------------------

foreach (['' => 'an empty plan field', '30:none' => 'an invalid plan string'] as $k36Raw => $k36Label) {
    $k36 = $service($flags(['HollywoolEngage.config.calendarDoors' => $k36Raw]), null, new CalendarConnectionDouble())
        ->state($customer, $channel, $now('2026-12-07 12:00:00'));
    check(($k36['enabled'] ?? true) === false, "K36: $k36Label answers enabled false");
    check(($k36['date'] ?? null) === null, "K36: $k36Label answers date null");
    check(($k36['doors'] ?? ['x']) === [], "K36: $k36Label answers no doors");
}
$checks++;

// --- K37: open on a plan day without a door -------------------------------------------

$port = new CalendarPortDouble();
$connection = new CalendarConnectionDouble();
$k37 = $service($flags(['HollywoolEngage.config.calendarDoors' => "6:none\n8:none"]), $port, $connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k37['ok'] ?? null) === false && ($k37['reason'] ?? '') === 'noDoor' && ($k37['date'] ?? null) === '2026-12-07',
    'K37: the doorless 7th answers noDoor with date');
check($rowsOf($connection) === 0 && $port->calls === [], 'K37: the doorless day writes no row and never calls the port');
$checks++;

// --- K39: the doorless cell renders without a button ----------------------------------

$k39Template = (string) file_get_contents($src . '/Resources/views/storefront/page/account/club/index.html.twig');
check(str_contains($k39Template, "door.status == 'none'"), 'K39: the template carries a branch for the none status');
$k39Start = strpos($k39Template, "door.status == 'none'");
$k39End = $k39Start === false ? false : strpos($k39Template, '{% else %}', $k39Start);
check($k39Start !== false && $k39End !== false, 'K39: the none branch is found in the template');
check($k39Start !== false && $k39End !== false && !str_contains(substr($k39Template, $k39Start, $k39End - $k39Start), '<button'),
    'K39: the none branch renders no button');
foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $k39Locale) {
    $k39Snippet = (string) file_get_contents($src . '/Resources/snippet/storefront.' . $k39Locale . '.json');
    check(str_contains($k39Snippet, 'doorless'), "K39: the doorless key exists in the $k39Locale snippets");
}
$checks++;

// --- K40: awarding() is the master switch, not the tasks flag --------------------------

$k40Config = $flags(['HollywoolEngage.config.awarding' => true, 'HollywoolEngage.config.tasks' => false]);
check($k40Config->awarding($channel) === true, 'K40: awarding() is true with tasks off and club plus awarding on');
$checks++;

$k40Port = new CalendarPortDouble();
$k40Connection = new CalendarConnectionDouble();
$k40 = $service($flags([
    'HollywoolEngage.config.awarding' => true,
    'HollywoolEngage.config.calendarPrizes' => true,
    'HollywoolEngage.config.calendarDoors' => '3:points:10',
]), $k40Port, $k40Connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
check(($k40['ok'] ?? null) === true && ($k40['prize']['type'] ?? '') === 'points' && ($k40['prize']['value'] ?? 0) === 10 && ($k40['prize']['issued'] ?? null) === true,
    'K40: the door opens and 10 points are issued');
check(\count($k40Port->calls) === 1 && ($k40Port->calls[0]['action'] ?? '') === 'calendar_door',
    'K40: the port ran once with calendar_door');
$checks++;

// --- K41: a points door needs the awarding master switch -----------------------------

$k41Port = new CalendarPortDouble();
$k41Connection = new CalendarConnectionDouble();
$k41 = $service($flags([
    'HollywoolEngage.config.calendarDoors' => '7:points:10',
    'HollywoolEngage.config.calendarPrizes' => true,
    'HollywoolEngage.config.awarding' => false,
]), $k41Port, $k41Connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k41['ok'] ?? null) === false && ($k41['reason'] ?? '') === 'awardingOff',
    'K41: a points door with awarding off answers awardingOff');
check($rowsOf($k41Connection) === 0, 'K41: the awarding off answer leaves no row');
check($k41Port->calls === [], 'K41: the awarding off answer never calls the port');
$checks++;

// --- J1: a promotion door needs the awarding master switch ---------------------------

$j1Repo = new CalendarPromotionRepositoryDouble();
$j1Connection = new CalendarConnectionDouble();
$j1 = $service(
    $flags([
        'HollywoolEngage.config.calendarPrizes' => true,
        'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
        'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
        'HollywoolEngage.config.calendarPromotionPrizes' => true,
        'HollywoolEngage.config.awarding' => false,
    ]),
    null,
    $j1Connection,
    $j1Repo,
)->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-03 12:00:00'));
check(($j1['ok'] ?? null) === false && ($j1['reason'] ?? '') === 'awardingOff',
    'J1: a promotion door with awarding off answers awardingOff');
check($rowsOf($j1Connection) === 0, 'J1: the awarding off promotion refusal leaves no row');
check($j1Repo->creates === [], 'J1: the awarding off promotion refusal never calls issuePersonal');
$checks++;

// --- K42: the streak bonus needs the awarding master switch ---------------------------

$k42Port = new CalendarPortDouble();
$k42Connection = new CalendarConnectionDouble();
$k42 = $service($flags([
    'HollywoolEngage.config.calendarDoors' => '7:none',
    'HollywoolEngage.config.calendarStreakBonusEvery' => 1,
    'HollywoolEngage.config.calendarStreakBonusPoints' => 10,
    'HollywoolEngage.config.awarding' => false,
]), $k42Port, $k42Connection)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k42['ok'] ?? null) === true, 'K42: a none door opens with awarding off');
check(($k42['bonus'] ?? null) === ['points' => 0, 'issued' => false],
    'K42: the streak bonus stays points 0 issued false with awarding off');
check($k42Port->calls === [], 'K42: the port is never called with awarding off');
$k42Row = $k42Connection->rows[$customerBytes . '|2026-12-07'] ?? null;
check($k42Row !== null && $k42Row['prize_type'] === 'none' && (int) $k42Row['bonus_points'] === 0 && $k42Row['bonus_issued_at'] === null,
    'K42: the row keeps the opened door without a bonus');
$checks++;

// --- K43: a pending row counts as absent for the streak --------------------------------

$k43Connection = new CalendarConnectionDouble();
foreach ([[4, 1], [5, 2], [6, 3]] as [$k43Day, $k43Streak]) {
    $k43Connection->seedRow($customerBytes, sprintf('2026-12-%02d', $k43Day), [
        'streak_after' => $k43Streak,
        'prize_type' => 'none',
        'prize_value' => 0,
        'prize_key' => null,
        'issued_at' => '2026-12-06 09:00:00.000',
    ]);
}
$k43Connection->seedRow($customerBytes, '2026-12-07', []);
$k43Calendar = $service($flags(['HollywoolEngage.config.calendarDoors' => "4:none\n5:none\n6:none\n7:none"]), null, $k43Connection);
$k43DoorsByDay = static function (array $state): array {
    $byDay = [];
    foreach ($state['doors'] as $door) {
        $byDay[$door['day']] = $door;
    }

    return $byDay;
};
$k43State = $k43Calendar->state($customer, $channel, $now('2026-12-07 12:00:00'));
check(($k43State['streak'] ?? null) === 3, 'K43: a pending row today answers the streak of the previous door day');
check(($k43DoorsByDay($k43State)[7]['status'] ?? '') === 'today', 'K43: the pending day keeps the door status today');
unset($k43Connection->rows[$customerBytes . '|2026-12-07']);
$k43Again = $k43Calendar->state($customer, $channel, $now('2026-12-07 12:00:00'));
check(($k43Again['streak'] ?? null) === 3, 'K43: without the pending row the streak stays the same');
check(($k43DoorsByDay($k43Again)[7]['status'] ?? '') === 'today', 'K43: without the pending row the day stays today');
$checks++;

// --- K44: the 25th with an empty plan, the open() docblock -----------------------------

$k44 = $service($flags(['HollywoolEngage.config.calendarDoors' => '']), null, new CalendarConnectionDouble())
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-25 12:00:00'));
check(($k44['ok'] ?? null) === false && ($k44['reason'] ?? '') === 'noDoor' && ($k44['date'] ?? null) === '2026-12-25',
    'K44: the 25th with an empty plan answers noDoor with date');
$k44Source = (string) file_get_contents($src . '/Service/CalendarService.php');
$k44OpenAt = strpos($k44Source, 'public function open(');
$k44DocStart = $k44OpenAt === false ? false : strrpos(substr($k44Source, 0, $k44OpenAt), '/**');
$k44Docblock = $k44DocStart === false ? '' : substr($k44Source, $k44DocStart, $k44OpenAt - $k44DocStart);
check(str_contains($k44Docblock, 'noDoor even when the plan is not configured'),
    'K44: the open() docblock promises noDoor even when the plan is not configured');
check(str_contains($k44Docblock, 'the plan is not usable on a day that could carry a door'),
    'K44: the open() docblock ties notConfigured with an unusable plan to a day that could carry a door');
$checks++;

// --- K45: the awarding truth table -------------------------------------------------------

check($flags()->awarding($channel) === true, 'K45: club on and awarding on answer true');
check($flags(['HollywoolEngage.config.awarding' => false])->awarding($channel) === false,
    'K45: club on and awarding off answer false');
check($flags(['HollywoolEngage.config.club' => false, 'HollywoolEngage.config.awarding' => true])->awarding($channel) === false,
    'K45: club off and awarding on answer false');
$checks++;

// --- K46: the awarding setting exists and gates every port call -------------------------

$k46Xml = simplexml_load_file($src . '/Resources/config/config.xml');
check($k46Xml !== false, 'K46: config.xml parses');
$k46Fields = [];
if ($k46Xml !== false) {
    foreach ($k46Xml->xpath('//input-field[@type="bool"]') ?: [] as $k46Field) {
        $k46Fields[(string) $k46Field->name] = strtolower((string) $k46Field->defaultValue);
    }
}
check(($k46Fields['awarding'] ?? null) === 'false', 'K46: config.xml carries the awarding bool flag with default false');
$k46Source = (string) file_get_contents($src . '/Service/CalendarService.php');
$k46DoorGuard = substr($k46Source, strpos($k46Source, 'function allowsDoorPrize('), strpos($k46Source, 'function promotionPrize(') - strpos($k46Source, 'function allowsDoorPrize('));
$k46Calls = 0;
$k46Offset = 0;
while (($k46Pos = strpos($k46Source, '->award(', $k46Offset)) !== false) {
    $k46Calls++;
    $k46Start = (int) strrpos(substr($k46Source, 0, $k46Pos), 'function ');
    $k46Next = strpos($k46Source, 'function ', $k46Pos);
    $k46Method = substr($k46Source, $k46Start, ($k46Next === false ? \strlen($k46Source) : (int) $k46Next) - $k46Start);
    check(str_contains($k46Method, 'awarding(')
        || (str_contains($k46Method, 'allowsDoorPrize(') && str_contains($k46DoorGuard, 'awarding(')), "K46: the port call at offset $k46Pos sits in a method that checks awarding()");
    $k46Offset = $k46Pos + 1;
}
check($k46Calls === 2, 'K46: the calendar calls the port for the door prize and the streak bonus');
$checks++;

// --- K47 (K29): calendar streak bonus is atomic with rating and retryable in state/UI

$k47Conn = new CalendarConnectionDouble();
$k47Conn->failRatingOnBonus = true;
$k47Logger = new CalendarLoggerDouble();
$k47Loyalty = new class($k47Conn) implements AwardPort {
    public function __construct(private readonly CalendarConnectionDouble $conn)
    {
    }

    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, \Shopware\Core\Framework\Context $context, array $payload = []): bool
    {
        $this->conn->loyaltyLedger[] = ['action' => $actionKey, 'points' => $points];

        return true;
    }
};
$k47Cfg = $flags([
    'HollywoolEngage.config.calendarDoors' => '7:points:5',
    'HollywoolEngage.config.calendarPrizes' => true,
    'HollywoolEngage.config.calendarStreakBonusEvery' => 1,
    'HollywoolEngage.config.calendarStreakBonusPoints' => 10,
    'HollywoolEngage.config.timeZone' => 'UTC',
]);
$k47Moment = $now('2026-12-07 12:00:00');
$k47Ledger = new PointsLedger($k47Loyalty, $k47Conn, $k47Cfg, static fn (): \DateTimeImmutable => $k47Moment);
$k47Service = $service($k47Cfg, $k47Ledger, $k47Conn, null, $k47Logger);
$k47First = $k47Service->open($customer, $channel, new \Shopware\Core\Framework\Context(), $k47Moment);
$k47LoyaltyTotal = array_sum(array_column($k47Conn->loyaltyLedger, 'points'));
$k47RatingTotal = array_sum($k47Conn->pointsDay);
check(($k47First['ok'] ?? null) === true
    && ($k47First['bonus'] ?? null) === ['points' => 0, 'issued' => false]
    && ($k47First['bonusPending'] ?? null) === true
    && $k47LoyaltyTotal === 5
    && $k47RatingTotal === 5,
    'K47: failed bonus rating write leaves loyalty=5, rating=5 and bonusPending=true');
$k47StateBefore = $k47Service->state($customer, $channel, $k47Moment);
check(($k47StateBefore['claimPoints'] ?? null) === 10, 'K47: retry preview uses the bonus value (10), not the door value (5)');
$checks++;
$k47DoorBefore = null;
foreach ($k47StateBefore['doors'] as $k47Door) {
    if ($k47Door['day'] === 7) {
        $k47DoorBefore = $k47Door;
    }
}
check(($k47DoorBefore['status'] ?? '') === 'opened' && ($k47DoorBefore['bonusPending'] ?? null) === true,
    'K47: state() exposes bonusPending=true on opened today door');

$k47Conn->failRatingOnBonus = false;
$k47Retry = $k47Service->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 13:00:00'));
$k47LoyaltyAfter = array_sum(array_column($k47Conn->loyaltyLedger, 'points'));
$k47RatingAfter = array_sum($k47Conn->pointsDay);
check(($k47Retry['ok'] ?? null) === true
    && ($k47Retry['bonus'] ?? null) === ['points' => 10, 'issued' => true]
    && ($k47Retry['bonusPending'] ?? null) === false
    && $k47LoyaltyAfter === 15
    && $k47RatingAfter === 15,
    'K47: repeat open() after recovery yields loyalty=15, rating=15 and bonus issued');
$k47StateAfter = $k47Service->state($customer, $channel, $now('2026-12-07 13:00:00'));
$k47DoorAfter = null;
foreach ($k47StateAfter['doors'] as $k47Door) {
    if ($k47Door['day'] === 7) {
        $k47DoorAfter = $k47Door;
    }
}
check(($k47DoorAfter['bonusPending'] ?? null) === false,
    'K47: state() clears bonusPending after bonus is issued');
$k47ClubTwig = (string) file_get_contents($src . '/Resources/views/storefront/page/account/club/index.html.twig');
check(str_contains($k47ClubTwig, 'doorRetryBonus')
    && str_contains($k47ClubTwig, 'data-bonus-pending="1"')
    && str_contains($k47ClubTwig, 'and not doorRetryBonus %}disabled{% endif %}'),
    'K47: club template keeps opened door enabled while doorRetryBonus is true');
$checks++;

// --- K31 (S-INT5): pending bonus stays retryable even after today leaves the plan ----

$k31PlanPort = new CalendarPortDouble();
$k31PlanPort->answer = false;
$k31PlanConn = new CalendarConnectionDouble();
$k31PlanCfgBefore = $flags([
    'HollywoolEngage.config.calendarDoors' => '7:none',
    'HollywoolEngage.config.calendarStreakBonusEvery' => 1,
    'HollywoolEngage.config.calendarStreakBonusPoints' => 10,
    'HollywoolEngage.config.timeZone' => 'UTC',
]);
$k31PlanOpen = $service($k31PlanCfgBefore, $k31PlanPort, $k31PlanConn)
    ->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:00:00'));
check(($k31PlanOpen['ok'] ?? null) === true && ($k31PlanOpen['bonusPending'] ?? null) === true,
    'K31: initial open on plan 7:none with port refusal yields bonusPending true');

$k31PlanPort->answer = true;
$k31PlanPort->calls = [];
$k31PlanCfgAfter = $flags([
    'HollywoolEngage.config.calendarDoors' => '8:none',
    'HollywoolEngage.config.calendarStreakBonusEvery' => 1,
    'HollywoolEngage.config.calendarStreakBonusPoints' => 10,
    'HollywoolEngage.config.timeZone' => 'UTC',
]);
$k31PlanAfterSvc = $service($k31PlanCfgAfter, $k31PlanPort, $k31PlanConn);
$k31PlanState = $k31PlanAfterSvc->state($customer, $channel, $now('2026-12-07 12:05:00'));
$k31Day7 = null;
foreach ($k31PlanState['doors'] as $k31Door) {
    if ($k31Door['day'] === 7) {
        $k31Day7 = $k31Door;
    }
}
check(($k31Day7['status'] ?? '') === 'opened' && ($k31Day7['bonusPending'] ?? null) === true,
    'K31: state() keeps day 7 opened with bonusPending true after day 7 leaves the plan');
$k31PlanRetry = $k31PlanAfterSvc->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:10:00'));
check(($k31PlanRetry['ok'] ?? null) === true
    && ($k31PlanRetry['bonus'] ?? null) === ['points' => 10, 'issued' => true]
    && ($k31PlanRetry['bonusPending'] ?? null) === false
    && \count($k31PlanPort->calls) === 1,
    'K31: repeat open() after door left plan issues the streak bonus once');
$k31PlanSecond = $k31PlanAfterSvc->open($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2026-12-07 12:15:00'));
check(($k31PlanSecond['ok'] ?? null) === true
    && ($k31PlanSecond['bonusPending'] ?? null) === false
    && \count($k31PlanPort->calls) === 1,
    'K31: second repeat open() does not issue the streak bonus again');
$checks++;

report($checks);
