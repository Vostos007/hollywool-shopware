<?php declare(strict_types=1);

/**
 * Engage task events self-test (order S3-B2): the progress sources of the club tasks
 * on stubs, no Shopware vendor needed. Framework classes come from FrameworkStubs.php
 * (RetryableTransaction from CalendarStubs.php); the config store, the connection, the
 * service doubles, the award port, the logger and the translator are this file's own
 * doubles.
 *
 * E1. A paid order with 0 points: record answers false, no row, no exception, no
 *     warning in the log.
 * E2. The same for the review.
 * E3. syncNewsletter: an opt-in subscription records and answers true, a direct one
 *     too; not-set, opt-out and a foreign channel answer false without a row; the
 *     second call answers false (repeat) and writes no second row; the tasks flag
 *     off answers false without any query.
 * E4. The page state (hw_engage_tasks): the newsletter sync runs there first, the
 *     card turns claimable and after the claim done.
 * E5. Birthdays: a customer whose bound channel has the tasks flag off is skipped;
 *     0 birthday points skip the customer too; the run as a whole does not crash.
 * E6. Batches: more customers than the batch size, all processed, ascending id
 *     order, the query carries the id cursor and the ascending order.
 * E7. Daylight saving: the day comes from the configured zone; across the 2025
 *     Berlin spring change no birthday day is skipped (28, 29, 30 and 31 March).
 * E8. The 29th of February: in a common year the 1st of March covers them, the
 *     28th of February does not; in a leap year only the real 1st of March does.
 * E9. The handler: handled messages, one recordBirthdays call per run, a service
 *     exception reaches out of __invoke and marks the task failed; with
 *     shouldRescheduleOnFailure the exception is swallowed and the error log
 *     received an entry.
 * E10. The task interval is 21600 and the registry row names the same interval.
 * E11. The order customer stub answers ?string; an order without a customer gives
 *      no records and no warnings.
 * E12. awarding: with club and awarding on and the tasks flag off it answers true;
 *      with the club flag off it answers false.
 * E13. The listener keeps exactly two subscriptions, the newsletter handler is gone
 *      and src/ names neither newsletter event class.
 * E14. The page state function answers the task state for a member without an error.
 * E15. The channel context stub carries the language info: a name and a locale code.
 * V1. A paid order writes one order_paid completion with the once reference, pending.
 * V2. A second paid order of the same customer writes nothing: one row stays.
 * V4. A sent review writes one review completion with the once reference.
 * V6. The task service throws in each of the two handlers: nothing comes out, the
 *     logger holds exactly one warning with the task type.
 * V8. The review subscription uses the string event name, not the event class name.
 * V16. Hygiene: src/ names no loyalty plugin, services.xml names no loyalty at all.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageTaskEventsSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\RefusingAwardPort;
use Hollywool\Engage\ScheduledTask\EngageBirthdayTask;
use Hollywool\Engage\ScheduledTask\EngageBirthdayTaskHandler;
use Hollywool\Engage\Service\CalendarService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Service\TaskCatalog;
use Hollywool\Engage\Service\TaskService;
use Hollywool\Engage\Storefront\Twig\EngageTwigExtension;
use Hollywool\Engage\Subscriber\TaskEventSubscriber;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Event\OrderStateMachineStateChangeEvent;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Product\SalesChannel\Review\Event\ReviewFormEvent;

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
    'Award/PromotionPrizeIssuer.php',
    'Award/RefusingAwardPort.php',
    'Service/EngageConfig.php',
    'Service/ProfileStore.php',
    'Service/TaskCatalog.php',
    'Service/TaskClaimRefused.php',
    'Service/TaskService.php',
    'Service/CalendarService.php',
    'ScheduledTask/EngageBirthdayTask.php',
    'ScheduledTask/EngageBirthdayTaskHandler.php',
    'Subscriber/TaskEventSubscriber.php',
    'Storefront/Twig/EngageTwigExtension.php',
] as $file) {
    require $src . '/' . $file;
}

$checks = 0;

// --- Doubles -------------------------------------------------------------------------

/**
 * System config stand-in over the global scope and per channel overrides. The
 * scheduled task and the listeners read no concrete channel, the birthdays do.
 */
final class EventsConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
{
    public function __construct(private readonly array $values = [])
    {
        parent::__construct($values);
    }

    public function getBool(string $key, ?string $salesChannelId): bool
    {
        return (bool) ($this->values[$salesChannelId][$key] ?? $this->values['global'][$key] ?? false);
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

/**
 * Connection double without a database. Serves three query families, each honouring
 * only the conditions it finds in the SQL text, so a dropped filter changes what
 * comes back: the birthday query reads the seeded customers (cursor, month and day,
 * the 29th of February branch and the order direction all come from the SQL), the
 * newsletter lookup reads the seeded subscriptions (email, channel and status
 * filters from the SQL) and the completion reads serve the claim and the page
 * state. A birthday query whose first row repeats marks a runaway batch and stops
 * instead of spinning forever.
 */
final class EventsConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var list<array{id: string, bound_sales_channel_id: ?string, birthday: string}> */
    public array $customers = [];
    /** @var list<array{0: string, 1: string, 2: string}> email, channel bytes, status */
    public array $newsletter = [];
    /** @var array<string, array<string, mixed>> completions keyed customer|task|reference */
    public array $rows = [];
    /** @var array<string, array<string, mixed>> participation rows keyed customer bytes */
    public array $profiles = [];
    public int $customerQueries = 0;
    /** @var list<string> */
    public array $queryLog = [];
    private ?string $lastBatchStart = null;

    public function __construct()
    {
    }

    public function transactional(\Closure $closure): mixed
    {
        $rows = $this->rows;
        try {
            return $closure($this);
        } catch (\Throwable $error) {
            $this->rows = $rows;
            throw $error;
        }
    }

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $this->queryLog[] = $query;
        if (!str_contains($query, 'FROM `customer`')) {
            return $this->completionsFor($query, $params);
        }
        $useCoalesce = str_contains($query, 'COALESCE(`bound_sales_channel_id`, `sales_channel_id`)');
        if (str_contains($query, 'SELECT DISTINCT')) {
            $seen = [];
            $out = [];
            foreach ($this->customers as $row) {
                $ch = $useCoalesce
                    ? ($row['bound_sales_channel_id'] ?? $row['sales_channel_id'] ?? null)
                    : $row['bound_sales_channel_id'];
                $key = $ch === null ? '__null__' : bin2hex($ch);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = str_contains($query, 'AS `channel_id`')
                    ? ['channel_id' => $ch]
                    : ['bound_sales_channel_id' => $ch];
            }

            return $out;
        }
        $this->customerQueries++;
        $month = (int) $params['m'];
        $day = (int) $params['d'];
        $cursor = str_contains($query, '`id` > :last');
        if ($cursor && ($params['last'] ?? '') === '') {
            $this->lastBatchStart = null;
        }
        $feb29 = str_contains($query, 'DAY(`birthday`) = 29');
        $descending = str_contains($query, 'ORDER BY `id` DESC');
        $allowedChannels = [];
        foreach ($params as $pKey => $pVal) {
            if (str_starts_with((string) $pKey, 'ch')) {
                $allowedChannels[] = (string) $pVal;
            }
        }
        $allowNullChannel = str_contains($query, 'IS NULL');
        $hasChannelFilter = $allowedChannels !== [] || $allowNullChannel;
        $out = [];
        foreach ($this->customers as $row) {
            $ch = $useCoalesce
                ? ($row['bound_sales_channel_id'] ?? $row['sales_channel_id'] ?? null)
                : $row['bound_sales_channel_id'];
            if ($hasChannelFilter) {
                $matchesChannel = ($ch === null && $allowNullChannel)
                    || ($ch !== null && \in_array($ch, $allowedChannels, true));
                if (!$matchesChannel) {
                    continue;
                }
            }
            if ($cursor && $row['id'] <= $params['last']) {
                continue;
            }
            $birthMonth = (int) substr($row['birthday'], 5, 2);
            $birthDay = (int) substr($row['birthday'], 8, 2);
            $hit = ($birthMonth === $month && $birthDay === $day)
                || ($feb29 && $birthMonth === 2 && $birthDay === 29);
            if (!$hit) {
                continue;
            }
            $out[] = str_contains($query, 'AS `channel_id`')
                ? ['id' => $row['id'], 'channel_id' => $ch, 'birthday' => $row['birthday']]
                : $row;
        }
        usort($out, static fn (array $a, array $b): int => $descending
            ? $b['id'] <=> $a['id']
            : $a['id'] <=> $b['id']);
        if (str_contains($query, 'LIMIT 500') && \count($out) > 500) {
            $out = \array_slice($out, 0, 500);
        }
        $start = $out === [] ? null : $out[0]['id'];
        if ($start !== null && $this->lastBatchStart === $start) {
            throw new \RuntimeException('the birthday query did not advance past its first row');
        }
        $this->lastBatchStart = $start;

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function completionsFor(string $query, array $params): array
    {
        if (str_contains($query, 'GROUP BY')) {
            $totals = [];
            foreach ($this->rows as $key => $row) {
                [$customer, $taskKey] = explode('|', $key, 3);
                if ($customer !== $params['c']) {
                    continue;
                }
                $status = (string) $row['reward_status'];
                $totals[$taskKey][$status] = ($totals[$taskKey][$status] ?? 0) + 1;
            }
            $out = [];
            foreach ($totals as $taskKey => $statuses) {
                foreach ($statuses as $status => $total) {
                    $out[] = ['task_key' => $taskKey, 'reward_status' => $status, 'total' => $total];
                }
            }

            return $out;
        }
        $out = [];
        foreach ($this->rows as $key => $row) {
            [$customer, $taskKey, $reference] = explode('|', $key, 3);
            if ($customer !== $params['c'] || $taskKey !== $params['k'] || $row['reward_status'] !== 'pending') {
                continue;
            }
            $out[] = ['id' => (string) $row['id'], 'reference' => $reference, 'completed_at' => (string) $row['completed_at']];
        }
        usort($out, static fn (array $a, array $b): int => [$a['completed_at'], $a['id']] <=> [$b['completed_at'], $b['id']]);

        return $out;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        $this->queryLog[] = $query;

        return $this->profiles[$params['c']] ?? false;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        $this->queryLog[] = $query;
        foreach ($this->newsletter as [$email, $channel, $status]) {
            if (str_contains($query, '`email` = :email') && $email !== $params['email']) {
                continue;
            }
            if (str_contains($query, '`sales_channel_id` = :channel') && $channel !== $params['channel']) {
                continue;
            }
            if (str_contains($query, 'IN (:optin, :direct)')
                && !\in_array($status, [$params['optin'], $params['direct']], true)) {
                continue;
            }

            return 1;
        }

        return false;
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        if (str_starts_with($sql, 'INSERT IGNORE INTO `engage_task_completion`')) {
            $key = $params['c'] . '|' . $params['k'] . '|' . $params['r'];
            if (isset($this->rows[$key])) {
                return 0;
            }
            $this->rows[$key] = [
                'id' => (string) $params['id'],
                'reward_status' => 'pending',
                'reward_key' => null,
                'claimed_at' => null,
                'completed_at' => (string) $params['n'],
            ];

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_task_completion`')) {
            foreach ($this->rows as $key => $row) {
                if ($row['id'] !== (string) $params['id'] || $row['reward_status'] !== 'pending') {
                    continue;
                }
                $this->rows[$key] = [
                    'id' => $row['id'],
                    'reward_status' => 'claimed',
                    'reward_key' => (string) $params['rk'],
                    'claimed_at' => (string) $params['n'],
                    'completed_at' => $row['completed_at'],
                ];

                return 1;
            }

            return 0;
        }

        return 0;
    }

    public function seedCustomer(string $hexId, ?string $hexChannel, string $birthday, ?string $hexSalesChannel = null): void
    {
        $this->customers[] = [
            'id' => hex2bin($hexId),
            'bound_sales_channel_id' => $hexChannel === null ? null : hex2bin($hexChannel),
            'sales_channel_id' => $hexSalesChannel === null ? null : hex2bin($hexSalesChannel),
            'birthday' => $birthday,
        ];
    }
}

final class EventsTranslatorDouble implements \Symfony\Contracts\Translation\TranslatorInterface
{
    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        return '[t] ' . $id;
    }
}

/** Logger stand-in: keeps every entry so the self-test counts warnings and errors. */
final class EventsLoggerDouble implements \Psr\Log\LoggerInterface
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $entries = [];

    private function put(string $level, string $message, array $context): void
    {
        $this->entries[] = ['level' => $level, 'message' => $message, 'context' => $context];
    }

    public function emergency(string|\Stringable $message, array $context = []): void
    {
        $this->put('emergency', (string) $message, $context);
    }

    public function alert(string|\Stringable $message, array $context = []): void
    {
        $this->put('alert', (string) $message, $context);
    }

    public function critical(string|\Stringable $message, array $context = []): void
    {
        $this->put('critical', (string) $message, $context);
    }

    public function error(string|\Stringable $message, array $context = []): void
    {
        $this->put('error', (string) $message, $context);
    }

    public function warning(string|\Stringable $message, array $context = []): void
    {
        $this->put('warning', (string) $message, $context);
    }

    public function notice(string|\Stringable $message, array $context = []): void
    {
        $this->put('notice', (string) $message, $context);
    }

    public function info(string|\Stringable $message, array $context = []): void
    {
        $this->put('info', (string) $message, $context);
    }

    public function debug(string|\Stringable $message, array $context = []): void
    {
        $this->put('debug', (string) $message, $context);
    }

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->put((string) $level, (string) $message, $context);
    }

    /** @return list<array{level: string, message: string, context: array<string, mixed>}> */
    public function level(string $level): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn (array $entry): bool => $entry['level'] === $level,
        ));
    }
}

/** Task service stand-in for the containment checks and the handler checks. */
final class EventsServiceDouble extends TaskService
{
    /** @var list<array<string, mixed>> */
    public array $records = [];
    public ?\Throwable $recordThrow = null;
    public int $birthdayCalls = 0;
    public ?\Throwable $birthdayThrow = null;

    public function __construct(EventsConfigDouble $config)
    {
        $engage = new EngageConfig($config);
        parent::__construct(
            $engage,
            new TaskCatalog($engage),
            new ProfileStore(new EventsConnectionDouble()),
            new RefusingAwardPort(),
            new EventsConnectionDouble(),
            new EventsTranslatorDouble(),
        );
    }

    public function record(string $salesChannelId, string $customerId, string $taskKey, string $reference, \DateTimeImmutable $now): bool
    {
        if ($this->recordThrow !== null) {
            throw $this->recordThrow;
        }
        $this->records[] = [
            'channel' => $salesChannelId,
            'customer' => $customerId,
            'task' => $taskKey,
            'reference' => $reference,
        ];

        return true;
    }

    public function recordBirthdays(\Shopware\Core\Framework\Context $context, \DateTimeImmutable $now): int
    {
        $this->birthdayCalls++;
        if ($this->birthdayThrow !== null) {
            throw $this->birthdayThrow;
        }

        return 0;
    }
}

/** Task service spy: counts record() calls, so a skip in the birthday loop can
 * be told from a write swallowed deeper inside record() itself (E5). */
final class EventsRecordSpyService extends TaskService
{
    public int $recordCalls = 0;

    public function __construct(EngageConfig $config, TaskCatalog $catalog, ProfileStore $profiles, AwardPort $awards, \Doctrine\DBAL\Connection $connection, \Symfony\Contracts\Translation\TranslatorInterface $translator)
    {
        parent::__construct($config, $catalog, $profiles, $awards, $connection, $translator);
    }

    public function record(string $salesChannelId, string $customerId, string $taskKey, string $reference, \DateTimeImmutable $now): bool
    {
        $this->recordCalls++;

        return parent::record($salesChannelId, $customerId, $taskKey, $reference, $now);
    }
}

/** Award port stand-in that always awards, for the claim on the page state. */
final class EventsAwardDouble implements AwardPort
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, \Shopware\Core\Framework\Context $context, array $payload = []): bool
    {
        $this->calls[] = ['customer' => $customerId, 'key' => $actionKey, 'reference' => $referenceId, 'points' => $points];

        return true;
    }
}

/** Club member stand-in for the Twig extension: id, email, not a guest. */
final class EventsMemberStub
{
    public function __construct(private readonly string $id, private readonly string $email)
    {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getGuest(): bool
    {
        return false;
    }
}

/** A task message that must not reschedule on failure, for the failed status. */
final class EventsNoRescheduleTask extends \Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'events.test.task';
    }

    public static function getDefaultInterval(): int
    {
        return 60;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return false;
    }
}

// --- Helpers -------------------------------------------------------------------------

$globalValues = [
    'HollywoolEngage.config.club' => true,
    'HollywoolEngage.config.tasks' => true,
    'HollywoolEngage.config.awarding' => true,
    'HollywoolEngage.config.tasksPointsOrderPaid' => 10,
    'HollywoolEngage.config.tasksPointsReview' => 5,
    'HollywoolEngage.config.tasksPointsNewsletter' => 5,
    'HollywoolEngage.config.tasksPointsBirthday' => 20,
    'HollywoolEngage.config.timeZone' => 'UTC',
];

$flags = static function (array $overrides = []) use ($globalValues): EventsConfigDouble {
    return new EventsConfigDouble(['global' => array_merge($globalValues, $overrides)]);
};

/** A real task service behind the subscriber, with its own connection double. */
$build = static function (EventsConfigDouble $config, ?AwardPort $port = null): array {
    $connection = new EventsConnectionDouble();
    $engage = new EngageConfig($config);
    $service = new TaskService(
        $engage,
        new TaskCatalog($engage),
        new ProfileStore(new EventsConnectionDouble()),
        $port ?? new RefusingAwardPort(),
        $connection,
        new EventsTranslatorDouble(),
    );
    $logger = new EventsLoggerDouble();
    $subscriber = new TaskEventSubscriber($service, $logger);

    return [$subscriber, $service, $connection, $logger];
};

/** The same wiring as build(), but the service counts its own record() calls. */
$buildSpy = static function (EventsConfigDouble $config, EventsConnectionDouble $connection): EventsRecordSpyService {
    $engage = new EngageConfig($config);

    return new EventsRecordSpyService(
        $engage,
        new TaskCatalog($engage),
        new ProfileStore(new EventsConnectionDouble()),
        new RefusingAwardPort(),
        $connection,
        new EventsTranslatorDouble(),
    );
};

$now = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);
$hexA = str_repeat('11', 16);
$hexB = str_repeat('22', 16);
$hexC = str_repeat('33', 16);
$hexD = str_repeat('44', 16);
$hexChA = str_repeat('dd', 16);
$hexChB = str_repeat('ee', 16);
$memberEmail = 'member@shop.example';
$optIn = \Shopware\Core\Content\Newsletter\SalesChannel\NewsletterSubscribeRoute::STATUS_OPT_IN;
$direct = \Shopware\Core\Content\Newsletter\SalesChannel\NewsletterSubscribeRoute::STATUS_DIRECT;
$notSet = \Shopware\Core\Content\Newsletter\SalesChannel\NewsletterSubscribeRoute::STATUS_NOT_SET;
$optOut = \Shopware\Core\Content\Newsletter\SalesChannel\NewsletterSubscribeRoute::STATUS_OPT_OUT;

$paidEvent = static fn (?string $customerId): OrderStateMachineStateChangeEvent => new OrderStateMachineStateChangeEvent(
    new OrderEntity($customerId === null ? null : new OrderCustomerEntity($customerId), $channel),
);

// --- V1: a paid order writes one completion ------------------------------------------

[$subscriber, $service, $connection, $logger] = $build($flags());
$subscriber->onOrderPaid($paidEvent($customer));
$row = $connection->rows[hex2bin($customer) . '|order_paid|once'] ?? null;
check($row !== null && $row['reward_status'] === 'pending',
    'V1: a paid order writes an order_paid completion with the once reference, pending');
$checks++;

// --- V2: the second paid order writes nothing ----------------------------------------

$subscriber->onOrderPaid($paidEvent($customer));
check(\count($connection->rows) === 1, 'V2: the second paid order keeps exactly one row');
$checks++;

// --- V4: a sent review ----------------------------------------------------------------

[$subscriber, $service, $connection, $logger] = $build($flags());
$subscriber->onReview(new ReviewFormEvent($customer, $channel));
$row = $connection->rows[hex2bin($customer) . '|review|once'] ?? null;
check($row !== null && $row['reward_status'] === 'pending',
    'V4: a sent review writes a review completion with the once reference, pending');
$checks++;

// --- E1: zero points for the paid order ----------------------------------------------

[$subscriber, $service, $connection, $logger] = $build($flags(['HollywoolEngage.config.tasksPointsOrderPaid' => 0]));
check($service->record($channel, $customer, 'order_paid', 'once', $now('2026-03-05 09:00:00')) === false,
    'E1: with 0 points record answers false');
$checks++;
$subscriber->onOrderPaid($paidEvent($customer));
check($connection->rows === [] && $logger->level('warning') === [],
    'E1: a paid order with 0 points writes no row and warns never');
$checks++;

// --- E2: zero points for the review ---------------------------------------------------

[$subscriber, $service, $connection, $logger] = $build($flags(['HollywoolEngage.config.tasksPointsReview' => 0]));
check($service->record($channel, $customer, 'review', 'once', $now('2026-03-05 09:00:00')) === false,
    'E2: with 0 points the review answers false');
$checks++;
$subscriber->onReview(new ReviewFormEvent($customer, $channel));
check($connection->rows === [] && $logger->level('warning') === [],
    'E2: a review with 0 points writes no row and warns never');
$checks++;

// --- E3: the newsletter completion comes from the member lookup -----------------------

[$subscriber, $service, $connection, $logger] = $build($flags());
$connection->newsletter = [[$memberEmail, hex2bin($channel), $optIn]];
check($service->syncNewsletter($customer, $memberEmail, $channel, $now('2026-03-05 09:00:00')) === true,
    'E3: an opt-in subscription records the completion');
$checks++;
check(isset($connection->rows[hex2bin($customer) . '|newsletter|once']),
    'E3: the newsletter completion carries the once reference');
$checks++;
check($service->syncNewsletter($customer, $memberEmail, $channel, $now('2026-03-05 09:05:00')) === false
    && \count($connection->rows) === 1,
    'E3: the second lookup answers false and writes no second row');
$checks++;

[$subscriber, $service, $connection, $logger] = $build($flags());
$connection->newsletter = [[$memberEmail, hex2bin($channel), $direct]];
check($service->syncNewsletter($customer, $memberEmail, $channel, $now('2026-03-05 09:00:00')) === true
    && isset($connection->rows[hex2bin($customer) . '|newsletter|once']),
    'E3: a direct subscription records the completion too');
$checks++;

foreach ([$notSet, $optOut] as $status) {
    [$subscriber, $service, $connection, $logger] = $build($flags());
    $connection->newsletter = [[$memberEmail, hex2bin($channel), $status]];
    check($service->syncNewsletter($customer, $memberEmail, $channel, $now('2026-03-05 09:00:00')) === false
        && $connection->rows === [],
        "E3: a $status subscription records nothing");
    $checks++;
}

[$subscriber, $service, $connection, $logger] = $build($flags());
$connection->newsletter = [[$memberEmail, hex2bin($hexChB), $optIn]];
check($service->syncNewsletter($customer, $memberEmail, $channel, $now('2026-03-05 09:00:00')) === false
    && $connection->rows === [],
    'E3: a subscription on a foreign channel records nothing');
$checks++;

[$subscriber, $service, $connection, $logger] = $build($flags(['HollywoolEngage.config.tasks' => false]));
$connection->newsletter = [[$memberEmail, hex2bin($channel), $optIn]];
check($service->syncNewsletter($customer, $memberEmail, $channel, $now('2026-03-05 09:00:00')) === false
    && $connection->queryLog === [],
    'E3: the tasks flag off answers false before any query');
$checks++;

// --- E4: the page state syncs the newsletter first ------------------------------------

$config = $flags(['HollywoolEngage.config.awarding' => true]);
[, $service, $connection, $logger] = $build($config, new EventsAwardDouble());
$connection->newsletter = [[$memberEmail, hex2bin($channel), $optIn]];
$extension = new EngageTwigExtension(
    new EngageConfig($config),
    new CalendarService(
        new EngageConfig($config),
        new RefusingAwardPort(),
        new EventsConnectionDouble(),
        new \Hollywool\Engage\Award\PromotionPrizeIssuer(
            new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
        ),
    ),
    $service,
);
$tasksFunction = null;
foreach ($extension->getFunctions() as $function) {
    if ($function->name === 'hw_engage_tasks') {
        $tasksFunction = $function->callable;
    }
}
check($tasksFunction !== null, 'E4: the hw_engage_tasks function exists');
$checks++;
$state = $tasksFunction(new \Shopware\Core\System\SalesChannel\SalesChannelContext($channel, new EventsMemberStub($customer, $memberEmail)));
$byKey = [];
foreach ($state['tasks'] as $card) {
    $byKey[$card['key']] = $card;
}
check(($byKey['newsletter']['status'] ?? '') === 'claimable' && ($byKey['newsletter']['pending'] ?? 0) === 1,
    'E4: after the page state the newsletter task stands claimable');
$checks++;
$answer = $service->claim($customer, 'newsletter', $channel, new \Shopware\Core\Framework\Context(), $now('2026-03-05 09:01:00'));
check($answer['ok'] === true && ($answer['repeat'] ?? true) === false,
    'E4: the synced completion is collectable');
$checks++;
$state = $tasksFunction(new \Shopware\Core\System\SalesChannel\SalesChannelContext($channel, new EventsMemberStub($customer, $memberEmail)));
$byKey = [];
foreach ($state['tasks'] as $card) {
    $byKey[$card['key']] = $card;
}
check(($byKey['newsletter']['status'] ?? '') === 'done',
    'E4: after the claim the newsletter task stands done');
$checks++;

// --- V6: a failing task service stays inside the listener -----------------------------

$double = new EventsServiceDouble($flags());
$double->recordThrow = new \RuntimeException('listener boom');
$logger = new EventsLoggerDouble();
$subscriber = new TaskEventSubscriber($double, $logger);
$cases = [
    'order_paid' => static fn () => $subscriber->onOrderPaid($paidEvent($customer)),
    'review' => static fn () => $subscriber->onReview(new ReviewFormEvent($customer, $channel)),
];
$expectedWarnings = 0;
foreach ($cases as $type => $call) {
    try {
        $call();
        check(true, '');
    } catch (\Throwable) {
        check(false, "V6: the $type handler must not let the exception out");
    }
    $checks++;
    $expectedWarnings++;
    $warnings = $logger->level('warning');
    $last = $warnings ? $warnings[\count($warnings) - 1] : null;
    check(\count($warnings) === $expectedWarnings && ($last['context'] ?? []) === ['task' => $type, 'exception' => \RuntimeException::class],
        "V6: the $type failure lands as one warning carrying only the task key and exception class");
    $checks++;
}

// --- E13: the subscription table ------------------------------------------------------

$events = TaskEventSubscriber::getSubscribedEvents();
check($events === [
    'state_enter.order_transaction.state.paid' => 'onOrderPaid',
    ReviewFormEvent::EVENT_NAME => 'onReview',
], 'E13: the listener keeps exactly the two documented pairs');
$checks++;
check(method_exists(TaskEventSubscriber::class, 'onOrderPaid')
    && method_exists(TaskEventSubscriber::class, 'onReview'),
    'E13: the two handlers exist');
$checks++;
check(!method_exists(TaskEventSubscriber::class, 'onNewsletter'),
    'E13: the newsletter handler is gone');
$checks++;
$srcScan = '';
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile()) {
        $srcScan .= (string) file_get_contents($file->getPathname());
    }
}
check(!str_contains($srcScan, 'NewsletterConfirmEvent') && !str_contains($srcScan, 'NewsletterRecipientEntity'),
    'E13: src/ names neither the newsletter event nor the recipient entity');
$checks++;

// --- E14: the page state answers the task state for a member ---------------------------

[, $service] = $build($flags());
$extension = new EngageTwigExtension(
    new EngageConfig($flags()),
    new CalendarService(
        new EngageConfig($flags()),
        new RefusingAwardPort(),
        new EventsConnectionDouble(),
        new \Hollywool\Engage\Award\PromotionPrizeIssuer(
            new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
        ),
    ),
    $service,
);
$tasksFunction = null;
foreach ($extension->getFunctions() as $function) {
    if ($function->name === 'hw_engage_tasks') {
        $tasksFunction = $function->callable;
    }
}
$state = $tasksFunction(new \Shopware\Core\System\SalesChannel\SalesChannelContext($channel, new EventsMemberStub($customer, $memberEmail)));
check(($state['enabled'] ?? null) === true
    && array_column($state['tasks'] ?? [], 'key') === ['order_paid', 'review', 'newsletter', 'birthday']
    && \array_key_exists('awarding', $state),
    'E14: the tasks function answers the task state for a member without an error');
$checks++;

// --- E15: the channel context stub carries the language info ---------------------------

$language = (new \Shopware\Core\System\SalesChannel\SalesChannelContext($channel))->getLanguageInfo();
check($language instanceof \Shopware\Core\System\SalesChannel\Context\LanguageInfo
    && $language->name === 'English'
    && $language->localeCode === 'en-GB',
    'E15: the context stub answers the language name and locale code');
$checks++;

// --- V8: the review subscription goes by the string name ------------------------------

$subSrc = (string) file_get_contents($src . '/Subscriber/TaskEventSubscriber.php');
check(str_contains($subSrc, 'ReviewFormEvent::EVENT_NAME')
    && !str_contains($subSrc, 'ReviewFormEvent::class'),
    'V8: the review subscription uses the string event name, not the class name');
$checks++;

// --- E11: an order without a customer -------------------------------------------------

$allowsNull = (new \ReflectionMethod(OrderCustomerEntity::class, 'getCustomerId'))
    ->getReturnType()
    ?->allowsNull();
check($allowsNull === true, 'E11: the order customer stub answers ?string');
$checks++;
[$subscriber, $service, $connection, $logger] = $build($flags());
$subscriber->onOrderPaid($paidEvent(null));
check($connection->rows === [] && $logger->level('warning') === [],
    'E11: an order with a null order customer writes no row and warns never');
$checks++;
$subscriber->onOrderPaid($paidEvent(''));
check($connection->rows === [] && $logger->level('warning') === [],
    'E11: an order with an empty customer id writes no row and warns never');
$checks++;

// --- V9/E5: the birthdays of today, on the bound channels -----------------------------

$config = $flags();
[, $service, $connection, $logger] = $build($config);
$connection->seedCustomer($hexA, $hexChA, '1990-03-05');
$connection->seedCustomer($hexB, $hexChB, '1980-03-05');
$connection->seedCustomer($hexC, $hexChA, '1975-03-06');
$created = $service->recordBirthdays(new \Shopware\Core\Framework\Context(), $now('2026-03-05 12:00:00'));
check($created === 2
    && isset($connection->rows[hex2bin($hexA) . '|birthday|2026'])
    && isset($connection->rows[hex2bin($hexB) . '|birthday|2026'])
    && !isset($connection->rows[hex2bin($hexC) . '|birthday|2026']),
    'E5: only the customers born today get a completion, with the year reference');
$checks++;

$config = new EventsConfigDouble([
    'global' => $globalValues,
    $hexChA => ['HollywoolEngage.config.tasks' => false],
]);
[, $service, $connection, $logger] = $build($config);
$connection->seedCustomer($hexA, $hexChA, '1990-03-05');
$created = $service->recordBirthdays(new \Shopware\Core\Framework\Context(), $now('2026-03-05 12:00:00'));
check($created === 0 && $connection->rows === [] && $logger->level('warning') === [],
    'E5: the tasks flag off in the bound channel skips the customer without a warning');
$checks++;
$spyConnection = new EventsConnectionDouble();
$spyConnection->seedCustomer($hexA, $hexChA, '1990-03-05');
$spy = $buildSpy($config, $spyConnection);
$created = $spy->recordBirthdays(new \Shopware\Core\Framework\Context(), $now('2026-03-05 12:00:00'));
check($created === 0 && $spyConnection->rows === [] && $spy->recordCalls === 0,
    'E5: the flag off skip happens before record() is even attempted');
$checks++;

$config = new EventsConfigDouble([
    'global' => $globalValues,
    $hexChA => ['HollywoolEngage.config.tasksPointsBirthday' => 0],
]);
[, $service, $connection, $logger] = $build($config);
$connection->seedCustomer($hexA, $hexChA, '1990-03-05');
$created = $service->recordBirthdays(new \Shopware\Core\Framework\Context(), $now('2026-03-05 12:00:00'));
check($created === 0 && $connection->rows === [] && $logger->level('warning') === [],
    'E5: 0 birthday points skip the customer without an exception');
$checks++;
$spyConnection = new EventsConnectionDouble();
$spyConnection->seedCustomer($hexA, $hexChA, '1990-03-05');
$spy = $buildSpy($config, $spyConnection);
$created = $spy->recordBirthdays(new \Shopware\Core\Framework\Context(), $now('2026-03-05 12:00:00'));
check($created === 0 && $spyConnection->rows === [] && $spy->recordCalls === 0,
    'E5: the 0 points skip happens before record() is even attempted');
$checks++;

// --- V10/E6: the birthday query and its batches ---------------------------------------

$birthdayQueries = array_values(array_filter(
    $connection->queryLog,
    static fn (string $sql): bool => str_contains($sql, 'MONTH(`birthday`)'),
));
$query = $birthdayQueries[0] ?? '';
check(str_contains($query, '`guest` = 0')
    && str_contains($query, 'MONTH(`birthday`)')
    && str_contains($query, 'DAY(`birthday`)'),
    'V10: the query filters guest = 0 and the birthday month and day');
$checks++;

$config = $flags();
[, $service, $connection, $logger] = $build($config);
for ($i = 0; $i < 1200; $i++) {
    $connection->seedCustomer(str_pad(dechex($i), 32, '0', STR_PAD_LEFT), $hexChA, '1985-03-05');
}
$created = $service->recordBirthdays(new \Shopware\Core\Framework\Context(), $now('2026-03-05 12:00:00'));
check($created === 1200 && \count($connection->rows) === 1200,
    'E6: every batched customer gets a row');
$checks++;
check($connection->customerQueries === 3, 'E6: 1200 customers are read in three queries');
$checks++;
$batchQueries = array_values(array_filter(
    $connection->queryLog,
    static fn (string $sql): bool => str_contains($sql, 'MONTH(`birthday`)'),
));
$batchQuery = $batchQueries[0] ?? '';
check(str_contains($batchQuery, '`id` > :last') && str_contains($batchQuery, 'ORDER BY `id` ASC'),
    'E6: the batch query carries the id cursor and the ascending order');
$checks++;
$firstRow = array_key_first($connection->rows);
check($firstRow === hex2bin(str_pad(dechex(0), 32, '0', STR_PAD_LEFT)) . '|birthday|2026',
    'E6: the processing order follows the ascending ids');
$checks++;

// --- E7: daylight saving, the day comes from the configured zone ----------------------

$birthdayRun = static function (string $moment) use ($flags, $build, $now, $hexA, $hexB, $hexC, $hexD, $hexChA): array {
    $config = $flags(['HollywoolEngage.config.timeZone' => 'Europe/Berlin']);
    [, $service, $connection] = $build($config);
    $connection->seedCustomer($hexA, $hexChA, '1970-03-28');
    $connection->seedCustomer($hexB, $hexChA, '1970-03-29');
    $connection->seedCustomer($hexC, $hexChA, '1970-03-30');
    $connection->seedCustomer($hexD, $hexChA, '1970-03-31');
    $service->recordBirthdays(new \Shopware\Core\Framework\Context(), $now($moment));

    return array_keys($connection->rows);
};
$only = static fn (string $hex): callable => static fn (array $keys): bool => $keys === [hex2bin($hex) . '|birthday|2025'];
check($only($hexA)($birthdayRun('2025-03-28 22:30:00')),
    'E7: 22:30 UTC on the 28th of March is the 28th in Berlin');
$checks++;
check($only($hexB)($birthdayRun('2025-03-29 22:30:00')),
    'E7: the run of the 29th of March processes the birthdays of the 29th');
$checks++;
check($only($hexC)($birthdayRun('2025-03-30 04:30:00')),
    'E7: the morning run after the spring change still covers the 30th');
$checks++;
check($only($hexD)($birthdayRun('2025-03-30 22:30:00')),
    'E7: 22:30 UTC after the spring change is the 31st in Berlin');
$checks++;

// --- E8: the 29th of February ---------------------------------------------------------

$feb29Run = static function (string $moment) use ($flags, $build, $now, $hexA, $hexB, $hexChA): array {
    [, $service, $connection] = $build($flags());
    $connection->seedCustomer($hexA, $hexChA, '1996-02-29');
    $connection->seedCustomer($hexB, $hexChA, '1990-03-01');
    $service->recordBirthdays(new \Shopware\Core\Framework\Context(), $now($moment));

    return array_keys($connection->rows);
};
check($feb29Run('2025-03-01 12:00:00') === [hex2bin($hexA) . '|birthday|2025', hex2bin($hexB) . '|birthday|2025'],
    'E8: the 1st of March of a common year covers the birthdays of the 29th of February');
$checks++;
check($feb29Run('2025-02-28 12:00:00') === [],
    'E8: the 28th of February covers neither of them');
$checks++;
check($feb29Run('2028-03-01 12:00:00') === [hex2bin($hexB) . '|birthday|2028'],
    'E8: in a leap year the 1st of March covers only the real 1st of March');
$checks++;

// --- E9: the scheduled task handler ---------------------------------------------------

check(EngageBirthdayTaskHandler::getHandledMessages() === [EngageBirthdayTask::class],
    'E9: the handler takes the birthday task messages');
$checks++;
$handlerLogger = new EventsLoggerDouble();
$handlerService = new EventsServiceDouble($flags());
$handler = new EngageBirthdayTaskHandler(
    new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(),
    $handlerLogger,
    $handlerService,
);
$handler(new EngageBirthdayTask());
check($handlerService->birthdayCalls === 1
    && ($handler->statuses['hollywool.engage.birthday'] ?? '') === 'done',
    'E9: a run calls the birthday service exactly once and finishes done');
$checks++;
$handlerService->birthdayThrow = new \RuntimeException('birthday boom');
$handler(new EngageBirthdayTask());
check(($handler->statuses['hollywool.engage.birthday'] ?? '') === 'rescheduled'
    && \count($handlerLogger->level('error')) === 1,
    'E9: with rescheduling on the failure is swallowed and the error log got an entry');
$checks++;
$escaped = false;
try {
    $handler(new EventsNoRescheduleTask());
} catch (\RuntimeException) {
    $escaped = true;
}
check($escaped && ($handler->statuses['events.test.task'] ?? '') === 'failed',
    'E9: without rescheduling the exception comes out and the task stands failed');
$checks++;

// --- E10: the interval and the registry row ------------------------------------------

check(EngageBirthdayTask::getTaskName() === 'hollywool.engage.birthday'
    && EngageBirthdayTask::getDefaultInterval() === 21600,
    'E10: the birthday task runs every 21600 seconds');
$checks++;
$registryPath = dirname(__DIR__, 6) . '/docs/kb/CRON_REGISTRY.md';
if (is_file($registryPath)) {
    $registryLine = '';
    foreach (file($registryPath) ?: [] as $line) {
        if (str_contains((string) $line, 'hollywool.engage.birthday')) {
            $registryLine = (string) $line;
        }
    }
    check(str_contains($registryLine, '6 ч'),
        'E10: the cron registry row names the 6 hour interval');
    $checks++;
} else {
    fwrite(STDERR, "note: docs/kb/CRON_REGISTRY.md is absent in the open snapshot\n");
}

// --- E12: the awarding switch ---------------------------------------------------------

$awardingOn = new EngageConfig(new EventsConfigDouble(['global' => [
    'HollywoolEngage.config.club' => true,
    'HollywoolEngage.config.tasks' => false,
    'HollywoolEngage.config.awarding' => true,
]]));
check($awardingOn->awarding($channel) === true,
    'E12: awarding answers true with club and awarding on, tasks off');
$checks++;
$awardingOff = new EngageConfig(new EventsConfigDouble(['global' => [
    'HollywoolEngage.config.club' => false,
    'HollywoolEngage.config.tasks' => true,
    'HollywoolEngage.config.awarding' => true,
]]));
check($awardingOff->awarding($channel) === false,
    'E12: the club flag off keeps awarding off');
$checks++;

// --- J6: birthdays use the customer's sales channel time zone -------------------------

$j6Config = new EventsConfigDouble([
    'global' => array_merge($globalValues, ['HollywoolEngage.config.timeZone' => 'UTC']),
    $hexChA => ['HollywoolEngage.config.timeZone' => 'Europe/Berlin'],
]);
[, $j6Service, $j6Connection] = $build($j6Config);
$j6Connection->seedCustomer($hexA, $hexChA, '1990-12-21');
$j6Connection->seedCustomer($hexB, $hexChB, '1990-12-21');
$j6Connection->seedCustomer($hexC, $hexChB, '1990-12-20');
$j6Connection->seedCustomer($hexD, null, '1990-12-20');
$j6Moment = new \DateTimeImmutable('2026-12-21 00:30:00', new \DateTimeZone('Europe/Berlin'));
$j6Created = $j6Service->recordBirthdays(new \Shopware\Core\Framework\Context(), $j6Moment);
check($j6Created === 2, 'J6: Berlin Dec 21 and UTC Dec 20 customers are recorded');
check(isset($j6Connection->rows[hex2bin($hexA) . '|birthday|2026']),
    'J6: the Europe/Berlin channel customer born Dec 21 is recorded at 00:30 Berlin');
check(!isset($j6Connection->rows[hex2bin($hexB) . '|birthday|2026']),
    'J6: the UTC channel customer born Dec 21 is not recorded while UTC is Dec 20');
check(isset($j6Connection->rows[hex2bin($hexC) . '|birthday|2026']),
    'J6: the UTC channel customer born Dec 20 is recorded while UTC is Dec 20');
check(!isset($j6Connection->rows[hex2bin($hexD) . '|birthday|2026']),
    'J6: a customer without a channel writes no row');
check($j6Connection->customerQueries === 2,
    'J6: customers are grouped by time zone with one batch query per zone');
$checks++;

// --- D11: birthdays fall back to sales_channel_id when bound_sales_channel_id is null

$d11Config = $flags();
[, $d11Service, $d11Connection] = $build($d11Config);
$d11Connection->seedCustomer($hexA, $hexChA, '1990-03-05', $hexChA);
$d11Connection->seedCustomer($hexB, null, '1990-03-05', $hexChA);
$d11Connection->seedCustomer($hexC, null, '1990-03-05', null);
$d11Created = $d11Service->recordBirthdays(new \Shopware\Core\Framework\Context(), $now('2026-03-05 12:00:00'));
check($d11Created === 2
    && isset($d11Connection->rows[hex2bin($hexA) . '|birthday|2026'])
    && isset($d11Connection->rows[hex2bin($hexB) . '|birthday|2026'])
    && !isset($d11Connection->rows[hex2bin($hexC) . '|birthday|2026']),
    'D11: birthday tasks are created for both bound and unbound customers with sales_channel_id');
$checks++;

// --- V16: hygiene ---------------------------------------------------------------------

$loyaltyNeedle = 'Hollywool' . 'Loyalty';
$offenders = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $loyaltyNeedle)) {
        $offenders[] = $file->getPathname();
    }
}
check($offenders === [], 'V16: src/ names no loyalty plugin');
$checks++;
check(!str_contains((string) file_get_contents($src . '/Resources/config/services.xml'), 'Loyalty'),
    'V16: services.xml names no loyalty anywhere');
$checks++;

report($checks);
