<?php declare(strict_types=1);

/**
 * Engage tasks self-test (order S3-A): the club task mechanism on stubs, no Shopware
 * vendor needed. Framework classes come from FrameworkStubs.php; the connection, the
 * config store, the award port, the translator and the channel context are this
 * file's own doubles.
 *
 * T1. Tasks flag off: NotFoundHttpException on both routes; the class route carries
 *     storefront scope, login required and no store, both methods are POST with
 *     their paths and names.
 * T2. Guest and null customer, called directly: NotFoundHttpException on both routes
 *     (in the shop _loginRequired on these JSON routes makes the core answer HTTP
 *     403 "Customer is not logged in." before the controller runs).
 * T3. Origin missing and foreign: 403 with reason origin and no service call; the
 *     shop host passes and reaches the service.
 * T4. Catalog: a task with 0 points is hidden, the word task hides without a word,
 *     the type order is fixed, unknown types answer 0 points.
 * T5. record: unknown type and a bad reference throw before any write; a switched
 *     off task (0 points) is a state, not an error: false and no row (S3-B2).
 * T6. record twice with one reference: first true, second false, one row (INSERT
 *     IGNORE).
 * T7. claim without completions: nothing, the port is untouched; also with the
 *     awarding switch off.
 * T8. claim with a completion and the awarding switch off: awardingOff, the row
 *     stays pending, the port is untouched.
 * T9. Switch on, port refuses: awardingOff, the row stays pending, the port was
 *     called exactly once with task_complete and task:<type>:<reference>, the
 *     transaction rolled back.
 * T10. Port awards: ok, repeat false, points from the setting, the row is claimed
 *      with the reward key and claimed_at filled.
 * T11. Second claim after the success: repeat true, the port ran once over both
 *      requests.
 * T12. Two completions of one type (two visit days): the first claim takes the
 *      oldest, the second the younger one, the third is a repeat.
 * T13. Race: the guarded UPDATE touched 0 rows (a parallel request claimed first):
 *      repeat, the port is untouched.
 * T14. Word: a wrong word gives wrongWord without a completion and writes one
 *      attempt; the right word with other case and edge spaces gives recorded true
 *      and one completion; the same answer again gives recorded false, still one
 *      completion.
 * T15. Limit: after the configured number of attempts the answer is attemptsOver,
 *      even with the right word; on the next day the counter starts over; a
 *      limit of 0 allows no attempt at all.
 * T16. state(): todo, claimable and done follow the completions, attemptsLeft is
 *      counted right, a switched off task is hidden, awarding is mirrored.
 * T17. The club visit writes daily_visit with the day of the configured zone
 *      (23:30 UTC on the 4th is day 5 in Europe/Berlin, day 4 in UTC); the club
 *      controller calls it once with the tasks flag on and renders the page even
 *      when the daily task is switched off.
 * T18. Plugin migrations: numbers rise, the number in the file name equals the
 *      returned number, the new table cascades with the customer and the profile
 *      table gains both new columns.
 * T19. Hygiene: src/ names no loyalty plugin, services.xml names no loyalty at all.
 * T20. The tasks flag inside the service: with the flag off record and
 *      recordDailyVisit answer false, claim answers awardingOff without a read
 *      and without the port, the code word answers off; nothing is written.
 * T21. The answer comparison folds the case: the word 'weiß' is answered by
 *      WEISS, Weiß and weiss; a word with a different letter stays wrong.
 * T22. A form parameter that is not a string answers the promised refusal
 *      without a PHP warning; the key length counts after trim.
 * T23. The source keeps its guards: the code word is compared with hash_equals,
 *      the attempt counter and the uncollected completions are read under
 *      FOR UPDATE.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageTasksSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Service\TaskCatalog;
use Hollywool\Engage\Service\TaskService;
use Hollywool\Engage\Storefront\Controller\ClubController;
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
    'Migration/Migration1793002000EngageTaskCompletion.php',
    'Storefront/Controller/ClubController.php',
    'Storefront/Controller/TaskController.php',
] as $file) {
    require $src . '/' . $file;
}

$checks = 0;

// --- Doubles -------------------------------------------------------------------------

/** System config stand-in with the string and int reads the task settings need. */
final class TasksConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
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
final class TasksPortDouble implements AwardPort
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
        ];
        if ($this->thrown !== null) {
            throw $this->thrown;
        }

        return $this->answer;
    }
}

/**
 * Connection double without a database: completion rows live in a map keyed by the
 * customer bytes, the task key and the reference, the participation rows in a map
 * keyed by the customer bytes. transactional() rolls both maps back when the
 * closure throws. Every read query lands in queryLog, so the self-test can demand
 * FOR UPDATE where the service must block. The completion UPDATE honours the
 * pending condition it finds in the SQL: stealOnClaim first marks the row claimed,
 * as a parallel request would, so a guarded UPDATE touches 0 rows while an
 * unguarded one still writes.
 */
final class TasksConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];
    /** @var array<string, array<string, mixed>> */
    public array $profiles = [];
    public bool $stealOnClaim = false;
    public array $txLog = [];
    /** @var list<string> */
    public array $queryLog = [];

    public function __construct()
    {
    }

    public function transactional(\Closure $closure): mixed
    {
        $rows = $this->rows;
        $profiles = $this->profiles;
        try {
            $result = $closure($this);
            $this->txLog[] = 'commit';

            return $result;
        } catch (\Throwable $error) {
            $this->rows = $rows;
            $this->profiles = $profiles;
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
        if (str_starts_with($sql, 'INSERT IGNORE INTO `engage_profile`')) {
            if (!isset($this->profiles[$params['c']])) {
                $this->profiles[$params['c']] = ['code_attempts' => 0, 'code_attempts_on' => null];
            }

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_task_completion`')) {
            if ($this->stealOnClaim) {
                $this->stealOnClaim = false;
                foreach ($this->rows as $key => $row) {
                    if ($row['id'] === $params['id']) {
                        $this->rows[$key]['reward_status'] = 'claimed';
                    }
                }
            }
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
        if (str_starts_with($sql, 'UPDATE `engage_profile`')) {
            if (isset($this->profiles[$params['c']])) {
                $this->profiles[$params['c']]['code_attempts'] = (int) $params['a'];
                $this->profiles[$params['c']]['code_attempts_on'] = (string) $params['d'];
            }

            return 1;
        }

        return 0;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        $this->queryLog[] = $query;
        if (str_contains($query, 'information_schema')) {
            return false;
        }
        if (str_contains($query, 'FROM `engage_task_completion`')) {
            $wantPending = str_contains($query, "`reward_status` = 'pending'");
            $hasRef = isset($params['r']);
            foreach ($this->rows as $key => $row) {
                $prefix = $params['c'] . '|' . $params['k'] . '|' . ($hasRef ? $params['r'] : '');
                $matchesKey = $hasRef ? ($key === $prefix) : str_starts_with($key, $prefix);
                if (!$matchesKey) {
                    continue;
                }
                if ($wantPending && ($row['reward_status'] ?? '') !== 'pending') {
                    continue;
                }

                return 1;
            }

            return false;
        }

        return false;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        $this->queryLog[] = $query;
        if (str_contains($query, 'FROM `engage_profile`')) {
            return $this->profiles[$params['c']] ?? false;
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $this->queryLog[] = $query;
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
            if (str_contains($query, '`completed_at` DESC')) {
                $out = array_reverse($out);
            }

            return $out;
        }

        return [];
    }

    /** @param array<string, mixed> $fields */
    public function seedCompletion(string $customerHex, string $taskKey, string $reference, array $fields = []): void
    {
        $this->rows[hex2bin($customerHex) . '|' . $taskKey . '|' . $reference] = $fields + [
            'id' => 'id-' . $reference,
            'reward_status' => 'pending',
            'reward_key' => null,
            'claimed_at' => null,
            'completed_at' => '2026-01-01 10:00:00.000',
        ];
    }

    public function seedProfile(string $customerHex, int $attempts, string $day): void
    {
        $this->profiles[hex2bin($customerHex)] = ['code_attempts' => $attempts, 'code_attempts_on' => $day];
    }
}

final class TasksCustomerDouble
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

final class TasksChannelContextDouble extends SalesChannelContext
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
final class TasksRequestDouble extends \Symfony\Component\HttpFoundation\Request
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

final class TasksLoggerDouble implements \Psr\Log\LoggerInterface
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

final class TasksTranslatorDouble implements \Symfony\Contracts\Translation\TranslatorInterface
{
    /** @var list<string> */
    public array $calls = [];

    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        $this->calls[] = $id;

        return $domain === null ? '[t] ' . $id : $id;
    }
}

/** Task service stand-in for controller wiring checks: records, never computes. */
final class TaskServiceDouble extends TaskService
{
    /** @var list<array<string, mixed>> */
    public array $claims = [];
    /** @var list<array<string, mixed>> */
    public array $answers = [];
    /** @var list<array<string, mixed>> */
    public array $visits = [];

    public function __construct()
    {
        $config = new EngageConfig(new TasksConfigDouble());
        parent::__construct(
            $config,
            new TaskCatalog($config),
            new ProfileStore(new TasksConnectionDouble()),
            new TasksPortDouble(),
            new TasksConnectionDouble(),
            new TasksTranslatorDouble(),
        );
    }

    public function claim(string $customerId, string $taskKey, string $salesChannelId, \Shopware\Core\Framework\Context $context, \DateTimeImmutable $now): array
    {
        $this->claims[] = ['customer' => $customerId, 'key' => $taskKey, 'channel' => $salesChannelId];

        return $this->answers['claim'] ?? ['ok' => true, 'key' => $taskKey, 'points' => 1, 'repeat' => false];
    }

    public function codeword(string $customerId, string $salesChannelId, string $word, \DateTimeImmutable $now): array
    {
        $this->answers['codeword'] = $this->answers['codeword'] ?? ['ok' => true, 'recorded' => true];
        $answer = $this->answers['codeword'];
        $this->claims[] = ['customer' => $customerId, 'key' => 'codeword', 'channel' => $salesChannelId];

        return $answer;
    }

    public function recordDailyVisit(string $customerId, string $salesChannelId, \DateTimeImmutable $now): bool
    {
        $this->visits[] = ['customer' => $customerId, 'channel' => $salesChannelId];

        return true;
    }
}

// --- Helpers -------------------------------------------------------------------------

$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);
$other = str_repeat('c', 32);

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
        'HollywoolEngage.config.tasksPointsCodeWord' => 15,
        'HollywoolEngage.config.tasksCodeWord' => 'woolly',
        'HollywoolEngage.config.tasksCodeWordAttemptsPerDay' => 3,
        'HollywoolEngage.config.timeZone' => 'UTC',
    ], $overrides);

    return new EngageConfig(new TasksConfigDouble([$channel => $values]));
};

/** A fresh service on a fresh connection: rows, port and translator of its own. */
$build = static function (
    EngageConfig $config,
    ?TasksPortDouble $port = null,
    ?TasksConnectionDouble $connection = null,
    ?\Hollywool\Engage\Service\ManualTaskPlan $manual = null,
    ?TasksLoggerDouble $logger = null,
): array {
    $port = $port ?? new TasksPortDouble();
    $connection = $connection ?? new TasksConnectionDouble();
    $translator = new TasksTranslatorDouble();
    $service = new TaskService(
        $config,
        new TaskCatalog($config, $manual),
        new ProfileStore($connection),
        $port,
        $connection,
        $translator,
        $manual,
        $logger,
    );

    return [$service, $port, $connection, $translator];
};

$now = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

$controllerWith = static function (EngageConfig $config, TaskService $tasks): TaskController {
    return new TaskController($config, $tasks, new OriginGuard());
};

$claimRequest = static fn (string $key, string $host = 'shop.example', ?string $origin = 'https://shop.example'): TasksRequestDouble => new TasksRequestDouble($host, $origin, ['key' => $key]);
$codewordRequest = static fn (string $word, string $host = 'shop.example', ?string $origin = 'https://shop.example'): TasksRequestDouble => new TasksRequestDouble($host, $origin, ['word' => $word]);

$member = new TasksCustomerDouble($customer, false);

// --- T1: flag off and route attributes -----------------------------------------------

$serviceDouble = new TaskServiceDouble();
$controllerOff = $controllerWith($flags(['HollywoolEngage.config.tasks' => false]), $serviceDouble);
foreach (['claim' => $claimRequest('order_paid'), 'codeword' => $codewordRequest('woolly')] as $route => $request) {
    try {
        $controllerOff->{$route}($request, new TasksChannelContextDouble($channel, $member));
        check(false, "T1: tasks flag off must throw NotFoundHttpException on $route");
    } catch (NotFoundHttpException) {
        check($serviceDouble->claims === [] && $serviceDouble->visits === [],
            "T1: the flag off stops before the service on $route");
    }
    $checks++;
}
$checks++;

$classRoute = (new \ReflectionClass(TaskController::class))->getAttributes(Route::class)[0]->getArguments();
check(($classRoute['defaults'][PlatformRequest::ATTRIBUTE_ROUTE_SCOPE] ?? null) === ['storefront']
    && ($classRoute['defaults']['_loginRequired'] ?? null) === true
    && ($classRoute['defaults'][PlatformRequest::ATTRIBUTE_NO_STORE] ?? null) === true,
    'T1: class route defaults: storefront scope, login required, no store');
$checks++;
$reflection = new \ReflectionClass(TaskController::class);
foreach ([
    'claim' => ['/account/club/tasks/claim', 'frontend.hollywool.engage.tasks.claim'],
    'codeword' => ['/account/club/tasks/codeword', 'frontend.hollywool.engage.tasks.codeword'],
] as $method => [$path, $name]) {
    $route = $reflection->getMethod($method)->getAttributes(Route::class)[0]->getArguments();
    check(($route['path'] ?? '') === $path && ($route['name'] ?? '') === $name && ($route['methods'] ?? []) === ['POST'],
        "T1: the $method route must be POST $path as $name");
    $checks++;
}

// --- T2: guest and null customer -----------------------------------------------------

$serviceDouble = new TaskServiceDouble();
$controllerOn = $controllerWith($flags(), $serviceDouble);
foreach ([null, new TasksCustomerDouble($customer, true)] as $role) {
    $label = $role === null ? 'a null customer' : 'a guest';
    foreach (['claim' => $claimRequest('order_paid'), 'codeword' => $codewordRequest('woolly')] as $route => $request) {
        try {
            $controllerOn->{$route}($request, new TasksChannelContextDouble($channel, $role));
            check(false, "T2: $label must get NotFoundHttpException on $route");
        } catch (NotFoundHttpException) {
            check(true, '');
        }
        $checks++;
    }
}
check($serviceDouble->claims === [], 'T2: the stops before the service count as no service call');
$checks++;

// --- T3: Origin guard ----------------------------------------------------------------

$serviceDouble = new TaskServiceDouble();
$controller = $controllerWith($flags(), $serviceDouble);
foreach ([null, 'https://other.example'] as $origin) {
    $label = $origin === null ? 'missing' : 'foreign';
    $response = $controller->claim($claimRequest('order_paid', 'shop.example', $origin),
        new TasksChannelContextDouble($channel, $member));
    check($response->status === 403
        && ($response->payload['ok'] ?? null) === false
        && ($response->payload['reason'] ?? null) === 'origin',
        "T3: a $label Origin must answer 403 with reason origin on claim");
    $checks++;
    $response = $controller->codeword($codewordRequest('woolly', 'shop.example', $origin),
        new TasksChannelContextDouble($channel, $member));
    check($response->status === 403 && ($response->payload['reason'] ?? null) === 'origin',
        "T3: a $label Origin must answer 403 with reason origin on codeword");
    $checks++;
}
check($serviceDouble->claims === [], 'T3: no service call happened behind a refused Origin');
$checks++;
$response = $controller->claim($claimRequest('order_paid'), new TasksChannelContextDouble($channel, $member));
check($response->status === 200 && $response->payload['ok'] === true && \count($serviceDouble->claims) === 1,
    'T3: the shop host passes and reaches the service');
$checks++;

// --- T4: catalog ---------------------------------------------------------------------

$catalog = new TaskCatalog($flags());
check(array_map(static fn (array $entry): string => $entry['key'], $catalog->all($channel))
    === ['order_paid', 'review', 'newsletter', 'birthday', 'daily_visit', 'codeword'],
    'T4: the catalog keeps the fixed type order');
$checks++;
$partial = new TaskCatalog($flags([
    'HollywoolEngage.config.tasksPointsDailyVisit' => 0,
    'HollywoolEngage.config.tasksCodeWord' => '',
]));
check(array_map(static fn (array $entry): string => $entry['key'], $partial->all($channel))
    === ['order_paid', 'review', 'newsletter', 'birthday'],
    'T4: a task with 0 points and the word task without a word stay hidden');
$checks++;
check($partial->pointsOf($channel, 'daily_visit') === 0
    && $partial->pointsOf($channel, 'mystery') === 0
    && $partial->pointsOf($channel, 'order_paid') === 10,
    'T4: pointsOf answers 0 for a switched off or unknown type and the setting for a live one');
$checks++;

// --- T5: record validation -----------------------------------------------------------

foreach ([
    'unknown type' => ['mystery', 'once', null],
    'bad reference' => ['order_paid', 'Not Good!', null],
] as $label => [$key, $reference, $overrides]) {
    [$service, , $connection] = $build($flags($overrides ?? []));
    try {
        $service->record($channel, $customer, $key, $reference, $now('2026-01-01 09:00:00'));
        check(false, "T5: $label must throw InvalidArgumentException");
    } catch (\InvalidArgumentException) {
        check(\count($connection->rows) === 0, "T5: $label must write no row");
    }
    $checks++;
}
[$offTaskService, , $offTaskConnection] = $build($flags(['HollywoolEngage.config.tasksPointsDailyVisit' => 0]));
check($offTaskService->record($channel, $customer, 'daily_visit', '2026-01-01', $now('2026-01-01 09:00:00')) === false,
    'T5: a switched off task answers false without an exception');
$checks++;
check($offTaskConnection->rows === [], 'T5: a switched off task writes no row');
$checks++;
[$newlineService, , $newlineConnection] = $build($flags());
try {
    $newlineService->record($channel, $customer, 'order_paid', "once\n", $now('2026-01-01 09:00:00'));
    check(false, 'T5: a reference with a trailing newline must throw InvalidArgumentException');
} catch (\InvalidArgumentException) {
    check($newlineConnection->rows === [], 'T5: a reference with a trailing newline writes no row');
}
$checks++;

// --- T6: record once -----------------------------------------------------------------

[$service, , $connection] = $build($flags());
$first = $service->record($channel, $customer, 'order_paid', 'once', $now('2026-01-01 09:00:00'));
$second = $service->record($channel, $customer, 'order_paid', 'once', $now('2026-01-01 09:05:00'));
check($first === true && $second === false, 'T6: the first record is true, the repeat is false');
$checks++;
check(\count($connection->rows) === 1, 'T6: the same event keeps exactly one row');
$checks++;

// --- T7: claim without completions ---------------------------------------------------

[$service, $port, $connection] = $build($flags(['HollywoolEngage.config.awarding' => false]));
$answer = $service->claim($customer, 'order_paid', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-01 09:00:00'));
check($answer === ['ok' => false, 'key' => 'order_paid', 'reason' => 'nothing'],
    'T7: claim without completions answers nothing, also with awarding off');
$checks++;
check($port->calls === [], 'T7: the port is untouched behind nothing');
$checks++;

// --- T8: awarding switch off ---------------------------------------------------------

[$service, $port, $connection] = $build($flags(['HollywoolEngage.config.awarding' => false]));
$connection->seedCompletion($customer, 'order_paid', 'once');
$answer = $service->claim($customer, 'order_paid', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-01 09:00:00'));
check($answer === ['ok' => false, 'key' => 'order_paid', 'reason' => 'awardingOff'],
    'T8: claim with the awarding switch off answers awardingOff');
$checks++;
$row = $connection->rows[hex2bin($customer) . '|order_paid|once'];
check($row['reward_status'] === 'pending' && $row['claimed_at'] === null,
    'T8: the completion stays pending');
$checks++;
check($port->calls === [], 'T8: the port is untouched behind awardingOff');
$checks++;

// --- T9: port refuses ----------------------------------------------------------------

[$service, $port, $connection] = $build($flags());
$port->answer = false;
$connection->seedCompletion($customer, 'order_paid', 'once');
$answer = $service->claim($customer, 'order_paid', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-01 09:00:00'));
check($answer === ['ok' => false, 'key' => 'order_paid', 'reason' => 'awardingOff'],
    'T9: a refused port answers awardingOff');
$checks++;
$row = $connection->rows[hex2bin($customer) . '|order_paid|once'];
check($row['reward_status'] === 'pending' && $row['claimed_at'] === null && $row['reward_key'] === null,
    'T9: the rollback puts the row back to pending');
$checks++;
check(end($connection->txLog) === 'rollback', 'T9: the transaction log ends with a rollback');
$checks++;
check(\count($port->calls) === 1
    && $port->calls[0]['action'] === 'task_complete'
    && $port->calls[0]['reference'] === 'task:order_paid:once'
    && $port->calls[0]['points'] === 10
    && $port->calls[0]['channel'] === $channel
    && $port->calls[0]['customer'] === $customer,
    'T9: the port was called exactly once with task_complete, the task key and the reference');
$checks++;

// --- T10: port awards ----------------------------------------------------------------

[$service, $port, $connection] = $build($flags());
$connection->seedCompletion($customer, 'order_paid', 'once');
$answer = $service->claim($customer, 'order_paid', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-01 09:00:00'));
check($answer === ['ok' => true, 'key' => 'order_paid', 'points' => 10, 'repeat' => false, 'pending' => false],
    'T10: a successful claim answers ok with the points of the setting');
$checks++;
$row = $connection->rows[hex2bin($customer) . '|order_paid|once'];
check($row['reward_status'] === 'claimed'
    && $row['reward_key'] === 'task:order_paid:once'
    && $row['claimed_at'] === '2026-01-01 09:00:00.000',
    'T10: the row is claimed with the reward key and claimed_at filled');
$checks++;
check(end($connection->txLog) === 'commit', 'T10: the transaction commits');
$checks++;

// --- T11: second claim after the success ---------------------------------------------

$answer = $service->claim($customer, 'order_paid', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-01 09:05:00'));
check($answer === ['ok' => true, 'key' => 'order_paid', 'points' => 0, 'repeat' => true, 'pending' => false],
    'T11: the second claim after the success answers repeat');
$checks++;
check(\count($port->calls) === 1, 'T11: the port ran once over both requests');
$checks++;

// --- T12: two completions, oldest first ----------------------------------------------

[$service, $port, $connection] = $build($flags());
$connection->seedCompletion($customer, 'daily_visit', '2026-01-01', ['completed_at' => '2026-01-01 10:00:00.000']);
$connection->seedCompletion($customer, 'daily_visit', '2026-01-02', ['completed_at' => '2026-01-02 10:00:00.000']);
$firstAnswer = $service->claim($customer, 'daily_visit', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-02 09:00:00'));
$secondAnswer = $service->claim($customer, 'daily_visit', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-02 09:01:00'));
$thirdAnswer = $service->claim($customer, 'daily_visit', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-02 09:02:00'));
check($firstAnswer['ok'] === true && $firstAnswer['repeat'] === false
    && $port->calls[0]['reference'] === 'task:daily_visit:2026-01-01',
    'T12: the first claim collects the oldest completion');
$checks++;
check($secondAnswer['ok'] === true && $secondAnswer['repeat'] === false
    && $port->calls[1]['reference'] === 'task:daily_visit:2026-01-02'
    && $connection->rows[hex2bin($customer) . '|daily_visit|2026-01-01']['reward_status'] === 'claimed',
    'T12: the second claim collects the younger completion');
$checks++;
check($thirdAnswer['repeat'] === true, 'T12: the third claim is a repeat');
$checks++;
check(\count($port->calls) === 2, 'T12: the port ran twice, once per collected completion');
$checks++;

// --- T13: race and pending count across multiple completions ------------------------

[$service, $port, $connection] = $build($flags());
$connection->seedCompletion($customer, 'order_paid', 'once');
$connection->stealOnClaim = true;
$answer = $service->claim($customer, 'order_paid', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-01 09:00:00'));
check($answer === ['ok' => true, 'key' => 'order_paid', 'points' => 0, 'repeat' => true, 'pending' => false],
    'T13: losing the race answers repeat without points');
$checks++;
check($port->calls === [], 'T13: the port is untouched behind a lost race');
$checks++;

[$pendingSvc, $pendingPort, $pendingConn] = $build($flags());
$pendingSvc->recordDailyVisit($customer, $channel, $now('2026-01-01 10:00:00'));
$pendingSvc->recordDailyVisit($customer, $channel, $now('2026-01-02 10:00:00'));
$claimOne = $pendingSvc->claim($customer, 'daily_visit', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-02 11:00:00'));
check(($claimOne['ok'] ?? null) === true
    && ($claimOne['repeat'] ?? null) === false
    && ($claimOne['pending'] ?? null) === true
    && ($claimOne['points'] ?? null) === 2,
    'T13: first claim of two visits issues one reward and reports pending true');
$claimTwo = $pendingSvc->claim($customer, 'daily_visit', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-02 11:01:00'));
check(($claimTwo['ok'] ?? null) === true
    && ($claimTwo['repeat'] ?? null) === false
    && ($claimTwo['pending'] ?? null) === false
    && ($claimTwo['points'] ?? null) === 2,
    'T13: second claim of two visits issues second reward and reports pending false');
check(\count($pendingPort->calls) === 2, 'T13: two visit claims call the award port twice');
$checks++;

// --- T14: the word, wrong and right --------------------------------------------------

[$service, , $connection] = $build($flags(['HollywoolEngage.config.tasksCodeWordAttemptsPerDay' => 3]));
$moment = $now('2026-03-05 12:00:00');
$wrong = $service->codeword($customer, $channel, 'trifle', $moment);
check($wrong === ['ok' => false, 'reason' => 'wrongWord'], 'T14: a wrong word answers wrongWord');
$checks++;
check($connection->rows === [], 'T14: a wrong word writes no completion');
$checks++;
$profile = $connection->profiles[hex2bin($customer)];
check($profile['code_attempts'] === 1 && $profile['code_attempts_on'] === '2026-03-05',
    'T14: a wrong word writes one attempt on the day');
$checks++;
$right = $service->codeword($customer, $channel, "  WOOLLY  ", $moment);
check($right === ['ok' => true, 'recorded' => true],
    'T14: the right word with other case and edge spaces records');
$checks++;
check(\count($connection->rows) === 1
    && isset($connection->rows[hex2bin($customer) . '|codeword|once'])
    && $connection->rows[hex2bin($customer) . '|codeword|once']['reward_status'] === 'pending',
    'T14: the right word writes one completion with the once reference');
$checks++;
$again = $service->codeword($customer, $channel, ' woolly ', $moment);
check($again === ['ok' => true, 'recorded' => false] && \count($connection->rows) === 1,
    'T14: the same answer again records nothing and keeps one completion');
$checks++;

// --- T15: the daily limit ------------------------------------------------------------

[$service, , $connection] = $build($flags(['HollywoolEngage.config.tasksCodeWordAttemptsPerDay' => 2]));
$moment = $now('2026-03-05 08:00:00');
$service->codeword($customer, $channel, 'nope one', $moment);
$service->codeword($customer, $channel, 'nope two', $moment);
$over = $service->codeword($customer, $channel, 'woolly', $moment);
check($over === ['ok' => false, 'reason' => 'attemptsOver'],
    'T15: over the limit even the right word answers attemptsOver');
$checks++;
check($connection->rows === [], 'T15: the over-limit answer writes no completion');
$checks++;
$profile = $connection->profiles[hex2bin($customer)];
check($profile['code_attempts'] === 2, 'T15: the over-limit answer writes no attempt either');
$checks++;
$nextDay = $now('2026-03-06 08:00:00');
$fresh = $service->codeword($customer, $channel, 'woolly', $nextDay);
check($fresh === ['ok' => true, 'recorded' => true],
    'T15: the next day the counter starts over and the right word records');
$checks++;
$profile = $connection->profiles[hex2bin($customer)];
check($profile['code_attempts'] === 1 && $profile['code_attempts_on'] === '2026-03-06',
    'T15: the counter carries the new day');
$checks++;
[$zeroService, , $zeroConnection] = $build($flags(['HollywoolEngage.config.tasksCodeWordAttemptsPerDay' => 0]));
$zero = $zeroService->codeword($customer, $channel, 'woolly', $moment);
check($zero === ['ok' => false, 'reason' => 'attemptsOver'] && $zeroConnection->rows === [],
    'T15: a limit of 0 allows no attempt');
$checks++;

// --- T16: page state -----------------------------------------------------------------

[$service, , $connection, $translator] = $build($flags([
    'HollywoolEngage.config.awarding' => false,
    'HollywoolEngage.config.tasksPointsDailyVisit' => 0,
]));
$connection->seedCompletion($customer, 'order_paid', 'once');
$connection->seedCompletion($customer, 'review', 'once', [
    'reward_status' => 'claimed',
    'reward_key' => 'task:review:once',
    'claimed_at' => '2026-03-05 07:00:00.000',
]);
$connection->seedProfile($customer, 1, '2026-03-05');
$state = $service->state($customer, $channel, $now('2026-03-05 09:00:00'));
check($state['enabled'] === true && $state['awarding'] === false,
    'T16: state mirrors the tasks flag and the awarding switch');
$checks++;
$byKey = [];
foreach ($state['tasks'] as $card) {
    $byKey[$card['key']] = $card;
}
check(array_keys($byKey) === ['order_paid', 'review', 'newsletter', 'birthday', 'codeword'],
    'T16: the state holds the catalog order without the switched off task');
$checks++;
check($byKey['order_paid']['status'] === 'claimable' && $byKey['order_paid']['pending'] === 1 && $byKey['order_paid']['claimed'] === 0,
    'T16: a pending completion makes the card claimable');
$checks++;
check($byKey['review']['status'] === 'done' && $byKey['review']['claimed'] === 1 && $byKey['review']['pending'] === 0,
    'T16: a claimed completion makes the card done');
$checks++;
check($byKey['newsletter']['status'] === 'todo' && $byKey['newsletter']['points'] === 5,
    'T16: a task without completions stays todo with its points');
$checks++;
check($byKey['codeword']['status'] === 'todo' && $byKey['codeword']['attemptsLeft'] === 2,
    'T16: the word card carries the attempts left');
$checks++;
check($byKey['order_paid']['title'] === '[t] hollywool.engage.tasks.order_paid.title'
    && $byKey['order_paid']['text'] === '[t] hollywool.engage.tasks.order_paid.text',
    'T16: title and text use the storefront snippet catalogue');
$checks++;
$offState = $build($flags(['HollywoolEngage.config.tasks' => false]))[0]->state($customer, $channel, $now('2026-03-05 09:00:00'));
check($offState === ['enabled' => false, 'tasks' => [], 'awarding' => false],
    'T16: state answers enabled false without the tasks flag');
$checks++;

// --- T17: the club visit -------------------------------------------------------------

[$service, , $connection] = $build($flags(['HollywoolEngage.config.timeZone' => 'Europe/Berlin']));
$service->recordDailyVisit($customer, $channel, $now('2026-01-04 23:30:00'));
check(isset($connection->rows[hex2bin($customer) . '|daily_visit|2026-01-05']),
    'T17: 23:30 UTC on the 4th is day 5 in Europe/Berlin');
$checks++;
[$utcService, , $utcConnection] = $build($flags());
$utcService->recordDailyVisit($customer, $channel, $now('2026-01-04 23:30:00'));
check(isset($utcConnection->rows[hex2bin($customer) . '|daily_visit|2026-01-04']),
    'T17: the same moment is day 4 in UTC');
$checks++;

$visitDouble = new TaskServiceDouble();
$page = new \Shopware\Storefront\Page\GenericPage();
$page->metaInformation = new \Shopware\Storefront\Page\MetaInformation();
$club = new ClubController(new \Shopware\Storefront\Page\GenericPageLoader($page), $flags(), new ProfileStore(new TasksConnectionDouble()), $visitDouble);
$response = $club->club(new \Symfony\Component\HttpFoundation\Request(), new TasksChannelContextDouble($channel, $member));
check($response->status === 200 && \count($visitDouble->visits) === 1
    && $visitDouble->visits[0]['customer'] === $customer
    && $visitDouble->visits[0]['channel'] === $channel,
    'T17: the club controller writes the visit once for the member');
$checks++;
[$quietService, , $quietConnection] = $build($flags(['HollywoolEngage.config.tasksPointsDailyVisit' => 0]));
$quietClub = new ClubController(
    new \Shopware\Storefront\Page\GenericPageLoader($page),
    $flags(['HollywoolEngage.config.tasksPointsDailyVisit' => 0]),
    new ProfileStore(new TasksConnectionDouble()),
    $quietService,
);
$quietResponse = $quietClub->club(new \Symfony\Component\HttpFoundation\Request(), new TasksChannelContextDouble($channel, $member));
check($quietResponse->status === 200 && $quietConnection->rows === [],
    'T17: a switched off daily task breaks neither the page nor the visit');
$checks++;

// --- T18: migrations -----------------------------------------------------------------

$migrationFiles = glob($src . '/Migration/*.php') ?: [];
check(\count($migrationFiles) >= 3, 'T18: the plugin carries the profile, calendar and task migrations');
$checks++;
$previous = 0;
foreach ($migrationFiles as $file) {
    $digits = preg_match('/Migration(\d+)/', basename($file), $m) ? (int) $m[1] : 0;
    $returns = preg_match('/return (\d+);/', (string) file_get_contents($file), $m) ? (int) $m[1] : 0;
    check($digits > 0 && $returns === $digits, "T18: $file must return the number in its name");
    check($digits > $previous, "T18: $file must be newer than the migration before it");
    $previous = $digits;
}
$checks++;
$taskMigration = (string) file_get_contents($src . '/Migration/Migration1793002000EngageTaskCompletion.php');
check(str_contains($taskMigration, 'CREATE TABLE IF NOT EXISTS `engage_task_completion`'),
    'T18: the table is guarded by IF NOT EXISTS');
check(str_contains($taskMigration, 'PRIMARY KEY (`id`)'), 'T18: the completion id is the primary key');
check(str_contains($taskMigration, 'UNIQUE `uniq.engage_task_completion_once` (`customer_id`, `task_key`, `reference`)'),
    'T18: customer, task and reference own the unique key');
check(str_contains($taskMigration, 'REFERENCES `customer` (`id`) ON DELETE CASCADE'),
    'T18: completions die with their customer');
check(str_contains($taskMigration, '`id` BINARY(16) NOT NULL') && str_contains($taskMigration, '`customer_id` BINARY(16) NOT NULL'),
    'T18: id and customer_id are BINARY(16) NOT NULL');
check(str_contains($taskMigration, '`code_attempts` INT NOT NULL DEFAULT 0'),
    'T18: the profile gains the attempt counter');
check(str_contains($taskMigration, '`code_attempts_on` DATE NULL'),
    'T18: the profile gains the attempt day');
check(str_contains($taskMigration, 'information_schema'),
    'T18: the columns are added only when they are not there yet');
$checks++;
$migrationClass = 'Hollywool\\Engage\\Migration\\Migration1793002000EngageTaskCompletion';
$migration = new $migrationClass();
$migrationConnection = new TasksConnectionDouble();
$migration->update($migrationConnection);
check($migrationConnection->rows === [] && $migrationConnection->profiles === [],
    'T18: the migration creates nothing in the row maps');
$checks++;
$migration->updateDestructive(new TasksConnectionDouble());
check(true, '');
$checks++;

// --- T19: hygiene --------------------------------------------------------------------

$loyaltyNeedle = 'Hollywool' . 'Loyalty';
$offenders = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src . '/Service', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $loyaltyNeedle)) {
        $offenders[] = $file->getPathname();
    }
}
$controllerFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src . '/Storefront', FilesystemIterator::SKIP_DOTS));
foreach ($controllerFiles as $file) {
    if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $loyaltyNeedle)) {
        $offenders[] = $file->getPathname();
    }
}
check($offenders === [], 'T19: src/ names no loyalty plugin');
$checks++;
check(!str_contains((string) file_get_contents($src . '/Resources/config/services.xml'), 'Loyalty'),
    'T19: services.xml names no loyalty anywhere');
$checks++;

// --- T20: the tasks flag lives in the service ---------------------------------------

[$flagOffService, $flagOffPort, $flagOffConnection] = $build($flags(['HollywoolEngage.config.tasks' => false]));
$flagMoment = $now('2026-01-01 09:00:00');
check($flagOffService->record($channel, $customer, 'order_paid', 'once', $flagMoment) === false,
    'T20: with the tasks flag off record answers false');
$checks++;
check($flagOffConnection->rows === [] && $flagOffConnection->queryLog === [],
    'T20: with the flag off record reads and writes nothing');
$checks++;
check($flagOffService->recordDailyVisit($customer, $channel, $flagMoment) === false,
    'T20: with the flag off recordDailyVisit answers false');
$checks++;
check($flagOffConnection->rows === [] && $flagOffConnection->queryLog === [],
    'T20: with the flag off recordDailyVisit reads and writes nothing');
$checks++;
check($flagOffService->claim($customer, 'order_paid', $channel, new \Shopware\Core\Framework\Context(), $flagMoment)
    === ['ok' => false, 'key' => 'order_paid', 'reason' => 'awardingOff'],
    'T20: with the flag off claim answers awardingOff');
$checks++;
check($flagOffPort->calls === [] && $flagOffConnection->queryLog === [],
    'T20: with the flag off claim reads nothing and never calls the port');
$checks++;
check($flagOffService->codeword($customer, $channel, 'woolly', $flagMoment) === ['ok' => false, 'reason' => 'off'],
    'T20: with the flag off the code word answers off');
$checks++;
check($flagOffConnection->profiles === [] && $flagOffConnection->rows === [],
    'T20: with the flag off the code word writes no attempt and no completion');
$checks++;

// --- T21: the answer comparison folds the case ---------------------------------------

[$foldService, , $foldConnection] = $build($flags([
    'HollywoolEngage.config.tasksCodeWord' => 'weiß',
    'HollywoolEngage.config.tasksCodeWordAttemptsPerDay' => 10,
]));
$foldMoment = $now('2026-03-05 12:00:00');
check($foldService->codeword($customer, $channel, 'weisz', $foldMoment) === ['ok' => false, 'reason' => 'wrongWord'],
    'T21: a word with a different letter stays wrong after folding');
$checks++;
check($foldService->codeword($customer, $channel, 'WEISS', $foldMoment) === ['ok' => true, 'recorded' => true],
    'T21: WEISS answers the word weiß');
$checks++;
check($foldService->codeword($customer, $channel, 'Weiß', $foldMoment) === ['ok' => true, 'recorded' => false],
    'T21: Weiß answers too and keeps one completion');
$checks++;
check($foldService->codeword($customer, $channel, 'weiss', $foldMoment) === ['ok' => true, 'recorded' => false],
    'T21: weiss answers too');
$checks++;
check(\count($foldConnection->rows) === 1, 'T21: the four answers keep exactly one completion');
$checks++;

// --- T22: a parameter that is not a string refuses without a warning -----------------

$serviceDouble = new TaskServiceDouble();
$controller = $controllerWith($flags(), $serviceDouble);
$warnings = [];
$previousHandler = set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
    $warnings[] = $message;

    return true;
});
$arrayKeyAnswer = $controller->claim(
    new TasksRequestDouble('shop.example', 'https://shop.example', ['key' => ['order_paid']]),
    new TasksChannelContextDouble($channel, $member),
);
check($arrayKeyAnswer->payload === ['ok' => false, 'reason' => 'nothing'],
    'T22: a key that is an array answers nothing');
$checks++;
$arrayWordAnswer = $controller->codeword(
    new TasksRequestDouble('shop.example', 'https://shop.example', ['word' => ['woolly']]),
    new TasksChannelContextDouble($channel, $member),
);
check($arrayWordAnswer->payload === ['ok' => false, 'reason' => 'wrongWord'],
    'T22: a word that is an array answers wrongWord');
$checks++;
check($warnings === [], 'T22: no PHP warning was raised behind the array parameters');
$checks++;
$padded = $controller->claim($claimRequest(' ' . str_repeat('a', 64) . ' '), new TasksChannelContextDouble($channel, $member));
check($padded->payload['ok'] === true && \count($serviceDouble->claims) === 1,
    'T22: the key length counts after trim');
$checks++;
$tooLong = $controller->claim($claimRequest(str_repeat('a', 65)), new TasksChannelContextDouble($channel, $member));
check($tooLong->payload === ['ok' => false, 'reason' => 'nothing'],
    'T22: a key longer than 64 after trim answers nothing');
$checks++;
set_error_handler($previousHandler);

// --- T23: the source keeps its guards ------------------------------------------------

$serviceSource = (string) file_get_contents($src . '/Service/TaskService.php');
check(str_contains($serviceSource, 'hash_equals('),
    'T23: the service compares the code word with hash_equals');
$checks++;
[$counterService, , $counterConnection] = $build($flags());
$counterService->codeword($customer, $channel, 'trifle', $now('2026-03-05 12:00:00'));
$counterReads = array_filter(
    $counterConnection->queryLog,
    static fn (string $query): bool => str_contains($query, 'FROM `engage_profile`') && str_contains($query, 'FOR UPDATE'),
);
check($counterReads !== [], 'T23: the attempt counter is read under FOR UPDATE');
$checks++;
[$claimGuardService, , $claimGuardConnection] = $build($flags());
$claimGuardConnection->seedCompletion($customer, 'order_paid', 'once');
$claimGuardService->claim($customer, 'order_paid', $channel, new \Shopware\Core\Framework\Context(), $now('2026-01-01 09:00:00'));
$completionReads = array_filter(
    $claimGuardConnection->queryLog,
    static fn (string $query): bool => str_contains($query, 'FROM `engage_task_completion`') && str_contains($query, 'FOR UPDATE'),
);
check($completionReads !== [], 'T23: the uncollected completions are read under FOR UPDATE');
$checks++;

// --- J3 / I3 / J5: task award port error handling ------------------------------------

$j3Logger = new TasksLoggerDouble();
$j3Port = new TasksPortDouble();
$j3Port->thrown = new \RuntimeException('port boom');
[$j3Service, , $j3Connection] = $build($flags(), $j3Port, null, null, $j3Logger);
$j3Connection->seedCompletion($customer, 'order_paid', 'once');
$j3 = $j3Service->claim($customer, 'order_paid', $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-05 10:00:00'));
check(($j3['ok'] ?? null) === false && ($j3['reason'] ?? '') === 'awardingOff',
    'J3/I3: a port RuntimeException on task claim answers awardingOff');
check(\count($j3Logger->records) === 1 && ($j3Logger->records[0]['level'] ?? '') === 'error',
    'J3/I3: a port RuntimeException on task claim writes exactly one error line');
check(($j3Logger->records[0]['context']['source'] ?? '') === 'task_complete'
    && ($j3Logger->records[0]['context']['exception'] ?? '') === \RuntimeException::class
    && !isset($j3Logger->records[0]['context']['customer']),
    'J3/I3: the error line carries source and exception class without customer data');
check(\count($j3Port->calls) === 1, 'J3/I3: the port was called once');
$j3Row = $j3Connection->rows[hex2bin($customer) . '|order_paid|once'] ?? null;
check($j3Row !== null && $j3Row['reward_status'] === 'pending' && $j3Row['claimed_at'] === null,
    'J3/I3: the completion row stays pending');
$checks++;

// Manual task completion with points follows the same AwardCall path.
$j3ManualConfig = $flags(['HollywoolEngage.config.tasksManual' => 'join_blog|link|https://shop.example/blog|15|Join blog|Blog|Blog|Блог']);
$j3ManualPlan = new \Hollywool\Engage\Service\ManualTaskPlan($j3ManualConfig);
$j3ManualLogger = new TasksLoggerDouble();
$j3ManualPort = new TasksPortDouble();
$j3ManualPort->thrown = new \RuntimeException('manual port boom');
[$j3ManualService, , $j3ManualConnection] = $build($j3ManualConfig, $j3ManualPort, null, $j3ManualPlan, $j3ManualLogger);
$j3ManualService->done($customer, 'join_blog', $channel, $now('2026-03-05 10:00:00'));
$j3Manual = $j3ManualService->claim($customer, 'join_blog', $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-05 10:01:00'));
check(($j3Manual['ok'] ?? null) === false && ($j3Manual['reason'] ?? '') === 'awardingOff',
    'J3/I3: a port RuntimeException on manual task claim answers awardingOff');
check(\count($j3ManualLogger->records) === 1 && ($j3ManualLogger->records[0]['level'] ?? '') === 'error',
    'J3/I3: manual task port error writes exactly one error line');
check(\count($j3ManualPort->calls) === 1, 'J3/I3: manual task port was called once');
$j3ManualRow = $j3ManualConnection->rows[hex2bin($customer) . '|join_blog|once'] ?? null;
check($j3ManualRow !== null && $j3ManualRow['reward_status'] === 'pending',
    'J3/I3: manual task row stays pending');
$checks++;

$j5Logger = new TasksLoggerDouble();
$j5Port = new TasksPortDouble();
$j5Port->thrown = new \Doctrine\DBAL\Exception\DeadlockException('deadlock');
[$j5Service, , $j5Connection] = $build($flags(), $j5Port, null, null, $j5Logger);
$j5Connection->seedCompletion($customer, 'order_paid', 'once');
$j5Caught = false;
try {
    $j5Service->claim($customer, 'order_paid', $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-05 10:00:00'));
} catch (\Doctrine\DBAL\Exception\DeadlockException) {
    $j5Caught = true;
}
check($j5Caught && $j5Logger->records === [] && \count($j5Port->calls) === 1,
    'J5: a task DeadlockException climbs out with no error log');
$j5Row = $j5Connection->rows[hex2bin($customer) . '|order_paid|once'] ?? null;
check($j5Row !== null && $j5Row['reward_status'] === 'pending',
    'J5: a task DeadlockException leaves the row pending');
$checks++;

// --- D10: record() does not write when awarding is off (S-INT3) ----------------------

[$d10Service, , $d10Connection] = $build($flags(['HollywoolEngage.config.awarding' => false]));
check($d10Service->record($channel, $customer, 'order_paid', 'once', $now('2026-03-05 10:00:00')) === false,
    'D10: record(order_paid) returns false when awarding is off');
check($d10Connection->rows === [],
    'D10: record(order_paid) writes no row when awarding is off');
[$d10ZeroService, , $d10ZeroConnection] = $build($flags([
    'HollywoolEngage.config.awarding' => false,
    'HollywoolEngage.config.tasksPointsOrderPaid' => 0,
    'HollywoolEngage.config.tasksPointsDailyVisit' => 0,
]));
check($d10ZeroService->record($channel, $customer, 'order_paid', 'once', $now('2026-03-05 10:00:00')) === false
    && $d10ZeroConnection->rows === [],
    'D10: zero-points task returns false without throwing when awarding is off');
check($d10ZeroService->recordDailyVisit($customer, $channel, $now('2026-03-05 10:00:00')) === false
    && $d10ZeroConnection->rows === [],
    'D16/D10: recordDailyVisit with zero points and awarding off returns false without writing');
$checks++;

// --- D17: codeword and manual done refuse with awardingOff when awarding is off (S-INT4)

[$d17Service, , $d17Connection] = $build($flags([
    'HollywoolEngage.config.awarding' => false,
    'HollywoolEngage.config.tasksCodeWordAttemptsPerDay' => 1,
]));
$d17CodeOff = $d17Service->codeword($customer, $channel, 'woolly', $now('2026-03-05 10:00:00'));
check($d17CodeOff === ['ok' => false, 'reason' => 'awardingOff'],
    'D17: codeword with awarding off answers awardingOff');
check($d17Connection->profiles === [] && $d17Connection->rows === [],
    'D17: codeword with awarding off spends no attempt and writes no completion');

[$d17RepeatService, , $d17RepeatConnection] = $build($flags([
    'HollywoolEngage.config.awarding' => true,
    'HollywoolEngage.config.tasksCodeWordAttemptsPerDay' => 3,
]));
$d17First = $d17RepeatService->codeword($customer, $channel, 'woolly', $now('2026-03-05 10:00:00'));
$d17Second = $d17RepeatService->codeword($customer, $channel, 'woolly', $now('2026-03-05 10:01:00'));
$d17State = $d17RepeatService->state($customer, $channel, $now('2026-03-05 10:02:00'));
$d17CodeCard = null;
foreach ($d17State['tasks'] as $d17Card) {
    if ($d17Card['key'] === 'codeword') {
        $d17CodeCard = $d17Card;
    }
}
check($d17First === ['ok' => true, 'recorded' => true]
    && $d17Second === ['ok' => true, 'recorded' => false]
    && ($d17CodeCard['status'] ?? '') === 'claimable',
    'D17: repeat codeword after recorded attempt gives recorded false and claimable reward state');
$checks++;

// --- D18: repeat right codeword on last allowed attempt recovers reward state (S-INT5)

[$d18Service, , $d18Connection] = $build($flags([
    'HollywoolEngage.config.awarding' => true,
    'HollywoolEngage.config.tasksCodeWordAttemptsPerDay' => 1,
]));
$d18Moment = $now('2026-03-05 10:00:00');
$d18First = $d18Service->codeword($customer, $channel, 'woolly', $d18Moment);
$d18Repeat = $d18Service->codeword($customer, $channel, 'WOOLLY', $now('2026-03-05 10:01:00'));
$d18Profile = $d18Connection->profiles[hex2bin($customer)] ?? [];
$d18State = $d18Service->state($customer, $channel, $now('2026-03-05 10:02:00'));
$d18Card = null;
foreach ($d18State['tasks'] as $d18Entry) {
    if ($d18Entry['key'] === 'codeword') {
        $d18Card = $d18Entry;
    }
}
check($d18First === ['ok' => true, 'recorded' => true]
    && $d18Repeat === ['ok' => true, 'recorded' => false]
    && ($d18Profile['code_attempts'] ?? 0) === 1
    && ($d18Card['status'] ?? '') === 'claimable'
    && ($d18Card['pending'] ?? 0) === 1,
    'D18: repeat right codeword on last attempt returns recorded false without attemptsOver or extra attempt');
$d18Wrong = $d18Service->codeword($customer, $channel, 'wrong', $now('2026-03-05 10:03:00'));
check($d18Wrong === ['ok' => false, 'reason' => 'attemptsOver']
    && ($d18Connection->profiles[hex2bin($customer)]['code_attempts'] ?? 0) === 1,
    'D18: wrong word after last attempt still refuses with attemptsOver');
$d18Claim = $d18Service->claim($customer, 'codeword', $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-05 10:04:00'));
$d18AfterClaim = $d18Service->codeword($customer, $channel, 'woolly', $now('2026-03-05 10:05:00'));
check(($d18Claim['ok'] ?? null) === true && $d18AfterClaim === ['ok' => false, 'reason' => 'attemptsOver'],
    'D18: after reward is claimed, repeat on exhausted limit returns attemptsOver');
$checks++;

report($checks);
