<?php declare(strict_types=1);

/**
 * Engage promotion prize self-test (order S4-B): the personal promotion prize on
 * stubs, no Shopware vendor needed. The prize pool parser, the promotion issuer
 * payload, the rollback command selection and the third door type live here, plus
 * the service level checks the mutation proof needs (the money flag, the rollback
 * on a failed issue, the unknown prize id).
 *
 * P1. Pool parse: two valid lines give two prizes; a capitalized id, an unknown
 *     type, a percent over 100, an amount of 0, 91 days, a fifth field and a
 *     duplicate id leave the pool unset; an empty field gives no prizes, no error.
 * P2. The percent create payload: every field from the order, including
 *     customerRestriction true, preventCombination true, maxRedemptionsGlobal 1 and
 *     one cart percentage discount of 10.
 * P3. The same for an amount prize: absolute and the amount value.
 * P4. validUntil minus validFrom equals the prize days.
 * P5. The payload names no orderCount, ordersPerCustomerCount, code or
 *     individualCodePattern.
 * P6. The promotion name starts with the issuer prefix and carries the prize id and
 *     the date.
 * P7. The money flag without the points prizes flag reads false.
 * S1. Service: a promotion door with the money flag off answers awardingOff, no row,
 *     no create (the mutation proof kills the ignored flag here).
 * S2. Service: the same door with the flag on opens, one create, the row stores the
 *     promotion type and the key promotion:<id>:<hex>.
 * S3. Service: a failing issue answers awardingOff, the transaction ends with a
 *     rollback, no opening row and no promotion stay behind.
 * S4. Service: a promotion door with an unknown prize id answers notConfigured and
 *     writes nothing.
 * P8. The command without --apply: nothing changes, the list and the count print.
 * P9. The command with --apply: active false only for the selected, one record per
 *     id.
 * P10. The selection: another customer's promotion in the same minute, a foreign
 *      promotion of this customer in the window and this customer's promotion
 *      outside the window stay out.
 * P11. The selection needs all three conditions: a row that misses any one of them
 *      leaves the list empty.
 * P12. Bad options (customer not 32 hex, dates of the wrong shape, a backwards
 *      window) answer code 1 and never touch the repository.
 * P13. An empty result prints 0 and answers code 0.
 * P14. The promotions registry carries the engage-prize row with the
 *      shopware_promotion mechanic.
 * P15. Hygiene: src/ names no loyalty plugin, services.xml names no loyalty at all.
 *
 * Order S4-B2 additions (the corrected core facts of the promotion definition):
 * F1. The create payload speaks the core field names: useSetGroups (never
 *     useSetgroups), a sales channel record with salesChannelId and priority,
 *     personaCustomers as [[id]] and a discount record with scope, type, value and
 *     considerAdvancedRules; no foreign key name appears.
 * F2. The Context stub carries exactly the two core creators (no createCLI) and the
 *     command calls only an existing creator.
 * F3. The command searches with exactly two filters: personaCustomers.id equals the
 *     customer and the name carries the issuer prefix.
 * F4. Window boundaries in Europe/Berlin, second inclusive: the creation moves from
 *     UTC into the command zone, a .999 creation truncates onto the boundary and a
 *     second later stays out; another customer and a foreign name stay out.
 * F5. --channel chooses the window zone: the same window picks differently by the
 *     creation time in Europe/Berlin against UTC.
 * F6. --prize selects one prize id only; a bad id answers code 1 with an error and
 *     without a repository touch.
 * F7. A deadlock from the issuing climbs to the caller (the transaction repeats); a
 *     plain issuing error answers awardingOff and rolls back.
 * F8. The command run asks for the personaCustomers association and the in memory
 *     customer guard holds: the row is selected and --apply switches it off.
 * F9. The pool keeps its money bounds: an amount over the maximum and a percent
 *     under the minimum leave the pool unset.
 *
 * Order S4-B3 additions (the second hole search, the prize line):
 * F10. A DriverException with a constraint text from the issuing: open() answers
 *      awardingOff, no row, no create payload stays behind, and exactly one error
 *      log record carries the date, the door, the prize id, the customer prefix,
 *      the exception class and the text.
 * F11. The exceptions the core retryable transaction repeats climb out of open()
 *      unchanged and write no log record: TransactionRolledBack, DeadlockException,
 *      LockWaitTimeoutException and a DriverException with the core savepoint text.
 * F12. The repeat of a promotion door answers the full prize: the same type, id,
 *      value, discountType, validUntil and issued as the first answer, and no
 *      second promotion is created.
 * F13. A prize that left the pool still answers the repeat: type promotion, the id
 *      from the key, value 0, discountType null, validUntil null, issued true, and
 *      open() does not fail.
 * F14. issuePersonal touches the repository with exactly one create call and
 *      nothing else.
 * F15. The DST window in Europe/Berlin: only the creation from the second
 *      occurrence of the repeated local hour is selected; the zone and the window
 *      in UTC print before the list.
 * F16. The window edges are inclusive by moments: a creation exactly on an edge is
 *      selected, a second before from and a second after to are not.
 * F17. A prize or a customer with a trailing newline and a channel that is not 32
 *      hex answer code 1 without a search.
 * F18. The prize id compares literally: --prize a_b selects the a_b promotion and
 *      not the axb promotion.
 * F19. Without the personaCustomers association in the criteria the search answers
 *      no customers: the selection stays empty and --apply switches nothing off.
 * F20. A 16 character prize id and a 32 character promotion id keep the prize key
 *      within 64 characters.
 * F21. A window from 23:30 to 00:15 UTC crosses the day boundary and still selects
 *      the right rows.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngagePromotionPrizeSelfTest.php
 */

use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\TransactionRolledBack;
use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\PromotionPrizeIssuer;
use Hollywool\Engage\Command\EngagePrizeRollbackCommand;
use Hollywool\Engage\Service\CalendarService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\PromotionPrizePlan;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;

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
    'Command/EngagePrizeRollbackCommand.php',
    'Service/CalendarOpeningRefused.php',
    'Service/CalendarPlan.php',
    'Service/CalendarService.php',
    'Service/EngageConfig.php',
    'Service/PromotionPrizePlan.php',
] as $file) {
    require $src . '/' . $file;
}

$checks = 0;

// --- Doubles -------------------------------------------------------------------------

/** System config stand-in with the string and int reads the promotion settings need. */
final class PrizeConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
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

/** Points port stand-in: the promotion checks never award points, so it only exists. */
final class PrizePortDouble implements AwardPort
{
    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
    {
        return false;
    }
}

/**
 * Connection double without a database: opening rows live in a map keyed by the
 * customer bytes and the date. transactional() rolls the map back when the closure
 * throws, so a refused promotion issue provably leaves no pending row behind.
 */
final class PrizeConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];
    public int $insertCalls = 0;
    /** begin/commit/rollback trail of transactional(), read by the issue failure check. */
    public array $txLog = [];

    public function __construct()
    {
    }

    private static function key(array $params): string
    {
        return $params['c'] . '|' . $params['d'];
    }

    public function transactional(\Closure $closure): mixed
    {
        $backup = $this->rows;
        try {
            $result = $closure($this);
            $this->txLog[] = 'commit';

            return $result;
        } catch (\Throwable $error) {
            $this->rows = $backup;
            $this->txLog[] = 'rollback';
            throw $error;
        }
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        if (str_starts_with($sql, 'INSERT IGNORE INTO `engage_calendar_opening`')) {
            $this->insertCalls++;
            $key = self::key($params);
            if (isset($this->rows[$key])) {
                return 0;
            }
            $this->rows[$key] = [
                'streak_after' => 0,
                'prize_type' => 'pending',
                'prize_value' => 0,
                'prize_key' => null,
                'prize_payload' => null,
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
            $this->rows[$key]['streak_after'] = (int) $params['streak'];
            $this->rows[$key]['prize_type'] = (string) $params['type'];
            $this->rows[$key]['prize_value'] = (int) $params['value'];
            $this->rows[$key]['prize_key'] = $params['prizeKey'];
            $this->rows[$key]['prize_payload'] = $params['prizePayload'] ?? null;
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
            return $this->rows[self::key($params)] ?? false;
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        if (!str_contains($query, 'FROM `engage_calendar_opening`')) {
            return [];
        }
        $prefix = (string) ($params['c'] ?? '') . '|';
        $out = [];
        foreach ($this->rows as $key => $row) {
            if (!str_starts_with($key, $prefix)) {
                continue;
            }
            if ((string) ($row['prize_type'] ?? '') !== 'promotion' || ($row['prize_key'] ?? null) === null) {
                continue;
            }
            $out[] = ['prize_key' => $row['prize_key']];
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
            'prize_payload' => null,
            'issued_at' => null,
            'bonus_points' => 0,
            'bonus_issued_at' => null,
        ];
    }
}

/** Promotion repository stand-in: records create payloads, search calls and updates. */
final class FakePromotionRepository extends \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository
{
    /** @var list<array<string, mixed>> */
    public array $creates = [];
    /** @var list<array<string, mixed>> */
    public array $updates = [];
    /** Every method the double saw, in order: the issuer check reads it back. */
    public array $methodCalls = [];
    /** When true, search answers rows without persona customers whatever the criteria asked. */
    public bool $answerBare = false;
    public int $searchCalls = 0;
    public ?\Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $lastCriteria = null;
    /** @var list<object> */
    public array $rows = [];
    public ?\Throwable $thrown = null;

    public function create(array $data, Context $context): void
    {
        $this->methodCalls[] = 'create';
        if ($this->thrown !== null) {
            throw $this->thrown;
        }
        foreach ($data as $payload) {
            $this->creates[] = $payload;
        }
    }

    /** @return list<object> */
    public function search(\Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $criteria, Context $context): array
    {
        $this->methodCalls[] = 'search';
        $this->searchCalls++;
        $this->lastCriteria = $criteria;
        // The core fills an association only when the criteria asked for it, so the
        // rows answer no persona customers without the association request; the bare
        // switch simulates a search whose criteria asked for nothing.
        $requested = !$this->answerBare && \in_array('personaCustomers', $criteria->associations, true);

        return array_map(
            static fn (object $entity): object => $requested ? $entity : $entity->withoutPersonaCustomers(),
            $this->rows,
        );
    }

    public function update(array $data, Context $context): void
    {
        $this->methodCalls[] = 'update';
        foreach ($data as $payload) {
            $this->updates[] = $payload;
        }
    }

    /** Any other repository method the issuer could ever call lands here, recorded. */
    public function __call(string $method, array $arguments): mixed
    {
        $this->methodCalls[] = $method;

        return null;
    }
}

/** Console input stand-in: a plain option map. */
final class PrizeInputDouble implements \Symfony\Component\Console\Input\InputInterface
{
    public function __construct(private readonly array $options = [])
    {
    }

    public function getOption(string $name): mixed
    {
        return $this->options[$name] ?? null;
    }
}

/** Console output stand-in: collects the lines. */
final class PrizeOutputDouble implements \Symfony\Component\Console\Output\OutputInterface
{
    /** @var list<string> */
    public array $lines = [];

    public function write(string|iterable $messages): void
    {
        foreach ((array) $messages as $message) {
            $this->lines[] = (string) $message;
        }
    }

    public function writeln(string|iterable $messages): void
    {
        $this->write($messages);
    }
}

/** Logger stand-in: collects every record with its level, message and context. */
final class PrizeLoggerDouble implements \Psr\Log\LoggerInterface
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
        'HollywoolEngage.config.calendarPrizes' => true,
        'HollywoolEngage.config.calendarPromotionPrizes' => false,
        'HollywoolEngage.config.promotionPrizes' => '',
        'HollywoolEngage.config.calendarDoors' => '',
        'HollywoolEngage.config.calendarStreakBonusEvery' => 0,
        'HollywoolEngage.config.calendarStreakBonusPoints' => 0,
        'HollywoolEngage.config.timeZone' => 'UTC',
    ], $overrides);

    return new EngageConfig(new PrizeConfigDouble(['global' => $values]));
};

$serviceWith = static function (array $overrides, ?FakePromotionRepository $repo = null, ?PrizeConnectionDouble $connection = null, ?PrizeLoggerDouble $logger = null) use ($flags): CalendarService {
    return new CalendarService(
        $flags($overrides),
        new PrizePortDouble(),
        $connection ?? new PrizeConnectionDouble(),
        new PromotionPrizeIssuer($repo ?? new FakePromotionRepository()),
        $logger ?? new PrizeLoggerDouble(),
    );
};

$issuerWith = static function (?FakePromotionRepository $repo = null): PromotionPrizeIssuer {
    return new PromotionPrizeIssuer($repo ?? new FakePromotionRepository());
};

$now = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

$commandWith = static fn (FakePromotionRepository $repo, string $zone = 'UTC', ?PrizeConnectionDouble $connection = null): EngagePrizeRollbackCommand => new EngagePrizeRollbackCommand($repo, $flags([
    'HollywoolEngage.config.timeZone' => $zone,
]), $connection ?? new PrizeConnectionDouble());

/** A planted promotion row for the command search, shaped like the core entity. */
$promotionRow = static function (string $id, string $name, array $personaIds, string $createdAt, bool $active = true): object {
    $personas = array_map(static fn (string $personaId): object => new class($personaId) {
        public function __construct(private readonly string $id)
        {
        }

        public function getId(): string
        {
            return $this->id;
        }
    }, $personaIds);

    return new class($id, $name, $personas, $createdAt, $active) {
        public function __construct(
            private readonly string $id,
            private readonly string $name,
            private readonly ?array $personas,
            private readonly string $createdAt,
            private readonly bool $active,
        ) {
        }

        public function getId(): string
        {
            return $this->id;
        }

        public function getName(): string
        {
            return $this->name;
        }

        /** @return list<object>|null */
        public function getPersonaCustomers(): ?array
        {
            return $this->personas;
        }

        public function withoutPersonaCustomers(): object
        {
            return new self($this->id, $this->name, null, $this->createdAt, $this->active);
        }

        public function getCreatedAt(): \DateTimeImmutable
        {
            return new \DateTimeImmutable($this->createdAt, new \DateTimeZone('UTC'));
        }

        public function isActive(): bool
        {
            return $this->active;
        }

        public function isUseCodes(): bool
        {
            return true;
        }
    };
};

$seedCalendarRows = static function (PrizeConnectionDouble $connection, array $rows): void {
    foreach ($rows as $idx => $row) {
        $name = (string) $row->getName();
        if (!str_starts_with($name, PromotionPrizeIssuer::NAME_PREFIX)) {
            continue;
        }
        $prizeId = explode(' ', substr($name, \strlen(PromotionPrizeIssuer::NAME_PREFIX)))[0] ?? '';
        foreach ($row->getPersonaCustomers() ?? [] as $persona) {
            $connection->seedRow(hex2bin($persona->getId()), sprintf('2026-12-%02d', 1 + ($idx % 24)), [
                'streak_after' => 1,
                'prize_type' => 'promotion',
                'prize_value' => 0,
                'prize_key' => 'promotion:' . $prizeId . ':' . $row->getId(),
                'issued_at' => $row->getCreatedAt()->format('Y-m-d H:i:s.000'),
            ]);
        }
    }
};

/** Runs the rollback command and returns [code, lines]. */
$runCommand = static function (array $options, array $rows, string $zone = 'UTC', ?PrizeConnectionDouble $connection = null) use ($commandWith, $seedCalendarRows): array {
    $repo = new FakePromotionRepository();
    $repo->rows = $rows;
    $conn = $connection ?? new PrizeConnectionDouble();
    if ($connection === null) {
        $seedCalendarRows($conn, $rows);
    }
    $output = new PrizeOutputDouble();
    $code = $commandWith($repo, $zone, $conn)->run(new PrizeInputDouble($options), $output);

    return [$code, $output->lines, $repo];
};

/** The selected promotion ids in the printed list, sorted. */
$printedIds = static function (array $lines): array {
    $found = [];
    foreach ($lines as $line) {
        if (preg_match('/^([0-9a-f]{32}) \|/', (string) $line, $match) === 1) {
            $found[] = $match[1];
        }
    }
    sort($found);

    return $found;
};

$window = ['customer' => $customer, 'from' => '2026-12-01 00:00:00', 'to' => '2026-12-31 23:59:59'];

// --- P1: pool parse ------------------------------------------------------------------

$good = PromotionPrizePlan::parse("winter10|percent|10|14\nspring5|amount|25.5|7");
check(\count($good ?? []) === 2, 'P1: two valid lines give two prizes');
check(($good['winter10'] ?? []) === ['type' => 'percent', 'value' => 10.0, 'days' => 14],
    'P1: the percent prize parses with its type, value and days');
check(($good['spring5'] ?? []) === ['type' => 'amount', 'value' => 25.5, 'days' => 7],
    'P1: the amount prize parses with its type, value and days');
$checks++;
foreach ([
    'capitalized id' => 'Winter10|percent|10|14',
    'unknown type' => 'winter10|foo|10|14',
    'percent over 100' => 'winter10|percent|101|14',
    'amount of 0' => 'winter10|amount|0|14',
    '91 days' => 'winter10|percent|10|91',
    'a fifth field' => 'winter10|percent|10|14|x',
    'a duplicate id' => "winter10|percent|10|14\nwinter10|amount|5|7",
    'no days' => 'winter10|percent|10',
] as $label => $raw) {
    check(PromotionPrizePlan::parse($raw) === null, "P1: $label leaves the pool unset");
}
$checks++;
check(PromotionPrizePlan::parse('') === [], 'P1: an empty field gives no prizes and no error');
$checks++;

// --- P2: the percent create payload --------------------------------------------------

$repo = new FakePromotionRepository();
$p2 = $issuerWith($repo)->issuePersonal($customer, $channel, 'winter10', 'calendar:2026-12-03', $now('2026-12-03 12:00:00'), new Context(), ['type' => 'percent', 'value' => 10.0, 'days' => 14]);
check(\count($repo->creates) === 1, 'P2: the issuer writes exactly one promotion');
$p2Payload = $repo->creates[0] ?? [];
check(is_string($p2Payload['id'] ?? null) && preg_match('/^[0-9a-f]{32}$/', (string) ($p2Payload['id'] ?? '')) === 1,
    'P2: the promotion id is a 32 character hex');
check(($p2Payload['name'] ?? '') === 'HW Engage prize winter10 2026-12-03 ' . substr($customer, 0, 8),
    'P2: the name carries the prefix, the prize id, the date and the customer prefix');
check(($p2Payload['active'] ?? null) === true, 'P2: the promotion is active');
check(($p2Payload['maxRedemptionsGlobal'] ?? null) === 1, 'P2: maxRedemptionsGlobal is 1');
check(($p2Payload['maxRedemptionsPerCustomer'] ?? null) === 1, 'P2: maxRedemptionsPerCustomer is 1');
check(($p2Payload['priority'] ?? null) === 10, 'P2: the priority is 10');
check(($p2Payload['exclusive'] ?? null) === false, 'P2: exclusive is false');
check(($p2Payload['useCodes'] ?? null) === false, 'P2: useCodes is false');
check(($p2Payload['useIndividualCodes'] ?? null) === false, 'P2: useIndividualCodes is false');
check(($p2Payload['useSetGroups'] ?? null) === false, 'P2: useSetGroups is false');
check(($p2Payload['customerRestriction'] ?? null) === true, 'P2: customerRestriction is true');
check(($p2Payload['preventCombination'] ?? null) === true, 'P2: preventCombination is true');
check(($p2Payload['salesChannels'] ?? null) === [['salesChannelId' => $channel, 'priority' => 1]], 'P2: one sales channel record with priority 1');
check(($p2Payload['personaCustomers'] ?? null) === [['id' => $customer]], 'P2: one customer record');

// --- F1: the payload speaks the core field names -------------------------------------

$f1Keys = array_keys($p2Payload);
$f1Allowed = [
    'id', 'name', 'active', 'validFrom', 'validUntil', 'maxRedemptionsGlobal',
    'maxRedemptionsPerCustomer', 'priority', 'exclusive', 'code', 'useCodes',
    'useIndividualCodes', 'individualCodePattern', 'useSetGroups',
    'customerRestriction', 'preventCombination', 'customFields', 'setgroups',
    'salesChannels', 'discounts', 'personaCustomers', 'individualCodes',
    'personaRules', 'orderRules', 'cartRules', 'orderLineItems',
];
check(array_diff($f1Keys, $f1Allowed) === [], 'F1: every payload key is a core PromotionDefinition field name');
check(\in_array('useSetGroups', $f1Keys, true) && !\in_array('useSetgroups', $f1Keys, true),
    'F1: the setgroups flag is spelled useSetGroups');
check(($p2Payload['salesChannels'] ?? null) === [['salesChannelId' => $channel, 'priority' => 1]],
    'F1: the sales channel record carries salesChannelId and priority');
check(($p2Payload['personaCustomers'] ?? null) === [['id' => $customer]],
    'F1: personaCustomers carries the customer id');
check(($p2Payload['discounts'] ?? null) === [['scope' => 'cart', 'type' => 'percentage', 'value' => 10.0, 'considerAdvancedRules' => false]],
    'F1: the discount record carries scope, type, value and considerAdvancedRules');
check(($p2Payload['discounts'] ?? null) === [['scope' => 'cart', 'type' => 'percentage', 'value' => 10.0, 'considerAdvancedRules' => false]],
    'P2: one cart percentage discount of 10');
check(($p2['promotionId'] ?? '') === ($p2Payload['id'] ?? ''), 'P2: the answer carries the promotion id');
check(($p2['type'] ?? '') === 'percent' && ($p2['value'] ?? null) === 10.0, 'P2: the answer carries the prize type and value');
check(($p2['validUntil'] ?? '') === '2026-12-17', 'P2: the answer carries the last day');
$checks++;

// --- F2: the Context stub carries exactly the two core creators ----------------------

$f2Class = new \ReflectionClass(Context::class);
check(!$f2Class->hasMethod('createCLI'), 'F2: the Context stub has no createCLI');
check($f2Class->hasMethod('createCLIContext') && $f2Class->hasMethod('createDefaultContext'),
    'F2: the Context stub carries createCLIContext and createDefaultContext');
check(!preg_match('/Context::createCLI\(/', (string) file_get_contents($src . '/Command/EngagePrizeRollbackCommand.php')),
    'F2: the command calls only an existing creator');
$checks++;

// --- F9: the pool keeps its money bounds ---------------------------------------------

check(PromotionPrizePlan::parse('big|amount|999999|7') === null, 'F9: an amount over the maximum leaves the pool unset');
check(PromotionPrizePlan::parse('tiny|percent|0.5|7') === null, 'F9: a percent under the minimum leaves the pool unset');
$checks++;

// --- P3: the amount create payload ---------------------------------------------------

$repo = new FakePromotionRepository();
$p3 = $issuerWith($repo)->issuePersonal($customer, $channel, 'spring5', 'calendar:2026-12-03', $now('2026-12-03 12:00:00'), new Context(), ['type' => 'amount', 'value' => 25.5, 'days' => 7]);
$p3Payload = $repo->creates[0] ?? [];
check(($p3Payload['discounts'] ?? null) === [['scope' => 'cart', 'type' => 'absolute', 'value' => 25.5, 'considerAdvancedRules' => false]],
    'P3: an amount prize becomes one cart absolute discount');
check(($p3['type'] ?? '') === 'amount' && ($p3['value'] ?? null) === 25.5, 'P3: the answer carries the amount type and value');
$checks++;

// --- P4: the window is the prize days ------------------------------------------------

$repo = new FakePromotionRepository();
$issuerWith($repo)->issuePersonal($customer, $channel, 'winter10', 'calendar:2026-12-03', $now('2026-12-03 12:10:00'), new Context(), ['type' => 'percent', 'value' => 10.0, 'days' => 30]);
$p4Payload = $repo->creates[0] ?? [];
$p4From = $p4Payload['validFrom'] ?? null;
$p4Until = $p4Payload['validUntil'] ?? null;
check($p4From instanceof \DateTimeImmutable && $p4Until instanceof \DateTimeImmutable,
    'P4: validFrom and validUntil are dates');
check($p4From !== null && $p4Until !== null
    && $p4Until->getTimestamp() - $p4From->getTimestamp() === 30 * 86400,
    'P4: validUntil minus validFrom equals the prize days');
$checks++;

// --- P5: no code or counter fields ---------------------------------------------------

foreach (['orderCount', 'ordersPerCustomerCount', 'code', 'individualCodePattern'] as $forbidden) {
    check(!\array_key_exists($forbidden, $p2Payload), "P5: the payload names no $forbidden");
}
$checks++;

// --- P6: the name shape --------------------------------------------------------------

$p6Name = (string) ($p2Payload['name'] ?? '');
check(str_starts_with($p6Name, 'HW Engage prize '), 'P6: the name starts with the issuer prefix');
check(str_contains($p6Name, 'winter10'), 'P6: the name carries the prize id');
check(str_contains($p6Name, '2026-12-03'), 'P6: the name carries the date');
$checks++;

// --- P7: the money flag needs the points prizes flag ---------------------------------

check($flags([
    'HollywoolEngage.config.calendarPrizes' => false,
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
])->calendarPromotionPrizes($channel) === false, 'P7: the money flag without the points prizes flag reads false');
check($flags([
    'HollywoolEngage.config.calendarPrizes' => true,
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
])->calendarPromotionPrizes($channel) === true, 'P7: both flags on read true');
$checks++;

// --- S1: service, money flag off -----------------------------------------------------

$s1Repo = new FakePromotionRepository();
$s1Connection = new PrizeConnectionDouble();
$s1 = $serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
    'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
    'HollywoolEngage.config.calendarPromotionPrizes' => false,
], $s1Repo, $s1Connection)->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
check(($s1['ok'] ?? null) === false && ($s1['reason'] ?? '') === 'awardingOff', 'S1: the money flag off answers awardingOff');
check(\count($s1Connection->rows) === 0, 'S1: no opening row stays behind');
check($s1Repo->creates === [], 'S1: the money flag off never calls the issuer');
$checks++;

// --- S2: service, money flag on ------------------------------------------------------

$s2Repo = new FakePromotionRepository();
$s2Connection = new PrizeConnectionDouble();
$s2 = $serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
    'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
], $s2Repo, $s2Connection)->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
check(($s2['ok'] ?? null) === true, 'S2: the promotion door opens with the flag on');
check(\count($s2Repo->creates) === 1, 'S2: exactly one promotion create call');
$s2Payload = $s2Repo->creates[0] ?? [];
$s2Row = $s2Connection->rows[$customerBytes . '|2026-12-03'] ?? null;
check($s2Row !== null && $s2Row['prize_type'] === 'promotion' && (int) $s2Row['prize_value'] === 0,
    'S2: the row stores the promotion type with value 0');
check(($s2Row['prize_key'] ?? '') === 'promotion:winter10:' . ($s2Payload['id'] ?? ''),
    'S2: the row stores the key promotion:<id>:<hex>');
check(\strlen((string) ($s2Row['prize_key'] ?? '')) <= 64, 'S2: the prize key stays within 64 characters');
check(($s2['prize']['type'] ?? '') === 'promotion' && ($s2['prize']['id'] ?? '') === 'winter10', 'S2: the answer names the prize type and id');
$checks++;

// --- S3: service, a failing issue rolls back ----------------------------------------

$s3Repo = new FakePromotionRepository();
$s3Repo->thrown = new \RuntimeException('boom');
$s3Connection = new PrizeConnectionDouble();
$s3 = $serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
    'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
], $s3Repo, $s3Connection)->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
check(($s3['ok'] ?? null) === false && ($s3['reason'] ?? '') === 'awardingOff', 'S3: a failing issue answers awardingOff');
check(\count($s3Connection->rows) === 0, 'S3: the failed opening leaves no opening row');
check($s3Connection->txLog !== [] && end($s3Connection->txLog) === 'rollback', 'S3: the transaction ends with a rollback');
$checks++;

// --- S4: service, an unknown prize id ------------------------------------------------

$s4Repo = new FakePromotionRepository();
$s4Connection = new PrizeConnectionDouble();
$s4 = $serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:mystery',
    'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
], $s4Repo, $s4Connection)->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
check(($s4['ok'] ?? null) === false && ($s4['reason'] ?? '') === 'notConfigured', 'S4: an unknown prize id answers notConfigured');
check(\count($s4Connection->rows) === 0 && $s4Repo->creates === [], 'S4: an unknown prize id writes nothing');
$checks++;

// --- F7: retryable database classes climb out, plain errors answer awardingOff -------

$f7Service = static function (FakePromotionRepository $repo, PrizeConnectionDouble $connection) use ($serviceWith): CalendarService {
    return $serviceWith([
        'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
        'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
        'HollywoolEngage.config.calendarPromotionPrizes' => true,
    ], $repo, $connection);
};
$f7Repo = new FakePromotionRepository();
$f7Repo->thrown = new DeadlockException();
$f7Connection = new PrizeConnectionDouble();
$f7Caught = null;
try {
    $f7Service($f7Repo, $f7Connection)->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
} catch (\Throwable $f7Error) {
    $f7Caught = $f7Error;
}
check($f7Caught instanceof DeadlockException, 'F7: the deadlock from the issuing reaches the caller');
check($f7Connection->txLog !== [] && end($f7Connection->txLog) === 'rollback', 'F7: the transaction rolls back for the retry');
$f7RepoPlain = new FakePromotionRepository();
$f7RepoPlain->thrown = new \RuntimeException('boom');
$f7ConnectionPlain = new PrizeConnectionDouble();
$f7Answer = $f7Service($f7RepoPlain, $f7ConnectionPlain)->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
check(($f7Answer['ok'] ?? null) === false && ($f7Answer['reason'] ?? '') === 'awardingOff', 'F7: a plain issuing error answers awardingOff');
check($f7ConnectionPlain->txLog !== [] && end($f7ConnectionPlain->txLog) === 'rollback', 'F7: a plain issuing error rolls back');
$checks++;

// --- P8: the command without --apply -------------------------------------------------

$rowSelected = $promotionRow('aaaa0000000000000000000000000001', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:00');
[$p8Code, $p8Lines, $p8Repo] = $runCommand($window, [$rowSelected]);
check($p8Code === 0, 'P8: the view run answers code 0');
check($p8Repo->updates === [], 'P8: the view run changes nothing');
check($p8Repo->searchCalls === 1, 'P8: the view run searches once');
check(\count(preg_grep('/aaaa0000000000000000000000000001/', $p8Lines) ?: []) >= 1,
    'P8: the list carries the selected promotion');
check($p8Lines !== [] && end($p8Lines) === '1', 'P8: the count prints');
$checks++;

// --- P9: the command with --apply ----------------------------------------------------

$rowOtherCustomer = $promotionRow('aaaa0000000000000000000000000002', 'HW Engage prize winter10 2026-12-07 ' . substr($other, 0, 8), [$other], '2026-12-07 10:00:00');
$rowForeignName = $promotionRow('aaaa0000000000000000000000000003', 'Seasonal sale for members', [$customer], '2026-12-07 10:05:00');
$rowOldWindow = $promotionRow('aaaa0000000000000000000000000004', 'HW Engage prize winter10 2026-11-20 ' . substr($customer, 0, 8), [$customer], '2026-11-20 08:00:00');
[$p9Code, $p9Lines, $p9Repo] = $runCommand($window + ['apply' => true], [$rowSelected, $rowOtherCustomer, $rowForeignName, $rowOldWindow]);
check($p9Code === 0, 'P9: the apply run answers code 0');
check($p9Repo->updates === [['id' => 'aaaa0000000000000000000000000001', 'active' => false]],
    'P9: active false goes only to the selected promotion, one record per id');
$checks++;

// --- P10: the selection rejects the three misses -------------------------------------

[$p10aCode, , $p10aRepo] = $runCommand($window + ['apply' => true], [$rowOtherCustomer]);
check($p10aRepo->updates === [], 'P10: another customer in the same minute stays out');
[, , $p10bRepo] = $runCommand($window + ['apply' => true], [$rowForeignName]);
check($p10bRepo->updates === [], 'P10: a foreign promotion of this customer stays out');
[, , $p10cRepo] = $runCommand($window + ['apply' => true], [$rowOldWindow]);
check($p10cRepo->updates === [], 'P10: a promotion outside the window stays out');
$checks++;

// --- P11: any missing condition empties the list -------------------------------------

[, $p11Lines] = $runCommand($window, [$rowOtherCustomer, $rowForeignName, $rowOldWindow]);
check($p11Lines !== [] && end($p11Lines) === '0', 'P11: rows that miss one condition each leave an empty list');
$checks++;

// --- P12: bad options ----------------------------------------------------------------

foreach ([
    'customer not hex' => ['customer' => 'zzz', 'from' => '2026-12-01 00:00:00', 'to' => '2026-12-31 23:59:59'],
    'from of the wrong shape' => ['customer' => $customer, 'from' => '2026-12-01', 'to' => '2026-12-31 23:59:59'],
    'to of the wrong shape' => ['customer' => $customer, 'from' => '2026-12-01 00:00:00', 'to' => '31.12.2026'],
    'window backwards' => ['customer' => $customer, 'from' => '2026-12-31 00:00:00', 'to' => '2026-12-01 00:00:00'],
] as $p12Label => $p12Options) {
    [$p12Code, , $p12Repo] = $runCommand($p12Options, [$rowSelected]);
    check($p12Code === 1, "P12: $p12Label answers code 1");
    check($p12Repo->searchCalls === 0 && $p12Repo->updates === [] && $p12Repo->creates === [],
        "P12: $p12Label touches no repository data");
}
$checks++;

// --- P13: an empty result ------------------------------------------------------------

[$p13Code, $p13Lines, $p13Repo] = $runCommand($window, []);
check($p13Code === 0, 'P13: an empty result answers code 0');
check($p13Lines !== [] && end($p13Lines) === '0', 'P13: an empty result prints 0');
check($p13Repo->updates === [], 'P13: an empty result changes nothing');
$checks++;

// --- F3: the command searches with exactly two filters -------------------------------

[, , $f3Repo] = $runCommand($window, [$rowSelected]);
$f3Criteria = $f3Repo->lastCriteria;
check($f3Criteria instanceof Criteria, 'F3: the command searches with criteria');
check(\count($f3Criteria->filters) === 2, 'F3: exactly two filters');
$f3Customer = $f3Criteria->filters[0] ?? null;
$f3Name = $f3Criteria->filters[1] ?? null;
check($f3Customer instanceof EqualsFilter && ($f3Customer->field ?? '') === 'personaCustomers.id' && ($f3Customer->value ?? '') === $customer,
    'F3: the customer filter is personaCustomers.id equals the customer');
check($f3Name instanceof PrefixFilter && ($f3Name->field ?? '') === 'name' && ($f3Name->value ?? '') === 'HW Engage prize ',
    'F3: the name filter is the issuer prefix');
$checks++;

// --- F4: window boundaries in Europe/Berlin, second inclusive ------------------------

$f4Rows = [
    // Created at 09:00:00 UTC, that is 10:00:00 in Berlin: the from boundary takes it.
    $promotionRow('aaaa0000000000000000000000000011', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 09:00:00'),
    // Created at 10:00:00.999 in Berlin: the fraction truncates onto the to boundary.
    $promotionRow('aaaa0000000000000000000000000012', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 09:00:00.999'),
    // Created at 10:00:01 in Berlin: one second after the boundary, it stays out.
    $promotionRow('aaaa0000000000000000000000000013', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 09:00:01'),
    $rowOtherCustomer,
    $rowForeignName,
];
[, $f4FromLines] = $runCommand(['customer' => $customer, 'from' => '2026-12-07 10:00:00', 'to' => '2026-12-07 23:59:59'], $f4Rows, 'Europe/Berlin');
check($printedIds($f4FromLines) === ['aaaa0000000000000000000000000011', 'aaaa0000000000000000000000000012', 'aaaa0000000000000000000000000013'],
    'F4: the from boundary in Berlin takes the promotion created at 09:00:00 UTC');
[, $f4ToLines] = $runCommand(['customer' => $customer, 'from' => '2026-12-07 09:00:00', 'to' => '2026-12-07 10:00:00'], $f4Rows, 'Europe/Berlin');
check($printedIds($f4ToLines) === ['aaaa0000000000000000000000000011', 'aaaa0000000000000000000000000012'],
    'F4: the to boundary takes 10:00:00.999 local and leaves 10:00:01 local out');
$checks++;

// --- F5: --channel chooses the window zone -------------------------------------------

$f5Berlin = str_repeat('d', 32);
$f5Utc = str_repeat('e', 32);
$f5Row = $promotionRow('aaaa0000000000000000000000000014', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:30:00');
$f5Config = new EngageConfig(new PrizeConfigDouble([
    'global' => ['HollywoolEngage.config.timeZone' => 'UTC'],
    $f5Berlin => ['HollywoolEngage.config.timeZone' => 'Europe/Berlin'],
    $f5Utc => ['HollywoolEngage.config.timeZone' => 'UTC'],
]));
$f5Run = static function (array $options) use ($f5Config, $f5Row, $seedCalendarRows): array {
    $repo = new FakePromotionRepository();
    $repo->rows = [$f5Row];
    $conn = new PrizeConnectionDouble();
    $seedCalendarRows($conn, [$f5Row]);
    $output = new PrizeOutputDouble();
    $code = (new EngagePrizeRollbackCommand($repo, $f5Config, $conn))->run(new PrizeInputDouble($options), $output);

    return [$code, $output->lines];
};
$f5Options = ['customer' => $customer, 'from' => '2026-12-07 10:00:00', 'to' => '2026-12-07 11:00:00'];
[, $f5BerlinLines] = $f5Run($f5Options + ['channel' => $f5Berlin]);
[, $f5UtcLines] = $f5Run($f5Options + ['channel' => $f5Utc]);
check($printedIds($f5BerlinLines) === [], 'F5: the same window in Europe/Berlin leaves the 10:30 UTC creation out');
check($printedIds($f5UtcLines) === ['aaaa0000000000000000000000000014'], 'F5: the same window in UTC takes the 10:30 UTC creation');
$checks++;

// --- F6: --prize narrows to one prize id ---------------------------------------------

$f6Rows = [
    $promotionRow('aaaa0000000000000000000000000015', 'HW Engage prize w 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:00'),
    $promotionRow('aaaa0000000000000000000000000016', 'HW Engage prize w1 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:00'),
    $promotionRow('aaaa0000000000000000000000000017', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:00'),
];
[, $f6Lines, $f6Repo] = $runCommand($window + ['prize' => 'w'], $f6Rows);
check($printedIds($f6Lines) === ['aaaa0000000000000000000000000015'], 'F6: --prize=w selects only the w prize');
foreach (['W', 'aaaaaaaaaaaaaaaaa', 'w+'] as $f6Bad) {
    [$f6BadCode, $f6BadLines, $f6BadRepo] = $runCommand($window + ['prize' => $f6Bad], $f6Rows);
    check($f6BadCode === 1, "F6: the bad prize $f6Bad answers code 1");
    check(preg_grep('/prize/', $f6BadLines) !== [], "F6: the bad prize $f6Bad prints an error");
    check($f6BadRepo->searchCalls === 0 && $f6BadRepo->updates === [] && $f6BadRepo->creates === [],
        "F6: the bad prize $f6Bad touches no repository data");
}
$checks++;

// --- F8: the command asks for the association and the guard holds --------------------

$f8Row = $promotionRow('aaaa0000000000000000000000000018', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:00');
[$f8Code, , $f8Repo] = $runCommand($window + ['apply' => true], [$f8Row]);
check($f8Code === 0, 'F8: the command run over the row answers code 0');
check($f8Repo->lastCriteria !== null && \in_array('personaCustomers', $f8Repo->lastCriteria->associations, true),
    'F8: the command asks for the personaCustomers association');
check($f8Repo->updates === [['id' => 'aaaa0000000000000000000000000018', 'active' => false]],
    'F8: the association feeds the persona guard, --apply switches the row off');
$checks++;

// --- F19: without the association the search answers no customers --------------------

$f19Repo = new FakePromotionRepository();
$f19Repo->rows = [$f8Row];
$f19Repo->answerBare = true;
$f19Conn = new PrizeConnectionDouble();
$seedCalendarRows($f19Conn, [$f8Row]);
$f19Output = new PrizeOutputDouble();
$f19Code = $commandWith($f19Repo, 'UTC', $f19Conn)->run(new PrizeInputDouble($window + ['apply' => true]), $f19Output);
check($f19Code === 0, 'F19: the command answers code 0 over a search without persona customers');
check($f19Repo->updates === [], 'F19: --apply switches nothing off when the search answers no persona customers');
check($f19Output->lines !== [] && end($f19Output->lines) === '0', 'F19: the selection stays empty without the persona customers');
$checks++;

// --- F10: a constraint failure answers awardingOff and one error line ----------------

$f10Repo = new FakePromotionRepository();
$f10Repo->thrown = new DriverException('SQLSTATE[23503]: constraint violation: Cannot add or update a child row');
$f10Connection = new PrizeConnectionDouble();
$f10Logger = new PrizeLoggerDouble();
$f10 = $serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
    'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
], $f10Repo, $f10Connection, $f10Logger)->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
check(($f10['ok'] ?? null) === false && ($f10['reason'] ?? '') === 'awardingOff', 'F10: a constraint failure answers awardingOff');
check(\count($f10Connection->rows) === 0, 'F10: the constraint failure leaves no opening row');
check($f10Repo->creates === [], 'F10: no half finished promotion create stays behind');
check(\count($f10Logger->records) === 1, 'F10: exactly one log record is written');
$f10Record = $f10Logger->records[0] ?? [];
check(($f10Record['level'] ?? '') === 'error', 'F10: the log record is level error');
check(($f10Record['context']['date'] ?? '') === '2026-12-03' && ($f10Record['context']['door'] ?? null) === 3,
    'F10: the log record carries the date and the door');
check(($f10Record['context']['prize'] ?? '') === 'winter10' && ($f10Record['context']['customer'] ?? '') === substr($customer, 0, 8),
    'F10: the log record carries the prize id and the customer prefix');
check(($f10Record['context']['exception'] ?? '') === DriverException::class,
    'F10: the log record carries the exception class');
check(($f10Record['context']['message'] ?? '') !== '', 'F10: the log record carries the exception text');
$checks++;

// --- F11: the retryable classes climb unchanged, the log stays empty -----------------

$f11Classes = [
    'TransactionRolledBack' => new TransactionRolledBack(),
    'DeadlockException' => new DeadlockException(),
    'LockWaitTimeoutException' => new LockWaitTimeoutException(),
    'DriverException with the savepoint text' => new DriverException('SQLSTATE[HY000]: General error: 1305 SAVEPOINT s1 does not exist'),
];
foreach ($f11Classes as $f11Label => $f11Thrown) {
    $f11Repo = new FakePromotionRepository();
    $f11Repo->thrown = $f11Thrown;
    $f11Connection = new PrizeConnectionDouble();
    $f11Logger = new PrizeLoggerDouble();
    $f11Caught = null;
    try {
        $serviceWith([
            'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
            'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
            'HollywoolEngage.config.calendarPromotionPrizes' => true,
        ], $f11Repo, $f11Connection, $f11Logger)->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
    } catch (\Throwable $f11Error) {
        $f11Caught = $f11Error;
    }
    check($f11Caught === $f11Thrown, "F11: $f11Label climbs out of open() unchanged");
    check(\count($f11Logger->records) === 0, "F11: $f11Label writes no log record");
    check($f11Connection->txLog !== [] && end($f11Connection->txLog) === 'rollback', "F11: $f11Label rolls the transaction back");
}
$checks++;

// --- F12: the repeat of a promotion door answers the full prize ----------------------

$f12Repo = new FakePromotionRepository();
$f12Connection = new PrizeConnectionDouble();
$f12Service = $serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
    'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
], $f12Repo, $f12Connection);
$f12First = $f12Service->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
$f12Repeat = $f12Service->open($customer, $channel, new Context(), $now('2026-12-03 18:00:00'));
check(($f12Repeat['ok'] ?? null) === true && ($f12Repeat['repeat'] ?? null) === true, 'F12: the second open answers repeat');
check(\count($f12Repo->creates) === 1, 'F12: the repeat creates no second promotion');
foreach (['type', 'id', 'value', 'discountType', 'validUntil', 'issued'] as $f12Key) {
    check(($f12Repeat['prize'][$f12Key] ?? null) === ($f12First['prize'][$f12Key] ?? null),
        "F12: the repeat prize carries the same $f12Key as the first answer");
}
check(($f12Repeat['prize']['value'] ?? null) === 10.0 && ($f12Repeat['prize']['discountType'] ?? '') === 'percent',
    'F12: the repeat answers the real discount value and type, never a zero discount');
$f12LegacyConn = new PrizeConnectionDouble();
$f12LegacyConn->seedRow($customerBytes, '2026-12-03', [
    'streak_after' => 1,
    'prize_type' => 'promotion',
    'prize_value' => 0,
    'prize_key' => 'promotion:winter10:dddd0000000000000000000000000001',
    'prize_payload' => null,
    'issued_at' => '2026-12-03 12:00:00.000',
]);
$f12LegacyRepeat = $serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
    'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
], new FakePromotionRepository(), $f12LegacyConn)->open($customer, $channel, new Context(), $now('2026-12-03 18:00:00'));
check(($f12LegacyRepeat['prize']['value'] ?? null) === 10.0 && ($f12LegacyRepeat['prize']['discountType'] ?? '') === 'percent'
    && ($f12LegacyRepeat['prize']['validUntil'] ?? '') === '2026-12-17',
    'F12: legacy row without snapshot falls back to configured prize fields');
$checks++;

// --- F13: a legacy prize that left the pool still answers, degraded -----------------

$f13Repo = new FakePromotionRepository();
$f13Connection = new PrizeConnectionDouble();
$f13Connection->seedRow($customerBytes, '2026-12-03', [
    'streak_after' => 1,
    'prize_type' => 'promotion',
    'prize_value' => 0,
    'prize_key' => 'promotion:winter10:dddd0000000000000000000000000002',
    'prize_payload' => null,
    'issued_at' => '2026-12-03 12:00:00.000',
]);
$f13Gone = $serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
    'HollywoolEngage.config.promotionPrizes' => '',
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
], $f13Repo, $f13Connection)->open($customer, $channel, new Context(), $now('2026-12-03 18:00:00'));
check(($f13Gone['ok'] ?? null) === true && ($f13Gone['repeat'] ?? null) === true, 'F13: the repeat over an emptied pool still answers');
check(($f13Gone['prize'] ?? null) === ['type' => 'promotion', 'id' => 'winter10', 'value' => 0, 'discountType' => null, 'validUntil' => null, 'issued' => true],
    'F13: the missing legacy prize answers value 0 without discount type or last day');
check($f13Repo->creates === [], 'F13: the degraded repeat creates no promotion');
$checks++;

// --- F14: the issuer touches the repository with one create only ---------------------

$f14Repo = new FakePromotionRepository();
$issuerWith($f14Repo)->issuePersonal($customer, $channel, 'winter10', 'calendar:2026-12-03', $now('2026-12-03 12:00:00'), new Context(), ['type' => 'percent', 'value' => 10.0, 'days' => 14]);
check($f14Repo->methodCalls === ['create'], 'F14: issuePersonal calls exactly one create and nothing else on the repository');
$checks++;

// --- F15: the DST window selects by moments, not local strings -----------------------

$f15Rows = [
    // Created at 02:50 plus 02:00 Berlin: 00:50 UTC, before the window start in UTC.
    $promotionRow('aaaa0000000000000000000000000021', 'HW Engage prize winter10 2026-10-25 ' . substr($customer, 0, 8), [$customer], '2026-10-25 00:50:00'),
    // Created at 02:50 plus 01:00 Berlin: 01:50 UTC, inside the window in UTC.
    $promotionRow('aaaa0000000000000000000000000022', 'HW Engage prize winter10 2026-10-25 ' . substr($customer, 0, 8), [$customer], '2026-10-25 01:50:00'),
];
[$f15Code, $f15Lines] = $runCommand([
    'customer' => $customer,
    'from' => '2026-10-25 02:45:00',
    'to' => '2026-10-25 03:15:00',
], $f15Rows, 'Europe/Berlin');
check($f15Code === 0, 'F15: the DST window run answers code 0');
check($printedIds($f15Lines) === ['aaaa0000000000000000000000000022'],
    'F15: only the second 02:50 (plus one hour) is selected');
check(preg_grep('/Europe\/Berlin/', $f15Lines) !== [], 'F15: the command prints the zone');
check(preg_grep('/window in UTC: from 2026-10-25 01:45:00 to 2026-10-25 02:15:00/', $f15Lines) !== [],
    'F15: the command prints the window boundaries in UTC');
$checks++;

// --- F16: the window edges are inclusive by moments ----------------------------------

$f16Rows = [
    // Exactly on the from edge 10:00:00, one second before it, one second after it.
    $promotionRow('aaaa0000000000000000000000000023', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:00'),
    $promotionRow('aaaa0000000000000000000000000024', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 09:59:59'),
    $promotionRow('aaaa0000000000000000000000000025', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:01'),
];
[, $f16FromLines] = $runCommand(['customer' => $customer, 'from' => '2026-12-07 10:00:00', 'to' => '2026-12-07 18:00:00'], $f16Rows, 'UTC');
check($printedIds($f16FromLines) === ['aaaa0000000000000000000000000023', 'aaaa0000000000000000000000000025'],
    'F16: a creation exactly on the from edge is selected, a second earlier is not');
[, $f16ToLines] = $runCommand(['customer' => $customer, 'from' => '2026-12-07 08:00:00', 'to' => '2026-12-07 10:00:00'], $f16Rows, 'UTC');
check($printedIds($f16ToLines) === ['aaaa0000000000000000000000000023', 'aaaa0000000000000000000000000024'],
    'F16: a creation exactly on the to edge is selected, a second later is not');
$checks++;

// --- F17: the D anchor and the channel shape -----------------------------------------

$f17Base = ['customer' => $customer, 'from' => '2026-12-01 00:00:00', 'to' => '2026-12-31 23:59:59'];
foreach ([
    'a prize with a trailing newline' => ['prize' => "winter10\n"],
    'a customer with a trailing newline' => ['customer' => $customer . "\n"],
    'a channel that is not 32 hex' => ['channel' => 'zz'],
] as $f17Label => $f17Extra) {
    [$f17Code, , $f17Repo] = $runCommand($f17Extra + $f17Base, [$rowSelected]);
    check($f17Code === 1, "F17: $f17Label answers code 1");
    check($f17Repo->searchCalls === 0 && $f17Repo->updates === [] && $f17Repo->creates === [],
        "F17: $f17Label never reaches the repository");
}
$checks++;

// --- F18: the prize id compares literally --------------------------------------------

$f18Rows = [
    $promotionRow('aaaa0000000000000000000000000026', 'HW Engage prize a_b 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:00'),
    $promotionRow('aaaa0000000000000000000000000027', 'HW Engage prize axb 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:00'),
];
[, $f18Lines] = $runCommand($window + ['prize' => 'a_b'], $f18Rows);
check($printedIds($f18Lines) === ['aaaa0000000000000000000000000026'], 'F18: --prize a_b selects the a_b promotion only');
$checks++;

// --- F20: the prize key stays within 64 characters -----------------------------------

$f20Repo = new FakePromotionRepository();
$f20Connection = new PrizeConnectionDouble();
$serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:' . str_repeat('k', 16),
    'HollywoolEngage.config.promotionPrizes' => str_repeat('k', 16) . '|percent|10|14',
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
], $f20Repo, $f20Connection)->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
$f20Key = (string) ($f20Connection->rows[$customerBytes . '|2026-12-03']['prize_key'] ?? '');
check(\strlen($f20Key) <= 64, 'F20: a 16 character prize id and a 32 character promotion id keep the key within 64 characters');
check($f20Key === 'promotion:' . str_repeat('k', 16) . ':' . (string) ($f20Repo->creates[0]['id'] ?? ''),
    'F20: the key carries the prize id and the promotion hex');
$checks++;

// --- F21: a window across midnight UTC days ------------------------------------------

$f21Rows = [
    $promotionRow('aaaa0000000000000000000000000028', 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 23:45:00'),
    $promotionRow('aaaa0000000000000000000000000029', 'HW Engage prize winter10 2026-12-08 ' . substr($customer, 0, 8), [$customer], '2026-12-08 00:05:00'),
    $promotionRow('aaaa0000000000000000000000000030', 'HW Engage prize winter10 2026-12-08 ' . substr($customer, 0, 8), [$customer], '2026-12-08 00:20:00'),
];
[, $f21Lines] = $runCommand(['customer' => $customer, 'from' => '2026-12-07 23:30:00', 'to' => '2026-12-08 00:15:00'], $f21Rows, 'UTC');
check($printedIds($f21Lines) === ['aaaa0000000000000000000000000028', 'aaaa0000000000000000000000000029'],
    'F21: a window from 23:30 to 00:15 UTC crosses the day boundary and selects the right rows');
$checks++;

// --- P14: the promotions registry ----------------------------------------------------

$registryPath = dirname(__DIR__, 6) . '/docs/kb/PROMOTIONS_REGISTRY.md';
if (is_file($registryPath)) {
    $registry = (string) file_get_contents($registryPath);
    check($registry !== '', 'P14: the promotions registry is readable');
    $p14Row = null;
    foreach (preg_split('/\R/', $registry) ?: [] as $line) {
        if (str_starts_with($line, '| `engage-prize`')) {
            $p14Row = $line;
            break;
        }
    }
    check($p14Row !== null, 'P14: the registry carries the engage-prize row');
    check($p14Row !== null && str_contains($p14Row, 'shopware_promotion'),
        'P14: the engage-prize row names the shopware_promotion mechanic');
    $checks++;
} else {
    fwrite(STDERR, "note: docs/kb/PROMOTIONS_REGISTRY.md is absent in the open snapshot\n");
}

// --- P15: hygiene --------------------------------------------------------------------

$loyaltyNeedle = 'Hollywool' . 'Loyalty';
$offenders = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $loyaltyNeedle)) {
        $offenders[] = $file->getPathname();
    }
}
check($offenders === [], 'P15: src/ names no loyalty plugin');
$servicesXml = (string) file_get_contents($src . '/Resources/config/services.xml');
check(!str_contains($servicesXml, 'Loyalty'), 'P15: services.xml names no loyalty anywhere');
$checks++;

// --- F22: promotion door repeat returns issued snapshot even after settings change ---

$f22Repo = new FakePromotionRepository();
$f22Connection = new PrizeConnectionDouble();
$f22First = $serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
    'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
], $f22Repo, $f22Connection)->open($customer, $channel, new Context(), $now('2026-12-03 12:00:00'));
$f22AfterEdit = $serviceWith([
    'HollywoolEngage.config.calendarDoors' => '3:promotion:winter10',
    'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|20|30',
    'HollywoolEngage.config.calendarPromotionPrizes' => true,
], $f22Repo, $f22Connection)->open($customer, $channel, new Context(), $now('2026-12-03 18:00:00'));
check(($f22First['ok'] ?? null) === true && ($f22AfterEdit['repeat'] ?? null) === true
    && \count($f22Repo->creates) === 1
    && ($f22AfterEdit['prize']['value'] ?? null) === 10.0
    && ($f22AfterEdit['prize']['discountType'] ?? '') === 'percent'
    && ($f22AfterEdit['prize']['validUntil'] ?? '') === '2026-12-17',
    'F22: repeat after admin settings change returns issued 10% and 14d validUntil without creating second promotion');
$checks++;

// --- F23: rollback switches off only calendar promotions, leaving wheel prizes active -

$f23CalendarId = 'aaaa0000000000000000000000000091';
$f23WheelId = 'aaaa0000000000000000000000000092';
$f23CalendarRow = $promotionRow($f23CalendarId, 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:00');
$f23WheelRow = $promotionRow($f23WheelId, 'HW Engage prize winter10 2026-12-07 ' . substr($customer, 0, 8), [$customer], '2026-12-07 10:00:00');
$f23Conn = new PrizeConnectionDouble();
$f23Conn->seedRow($customerBytes, '2026-12-07', [
    'streak_after' => 1,
    'prize_type' => 'promotion',
    'prize_value' => 0,
    'prize_key' => 'promotion:winter10:' . $f23CalendarId,
    'issued_at' => '2026-12-07 10:00:00.000',
]);
[$f23Code, $f23Lines, $f23Repo] = $runCommand($window + ['apply' => true], [$f23CalendarRow, $f23WheelRow], 'UTC', $f23Conn);
check($f23Code === 0
    && $f23Repo->updates === [['id' => $f23CalendarId, 'active' => false]]
    && $printedIds($f23Lines) === [$f23CalendarId],
    'F23: rollback with --apply switches off only the calendar promotion and leaves the wheel promotion active');
$checks++;

report($checks);
