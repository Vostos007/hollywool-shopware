<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\DayStreakLedger;
use Hollywool\Engage\Award\PointsLedger;
use Hollywool\Engage\Service\ChallengeService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Service\StreakService;
use Hollywool\Engage\Service\TaskCatalog;
use Hollywool\Engage\Service\TaskService;
use Hollywool\Engage\Storefront\Twig\EngageTwigExtension;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\Translation\TranslatorInterface;

ini_set('display_errors', 'stderr');
require __DIR__ . '/FrameworkStubs.php';
require __DIR__ . '/CalendarStubs.php';

foreach ([
    'Award/AwardCall.php',
    'Award/AwardPort.php',
    'Award/TimedAwardPort.php',
    'Award/DayStreakLedger.php',
    'Award/PointsLedger.php',
    'Service/ChallengeRefused.php',
    'Service/ChallengeService.php',
    'Service/EngageConfig.php',
    'Service/ManualTaskPlan.php',
    'Service/ProfileStore.php',
    'Service/StreakService.php',
    'Service/TaskCatalog.php',
    'Service/TaskClaimRefused.php',
    'Service/TaskService.php',
    'Migration/Migration1793007000EngageStreakChallenge.php',
    'Storefront/Controller/ChallengesController.php',
    'Storefront/Twig/EngageTwigExtension.php',
] as $file) {
    require dirname(__DIR__, 2) . '/src/' . $file;
}

$GLOBALS['hw_failures'] = [];
function check(bool $condition, string $message): void
{
    if (!$condition) {
        $GLOBALS['hw_failures'][] = $message;
        fwrite(STDERR, "ПРОВАЛ: $message\n");
    }
}
function report(int $checks): void
{
    if ($GLOBALS['hw_failures'] !== []) {
        exit(1);
    }
    echo "OK ($checks checks)\n";
}

final class StreakConnection extends Connection
{
    public array $days = [];
    public array $dayCreatedAt = [];
    /** @var array<string, string|null> day => bonus claim stamp, NULL until claimed */
    public array $dayUpdatedAt = [];
    public array $claims = [];
    public array $claimRows = [];
    public array $done = [];
    /** @var list<array{customer_id: string, sales_channel_id: string, accepted_at: string}> */
    public array $games = [];
    /** @var list<array{customer_id: string, task_key: string, reference: string, completed_at: string}> */
    public array $tasks = [];
    /** @var array<string, array{customer_id: string, sales_channel_id: string, day_date: string, points: int}> */
    public array $pointsDay = [];
    /** @var list<array{customer: string, action: string, reference: string, points: int, channel: string}> */
    public array $loyaltyLedger = [];
    public bool $failRatingOnBonus = false;

    public function transactional(\Closure $operation): mixed
    {
        $snapshot = [
            $this->days,
            $this->dayCreatedAt,
            $this->dayUpdatedAt,
            $this->claims,
            $this->claimRows,
            $this->tasks,
            $this->pointsDay,
            $this->loyaltyLedger,
        ];
        try {
            return $operation($this);
        } catch (\Throwable $error) {
            [
                $this->days,
                $this->dayCreatedAt,
                $this->dayUpdatedAt,
                $this->claims,
                $this->claimRows,
                $this->tasks,
                $this->pointsDay,
                $this->loyaltyLedger,
            ] = $snapshot;
            throw $error;
        }
    }

    public function fetchOne(string $sql, array $params = [], array $types = []): mixed
    {
        if (str_contains($sql, 'MAX(`streak`)')) {
            return $this->days === [] ? 0 : max($this->days);
        }
        if (str_contains($sql, '`engage_day_streak`')) {
            return $this->days[$params['d']] ?? false;
        }
        if (str_contains($sql, '`engage_challenge_claim`')) {
            return isset($this->claims[$params['d'] . ':' . $params['k']]) ? 1 : false;
        }
        if (str_contains($sql, '`engage_game_session`')) {
            if ($this->games !== []) {
                foreach ($this->games as $game) {
                    if ($game['customer_id'] === $params['c']
                        && (!str_contains($sql, '`sales_channel_id` = :s') || (isset($params['s']) && $game['sales_channel_id'] === $params['s']))
                        && $game['accepted_at'] >= $params['start']
                        && $game['accepted_at'] < $params['end']) {
                        return 1;
                    }
                }
                return false;
            }
            return ($this->done['play_game'] ?? false) ? 1 : false;
        }
        if (str_contains($sql, '`engage_task_completion`')) {
            if ($this->tasks !== []) {
                foreach ($this->tasks as $task) {
                    if ($task['customer_id'] === $params['c']
                        && $task['completed_at'] >= $params['start']
                        && $task['completed_at'] < $params['end']) {
                        return 1;
                    }
                }
                return false;
            }
            return ($this->done['complete_task'] ?? false) ? 1 : false;
        }
        foreach (['engage_calendar_opening' => 'open_door', 'engage_wheel_spin' => 'spin_wheel'] as $table => $key) {
            if (str_contains($sql, $table)) {
                return ($this->done[$key] ?? false) ? 1 : false;
            }
        }
        return false;
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        parent::executeStatement($sql, $params, $types);
        if (str_contains($sql, 'UPDATE `engage_day_streak`')) {
            $day = (string) $params['d'];
            if (!isset($this->days[$day])) {
                return 0;
            }
            if (str_contains($sql, '`updated_at` IS NULL')) {
                if (($this->dayUpdatedAt[$day] ?? null) !== null) {
                    return 0;
                }
                $this->dayUpdatedAt[$day] = (string) $params['n'];

                return 1;
            }
            $this->dayUpdatedAt[$day] = null;

            return 1;
        }
        if (str_contains($sql, '`engage_day_streak`')) {
            if (isset($this->days[$params['d']])) {
                return 0;
            }
            $this->days[$params['d']] = $params['s'];
            $this->dayCreatedAt[$params['d']] = $params['n'];
            $this->dayUpdatedAt[$params['d']] = null;

            return 1;
        }
        if (str_contains($sql, '`engage_challenge_claim`')) {
            $claim = $params['d'] . ':' . $params['k'];
            if (isset($this->claims[$claim])) {
                return 0;
            }
            $this->claims[$claim] = $params['p'];
            $this->claimRows[$claim] = ['points' => $params['p'], 'claimed_at' => $params['n']];
            return 1;
        }
        if (str_contains($sql, '`engage_points_day`')) {
            if ($this->failRatingOnBonus && (int) ($params['p'] ?? 0) === 2) {
                throw new \RuntimeException('rating write failed for streak bonus');
            }
            $key = ($params['c'] ?? '') . '|' . ($params['s'] ?? '') . '|' . ($params['d'] ?? '');
            $points = (int) ($params['p'] ?? 0);
            if (isset($this->pointsDay[$key])) {
                $this->pointsDay[$key]['points'] += $points;
            } else {
                $this->pointsDay[$key] = [
                    'customer_id' => (string) ($params['c'] ?? ''),
                    'sales_channel_id' => (string) ($params['s'] ?? ''),
                    'day_date' => (string) ($params['d'] ?? ''),
                    'points' => $points,
                ];
            }
            return 1;
        }
        if (str_contains($sql, '`engage_task_completion`') && str_contains($sql, 'UPDATE')) {
            foreach ($this->tasks as $idx => $row) {
                if (($row['id'] ?? '') === $params['id'] && ($row['reward_status'] ?? 'pending') === 'pending') {
                    $this->tasks[$idx]['reward_status'] = 'claimed';
                    $this->tasks[$idx]['reward_key'] = $params['rk'];
                    $this->tasks[$idx]['claimed_at'] = $params['n'];
                    return 1;
                }
            }
            return 0;
        }
        if (str_contains($sql, '`engage_task_completion`') && str_contains($sql, 'INSERT IGNORE')) {
            foreach ($this->tasks as $row) {
                if ($row['customer_id'] === $params['c'] && $row['task_key'] === $params['k'] && $row['reference'] === $params['r']) {
                    return 0;
                }
            }
            $this->tasks[] = [
                'customer_id' => $params['c'],
                'task_key' => $params['k'],
                'reference' => $params['r'],
                'completed_at' => $params['n'],
            ];
            return 1;
        }
        return 1;
    }

    public function fetchAllAssociative(string $sql, array $params = [], array $types = []): array
    {
        if (str_contains($sql, '`engage_task_completion`')) {
            $out = [];
            foreach ($this->tasks as $task) {
                if ($task['customer_id'] === $params['c']
                    && ($task['reward_status'] ?? 'pending') === 'pending'
                    && (!isset($params['k']) || $task['task_key'] === $params['k'])) {
                    $out[] = [
                        'id' => (string) ($task['id'] ?? ''),
                        'reference' => $task['reference'],
                        'completed_at' => $task['completed_at'],
                    ];
                }
            }
            return $out;
        }
        return [];
    }

    public function fetchAssociative(string $sql, array $params = [], array $types = []): array|false
    {
        if (str_contains($sql, 'FROM `engage_day_streak`')) {
            if (!isset($this->days[$params['d']])) {
                return false;
            }

            return ['streak' => $this->days[$params['d']], 'updated_at' => $this->dayUpdatedAt[$params['d']] ?? null];
        }

        return false;
    }
}

final class AwardSpy implements AwardPort
{
    public array $calls = [];
    public function __construct(private bool $result = true, private ?int $refuseAt = null) {}
    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
    {
        $this->calls[] = [$customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, $payload];
        return $this->result && $this->refuseAt !== count($this->calls);
    }
}

$channel = str_repeat('a', 32);
$customer = str_repeat('c', 32);
$settings = [
    $channel => [
        'HollywoolEngage.config.club' => true,
        'HollywoolEngage.config.awarding' => true,
        'HollywoolEngage.config.streak' => true,
        'HollywoolEngage.config.streakBonusEvery' => 7,
        'HollywoolEngage.config.streakBonusPoints' => 10,
        'HollywoolEngage.config.challenges' => true,
        'HollywoolEngage.config.challengePoints' => 5,
        'HollywoolEngage.config.timeZone' => 'Europe/Berlin',
    ],
];
$config = new EngageConfig(new SystemConfigService($settings));
$connection = new StreakConnection();
$awards = new AwardSpy();
$clock = new DateTimeImmutable('2026-01-01 12:00:00+00:00');
$ledger = new DayStreakLedger($awards, $connection, $config, static function () use (&$clock): DateTimeImmutable { return $clock; });
$context = Context::createDefaultContext();
$checks = 0;

// S1 and S2: only a successful positive award writes a daily row, and a new seventh row issues one bonus.
for ($day = 1; $day <= 7; $day++) {
    $clock = new DateTimeImmutable(sprintf('2026-01-%02d 12:00:00+00:00', $day));
    check($ledger->award($customer, 'club_action', 'event:' . $day, 1, $channel, $context), 'the primary award succeeds');
}
check($connection->days['2026-01-07'] === 7 && count($connection->days) === 7, 'streak grows from the previous calendar day');
check(count($awards->calls) === 8 && $awards->calls[7][1] === 'streak_bonus' && $awards->calls[7][2] === 'streak:2026-01-07' && $awards->calls[7][3] === 10, 'seventh day sends the configured bonus once');
$checks += 2;
$ledger->award($customer, 'club_action', 'repeat', 1, $channel, $context);
check($connection->days['2026-01-07'] === 7 && count($awards->calls) === 9, 'a repeated award does not change today or add a bonus');
$checks++;
$clock = new DateTimeImmutable('2026-01-09 12:00:00+00:00');
$ledger->award($customer, 'club_action', 'gap', 1, $channel, $context);
check($connection->days['2026-01-09'] === 1, 'a skipped day starts a new streak');
$checks++;
$before = count($connection->days);
(new DayStreakLedger(new AwardSpy(false), $connection, $config, static function () use (&$clock): DateTimeImmutable { return $clock; }))->award($customer, 'club_action', 'refused', 1, $channel, $context);
$ledger->award($customer, 'club_action', 'zero', 0, $channel, $context);
check(count($connection->days) === $before, 'refused or zero awards do not write a streak');
$checks++;
$bonusConnection = new StreakConnection();
$bonusAwards = new AwardSpy(true, 8);
$bonusClock = new DateTimeImmutable('2026-02-01 12:00:00+00:00');
$bonusLedger = new DayStreakLedger($bonusAwards, $bonusConnection, $config, static function () use (&$bonusClock): DateTimeImmutable { return $bonusClock; });
for ($day = 1; $day <= 7; $day++) {
    $bonusClock = new DateTimeImmutable(sprintf('2026-02-%02d 12:00:00+00:00', $day));
    check($bonusLedger->award($customer, 'club_action', 'bonus-refusal:' . $day, 1, $channel, $context), 'a refused bonus does not cancel the primary award');
}
check($bonusConnection->days['2026-02-07'] === 7 && count($bonusAwards->calls) === 8, 'a refused milestone bonus does not remove its streak row');
$checks++;

// S3: page state reads today, yesterday and the maximum independently.
$state = (new StreakService($config, $connection))->state($customer, $channel, new DateTimeImmutable('2026-01-10 12:00:00+00:00'));
check($state === ['enabled' => true, 'current' => 1, 'best' => 7, 'bonusEvery' => 7, 'nextBonusIn' => 6, 'bonusPoints' => 10], 'streak state uses yesterday when today has no row and exposes best and next bonus');
$checks++;

// D4: StreakService::state() sets nextBonusIn to null when awarding() is false.
$noAwardSettings = $settings;
$noAwardSettings[$channel]['HollywoolEngage.config.awarding'] = false;
$noAwardState = (new StreakService(new EngageConfig(new SystemConfigService($noAwardSettings)), $connection))
    ->state($customer, $channel, new DateTimeImmutable('2026-01-10 12:00:00+00:00'));
check($noAwardState === ['enabled' => true, 'current' => 1, 'best' => 7, 'bonusEvery' => 7, 'nextBonusIn' => null, 'bonusPoints' => 10],
    'D4: streak state sets nextBonusIn to null when awarding is off');
$checks++;

// S4 and S5: every pool item keeps its order, only completed items can be claimed once.
$connection->done = ['play_game' => true, 'open_door' => true, 'spin_wheel' => true, 'complete_task' => true];
$challenges = new ChallengeService($config, $awards, $connection);
$challengeState = $challenges->state($customer, $channel, new DateTimeImmutable('2026-01-10 12:00:00+00:00'));
check(array_column($challengeState['list'], 'key') === ['play_game', 'open_door', 'spin_wheel', 'complete_task'] && !in_array(false, array_column($challengeState['list'], 'done'), true), 'challenge state contains four completed pool items in the fixed order');
$checks++;
$claim = $challenges->claim($customer, $channel, 'play_game', new DateTimeImmutable('2026-01-10 12:00:00+00:00'), $context);
check($claim === ['ok' => true, 'points' => 5, 'repeat' => false] && $awards->calls[array_key_last($awards->calls)][1] === 'challenge', 'claim records the daily claim and awards its points');
$checks++;
check($challenges->claim($customer, $channel, 'play_game', new DateTimeImmutable('2026-01-10 12:00:00+00:00'))['reason'] === 'alreadyClaimed', 'a repeat claim is refused');
check($challenges->claim($customer, $channel, 'other', new DateTimeImmutable('2026-01-10 12:00:00+00:00'))['reason'] === 'badRequest', 'an unknown challenge key is refused');
$connection->done['spin_wheel'] = false;
check($challenges->claim($customer, $channel, 'spin_wheel', new DateTimeImmutable('2026-01-10 12:00:00+00:00'))['reason'] === 'notDone', 'an incomplete challenge is refused');
$refusedConnection = new StreakConnection();
$refusedConnection->done = ['open_door' => true];
$refused = (new ChallengeService($config, new AwardSpy(false), $refusedConnection))->claim($customer, $channel, 'open_door', new DateTimeImmutable('2026-01-10 12:00:00+00:00'));
check($refused === ['ok' => false, 'reason' => 'awardingOff'], 'a refused challenge award answers awardingOff');
$checks += 4;

// S6 through S9 are contract guards for framework wiring and public assets.
$plugin = dirname(__DIR__, 2);
$controller = file_get_contents($plugin . '/src/Storefront/Controller/ChallengesController.php');
$challengeSource = file_get_contents($plugin . '/src/Service/ChallengeService.php');
$ledgerSource = file_get_contents($plugin . '/src/Award/DayStreakLedger.php');
$streakSource = file_get_contents($plugin . '/src/Service/StreakService.php');
check(str_contains($ledgerSource, '->recordDay(') && str_contains($streakSource, 'if ($this->connection->fetchOne(') && str_contains($ledgerSource, '$streak % $every === 0') && str_contains($ledgerSource, '$this->config->awarding($salesChannelId)') && substr_count($challengeSource, 'if (!$this->config->challenges($salesChannelId))') === 2 && str_contains($challengeSource, 'if ($inserted !== 1)') && str_contains($challengeSource, 'in_array($key, self::KEYS, true)') && str_contains($challengeSource, 'throw new ChallengeRefused'), 'streak day record lives in StreakService::recordDay, the bonus gate stays in the shared services');
$checks++;
check(str_contains($controller, "methods: ['POST']") && str_contains($controller, "'_loginRequired' => true") && str_contains($controller, 'if (!$this->origins->allows($request))') && str_contains($controller, 'request->request->all()') && str_contains($controller, 'mb_strlen($key) > 32') && str_contains($controller, "'origin'"), 'challenge route guards member, origin and key length');
$checks++;
$template = file_get_contents($plugin . '/src/Resources/views/storefront/page/account/club/index.html.twig');
check(str_contains($template, 'hw_engage_streak(context)') && str_contains($template, 'hw_engage_challenges(context)') && substr_count($template, 'hollywool-engage-challenges.css') === 1 && substr_count($template, 'hollywool-engage-challenges.js') === 1, 'club template contains the streak and challenges blocks and each asset once');
$checks++;
$services = file_get_contents($plugin . '/src/Resources/config/services.xml');
$migration = file_get_contents($plugin . '/src/Migration/Migration1793007000EngageStreakChallenge.php');
check(preg_match('/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\DayStreakLedger">\s*<argument\s+key="\$inner"\s+type="service"/s', $services) === 1 && str_contains($services, 'alias="Hollywool\\Engage\\Award\\DayStreakLedger"') && str_contains($migration, 'engage_day_streak') && str_contains($migration, 'engage_challenge_claim') && str_contains($migration, 'ON DELETE CASCADE'), 'streak decorator wiring and migration own both customer keyed tables');
$checks++;
$js = file_get_contents($plugin . '/src/Resources/public/hollywool-engage-challenges.js');
check(!str_contains($js, 'innerHTML') && !str_contains($js, 'localStorage') && !str_contains($js, 'http://') && !str_contains($js, 'https://') && str_contains($js, 'window.HwEngageApi.post') && str_contains($js, 'button.disabled = true'), 'challenge script uses the shared API and safe text updates');
$checks++;

// T21: TaskService::record writes UTC so complete_task matches the Berlin calendar day and misses the next day.
$t21Settings = $settings;
$t21Settings[$channel]['HollywoolEngage.config.tasks'] = true;
$t21Settings[$channel]['HollywoolEngage.config.tasksPointsOrderPaid'] = 10;
$t21Config = new EngageConfig(new SystemConfigService($t21Settings));
$t21Conn = new StreakConnection();
$t21Translator = new class implements TranslatorInterface {
    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        return $id;
    }
};
$t21Tasks = new TaskService($t21Config, new TaskCatalog($t21Config), new ProfileStore($t21Conn), new AwardSpy(), $t21Conn, $t21Translator);
$t21Recorded = $t21Tasks->record($channel, $customer, 'order_paid', 'once', new DateTimeImmutable('2026-06-15 23:30:00+02:00'));
check($t21Recorded === true && ($t21Conn->tasks[0]['completed_at'] ?? '') === '2026-06-15 21:30:00.000', 'T21: record writes completed_at in UTC');
$t21Challenges = new ChallengeService($t21Config, new AwardSpy(), $t21Conn);
$t21SameDay = array_column($t21Challenges->state($customer, $channel, new DateTimeImmutable('2026-06-15 23:45:00+02:00'))['list'], 'done', 'key');
$t21NextDay = array_column($t21Challenges->state($customer, $channel, new DateTimeImmutable('2026-06-16 00:05:00+02:00'))['list'], 'done', 'key');
check(($t21SameDay['complete_task'] ?? false) === true && ($t21NextDay['complete_task'] ?? true) === false, 'T21: complete_task is done on the Berlin day and false on the next day');
$checks += 2;

// T22: claimed_at and day-streak created_at are stored in UTC (2 hours earlier in Berlin summer time).
$t22Conn = new StreakConnection();
$t22Moment = new DateTimeImmutable('2026-06-15 23:30:00', new DateTimeZone('Europe/Berlin'));
$t22Ledger = new DayStreakLedger(new AwardSpy(), $t22Conn, $config, static fn (): DateTimeImmutable => $t22Moment);
$t22Ledger->award($customer, 'club_action', 't22:streak', 1, $channel, $context);
$t22Conn->done = ['open_door' => true];
(new ChallengeService($config, new AwardSpy(), $t22Conn))->claim($customer, $channel, 'open_door', $t22Moment, $context);
check(($t22Conn->dayCreatedAt['2026-06-15'] ?? '') === '2026-06-15 21:30:00.000'
    && ($t22Conn->claimRows['2026-06-15:open_door']['claimed_at'] ?? '') === '2026-06-15 21:30:00.000',
    'T22: streak created_at and challenge claimed_at are stored in UTC');
$checks++;

// T23: an accepted game round in channel B does not mark play_game done or allow claim in channel A.
$channelB = str_repeat('b', 32);
$t23Settings = $settings;
$t23Settings[$channelB] = $settings[$channel];
$t23Config = new EngageConfig(new SystemConfigService($t23Settings));
$t23Conn = new StreakConnection();
$t23Conn->games[] = [
    'customer_id' => hex2bin($customer),
    'sales_channel_id' => hex2bin($channelB),
    'accepted_at' => '2026-06-15 10:00:00.000',
];
$t23Awards = new AwardSpy();
$t23Challenges = new ChallengeService($t23Config, $t23Awards, $t23Conn);
$t23Moment = new DateTimeImmutable('2026-06-15 12:00:00+02:00');
$t23StateA = array_column($t23Challenges->state($customer, $channel, $t23Moment)['list'], 'done', 'key');
$t23ClaimA = $t23Challenges->claim($customer, $channel, 'play_game', $t23Moment, $context);
$t23StateB = array_column($t23Challenges->state($customer, $channelB, $t23Moment)['list'], 'done', 'key');
check(($t23StateA['play_game'] ?? true) === false
    && $t23ClaimA === ['ok' => false, 'reason' => 'notDone']
    && $t23Awards->calls === []
    && ($t23StateB['play_game'] ?? false) === true,
    'T23: play_game checks the sales channel before marking done or awarding');
$checks++;

// T24: shared api.js handles origin attributes, EngageTwigExtension implements ExtensionInterface, services.xml has one twig.extension tag.
$t24Script = <<<'JS'
const assert = require('assert');
globalThis.window = {};
require(process.argv[1]);
const api = window.HwEngageApi;
const mk = (attrs) => ({ getAttribute: (k) => (k in attrs ? attrs[k] : null) });
const withBoth = mk({ 'data-text-origin-denied': 'Denied text', 'data-text-origin': 'Origin text', 'data-text-error': 'Fallback' });
const emptyFirst = mk({ 'data-text-origin-denied': '', 'data-text-origin': 'Origin text', 'data-text-error': 'Fallback' });
const bothEmpty = mk({ 'data-text-origin-denied': '', 'data-text-origin': '', 'data-text-error': 'Fallback' });
assert.strictEqual(api.reasonText(withBoth, { ok: false, reason: 'origin' }), 'Denied text');
assert.strictEqual(api.reasonText(emptyFirst, { ok: false, reason: 'origin' }), 'Origin text');
assert.strictEqual(api.reasonText(bothEmpty, { ok: false, reason: 'origin' }), 'Fallback');
console.log('OK T24');
JS;
$t24Process = proc_open(['node', '-e', $t24Script, $plugin . '/src/Resources/public/hollywool-engage-api.js'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $t24Pipes);
check(is_resource($t24Process), 'T24: node must run the shared api.js check');
if (is_resource($t24Process)) {
    $t24Out = stream_get_contents($t24Pipes[1]);
    $t24Err = stream_get_contents($t24Pipes[2]);
    fclose($t24Pipes[1]);
    fclose($t24Pipes[2]);
    check(proc_close($t24Process) === 0 && trim($t24Out) === 'OK T24', 'T24: origin reason text in api.js: ' . $t24Err);
}
$serviceXml = simplexml_load_string($services);
if ($serviceXml !== false) {
    $serviceXml->registerXPathNamespace('di', 'http://symfony.com/schema/dic/services');
}
check((new \ReflectionClass(EngageTwigExtension::class))->implementsInterface(\Twig\Extension\ExtensionInterface::class)
    && $serviceXml !== false
    && count($serviceXml->xpath('//di:service[@id="' . EngageTwigExtension::class . '"]/di:tag[@name="twig.extension"]')) === 1,
    'T24: EngageTwigExtension implements ExtensionInterface and its service carries one twig.extension tag');
$checks += 2;

// D5: StreakService::state() casts string streak rows from PDO to int without a TypeError.
$d5Conn = new StreakConnection();
$d5Conn->days['2026-01-07'] = '7';
$d5Today = (new StreakService($config, $d5Conn))->state($customer, $channel, new DateTimeImmutable('2026-01-07 12:00:00+00:00'));
$d5Yesterday = (new StreakService($config, $d5Conn))->state($customer, $channel, new DateTimeImmutable('2026-01-08 12:00:00+00:00'));
$d5StreakOffSettings = $settings;
$d5StreakOffSettings[$channel]['HollywoolEngage.config.streak'] = false;
$d5StreakOff = (new StreakService(new EngageConfig(new SystemConfigService($d5StreakOffSettings)), $d5Conn))
    ->state($customer, $channel, new DateTimeImmutable('2026-01-08 12:00:00+00:00'));
check($d5Today['current'] === 7 && $d5Today['best'] === 7
    && $d5Yesterday['current'] === 7 && $d5Yesterday['best'] === 7
    && $d5StreakOff['enabled'] === false && $d5StreakOff['current'] === 7,
    'D5: StreakService::state() converts string streak values from PDO to int');
$checks++;

// D6: ChallengeService::state() exposes awarding and points, and the club template only renders a claim button when there is a reward to claim.
$d6OffChallenges = new ChallengeService(new EngageConfig(new SystemConfigService($noAwardSettings)), $awards, $connection);
$d6OffState = $d6OffChallenges->state($customer, $channel, new DateTimeImmutable('2026-01-10 12:00:00+00:00'));
$zeroPtsSettings = $settings;
$zeroPtsSettings[$channel]['HollywoolEngage.config.challengePoints'] = 0;
$d6ZeroChallenges = new ChallengeService(new EngageConfig(new SystemConfigService($zeroPtsSettings)), $awards, $connection);
$d6ZeroState = $d6ZeroChallenges->state($customer, $channel, new DateTimeImmutable('2026-01-10 12:00:00+00:00'));
$d6ZeroClaim = $d6ZeroChallenges->claim($customer, $channel, 'open_door', new DateTimeImmutable('2026-01-10 12:00:00+00:00'));
check(($challengeState['awarding'] ?? null) === true && ($d6OffState['awarding'] ?? null) === false
    && ($d6ZeroState['awarding'] ?? null) === true && ($d6ZeroState['points'] ?? null) === 0
    && $d6ZeroClaim === ['ok' => false, 'reason' => 'awardingOff'],
    'D6: ChallengeService::state() exposes awarding and zero points refuses with awardingOff');
$d6Start = strpos($template, '<section class="hw-club__challenges"');
$d6End = $d6Start === false ? false : strpos($template, '</section>', $d6Start);
$d6Section = ($d6Start !== false && $d6End !== false) ? substr($template, $d6Start, $d6End - $d6Start) : '';
check(preg_match('/\{%\s*if\s+challenge\.done\s+and\s+not\s+challenge\.claimed\s+and\s+challenges\.awarding\s+and\s+challenges\.points\s*>\s*0\s*%\}\s*<button\b[^>]*data-hw-engage-challenge-claim/s', $d6Section) === 1
    && preg_match('/data-hw-engage-challenges-result[^>]*>\{%\s*if\s+not\s+challenges\.awarding\s+and\s+challenges\.points\s*>\s*0\s*%\}\{\{\s*\'hollywool\.engage\.challenges\.awardingOff\'\|trans\s*\}\}\{%\s*endif\s*%\}/s', $d6Section) === 1,
    'D6: club template hides unavailable claims and explains paused configured rewards');
$checks += 2;

// D7: challenge script keeps the button disabled and shows the refusal message on awardingOff.
$d7Script = <<<'JS'
const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
let ready;
const result = { textContent: '' };
const state = { textContent: '' };
const item = { querySelector: () => state };
const button = {
  disabled: false,
  hidden: false,
  getAttribute: (name) => (name === 'data-challenge-key' ? 'play_game' : ''),
  closest: () => item,
  addEventListener: (_name, cb) => { cb(); }
};
const root = {
  getAttribute: (name) => ({
    'data-endpoint': '/account/club/challenges/claim',
    'data-text-awarding-off': 'Awarding off',
    'data-text-error': 'Error'
  }[name] || ''),
  querySelector: () => result,
  querySelectorAll: () => [button]
};
global.document = {
  addEventListener: (_name, cb) => { ready = cb; },
  querySelectorAll: () => [root]
};
global.window = {
  HwEngageApi: {
    post: () => Promise.resolve({ status: 200, body: { ok: false, reason: 'awardingOff' } })
  }
};
vm.runInThisContext(fs.readFileSync(process.argv[1], 'utf8'));
ready();
setTimeout(() => {
  assert.strictEqual(button.disabled, true);
  assert.strictEqual(result.textContent, 'Awarding off');
  console.log('OK D7');
}, 0);
JS;
$d7Process = proc_open(['node', '-e', $d7Script, $plugin . '/src/Resources/public/hollywool-engage-challenges.js'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $d7Pipes);
check(is_resource($d7Process), 'D7: node must run the challenge script check');
if (is_resource($d7Process)) {
    $d7Out = stream_get_contents($d7Pipes[1]);
    $d7Err = stream_get_contents($d7Pipes[2]);
    fclose($d7Pipes[1]);
    fclose($d7Pipes[2]);
    check(proc_close($d7Process) === 0 && trim($d7Out) === 'OK D7', 'D7: awardingOff keeps button disabled: ' . $d7Err);
}
$checks++;

// D8: EngageConfig::streakBonusEvery() clamps to 1..100 so 0 yields 1.
$d8Zero = new EngageConfig(new SystemConfigService([$channel => ['HollywoolEngage.config.streakBonusEvery' => 0]]));
$d8Neg = new EngageConfig(new SystemConfigService([$channel => ['HollywoolEngage.config.streakBonusEvery' => -5]]));
$d8High = new EngageConfig(new SystemConfigService([$channel => ['HollywoolEngage.config.streakBonusEvery' => 150]]));
check($d8Zero->streakBonusEvery($channel) === 1
    && $d8Neg->streakBonusEvery($channel) === 1
    && $d8High->streakBonusEvery($channel) === 100,
    'D8: EngageConfig::streakBonusEvery() clamps 0 to 1 and caps at 100');
$checks++;

// AwardCall contract on DayStreakLedger bonus and ChallengeService claim:
// retryable DB exceptions climb out; other Throwables log once at error level and become refusal.
$acLogger = new class implements \Psr\Log\LoggerInterface {
    public array $errors = [];
    public function emergency(string|\Stringable $message, array $context = []): void {}
    public function alert(string|\Stringable $message, array $context = []): void {}
    public function critical(string|\Stringable $message, array $context = []): void {}
    public function error(string|\Stringable $message, array $context = []): void { $this->errors[] = [(string) $message, $context]; }
    public function warning(string|\Stringable $message, array $context = []): void {}
    public function notice(string|\Stringable $message, array $context = []): void {}
    public function info(string|\Stringable $message, array $context = []): void {}
    public function debug(string|\Stringable $message, array $context = []): void {}
    public function log($level, string|\Stringable $message, array $context = []): void {}
};
$acRuntimePort = new class implements AwardPort {
    public int $calls = 0;
    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
    {
        $this->calls++;
        if ($actionKey === 'streak_bonus' || $actionKey === 'challenge') {
            throw new \RuntimeException('port down');
        }
        return true;
    }
};
$acDeadlockPort = new class implements AwardPort {
    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
    {
        if ($actionKey === 'streak_bonus' || $actionKey === 'challenge') {
            throw new \Doctrine\DBAL\Exception\DeadlockException('deadlock');
        }
        return true;
    }
};
$acConn = new StreakConnection();
for ($d = 1; $d <= 6; $d++) {
    $acConn->days[sprintf('2026-03-%02d', $d)] = $d;
}
$acClock = new DateTimeImmutable('2026-03-07 12:00:00+00:00');
$acLedger = new DayStreakLedger($acRuntimePort, $acConn, $config, static fn (): DateTimeImmutable => $acClock, $acLogger);
check($acLedger->award($customer, 'club_action', 'ac-1', 1, $channel, $context) === true
    && \count($acLogger->errors) === 1 && ($acLogger->errors[0][1]['source'] ?? '') === 'streak_bonus',
    'DayStreakLedger bonus logs non-retryable Throwable once and keeps primary award true');
$acDeadlockConn = new StreakConnection();
for ($d = 1; $d <= 6; $d++) {
    $acDeadlockConn->days[sprintf('2026-04-%02d', $d)] = $d;
}
$acDeadlockClock = new DateTimeImmutable('2026-04-07 12:00:00+00:00');
$acDeadlockLedger = new DayStreakLedger($acDeadlockPort, $acDeadlockConn, $config, static fn (): DateTimeImmutable => $acDeadlockClock, $acLogger);
$acDeadlockPropagated = false;
try {
    $acDeadlockLedger->award($customer, 'club_action', 'ac-2', 1, $channel, $context);
} catch (\Doctrine\DBAL\Exception\DeadlockException) {
    $acDeadlockPropagated = true;
}
check($acDeadlockPropagated, 'DayStreakLedger bonus propagates retryable DeadlockException');

$acChallengeConn = new StreakConnection();
$acChallengeConn->done = ['play_game' => true];
$acChallenge = new ChallengeService($config, $acRuntimePort, $acChallengeConn, $acLogger);
$acClaimRefused = $acChallenge->claim($customer, $channel, 'play_game', new DateTimeImmutable('2026-03-07 12:00:00+00:00'), $context);
check($acClaimRefused === ['ok' => false, 'reason' => 'awardingOff']
    && \count($acLogger->errors) === 2 && ($acLogger->errors[1][1]['source'] ?? '') === 'challenge',
    'ChallengeService claim logs non-retryable Throwable once and answers awardingOff');
$acDeadlockChallengeConn = new StreakConnection();
$acDeadlockChallengeConn->done = ['play_game' => true];
$acDeadlockClaim = false;
try {
    (new ChallengeService($config, $acDeadlockPort, $acDeadlockChallengeConn, $acLogger))
        ->claim($customer, $channel, 'play_game', new DateTimeImmutable('2026-03-07 12:00:00+00:00'), $context);
} catch (\Doctrine\DBAL\Exception\DeadlockException) {
    $acDeadlockClaim = true;
}
check($acDeadlockClaim, 'ChallengeService claim propagates retryable DeadlockException');
$checks += 4;

// D9: streak bonus award and rating write are atomic inside a nested transaction / savepoint.
$d9Conn = new StreakConnection();
$d9Conn->failRatingOnBonus = true;
for ($d = 1; $d <= 6; $d++) {
    $d9Conn->days[sprintf('2026-05-%02d', $d)] = $d;
}
$d9Logger = new class implements \Psr\Log\LoggerInterface {
    public array $errors = [];
    public function emergency(string|\Stringable $message, array $context = []): void {}
    public function alert(string|\Stringable $message, array $context = []): void {}
    public function critical(string|\Stringable $message, array $context = []): void {}
    public function error(string|\Stringable $message, array $context = []): void { $this->errors[] = [(string) $message, $context]; }
    public function warning(string|\Stringable $message, array $context = []): void {}
    public function notice(string|\Stringable $message, array $context = []): void {}
    public function info(string|\Stringable $message, array $context = []): void {}
    public function debug(string|\Stringable $message, array $context = []): void {}
    public function log($level, string|\Stringable $message, array $context = []): void {}
};
$d9LoyaltyPort = new class($d9Conn) implements AwardPort {
    public function __construct(private readonly StreakConnection $conn) {}
    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
    {
        $this->conn->loyaltyLedger[] = [
            'customer' => $customerId,
            'action' => $actionKey,
            'reference' => $referenceId,
            'points' => $points,
            'channel' => $salesChannelId,
        ];
        return true;
    }
};
$d9Clock = new DateTimeImmutable('2026-05-07 12:00:00+00:00');
$d9Settings = [
    $channel => [
        'HollywoolEngage.config.club' => true,
        'HollywoolEngage.config.tasks' => true,
        'HollywoolEngage.config.awarding' => true,
        'HollywoolEngage.config.streak' => true,
        'HollywoolEngage.config.streakBonusEvery' => 7,
        'HollywoolEngage.config.streakBonusPoints' => 2,
        'HollywoolEngage.config.tasksPointsOrderPaid' => 1,
        'HollywoolEngage.config.timeZone' => 'UTC',
    ],
];
$d9Config = new EngageConfig(new SystemConfigService($d9Settings));
$d9PointsLedger = new PointsLedger($d9LoyaltyPort, $d9Conn, $d9Config, static fn (): DateTimeImmutable => $d9Clock);
$d9StreakLedger = new DayStreakLedger($d9PointsLedger, $d9Conn, $d9Config, static fn (): DateTimeImmutable => $d9Clock, $d9Logger);
$d9Tasks = new TaskService(
    $d9Config,
    new TaskCatalog($d9Config),
    new ProfileStore($d9Conn),
    $d9StreakLedger,
    $d9Conn,
    new class implements TranslatorInterface {
        public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string { return $id; }
    },
    null,
    $d9Logger,
);
$d9Conn->tasks[] = [
    'id' => random_bytes(16),
    'customer_id' => hex2bin($customer),
    'task_key' => 'order_paid',
    'reference' => 'once',
    'reward_status' => 'pending',
    'completed_at' => '2026-05-07 11:00:00.000',
];
$d9Claim = $d9Tasks->claim($customer, 'order_paid', $channel, $context, $d9Clock);
$d9RatingTotal = array_sum(array_column($d9Conn->pointsDay, 'points'));
check($d9Claim === ['ok' => true, 'key' => 'order_paid', 'points' => 1, 'repeat' => false, 'pending' => false],
    'D9: claim succeeds with primary 1 point even when bonus rating write fails');
check(\count($d9Conn->loyaltyLedger) === 1 && ($d9Conn->loyaltyLedger[0]['points'] ?? null) === 1 && ($d9Conn->loyaltyLedger[0]['action'] ?? '') === 'task_complete',
    'D9: loyalty ledger keeps only the primary award after bonus rollback');
check($d9RatingTotal === 1 && \count($d9Conn->pointsDay) === 1,
    'D9: daily rating ledger keeps only 1 point');
check(\count($d9Logger->errors) === 1 && ($d9Logger->errors[0][1]['source'] ?? '') === 'streak_bonus',
    'D9: exactly one error log line is written for the failed streak bonus');
$checks++;

// challengePoints defaults to 0 in config.xml (S-INT3).
$configXmlObj = simplexml_load_file($plugin . '/src/Resources/config/config.xml');
$challengePointsField = $configXmlObj !== false ? $configXmlObj->xpath('//input-field[name="challengePoints"]') : false;
check(is_array($challengePointsField) && \count($challengePointsField) === 1 && (int) $challengePointsField[0]->defaultValue === 0,
    'challengePoints defaults to 0 in config.xml');
$checks++;

report($checks);
