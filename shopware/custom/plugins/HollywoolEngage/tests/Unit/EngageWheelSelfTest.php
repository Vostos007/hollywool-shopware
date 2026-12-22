<?php declare(strict_types=1);

/**
 * Engage wheel self-test (order S5): the one free spin per day on stubs, no Shopware
 * vendor needed. Framework classes come from FrameworkStubs.php plus CalendarStubs.php;
 * the connection, the config store, the award port, the repositories, the code
 * factory, the mailer, the logger and the channel context are this file's own doubles.
 *
 * W1. Wheel flag off, guest, null customer, called directly: NotFoundHttpException,
 *     no spin (in the shop _loginRequired on this JSON route makes the core answer
 *     HTTP 403 "Customer is not logged in." before the controller runs).
 * W2. Origin missing and foreign: 403 with reason origin and no spin; the shop host
 *     passes.
 * W3. An empty pick key, empty sectors, an invalid line, a duplicate key, one sector
 *     and a promotion sector without its pool prize: notConfigured, no row, no port
 *     call.
 * W4. The pick is deterministic: the same customer and day answer the same sector on
 *     five calls; the literal expectations for another day and another customer hold
 *     (fixed pick key, fixed sectors).
 * W5. On 1000 different customers the sector shares stay within 5 percentage points
 *     of the weights.
 * W6. A none sector with prizes off: ok, a row with type none, issued true, no
 *     external call.
 * W7. A points sector with wheelPrizes off: awardingOff, no row, the port untouched.
 * W8. The same sector with the flag on and the port refusing: awardingOff, no row,
 *     the port called exactly once with wheel_spin and wheel:date.
 * W9. The port awarding: ok, a row with type points and the value.
 * W10. A repeat on the same day: repeat true, the same sector, the port and the
 *      issuing never run a second time, one row.
 * W11. The race: a completed stored row answers from what is stored with 0 inserts
 *      affected; a pending stored row answers awardingOff, nothing written.
 * W12. A promotion sector: one issuePersonal create with the wheel reference; its
 *      exception answers awardingOff without a row (the connection double remembers
 *      the rollback).
 * W13. A code sector: the code generated once with the handed out codes as the
 *      blacklist, the code row carries promotionId and the code, while the spin
 *      row owns the customer and reference; the answer carries the code.
 * W14. The code promotion missing, inactive, without individual codes or with an
 *      empty pattern: a refusal without a row and without a code row.
 * W15. A physical sector: the row keeps processed_at empty; with a staff address the
 *      mail goes out once with the label and the customer number; an empty address
 *      sends nothing; a mail error never cancels the prize (error in the journal).
 * W16. The pick key never reaches the answer, the state or the template.
 * W17. state: not spun today before the spin; after the spin spunToday with the last
 *      result matching the row; the sectors in plan order with weights and the
 *      title for the locale, English fallback.
 * W18. The staff command: the list prints only the unprocessed rows inside the
 *      window, done marks processed_at, a bad option answers code 1.
 * W19. Plugin migrations: numbers rise, the file name number equals the returned
 *      number, the wheel table cascades with the customer.
 * W20. No innerHTML in the script; the wheel draws with CSS and loads nothing
 *      external: no http, https, import or script tag in the public assets.
 * W21. Hygiene: src/ names no loyalty plugin, services.xml names no loyalty at all.
 * W23. A physical sector obeys the prize flag: with wheelPrizes off the answer is
 *      awardingOff, no row stays, no staff mail goes out.
 * W24. Points, promotion and code sectors obey the issuing master switch: with
 *      wheelPrizes on and awarding off the answer is awardingOff without a row, the
 *      port and the promotion issuing are never called.
 * W25. awarding(): the tasks flag plays no role; the club flag and the awarding
 *      setting decide.
 * W26. The staff mail itself: an empty sender address sends nothing and throws
 *      nothing, a missing customer sends nothing, the normal case sends one mail.
 * W27. The Context stub offers the two core creators and no createCLI; no src file
 *      calls the removed createCLI method of the core Context.
 * W28. Repository wiring: every plugin service with an EntityRepository constructor
 *      parameter carries an explicit .repository service argument, a copy without
 *      the customer.repository argument turns the check red.
 * W29. The code prize: issue names the row id, the prize key is
 *      code:<promotion hex>:<code row hex>, codeOf answers the code to its owner
 *      only, the state after the spin and the repeat answer carry the code.
 * W30. A legacy promotion prize without a snapshot uses the current pool.
 * W31 to W38. Core readers, sparse codes, owned spins, complete plans, issued
 *      snapshots, core mail settings, real Twig and executable script checks.
 * W39 to W44. Code master switch, useCodes, reader hygiene, localized snapshots,
 *      channel sender settings and truthful done confirmations.
 *
 * The request body never picks the sector: a sector parameter in the body is
 * ignored, the server answers its own pick.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageWheelSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\CodePrizeIssuer;
use Hollywool\Engage\Award\PromotionPrizeIssuer;
use Hollywool\Engage\Command\EngagePrizesListCommand;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\PhysicalPrizeNotifier;
use Hollywool\Engage\Service\PromotionPrizePlan;
use Hollywool\Engage\Service\WheelPlan;
use Hollywool\Engage\Service\WheelService;
use Hollywool\Engage\Storefront\Controller\WheelController;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

ini_set('display_errors', 'stderr');

require dirname(__DIR__, 6) . '/tests/shopware/pdp_v2_render/autoload_twig.php';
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
    'Award/DayStreakLedger.php',
    'Award/CodePrizeIssuer.php',
    'Award/BudgetCapAwardPort.php',
    'Award/PointsLedger.php',
    'Award/PromotionPrizeIssuer.php',
    'Award/RefusingAwardPort.php',
    'Command/EngagePrizeRollbackCommand.php',
    'Command/EngagePrizesListCommand.php',
    'Migration/Migration1793003000EngageWheelSpin.php',
    'Service/CalendarOpeningRefused.php',
    'Service/CalendarPlan.php',
    'Service/CalendarService.php',
    'Service/ChallengeRefused.php',
    'Service/ChallengeService.php',
    'Service/BudgetCapService.php',
    'Service/CoinService.php',
    'Service/EnergyService.php',
    'Service/EngageConfig.php',
    'Service/GameRules.php',
    'Service/Game/CatchRules.php',
    'Service/Game/DealFilter.php',
    'Service/Game/JumpsRules.php',
    'Service/Game/Match3Engine.php',
    'Service/Game/Match3Rules.php',
    'Service/Game/PairsGame.php',
    'Service/Game/ReadyCheck.php',
    'Service/Game/DealHints.php',
    'Service/Game/DealReveal.php',
    'Service/Game/QuizRules.php',
    'Service/GameResult.php',
    'Service/GameRulesRegistry.php',
    'Service/GameSessionRefused.php',
    'Service/GameSessionService.php',
    'Service/ManualTaskPlan.php',
    'Service/PairsRules.php',
    'Service/OriginGuard.php',
    'Service/PhysicalPrizeNotifier.php',
    'Service/ProfileStore.php',
    'Service/RatingService.php',
    'Service/QuizProductSuggester.php',
    'Service/TaskCatalog.php',
    'Service/TaskClaimRefused.php',
    'Service/TaskService.php',
    'Service/StreakService.php',
    'Service/PromotionPrizePlan.php',
    'Service/WheelPlan.php',
    'Service/WheelPrizeRefused.php',
    'Service/WheelService.php',
    'Storefront/Controller/CalendarController.php',
    'Storefront/Controller/ChallengesController.php',
    'Storefront/Controller/ClubController.php',
    'Storefront/Controller/QuizController.php',
    'Storefront/Controller/RatingController.php',
    'Storefront/Controller/TaskController.php',
    'Storefront/Controller/WalletController.php',
    'Storefront/Controller/WheelController.php',
    'Storefront/Controller/GameController.php',
    'Subscriber/TaskEventSubscriber.php',
    'ScheduledTask/EngageBirthdayTask.php',
    'ScheduledTask/EngageBirthdayTaskHandler.php',
    'Storefront/Twig/EngageTwigExtension.php',
    'Storefront/Twig/ClubCardExtension.php',
] as $file) {
    require $src . '/' . $file;
}

$checks = 0;

// --- Doubles -------------------------------------------------------------------------

/** System config stand-in with the string and int reads the wheel settings need. */
final class WheelConfigDouble extends SystemConfigService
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
final class WheelPortDouble implements AwardPort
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
 * Connection double without a database: spin rows live in a map keyed by the
 * customer bytes and the date, the staff list rows in a plain list, the handed out
 * individual codes in another list. transactional() rolls the spin rows back when
 * the closure throws, so a refused prize provably leaves no pending row behind.
 */
final class WheelConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];
    /** When 0, the next INSERT IGNORE behaves as if another writer owns the row. */
    public int $nextInsertAffected = 1;
    public int $insertCalls = 0;
    /** begin/commit/rollback trail of transactional(). */
    public array $txLog = [];
    /** @var list<array<string, mixed>> */
    public array $commandRows = [];
    /** @var list<string> */
    public array $codeRows = [];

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
        if (str_starts_with($sql, 'INSERT IGNORE INTO `engage_wheel_spin`')) {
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
                'sector_key' => (string) $params['s'],
                'prize_type' => 'pending',
                'prize_value' => 0,
                'prize_key' => null,
                'prize_payload' => null,
                'issued_at' => null,
                'processed_at' => null,
            ];

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_wheel_spin`') && str_contains($sql, '`processed_at`')) {
            $key = self::key($params);
            if (!isset($this->rows[$key]) || $this->rows[$key]['prize_type'] !== 'physical'
                || $this->rows[$key]['processed_at'] !== null) {
                return 0;
            }
            $this->rows[$key]['processed_at'] = (string) $params['n'];

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_wheel_spin`')) {
            $key = self::key($params);
            if (!isset($this->rows[$key])) {
                return 0;
            }
            $this->rows[$key]['prize_type'] = (string) $params['type'];
            $this->rows[$key]['prize_value'] = (int) $params['value'];
            $this->rows[$key]['prize_key'] = $params['prizeKey'];
            if (str_contains($sql, '`prize_payload` = :prizePayload')) {
                $this->rows[$key]['prize_payload'] = $params['prizePayload'];
            }
            $this->rows[$key]['issued_at'] = (string) $params['n'];

            return 1;
        }

        return 0;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM `engage_wheel_spin`')) {
            $row = $this->rows[self::key($params)] ?? false;
            if ($row !== false && !str_contains($query, '`prize_payload`')) {
                unset($row['prize_payload']);
            }

            return $row;
        }

        return false;
    }

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        if (str_contains($query, 'FROM `engage_wheel_spin`')) {
            $out = [];
            foreach ($this->commandRows as $row) {
                if ((string) $row['prize_type'] !== 'physical') {
                    continue;
                }
                if ($row['processed_at'] !== null) {
                    continue;
                }
                if ((string) $row['created_at'] < (string) $params['since']) {
                    continue;
                }
                $out[] = $row;
            }
            usort($out, static fn (array $a, array $b): int => [$a['day_date'], bin2hex((string) $a['customer_id'])] <=> [$b['day_date'], bin2hex((string) $b['customer_id'])]);

            return $out;
        }

        return [];
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        foreach ($this->rows as $key => $row) {
            if (($row['prize_key'] ?? null) === ($params['prizeKey'] ?? null)
                && (!str_contains($query, '`customer_id` = :c') || str_starts_with($key, $params['c'] . '|'))) {
                return 1;
            }
        }

        return false;
    }

    public function fetchFirstColumn(string $query, array $params = [], array $types = []): array
    {
        if (str_contains($query, 'FROM `promotion_individual_code`')) {
            return $this->codeRows;
        }

        return [];
    }

    /** @param array<string, mixed> $fields */
    public function seedRow(string $customerBytes, string $date, array $fields): void
    {
        $this->rows[$customerBytes . '|' . $date] = $fields + [
            'sector_key' => 'alpha',
            'prize_type' => 'pending',
            'prize_value' => 0,
            'prize_key' => null,
            'issued_at' => null,
            'processed_at' => null,
        ];
    }
}

/** Repository stand-in for promotions, individual codes and customers. */
final class WheelSearchRepositoryDouble extends \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository
{
    /** @var list<object> */
    public array $rows = [];
    /** @var list<array<string, mixed>> */
    public array $creates = [];
    public int $searchCalls = 0;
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

    /** @return list<object> */
    public function search(\Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $criteria, \Shopware\Core\Framework\Context $context): array
    {
        $this->searchCalls++;

        return $this->rows;
    }
}

/** Code factory stand-in: records the call, answers a fixed code. */
final class WheelCodeServiceDouble extends \Shopware\Core\Checkout\Promotion\Util\PromotionCodeService
{
    /** @var list<array{pattern: string, amount: int, blacklist: list<string>}> */
    public array $calls = [];
    public string $code = 'HW-ABCD1234';
    public bool $empty = false;

    public function generateIndividualCodes(string $pattern, int $amount, array $codeBlacklist = []): array
    {
        $this->calls[] = ['pattern' => $pattern, 'amount' => $amount, 'blacklist' => $codeBlacklist];

        return $this->empty ? [] : [\count($codeBlacklist) => $this->code];
    }
}

/** Mailer stand-in: records every send, can be told to throw. */
final class WheelMailerDouble implements \Symfony\Component\Mailer\MailerInterface
{
    /** @var list<object> */
    public array $sent = [];
    public ?\Throwable $thrown = null;

    public function send($message, $envelope = null): void
    {
        if ($this->thrown !== null) {
            throw $this->thrown;
        }
        $this->sent[] = $message;
    }
}

/** Logger stand-in: records the error journal entries. */
final class WheelLoggerDouble implements \Psr\Log\LoggerInterface
{
    /** @var list<array{0: string, 1: string}> */
    public array $records = [];

    public function emergency(string|\Stringable $message, array $context = []): void
    {
    }

    public function alert(string|\Stringable $message, array $context = []): void
    {
    }

    public function critical(string|\Stringable $message, array $context = []): void
    {
    }

    public function error(string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['error', (string) $message, $context];
    }

    public function warning(string|\Stringable $message, array $context = []): void
    {
    }

    public function notice(string|\Stringable $message, array $context = []): void
    {
    }

    public function info(string|\Stringable $message, array $context = []): void
    {
    }

    public function debug(string|\Stringable $message, array $context = []): void
    {
    }

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        if ($level === 'error') {
            $this->error($message, $context);
        }
    }
}

/** Console input stand-in: a plain option map with the configure defaults. */
final class WheelInputDouble implements \Symfony\Component\Console\Input\InputInterface
{
    public function __construct(
        private readonly array $options = [],
        private readonly array $defaults = [],
    ) {
    }

    public function getOption(string $name): mixed
    {
        return $this->options[$name] ?? $this->defaults[$name] ?? null;
    }
}

/** Console output stand-in: collects the lines. */
final class WheelOutputDouble implements \Symfony\Component\Console\Output\OutputInterface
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

final class WheelCustomerDouble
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

final class WheelChannelContextDouble extends SalesChannelContext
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
 * the Origin header and the request body bag. The wheel never reads the body; the
 * bag exists so that a sector parameter can ride along and be ignored.
 */
final class WheelRequestDouble extends \Symfony\Component\HttpFoundation\Request
{
    public $headers;
    public $request;

    public function __construct(private readonly string $host, private readonly ?string $origin, array $body = [])
    {
        $this->headers = new class($origin) {
            public function __construct(private readonly ?string $origin)
            {
            }

            public function get(string $name): ?string
            {
                return strcasecmp($name, 'Origin') === 0 ? $this->origin : null;
            }
        };
        $this->request = new class($body) {
            public function __construct(private readonly array $values)
            {
            }

            public function get(string $key): mixed
            {
                return $this->values[$key] ?? null;
            }
        };
    }

    public function getHost(): string
    {
        return $this->host;
    }
}

/** Wheel service stand-in for controller wiring checks: records, never computes. */
final class WheelServiceDouble extends WheelService
{
    /** @var list<array<string, string>> */
    public array $spinCalls = [];
    /** @var array<string, mixed> */
    public array $answer = [
        'ok' => true,
        'date' => '2027-01-15',
        'repeat' => false,
        'sector' => 'alpha',
        'title' => 'Alpha en',
        'prize' => ['type' => 'none', 'value' => null, 'code' => null, 'validUntil' => null],
        'issued' => true,
    ];

    public function __construct()
    {
        parent::__construct(
            new EngageConfig(new WheelConfigDouble()),
            new WheelPortDouble(),
            new WheelConnectionDouble(),
            new PromotionPrizeIssuer(new WheelSearchRepositoryDouble()),
            new CodePrizeIssuer(
                new WheelSearchRepositoryDouble(),
                new WheelSearchRepositoryDouble(),
                new WheelCodeServiceDouble(),
                new WheelConnectionDouble(),
            ),
            new PhysicalPrizeNotifier(
                new WheelSearchRepositoryDouble(),
                new WheelMailerDouble(),
                new WheelConfigDouble(),
            ),
            new WheelLoggerDouble(),
        );
    }

    public function spin(string $customerId, string $salesChannelId, \Shopware\Core\Framework\Context $context, \DateTimeImmutable $now): array
    {
        $this->spinCalls[] = ['customer' => $customerId, 'channel' => $salesChannelId];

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
        'HollywoolEngage.config.awarding' => false,
        'HollywoolEngage.config.wheel' => true,
        'HollywoolEngage.config.wheelPrizes' => false,
        'HollywoolEngage.config.wheelSectors' => '',
        'HollywoolEngage.config.wheelPickKey' => '',
        'HollywoolEngage.config.physicalPrizeNotifyEmail' => '',
        'HollywoolEngage.config.promotionPrizes' => '',
        'HollywoolEngage.config.timeZone' => 'UTC',
    ], $overrides);

    return new EngageConfig(new WheelConfigDouble(['global' => $values]));
};

/** One wheel stack: service plus every double the checks read back. */
$stack = static function (): array {
    return [
        'connection' => new WheelConnectionDouble(),
        'port' => new WheelPortDouble(),
        'repositories' => new WheelSearchRepositoryDouble(),
        'individualCodes' => new WheelSearchRepositoryDouble(),
        'codes' => new WheelCodeServiceDouble(),
        'mailer' => new WheelMailerDouble(),
        'logger' => new WheelLoggerDouble(),
    ];
};

$wheelWith = static function (array $overrides, array $stack) use ($flags): WheelService {
    $senderConfig = $stack['senderConfig'] ?? new WheelConfigDouble(['global' => ['core.basicInformation.email' => 'club@shop.example']]);

    return new WheelService(
        $flags($overrides),
        $stack['port'],
        $stack['connection'],
        new PromotionPrizeIssuer($stack['repositories']),
        new CodePrizeIssuer($stack['repositories'], $stack['individualCodes'], $stack['codes'], $stack['connection']),
        new PhysicalPrizeNotifier($stack['repositories'], $stack['mailer'], $senderConfig),
        $stack['logger'],
    );
};

$controllerWith = static function (EngageConfig $config, WheelService $wheel): WheelController {
    return new WheelController($config, $wheel, new OriginGuard());
};

$now = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

$rowsOf = static fn (WheelConnectionDouble $connection): int => \count($connection->rows);

$basicSectors = 'alpha|30|none|Alpha en|Alpha de|Alpha fr|Альфа ру' . "\n" . 'beta|70|none|Beta en|||';

/** A promotion row shaped like the core entity for the code path. */
$promotionEntity = static function (bool $active, bool $useIndividualCodes, string $pattern, bool $useCodes = true): object {
    return new class($active, $useIndividualCodes, $pattern, $useCodes) {
        public function __construct(
            private readonly bool $active,
            private readonly bool $useIndividualCodes,
            private readonly string $pattern,
            private readonly bool $useCodes,
        ) {
        }

        public function isActive(): bool
        {
            return $this->active;
        }

        public function isUseCodes(): bool
        {
            return $this->useCodes;
        }

        public function isUseIndividualCodes(): bool
        {
            return $this->useIndividualCodes;
        }

        public function getIndividualCodePattern(): string
        {
            return $this->pattern;
        }
    };
};

/** A customer row shaped like the core entity for the staff mail. */
$customerEntity = static function (string $number, string $email): object {
    return new class($number, $email) {
        public function __construct(
            private readonly string $number,
            private readonly string $email,
        ) {
        }

        public function getCustomerNumber(): string
        {
            return $this->number;
        }

        public function getEmail(): string
        {
            return $this->email;
        }
    };
};

/** A code row shaped like the core entity for the stored code read. */
$codeRowEntity = static function (string $id, string $code): object {
    return new class($id, $code) {
        public function __construct(
            private readonly string $id,
            private readonly string $code,
        ) {
        }

        public function getId(): string
        {
            return $this->id;
        }

        public function getCode(): string
        {
            return $this->code;
        }

    };
};

// --- W1: flag off, guest, null customer ----------------------------------------------

$serviceDouble = new WheelServiceDouble();
try {
    $controllerWith($flags(['HollywoolEngage.config.wheel' => false]), $serviceDouble)
        ->spin(new WheelRequestDouble('shop.example', 'https://shop.example'),
            new WheelChannelContextDouble($channel, new WheelCustomerDouble($customer, false)));
    check(false, 'W1: wheel flag off must throw NotFoundHttpException');
} catch (NotFoundHttpException) {
    check($serviceDouble->spinCalls === [], 'W1: the flag off stops before the service');
}
$checks++;
try {
    $controllerWith($flags(), $serviceDouble)
        ->spin(new WheelRequestDouble('shop.example', 'https://shop.example'),
            new WheelChannelContextDouble($channel, new WheelCustomerDouble($customer, true)));
    check(false, 'W1: a guest must get NotFoundHttpException');
} catch (NotFoundHttpException) {
    check($serviceDouble->spinCalls === [], 'W1: a guest stops before the service');
}
$checks++;
try {
    $controllerWith($flags(), $serviceDouble)
        ->spin(new WheelRequestDouble('shop.example', 'https://shop.example'),
            new WheelChannelContextDouble($channel, null));
    check(false, 'W1: a null customer must get NotFoundHttpException');
} catch (NotFoundHttpException) {
    check($serviceDouble->spinCalls === [], 'W1: a null customer stops before the service');
}
$checks++;

// --- W2: origin ----------------------------------------------------------------------

$originChecks = new WheelServiceDouble();
$missing = $controllerWith($flags(), $originChecks)
    ->spin(new WheelRequestDouble('shop.example', null), new WheelChannelContextDouble($channel, new WheelCustomerDouble($customer, false)));
check($missing->status === 403, 'W2: a missing Origin must answer 403');
check(($missing->payload['reason'] ?? '') === 'origin', 'W2: a missing Origin answers reason origin');
check($originChecks->spinCalls === [], 'W2: a missing Origin never reaches the service');
$checks++;
$foreign = $controllerWith($flags(), $originChecks)
    ->spin(new WheelRequestDouble('shop.example', 'https://evil.example'), new WheelChannelContextDouble($channel, new WheelCustomerDouble($customer, false)));
check($foreign->status === 403, 'W2: a foreign Origin must answer 403');
check(($foreign->payload['reason'] ?? '') === 'origin', 'W2: a foreign Origin answers reason origin');
check(\count($originChecks->spinCalls) === 0, 'W2: a foreign Origin never reaches the service');
$checks++;
$own = $controllerWith($flags(), $originChecks)
    ->spin(new WheelRequestDouble('shop.example', 'https://shop.example'), new WheelChannelContextDouble($channel, new WheelCustomerDouble($customer, false)));
check($own->status === 200 && ($own->payload['ok'] ?? null) === true, 'W2: the shop host passes');
check(\count($originChecks->spinCalls) === 1, 'W2: the shop host reaches the service once');
$checks++;

// --- W3: not configured --------------------------------------------------------------

foreach ([
    'empty pick key' => ['HollywoolEngage.config.wheelPickKey' => '', 'HollywoolEngage.config.wheelSectors' => $basicSectors],
    'empty sectors' => ['HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01', 'HollywoolEngage.config.wheelSectors' => ''],
    'invalid line' => ['HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01', 'HollywoolEngage.config.wheelSectors' => "alpha|30|none|A en|||\nbroken line\nbeta|70|none|B en|||"],
    'duplicate key' => ['HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01', 'HollywoolEngage.config.wheelSectors' => "alpha|30|none|A en|||\nalpha|40|none|A2 en|||"],
    'one sector' => ['HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01', 'HollywoolEngage.config.wheelSectors' => 'alpha|30|none|Alpha en|||'],
    'promotion without pool prize' => ['HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01', 'HollywoolEngage.config.wheelSectors' => "alpha|30|promotion:ghost|A en|||\nbeta|70|none|B en|||", 'HollywoolEngage.config.promotionPrizes' => ''],
] as $w3Label => $w3Overrides) {
    $w3Stack = $stack();
    $w3 = $wheelWith($w3Overrides, $w3Stack)
        ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
    check(($w3['ok'] ?? null) === false && ($w3['reason'] ?? '') === 'notConfigured', "W3: $w3Label must answer notConfigured");
    check($rowsOf($w3Stack['connection']) === 0, "W3: $w3Label writes no row");
    check($w3Stack['port']->calls === [], "W3: $w3Label never calls the port");
    $checks++;
}

// --- W4: deterministic pick ----------------------------------------------------------

$w4Overrides = [
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|none|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.awarding' => true,
];
$w4Stack = $stack();
$w4 = $wheelWith($w4Overrides, $w4Stack);
$w4Answers = [];
foreach (range(1, 5) as $w4Run) {
    $w4Answers[] = $w4->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'))['sector'];
}
check($w4Answers === ['alpha', 'alpha', 'alpha', 'alpha', 'alpha'],
    'W4: the same customer and day answer alpha on five calls');
$checks++;
$w4NextDay = $wheelWith($w4Overrides, $stack())
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-16 12:00:00'));
check(($w4NextDay['sector'] ?? '') === 'beta', 'W4: the next day answers beta, literal expectation');
$checks++;
$w4Other = $wheelWith($w4Overrides, $stack())
    ->spin($other, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w4Other['sector'] ?? '') === 'beta', 'W4: another customer answers beta, literal expectation');
$checks++;

// --- W5: weights ---------------------------------------------------------------------

$w5Stack = $stack();
$w5 = $wheelWith($w4Overrides, $w5Stack);
$w5Count = ['alpha' => 0, 'beta' => 0];
foreach (range(1, 1000) as $w5Run) {
    $w5Customer = str_pad(dechex($w5Run), 32, '0', STR_PAD_LEFT);
    $w5Sector = $w5->spin($w5Customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'))['sector'];
    $w5Count[$w5Sector] = ($w5Count[$w5Sector] ?? 0) + 1;
}
check(abs($w5Count['alpha'] / 10 - 30) <= 5 && abs($w5Count['beta'] / 10 - 70) <= 5,
    'W5: the sector shares stay within 5 percentage points of the weights');
$checks++;

// Preview and spin agree on the configured eligibility, including no-prize spins.
foreach ([
    'normal' => [[], true],
    'awarding' => [['HollywoolEngage.config.awarding' => false], false],
    'wheelPrizes' => [['HollywoolEngage.config.wheelPrizes' => false], false],
    'noPrize' => [['HollywoolEngage.config.wheelSectors' => $basicSectors, 'HollywoolEngage.config.wheelPrizes' => false], true],
    'notConfigured' => [['HollywoolEngage.config.wheelSectors' => ''], false],
] as $case => [$overrides, $expected]) {
    $wheel = $wheelWith($overrides + [
        'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
        'HollywoolEngage.config.wheelSectors' => "alpha|30|points:15|Alpha en|||\nbeta|70|none|Beta en|||",
        'HollywoolEngage.config.wheelPrizes' => true,
        'HollywoolEngage.config.awarding' => true,
    ], $stack());
    $at = $now('2027-01-15 12:00:00');
    check(($wheel->state($customer, $channel, 'en-GB', $at)['canClaim'] ?? null) === $expected, 'R6 wheel ' . $case);
    check($wheel->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $at)['ok'] === $expected, 'R6 spin ' . $case);
    check(($wheel->state($customer, $channel, 'en-GB', $at)['canClaim'] ?? null) === false, 'R6 wheel after ' . $case);
}

$clubWheelPreviews = [];
// The club button checks only the predetermined prize against the remaining allowance.
foreach ([
    'points:20' => 20,
    'promotion:winter10' => 0,
    'code:' . str_repeat('c', 32) => 0,
    'physical:socks' => 0,
    'none' => 0,
] as $prize => $points) {
    $otherPrize = $points > 0 ? 'none' : 'points:20';
    $wheel = $wheelWith([
        'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
        'HollywoolEngage.config.wheelSectors' => "alpha|30|$prize|Alpha en|||\nbeta|70|$otherPrize|Beta en|||",
        'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
        'HollywoolEngage.config.wheelPrizes' => true,
        'HollywoolEngage.config.awarding' => true,
    ], $stack());
    $at = $now('2027-01-15 12:00:00');
    $preview = $wheel->state($customer, $channel, 'en-GB', $at, 5);
    check($preview['canClaim'] === ($points <= 5), 'club wheel selected prize fits: ' . $prize);
    check($wheel->state($customer, $channel, 'en-GB', $at, $points)['canClaim'], 'club wheel exact fit: ' . $prize);
    check(!$wheel->state($customer, $channel, 'en-GB', $at, false)['canClaim'], 'club wheel unknown allowance: ' . $prize);
    check(!isset($preview['claimPoints']) && $preview['lastResult'] === null
        && array_keys($preview['sectors'][0]) === ['key', 'weight', 'title', 'label'],
        'club wheel page state has only public sector information: ' . $prize);
    $clubWheelPreviews[] = $preview;
    $checks++;
}

// --- W6: none sector, awarding off vs awarding on with prizes off ----------------

$w6OffStack = $stack();
$w6Off = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => $basicSectors,
    'HollywoolEngage.config.awarding' => false,
], $w6OffStack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w6Off['ok'] ?? null) === false && ($w6Off['reason'] ?? '') === 'awardingOff',
    'W6: a none sector with awarding off answers awardingOff');
check($rowsOf($w6OffStack['connection']) === 0
    && $w6OffStack['port']->calls === []
    && $w6OffStack['mailer']->sent === []
    && $w6OffStack['codes']->calls === [],
    'W6: a none sector with awarding off writes no row and makes no external call');

$w6Stack = $stack();
$w6 = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => $basicSectors,
    'HollywoolEngage.config.awarding' => true,
    'HollywoolEngage.config.wheelPrizes' => false,
], $w6Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w6['ok'] ?? null) === true && ($w6['prize']['type'] ?? '') === 'none' && ($w6['issued'] ?? null) === true,
    'W6: a none sector opens with awarding on and prizes off');
$w6Row = $w6Stack['connection']->rows[$customerBytes . '|2027-01-15'] ?? null;
check($w6Row !== null && $w6Row['prize_type'] === 'none' && $w6Row['issued_at'] !== null,
    'W6: the row stores the none prize with issued_at filled');
check($w6Stack['port']->calls === [] && $w6Stack['mailer']->sent === [] && $w6Stack['codes']->calls === [],
    'W6: a none sector makes no external call');
$checks++;

// --- W7: points sector, prizes off ---------------------------------------------------

$w7Stack = $stack();
$w7 = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|points:15|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.wheelPrizes' => false,
], $w7Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w7['ok'] ?? null) === false && ($w7['reason'] ?? '') === 'awardingOff', 'W7: prizes off answers awardingOff');
check($w7Stack['port']->calls === [] && $rowsOf($w7Stack['connection']) === 0, 'W7: the port is never called and no row stays');
$checks++;

// --- W8: points sector, prizes on, port refuses --------------------------------------

$w8Stack = $stack();
$w8Stack['port']->answer = false;
$w8 = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|points:15|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.wheelPrizes' => true,
    'HollywoolEngage.config.awarding' => true,
], $w8Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w8['ok'] ?? null) === false && ($w8['reason'] ?? '') === 'awardingOff', 'W8: a refused port answers awardingOff');
check(\count($w8Stack['port']->calls) === 1, 'W8: the port was called exactly once');
$w8Call = $w8Stack['port']->calls[0] ?? [];
check(($w8Call['action'] ?? '') === 'wheel_spin' && ($w8Call['reference'] ?? '') === 'wheel:2027-01-15',
    'W8: the port call names wheel_spin and references wheel:date');
check(($w8Call['points'] ?? 0) === 15 && ($w8Call['customer'] ?? '') === $customer && ($w8Call['channel'] ?? '') === $channel,
    'W8: the port call carries the points, the customer and the channel');
check($rowsOf($w8Stack['connection']) === 0, 'W8: no row stays behind, pending included');
$checks++;

// --- W9: the port awards -------------------------------------------------------------

$w9Stack = $stack();
$w9 = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|points:15|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.wheelPrizes' => true,
    'HollywoolEngage.config.awarding' => true,
], $w9Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w9['ok'] ?? null) === true && ($w9['prize']['type'] ?? '') === 'points' && ($w9['prize']['value'] ?? 0) === 15,
    'W9: an awarded sector answers ok with points 15');
$w9Row = $w9Stack['connection']->rows[$customerBytes . '|2027-01-15'] ?? null;
check($w9Row !== null && $w9Row['prize_type'] === 'points' && (int) $w9Row['prize_value'] === 15,
    'W9: the row stores the points prize and the value');
check(($w9Row['prize_key'] ?? '') === 'wheel:2027-01-15', 'W9: the row stores the wheel:date key');
$checks++;

// --- W10: repeat on the same day -----------------------------------------------------

$w10Stack = $stack();
$w10 = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|points:15|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.wheelPrizes' => true,
    'HollywoolEngage.config.awarding' => true,
], $w10Stack);
$w10First = $w10->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 09:00:00'));
$w10Second = $w10->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 17:00:00'));
check(($w10First['ok'] ?? null) === true && ($w10First['repeat'] ?? null) === false, 'W10: the first spin is no repeat');
check(($w10Second['ok'] ?? null) === true && ($w10Second['repeat'] ?? null) === true, 'W10: the second spin answers repeat');
check(($w10Second['sector'] ?? '') === ($w10First['sector'] ?? ''), 'W10: the repeat names the same sector');
check(\count($w10Stack['port']->calls) === 1, 'W10: the port ran once over two requests');
check($w10Stack['repositories']->creates === [], 'W10: no issuing ran a second time');
check($rowsOf($w10Stack['connection']) === 1, 'W10: one row for the day');
$checks++;

// --- W11: the race -------------------------------------------------------------------

$w11Stack = $stack();
$w11Stack['connection']->seedRow($customerBytes, '2027-01-15', [
    'sector_key' => 'beta',
    'prize_type' => 'none',
    'prize_value' => 0,
    'prize_key' => null,
    'issued_at' => '2027-01-15 08:00:00.000',
]);
$w11Stack['connection']->nextInsertAffected = 0;
$w11 = $wheelWith($w4Overrides, $w11Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w11['ok'] ?? null) === true && ($w11['repeat'] ?? null) === true && ($w11['sector'] ?? '') === 'beta',
    'W11: the lost race answers the stored sector');
check($w11Stack['port']->calls === [], 'W11: the lost race awards nothing');
check($rowsOf($w11Stack['connection']) === 1, 'W11: no second row appeared');
$checks++;

$w11PendingStack = $stack();
$w11PendingStack['connection']->seedRow($customerBytes, '2027-01-15', [
    'sector_key' => 'alpha',
    'prize_type' => 'pending',
]);
$w11PendingStack['connection']->nextInsertAffected = 0;
$w11Pending = $wheelWith($w4Overrides, $w11PendingStack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w11Pending['ok'] ?? null) === false && ($w11Pending['reason'] ?? '') === 'awardingOff',
    'W11: a stored row that never completed answers awardingOff');
check($rowsOf($w11PendingStack['connection']) === 1 && $w11PendingStack['port']->calls === [],
    'W11: the pending race writes nothing and awards nothing');
$checks++;

// --- W12: promotion sector -----------------------------------------------------------

$w12Overrides = [
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|promotion:winter10|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.promotionPrizes' => 'winter10|percent|10|14',
    'HollywoolEngage.config.wheelPrizes' => true,
    'HollywoolEngage.config.awarding' => true,
];
$w12Stack = $stack();
$w12 = $wheelWith($w12Overrides, $w12Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w12['ok'] ?? null) === true, 'W12: a promotion sector with the flag on opens');
check(\count($w12Stack['repositories']->creates) === 1, 'W12: exactly one issuePersonal create call');
$w12Payload = $w12Stack['repositories']->creates[0] ?? [];
check(str_starts_with((string) ($w12Payload['name'] ?? ''), 'HW Engage prize winter10'),
    'W12: the created promotion carries the issuer name prefix');
$w12Row = $w12Stack['connection']->rows[$customerBytes . '|2027-01-15'] ?? null;
check(($w12Row['prize_key'] ?? '') === 'promotion:winter10:' . ($w12Payload['id'] ?? ''),
    'W12: the row stores the key promotion:<id>:<hex>');
check(($w12['prize']['type'] ?? '') === 'promotion' && ((float) ($w12['prize']['value'] ?? 0)) === 10.0,
    'W12: the answer carries the discount value');
check(($w12['prize']['validUntil'] ?? '') === '2027-01-29', 'W12: the answer carries the last day');
$checks++;

$w12BrokenStack = $stack();
$w12BrokenStack['repositories']->thrown = new \RuntimeException('boom');
$w12Broken = $wheelWith($w12Overrides, $w12BrokenStack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w12Broken['ok'] ?? null) === false && ($w12Broken['reason'] ?? '') === 'awardingOff',
    'W12: a failing issuer answers awardingOff');
check(\count($w12BrokenStack['connection']->rows) === 0, 'W12: the failed spin leaves no row');
check($w12BrokenStack['connection']->txLog !== [] && end($w12BrokenStack['connection']->txLog) === 'rollback',
    'W12: the transaction ends with a rollback');
$checks++;

// --- W13: code sector ----------------------------------------------------------------

$w13CodeId = str_repeat('d', 32);
$w13Stack = $stack();
$w13Stack['repositories']->rows = [$promotionEntity(true, true, 'HW-%s%s%d%d%d%d')];
$w13Stack['connection']->codeRows = ['OLDCODE1'];
$w13 = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|code:$w13CodeId|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.wheelPrizes' => true,
    'HollywoolEngage.config.awarding' => true,
], $w13Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w13['ok'] ?? null) === true && ($w13['prize']['type'] ?? '') === 'code', 'W13: a code sector opens');
check(\count($w13Stack['codes']->calls) === 1, 'W13: the code factory ran exactly once');
$w13Call = $w13Stack['codes']->calls[0] ?? [];
check(($w13Call['pattern'] ?? '') === 'HW-%s%s%d%d%d%d' && ($w13Call['amount'] ?? 0) === 1
    && ($w13Call['blacklist'] ?? []) === ['OLDCODE1'],
    'W13: the code was generated with the handed out codes as the blacklist');
check(\count($w13Stack['individualCodes']->creates) === 1, 'W13: exactly one individual code row');
$w13Code = $w13Stack['individualCodes']->creates[0] ?? [];
check(($w13Code['promotionId'] ?? '') === $w13CodeId && ($w13Code['code'] ?? '') !== '', 'W13: the code row names the promotion and the code');
check(isset($w13Code['id']) && preg_match('/^[0-9a-f]{32}$/', (string) $w13Code['id']) === 1,
    'W13: the code row carries its own id');
check(!array_key_exists('payload', $w13Code), 'W13: an unused code keeps its payload unset');
check(($w13['prize']['code'] ?? '') === ($w13Code['code'] ?? ''), 'W13: the answer carries the code');
$w13Row = $w13Stack['connection']->rows[$customerBytes . '|2027-01-15'] ?? null;
check(($w13Row['prize_key'] ?? '') === 'code:' . $w13CodeId . ':' . ($w13Code['id'] ?? ''),
    'W13: the row stores the code:<hex>:<id> key');
check(!str_contains((string) json_encode($w13Row), (string) ($w13Code['code'] ?? 'x')),
    'W13: the code itself never lands in the spin row');
$checks++;

// --- W14: the code promotion is unusable ---------------------------------------------

foreach ([
    'missing promotion' => [],
    'inactive promotion' => [$promotionEntity(false, true, 'HW-%s%s%d%d%d%d')],
    'no individual codes' => [$promotionEntity(true, false, 'HW-%s%s%d%d%d%d')],
    'empty pattern' => [$promotionEntity(true, true, '')],
] as $w14Label => $w14Rows) {
    $w14Stack = $stack();
    $w14Stack['repositories']->rows = $w14Rows;
    $w14 = $wheelWith([
        'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
        'HollywoolEngage.config.wheelSectors' => "alpha|30|code:$w13CodeId|Alpha en|||\nbeta|70|none|Beta en|||",
        'HollywoolEngage.config.wheelPrizes' => true,
        'HollywoolEngage.config.awarding' => true,
    ], $w14Stack)
        ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
    check(($w14['ok'] ?? null) === false && ($w14['reason'] ?? '') === 'awardingOff', "W14: $w14Label answers awardingOff");
    check(\count($w14Stack['connection']->rows) === 0 && $w14Stack['individualCodes']->creates === [],
        "W14: $w14Label writes no spin row and no code row");
    $checks++;
}

// --- W15: physical sector ------------------------------------------------------------

$w15Overrides = [
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|physical:socks|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.wheelPrizes' => true,
    'HollywoolEngage.config.awarding' => true,
    'HollywoolEngage.config.physicalPrizeNotifyEmail' => 'staff@shop.example',
];
$w15Stack = $stack();
$w15Stack['repositories']->rows = [$customerEntity('1001', 'member@shop.example')];
$w15 = $wheelWith($w15Overrides, $w15Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w15['ok'] ?? null) === true && ($w15['issued'] ?? null) === true, 'W15: a physical sector opens');
$w15Row = $w15Stack['connection']->rows[$customerBytes . '|2027-01-15'] ?? null;
check($w15Row !== null && ($w15Row['prize_key'] ?? '') === 'physical:socks' && $w15Row['processed_at'] === null,
    'W15: the row stores the physical label and keeps processed_at empty');
check(\count($w15Stack['mailer']->sent) === 1, 'W15: the staff mail went out once');
$w15Mail = $w15Stack['mailer']->sent[0] ?? null;
check($w15Mail !== null
    && str_contains($w15Mail->getText(), 'socks')
    && str_contains($w15Mail->getText(), '1001')
    && str_contains($w15Mail->getText(), 'member@shop.example')
    && str_contains($w15Mail->getText(), '2027-01-15'),
    'W15: the mail carries the label, the number, the address and the day');
check($w15Mail !== null && $w15Mail->getTo() === 'staff@shop.example', 'W15: the mail goes to the staff address');
$checks++;

$w15QuietStack = $stack();
$w15QuietStack['repositories']->rows = [$customerEntity('1001', 'member@shop.example')];
$w15Quiet = $wheelWith(array_merge($w15Overrides, ['HollywoolEngage.config.physicalPrizeNotifyEmail' => '']), $w15QuietStack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w15Quiet['ok'] ?? null) === true && $w15QuietStack['mailer']->sent === [],
    'W15: an empty staff address on a physical sector sends no mail');
$checks++;

$w15BrokenStack = $stack();
$w15BrokenStack['repositories']->rows = [$customerEntity('1001', 'member@shop.example')];
$w15BrokenStack['mailer']->thrown = new \RuntimeException('mail down');
$w15Broken = $wheelWith($w15Overrides, $w15BrokenStack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w15Broken['ok'] ?? null) === true && ($w15Broken['issued'] ?? null) === true,
    'W15: a mail error never cancels the prize');
$w15BrokenRow = $w15BrokenStack['connection']->rows[$customerBytes . '|2027-01-15'] ?? null;
check($w15BrokenRow !== null && $w15BrokenRow['issued_at'] !== null, 'W15: the prize row stays complete');
check($w15BrokenStack['logger']->records !== []
    && ($w15BrokenStack['logger']->records[0][0] ?? '') === 'error'
    && ($w15BrokenStack['logger']->records[0][2]['exception'] ?? null) === \RuntimeException::class
    && !str_contains(json_encode($w15BrokenStack['logger']->records, JSON_THROW_ON_ERROR), 'mail down'),
    'W15: the mail failure lands in the journal as an error');
$checks++;

// --- W16: the pick key stays on the server -------------------------------------------

$w16Stack = $stack();
$w16 = $wheelWith($w4Overrides, $w16Stack);
$w16Answer = $w16->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
$w16State = $w16->state($customer, $channel, 'en-GB', $now('2027-01-15 18:00:00'));
$needle = 'pickkey';
check(!str_contains(strtolower((string) json_encode($w16Answer)), $needle)
    && !str_contains(strtolower((string) json_encode($w16State)), $needle),
    'W16: the answer and the state carry no pick key');
$w16Template = (string) file_get_contents($src . '/Resources/views/storefront/page/account/club/index.html.twig');
$w16Script = (string) file_get_contents($src . '/Resources/public/hollywool-engage.js');
check(!str_contains($w16Template, 'wheelPickKey') && !str_contains($w16Script, 'wheelPickKey'),
    'W16: the template and the script never name the pick key');
$checks++;

// --- W17: state ----------------------------------------------------------------------

$w17Stack = $stack();
$w17 = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => $basicSectors,
    'HollywoolEngage.config.awarding' => true,
], $w17Stack);
$w17Before = $w17->state($customer, $channel, 'ru-RU', $now('2027-01-15 08:00:00'));
check(($w17Before['enabled'] ?? null) === true && ($w17Before['configured'] ?? null) === true,
    'W17: the state is enabled and configured');
check(($w17Before['spunToday'] ?? null) === false && ($w17Before['lastResult'] ?? null) === null,
    'W17: before the spin the day is not spun and carries no last result');
$w17Titles = array_map(static fn (array $sector): string => (string) $sector['title'], $w17Before['sectors']);
check($w17Titles === ['Альфа ру', 'Beta en'], 'W17: the ru locale takes the ru title and falls back to en');
$w17Keys = array_map(static fn (array $sector): string => (string) $sector['key'], $w17Before['sectors']);
$w17Weights = array_map(static fn (array $sector): int => (int) $sector['weight'], $w17Before['sectors']);
check($w17Keys === ['alpha', 'beta'] && $w17Weights === [30, 70], 'W17: the sectors follow the plan order with weights');
$w17->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 09:00:00'));
$w17After = $w17->state($customer, $channel, 'ru-RU', $now('2027-01-15 18:00:00'));
check(($w17After['spunToday'] ?? null) === true, 'W17: after the spin the day counts as spun');
check(($w17After['lastResult']['sector'] ?? '') === 'alpha'
    && (($w17After['lastResult']['prize']['type'] ?? '') === 'none'),
    'W17: the last result matches the stored row');
$w17De = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => $basicSectors,
], $stack())
    ->state($customer, $channel, 'de-DE', $now('2027-01-15 08:00:00'));
$w17DeTitles = array_map(static fn (array $sector): string => (string) $sector['title'], $w17De['sectors']);
check($w17DeTitles === ['Alpha de', 'Beta en'], 'W17: the de locale takes the de title and falls back to en');
$checks++;

// --- W18: the staff command ----------------------------------------------------------

$listWith = static function (array $options, array $rows, ?WheelConnectionDouble $connection = null) use ($customer): array {
    $connection = $connection ?? new WheelConnectionDouble();
    foreach ($rows as $row) {
        $connection->commandRows[] = $row + [
            'day_date' => '2027-01-15',
            'customer_id' => hex2bin($customer),
            'prize_type' => 'physical',
            'prize_key' => 'physical:socks',
            'email' => 'member@shop.example',
            'processed_at' => null,
            'created_at' => '2027-01-15 12:00:00.000',
        ];
    }
    $command = new EngagePrizesListCommand($connection);
    $output = new WheelOutputDouble();
    $code = $command->run(new WheelInputDouble($options, ['days' => '30']), $output);

    return [$code, $output->lines, $connection];
};

[$w18Code, $w18Lines, $w18Connection] = $listWith([], [
    ['prize_key' => 'physical:hat', 'processed_at' => '2027-01-16 08:00:00.000'],
    ['day_date' => '2027-01-14', 'created_at' => '2020-01-14 09:00:00.000'],
    [],
    ['day_date' => '2027-01-16', 'prize_key' => 'physical:scarf'],
]);
check($w18Code === 0, 'W18: the list run answers code 0');
$w18Data = array_values(array_filter($w18Lines, static fn (string $line): bool => str_contains($line, '|')));
check(\count($w18Data) === 2, 'W18: only the unprocessed rows inside the window print');
check(str_contains((string) $w18Lines[0], '2027-01-15') && str_contains((string) $w18Lines[0], 'socks'),
    'W18: the list carries the day, the label and the customer address');
check(end($w18Lines) === '2', 'W18: the count prints');
$checks++;

$w18DoneConnection = new WheelConnectionDouble();
$w18DoneConnection->seedRow($customerBytes, '2027-01-15', [
    'sector_key' => 'alpha',
    'prize_type' => 'physical',
    'prize_key' => 'physical:socks',
    'issued_at' => '2027-01-15 12:00:00.000',
]);
[$w18DoneCode, $w18DoneLines, $w18DoneConnection] = $listWith(
    ['done' => $customer . ':2027-01-15'],
    [],
    $w18DoneConnection,
);
check($w18DoneCode === 0, 'W18: the done run answers code 0');
check(($w18DoneConnection->rows[$customerBytes . '|2027-01-15']['processed_at'] ?? null) !== null,
    'W18: done sets processed_at on the wheel row');
check(str_contains((string) end($w18DoneLines), 'done'), 'W18: the done run prints the confirmation');
$checks++;

foreach ([
    'bad days' => ['days' => 'week'],
    'zero days' => ['days' => '0'],
    'bad done shape' => ['done' => 'nope'],
    'bad done day' => ['done' => $customer . ':2027-13-45'],
] as $w18Label => $w18Options) {
    [$w18BadCode, $w18BadLines] = $listWith($w18Options, []);
    check($w18BadCode === 1 && $w18BadLines !== [], "W18: $w18Label answers code 1 with an error");
}
$checks++;

// --- W19: migrations -----------------------------------------------------------------

$w19Files = glob($src . '/Migration/*.php') ?: [];
$w19Numbers = [];
foreach ($w19Files as $w19File) {
    preg_match('/Migration(\d+)/', (string) $w19File, $w19Match);
    $w19Number = (int) ($w19Match[1] ?? 0);
    $w19Numbers[] = $w19Number;
    $w19Source = (string) file_get_contents($w19File);
    preg_match('/return (\d+);/', $w19Source, $w19Return);
    check((int) ($w19Return[1] ?? -1) === $w19Number, 'W19: the file name number equals the returned number');
}
check($w19Numbers !== [] && \count($w19Numbers) === \count(array_unique($w19Numbers)),
    'W19: the migration numbers are unique');
$w19Sorted = $w19Numbers;
sort($w19Sorted);
check($w19Numbers !== [] && $w19Numbers === $w19Sorted, 'W19: the migration numbers rise');
$w19Wheel = (string) file_get_contents($src . '/Migration/Migration1793003000EngageWheelSpin.php');
check(str_contains($w19Wheel, 'CREATE TABLE IF NOT EXISTS `engage_wheel_spin`')
    && str_contains($w19Wheel, 'REFERENCES `customer` (`id`) ON DELETE CASCADE'),
    'W19: the wheel table exists and cascades with the customer');
$checks++;

// --- W20: the public assets ----------------------------------------------------------

$w20Script = (string) file_get_contents($src . '/Resources/public/hollywool-engage.js');
check(!str_contains($w20Script, 'innerHTML'), 'W20: the script builds text via textContent only');
$w20Directory = $src . '/Resources/public';
foreach (glob($w20Directory . '/*') ?: [] as $w20File) {
    if (!is_file($w20File)) {
        continue;
    }
    $w20Content = (string) file_get_contents($w20File);
    check(!str_contains($w20Content, 'http://') && !str_contains($w20Content, 'https://')
        && !preg_match('/\bimport /', $w20Content) && !str_contains($w20Content, '<script'),
        'W20: the wheel draws with CSS and loads nothing external');
}
$checks++;

// --- W21: hygiene --------------------------------------------------------------------

$w21Needle = 'Hollywool' . 'Loyalty';
$w21Offenders = [];
$w21Iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($w21Iterator as $w21File) {
    if ($w21File->isFile() && str_contains((string) file_get_contents($w21File->getPathname()), $w21Needle)) {
        $w21Offenders[] = $w21File->getPathname();
    }
}
check($w21Offenders === [], 'W21: src/ names no loyalty plugin');
$w21Services = (string) file_get_contents($src . '/Resources/config/services.xml');
check(!str_contains($w21Services, 'Loyalty'), 'W21: services.xml names no loyalty anywhere');
$checks++;

// --- W23: a physical sector obeys the prize flag --------------------------------------

$w23Stack = $stack();
$w23Stack['repositories']->rows = [$customerEntity('1001', 'member@shop.example')];
$w23 = $wheelWith(array_merge($w15Overrides, ['HollywoolEngage.config.wheelPrizes' => false]), $w23Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($w23['ok'] ?? null) === false && ($w23['reason'] ?? '') === 'awardingOff',
    'W23: a physical sector with wheelPrizes off answers awardingOff');
check($rowsOf($w23Stack['connection']) === 0, 'W23: no row stays behind');
check($w23Stack['mailer']->sent === [], 'W23: no staff mail goes out');
$checks++;

// --- W24: points, promotion and code obey the issuing master switch --------------------

foreach ([
    'points' => "alpha|30|points:15|Alpha en|||\nbeta|70|none|Beta en|||",
    'promotion' => "alpha|30|promotion:winter10|Alpha en|||\nbeta|70|none|Beta en|||",
    'code' => "alpha|30|code:$w13CodeId|Alpha en|||\nbeta|70|none|Beta en|||",
] as $w24Kind => $w24Sectors) {
    $w24Stack = $stack();
    $w24Stack['repositories']->rows = [$promotionEntity(true, true, 'HW-%s')];
    $w24 = $wheelWith([
        'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
        'HollywoolEngage.config.wheelSectors' => $w24Sectors,
        'HollywoolEngage.config.wheelPrizes' => true,
        'HollywoolEngage.config.awarding' => false,
        'HollywoolEngage.config.promotionPrizes' => $w24Kind === 'promotion' ? 'winter10|percent|10|14' : '',
    ], $w24Stack)
        ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
    check(($w24['ok'] ?? null) === false && ($w24['reason'] ?? '') === 'awardingOff',
        "W24: a $w24Kind sector with wheelPrizes on and awarding off answers awardingOff");
    check($rowsOf($w24Stack['connection']) === 0, "W24: the $w24Kind refusal writes no row");
    check($w24Stack['port']->calls === [] && $w24Stack['repositories']->creates === []
        && $w24Stack['repositories']->searchCalls === 0 && $w24Stack['codes']->calls === []
        && $w24Stack['individualCodes']->creates === [],
        "W24: the $w24Kind refusal never calls the port or either issuer");
    $checks++;
}

// --- J2: physical sector obeys the issuing master switch ------------------------------

$j2Stack = $stack();
$j2Stack['repositories']->rows = [$customerEntity('1001', 'member@shop.example')];
$j2 = $wheelWith(array_merge($w15Overrides, ['HollywoolEngage.config.awarding' => false]), $j2Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($j2['ok'] ?? null) === false && ($j2['reason'] ?? '') === 'awardingOff',
    'J2: a physical sector with awarding off answers awardingOff');
check($rowsOf($j2Stack['connection']) === 0, 'J2: no spin row stays behind');
check($j2Stack['mailer']->sent === [], 'J2: no staff mail goes out');
$checks++;

// --- W25: the issuing master switch ----------------------------------------------------

$w25On = $flags([
    'HollywoolEngage.config.awarding' => true,
    'HollywoolEngage.config.tasks' => false,
]);
check($w25On->awarding($channel) === true,
    'W25: awarding is on with the club on, the awarding setting on and tasks off');
$w25NoClub = $flags([
    'HollywoolEngage.config.awarding' => true,
    'HollywoolEngage.config.club' => false,
]);
check($w25NoClub->awarding($channel) === false, 'W25: awarding is off without the club flag');
$w25NoSetting = $flags([
    'HollywoolEngage.config.awarding' => false,
    'HollywoolEngage.config.tasks' => true,
]);
check($w25NoSetting->awarding($channel) === false, 'W25: awarding is off without its own setting');
$checks++;

// --- W26: the staff mail itself --------------------------------------------------------

$w26Notified = static function (string $sender, array $customerRows) use ($customer): array {
    $mailer = new WheelMailerDouble();
    $repositories = new WheelSearchRepositoryDouble();
    $repositories->rows = $customerRows;
    $notifier = new PhysicalPrizeNotifier(
        $repositories,
        $mailer,
        new WheelConfigDouble(['global' => ['core.basicInformation.email' => $sender]]),
    );
    $failed = false;
    try {
        $notifier->notify($customer, 'socks', '2027-01-15', 'staff@shop.example');
    } catch (\Throwable $w26Error) {
        $failed = true;
    }

    return [$mailer, $failed];
};

[$w26EmptyMailer, $w26EmptyFailed] = $w26Notified('', [$customerEntity('1001', 'member@shop.example')]);
check($w26EmptyMailer->sent === [] && !$w26EmptyFailed,
    'W26: an empty sender address sends no mail and throws no exception');
[$w26MissingMailer, $w26MissingFailed] = $w26Notified('club@shop.example', []);
check($w26MissingMailer->sent === [] && !$w26MissingFailed,
    'W26: a customer that is not found sends no mail');
[$w26NormalMailer, $w26NormalFailed] = $w26Notified('club@shop.example', [$customerEntity('1001', 'member@shop.example')]);
check(\count($w26NormalMailer->sent) === 1 && !$w26NormalFailed,
    'W26: the normal case sends exactly one mail');
$checks++;

// --- W27: the Context creators ---------------------------------------------------------

$w27Context = new \Shopware\Core\Framework\Context();
check(!method_exists($w27Context, 'createCLI')
    && method_exists($w27Context, 'createCLIContext')
    && method_exists($w27Context, 'createDefaultContext'),
    'W27: the Context stub offers the two core creators and no createCLI');
$w27Offenders = [];
$w27Iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($w27Iterator as $w27File) {
    if ($w27File->isFile() && str_contains((string) file_get_contents($w27File->getPathname()), 'Context::createCLI(')) {
        $w27Offenders[] = $w27File->getPathname();
    }
}
check($w27Offenders === [], 'W27: no src file calls the removed createCLI method of the core Context');
$checks++;

// --- W28: repository wiring in services.xml --------------------------------------------

/**
 * Finds wiring violations in a services.xml: every service whose class lives in
 * the plugin and whose constructor takes an EntityRepository parameter must bind
 * that parameter with an explicit service argument whose id ends in .repository;
 * the container cannot autowire that type. Arguments map onto constructor
 * parameters by order, as the container does.
 *
 * @return list<string>
 */
$repositoryWiringViolations = static function (string $servicesXml): array {
    $violations = [];
    $xml = simplexml_load_file($servicesXml);
    if ($xml === false) {
        return ['services.xml does not parse'];
    }
    foreach ($xml->services->service ?? [] as $service) {
        $id = (string) $service['id'];
        if (!str_starts_with($id, 'Hollywool\\Engage\\') || isset($service['alias'])) {
            continue;
        }
        if (!class_exists($id)) {
            $violations[] = "$id is not a loaded class";
            continue;
        }
        $constructor = (new \ReflectionClass($id))->getConstructor();
        if ($constructor === null) {
            continue;
        }
        $arguments = $service->argument ?? [];
        foreach ($constructor->getParameters() as $position => $parameter) {
            $type = $parameter->getType();
            $isRepository = $type instanceof \ReflectionNamedType
                && !$type->isBuiltin()
                && $type->getName() === 'Shopware\\Core\\Framework\\DataAbstractionLayer\\EntityRepository';
            if (!$isRepository) {
                continue;
            }
            $argument = $arguments[$position] ?? null;
            $bound = $argument !== null
                && (string) $argument['type'] === 'service'
                && str_ends_with((string) $argument['id'], '.repository');
            if (!$bound) {
                $violations[] = "$id parameter " . $parameter->getName() . ' has no explicit .repository service argument';
            }
        }
    }

    return $violations;
};

$w28ServicesXml = $src . '/Resources/config/services.xml';
check($repositoryWiringViolations($w28ServicesXml) === [],
    'W28: every plugin service binds its EntityRepository parameters explicitly');
$w28Temp = tempnam(sys_get_temp_dir(), 'engage-services-xml');
$w28Stripped = str_replace(
    '<argument type="service" id="customer.repository"/>',
    '',
    (string) file_get_contents($w28ServicesXml),
);
$w28ProofWritten = $w28Temp !== false && file_put_contents($w28Temp, $w28Stripped) !== false;
check($w28ProofWritten && $repositoryWiringViolations((string) $w28Temp) !== [],
    'W28: without the customer.repository argument the wiring check turns red');
if ($w28Temp !== false) {
    unlink($w28Temp);
}
$checks++;

// W31: core promotion methods, in production code and in every self-test double.
$w31Entity = $promotionEntity(true, true, 'HW-%s');
check(method_exists($w31Entity, 'isActive') && method_exists($w31Entity, 'isUseIndividualCodes')
    && !method_exists($w31Entity, 'get' . 'Active') && !method_exists($w31Entity, 'get' . 'UseIndividualCodes'),
    'W31: the promotion double exposes only the core readers');
foreach ([[$src, '->' . 'get'], [__DIR__, 'function ' . 'get']] as [$w31Root, $w31Prefix]) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($w31Root, FilesystemIterator::SKIP_DOTS)) as $w31File) {
        if (!$w31File->isFile()) {
            continue;
        }
        $w31Content = (string) file_get_contents($w31File->getPathname());
        check(!str_contains($w31Content, $w31Prefix . 'Active(')
            && !str_contains($w31Content, $w31Prefix . 'UseIndividualCodes('),
            'W31: ' . $w31File->getFilename() . ' uses core promotion readers');
    }
}
$checks++;

// W41: the doubles and production readers match the core entity.
check(method_exists($promotionEntity(true, true, 'HW-%s'), 'isUseCodes')
    && $promotionEntity(true, true, 'HW-%s')->isUseCodes(), 'W41: the promotion double defaults to accepting codes');
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $w41File) {
    if ($w41File->isFile()) {
        check(!str_contains((string) file_get_contents($w41File->getPathname()), 'get' . 'UseCodes('),
            'W41: ' . $w41File->getFilename() . ' has no removed code getter');
    }
}
$checks++;

// W32: sparse generated arrays and empty results.
$w32Overrides = [
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|code:$w13CodeId|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.wheelPrizes' => true,
    'HollywoolEngage.config.awarding' => true,
];
foreach ([false, true] as $w32Empty) {
    $w32Stack = $stack();
    $w32Stack['repositories']->rows = [$promotionEntity(true, true, 'HW-%s')];
    $w32Stack['connection']->codeRows = ['OLDCODE1'];
    $w32Stack['codes']->empty = $w32Empty;
    $w32Spin = $wheelWith($w32Overrides, $w32Stack)
        ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
    if ($w32Empty) {
        check(($w32Spin['reason'] ?? '') === 'awardingOff' && $w32Stack['connection']->rows === []
            && $w32Stack['individualCodes']->creates === [] && end($w32Stack['connection']->txLog) === 'rollback',
            'W32: an empty generated array refuses with no writes');
    } else {
        check(($w32Spin['prize']['code'] ?? '') === 'HW-ABCD1234', 'W32: index one carries the generated code');
    }
    $checks++;
}

// W33: ownership belongs to the spin row, never to the unused code payload.
$w33Stack = $stack();
$w33Stack['repositories']->rows = [$promotionEntity(true, true, 'HW-%s')];
$w33Wheel = $wheelWith($w32Overrides, $w33Stack);
$w33Spin = $w33Wheel->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
$w33Created = $w33Stack['individualCodes']->creates[0] ?? [];
check(array_keys($w33Created) === ['id', 'promotionId', 'code'], 'W33: the unused code has only its three DAL fields');
$w33Stack['individualCodes']->rows = [$codeRowEntity((string) ($w33Created['id'] ?? ''), 'HW-ABCD1234')];
$w33Issuer = new CodePrizeIssuer($w33Stack['repositories'], $w33Stack['individualCodes'], $w33Stack['codes'], $w33Stack['connection']);
$w33Key = (string) ($w33Stack['connection']->rows[$customerBytes . '|2027-01-15']['prize_key'] ?? '');
check($w33Issuer->codeOf($w33Key, $customer, new \Shopware\Core\Framework\Context()) === 'HW-ABCD1234',
    'W33: the spin owner can read the code');
check($w33Issuer->codeOf($w33Key, $other, new \Shopware\Core\Framework\Context()) === null,
    'W33: another customer cannot read the code');
$w33Stack['connection']->rows = [];
check($w33Issuer->codeOf($w33Key, $customer, new \Shopware\Core\Framework\Context()) === null,
    'W33: without an owned spin even an existing code is unreadable');
$checks++;

// W34: a missing pool entry invalidates every sector before insertion.
foreach ([$customer, $other] as $w34Customer) {
    $w34Stack = $stack();
    $w34Wheel = $wheelWith(array_merge($w4Overrides, [
        'HollywoolEngage.config.wheelSectors' => "alpha|30|promotion:ghost|A en|||\nbeta|70|none|B en|||",
    ]), $w34Stack);
    check($w34Wheel->state($w34Customer, $channel, 'en', $now('2027-01-15'))['configured'] === false,
        'W34: state rejects the whole plan');
    $w34Spin = $w34Wheel->spin($w34Customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15'));
    check(($w34Spin['reason'] ?? '') === 'notConfigured' && $w34Stack['connection']->rows === []
        && $w34Stack['connection']->insertCalls === 0, 'W34: neither selected sector can consume a spin');
    $checks++;
}

// W35: issued promises survive pool edits and removals, with legacy fallback.
$w35Stack = $stack();
$w35Fresh = $wheelWith($w12Overrides, $w35Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15'));
$w35Payload = json_decode((string) ($w35Stack['connection']->rows[$customerBytes . '|2027-01-15']['prize_payload'] ?? ''), true);
check(($w35Payload['title'] ?? '') === 'Alpha en' && (float) ($w35Payload['value'] ?? 0) === 10.0
    && ($w35Payload['discountType'] ?? '') === 'percent' && ($w35Payload['validUntil'] ?? '') === '2027-01-29',
    'W35: the persisted snapshot carries the issued title, value, type and date');
foreach (['winter10|amount|25.5|7', ''] as $w35Pool) {
    $w35Wheel = $wheelWith(array_merge($w12Overrides, [
        'HollywoolEngage.config.wheelSectors' => $w35Pool === '' ? '' : "alpha|30|promotion:winter10|Changed|||\nbeta|70|none|B en|||",
        'HollywoolEngage.config.promotionPrizes' => $w35Pool,
    ]), $w35Stack);
    $w35State = $w35Wheel->state($customer, $channel, 'en', $now('2027-01-15'));
    $w35Repeat = $w35Wheel->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15'));
    foreach ([$w35State['lastResult'], $w35Repeat] as $w35Result) {
        check(($w35Result['title'] ?? '') === 'Alpha en' && (float) ($w35Result['prize']['value'] ?? 0) === 10.0
            && ($w35Result['prize']['discountType'] ?? '') === 'percent'
            && ($w35Result['prize']['validUntil'] ?? '') === '2027-01-29',
            'W35: changed or removed pool entries cannot rewrite an issued promise');
        $checks++;
    }
}
unset($w35Stack['connection']->rows[$customerBytes . '|2027-01-15']['prize_payload']);
$w35Legacy = $wheelWith(array_merge($w12Overrides, ['HollywoolEngage.config.promotionPrizes' => 'winter10|amount|25.5|7']), $w35Stack)
    ->state($customer, $channel, 'en', $now('2027-01-15'));
check(($w35Legacy['lastResult']['prize']['value'] ?? 0) === 25.5
    && ($w35Legacy['lastResult']['prize']['discountType'] ?? '') === 'amount', 'W35: legacy rows use the current pool');
foreach (['points:15' => ['value', 15], 'physical:socks' => ['label', 'socks']] as $w35Prize => [$w35Field, $w35Expected]) {
    $w35OtherStack = $stack();
    $wheelWith(array_merge($w12Overrides, [
        'HollywoolEngage.config.wheelSectors' => "alpha|30|$w35Prize|Original|||\nbeta|70|none|B en|||",
    ]), $w35OtherStack)->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15'));
    $w35OtherPayload = json_decode((string) ($w35OtherStack['connection']->rows[$customerBytes . '|2027-01-15']['prize_payload'] ?? ''), true);
    check(($w35OtherPayload['title'] ?? '') === 'Original' && ($w35OtherPayload[$w35Field] ?? null) === $w35Expected,
        'W35: points and physical prizes persist their promise');
    $w35NoPlan = $wheelWith([], $w35OtherStack);
    foreach ([$w35NoPlan->state($customer, $channel, 'en', $now('2027-01-15'))['lastResult'],
        $w35NoPlan->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15'))] as $w35Stored) {
        check(($w35Stored['title'] ?? '') === 'Original' && ($w35Stored['prize'][$w35Field] ?? null) === $w35Expected,
            'W35: points and physical promises remain visible without any plan');
    }
    $checks++;
}
check(str_contains($w19Wheel, '`prize_payload` JSON NULL'), 'W35: the unapplied migration declares a nullable JSON snapshot');
$checks++;

// W36: sender precedence matches the core mail service.
foreach ([['primary@shop.example', 'fallback@shop.example', 'primary@shop.example'],
    ['', 'fallback@shop.example', 'fallback@shop.example'], ['', '', '']] as [$w36Primary, $w36Fallback, $w36Expected]) {
    $w36Mailer = new WheelMailerDouble();
    $w36Repo = new WheelSearchRepositoryDouble();
    $w36Repo->rows = [$customerEntity('1001', 'member@shop.example')];
    (new PhysicalPrizeNotifier($w36Repo, $w36Mailer, new WheelConfigDouble(['global' => [
        'core.basicInformation.email' => $w36Primary, 'core.mailerSettings.senderAddress' => $w36Fallback,
    ]])))->notify($customer, 'socks', '2027-01-15', 'staff@shop.example');
    check(\count($w36Mailer->sent) === ($w36Expected === '' ? 0 : 1)
        && ($w36Expected === '' || $w36Mailer->sent[0]->getFrom() === $w36Expected), 'W36: core sender precedence and empty fallback');
    $checks++;
}

// W37: render the real wheel block using the already vendored Twig engine.
preg_match('/{% block engage_club_wheel %}(.*?){% endblock %}/s', $w16Template, $w37Match);
$w37Twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader(), ['autoescape' => 'html', 'strict_variables' => true]);
$w37Twig->addFilter(new \Twig\TwigFilter('trans', static function (string $key, array $parameters = []): string {
    return strtr($key . ' ' . implode(' ', array_values($parameters)), $parameters);
}));
$w37Twig->addFilter(new \Twig\TwigFilter('sw_sanitize', static fn (string $value): string => $value));
$w37State = ['enabled' => true, 'configured' => false, 'sectors' => [], 'spunToday' => true,
    'lastResult' => ['sector' => 'removed', 'title' => 'Issued code', 'prize' => ['type' => 'code', 'code' => 'HW-KEPT']]];
$w37Twig->addFunction(new \Twig\TwigFunction('hw_engage_wheel', static function () use (&$w37State): array { return $w37State; }));
$w37Twig->addFunction(new \Twig\TwigFunction('path', static fn (string $value): string => '/spin'));
$w37Twig->addFunction(new \Twig\TwigFunction('asset', static fn (string $value): string => $value));
$w37Template = $w37Twig->createTemplate($w37Match[1] ?? '');
$w37Stored = $w37State;
$w37Context = ['context' => [], 'app' => ['request' => ['locale' => 'en']]];
$w37State = $clubWheelPreviews[0];
$w37BeforeSpin = $w37Template->render($w37Context);
$w37State = $clubWheelPreviews[4];
check($w37Template->render($w37Context) === $w37BeforeSpin
    && str_contains($w37BeforeSpin, 'data-last-result=""'),
    'W37: the wheel markup reveals no selected sector before spinning');
$w37State = $w37Stored;
$w37Html = $w37Template->render(['context' => [], 'app' => ['request' => ['locale' => 'en']]]);
check(preg_match('/data-hw-engage-wheel-result[^>]*>[^<]*HW-KEPT/s', $w37Html) === 1
    && str_contains($w37Html, 'hollywool.engage.wheel.notConfigured')
    && !str_contains($w37Html, 'data-hw-engage-wheel-disc'), 'W37: a disabled plan still renders the issued code as visible text');
$checks++;
$w37State['configured'] = true;
$w37State['sectors'] = [
    ['key' => 'alpha', 'weight' => 30, 'title' => 'Alpha', 'label' => null],
    ['key' => 'beta', 'weight' => 70, 'title' => 'Beta <gift>', 'label' => null],
];
$w37ConfiguredHtml = $w37Template->render(['context' => [], 'app' => ['request' => ['locale' => 'en']]]);
check(strpos($w37ConfiguredHtml, 'data-hw-engage-wheel-result') < strpos($w37ConfiguredHtml, 'data-hw-engage-wheel-disc'),
    'W37: the stored result precedes the configured wheel');
check(str_contains($w37ConfiguredHtml, '0deg 108deg')
    && str_contains($w37ConfiguredHtml, '108deg 360deg')
    && str_contains($w37ConfiguredHtml, '>Alpha</span>')
    && str_contains($w37ConfiguredHtml, '>Beta &lt;gift&gt;</span>'),
    'W37: configured weights set the sector widths and configured titles are escaped');
$checks++;
$w37OriginalSectors = $w37State['sectors'];
for ($count = 2; $count <= 12; ++$count) {
    $w37State['sectors'] = array_map(
        static fn (int $number): array => ['key' => 'sector' . $number, 'weight' => 1, 'title' => 'Sector ' . $number, 'label' => null],
        range(1, $count),
    );
    $html = $w37Template->render(['context' => [], 'app' => ['request' => ['locale' => 'en']]]);
    preg_match('/conic-gradient\(([^)]*)\)/', $html, $gradient);
    preg_match_all('/#[a-f0-9]{6}/', $gradient[1] ?? '', $colors);
    $stops = $colors[0];
    check(\count($stops) === $count && !in_array(true, array_map(
        static fn (string $one, string $next): bool => $one === $next,
        $stops,
        [...array_slice($stops, 1), $stops[0] ?? ''],
    ), true), 'W37: adjacent sectors differ at count ' . $count);
}
$w37State['sectors'] = $w37OriginalSectors;
$w37State['spunToday'] = false;
$w37State['awarding'] = false;
$w37Paused = $w37Template->render(['context' => [], 'app' => ['request' => ['locale' => 'en']]]);
check(preg_match('/data-hw-engage-wheel-spin\s+disabled/', $w37Paused) === 1,
    'W37: the spin button is disabled when awarding is paused');
$checks++;
$w37State['lastResult']['prize']['code'] = '<b>HW-KEPT</b>';
$w37Escaped = $w37Template->render(['context' => [], 'app' => ['request' => ['locale' => 'en']]]);
check(str_contains($w37Escaped, '&lt;b&gt;HW-KEPT&lt;/b&gt;') && !str_contains($w37Escaped, '<b>HW-KEPT</b>'),
    'W37: the visible result keeps Twig escaping');
$checks++;

// W38: execute the shipped script against a small DOM, including a stale tab.
$w38Script = <<<'JS'
const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
async function run(last, answer, withDisc = true, reducedMotion = false) {
    const result = { textContent: '' }, note = { hidden: true }, disc = { style: {} };
    const button = { disabled: false, addEventListener: (_, fn) => { button.click = fn; } };
    const timers = [];
    const attrs = {
        'data-endpoint': '/spin', 'data-sector-keys': 'alpha,beta', 'data-sector-weights': '30,70',
        'data-sector-labels': 'changed,other', 'data-spun': last ? '1' : '0',
        'data-last-result': last ? JSON.stringify(last) : '',
        'data-text-prize-physical': 'Physical %s', 'data-text-prize-code': 'Code %s'
    };
    const nodes = { '[data-hw-engage-wheel-result]': result, '[data-hw-engage-wheel-note]': note,
        '[data-hw-engage-wheel-disc]': withDisc ? disc : null, '[data-hw-engage-wheel-spin]': withDisc ? button : null };
    const root = { getAttribute: key => attrs[key] || '', querySelector: key => nodes[key] || null };
    vm.runInNewContext(fs.readFileSync(process.argv[1], 'utf8'), {
        document: { querySelectorAll: key => key === '[data-hw-engage-wheel]' ? [root] : [] },
        window: { fetch: () => Promise.resolve({ json: () => Promise.resolve(answer) }), setTimeout: fn => timers.push(fn),
            matchMedia: query => ({ matches: reducedMotion && query === '(prefers-reduced-motion: reduce)' }) }
    });
    if (!last) { button.click(); await new Promise(resolve => setImmediate(resolve)); }
    return { result, disc, button, timers };
}
(async () => {
    const stored = { sector: 'alpha', title: 'Original', prize: { type: 'physical', label: 'socks' } };
    for (const withDisc of [true, false]) {
        const reload = await run(stored, null, withDisc);
        assert.strictEqual(reload.result.textContent, 'Physical socks', 'reload uses the stored label, not current sectors');
    }
    const unknown = await run(null, { ok: true, sector: 'removed', prize: { type: 'code', code: 'HW-KEPT' } });
    assert.strictEqual(unknown.disc.style.transform, undefined, 'an unknown sector cannot animate');
    assert.strictEqual(unknown.timers.length, 0, 'an unknown sector shows immediately');
    assert.strictEqual(unknown.result.textContent, 'Code HW-KEPT');
    assert.strictEqual(unknown.button.disabled, true);
    const known = await run(null, { ok: true, sector: 'alpha', prize: { type: 'code', code: 'HW-NEW' } });
    assert.strictEqual(known.disc.style.transform, 'rotate(2106deg)');
    assert.strictEqual(known.timers.length, 1);
    assert.strictEqual(known.result.textContent, '');
    known.timers[0]();
    assert.strictEqual(known.result.textContent, 'Code HW-NEW');
    const reduced = await run(null, { ok: true, sector: 'alpha', prize: { type: 'code', code: 'HW-NEW' } }, true, true);
    assert.strictEqual(reduced.disc.style.transform, 'rotate(2106deg)');
    assert.strictEqual(reduced.timers.length, 0, 'reduced motion skips the timer');
    assert.strictEqual(reduced.result.textContent, 'Code HW-NEW');
    console.log('OK W38');
})().catch(error => { console.error(error); process.exitCode = 1; });
JS;
$w38Process = proc_open(['node', '-e', $w38Script, $src . '/Resources/public/hollywool-engage.js'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $w38Pipes);
check(\is_resource($w38Process), 'W38: node must run the script checks');
if (\is_resource($w38Process)) {
    $w38Out = stream_get_contents($w38Pipes[1]);
    $w38Errors = stream_get_contents($w38Pipes[2]);
    fclose($w38Pipes[1]);
    fclose($w38Pipes[2]);
    check(proc_close($w38Process) === 0 && trim($w38Out) === 'OK W38', 'W38: ' . $w38Errors);
}
$checks++;

// --- W29: the code comes back to its owner ---------------------------------------------

$w29IssueRepo = new WheelSearchRepositoryDouble();
$w29IssueRepo->rows = [$promotionEntity(true, true, 'HW-%s%s%d%d%d%d')];
$w29Issued = (new CodePrizeIssuer($w29IssueRepo, new WheelSearchRepositoryDouble(), new WheelCodeServiceDouble(), new WheelConnectionDouble()))
    ->issue($customer, $w13CodeId, 'wheel:2027-01-15', new \Shopware\Core\Framework\Context());
check(isset($w29Issued['id'], $w29Issued['code'])
    && preg_match('/^[0-9a-f]{32}$/', (string) $w29Issued['id']) === 1
    && ($w29Issued['code'] ?? '') !== '',
    'W29: issue answers the row id and the code');

$w29Stack = $stack();
$w29Stack['repositories']->rows = [$promotionEntity(true, true, 'HW-%s%s%d%d%d%d')];
$w29 = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|code:$w13CodeId|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.wheelPrizes' => true,
    'HollywoolEngage.config.awarding' => true,
], $w29Stack);
$w29Spin = $w29->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
$w29Created = $w29Stack['individualCodes']->creates[0] ?? [];
// The created code row becomes searchable, the way a real repository holds it.
$w29Stack['individualCodes']->rows = [$codeRowEntity(
    (string) ($w29Created['id'] ?? ''),
    (string) ($w29Created['code'] ?? ''),
)];
$w29State = $w29->state($customer, $channel, 'en-GB', $now('2027-01-15 18:00:00'));
$w29Repeat = $w29->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 20:00:00'));
check(($w29Spin['prize']['code'] ?? null) === ($w29Created['code'] ?? null),
    'W29: the fresh answer carries the code');
check(($w29State['lastResult']['prize']['code'] ?? null) === ($w29Created['code'] ?? null),
    'W29: the state after the spin shows the code in lastResult');
check(($w29Repeat['repeat'] ?? null) === true && (($w29Repeat['prize']['code'] ?? null) === ($w29Created['code'] ?? null)),
    'W29: the repeat answer carries the code');
$w29NoPlan = $wheelWith([], $w29Stack)->state($customer, $channel, 'en', $now('2027-01-15'));
check($w29NoPlan['configured'] === false && ($w29NoPlan['lastResult']['prize']['code'] ?? null) === ($w29Created['code'] ?? null),
    'W33: a removed plan cannot hide the owned code');
$w29Issuer = new CodePrizeIssuer(
    new WheelSearchRepositoryDouble(),
    $w29Stack['individualCodes'],
    new WheelCodeServiceDouble(),
    $w29Stack['connection'],
);
$w29Key = 'code:' . $w13CodeId . ':' . ($w29Created['id'] ?? '');
check($w29Issuer->codeOf($w29Key, $customer, new \Shopware\Core\Framework\Context()) === ($w29Created['code'] ?? null),
    'W29: codeOf answers the code to its owner');
check($w29Issuer->codeOf($w29Key, $other, new \Shopware\Core\Framework\Context()) === null,
    'W29: codeOf answers null to another customer');
$w29DeletedIssuer = new CodePrizeIssuer(
    new WheelSearchRepositoryDouble(),
    new WheelSearchRepositoryDouble(),
    new WheelCodeServiceDouble(),
    $w29Stack['connection'],
);
check($w29DeletedIssuer->codeOf($w29Key, $customer, new \Shopware\Core\Framework\Context()) === null,
    'W29: codeOf answers null for a deleted code row');
$checks++;

// --- W30: the promotion prize comes back from the pool ---------------------------------

$w30Stack = $stack();
$w30 = $wheelWith($w12Overrides, $w30Stack);
$w30->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
$w30State = $w30->state($customer, $channel, 'en-GB', $now('2027-01-15 18:00:00'));
$w30Prize = $w30State['lastResult']['prize'] ?? [];
check(($w30Prize['value'] ?? 'x') === 10.0, 'W30: the stored result carries the discount value');
check(($w30Prize['discountType'] ?? 'x') === 'percent', 'W30: the stored result carries the discount type');
check(($w30Prize['validUntil'] ?? 'x') === '2027-01-29', 'W30: the stored result carries the last day');
$w30Repeat = $w30->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 20:00:00'));
check(($w30Repeat['repeat'] ?? null) === true
    && (($w30Repeat['prize']['value'] ?? 'x') === 10.0)
    && (($w30Repeat['prize']['discountType'] ?? 'x') === 'percent')
    && (($w30Repeat['prize']['validUntil'] ?? 'x') === '2027-01-29'),
    'W30: the repeat answer carries the value, the discount type and the last day');
// Legacy rows without a snapshot still use the current pool.
unset($w30Stack['connection']->rows[$customerBytes . '|2027-01-15']['prize_payload']);
$w30Gone = $wheelWith(array_merge($w12Overrides, ['HollywoolEngage.config.promotionPrizes' => '']), $w30Stack)
    ->state($customer, $channel, 'en-GB', $now('2027-01-15 21:00:00'));
$w30GonePrize = $w30Gone['lastResult']['prize'] ?? [];
check(($w30GonePrize['value'] ?? 'x') === 0 && ($w30GonePrize['discountType'] ?? null) === null
    && ($w30GonePrize['validUntil'] ?? null) === null,
    'W30: a legacy prize that left the pool answers zero and nulls without an error');
$checks++;

// --- the body never picks the sector -------------------------------------------------

// The controller passes the request nowhere; a body parameter must never change the
// answer. The service double answers sector alpha, so a body read would overwrite it.
$w22Answer = $controllerWith($flags($w4Overrides), new WheelServiceDouble())
    ->spin(new WheelRequestDouble('shop.example', 'https://shop.example', ['sector' => 'beta']),
        new WheelChannelContextDouble($channel, new WheelCustomerDouble($customer, false)));
check(($w22Answer->payload['sector'] ?? '') === 'alpha',
    'the body never picks the sector: the server answers its own pick');
$checks++;

// W39: a redeemable code cannot escape the issuing master switch.
$w39Stack = $stack();
$w39Stack['repositories']->rows = [$promotionEntity(true, true, 'HW-%s')];
$w39 = $wheelWith(array_merge($w32Overrides, ['HollywoolEngage.config.awarding' => false]), $w39Stack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15'));
check(($w39['reason'] ?? '') === 'awardingOff' && ($w39['ok'] ?? true) === false
    && $w39Stack['connection']->rows === [] && $w39Stack['codes']->calls === []
    && $w39Stack['individualCodes']->creates === [] && $w39Stack['repositories']->searchCalls === 0
    && $w39Stack['port']->calls === [], 'W39: awarding off refuses code without a row or issuer or port call');
$checks++;

// W40: the promotion must accept codes, not merely have an individual pattern.
foreach ([false, true] as $w40UseCodes) {
    $w40Stack = $stack();
    $w40Stack['repositories']->rows = [$promotionEntity(true, true, 'HW-%s', $w40UseCodes)];
    $w40 = $wheelWith($w32Overrides, $w40Stack)
        ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15'));
    if ($w40UseCodes) {
        check(($w40['ok'] ?? false) === true && ($w40['prize']['code'] ?? '') === 'HW-ABCD1234'
            && $rowsOf($w40Stack['connection']) === 1 && \count($w40Stack['individualCodes']->creates) === 1,
            'W40: a promotion accepting codes issues normally');
    } else {
        check(($w40['reason'] ?? '') === 'awardingOff' && $w40Stack['connection']->rows === []
            && $w40Stack['individualCodes']->creates === [] && $w40Stack['codes']->calls === [],
            'W40: useCodes false refuses without spin or code writes or generation');
    }
    $checks++;
}

// W42: the issued title follows the page locale, even without the original plan.
$w42Stack = $stack();
$w42Wheel = $wheelWith(array_merge($w4Overrides, ['HollywoolEngage.config.wheelSectors' => $basicSectors]), $w42Stack);
$w42Wheel->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15'));
foreach ([$w42Wheel, $wheelWith([], $w42Stack)] as $w42Reader) {
    foreach (['en-GB' => 'Alpha en', 'de-DE' => 'Alpha de', 'fr-FR' => 'Alpha fr', 'ru-RU' => 'Альфа ру', 'es-ES' => 'Alpha en'] as $w42Locale => $w42Title) {
        $w42State = $w42Reader->state($customer, $channel, $w42Locale, $now('2027-01-15'));
        check(($w42State['lastResult']['title'] ?? '') === $w42Title, 'W42: stored title uses ' . $w42Locale . ' with or without a plan');
        $checks++;
    }
    $w42Repeat = $w42Reader->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15'));
    check(($w42Repeat['repeat'] ?? false) === true && ($w42Repeat['title'] ?? '') === 'Alpha en',
        'W42: the repeat uses the same snapshot with its English default');
    $checks++;
}

// W43: the entire spin-to-mail path passes the buyer channel for both sender keys.
foreach ([['primary@shop.example', 'fallback@shop.example', 'primary@shop.example'],
    ['', 'fallback@shop.example', 'fallback@shop.example'], ['', '', '']] as [$w43Primary, $w43Fallback, $w43Expected]) {
    $w43Stack = $stack();
    $w43Stack['repositories']->rows = [$customerEntity('1001', 'member@shop.example')];
    $w43Stack['senderConfig'] = new WheelConfigDouble([
        'global' => ['core.basicInformation.email' => '', 'core.mailerSettings.senderAddress' => ''],
        $channel => ['core.basicInformation.email' => $w43Primary, 'core.mailerSettings.senderAddress' => $w43Fallback],
    ]);
    $w43Spin = $wheelWith($w15Overrides, $w43Stack)
        ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15'));
    check(($w43Spin['ok'] ?? false) === true && \count($w43Stack['mailer']->sent) === ($w43Expected === '' ? 0 : 1)
        && ($w43Expected === '' || $w43Stack['mailer']->sent[0]->getFrom() === $w43Expected),
        'W43: sender lookup uses the buyer channel and skips mail when both settings are empty');
    $checks++;
}

// W44: done confirms only a newly processed physical row.
$w44Connection = new WheelConnectionDouble();
$w44Connection->seedRow($customerBytes, '2027-01-15', ['prize_type' => 'physical']);
[$w44Code, $w44Lines] = $listWith(['done' => $customer . ':2027-01-15'], [], $w44Connection);
$w44Processed = $w44Connection->rows[$customerBytes . '|2027-01-15']['processed_at'];
check($w44Code === 0 && $w44Lines === ['done ' . $customer . ' 2027-01-15'] && $w44Processed !== null,
    'W44: a live physical row is marked and confirmed');
foreach ([$customer . ':2027-01-15', $other . ':2027-01-15'] as $w44Done) {
    [$w44Code, $w44Lines] = $listWith(['done' => $w44Done], [], $w44Connection);
    check($w44Code === 1 && $w44Lines === ['nothing to mark']
        && $w44Connection->rows[$customerBytes . '|2027-01-15']['processed_at'] === $w44Processed,
        'W44: missing or already processed row returns failure without a done confirmation');
    $checks++;
}
$checks++;

// --- I3 / J4 / I4 / J5: wheel award and issuer error handling -------------------------

$j4WheelStack = $stack();
$j4WheelStack['port']->thrown = new \RuntimeException('wheel port boom');
$j4Wheel = $wheelWith([
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|points:15|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.wheelPrizes' => true,
    'HollywoolEngage.config.awarding' => true,
], $j4WheelStack)->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($j4Wheel['ok'] ?? null) === false && ($j4Wheel['reason'] ?? '') === 'awardingOff',
    'I3/J4: a wheel points port RuntimeException answers awardingOff');
check(\count($j4WheelStack['port']->calls) === 1, 'I3/J4: the wheel port ran once');
check(\count($j4WheelStack['logger']->records) === 1 && ($j4WheelStack['logger']->records[0][0] ?? '') === 'error',
    'I3/J4: the wheel points port error writes exactly one error line');
check($rowsOf($j4WheelStack['connection']) === 0, 'I3/J4: no spin row stays after a port error');
$checks++;

$j5WheelPointsStack = $stack();
$j5WheelPointsStack['port']->thrown = new \Doctrine\DBAL\Exception\DeadlockException('deadlock');
$j5WheelPointsCaught = false;
try {
    $wheelWith([
        'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
        'HollywoolEngage.config.wheelSectors' => "alpha|30|points:15|Alpha en|||\nbeta|70|none|Beta en|||",
        'HollywoolEngage.config.wheelPrizes' => true,
        'HollywoolEngage.config.awarding' => true,
    ], $j5WheelPointsStack)->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
} catch (\Doctrine\DBAL\Exception\DeadlockException) {
    $j5WheelPointsCaught = true;
}
check($j5WheelPointsCaught && $j5WheelPointsStack['logger']->records === [] && $rowsOf($j5WheelPointsStack['connection']) === 0,
    'I4/J5: a wheel points DeadlockException climbs out with no error log and no row');
$checks++;

// Wheel promotion issuer: DeadlockException climbs out; RuntimeException logs one error and refuses.
$j5PromoDeadlockStack = $stack();
$j5PromoDeadlockStack['repositories']->thrown = new \Doctrine\DBAL\Exception\DeadlockException('deadlock');
$j5PromoDeadlockCaught = false;
try {
    $wheelWith($w12Overrides, $j5PromoDeadlockStack)
        ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
} catch (\Doctrine\DBAL\Exception\DeadlockException) {
    $j5PromoDeadlockCaught = true;
}
check($j5PromoDeadlockCaught && $j5PromoDeadlockStack['logger']->records === [] && $rowsOf($j5PromoDeadlockStack['connection']) === 0,
    'J5: a wheel promotion DeadlockException climbs out with no error log and no row');

$j5PromoRuntimeStack = $stack();
$j5PromoRuntimeStack['repositories']->thrown = new \RuntimeException('promo fail');
$j5PromoRuntime = $wheelWith($w12Overrides, $j5PromoRuntimeStack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($j5PromoRuntime['ok'] ?? null) === false && ($j5PromoRuntime['reason'] ?? '') === 'awardingOff'
    && \count($j5PromoRuntimeStack['logger']->records) === 1
    && ($j5PromoRuntimeStack['logger']->records[0][0] ?? '') === 'error'
    && $rowsOf($j5PromoRuntimeStack['connection']) === 0,
    'J5: a wheel promotion RuntimeException writes one error line and answers awardingOff');
$checks++;

// Wheel code issuer: DeadlockException climbs out; RuntimeException logs one error and refuses.
$j5CodeOverrides = [
    'HollywoolEngage.config.wheelPickKey' => 'fixed-pick-key-01',
    'HollywoolEngage.config.wheelSectors' => "alpha|30|code:$w13CodeId|Alpha en|||\nbeta|70|none|Beta en|||",
    'HollywoolEngage.config.wheelPrizes' => true,
    'HollywoolEngage.config.awarding' => true,
];
$j5CodeDeadlockStack = $stack();
$j5CodeDeadlockStack['repositories']->rows = [$promotionEntity(true, true, 'HW-%s')];
$j5CodeDeadlockStack['individualCodes']->thrown = new \Doctrine\DBAL\Exception\DeadlockException('deadlock');
$j5CodeDeadlockCaught = false;
try {
    $wheelWith($j5CodeOverrides, $j5CodeDeadlockStack)
        ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
} catch (\Doctrine\DBAL\Exception\DeadlockException) {
    $j5CodeDeadlockCaught = true;
}
check($j5CodeDeadlockCaught && $j5CodeDeadlockStack['logger']->records === [] && $rowsOf($j5CodeDeadlockStack['connection']) === 0,
    'J5: a wheel code DeadlockException climbs out with no error log and no row');

$j5CodeRuntimeStack = $stack();
$j5CodeRuntimeStack['repositories']->rows = [$promotionEntity(true, true, 'HW-%s')];
$j5CodeRuntimeStack['individualCodes']->thrown = new \RuntimeException('code fail');
$j5CodeRuntime = $wheelWith($j5CodeOverrides, $j5CodeRuntimeStack)
    ->spin($customer, $channel, new \Shopware\Core\Framework\Context(), $now('2027-01-15 12:00:00'));
check(($j5CodeRuntime['ok'] ?? null) === false && ($j5CodeRuntime['reason'] ?? '') === 'awardingOff'
    && \count($j5CodeRuntimeStack['logger']->records) === 1
    && ($j5CodeRuntimeStack['logger']->records[0][0] ?? '') === 'error'
    && $rowsOf($j5CodeRuntimeStack['connection']) === 0,
    'J5: a wheel code RuntimeException writes one error line and answers awardingOff');
$checks++;

report($checks);
