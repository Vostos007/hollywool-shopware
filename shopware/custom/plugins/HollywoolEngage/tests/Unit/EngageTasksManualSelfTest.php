<?php declare(strict_types=1);

/**
 * Engage manual tasks self-test (order S3-D): the tasks with link, window and copy
 * buttons on stubs, no Shopware vendor needed. Framework classes come from
 * FrameworkStubs.php and CalendarStubs.php; the connection, the config store, the
 * award port, the translator and the channel context are this file's own doubles.
 *
 * D1. Parsing: a valid line gives a task with every field, edge spaces of the
 *     fields are trimmed.
 * D2. Invalid lines (an uppercase key, a catalog type key, an unknown button, a
 *     javascript: address, an http:// address, a space in the address, points 0,
 *     an empty en title, a ninth field) leave the plan unset; one bad line kills
 *     the whole set, it is not skipped.
 * D3. Two tasks with one key leave the plan unset.
 * D4. An empty field and a field of empty lines answer an empty list, no error.
 * D5. Catalog and state: the manual tasks follow the six types with button, value
 *     and title; the title follows the page language (de-DE gives de, fr gives fr,
 *     en-US gives en, an unknown language gives en, an empty de gives en).
 * D6. done: the first press writes the once row and answers recorded true; the
 *     second answers recorded false, the row stays single.
 * D7. done with an unknown key and with a catalog type key answers nothing and
 *     writes no row.
 * D8. Controller, called directly: a guest, switched off tasks, a foreign and a
 *     missing Origin answer 404, 404, 403, 403 and write no row; the route is POST
 *     done (in the shop _loginRequired on this JSON route makes the core answer
 *     HTTP 403 "Customer is not logged in." to a guest before the controller runs).
 * D9. After done the state card is claimable and the claim takes the points of the
 *     setting line (the port is called with the plan points, not tasksPointsCodeWord).
 * D10. The address https://shop.example/x and /account are taken, other schemes
 *      (mailto:, #anchor) are rejected.
 * D11. A copy value of 121 characters and a title of 121 characters leave the plan
 *      unset.
 * D12. The JavaScript builds no markup from strings: no innerHTML, the address is
 *      read from the data attribute, window.open takes it from the variable.
 * D13. Hygiene: src/ names no loyalty plugin, services.xml names no loyalty at all.
 * D14. record takes a manual key of the plan: it answers true and writes the row.
 * D15. A key outside the catalog and the plan throws in record and answers nothing
 *      in done, no row is written.
 * D16. A manual task with 0 points answers recorded false and writes no row.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageTasksManualSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\ManualTaskPlan;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Service\TaskCatalog;
use Hollywool\Engage\Service\TaskService;
use Hollywool\Engage\Storefront\Controller\TaskController;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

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
    'Service/EngageConfig.php',
    'Service/ManualTaskPlan.php',
    'Service/OriginGuard.php',
    'Service/ProfileStore.php',
    'Service/TaskCatalog.php',
    'Service/TaskClaimRefused.php',
    'Service/TaskService.php',
    'Storefront/Controller/TaskController.php',
] as $file) {
    require $src . '/' . $file;
}

$checks = 0;

// --- Doubles -------------------------------------------------------------------------

/** System config stand-in with the string and int reads the manual task settings need. */
final class ManualConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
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
final class ManualPortDouble implements AwardPort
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
        ];

        return $this->answer;
    }
}

/**
 * Connection double without a database: completion rows live in a map keyed by the
 * customer bytes, the task key and the reference. transactional() rolls the map
 * back when the closure throws. The completion UPDATE honours the pending condition.
 */
final class ManualConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];
    public array $txLog = [];

    public function __construct()
    {
    }

    public function transactional(\Closure $closure): mixed
    {
        $rows = $this->rows;
        try {
            $result = $closure($this);
            $this->txLog[] = 'commit';

            return $result;
        } catch (\Throwable $error) {
            $this->rows = $rows;
            $this->txLog[] = 'rollback';
            throw $error;
        }
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        if (str_starts_with($sql, 'INSERT IGNORE INTO `engage_task_completion`')) {
            $key = $params['c'] . '|' . $params['k'] . '|' . $params['r'];
            if (isset($this->rows[$key])) {
                return 0;
            }
            $this->rows[$key] = [
                'id' => $params['id'],
                'reward_status' => 'pending',
                'reward_key' => null,
                'claimed_at' => null,
                'completed_at' => (string) $params['n'],
            ];

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_task_completion`')) {
            $guarded = str_contains($sql, "`reward_status` = 'pending'");
            foreach ($this->rows as $key => $row) {
                if ($row['id'] !== $params['id']) {
                    continue;
                }
                if ($guarded && $row['reward_status'] !== 'pending') {
                    return 0;
                }
                $this->rows[$key]['reward_status'] = 'claimed';
                $this->rows[$key]['reward_key'] = (string) $params['rk'];
                $this->rows[$key]['claimed_at'] = (string) $params['n'];

                return 1;
            }

            return 0;
        }

        return 0;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'information_schema')) {
            return false;
        }
        if (str_contains($query, 'FROM `engage_task_completion`')) {
            foreach ($this->rows as $key => $row) {
                if (str_starts_with($key, $params['c'] . '|' . $params['k'] . '|')) {
                    return 1;
                }
            }
        }

        return false;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        return false;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        if (str_contains($query, 'COUNT(*)')) {
            $slots = [];
            foreach ($this->rows as $key => $row) {
                if (!str_starts_with($key, $params['c'] . '|')) {
                    continue;
                }
                $taskKey = explode('|', $key)[1];
                $slot = $taskKey . '|' . $row['reward_status'];
                $slots[$slot] = ($slots[$slot] ?? 0) + 1;
            }
            $out = [];
            foreach ($slots as $slot => $total) {
                [$taskKey, $status] = explode('|', $slot);
                $out[] = ['task_key' => $taskKey, 'reward_status' => $status, 'total' => $total];
            }

            return $out;
        }
        if (str_contains($query, 'FROM `engage_task_completion`')) {
            $guarded = str_contains($query, "`reward_status` = 'pending'");
            $out = [];
            foreach ($this->rows as $key => $row) {
                if (!str_starts_with($key, $params['c'] . '|' . $params['k'] . '|')) {
                    continue;
                }
                if ($guarded && $row['reward_status'] !== 'pending') {
                    continue;
                }
                $out[] = ['reference' => explode('|', $key)[2]] + $row;
            }
            usort($out, static fn (array $a, array $b): int => [$a['completed_at'], $a['id']] <=> [$b['completed_at'], $b['id']]);

            return $out;
        }

        return [];
    }
}

final class ManualCustomerDouble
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

final class ManualChannelContextDouble extends SalesChannelContext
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
 * Request double with just what OriginGuard, the controller and the task service
 * may touch: the host, the Origin header and the form bag.
 */
final class ManualRequestDouble extends \Symfony\Component\HttpFoundation\Request
{
    public $headers;
    public $request;

    public function __construct(private readonly string $host, private readonly ?string $origin, array $post = [])
    {
        $this->request = new class($post) {
            public function __construct(private readonly array $values)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->values[$key] ?? $default;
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

final class ManualTranslatorDouble implements \Symfony\Contracts\Translation\TranslatorInterface
{
    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        return '[t] ' . $id;
    }
}

/**
 * Catalog double for the switched off state of a manual task: the key stays in the
 * plan, so done() still accepts it, but its points answer 0. A plan line cannot
 * carry 0 points, the zero comes from here.
 */
final class ManualZeroPointsCatalogDouble extends TaskCatalog
{
    public function pointsOf(string $salesChannelId, string $taskKey): int
    {
        return $taskKey === 'sub_channel' ? 0 : parent::pointsOf($salesChannelId, $taskKey);
    }
}

// --- Helpers -------------------------------------------------------------------------

$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);

$flags = static function (array $overrides = []) use ($channel): EngageConfig {
    $values = array_merge([
        'HollywoolEngage.config.club' => true,
        'HollywoolEngage.config.tasks' => true,
        'HollywoolEngage.config.awarding' => true,
        'HollywoolEngage.config.tasksPointsOrderPaid' => 10,
        'HollywoolEngage.config.tasksPointsReview' => 5,
        'HollywoolEngage.config.tasksPointsNewsletter' => 5,
        'HollywoolEngage.config.tasksPointsBirthday' => 20,
        'HollywoolEngage.config.tasksPointsDailyVisit' => 2,
        // The word points sit deliberately apart from the plan points: a manual task
        // must take its points from its line, never from a type field.
        'HollywoolEngage.config.tasksPointsCodeWord' => 999,
        'HollywoolEngage.config.tasksCodeWord' => 'woolly',
        'HollywoolEngage.config.tasksCodeWordAttemptsPerDay' => 3,
        'HollywoolEngage.config.tasksManual' => '',
        'HollywoolEngage.config.timeZone' => 'UTC',
    ], $overrides);

    return new EngageConfig(new ManualConfigDouble([$channel => $values]));
};

/** A fresh service on a fresh connection, the plan injected like the container does. */
$build = static function (EngageConfig $config, ?ManualPortDouble $port = null, ?ManualConnectionDouble $connection = null, ?TaskCatalog $catalog = null): array {
    $port = $port ?? new ManualPortDouble();
    $connection = $connection ?? new ManualConnectionDouble();
    $plan = new ManualTaskPlan($config);
    $service = new TaskService(
        $config,
        $catalog ?? new TaskCatalog($config, $plan),
        new ProfileStore($connection),
        $port,
        $connection,
        new ManualTranslatorDouble(),
        $plan,
    );

    return [$service, $port, $connection];
};

/** The plan of one sales channel for a raw setting string. */
$planOf = static function (array $overrides = []) use ($flags, $channel): ManualTaskPlan {
    return new ManualTaskPlan($flags($overrides));
};

$now = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

$member = new ManualCustomerDouble($customer, false);
$doneRequest = static fn (string $key, string $host = 'shop.example', ?string $origin = 'https://shop.example'): ManualRequestDouble => new ManualRequestDouble($host, $origin, ['key' => $key]);

// --- D1: parsing, a valid line with edge spaces ---------------------------------------

$tasks = $planOf([
    'HollywoolEngage.config.tasksManual' => "  sub_channel | link | https://shop.example/channel | 15 |"
        . " Subscribe to the channel | Kanal abonnieren | S'abonner au canal | Podpisatsya na kanal  ",
])->tasks($channel);
check(\count($tasks) === 1, 'D1: a valid line gives one task');
$checks++;
check(($tasks[0] ?? []) === [
    'key' => 'sub_channel',
    'button' => 'link',
    'value' => 'https://shop.example/channel',
    'points' => 15,
    'titles' => [
        'en' => 'Subscribe to the channel',
        'de' => 'Kanal abonnieren',
        'fr' => "S'abonner au canal",
        'ru' => 'Podpisatsya na kanal',
    ],
], 'D1: the fields carry the trimmed values');
$checks++;

// --- D2: invalid lines leave the plan unset -------------------------------------------

$badLines = [
    'uppercase key' => 'Sub|link|https://shop.example/x|15|Title|De|Fr|Ru',
    'catalog type key' => 'codeword|link|https://shop.example/x|15|Title|De|Fr|Ru',
    'unknown button' => 'sub|push|https://shop.example/x|15|Title|De|Fr|Ru',
    'javascript scheme' => 'sub|link|javascript:alert(1)|15|Title|De|Fr|Ru',
    'http scheme' => 'sub|link|http://shop.example/x|15|Title|De|Fr|Ru',
    'space in the address' => 'sub|link|https://shop.example/x y|15|Title|De|Fr|Ru',
    'points 0' => 'sub|link|https://shop.example/x|0|Title|De|Fr|Ru',
    'empty en title' => 'sub|link|https://shop.example/x|15||De|Fr|Ru',
    'ninth field' => 'sub|link|https://shop.example/x|15|Title|De|Fr|Ru|Extra',
];
foreach ($badLines as $label => $line) {
    $tasks = $planOf(['HollywoolEngage.config.tasksManual' => $line])->tasks($channel);
    check($tasks === [], "D2: $label leaves the plan unset");
    $checks++;
}
$mixed = "sub|link|https://shop.example/x|15|Title|De|Fr|Ru\n" . $badLines['uppercase key'];
$tasks = $planOf(['HollywoolEngage.config.tasksManual' => $mixed])->tasks($channel);
check($tasks === [], 'D2: one bad line kills the whole set, it is not skipped');
$checks++;

// --- D3: a duplicate key --------------------------------------------------------------

$doubled = "sub|link|https://shop.example/x|15|Title|De|Fr|Ru\n"
    . "sub|copy|CODE15|15|Another|De|Fr|Ru";
$tasks = $planOf(['HollywoolEngage.config.tasksManual' => $doubled])->tasks($channel);
check($tasks === [], 'D3: two tasks with one key leave the plan unset');
$checks++;

// --- D4: an empty setting -------------------------------------------------------------

check($planOf(['HollywoolEngage.config.tasksManual' => ''])->tasks($channel) === [],
    'D4: an empty field answers an empty list');
$checks++;
check($planOf(['HollywoolEngage.config.tasksManual' => "\n  \n\n"])->tasks($channel) === [],
    'D4: a field of empty lines answers an empty list');
$checks++;
check($planOf(['HollywoolEngage.config.tasks' => false])->tasks($channel) === [],
    'D4: without the tasks flag the plan stays empty');
$checks++;

// --- D5: catalog and state ------------------------------------------------------------

$manualRaw = "sub_channel|link|https://shop.example/channel|15|Subscribe|Kanal abonnieren|S'abonner|Podpisatsya\n"
    . 'copy_promo|copy|WELCOME15|10|Copy the code|||' . "\n"
    . 'window_extra|window|https://shop.example/live|5|Watch the live|Live schauen|Voir le direct|Smotret direct';
$config = $flags(['HollywoolEngage.config.tasksManual' => $manualRaw]);
$plan = new ManualTaskPlan($config);
$catalog = new TaskCatalog($config, $plan);
$keys = array_map(static fn (array $entry): string => $entry['key'], $catalog->all($channel));
check($keys === ['order_paid', 'review', 'newsletter', 'birthday', 'daily_visit', 'codeword', 'sub_channel', 'copy_promo', 'window_extra'],
    'D5: the manual tasks follow the six types in their line order');
$checks++;
$entry = $catalog->all($channel)[6];
check(($entry['button'] ?? '') === 'link'
    && ($entry['value'] ?? '') === 'https://shop.example/channel'
    && ($entry['manual'] ?? false) === true
    && ($entry['points'] ?? 0) === 15,
    'D5: the manual catalog entry carries button, value, manual and points');
$checks++;
check($catalog->pointsOf($channel, 'sub_channel') === 15
    && $catalog->pointsOf($channel, 'window_extra') === 5
    && $catalog->pointsOf($channel, 'mystery') === 0,
    'D5: pointsOf answers the plan points for manual keys and 0 for an unknown one');
$checks++;

[$service] = $build($config);
$state = $service->state($customer, $channel, $now('2026-03-05 09:00:00'), 'de-DE');
$byKey = [];
foreach ($state['tasks'] as $card) {
    $byKey[$card['key']] = $card;
}
check(array_keys($byKey) === ['order_paid', 'review', 'newsletter', 'birthday', 'daily_visit', 'codeword', 'sub_channel', 'copy_promo', 'window_extra'],
    'D5: the state holds the six types and then the manual tasks');
$checks++;
check(($byKey['sub_channel']['button'] ?? '') === 'link'
    && ($byKey['sub_channel']['value'] ?? '') === 'https://shop.example/channel'
    && ($byKey['sub_channel']['status'] ?? '') === 'todo'
    && ($byKey['sub_channel']['title'] ?? '') === 'Kanal abonnieren',
    'D5: the manual card carries button, value and the de title for de-DE');
$checks++;
$stateFr = $build($config)[0]->state($customer, $channel, $now('2026-03-05 09:00:00'), 'fr');
$byKeyFr = [];
foreach ($stateFr['tasks'] as $card) {
    $byKeyFr[$card['key']] = $card;
}
check(($byKeyFr['sub_channel']['title'] ?? '') === "S'abonner", 'D5: fr gives the fr title');
$checks++;
$stateEn = $build($config)[0]->state($customer, $channel, $now('2026-03-05 09:00:00'), 'en-US');
$byKeyEn = [];
foreach ($stateEn['tasks'] as $card) {
    $byKeyEn[$card['key']] = $card;
}
check(($byKeyEn['sub_channel']['title'] ?? '') === 'Subscribe', 'D5: en-US gives the en title');
$checks++;
$stateUnknown = $build($config)[0]->state($customer, $channel, $now('2026-03-05 09:00:00'), 'es-ES');
$byKeyUnknown = [];
foreach ($stateUnknown['tasks'] as $card) {
    $byKeyUnknown[$card['key']] = $card;
}
check(($byKeyUnknown['sub_channel']['title'] ?? '') === 'Subscribe', 'D5: an unknown language gives the en title');
$checks++;
check(($byKey['copy_promo']['title'] ?? '') === 'Copy the code' && ($byKey['copy_promo']['button'] ?? '') === 'copy',
    'D5: an empty de gives the en title');
$checks++;
check(($byKey['window_extra']['value'] ?? '') === 'https://shop.example/live'
    && ($byKey['window_extra']['button'] ?? '') === 'window',
    'D5: the window card carries its own value');
$checks++;
check(!isset($byKey['sub_channel']['text']) && ($byKey['order_paid']['text'] ?? '') !== '',
    'D5: a manual card has no text, a catalog card keeps its text');
$checks++;

// --- D6: done writes once -------------------------------------------------------------

[$service, , $connection] = $build($flags(['HollywoolEngage.config.tasksManual' => $manualRaw]));
$first = $service->done($customer, 'sub_channel', $channel, $now('2026-03-05 09:00:00'));
check($first === ['ok' => true, 'recorded' => true], 'D6: the first press answers recorded true');
$checks++;
check(isset($connection->rows[hex2bin($customer) . '|sub_channel|once'])
    && $connection->rows[hex2bin($customer) . '|sub_channel|once']['reward_status'] === 'pending',
    'D6: the first press writes one pending row with the once reference');
$checks++;
$second = $service->done($customer, 'sub_channel', $channel, $now('2026-03-05 09:05:00'));
check($second === ['ok' => true, 'recorded' => false] && \count($connection->rows) === 1,
    'D6: the second press answers recorded false and keeps one row');
$checks++;

// --- D7: done with unknown and catalog keys -------------------------------------------

[$service, , $connection] = $build($flags(['HollywoolEngage.config.tasksManual' => $manualRaw]));
check($service->done($customer, 'mystery', $channel, $now('2026-03-05 09:00:00')) === ['ok' => false, 'reason' => 'nothing'],
    'D7: an unknown key answers nothing');
$checks++;
check($service->done($customer, 'order_paid', $channel, $now('2026-03-05 09:00:00')) === ['ok' => false, 'reason' => 'nothing'],
    'D7: a catalog type key answers nothing');
$checks++;
check($service->done($customer, 'sub_channel', $channel, $now('2026-03-05 09:00:00')) !== [] && $connection->rows !== [],
    'D7: nothing was written before the manual key');
$checks++;
[$offService, , $offConnection] = $build($flags(['HollywoolEngage.config.tasks' => false, 'HollywoolEngage.config.tasksManual' => $manualRaw]));
check($offService->done($customer, 'sub_channel', $channel, $now('2026-03-05 09:00:00')) === ['ok' => false, 'reason' => 'nothing']
    && $offConnection->rows === [],
    'D7: with the tasks flag off done writes nothing');
$checks++;

// --- D8: the controller guards --------------------------------------------------------

$config = $flags(['HollywoolEngage.config.tasksManual' => $manualRaw]);
$controller = new TaskController($config, $build($config)[0], new OriginGuard());

try {
    $controller->done($doneRequest('sub_channel'), new ManualChannelContextDouble($channel, new ManualCustomerDouble($customer, true)));
    check(false, 'D8: a guest must get NotFoundHttpException');
} catch (NotFoundHttpException) {
    check(true, '');
}
$checks++;

$configOff = $flags(['HollywoolEngage.config.tasks' => false, 'HollywoolEngage.config.tasksManual' => $manualRaw]);
try {
    (new TaskController($configOff, $build($configOff)[0], new OriginGuard()))
        ->done($doneRequest('sub_channel'), new ManualChannelContextDouble($channel, $member));
    check(false, 'D8: the tasks flag off must throw NotFoundHttpException');
} catch (NotFoundHttpException) {
    check(true, '');
}
$checks++;

foreach ([null, 'https://other.example'] as $origin) {
    $label = $origin === null ? 'missing' : 'foreign';
    [$service] = $build($config);
    $response = (new TaskController($config, $service, new OriginGuard()))
        ->done($doneRequest('sub_channel', 'shop.example', $origin), new ManualChannelContextDouble($channel, $member));
    check($response->status === 403 && ($response->payload['ok'] ?? null) === false && ($response->payload['reason'] ?? null) === 'origin',
        "D8: a $label Origin must answer 403 with reason origin");
    $checks++;
}

[$service, , $connection] = $build($config);
$response = (new TaskController($config, $service, new OriginGuard()))
    ->done($doneRequest('sub_channel'), new ManualChannelContextDouble($channel, $member));
check($response->status === 200 && ($response->payload['recorded'] ?? null) === true,
    'D8: the shop host passes and records');
$checks++;
$guestConnection = new ManualConnectionDouble();
[$guestPassService] = $build($flags(['HollywoolEngage.config.tasksManual' => $manualRaw]), null, $guestConnection);
try {
    (new TaskController($flags(['HollywoolEngage.config.tasksManual' => $manualRaw]), $guestPassService, new OriginGuard()))
        ->done($doneRequest('sub_channel'), new ManualChannelContextDouble($channel, new ManualCustomerDouble($customer, true)));
    check(false, 'D8: a guest must not reach the service');
} catch (NotFoundHttpException) {
    check($guestConnection->rows === [], 'D8: a guest writes no row');
}
$checks++;

$route = (new \ReflectionClass(TaskController::class))->getMethod('done')->getAttributes(Route::class)[0]->getArguments();
check(($route['path'] ?? '') === '/account/club/tasks/done'
    && ($route['name'] ?? '') === 'frontend.hollywool.engage.tasks.done'
    && ($route['methods'] ?? []) === ['POST'],
    'D8: the done route is POST /account/club/tasks/done as frontend.hollywool.engage.tasks.done');
$checks++;
$classRoute = (new \ReflectionClass(TaskController::class))->getAttributes(Route::class)[0]->getArguments();
check(($classRoute['defaults'][PlatformRequest::ATTRIBUTE_ROUTE_SCOPE] ?? null) === ['storefront']
    && ($classRoute['defaults']['_loginRequired'] ?? null) === true
    && ($classRoute['defaults'][PlatformRequest::ATTRIBUTE_NO_STORE] ?? null) === true,
    'D8: the controller class keeps storefront scope, login required and no store');
$checks++;

// --- D9: after done the card is claimable, the claim takes the plan points ------------

[$service, $port] = $build($flags(['HollywoolEngage.config.tasksManual' => $manualRaw]));
$state = $service->state($customer, $channel, $now('2026-03-05 09:00:00'));
$before = [];
foreach ($state['tasks'] as $card) {
    $before[$card['key']] = $card;
}
check(($before['sub_channel']['status'] ?? '') === 'todo', 'D9: before done the card is todo');
$checks++;
$service->done($customer, 'sub_channel', $channel, $now('2026-03-05 09:01:00'));
$state = $service->state($customer, $channel, $now('2026-03-05 09:02:00'));
$after = [];
foreach ($state['tasks'] as $card) {
    $after[$card['key']] = $card;
}
check(($after['sub_channel']['status'] ?? '') === 'claimable', 'D9: after done the card is claimable');
$checks++;
$claim = $service->claim($customer, 'sub_channel', $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-05 09:03:00'));
check(($claim['ok'] ?? false) === true && ($claim['points'] ?? 0) === 15 && ($claim['repeat'] ?? true) === false,
    'D9: the claim answers the plan points');
$checks++;
check(\count($port->calls) === 1
    && $port->calls[0]['action'] === 'task_complete'
    && $port->calls[0]['reference'] === 'task:sub_channel:once'
    && $port->calls[0]['points'] === 15,
    'D9: the port is called once with the plan points, not tasksPointsCodeWord');
$checks++;
$state = $service->state($customer, $channel, $now('2026-03-05 09:04:00'));
$done = [];
foreach ($state['tasks'] as $card) {
    $done[$card['key']] = $card;
}
check(($done['sub_channel']['status'] ?? '') === 'done', 'D9: after the claim the card is done');
$checks++;

// --- D10: addresses, accepted and rejected ---------------------------------------------

$tasks = $planOf(['HollywoolEngage.config.tasksManual' => 'local|window|/account|5|Title|De|Fr|Ru'])->tasks($channel);
check(\count($tasks) === 1 && ($tasks[0]['value'] ?? '') === '/account',
    'D10: a local address is taken');
$checks++;
foreach (['mailto:a@shop.example', '#anchor'] as $address) {
    $tasks = $planOf(['HollywoolEngage.config.tasksManual' => 'sub|link|' . $address . '|5|Title|De|Fr|Ru'])->tasks($channel);
    check($tasks === [], "D10: the address $address is rejected");
    $checks++;
}

// --- D11: length limits -----------------------------------------------------------------

$tasks = $planOf(['HollywoolEngage.config.tasksManual' => 'sub|copy|' . str_repeat('x', 121) . '|5|Title|De|Fr|Ru'])->tasks($channel);
check($tasks === [], 'D11: a copy value of 121 characters leaves the plan unset');
$checks++;
$tasks = $planOf(['HollywoolEngage.config.tasksManual' => 'sub|link|https://shop.example/x|5|' . str_repeat('x', 121) . '|De|Fr|Ru'])->tasks($channel);
check($tasks === [], 'D11: a title of 121 characters leaves the plan unset');
$checks++;
$tasks = $planOf(['HollywoolEngage.config.tasksManual' => 'sub|copy|' . str_repeat('x', 120) . '|5|Title|De|Fr|Ru'])->tasks($channel);
check(\count($tasks) === 1, 'D11: 120 characters stay inside the limits');
$checks++;

// --- D12: the JavaScript reads the attribute, it builds no markup from strings ----------

$js = (string) file_get_contents($src . '/Resources/public/hollywool-engage.js');
check(!str_contains($js, 'innerHTML'), 'D12: the script uses no innerHTML');
$checks++;
check(str_contains($js, "getAttribute('data-task-value')"), 'D12: the address is read from the data attribute');
$checks++;
check(str_contains($js, 'window.open(value') && !str_contains($js, "window.open('"),
    'D12: window.open takes the address from the variable, not from a string');
$checks++;
check(str_contains($js, 'keepalive: keepalive === true'), 'D12: the link report carries keepalive');
$checks++;

// --- D13: hygiene -----------------------------------------------------------------------

$loyaltyNeedle = 'Hollywool' . 'Loyalty';
$offenders = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $loyaltyNeedle)) {
        $offenders[] = $file->getPathname();
    }
}
check($offenders === [], 'D13: src/ names no loyalty plugin');
$checks++;
check(!str_contains((string) file_get_contents($src . '/Resources/config/services.xml'), 'Loyalty'),
    'D13: services.xml names no loyalty anywhere');
$checks++;

// --- D14: record takes a manual key of the plan ----------------------------------------

[$service, , $connection] = $build($flags(['HollywoolEngage.config.tasksManual' => $manualRaw]));
check($service->record($channel, $customer, 'sub_channel', 'once', $now('2026-03-05 09:00:00')) === true,
    'D14: record answers true for a manual key of the plan');
$checks++;
check(isset($connection->rows[hex2bin($customer) . '|sub_channel|once']),
    'D14: record writes the row of the manual key');
$checks++;

// --- D15: an unknown key throws in record and answers nothing in done ------------------

[$service, , $connection] = $build($flags(['HollywoolEngage.config.tasksManual' => $manualRaw]));
$thrown = null;
try {
    $service->record($channel, $customer, 'mystery', 'once', $now('2026-03-05 09:00:00'));
} catch (\InvalidArgumentException $error) {
    $thrown = $error->getMessage();
}
check($thrown === 'unknown task: mystery',
    'D15: record throws for a key outside the catalog and the plan');
$checks++;
check($connection->rows === [], 'D15: the unknown key writes no row');
$checks++;
check($service->done($customer, 'mystery', $channel, $now('2026-03-05 09:00:00')) === ['ok' => false, 'reason' => 'nothing'],
    'D15: done answers nothing for the unknown key');
$checks++;
check($connection->rows === [], 'D15: done writes no row for the unknown key');
$checks++;

// --- D16: a manual task with 0 points answers recorded false, no row -------------------

$zeroConfig = $flags(['HollywoolEngage.config.tasksManual' => $manualRaw]);
[$service, , $connection] = $build($zeroConfig, null, null, new ManualZeroPointsCatalogDouble($zeroConfig, new ManualTaskPlan($zeroConfig)));
$zero = $service->done($customer, 'sub_channel', $channel, $now('2026-03-05 09:00:00'));
check($zero === ['ok' => true, 'recorded' => false],
    'D16: a manual task with 0 points answers recorded false');
$checks++;
check($connection->rows === [], 'D16: the manual task with 0 points writes no row');
$checks++;

// --- D17: manual done with positive points refuses with awardingOff when awarding is off

$d17Config = $flags(['HollywoolEngage.config.tasksManual' => $manualRaw, 'HollywoolEngage.config.awarding' => false]);
[$d17Service, , $d17Connection] = $build($d17Config);
$d17Done = $d17Service->done($customer, 'sub_channel', $channel, $now('2026-03-05 09:00:00'));
check($d17Done === ['ok' => false, 'reason' => 'awardingOff'] && $d17Connection->rows === [],
    'D17: manual done with positive points and awarding off answers awardingOff without writing');
$checks++;

report($checks);
