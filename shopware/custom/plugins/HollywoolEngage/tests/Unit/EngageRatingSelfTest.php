<?php declare(strict_types=1);

/**
 * Engage weekly rating self-test (order S12): PointsLedger decorator, RatingService
 * (ISO week bounds, aggregation, competition ranking, anonymization, flags),
 * RatingController (route attributes, 404 gates, 200 render), Twig function,
 * templates, CSS, snippets, config.xml, migration and DI wiring on stubs.
 *
 * N1. week(): Wednesday, Sunday 23:59:59, Monday 00:00:00, year boundary
 *     (Dec 29 and Jan 2), store time zone around UTC midnight.
 * N2. PointsLedger: inner true writes daily row in store time zone and sums same day;
 *     different day stays separate; inner false writes nothing; inner exception
 *     propagates and writes nothing; zero points writes nothing.
 * N3. state(): descending points, hex tie-break, competition ranks (1, 1, 3), top
 *     sliced by ratingTop, me inside and outside top, me null without points, total.
 * N4. Anonymization: Anna Koval -> А.К., empty names -> К, missing customer -> К.
 * N5. Disabled rating flag, disabled club flag and empty/guest customer -> enabled false.
 * N6. RatingController & templates: 404 on flag off / club off / guest / null; 200
 *     for member with rating table; club template block, link and single CSS link;
 *     hw_engage_rating Twig function.
 * N7. Snippets, config.xml, migration and services.xml wiring.
 * R21. EngageTwigExtension implements ExtensionInterface and carries twig.extension tag.
 * R22. anonymize() masks 0/1-letter parts as К. while keeping >=2-letter initials.
 * R23. anonymize() counts only base Unicode letters (Ll/Lu/Lt/Lo) and skips leading non-letters.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageRatingSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\PointsLedger;
use Hollywool\Engage\Award\PromotionPrizeIssuer;
use Hollywool\Engage\Migration\Migration1793006000EngageRating;
use Hollywool\Engage\Service\CalendarService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Service\RatingService;
use Hollywool\Engage\Service\TaskCatalog;
use Hollywool\Engage\Service\TaskService;
use Hollywool\Engage\Storefront\Controller\RatingController;
use Hollywool\Engage\Storefront\Twig\EngageTwigExtension;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Page\GenericPage;
use Shopware\Storefront\Page\GenericPageLoader;
use Shopware\Storefront\Page\MetaInformation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

ini_set('display_errors', 'stderr');

require __DIR__ . '/FrameworkStubs.php';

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
    'Award/AwardPort.php',
    'Award/TimedAwardPort.php',
    'Award/RefusingAwardPort.php',
    'Award/PointsLedger.php',
    'Award/PromotionPrizeIssuer.php',
    'Service/EngageConfig.php',
    'Service/ProfileStore.php',
    'Service/CalendarService.php',
    'Service/TaskCatalog.php',
    'Service/TaskClaimRefused.php',
    'Service/TaskService.php',
    'Service/RatingService.php',
    'Migration/Migration1793006000EngageRating.php',
    'Storefront/Controller/RatingController.php',
    'Storefront/Twig/EngageTwigExtension.php',
] as $file) {
    require $src . '/' . $file;
}

$checks = 0;

// --- Doubles -------------------------------------------------------------------------

final class RatingConfigDouble extends SystemConfigService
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

final class RatingPortDouble implements AwardPort
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];
    public bool $answer = true;
    public ?\Throwable $thrown = null;

    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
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

final class RatingConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array{customer_id: string, sales_channel_id: string, day_date: string, points: int, created_at: string, updated_at: ?string}> */
    public array $rows = [];

    public function __construct()
    {
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        $this->statements[] = [$sql, $params];
        if (str_contains($sql, 'INSERT INTO `engage_points_day`') && str_contains($sql, 'ON DUPLICATE KEY UPDATE')) {
            $customerBytes = (string) ($params['c'] ?? '');
            $hasChannel = str_contains($sql, '`sales_channel_id`') && isset($params['s']);
            $channelBytes = $hasChannel ? (string) $params['s'] : '';
            $day = (string) ($params['d'] ?? '');
            $points = (int) ($params['p'] ?? 0);
            $stamp = (string) ($params['n'] ?? '');
            $key = $customerBytes . '|' . $channelBytes . '|' . $day;
            if (isset($this->rows[$key])) {
                $this->rows[$key]['points'] += $points;
                $this->rows[$key]['updated_at'] = $stamp;
            } else {
                $this->rows[$key] = [
                    'customer_id' => $customerBytes,
                    'sales_channel_id' => $channelBytes,
                    'day_date' => $day,
                    'points' => $points,
                    'created_at' => $stamp,
                    'updated_at' => null,
                ];
            }

            return 1;
        }

        return 0;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        if (!str_contains($query, 'FROM `engage_points_day`')) {
            return [];
        }
        $from = (string) ($params['from'] ?? '');
        $to = (string) ($params['to'] ?? '');
        $filterChannel = str_contains($query, '`sales_channel_id` = :channel') && isset($params['channel']);
        $channelBytes = $filterChannel ? (string) $params['channel'] : '';
        $sums = [];
        foreach ($this->rows as $row) {
            if ($filterChannel && $row['sales_channel_id'] !== $channelBytes) {
                continue;
            }
            if ($row['day_date'] >= $from && $row['day_date'] <= $to) {
                $c = $row['customer_id'];
                $sums[$c] = ($sums[$c] ?? 0) + $row['points'];
            }
        }
        $out = [];
        foreach ($sums as $customerBytes => $total) {
            if ($total > 0) {
                $out[] = ['customer_id' => $customerBytes, 'total_points' => $total];
            }
        }
        usort($out, static function (array $a, array $b): int {
            return $b['total_points'] <=> $a['total_points']
                ?: strcmp(bin2hex($a['customer_id']), bin2hex($b['customer_id']));
        });

        return $out;
    }

    public function seed(string $customerHex, string $dayDate, int $points, ?string $channelHex = null): void
    {
        $bytes = Uuid::fromHexToBytes($customerHex);
        $channelBytes = Uuid::fromHexToBytes($channelHex ?? str_repeat('a', 32));
        $key = $bytes . '|' . $channelBytes . '|' . $dayDate;
        $this->rows[$key] = [
            'customer_id' => $bytes,
            'sales_channel_id' => $channelBytes,
            'day_date' => $dayDate,
            'points' => $points,
            'created_at' => '2026-12-21 12:00:00.000',
            'updated_at' => null,
        ];
    }
}

final class RatingCustomerEntityDouble
{
    public function __construct(
        private readonly string $id,
        private readonly string $firstName,
        private readonly string $lastName,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }
}

final class RatingCustomerRepositoryDouble extends EntityRepository
{
    /** @var list<list<string>> */
    public array $requestedIdLists = [];

    /** @param array<string, array{0: string, 1: string}> $namesByHex */
    public function __construct(private readonly array $namesByHex = [])
    {
    }

    public function search(Criteria $criteria, Context $context): EntitySearchResult
    {
        $ids = $criteria->getIds();
        $this->requestedIdLists[] = $ids;
        $entities = [];
        foreach ($ids as $hex) {
            $norm = strtolower($hex);
            if (isset($this->namesByHex[$norm])) {
                [$first, $last] = $this->namesByHex[$norm];
                $entities[] = new RatingCustomerEntityDouble($norm, $first, $last);
            }
        }

        return new EntitySearchResult($entities);
    }
}

final class RatingMemberDouble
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

// --- Helpers -------------------------------------------------------------------------

$channel = str_repeat('a', 32);
$flags = static function (array $overrides = []) use ($channel): EngageConfig {
    $values = array_merge([
        'HollywoolEngage.config.club' => true,
        'HollywoolEngage.config.rating' => true,
        'HollywoolEngage.config.ratingTop' => 10,
        'HollywoolEngage.config.timeZone' => 'Europe/Berlin',
    ], $overrides);

    return new EngageConfig(new RatingConfigDouble([$channel => $values]));
};

$utc = static fn (string $ts): \DateTimeImmutable => new \DateTimeImmutable($ts, new \DateTimeZone('UTC'));
$berlin = static fn (string $ts): \DateTimeImmutable => new \DateTimeImmutable($ts, new \DateTimeZone('Europe/Berlin'));

// --- N1: week() ----------------------------------------------------------------------

$ratingService = new RatingService($flags(), new RatingConnectionDouble(), new RatingCustomerRepositoryDouble());

// Ordinary Wednesday: 2026-12-23 -> 2026-12-21..2026-12-27.
check($ratingService->week($berlin('2026-12-23 14:15:00'), $channel) === [
    'from' => '2026-12-21',
    'to' => '2026-12-27',
], 'N1: Wednesday gives Monday..Sunday of that week');
$checks++;

// Sunday 23:59:59 in store timezone is still the same week; Monday 00:00:00 is next week.
check($ratingService->week($berlin('2026-12-27 23:59:59'), $channel) === [
    'from' => '2026-12-21',
    'to' => '2026-12-27',
], 'N1: Sunday 23:59:59 stays in the same ISO week');
check($ratingService->week($berlin('2026-12-28 00:00:00'), $channel) === [
    'from' => '2026-12-28',
    'to' => '2027-01-03',
], 'N1: Monday 00:00:00 starts the next ISO week');
$checks++;

// Year boundary week: 2026-12-29 and 2027-01-02 share 2026-12-28..2027-01-03;
// 2025-12-29 and 2026-01-02 share 2025-12-29..2026-01-04.
check($ratingService->week($berlin('2026-12-29 10:00:00'), $channel) === [
    'from' => '2026-12-28',
    'to' => '2027-01-03',
], 'N1: Dec 29 2026 stays in the year-boundary week');
check($ratingService->week($berlin('2027-01-02 10:00:00'), $channel) === [
    'from' => '2026-12-28',
    'to' => '2027-01-03',
], 'N1: Jan 2 2027 shares the year-boundary week');
check($ratingService->week($berlin('2025-12-29 10:00:00'), $channel) === [
    'from' => '2025-12-29',
    'to' => '2026-01-04',
], 'N1: Dec 29 2025 starts ISO week 1 of 2026');
check($ratingService->week($berlin('2026-01-02 10:00:00'), $channel) === [
    'from' => '2025-12-29',
    'to' => '2026-01-04',
], 'N1: Jan 2 2026 stays in ISO week 1 of 2026');
$checks++;

// Timezone respected around UTC midnight: 2026-12-20 23:30:00 UTC is Sunday in UTC,
// but Monday 2026-12-21 00:30:00 in Europe/Berlin.
$utcService = new RatingService($flags(['HollywoolEngage.config.timeZone' => 'UTC']), new RatingConnectionDouble(), new RatingCustomerRepositoryDouble());
check($ratingService->week($utc('2026-12-20 23:30:00'), $channel) === [
    'from' => '2026-12-21',
    'to' => '2026-12-27',
], 'N1: 23:30 UTC on Sunday belongs to next week in Europe/Berlin');
check($utcService->week($utc('2026-12-20 23:30:00'), $channel) === [
    'from' => '2026-12-14',
    'to' => '2026-12-20',
], 'N1: 23:30 UTC on Sunday stays in the ending week in UTC');
$checks++;

// --- N2: PointsLedger ----------------------------------------------------------------

$customer1 = '10' . str_repeat('0', 30);
$customer1Bytes = Uuid::fromHexToBytes($customer1);
$ledgerConnection = new RatingConnectionDouble();
$innerPort = new RatingPortDouble();
$clockMoment = $utc('2026-12-20 23:30:00'); // 2026-12-21 in Europe/Berlin
$ledger = new PointsLedger($innerPort, $ledgerConnection, $flags(), static function () use (&$clockMoment): \DateTimeImmutable {
    return $clockMoment;
});

$ctx = Context::createDefaultContext();
check($ledger->award($customer1, 'task_complete', 'ref-1', 15, $channel, $ctx, ['k' => 'v']) === true,
    'N2: inner true returns true');
check(\count($innerPort->calls) === 1 && ($innerPort->calls[0]['payload'] ?? []) === ['k' => 'v'],
    'N2: inner port receives full arguments and payload');
$channelBytes = Uuid::fromHexToBytes($channel);
check(\count($ledgerConnection->rows) === 1
    && ($ledgerConnection->rows[$customer1Bytes . '|' . $channelBytes . '|2026-12-21']['points'] ?? 0) === 15,
    'N2: accepted award writes one row with store timezone day 2026-12-21 and 15 points');
$checks++;

// Second award on the same store day sums points on that day row.
$clockMoment = $utc('2026-12-21 12:00:00'); // still 2026-12-21 in Europe/Berlin
check($ledger->award($customer1, 'game_finish', 'ref-2', 10, $channel, $ctx) === true,
    'N2: second award returns true');
check(\count($ledgerConnection->rows) === 1
    && ($ledgerConnection->rows[$customer1Bytes . '|' . $channelBytes . '|2026-12-21']['points'] ?? 0) === 25,
    'N2: second award on same day sums to 25');
$checks++;

// Award on a different day creates a separate day row rather than collapsing across days.
$clockMoment = $utc('2026-12-22 10:00:00');
check($ledger->award($customer1, 'game_finish', 'ref-3', 5, $channel, $ctx) === true,
    'N2: award on next day returns true');
check(\count($ledgerConnection->rows) === 2
    && ($ledgerConnection->rows[$customer1Bytes . '|' . $channelBytes . '|2026-12-21']['points'] ?? 0) === 25
    && ($ledgerConnection->rows[$customer1Bytes . '|' . $channelBytes . '|2026-12-22']['points'] ?? 0) === 5,
    'N2: different day keeps its own row without summing across days');
$checks++;

// Inner port returns false: returns false, writes nothing.
$innerPort->answer = false;
$clockMoment = $utc('2026-12-23 10:00:00');
check($ledger->award($customer1, 'task_complete', 'ref-4', 20, $channel, $ctx) === false,
    'N2: inner false returns false');
check(\count($ledgerConnection->rows) === 2, 'N2: inner false writes no ledger row');
$checks++;

// Inner port throws: exception propagates, writes nothing.
$innerPort->answer = true;
$innerPort->thrown = new \RuntimeException('journal down');
$threw = false;
try {
    $ledger->award($customer1, 'task_complete', 'ref-5', 20, $channel, $ctx);
} catch (\RuntimeException $e) {
    $threw = $e->getMessage() === 'journal down';
}
check($threw, 'N2: inner exception propagates as-is');
check(\count($ledgerConnection->rows) === 2, 'N2: inner exception writes no ledger row');
$checks++;

// Zero points even when inner port returns true: returns true, writes nothing.
$innerPort->thrown = null;
$innerPort->answer = true;
check($ledger->award($customer1, 'task_complete', 'ref-6', 0, $channel, $ctx) === true,
    'N2: zero points returns inner result');
check(\count($ledgerConnection->rows) === 2, 'N2: zero points writes no ledger row');
$checks++;

// --- N3 & N4: state() ordering, competition ranks, top, me, total, anonymization ------

$cA = 'aa' . str_repeat('0', 30);
$cB = 'bb' . str_repeat('0', 30);
$cC = 'cc' . str_repeat('0', 30);
$cD = 'dd' . str_repeat('0', 30);
$cZero = 'ee' . str_repeat('0', 30);
$cPrevWeek = 'ff' . str_repeat('0', 30);

$conn = new RatingConnectionDouble();
// Week 2026-12-21..2026-12-27:
// cB and cA tie at 100 pts (cA sorts before cB by hex asc); both rank 1.
// cC has 80 pts across two days -> rank 3 (skips 2).
// cD has 40 pts -> rank 4 (outside top 3).
// cZero has 0 pts -> excluded.
// cPrevWeek has 500 pts on 2026-12-20 (previous week) -> excluded.
$conn->seed($cB, '2026-12-21', 100);
$conn->seed($cA, '2026-12-22', 100);
$conn->seed($cC, '2026-12-21', 50);
$conn->seed($cC, '2026-12-24', 30);
$conn->seed($cD, '2026-12-25', 40);
$conn->seed($cZero, '2026-12-23', 0);
$conn->seed($cPrevWeek, '2026-12-20', 500);

$repo = new RatingCustomerRepositoryDouble([
    $cA => ['Анна', 'Коваль'],
    $cB => ['', ''],
    $cC => ['Мария', 'Иванова'],
    // $cD intentionally absent from repository
]);
$service = new RatingService($flags(['HollywoolEngage.config.ratingTop' => 3]), $conn, $repo);
$moment = $berlin('2026-12-25 15:00:00');

// Member cC inside top 3.
$stateC = $service->state($cC, $channel, $moment);
check($stateC === [
    'enabled' => true,
    'from' => '2026-12-21',
    'to' => '2026-12-27',
    'top' => [
        ['rank' => 1, 'name' => 'А.К.', 'points' => 100, 'me' => false],
        ['rank' => 1, 'name' => 'К.К.', 'points' => 100, 'me' => false],
        ['rank' => 3, 'name' => 'М.И.', 'points' => 80, 'me' => true],
    ],
    'me' => ['rank' => 3, 'points' => 80],
    'total' => 4,
], 'N3/N4: state() orders ties by hex, uses 1,1,3 competition ranks, slices ratingTop=3, anonymizes names');
$checks++;

// Member cD outside top 3 still gets me and sees top 3 with me=false.
$stateD = $service->state($cD, $channel, $moment);
check($stateD['me'] === ['rank' => 4, 'points' => 40], 'N3: me is returned even when outside top');
check($stateD['total'] === 4, 'N3: total includes participants outside top');
check(array_column($stateD['top'], 'me') === [false, false, false], 'N3: top rows have me=false when viewer is outside top');
$checks++;

// Member cPrevWeek (no points this week) gets me=null, while top still loads.
$statePrev = $service->state($cPrevWeek, $channel, $moment);
check($statePrev['me'] === null && $statePrev['total'] === 4 && \count($statePrev['top']) === 3,
    'N3: member without points this week gets me null');
$checks++;

// Limit 50 returns all 4 and anonymizes missing customer cD as К.
$stateAll = $service->state($cD, $channel, $moment, 50);
check(\count($stateAll['top']) === 4 && ($stateAll['top'][3]['name'] ?? '') === 'К' && ($stateAll['top'][3]['me'] ?? false) === true,
    'N4: missing customer in repository anonymizes to К and appears in full list');
$checks++;

// Repository received hex IDs (not binary).
check($repo->requestedIdLists !== [] && $repo->requestedIdLists[0] === [$cA, $cB, $cC],
    'N4: customer.repository is queried with hex IDs of top slice');
$checks++;

// EngageConfig::ratingTop clamp: <3 clamps to 3 (for positive), >50 clamps to 50, <=0 defaults to 10.
check($flags(['HollywoolEngage.config.ratingTop' => 1])->ratingTop($channel) === 3, 'N3: ratingTop below 3 clamps to 3');
check($flags(['HollywoolEngage.config.ratingTop' => 120])->ratingTop($channel) === 50, 'N3: ratingTop above 50 clamps to 50');
check($flags(['HollywoolEngage.config.ratingTop' => 0])->ratingTop($channel) === 10, 'N3: ratingTop 0 defaults to 10');
$checks++;

// --- N5: Disabled flag and guest -----------------------------------------------------

$disabledExpected = [
    'enabled' => false,
    'from' => null,
    'to' => null,
    'top' => [],
    'me' => null,
    'total' => 0,
];
$offRating = new RatingService($flags(['HollywoolEngage.config.rating' => false]), $conn, $repo);
check($offRating->state($cA, $channel, $moment) === $disabledExpected, 'N5: rating flag off returns disabled shape');
$offClub = new RatingService($flags(['HollywoolEngage.config.club' => false]), $conn, $repo);
check($offClub->state($cA, $channel, $moment) === $disabledExpected, 'N5: club flag off returns disabled shape');
check($service->state(null, $channel, $moment) === $disabledExpected, 'N5: null customer returns disabled shape');
check($service->state('', $channel, $moment) === $disabledExpected, 'N5: empty customer returns disabled shape');
$checks++;

// --- N6: RatingController, templates and Twig function -------------------------------

$rcRef = new \ReflectionClass(RatingController::class);
$rcClassAttrs = $rcRef->getAttributes(Route::class)[0]->getArguments();
check(($rcClassAttrs['defaults'][PlatformRequest::ATTRIBUTE_ROUTE_SCOPE] ?? null) === ['storefront']
    && ($rcClassAttrs['defaults']['_loginRequired'] ?? null) === true
    && ($rcClassAttrs['defaults'][PlatformRequest::ATTRIBUTE_NO_STORE] ?? null) === true,
    'N6: RatingController class route defaults require login, storefront scope, no-store');
$rcMethodAttrs = $rcRef->getMethod('rating')->getAttributes(Route::class)[0]->getArguments();
check(($rcMethodAttrs['path'] ?? '') === '/account/club/rating'
    && ($rcMethodAttrs['name'] ?? '') === 'frontend.hollywool.engage.rating'
    && ($rcMethodAttrs['methods'] ?? []) === ['GET'],
    'N6: RatingController route is GET /account/club/rating named frontend.hollywool.engage.rating');
$checks++;

$makeController = static function (EngageConfig $cfg) use ($conn, $repo): array {
    $page = new GenericPage();
    $page->metaInformation = new MetaInformation();
    $loader = new GenericPageLoader($page);
    $controller = new RatingController($loader, $cfg, new RatingService($cfg, $conn, $repo));

    return [$controller, $page];
};

// Rating off -> 404.
[$ctrlOff] = $makeController($flags(['HollywoolEngage.config.rating' => false]));
try {
    $ctrlOff->rating(new Request(), new SalesChannelContext($channel, new RatingMemberDouble($cA, false)));
    check(false, 'N6: rating flag off must throw NotFoundHttpException');
} catch (NotFoundHttpException) {
    check(true, '');
}
$checks++;

// Club off -> 404.
[$ctrlClubOff] = $makeController($flags(['HollywoolEngage.config.club' => false]));
try {
    $ctrlClubOff->rating(new Request(), new SalesChannelContext($channel, new RatingMemberDouble($cA, false)));
    check(false, 'N6: club flag off must throw NotFoundHttpException');
} catch (NotFoundHttpException) {
    check(true, '');
}
$checks++;

// Guest and null customer -> 404.
foreach ([new RatingMemberDouble($cA, true), null] as $badCustomer) {
    [$ctrlOn] = $makeController($flags());
    try {
        $ctrlOn->rating(new Request(), new SalesChannelContext($channel, $badCustomer));
        check(false, 'N6: guest or null customer must throw NotFoundHttpException');
    } catch (NotFoundHttpException) {
        check(true, '');
    }
}
$checks++;

// Logged-in member with flag on -> 200, noindex, renders rating template with 50-limit state.
$liveConn = new RatingConnectionDouble();
$liveDay = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
$liveConn->seed($cA, $liveDay, 100);
$liveConn->seed($cB, $liveDay, 90);
$liveConn->seed($cC, $liveDay, 80);
$liveConn->seed($cD, $liveDay, 40);
$livePage = new GenericPage();
$livePage->metaInformation = new MetaInformation();
$liveCfg = $flags(['HollywoolEngage.config.ratingTop' => 3]);
$ctrlOk = new RatingController(new GenericPageLoader($livePage), $liveCfg, new RatingService($liveCfg, $liveConn, $repo));
$resp = $ctrlOk->rating(new Request(), new SalesChannelContext($channel, new RatingMemberDouble($cD, false)));
check($resp->status === 200, 'N6: member with rating flag on gets 200');
check($livePage->metaInformation->robots === 'noindex,nofollow', 'N6: rating page sets noindex,nofollow');
check(\count($ctrlOk->rendered) === 1
    && $ctrlOk->rendered[0]['template'] === '@HollywoolEngage/storefront/page/account/club/rating.html.twig'
    && \count($ctrlOk->rendered[0]['parameters']['rating']['top'] ?? []) === 4,
    'N6: rating page renders rating template with up to 50 places');
$checks++;

// Templates check.
$ratingTwig = (string) file_get_contents($src . '/Resources/views/storefront/page/account/club/rating.html.twig');
check(str_contains($ratingTwig, '<table')
    && str_contains($ratingTwig, 'frontend.hollywool.engage.club')
    && str_contains($ratingTwig, 'hollywool-engage-rating.css')
    && !str_contains($ratingTwig, 'hollywool-engage.js'),
    'N6: rating template has a table, back link, CSS link and no club JS bundle');
$clubTwig = (string) file_get_contents($src . '/Resources/views/storefront/page/account/club/index.html.twig');
check(str_contains($clubTwig, '{% block engage_club_rating %}')
    && str_contains($clubTwig, 'hw_engage_rating(context)')
    && str_contains($clubTwig, 'frontend.hollywool.engage.rating')
    && substr_count($clubTwig, 'hollywool-engage-rating.css') === 1,
    'N6: club template includes rating block, link to rating page and CSS once');
$checks++;

// Twig extension hw_engage_rating function.
$cfgForTwig = $flags();
$ext = new EngageTwigExtension(
    $cfgForTwig,
    new CalendarService(
        $cfgForTwig,
        new RatingPortDouble(),
        new \Doctrine\DBAL\Connection(),
        new PromotionPrizeIssuer(new EntityRepository()),
    ),
    new TaskService(
        $cfgForTwig,
        new TaskCatalog($cfgForTwig),
        new ProfileStore(new \Doctrine\DBAL\Connection()),
        new RatingPortDouble(),
        new \Doctrine\DBAL\Connection(),
        new class implements \Symfony\Contracts\Translation\TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }
        },
    ),
    null,
    null,
    $service,
);
$twigFns = [];
foreach ($ext->getFunctions() as $fn) {
    $twigFns[$fn->name] = $fn->callable;
}
$twigMember = ($twigFns['hw_engage_rating'])(new SalesChannelContext($channel, new RatingMemberDouble($cA, false)));
$twigGuest = ($twigFns['hw_engage_rating'])(new SalesChannelContext($channel, new RatingMemberDouble($cA, true)));
check(($twigMember['enabled'] ?? false) === true && ($twigGuest['enabled'] ?? true) === false,
    'N6: hw_engage_rating answers enabled true for member and false for guest');
$checks++;

// --- N7: Snippets, config.xml, migration and services.xml ----------------------------

$ratingKeys = ['title', 'intro', 'week', 'points', 'me', 'noPoints', 'empty', 'you', 'pageTitle', 'back'];
$enRating = null;
foreach (['en-GB', 'de-DE', 'fr-FR', 'ru-RU'] as $locale) {
    $data = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $locale . '.json'), true);
    $section = $data['hollywool']['engage']['rating'] ?? null;
    check(is_array($section), "N7: rating snippet namespace missing for $locale");
    foreach ($ratingKeys as $key) {
        check(is_string($section[$key] ?? null) && trim($section[$key]) !== '',
            "N7: snippet hollywool.engage.rating.$key missing or empty in $locale");
    }
    if ($locale === 'en-GB') {
        $enRating = $section;
    } else {
        check($section !== $enRating, "N7: $locale rating snippets must be translated");
    }
}
$checks++;

$configXml = simplexml_load_file($src . '/Resources/config/config.xml');
$ratingBool = $configXml->xpath('//input-field[@type="bool"][name="rating"]');
$ratingTopInt = $configXml->xpath('//input-field[@type="int"][name="ratingTop"]');
check(\count($ratingBool) === 1 && strtolower((string) $ratingBool[0]->defaultValue) === 'false',
    'N7: config.xml holds rating bool with default false');
check(\count($ratingTopInt) === 1 && (int) $ratingTopInt[0]->defaultValue === 10,
    'N7: config.xml holds ratingTop int with default 10');
$checks++;

$migration = new Migration1793006000EngageRating();
$migConn = new \Doctrine\DBAL\Connection();
$migration->update($migConn);
check($migration->getCreationTimestamp() === 1793006000, 'N7: migration timestamp is 1793006000');
check(\count($migConn->statements) === 1, 'N7: migration runs one CREATE TABLE statement');
$migSql = $migConn->statements[0][0];
check(str_contains($migSql, 'CREATE TABLE IF NOT EXISTS `engage_points_day`')
    && str_contains($migSql, '`customer_id` BINARY(16) NOT NULL')
    && str_contains($migSql, '`sales_channel_id` BINARY(16) NOT NULL')
    && str_contains($migSql, '`day_date` DATE NOT NULL')
    && str_contains($migSql, '`points` INT NOT NULL')
    && str_contains($migSql, 'PRIMARY KEY (`customer_id`, `sales_channel_id`, `day_date`)')
    && str_contains($migSql, 'REFERENCES `customer` (`id`) ON DELETE CASCADE'),
    'N7: migration creates engage_points_day with composite PK and customer FK cascade');
$migration->updateDestructive($migConn);
$checks++;

$servicesXml = (string) file_get_contents($src . '/Resources/config/services.xml');
check(preg_match('/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\PointsLedger">\s*<argument\s+key="\$inner"\s+type="service"\s+id="Hollywool\\\\Engage\\\\Award\\\\RefusingAwardPort"\s*\/>/s', $servicesXml) === 1
    && preg_match('/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\BudgetCapAwardPort">\s*<argument\s+key="\$inner"\s+type="service"\s+id="Hollywool\\\\Engage\\\\Award\\\\PointsLedger"\s*\/>/s', $servicesXml) === 1
    && preg_match('/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\DayStreakLedger">\s*<argument\s+key="\$inner"\s+type="service"\s+id="Hollywool\\\\Engage\\\\Award\\\\BudgetCapAwardPort"\s*\/>/s', $servicesXml) === 1
    && preg_match('/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\AwardPort"\s+alias="Hollywool\\\\Engage\\\\Award\\\\DayStreakLedger"\s*\/>/s', $servicesXml) === 1
    && str_contains($servicesXml, 'id="customer.repository"'),
    'N7: services.xml wires PointsLedger, BudgetCapAwardPort, DayStreakLedger, AwardPort alias and customer.repository');
$checks++;

// --- R21: Twig extension interface and service tag -----------------------------------

$twigExtCode = (string) file_get_contents($src . '/Storefront/Twig/EngageTwigExtension.php');
check(interface_exists(\Twig\Extension\ExtensionInterface::class)
    && (new \ReflectionClass(EngageTwigExtension::class))->implementsInterface(\Twig\Extension\ExtensionInterface::class)
    && preg_match('/\bclass\s+EngageTwigExtension\b[^{]*\bimplements\s+\\\\Twig\\\\Extension\\\\ExtensionInterface\b/', $twigExtCode) === 1,
    'R21: EngageTwigExtension implements Twig\Extension\ExtensionInterface');
$r21Xml = simplexml_load_string($servicesXml);
check($r21Xml !== false, 'R21: services.xml parses as XML');
if ($r21Xml !== false) {
    $r21Xml->registerXPathNamespace('di', 'http://symfony.com/schema/dic/services');
    check(\count($r21Xml->xpath('//di:service[@id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension"]/di:tag[@name="twig.extension"]')) === 1,
        'R21: services.xml carries one twig.extension tag on EngageTwigExtension');
}
$checks++;

// --- R22: anonymize() letter-count masking via state() -------------------------------

$r22Ids = [
    '11' . str_repeat('0', 30),
    '22' . str_repeat('0', 30),
    '33' . str_repeat('0', 30),
    '44' . str_repeat('0', 30),
    '55' . str_repeat('0', 30),
    '66' . str_repeat('0', 30),
    '77' . str_repeat('0', 30),
];
$r22Conn = new RatingConnectionDouble();
foreach ($r22Ids as $idx => $cid) {
    $r22Conn->seed($cid, '2026-12-22', 700 - $idx * 100);
}
$r22Repo = new RatingCustomerRepositoryDouble([
    $r22Ids[0] => ['伟', '王'],
    $r22Ids[1] => ['Al', 'Pacino'],
    $r22Ids[2] => ['王.', 'Li'],
    $r22Ids[3] => ['', 'Müller'],
    $r22Ids[4] => ['Müller', ''],
    $r22Ids[5] => ['', ''],
    // $r22Ids[6] intentionally absent -> null customer
]);
$r22Service = new RatingService($flags(), $r22Conn, $r22Repo);
$r22State = $r22Service->state($r22Ids[0], $channel, $moment, 10);
$r22Names = array_column($r22State['top'], 'name');
check($r22Names === ['К.К.', 'A.P.', 'К.L.', 'К.M.', 'M.К.', 'К.К.', 'К'],
    'R22: anonymize() masks empty/0/1-letter parts as К. while keeping missing customer К, got ' . json_encode($r22Names, JSON_UNESCAPED_UNICODE));
$checks++;

// --- R23: anonymize() base Unicode letters (Ll/Lu/Lt/Lo) and leading non-letters ---

$r23Ids = [
    'a1' . str_repeat('0', 30),
    'a2' . str_repeat('0', 30),
    'a3' . str_repeat('0', 30),
    'a4' . str_repeat('0', 30),
    'a5' . str_repeat('0', 30),
    'a6' . str_repeat('0', 30),
    'a7' . str_repeat('0', 30),
    'a8' . str_repeat('0', 30),
    'a9' . str_repeat('0', 30),
    'aa' . str_repeat('0', 30),
];
$r23Conn = new RatingConnectionDouble();
foreach ($r23Ids as $idx => $cid) {
    $r23Conn->seed($cid, '2026-12-22', 1000 - $idx * 100);
}
$r23Repo = new RatingCustomerRepositoryDouble([
    $r23Ids[0] => ['‘Alī', ''],
    $r23Ids[1] => ['Aʼ', ''],
    $r23Ids[2] => ['A.', ''],
    $r23Ids[3] => ['Al', ''],
    $r23Ids[4] => ['李', ''],
    $r23Ids[5] => ['Кира', ''],
    $r23Ids[6] => ['A1', ''],
    $r23Ids[7] => ["A\u{0301}", ''],
    $r23Ids[8] => ['李王', ''],
    $r23Ids[9] => ['ǅo', ''],
]);
$r23Service = new RatingService($flags(), $r23Conn, $r23Repo);
$r23State = $r23Service->state($r23Ids[0], $channel, $moment, 10);
$r23Names = array_column($r23State['top'], 'name');
check($r23Names === ['A.К.', 'К.К.', 'К.К.', 'A.К.', 'К.К.', 'К.К.', 'К.К.', 'К.К.', '李.К.', 'Ǆ.К.'],
    'R23: anonymize() counts base Unicode letters only and starts at first letter, got ' . json_encode($r23Names, JSON_UNESCAPED_UNICODE));
$checks++;

// --- R24: PointsLedger and RatingService keep sales channels separate (S-INT3) -------

$r24ChannelA = str_repeat('a', 32);
$r24ChannelB = str_repeat('b', 32);
$r24Customer = 'c1' . str_repeat('0', 30);
$r24Flags = new EngageConfig(new RatingConfigDouble([
    $r24ChannelA => ['HollywoolEngage.config.club' => true, 'HollywoolEngage.config.rating' => true, 'HollywoolEngage.config.ratingTop' => 10, 'HollywoolEngage.config.timeZone' => 'Europe/Berlin'],
    $r24ChannelB => ['HollywoolEngage.config.club' => true, 'HollywoolEngage.config.rating' => true, 'HollywoolEngage.config.ratingTop' => 10, 'HollywoolEngage.config.timeZone' => 'Europe/Berlin'],
]));
$r24Conn = new RatingConnectionDouble();
$r24Inner = new class implements AwardPort {
    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
    {
        return true;
    }
};
$r24Ledger = new PointsLedger($r24Inner, $r24Conn, $r24Flags, static fn (): \DateTimeImmutable => $moment);
$r24Ledger->award($r24Customer, 'task_complete', 'ref-a', 7, $r24ChannelA, Context::createDefaultContext());
$r24Ledger->award($r24Customer, 'task_complete', 'ref-b', 11, $r24ChannelB, Context::createDefaultContext());
$r24Service = new RatingService($r24Flags, $r24Conn, new RatingCustomerRepositoryDouble([$r24Customer => ['Anna', 'Koval']]));
$r24StateA = $r24Service->state($r24Customer, $r24ChannelA, $moment);
$r24StateB = $r24Service->state($r24Customer, $r24ChannelB, $moment);
check(\count($r24Conn->rows) === 2, 'R24: awarding in two channels stores two daily rows');
check(($r24StateA['me']['points'] ?? null) === 7 && ($r24StateB['me']['points'] ?? null) === 11,
    'R24: channel A shows 7 points and channel B shows 11 points separately');
$checks++;

report($checks);
