<?php declare(strict_types=1);

/**
 * Engage slice 2 self-test: the club skeleton on stubs, no Shopware vendor needed.
 *
 * A. config.xml: exactly seven bool fields, every default false.
 * B. EngageConfig on a fake SystemConfigService: without club nothing is on; with club
 *    alone the other features stay off; with their own flags on but no club flag the
 *    sub-features still stay off. The Twig function mirrors the config. The flag
 *    algebra is proven exhaustively over all 64 sets of the six flags on one sales
 *    channel: club mirrors its flag, every sub-feature is on exactly when club and its
 *    own flag are on, and the other sales channel stays off on all six methods.
 * C. ClubController, called directly: flag off -> NotFoundHttpException; guest ->
 *    NotFoundHttpException; null customer -> NotFoundHttpException; logged-in
 *    customer with the flag -> page rendered with noindex robots and the
 *    participation profile written, with the customer id and the sales channel
 *    stored as bytes. In the shop the core answers first: the class attribute
 *    _loginRequired sends a visitor without a session to the login page (302)
 *    before the controller runs, whatever the flag; the controller's own guest
 *    and null checks stay as the second line for direct callers. The access gate
 *    is proven exhaustively for three roles (no customer, guest, logged-in
 *    customer) in both flag states, method called directly: 404 everywhere except
 *    the logged-in customer with the flag, who gets the page with status 200. The
 *    customer id and the sales channel id are checked apart as bytes, so swapped
 *    arguments cannot hide behind equal values.
 * D. ProfileStore: two ensureProfile calls issue the same INSERT IGNORE parameters;
 *    the channel id lands as bytes; the INSERT lists customer_id, sales_channel_id,
 *    joined_at, created_at in this order.
 * E. Migration: CREATE TABLE IF NOT EXISTS, ON DELETE CASCADE, a reference to the
 *    customer table, PRIMARY KEY (customer_id), both id columns BINARY(16) NOT NULL,
 *    and migration numbers that rise inside this plugin (each file name's number
 *    equals the number its class returns); other plugins are not compared, so a
 *    new migration elsewhere cannot break this test.
 * F. Snippets: four locales, equal key sets, no empty value.
 * G. Templates: the menu override keeps {{ parent() }}; the club page carries the
 *    named blocks engage_club_tasks, engage_club_calendar, engage_club_games; the
 *    menu entry gates on hw_engage_club(context), a non-guest customer and the club
 *    route; the bundle script is included only in the club page template.
 * H. Public hygiene: no competitor words, internal server paths, credential names
 *    or IPv4 addresses anywhere in the plugin tree. The sample words are joined
 *    from parts at run time, so this file carries none of them and takes part in
 *    its own scan: the plugin directory can be published as it is.
 * I. composer.json parses; name, type and namespace are in place.
 * J. Award port: the interface loads with the promised signature, the seed
 *    RefusingAwardPort implements it, refuses every award (false), and can touch no
 *    database: it keeps no state, takes no dependencies, and its source names no
 *    database handle and no write call.
 * K. services.xml wiring: every service whose class lives in the plugin and whose
 *    constructor takes an EntityRepository parameter binds that parameter with an
 *    explicit service argument whose id ends in .repository (the container cannot
 *    autowire that type); arguments map onto constructor parameters by order.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\PromotionPrizeIssuer;
use Hollywool\Engage\Award\RefusingAwardPort;
use Hollywool\Engage\Migration\Migration1793000000EngageProfile;
use Hollywool\Engage\Service\CalendarService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Service\TaskCatalog;
use Hollywool\Engage\Service\TaskService;
use Hollywool\Engage\Storefront\Controller\ClubController;
use Hollywool\Engage\Storefront\Twig\EngageTwigExtension;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Twig\TwigFunction;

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

function report(int $checks, string $note = ''): void
{
    if ($GLOBALS['hw_failures'] !== []) {
        fwrite(STDERR, \count($GLOBALS['hw_failures']) . " провал(ов)\n");
        exit(1);
    }
    echo $note === '' ? "OK ($checks checks)\n" : "OK ($checks checks; $note)\n";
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
    'Service/StreakService.php',
    'Service/TaskCatalog.php',
    'Service/TaskClaimRefused.php',
    'Service/TaskService.php',
    'Service/WheelService.php',
    'Migration/Migration1793000000EngageProfile.php',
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

// --- A. config.xml ----------------------------------------------------------------------

$configXml = simplexml_load_file($src . '/Resources/config/config.xml');
check($configXml !== false, 'config.xml does not parse');
$fields = [];
foreach ($configXml->xpath('//input-field[@type="bool"]') ?: [] as $field) {
    $fields[(string) $field->name] = strtolower((string) $field->defaultValue);
}
check($fields === [
    'club' => 'false',
    'tasks' => 'false',
    'awarding' => 'false',
    'calendar' => 'false',
    'streak' => 'false',
    'challenges' => 'false',
    'wheel' => 'false',
    'games' => 'false',
    'calendarPrizes' => 'false',
    'calendarPromotionPrizes' => 'false',
    'rating' => 'false',
    'wheelPrizes' => 'false',
    'energy' => 'false',
], 'config.xml must hold exactly the bool flags, all default false: ' . json_encode($fields));
$checks++;

// --- B. EngageConfig --------------------------------------------------------------------

$channelA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$channelB = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
$channels = static fn (array $values): EngageConfig => new EngageConfig(new SystemConfigService($values));
$off = $channels([]);
check(!$off->club($channelA) && !$off->tasks($channelA) && !$off->calendar($channelA)
    && !$off->wheel($channelA) && !$off->games($channelA), 'with no flags nothing may be on');
$checks++;
$clubOnly = $channels([$channelA => ['HollywoolEngage.config.club' => true]]);
check($clubOnly->club($channelA), 'club flag must read true');
check(!$clubOnly->tasks($channelA) && !$clubOnly->calendar($channelA)
    && !$clubOnly->wheel($channelA) && !$clubOnly->games($channelA),
    'tasks, calendar, wheel and games stay off without their own flags');
$checks++;
check(!$clubOnly->club($channelB), 'flags are per sales channel');
$checks++;

// The sub-features never turn on without the club flag, even with their own flags on.
$subFlags = $channels([$channelA => [
    'HollywoolEngage.config.tasks' => true,
    'HollywoolEngage.config.calendar' => true,
    'HollywoolEngage.config.wheel' => true,
    'HollywoolEngage.config.games' => true,
]]);
check(!$subFlags->tasks($channelA) && !$subFlags->calendar($channelA)
    && !$subFlags->wheel($channelA) && !$subFlags->games($channelA),
    'tasks, calendar, wheel and games stay off without the club flag');
$checks++;
$streakFloor = $channels([$channelA => ['HollywoolEngage.config.streakBonusEvery' => 0]]);
check($streakFloor->streakBonusEvery($channelA) === 1, 'D8: streakBonusEvery clamps 0 to 1');
$checks++;

// The menu Twig function mirrors the club flag; the calendar and the tasks functions
// serve the page states.
$tasksServiceForB = static fn (EngageConfig $config): TaskService => new TaskService(
    $config,
    new TaskCatalog($config),
    new ProfileStore(new \Doctrine\DBAL\Connection()),
    new RefusingAwardPort(),
    new \Doctrine\DBAL\Connection(),
    new class implements \Symfony\Contracts\Translation\TranslatorInterface {
        public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
        {
            return $id;
        }
    },
);
$extension = new EngageTwigExtension(
    $clubOnly,
    new CalendarService(
        $clubOnly,
        new RefusingAwardPort(),
        new \Doctrine\DBAL\Connection(),
        new PromotionPrizeIssuer(new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository()),
    ),
    $tasksServiceForB($clubOnly),
);
$functions = $extension->getFunctions();
check(\count($functions) === 10, 'exactly ten Twig functions including the club action');
$callableByName = [];
foreach ($functions as $function) {
    $callableByName[$function->name] = $function->callable;
}
check(array_keys($callableByName) === ['hw_engage_club', 'hw_engage_calendar', 'hw_engage_tasks', 'hw_engage_wheel', 'hw_engage_games', 'hw_engage_rating', 'hw_engage_wallet', 'hw_engage_streak', 'hw_engage_challenges', 'hw_engage_club_action'],
    'the Twig functions include the club action and all existing functions');
$checks++;
$extensionReflection = new \ReflectionClass(EngageTwigExtension::class);
check($extensionReflection->implementsInterface(\Twig\Extension\ExtensionInterface::class)
    && $extensionReflection->isSubclassOf(\Twig\Extension\AbstractExtension::class),
    'the Twig extension extends AbstractExtension and implements Twig\Extension\ExtensionInterface, or the container drops its functions');
$checks++;
$context = new SalesChannelContext($channelA, null);
check(($callableByName['hw_engage_club'] ?? null) !== null
    && ($callableByName['hw_engage_club'])($context) === true, 'hw_engage_club must mirror the club flag on');
check(($callableByName['hw_engage_club'])(new SalesChannelContext($channelB, null)) === false,
    'hw_engage_club must mirror the club flag off');
$checks++;
$calendarState = ($callableByName['hw_engage_calendar'])($context);
check(($calendarState['enabled'] ?? null) === false, 'hw_engage_calendar answers enabled false without the calendar flag');
$wheelState = ($callableByName['hw_engage_wheel'])($context, 'en-GB');
check(($wheelState['enabled'] ?? null) === false, 'hw_engage_wheel answers enabled false without the wheel flag or for a guest');
$checks++;
$guestState = ($callableByName['hw_engage_calendar'])(new SalesChannelContext(
    $channelA,
    new class(str_repeat('g', 32), true) {
        public function getId(): string
        {
            return 'g';
        }

        public function getGuest(): bool
        {
            return true;
        }
    },
));
check(($guestState['enabled'] ?? null) === false, 'hw_engage_calendar answers enabled false for a guest');
$checks++;
$tasksState = ($callableByName['hw_engage_tasks'])($context);
check(($tasksState['enabled'] ?? null) === false
    && ($tasksState['tasks'] ?? null) === []
    && ($tasksState['awarding'] ?? null) === false,
    'hw_engage_tasks answers enabled false without the tasks flag');
$checks++;
$challengesState = ($callableByName['hw_engage_challenges'])($context);
check(($challengesState['enabled'] ?? null) === false
    && ($challengesState['awarding'] ?? null) === false
    && ($challengesState['list'] ?? null) === [],
    'hw_engage_challenges answers enabled false and awarding false without the challenges flag');
$checks++;
$tasksExtension = new EngageTwigExtension(
    $channels([$channelA => ['HollywoolEngage.config.club' => true, 'HollywoolEngage.config.tasks' => true]]),
    new CalendarService(
        $clubOnly,
        new RefusingAwardPort(),
        new \Doctrine\DBAL\Connection(),
        new PromotionPrizeIssuer(new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository()),
    ),
    $tasksServiceForB($channels([$channelA => ['HollywoolEngage.config.club' => true, 'HollywoolEngage.config.tasks' => true]])),
);
$tasksGuestState = ($tasksExtension->getFunctions()[2]->callable)(new SalesChannelContext(
    $channelA,
    new class(str_repeat('g', 32), true) {
        public function getId(): string
        {
            return 'g';
        }

        public function getGuest(): bool
        {
            return true;
        }
    },
));
check(($tasksGuestState['enabled'] ?? null) === false, 'hw_engage_tasks answers enabled false for a guest');
$checks++;

// All 2^13 = 8192 flag sets of channel A across every bool flag in config.xml (J10):
// club mirrors its own flag; top-level sub-features need club; calendarPrizes needs
// calendar; calendarPromotionPrizes needs calendarPrizes; wheelPrizes needs wheel;
// channel B stays off on every method.
$flagNames = array_keys($fields);
$flagCombinations = 1 << \count($flagNames);
check($flagNames === array_keys($fields) && \count($flagNames) === 13 && $flagCombinations === 8192,
    'J10: flag enumeration covers all 13 config.xml bool flags (8192 sets)');
$checks++;
for ($bits = 0; $bits < $flagCombinations; $bits++) {
    $values = [];
    $on = [];
    foreach ($flagNames as $index => $flagName) {
        $isSet = ($bits & (1 << $index)) !== 0;
        $on[$flagName] = $isSet;
        if ($isSet) {
            $values['HollywoolEngage.config.' . $flagName] = true;
        }
    }
    $set = $channels([$channelA => $values]);
    $label = sprintf('%013b', $bits);
    $expectedByFlag = [
        'club' => $on['club'],
        'tasks' => $on['club'] && $on['tasks'],
        'awarding' => $on['club'] && $on['awarding'],
        'calendar' => $on['club'] && $on['calendar'],
        'streak' => $on['club'] && $on['streak'],
        'challenges' => $on['club'] && $on['challenges'],
        'wheel' => $on['club'] && $on['wheel'],
        'games' => $on['club'] && $on['games'],
        'calendarPrizes' => $on['club'] && $on['calendar'] && $on['calendarPrizes'],
        'calendarPromotionPrizes' => $on['club'] && $on['calendar'] && $on['calendarPrizes'] && $on['calendarPromotionPrizes'],
        'rating' => $on['club'] && $on['rating'],
        'wheelPrizes' => $on['club'] && $on['wheel'] && $on['wheelPrizes'],
        'energy' => $on['club'] && $on['energy'],
    ];
    foreach ($flagNames as $flagName) {
        $expected = $expectedByFlag[$flagName];
        check($set->{$flagName}($channelA) === $expected,
            "J10 flag set $label: $flagName on channel A must be " . ($expected ? 'on' : 'off'));
    }
    foreach ($flagNames as $flagName) {
        check(!$set->{$flagName}($channelB), "J10 flag set $label: $flagName must stay off on channel B");
    }
}
$checks++;

// --- C. ClubController ------------------------------------------------------------------

$controllerClass = new \ReflectionClass(ClubController::class);
$classRoute = $controllerClass->getAttributes(Route::class)[0]->getArguments();
check(($classRoute['defaults'][PlatformRequest::ATTRIBUTE_ROUTE_SCOPE] ?? null) === ['storefront']
    && ($classRoute['defaults']['_loginRequired'] ?? null) === true
    && ($classRoute['defaults'][PlatformRequest::ATTRIBUTE_NO_STORE] ?? null) === true,
    'class route defaults: storefront scope, login required, no store');
$checks++;
$methodRoute = $controllerClass->getMethod('club')->getAttributes(Route::class)[0]->getArguments();
check(($methodRoute['path'] ?? '') === '/account/club'
    && ($methodRoute['name'] ?? '') === 'frontend.hollywool.engage.club'
    && ($methodRoute['methods'] ?? []) === ['GET'],
    'club route must be GET /account/club as frontend.hollywool.engage.club');
$checks++;

$member = new class(str_repeat('c', 32), false) {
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
};

$buildController = static fn (EngageConfig $config): ClubController => new ClubController(
    new \Shopware\Storefront\Page\GenericPageLoader(),
    $config,
    new ProfileStore(new \Doctrine\DBAL\Connection()),
    new TaskService(
        $config,
        new TaskCatalog($config),
        new ProfileStore(new \Doctrine\DBAL\Connection()),
        new RefusingAwardPort(),
        new \Doctrine\DBAL\Connection(),
        new class implements \Symfony\Contracts\Translation\TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }
        },
    ),
);

// Flag off: 404 even for a member.
$flagOff = $channels([]);
try {
    $buildController($flagOff)->club(new \Symfony\Component\HttpFoundation\Request(),
        new SalesChannelContext($channelA, $member));
    check(false, 'club with the flag off must throw NotFoundHttpException');
} catch (NotFoundHttpException) {
    check(true, '');
}
$checks++;

// Guest, method called directly: 404 even with the flag on. In the shop the core
// sends a guest to the login page before this method runs (class attribute
// _loginRequired).
$flagOn = $channels([$channelA => ['HollywoolEngage.config.club' => true]]);
try {
    $buildController($flagOn)->club(new \Symfony\Component\HttpFoundation\Request(),
        new SalesChannelContext($channelA, new class(str_repeat('g', 32), true) {
            public function getId(): string
            {
                return 'g';
            }

            public function getGuest(): bool
            {
                return true;
            }
        }));
    check(false, 'a guest on the club route must get NotFoundHttpException');
} catch (NotFoundHttpException) {
    check(true, '');
}
$checks++;

// Null customer: 404 even with the flag on.
try {
    $buildController($flagOn)->club(new \Symfony\Component\HttpFoundation\Request(),
        new SalesChannelContext($channelA, null));
    check(false, 'a null customer on the club route must get NotFoundHttpException');
} catch (NotFoundHttpException) {
    check(true, '');
}
$checks++;

// Member with the flag: page rendered, noindex robots, profile row written.
$page = new \Shopware\Storefront\Page\GenericPage();
$page->metaInformation = new \Shopware\Storefront\Page\MetaInformation();
$loader = new \Shopware\Storefront\Page\GenericPageLoader($page);
$connection = new \Doctrine\DBAL\Connection();
$controller = new ClubController($loader, $flagOn, new ProfileStore($connection), new TaskService(
    $flagOn,
    new TaskCatalog($flagOn),
    new ProfileStore($connection),
    new RefusingAwardPort(),
    new \Doctrine\DBAL\Connection(),
    new class implements \Symfony\Contracts\Translation\TranslatorInterface {
        public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
        {
            return $id;
        }
    },
));
$response = $controller->club(new \Symfony\Component\HttpFoundation\Request(),
    new SalesChannelContext($channelA, $member));
check($response->status === 200, 'a member with the flag gets the club page');
$checks++;
check($page->metaInformation->robots === 'noindex,nofollow', 'the club page must set noindex,nofollow');
$checks++;
$rendered = $controller->rendered;
check(\count($rendered) === 1
    && $rendered[0]['template'] === '@HollywoolEngage/storefront/page/account/club/index.html.twig',
    'the club action renders the club template');
$checks++;
$inserts = array_filter($connection->statements, static fn (array $s): bool => str_contains($s[0], 'INSERT IGNORE INTO `engage_profile`'));
check(\count($inserts) === 1, 'the club visit writes exactly one profile statement');
$checks++;
$written = $inserts[0][1];
check($written['c'] === hex2bin($member->getId()),
    'the profile row stores the customer id as bytes');
check($written['s'] === hex2bin($channelA),
    'the profile row stores the sales channel id as bytes');
$checks++;
$checks++;

// The access gate, exhaustive: three roles in both flag states, method called
// directly. Every cell answers NotFoundHttpException except the logged-in customer
// with the flag on, who gets 200. Visitors without a session never reach the method
// in the shop: the core's _loginRequired check answers first (see the header).
$guest = new class(str_repeat('g', 32), true) {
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
};
$roles = [
    'no customer' => null,
    'guest' => $guest,
    'logged-in customer' => $member,
];
foreach ([false, true] as $clubOn) {
    $matrixConfig = $clubOn ? $flagOn : $flagOff;
    $state = $clubOn ? 'flag on' : 'flag off';
    foreach ($roles as $role => $customer) {
        $allowed = $clubOn && $customer !== null && !$customer->getGuest();
        try {
            $response = $buildController($matrixConfig)->club(new \Symfony\Component\HttpFoundation\Request(),
                new SalesChannelContext($channelA, $customer));
            check($allowed && $response->status === 200, "club with $role and $state must not render a page");
        } catch (NotFoundHttpException) {
            check(!$allowed, "club with $role and $state must answer 404");
        }
        $checks++;
    }
}

// --- D. ProfileStore --------------------------------------------------------------------

$connection = new \Doctrine\DBAL\Connection();
$store = new ProfileStore($connection);
$store->ensureProfile(str_repeat('a', 32), str_repeat('b', 32));
$store->ensureProfile(str_repeat('a', 32), str_repeat('b', 32));
$inserts = array_values(array_filter($connection->statements,
    static fn (array $s): bool => str_contains($s[0], 'INSERT IGNORE INTO `engage_profile`')));
check(\count($inserts) === 2, 'two calls issue two statements');
$checks++;
check(array_intersect_key($inserts[0][1], ['c' => true, 's' => true])
    === array_intersect_key($inserts[1][1], ['c' => true, 's' => true]),
    'both calls address the same customer and channel, so the table keeps one row');
$checks++;
$bytes = $inserts[0][1]['c'];
check($bytes === hex2bin(str_repeat('a', 32)), 'customer id is stored as BINARY(16) bytes');
$checks++;
check($inserts[0][1]['s'] === hex2bin(str_repeat('b', 32)), 'sales channel id is stored as BINARY(16) bytes');
$checks++;
$order = array_map(
    static fn (string $column): int|false => strpos($inserts[0][0], '`' . $column . '`'),
    ['customer_id', 'sales_channel_id', 'joined_at', 'created_at'],
);
check(!in_array(false, $order, true) && $order[0] < $order[1] && $order[1] < $order[2] && $order[2] < $order[3],
    'the INSERT lists customer_id, sales_channel_id, joined_at, created_at in this order');
$checks++;

// --- E. Migration -----------------------------------------------------------------------

$migration = new Migration1793000000EngageProfile();
$connection = new \Doctrine\DBAL\Connection();
$migration->update($connection);
check(\count($connection->statements) === 1, 'the migration runs exactly one statement');
$checks++;
$sql = $connection->statements[0][0];
check(str_contains($sql, 'CREATE TABLE IF NOT EXISTS `engage_profile`'), 'the migration is guarded by CREATE TABLE IF NOT EXISTS');
$checks++;
check(str_contains($sql, 'ON DELETE CASCADE'), 'the profile row dies with its customer');
$checks++;
check(str_contains($sql, 'REFERENCES `customer` (`id`)'), 'the foreign key references the customer table');
$checks++;
check(str_contains($sql, 'PRIMARY KEY (`customer_id`)'), 'the customer id is the primary key: one row per customer');
$checks++;
check(str_contains($sql, '`customer_id` BINARY(16) NOT NULL'), 'customer_id is BINARY(16) NOT NULL');
$checks++;
check(str_contains($sql, '`sales_channel_id` BINARY(16) NOT NULL'), 'sales_channel_id is BINARY(16) NOT NULL');
$checks++;
// Migration order matters inside one plugin only: Shopware runs a plugin's
// migrations by their numbers, so the numbers must rise from file to file, and each
// file name's number must equal the number its class returns. Other plugins are not
// compared: their migrations are independent, and a new one elsewhere must not
// turn this test red.
$ownMigrations = [];
foreach (glob($src . '/Migration/*.php') ?: [] as $file) {
    $content = (string) file_get_contents($file);
    $digits = preg_match('/Migration(\d+)/', basename($file), $m) ? (int) $m[1] : 0;
    $returns = preg_match('/return (\d+);/', $content, $m) ? (int) $m[1] : 0;
    $ownMigrations[basename($file)] = [$digits, $returns];
}
check($ownMigrations !== [], 'the plugin holds at least one migration');
$checks++;
$previous = 0;
$migrationNumbers = [];
foreach ($ownMigrations as $name => [$digits, $returns]) {
    check($digits > 0 && $returns === $digits, "migration $name: its class must return the number in its file name ($digits)");
    check($digits > $previous, "migration $name must be newer than the migration before it");
    $migrationNumbers[] = $digits;
    $previous = $digits;
}
check(\count($migrationNumbers) === \count(array_unique($migrationNumbers)),
    'I7: plugin migration numbers are unique');
$checks++;
check(($ownMigrations['Migration1793000000EngageProfile.php'][0] ?? 0) === 1793000000,
    'the profile migration is Migration1793000000EngageProfile');
$checks++;
$migration->updateDestructive(new \Doctrine\DBAL\Connection());
check(true, '');
$checks++;

// --- F. Snippets ------------------------------------------------------------------------

$snippetsDir = $src . '/Resources/snippet';
$locales = ['de-DE', 'en-GB', 'fr-FR', 'ru-RU'];
$keysByLocale = [];
$valuesByLocale = [];
foreach ($locales as $locale) {
    $file = $snippetsDir . '/storefront.' . $locale . '.json';
    check(is_file($file), "snippet file missing for $locale");
    $data = json_decode((string) file_get_contents($file), true);
    check(is_array($data), "snippet file for $locale does not parse");
    $flat = static function (array $node, string $prefix = '') use (&$flat): array {
        $out = [];
        foreach ($node as $key => $value) {
            $path = $prefix === '' ? $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $out += $flat($value, $path);
            } else {
                $out[$path] = (string) $value;
            }
        }

        return $out;
    };
    $valuesByLocale[$locale] = $flat($data);
    $keysByLocale[$locale] = array_keys($valuesByLocale[$locale]);
}
$checks++;
$expectedKeys = [
    'hollywool.engage.account.title',
    'hollywool.engage.club.title',
    'hollywool.engage.club.cardTitle',
    'hollywool.engage.club.balanceLabel',
    'hollywool.engage.club.tasksEmpty',
    'hollywool.engage.calendar.bonusClaim',
    'hollywool.engage.club.intro',
    'hollywool.engage.club.tasks',
    'hollywool.engage.club.calendar',
    'hollywool.engage.club.games',
    'hollywool.engage.club.catalog',
    'hollywool.engage.club.monthlyAllowance',
    'hollywool.engage.club.loading',
    'hollywool.engage.calendar.today',
    'hollywool.engage.calendar.open',
    'hollywool.engage.calendar.opened',
    'hollywool.engage.calendar.missed',
    'hollywool.engage.calendar.locked',
    'hollywool.engage.calendar.doorless',
    'hollywool.engage.calendar.streak',
    'hollywool.engage.calendar.doorLabel',
    'hollywool.engage.calendar.resultLabel',
    'hollywool.engage.calendar.prizeNone',
    'hollywool.engage.calendar.prizePoints',
    'hollywool.engage.calendar.prizePromotionPercent',
    'hollywool.engage.calendar.prizePromotionAmount',
    'hollywool.engage.calendar.prizePromotionHint',
    'hollywool.engage.calendar.bonusPoints',
    'hollywool.engage.calendar.awardingOff',
    'hollywool.engage.calendar.notConfigured',
    'hollywool.engage.calendar.noDoor',
    'hollywool.engage.calendar.originDenied',
    'hollywool.engage.calendar.error',
    'hollywool.engage.streak.title',
    'hollywool.engage.streak.days',
    'hollywool.engage.streak.best',
    'hollywool.engage.streak.nextBonus',
    'hollywool.engage.streak.none',
    'hollywool.engage.challenges.title',
    'hollywool.engage.challenges.play_game',
    'hollywool.engage.challenges.open_door',
    'hollywool.engage.challenges.spin_wheel',
    'hollywool.engage.challenges.complete_task',
    'hollywool.engage.challenges.done',
    'hollywool.engage.challenges.todo',
    'hollywool.engage.challenges.claim',
    'hollywool.engage.challenges.claimed',
    'hollywool.engage.challenges.got',
    'hollywool.engage.challenges.notConfigured',
    'hollywool.engage.challenges.notDone',
    'hollywool.engage.challenges.alreadyClaimed',
    'hollywool.engage.challenges.awardingOff',
    'hollywool.engage.challenges.originDenied',
    'hollywool.engage.challenges.badRequest',
    'hollywool.engage.challenges.error',
    'hollywool.engage.tasks.order_paid.title',
    'hollywool.engage.tasks.order_paid.text',
    'hollywool.engage.tasks.review.title',
    'hollywool.engage.tasks.review.text',
    'hollywool.engage.tasks.newsletter.title',
    'hollywool.engage.tasks.newsletter.text',
    'hollywool.engage.tasks.birthday.title',
    'hollywool.engage.tasks.birthday.text',
    'hollywool.engage.tasks.daily_visit.title',
    'hollywool.engage.tasks.daily_visit.text',
    'hollywool.engage.tasks.codeword.title',
    'hollywool.engage.tasks.codeword.text',
    'hollywool.engage.tasks.manual.copyFailed',
    'hollywool.engage.tasks.manual.copyHint',
    'hollywool.engage.tasks.manual.doneAlready',
    'hollywool.engage.tasks.manual.openWindow',
    'hollywool.engage.tasks.manual.copyCode',
    'hollywool.engage.tasks.manual.followLink',
    'hollywool.engage.tasks.points',
    'hollywool.engage.tasks.claim',
    'hollywool.engage.tasks.claimable',
    'hollywool.engage.tasks.todo',
    'hollywool.engage.tasks.done',
    'hollywool.engage.tasks.codePlaceholder',
    'hollywool.engage.tasks.codeButton',
    'hollywool.engage.tasks.codeDone',
    'hollywool.engage.tasks.wrongWord',
    'hollywool.engage.tasks.attemptsOver',
    'hollywool.engage.tasks.attemptsLeft',
    'hollywool.engage.tasks.awardingOff',
    'hollywool.engage.tasks.nothing',
    'hollywool.engage.tasks.originDenied',
    'hollywool.engage.tasks.error',
    'hollywool.engage.tasks.resultLabel',
    'hollywool.engage.wheel.title',
    'hollywool.engage.wheel.spin',
    'hollywool.engage.wheel.spunToday',
    'hollywool.engage.wheel.lastResult',
    'hollywool.engage.wheel.prizeNone',
    'hollywool.engage.wheel.prizePoints',
    'hollywool.engage.wheel.prizePromotion',
    'hollywool.engage.wheel.prizeCode',
    'hollywool.engage.wheel.prizePhysical',
    'hollywool.engage.wheel.prizeValidUntil',
    'hollywool.engage.wheel.notConfigured',
    'hollywool.engage.wheel.awardingOff',
    'hollywool.engage.wheel.originDenied',
    'hollywool.engage.wheel.error',
    'hollywool.engage.games.title',
    'hollywool.engage.games.intro',
    'hollywool.engage.games.playAgain',
    'hollywool.engage.games.boardLabel',
    'hollywool.engage.games.cardsLabel',
    'hollywool.engage.games.cardClosed',
    'hollywool.engage.games.cardOpen',
    'hollywool.engage.games.cardFound',
    'hollywool.engage.games.announce',
    'hollywool.engage.games.resultPoints',
    'hollywool.engage.games.resultZero',
    'hollywool.engage.games.wait',
    'hollywool.engage.games.engineMissing',
    'hollywool.engage.games.limit',
    'hollywool.engage.games.tooFast',
    'hollywool.engage.games.expired',
    'hollywool.engage.games.unknownSession',
    'hollywool.engage.games.alreadyAccepted',
    'hollywool.engage.games.badJournal',
    'hollywool.engage.games.badRequest',
    'hollywool.engage.games.awardingOff',
    'hollywool.engage.games.notConfigured',
    'hollywool.engage.games.originDenied',
    'hollywool.engage.games.error',
    'hollywool.engage.game.pairs.title',
    'hollywool.engage.game.pairs.noEnergy',
    'hollywool.engage.game.pairs.intro',
    'hollywool.engage.game.pairs.play',
    'hollywool.engage.game.pairs.playAgain',
    'hollywool.engage.game.pairs.level',
    'hollywool.engage.game.pairs.hudPairs',
    'hollywool.engage.game.pairs.hudErrors',
    'hollywool.engage.game.pairs.hudErrorsLimit',
    'hollywool.engage.game.pairs.cellStatus',
    'hollywool.engage.game.pairs.cellMove',
    'hollywool.engage.game.pairs.pairFound',
    'hollywool.engage.game.pairs.pairMissed',
    'hollywool.engage.game.pairs.previewDone',
    'hollywool.engage.game.pairs.result',
    'hollywool.engage.game.pairs.resultPoints',
    'hollywool.engage.game.pairs.resultZero',
    'hollywool.engage.game.pairs.lost',
    'hollywool.engage.game.pairs.capped',
    'hollywool.engage.game.pairs.wait',
    'hollywool.engage.game.pairs.mute',
    'hollywool.engage.game.pairs.unmute',
    'hollywool.engage.game.pairs.boardLabel',
    'hollywool.engage.game.pairs.notConfigured',
    'hollywool.engage.game.pairs.limit',
    'hollywool.engage.game.pairs.tooFast',
    'hollywool.engage.game.pairs.expired',
    'hollywool.engage.game.pairs.unknownSession',
    'hollywool.engage.game.pairs.alreadyAccepted',
    'hollywool.engage.game.pairs.badJournal',
    'hollywool.engage.game.pairs.badRequest',
    'hollywool.engage.game.pairs.awardingOff',
    'hollywool.engage.game.pairs.originDenied',
    'hollywool.engage.game.pairs.error',
    'hollywool.engage.game.pairs.motifPlySkein',
    'hollywool.engage.game.pairs.motifNeedles',
    'hollywool.engage.game.pairs.motifHook',
    'hollywool.engage.game.pairs.motifMarkers',
    'hollywool.engage.game.pairs.motifScissors',
    'hollywool.engage.game.pairs.motifTapeMeasure',
    'hollywool.engage.game.pairs.motifButton',
    'hollywool.engage.game.pairs.motifSock',
    'hollywool.engage.game.pairs.motifMitten',
    'hollywool.engage.game.pairs.motifSweater',
    'hollywool.engage.game.pairs.motifHat',
    'hollywool.engage.game.pairs.motifYarnBall',
    'hollywool.engage.game.pairs.defeat',
    'hollywool.engage.game.pairs.victory',
    'hollywool.engage.game.pairs.retry',
    'hollywool.engage.game.pairs.resultCoins',
    'hollywool.engage.game.pairs.motifHeart',
    'hollywool.engage.game.pairs.motifStar',
    'hollywool.engage.game.pairs.motifMagnet',
    'hollywool.engage.game.pairs.motifSpool',
    'hollywool.engage.game.pairs.motifCircularNeedles',
    'hollywool.engage.game.pairs.motifBasket',
    'hollywool.engage.game.pairs.motifWinder',
    'hollywool.engage.game.pairs.motifThimble',
    'hollywool.engage.game.jumps.title',
    'hollywool.engage.game.jumps.intro',
    'hollywool.engage.game.jumps.play',
    'hollywool.engage.game.jumps.playAgain',
    'hollywool.engage.game.jumps.hudCleared',
    'hollywool.engage.game.jumps.hudStars',
    'hollywool.engage.game.jumps.hudTime',
    'hollywool.engage.game.jumps.result',
    'hollywool.engage.game.jumps.resultPoints',
    'hollywool.engage.game.jumps.resultZero',
    'hollywool.engage.game.jumps.resultCoins',
    'hollywool.engage.game.jumps.capped',
    'hollywool.engage.game.jumps.hit',
    'hollywool.engage.game.jumps.notConfigured',
    'hollywool.engage.game.jumps.noEnergy',
    'hollywool.engage.game.jumps.limit',
    'hollywool.engage.game.jumps.tooFast',
    'hollywool.engage.game.jumps.expired',
    'hollywool.engage.game.jumps.unknownSession',
    'hollywool.engage.game.jumps.alreadyAccepted',
    'hollywool.engage.game.jumps.badJournal',
    'hollywool.engage.game.jumps.badRequest',
    'hollywool.engage.game.jumps.awardingOff',
    'hollywool.engage.game.jumps.originDenied',
    'hollywool.engage.game.jumps.error',
    'hollywool.engage.game.jumps.boardLabel',
    'hollywool.engage.game.jumps.controls',
    'hollywool.engage.game.jumps.won',
    'hollywool.engage.game.jumps.lost',
    'hollywool.engage.game.jumps.checking',
    'hollywool.engage.game.jumps.retry',
    'hollywool.engage.game.match3.title',
    'hollywool.engage.game.match3.loading',
    'hollywool.engage.game.match3.progress',
    'hollywool.engage.game.match3.score',
    'hollywool.engage.game.match3.intro',
    'hollywool.engage.game.match3.play',
    'hollywool.engage.game.match3.playAgain',
    'hollywool.engage.game.match3.hudTime',
    'hollywool.engage.game.match3.result',
    'hollywool.engage.game.match3.resultStars',
    'hollywool.engage.game.match3.resultPoints',
    'hollywool.engage.game.match3.resultZero',
    'hollywool.engage.game.match3.resultCoins',
    'hollywool.engage.game.match3.notConfigured',
    'hollywool.engage.game.match3.noEnergy',
    'hollywool.engage.game.match3.limit',
    'hollywool.engage.game.match3.tooFast',
    'hollywool.engage.game.match3.expired',
    'hollywool.engage.game.match3.unknownSession',
    'hollywool.engage.game.match3.alreadyAccepted',
    'hollywool.engage.game.match3.badJournal',
    'hollywool.engage.game.match3.badRequest',
    'hollywool.engage.game.match3.awardingOff',
    'hollywool.engage.game.match3.originDenied',
    'hollywool.engage.game.match3.error',
    'hollywool.engage.game.match3.boardLabel',
    'hollywool.engage.game.match3.cellStatus',
    'hollywool.engage.game.match3.cellSelected',
    'hollywool.engage.game.match3.capped',
    'hollywool.engage.game.match3.level',
    'hollywool.engage.game.match3.movesLeft',
    'hollywool.engage.game.match3.boosterHammer',
    'hollywool.engage.game.match3.boosterShuffle',
    'hollywool.engage.game.match3.boosterExtraMoves',
    'hollywool.engage.game.match3.soundMute',
    'hollywool.engage.game.match3.soundUnmute',
    'hollywool.engage.game.match3.tile1',
    'hollywool.engage.game.match3.tile2',
    'hollywool.engage.game.match3.tile3',
    'hollywool.engage.game.match3.tile4',
    'hollywool.engage.game.match3.tile5',
    'hollywool.engage.game.match3.tile6',
    'hollywool.engage.game.match3.won',
    'hollywool.engage.game.match3.lost',
    'hollywool.engage.game.match3.checking',
    'hollywool.engage.game.match3.retry',
    'hollywool.engage.game.match3.pause',
    'hollywool.engage.game.match3.resume',
    'hollywool.engage.game.match3.goal',
    'hollywool.engage.game.match3.matched',
    'hollywool.engage.game.catch.title',
    'hollywool.engage.game.catch.loading',
    'hollywool.engage.game.catch.progress',
    'hollywool.engage.game.catch.score',
    'hollywool.engage.game.catch.intro',
    'hollywool.engage.game.catch.play',
    'hollywool.engage.game.catch.playAgain',
    'hollywool.engage.game.catch.hudCombo',
    'hollywool.engage.game.catch.result',
    'hollywool.engage.game.catch.resultPoints',
    'hollywool.engage.game.catch.resultZero',
    'hollywool.engage.game.catch.resultCoins',
    'hollywool.engage.game.catch.capped',
    'hollywool.engage.game.catch.notConfigured',
    'hollywool.engage.game.catch.noEnergy',
    'hollywool.engage.game.catch.limit',
    'hollywool.engage.game.catch.tooFast',
    'hollywool.engage.game.catch.expired',
    'hollywool.engage.game.catch.unknownSession',
    'hollywool.engage.game.catch.alreadyAccepted',
    'hollywool.engage.game.catch.badJournal',
    'hollywool.engage.game.catch.badRequest',
    'hollywool.engage.game.catch.awardingOff',
    'hollywool.engage.game.catch.originDenied',
    'hollywool.engage.game.catch.error',
    'hollywool.engage.game.catch.boardLabel',
    'hollywool.engage.game.catch.hudWave',
    'hollywool.engage.game.catch.touchHint',
    'hollywool.engage.game.catch.pause',
    'hollywool.engage.game.catch.resume',
    'hollywool.engage.game.catch.mute',
    'hollywool.engage.game.catch.unmute',
    'hollywool.engage.game.catch.won',
    'hollywool.engage.game.catch.lost',
    'hollywool.engage.game.catch.checking',
    'hollywool.engage.game.catch.retry',
    'hollywool.engage.game.quiz.title',
    'hollywool.engage.game.quiz.intro',
    'hollywool.engage.game.quiz.play',
    'hollywool.engage.game.quiz.playAgain',
    'hollywool.engage.game.quiz.questionOf',
    'hollywool.engage.game.quiz.secondsLeft',
    'hollywool.engage.game.quiz.result',
    'hollywool.engage.game.quiz.resultPoints',
    'hollywool.engage.game.quiz.resultZero',
    'hollywool.engage.game.quiz.capped',
    'hollywool.engage.game.quiz.resultTitle',
    'hollywool.engage.game.quiz.resultStreak',
    'hollywool.engage.game.quiz.resultCoins',
    'hollywool.engage.game.quiz.notConfigured',
    'hollywool.engage.game.quiz.noEnergy',
    'hollywool.engage.game.quiz.limit',
    'hollywool.engage.game.quiz.tooFast',
    'hollywool.engage.game.quiz.expired',
    'hollywool.engage.game.quiz.unknownSession',
    'hollywool.engage.game.quiz.alreadyAccepted',
    'hollywool.engage.game.quiz.badJournal',
    'hollywool.engage.game.quiz.badRequest',
    'hollywool.engage.game.quiz.awardingOff',
    'hollywool.engage.game.quiz.originDenied',
    'hollywool.engage.game.quiz.error',
    'hollywool.engage.game.quiz.difficulty',
    'hollywool.engage.game.quiz.difficulty1',
    'hollywool.engage.game.quiz.difficulty2',
    'hollywool.engage.game.quiz.difficulty3',
    'hollywool.engage.game.quiz.fastAnswers',
    'hollywool.engage.game.quiz.questionsOnly',
    'hollywool.engage.game.quiz.levelTime',
    'hollywool.engage.game.quiz.levelPoints',
    'hollywool.engage.game.quiz.levelCoins',
    'hollywool.engage.game.quiz.levelNoReward',
    'hollywool.engage.game.quiz.streak',
    'hollywool.engage.game.quiz.hint',
    'hollywool.engage.game.quiz.revealCorrect',
    'hollywool.engage.game.quiz.revealTooFast',
    'hollywool.engage.game.quiz.revealLate',
    'hollywool.engage.game.quiz.openError',
    'hollywool.engage.game.quiz.answerUnsent',
    'hollywool.engage.game.quiz.timeUp',
    'hollywool.engage.game.quiz.retryQuestion',
    'hollywool.engage.game.quiz.minAnswerTime',
    'hollywool.engage.game.quiz.revealWrong',
    'hollywool.engage.game.quiz.optionCorrect',
    'hollywool.engage.game.quiz.optionWrong',
    'hollywool.engage.game.quiz.optionRemoved',
    'hollywool.engage.game.quiz.optionUnpicked',
    'hollywool.engage.game.quiz.notEnoughCoins',
    'hollywool.engage.game.quiz.topicFibers',
    'hollywool.engage.game.quiz.topicNeedles',
    'hollywool.engage.game.quiz.topicSocks',
    'hollywool.engage.game.quiz.topicCare',
    'hollywool.engage.game.quiz.topicBrands',
    'hollywool.engage.game.quiz.kbdHint',
    'hollywool.engage.game.quiz.productsTitle',
    'hollywool.engage.rating.title',
    'hollywool.engage.rating.intro',
    'hollywool.engage.rating.week',
    'hollywool.engage.rating.points',
    'hollywool.engage.rating.me',
    'hollywool.engage.rating.noPoints',
    'hollywool.engage.rating.empty',
    'hollywool.engage.rating.you',
    'hollywool.engage.rating.pageTitle',
    'hollywool.engage.rating.back',
    'hollywool.engage.wallet.title',
    'hollywool.engage.wallet.coins',
    'hollywool.engage.wallet.energy',
    'hollywool.engage.wallet.minutesToNext',
    'hollywool.engage.wallet.full',
    'hollywool.engage.wallet.buy',
    'hollywool.engage.wallet.bought',
    'hollywool.engage.wallet.notConfigured',
    'hollywool.engage.wallet.notEnoughCoins',
    'hollywool.engage.wallet.energyFull',
    'hollywool.engage.wallet.originDenied',
    'hollywool.engage.wallet.unknownResult',
    'hollywool.engage.wallet.error',
];
sort($expectedKeys);
foreach ($keysByLocale as $locale => $keys) {
    sort($keys);
    check($keys === $expectedKeys, "snippet keys for $locale must be exactly the engage keys");
}
$checks++;
foreach ($valuesByLocale as $locale => $values) {
    foreach ($values as $key => $value) {
        check(trim($value) !== '', "empty snippet value: $locale:$key");
    }
}
$checks++;

// --- G. Templates -----------------------------------------------------------------------

$viewsDir = $src . '/Resources/views';
$clubTemplate = $viewsDir . '/storefront/page/account/club/index.html.twig';
$sidebarTemplate = $viewsDir . '/storefront/page/account/sidebar.html.twig';
check(is_file($clubTemplate) && is_file($sidebarTemplate), 'club page and sidebar templates exist');
$checks++;
$sidebar = (string) file_get_contents($sidebarTemplate);
check(str_contains($sidebar, '{{ parent() }}'), 'the sidebar override keeps {{ parent() }}');
$checks++;
$script = 'bundles/hollywoolengage/hollywool-engage.js';
$withScript = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewsDir));
foreach ($iterator as $file) {
    if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $script)) {
        $withScript[] = $file->getPathname();
    }
}
check($withScript === [$clubTemplate], 'the bundle script is included only in the club page template');
$checks++;
$club = (string) file_get_contents($clubTemplate);
foreach (['engage_club_tasks', 'engage_club_calendar', 'engage_club_games'] as $block) {
    check(preg_match('/{%\s*block\s+' . $block . '\s*%}/', $club) === 1,
        "the club template declares the named block $block for later slices");
}
$checks++;
check(str_contains($sidebar, 'hw_engage_club(context)')
    && str_contains($sidebar, 'not context.customer.guest')
    && str_contains($sidebar, 'frontend.hollywool.engage.club'),
    'the menu entry gates on hw_engage_club(context), a non-guest customer and links the club route');
$checks++;

// J7: every asset('bundles/hollywoolengage/...') in the club template appears once.
preg_match_all("/asset\\('bundles\\/hollywoolengage\\/[^']+'\\)/", $club, $j7Matches);
$j7Assets = $j7Matches[0];
check($j7Assets !== [] && \count($j7Assets) === \count(array_unique($j7Assets)),
    'J7: club template includes each bundles/hollywoolengage asset once without duplicates: ' . implode(', ', $j7Assets));
$checks++;

// J8: FrameworkStubs.php has a single Psr\Log namespace block and psr/log 3 \Stringable signatures.
$j8Stubs = (string) file_get_contents(__DIR__ . '/FrameworkStubs.php');
check(substr_count($j8Stubs, 'namespace Psr\\Log') === 1,
    'J8: FrameworkStubs.php declares namespace Psr\\Log exactly once');
$j8InterfacePos = strpos($j8Stubs, 'interface LoggerInterface');
$j8NullPos = strpos($j8Stubs, 'class NullLogger');
$j8Interface = ($j8InterfacePos !== false && $j8NullPos !== false)
    ? substr($j8Stubs, $j8InterfacePos, $j8NullPos - $j8InterfacePos)
    : '';
check(substr_count($j8Interface, 'string|\\Stringable $message') === 9,
    'J8: LoggerInterface stub declares string|\\Stringable $message on all 9 psr/log 3 methods');
$checks++;

// --- H. Public hygiene ------------------------------------------------------------------

// The sample words are joined from parts at run time: this file is published with
// the plugin, so it must not carry them spelled out. That lets the scan include
// the file itself.
$forbidden = [
    'gold' . 'apple',
    'gold' . ' apple',
    '/s' . 'rv/',
    '/var' . '/lib/',
    'pass' . 'word',
    'se' . 'cret',
    'api' . '_key',
];
$ipv4 = '/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/';
$tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin, FilesystemIterator::SKIP_DOTS));
foreach ($tree as $file) {
    if (!$file->isFile()) {
        continue;
    }
    $content = (string) file_get_contents($file->getPathname());
    foreach ($forbidden as $needle) {
        check(!str_contains(strtolower($content), $needle),
            basename($file->getPathname()) . ' must not contain ' . $needle);
    }
    check(!preg_match($ipv4, $content), basename($file->getPathname()) . ' must not contain an IPv4 address');
}
$checks++;

// Core promotion readers must match the entity, including all test doubles.
foreach ([
    [$src, '->' . 'get'],
    [__DIR__, 'function ' . 'get'],
] as [$readerRoot, $readerPrefix]) {
    $readers = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($readerRoot, FilesystemIterator::SKIP_DOTS));
    foreach ($readers as $reader) {
        if (!$reader->isFile()) {
            continue;
        }
        $readerContent = (string) file_get_contents($reader->getPathname());
        if ($readerRoot === $src) {
            check(!str_contains($readerContent, 'get' . 'UseCodes('),
                basename($reader->getPathname()) . ' must use the core code reader');
        }
        foreach (['Active(', 'UseCodes(', 'UseIndividualCodes('] as $readerSuffix) {
            check(!str_contains($readerContent, $readerPrefix . $readerSuffix),
                basename($reader->getPathname()) . ' must use the core promotion readers');
        }
    }
}
$checks++;

// --- I. composer.json -------------------------------------------------------------------

$composer = json_decode((string) file_get_contents($plugin . '/composer.json'), true);
check(is_array($composer), 'composer.json parses');
$checks++;
check(($composer['name'] ?? '') === 'hollywool/engage', 'composer name is hollywool/engage');
$checks++;
check(($composer['type'] ?? '') === 'shopware-platform-plugin', 'composer type is shopware-platform-plugin');
$checks++;
check(($composer['autoload']['psr-4']['Hollywool\\Engage\\'] ?? '') === 'src/', 'psr-4 namespace Hollywool\\Engage\\ maps to src/');
$checks++;
check(($composer['extra']['shopware-plugin-class'] ?? '') === 'Hollywool\\Engage\\HollywoolEngage',
    'shopware-plugin-class points at the plugin class');
$checks++;
check(isset($composer['extra']['label']['en-GB'], $composer['extra']['label']['de-DE'],
    $composer['extra']['description']['en-GB'], $composer['extra']['description']['de-DE']),
    'label and description exist for en-GB and de-DE');
$checks++;

// --- J. Award port ----------------------------------------------------------------------

check(interface_exists(AwardPort::class), 'the AwardPort interface loads');
$checks++;
$award = new \ReflectionMethod(AwardPort::class, 'award');
$params = $award->getParameters();
check($award->getReturnType()?->getName() === 'bool'
    && array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $params)
        === ['customerId', 'actionKey', 'referenceId', 'points', 'salesChannelId', 'context', 'payload'],
    'the interface award() keeps the journal-facing signature and returns bool');
$checks++;
$port = new RefusingAwardPort();
check($port instanceof AwardPort, 'RefusingAwardPort implements AwardPort');
$checks++;
$context = new \Shopware\Core\Framework\Context();
check($port->award(str_repeat('c', 32), 'task.done', str_repeat('r', 32), 10, $channelA, $context) === false,
    'award refuses with a full argument set');
check($port->award('', '', '', 0, '', $context, ['x' => 1]) === false,
    'award refuses with empty arguments and a payload too');
$checks++;
$refusingClass = new \ReflectionClass(RefusingAwardPort::class);
check($refusingClass->getConstructor() === null
    && $refusingClass->getProperties() === [],
    'the refusing port takes no dependencies, so it cannot write anything');
$checks++;
// Code lines only: a comment may well say that the port writes nothing.
$portCode = implode("\n", array_filter(
    preg_split('/\R/', (string) file_get_contents($refusingClass->getFileName())),
    static fn (string $line): bool => !preg_match('/^\s*(\*|\/\/|\/\*|#)/', $line)
));
check(!preg_match('/connection|executeStatement|executeQuery|->insert\(|->update\(|->delete\(|->execute\(|->save\(|->persist\(|->flush\(|file_put_contents|fopen|fwrite|unlink\(/i', $portCode),
    'the refusing port names no database handle and no write call');
$checks++;
check($port->award(str_repeat('c', 32), 'wheel.spin', str_repeat('r', 32), 5, $channelA, $context) === false,
    'a second award call refuses too');
$checks++;

// --- K. Closed award slice hygiene -------------------------------------------------------

// The closed adapter file is not part of the open snapshot; the open tree keeps naming
// only the refusing port behind PointsLedger, and the plugin class never names the journal plugin.
$pluginClass = (string) file_get_contents($src . '/HollywoolEngage.php');
check(!str_contains($pluginClass, 'Loyalty'), 'the plugin class names no journal plugin');
$checks++;
$openServices = (string) file_get_contents($src . '/Resources/config/services.xml');
check(preg_match(
    '/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\PointsLedger">\s*<argument\s+key="\$inner"\s+type="service"\s+id="Hollywool\\\\Engage\\\\Award\\\\RefusingAwardPort"\s*\/>/s',
    $openServices
) === 1, 'PointsLedger in the open services.xml points $inner at RefusingAwardPort');
check(preg_match(
    '/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\BudgetCapAwardPort">\s*<argument\s+key="\$inner"\s+type="service"\s+id="Hollywool\\\\Engage\\\\Award\\\\PointsLedger"\s*\/>/s',
    $openServices
) === 1, 'BudgetCapAwardPort in the open services.xml points $inner at PointsLedger');
check(preg_match(
    '/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\DayStreakLedger">\s*<argument\s+key="\$inner"\s+type="service"\s+id="Hollywool\\\\Engage\\\\Award\\\\BudgetCapAwardPort"\s*\/>/s',
    $openServices
) === 1, 'DayStreakLedger in the open services.xml points $inner at BudgetCapAwardPort');
check(preg_match(
    '/<service\s+id="Hollywool\\\\Engage\\\\Award\\\\AwardPort"\s+alias="Hollywool\\\\Engage\\\\Award\\\\DayStreakLedger"\s*\/>/s',
    $openServices
) === 1, 'in the open services.xml the AwardPort alias leads to DayStreakLedger');
$loyaltyToken = 'Loy' . 'alty';
$loyaltyMatches = [];
$srcIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($srcIterator as $file) {
    if (!$file->isFile()) {
        continue;
    }
    $name = basename($file->getPathname());
    if ($name === 'LoyaltyAwardAdapter.php' || $name === 'services_award.xml') {
        continue;
    }
    if (str_contains((string) file_get_contents($file->getPathname()), $loyaltyToken)) {
        $loyaltyMatches[] = $file->getPathname();
    }
}
check($loyaltyMatches === [], 'open src/ files contain no capitalized Loyalty name');
$checks++;
// --- K. services.xml repository wiring ------------------------------------------------

$servicesXml = simplexml_load_file($src . '/Resources/config/services.xml');
check($servicesXml !== false, 'services.xml parses');
$checks++;
$wiringViolations = [];
foreach ($servicesXml->services->service as $wired) {
    $wiredId = (string) $wired['id'];
    if (!str_starts_with($wiredId, 'Hollywool\\Engage\\') || isset($wired['alias'])) {
        continue;
    }
    if (!class_exists($wiredId)) {
        $wiringViolations[] = "$wiredId is not a loaded class";
        continue;
    }
    $wiredConstructor = (new \ReflectionClass($wiredId))->getConstructor();
    if ($wiredConstructor === null) {
        continue;
    }
    $wiredArguments = $wired->argument ?? [];
    foreach ($wiredConstructor->getParameters() as $wiredPosition => $wiredParameter) {
        $wiredType = $wiredParameter->getType();
        $wiredIsRepository = $wiredType instanceof \ReflectionNamedType
            && !$wiredType->isBuiltin()
            && $wiredType->getName() === 'Shopware\\Core\\Framework\\DataAbstractionLayer\\EntityRepository';
        if (!$wiredIsRepository) {
            continue;
        }
        $wiredArgument = $wiredArguments[$wiredPosition] ?? null;
        $wiredBound = $wiredArgument !== null
            && (string) $wiredArgument['type'] === 'service'
            && str_ends_with((string) $wiredArgument['id'], '.repository');
        if (!$wiredBound) {
            $wiringViolations[] = "$wiredId parameter " . $wiredParameter->getName()
                . ' has no explicit .repository service argument';
        }
    }
}
check($wiringViolations === [],
    'I5/K: every plugin service binds its EntityRepository parameters explicitly: '
    . implode('; ', $wiringViolations));
$checks++;

// --- I6: config.xml field uniqueness, EngageConfig coverage, services.xml classes -------

$allFieldNames = [];
foreach ($configXml->xpath('//input-field/name') ?: [] as $fieldNameNode) {
    $allFieldNames[] = (string) $fieldNameNode;
}
check($allFieldNames !== [] && \count($allFieldNames) === \count(array_unique($allFieldNames)),
    'I6: config.xml carries no duplicate field names');
$configFieldSet = array_flip($allFieldNames);
$engageConfigSource = (string) file_get_contents($src . '/Service/EngageConfig.php');
preg_match_all("/self::PREFIX\s*\.\s*'([A-Za-z0-9_]+)'/", $engageConfigSource, $directConfigMatches);
preg_match_all("/'(tasksPoints[A-Za-z0-9_]+)'/", $engageConfigSource, $taskPointMatches);
$requiredConfigFields = array_unique(array_merge($directConfigMatches[1], $taskPointMatches[1]));
$missingConfigFields = [];
foreach ($requiredConfigFields as $requiredField) {
    if (!isset($configFieldSet[$requiredField])) {
        $missingConfigFields[] = $requiredField;
    }
}
check($missingConfigFields === [],
    'I6: every EngageConfig setting has a field in config.xml: missing ' . implode(', ', $missingConfigFields));
$missingServiceClasses = [];
foreach ($servicesXml->services->service as $svc) {
    $svcId = (string) $svc['id'];
    if (!str_starts_with($svcId, 'Hollywool\\Engage\\') || isset($svc['alias'])) {
        continue;
    }
    if (!class_exists($svcId)) {
        $missingServiceClasses[] = $svcId;
    }
}
check($missingServiceClasses === [],
    'I6: every plugin service in services.xml names an existing class: ' . implode(', ', $missingServiceClasses));
$checks++;

// --- I8: no Context::createCLI( in src/ and no forbidden word in identifiers ------------

$createCliHits = [];
$srcTree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($srcTree as $srcFile) {
    if (!$srcFile->isFile() || $srcFile->getExtension() !== 'php') {
        continue;
    }
    $srcContent = (string) file_get_contents($srcFile->getPathname());
    if (str_contains($srcContent, 'Context::createCLI(')) {
        $createCliHits[] = basename($srcFile->getPathname());
    }
}
check($createCliHits === [],
    'I8: src/ contains no Context::createCLI( call: ' . implode(', ', $createCliHits));
$checks++;

// --- D1. Service constructor wiring across services.xml and services_award.xml ----------

$d1Files = [$src . '/Resources/config/services.xml'];
$awardServicesXml = $src . '/Resources/config/services_award.xml';
if (is_file($awardServicesXml)) {
    $d1Files[] = $awardServicesXml;
}
$d1Xmls = [];
$d1Classes = [];
foreach ($d1Files as $d1File) {
    $d1Xml = simplexml_load_file($d1File);
    check($d1Xml !== false, 'D1: XML parses: ' . basename($d1File));
    if ($d1Xml === false) {
        continue;
    }
    $d1Xmls[basename($d1File)] = $d1Xml;
    foreach ($d1Xml->services->service ?? [] as $d1Service) {
        if (isset($d1Service['alias'])) {
            continue;
        }
        $d1Id = (string) $d1Service['id'];
        $d1Class = (string) ($d1Service['class'] ?? '');
        if ($d1Class === '') {
            $d1Class = $d1Id;
        }
        $d1Classes[$d1Id] = $d1Class;
    }
}
$d1Violations = [];
$d1Skipped = 0;
foreach ($d1Xmls as $d1FileName => $d1Xml) {
    foreach ($d1Xml->services->service ?? [] as $d1Service) {
        if (isset($d1Service['alias'])) {
            continue;
        }
        $d1Id = (string) $d1Service['id'];
        $d1Class = (string) ($d1Service['class'] ?? '');
        if ($d1Class === '') {
            $d1Class = $d1Id;
        }
        if (!class_exists($d1Class)) {
            if (str_starts_with($d1Class, 'Hollywool\\Engage\\') && $d1Class !== 'Hollywool\\Engage\\Award\\LoyaltyAwardAdapter') {
                $d1Violations[] = "$d1FileName $d1Id ($d1Class) is not a loaded class";
            }
            continue;
        }
        $d1Constructor = (new \ReflectionClass($d1Class))->getConstructor();
        $d1Params = $d1Constructor?->getParameters() ?? [];
        $d1Position = 0;
        foreach ($d1Service->argument ?? [] as $d1Arg) {
            if ((string) ($d1Arg['key'] ?? '') !== '') {
                continue;
            }
            $d1Index = $d1Position;
            $d1Position++;
            if ((string) ($d1Arg['type'] ?? '') !== 'service') {
                continue;
            }
            $d1ArgId = (string) ($d1Arg['id'] ?? '');
            if (!isset($d1Classes[$d1ArgId])) {
                $d1Skipped++;
                continue;
            }
            $d1ArgClass = $d1Classes[$d1ArgId];
            $d1Param = $d1Params[$d1Index] ?? null;
            if ($d1Param === null) {
                $d1Violations[] = "$d1FileName $d1Id arg #$d1Index ($d1ArgId) has no constructor parameter";
                continue;
            }
            $d1Type = $d1Param->getType();
            if (!$d1Type instanceof \ReflectionNamedType || $d1Type->isBuiltin()) {
                $d1Violations[] = "$d1FileName $d1Id parameter \${$d1Param->getName()} has no named class type for arg #$d1Index ($d1ArgId)";
                continue;
            }
            if (!is_a($d1ArgClass, $d1Type->getName(), true)) {
                $d1Violations[] = "$d1FileName $d1Id arg #$d1Index ($d1ArgId -> $d1ArgClass) does not match \${$d1Param->getName()} ({$d1Type->getName()})";
            }
        }
    }
}
check($d1Violations === [] && $d1Skipped > 0,
    "D1: positional service arguments match constructor parameter types (skipped external: $d1Skipped): "
    . implode('; ', $d1Violations));
$checks++;

// --- D2. Controller POST routes carry XmlHttpRequest => true -----------------------------

$d2Files = glob($src . '/Storefront/Controller/*Controller.php') ?: [];
check($d2Files !== [], 'D2: at least one controller exists');
$d2Violations = [];
$d2PostCount = 0;
foreach ($d2Files as $d2File) {
    require_once $d2File;
    $d2ClassName = 'Hollywool\\Engage\\Storefront\\Controller\\' . basename($d2File, '.php');
    if (!class_exists($d2ClassName)) {
        $d2Violations[] = "$d2ClassName is not loaded";
        continue;
    }
    $d2Reflection = new \ReflectionClass($d2ClassName);
    $d2ClassDefaults = [];
    foreach ($d2Reflection->getAttributes(Route::class) as $d2ClassAttr) {
        $d2ClassRoute = $d2ClassAttr->newInstance();
        $d2DefaultsPart = method_exists($d2ClassRoute, 'getDefaults') ? $d2ClassRoute->getDefaults() : $d2ClassRoute->defaults;
        $d2ClassDefaults = array_merge($d2ClassDefaults, $d2DefaultsPart);
    }
    foreach ($d2Reflection->getMethods() as $d2Method) {
        foreach ($d2Method->getAttributes(Route::class) as $d2MethodAttr) {
            $d2Route = $d2MethodAttr->newInstance();
            $d2Methods = method_exists($d2Route, 'getMethods') ? $d2Route->getMethods() : $d2Route->methods;
            $d2MethodDefaults = method_exists($d2Route, 'getDefaults') ? $d2Route->getDefaults() : $d2Route->defaults;
            $d2Defaults = array_merge($d2ClassDefaults, $d2MethodDefaults);
            if (\in_array('POST', array_map('strtoupper', $d2Methods), true)) {
                $d2PostCount++;
                if (($d2Defaults['XmlHttpRequest'] ?? null) !== true) {
                    $d2Violations[] = $d2ClassName . '::' . $d2Method->getName() . ' lacks XmlHttpRequest => true';
                }
            }
        }
    }
}
check($d2Violations === [] && $d2PostCount > 0,
    'D2: every controller POST route enables XmlHttpRequest: ' . implode('; ', $d2Violations));
$checks++;

// --- D3. Migration methods avoid MigrationStep method collisions -----------------------

$d3MigrationFiles = glob($src . '/Migration/*.php') ?: [];
check($d3MigrationFiles !== [], 'D3: at least one migration exists');
$d3ParentMethods = [
    'getCreationTimestamp',
    'update',
    'updateDestructive',
    'columnExists',
    'tableExists',
    'triggerExists',
    'indexExists',
    'schemaExists',
    'getMigrationSteps',
];
$d3ContractMethods = ['getCreationTimestamp', 'update', 'updateDestructive'];
$d3Violations = [];
foreach ($d3MigrationFiles as $d3MigrationFile) {
    require_once $d3MigrationFile;
    $d3ClassName = 'Hollywool\\Engage\\Migration\\' . basename($d3MigrationFile, '.php');
    if (!class_exists($d3ClassName)) {
        $d3Violations[] = "$d3ClassName is not loaded";
        continue;
    }
    $d3Reflection = new \ReflectionClass($d3ClassName);
    foreach ($d3Reflection->getMethods() as $d3Method) {
        if ($d3Method->getDeclaringClass()->getName() !== $d3ClassName) {
            continue;
        }
        $d3MethodName = $d3Method->getName();
        if (\in_array($d3MethodName, $d3ContractMethods, true)) {
            if (!$d3Method->isPublic()) {
                $d3Violations[] = "$d3ClassName::$d3MethodName must be public";
            }
            continue;
        }
        if (\in_array($d3MethodName, $d3ParentMethods, true) || !str_starts_with($d3MethodName, 'engage')) {
            $d3Violations[] = "$d3ClassName::$d3MethodName collides with MigrationStep or lacks engage prefix";
        }
    }
}
check($d3Violations === [],
    'D3: migration helper methods use the engage prefix and avoid MigrationStep names: ' . implode('; ', $d3Violations));
$checks++;

report($checks, "D1 external skipped: $d1Skipped");
