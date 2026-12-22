<?php declare(strict_types=1);

/**
 * Engage match three page self-test (order S8-B): page() and registry, page
 * template and deferred script order, four locale snippets, script hygiene and
 * coordinate scaling, GameController::page 200/404 guards, and hw_engage_games
 * listing, on stubs.
 *
 * P1. Match3Rules::page() returns 'match3', GameRulesRegistry::withPages()
 *     includes 'match3'.
 * P2. Template storefront/page/account/club/games/match3.html.twig exists,
 *     carries data-hw-engage-game="match3", route URLs, data-duration, all
 *     data-text-* attributes, links the shell and match3 CSS, and the seven
 *     deferred script tags in exact order: vendor PixiJS, vendor GSAP, vendor
 *     Howler, the shared shell, the match3 engine, the shared engage helper,
 *     and the match3 page script, with no Phaser anywhere.
 * P3. All 31 hollywool.engage.game.match3.* keys exist in de-DE, en-GB, fr-FR
 *     and ru-RU, non-empty, translated from en-GB, no Cyrillic in de/en/fr.
 * P4. hollywool-engage-match3.js hygiene: < 36000 bytes, no innerHTML, no
 *     external URLs, no localStorage, no Cyrillic, no string color in
 *     fillStyle(/lineStyle(, uses HwGameShell, HwMatch3 and HwEngageApi, and
 *     converts click coordinates via canvas.getBoundingClientRect() with
 *     BOARD_PX / rect.
 * P5. GameController::page for 'match3' answers 200 with noindex,nofollow when
 *     games flag is on for a logged-in customer, and 404 when flag is off,
 *     guest, or null customer.
 * P6. hw_engage_games lists match3 with its title key and pointsBest.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageMatch3PageSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Service\CalendarService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\Game\Match3Rules;
use Hollywool\Engage\Service\Game\PairsGame;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\GameSessionService;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Service\TaskCatalog;
use Hollywool\Engage\Service\TaskService;
use Hollywool\Engage\Storefront\Controller\GameController;
use Hollywool\Engage\Storefront\Twig\EngageTwigExtension;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\GenericPage;
use Shopware\Storefront\Page\GenericPageLoader;
use Shopware\Storefront\Page\MetaInformation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

ini_set('display_errors', 'stderr');
date_default_timezone_set('UTC');

require __DIR__ . '/FrameworkStubs.php';
require __DIR__ . '/CalendarStubs.php';

if (!class_exists(\Twig\Environment::class)) {
    final class Match3PageTwigEngine
    {
        public function __construct(private readonly object $loader)
        {
        }

        public function getLoader(): object
        {
            return $this->loader;
        }
    }

    class_alias(Match3PageTwigEngine::class, 'Twig\Environment');
}

$plugin = dirname(__DIR__, 2);
$src = $plugin . '/src';

foreach ([
    'Award/AwardCall.php',
    'Award/AwardPort.php',
    'Award/PromotionPrizeIssuer.php',
    'Service/CalendarPlan.php',
    'Service/CalendarOpeningRefused.php',
    'Service/CalendarService.php',
    'Service/EngageConfig.php',
    'Service/GameResult.php',
    'Service/GameRules.php',
    'Service/Game/ReadyCheck.php',
    'Service/GameRulesRegistry.php',
    'Service/Game/Match3Engine.php',
    'Service/Game/Match3Rules.php',
    'Service/Game/PairsGame.php',
    'Service/GameSessionRefused.php',
    'Service/GameSessionService.php',
    'Service/OriginGuard.php',
    'Service/PairsRules.php',
    'Service/ProfileStore.php',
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

final class Match3PageConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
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

final class Match3PagePortDouble implements AwardPort
{
    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, \Shopware\Core\Framework\Context $context, array $payload = []): bool
    {
        return true;
    }
}

final class Match3PageCustomerDouble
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

final class Match3PageChannelContextDouble extends SalesChannelContext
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

final class Match3PageRequestDouble extends Request
{
    public $headers;
    public $request;

    public function __construct(?string $origin = null)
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
        $this->request = new class {
            public function all(): array
            {
                return [];
            }
        };
    }

    public function getHost(): string
    {
        return 'shop.example';
    }
}

$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);

$makeConfig = static function (array $overrides = []) use ($channel): EngageConfig {
    $values = array_merge([
        'HollywoolEngage.config.club' => true,
        'HollywoolEngage.config.games' => true,
        'HollywoolEngage.config.awarding' => true,
        'HollywoolEngage.config.gamesMatch3DurationSeconds' => 60,
        'HollywoolEngage.config.gamesMatch3TargetUnits' => 40,
        'HollywoolEngage.config.gamesMatch3MinUnits' => 8,
        'HollywoolEngage.config.gamesMatch3PointsBest' => 50,
    ], $overrides);

    return new EngageConfig(new Match3PageConfigDouble([$channel => $values]));
};

// --- P1: page() and registry ---------------------------------------------------------

$rules = new Match3Rules();
$registry = new GameRulesRegistry([new PairsGame(), $rules]);
$withPages = array_map(static fn ($item): string => $item->type(), $registry->withPages());
check($rules->page() === 'match3', 'P1: Match3Rules::page() returns match3');
check(\in_array('match3', $withPages, true), 'P1: withPages() includes match3');
$checks++;

// --- P2: template, attributes, and deferred script order -----------------------------

$twigPath = $src . '/Resources/views/storefront/page/account/club/games/match3.html.twig';
check(is_file($twigPath), 'P2: match3.html.twig exists');
$twig = (string) file_get_contents($twigPath);
check(str_contains($twig, 'data-hw-engage-game="match3"'), 'P2: template carries data-hw-engage-game="match3"');
check(str_contains($twig, "path('frontend.hollywool.engage.games.start', {game: 'match3'})"), 'P2: template names shared start route for match3');
check(str_contains($twig, "path('frontend.hollywool.engage.games.finish', {game: 'match3'})"), 'P2: template names shared finish route for match3');
check(str_contains($twig, 'data-duration='), 'P2: template carries data-duration');
foreach ([
    'play', 'play-again', 'hud-time', 'result', 'result-points',
    'result-zero', 'capped', 'level', 'moves-left',
    'booster-hammer', 'booster-shuffle', 'booster-extra-moves',
    'sound-mute', 'sound-unmute',
    'not-configured', 'no-energy', 'limit', 'too-fast', 'expired',
    'unknown-session', 'already-accepted', 'bad-journal', 'bad-request',
    'awarding-off', 'origin-denied', 'error', 'cell-status', 'cell-selected',
    'tile1', 'tile2', 'tile3', 'tile4', 'tile5', 'tile6',
    'title', 'won', 'lost', 'checking', 'pause', 'resume', 'loading', 'progress', 'score', 'matched',
] as $attr) {
    check(str_contains($twig, 'data-text-' . $attr), "P2: template carries data-text-$attr");
}

$expectedScripts = [
    'vendor/pixi.min.js',
    'vendor/gsap.min.js',
    'vendor/howler.core.min.js',
    'hollywool-engage-shell.js',
    'hollywool-engage-match3-engine.js',
    'hollywool-engage-api.js',
    'hollywool-engage-match3.js',
];
$scriptPositions = [];
foreach ($expectedScripts as $scriptName) {
    $pos = strpos($twig, $scriptName);
    check($pos !== false, "P2: template includes $scriptName");
    $scriptPositions[] = $pos === false ? -1 : $pos;
    $deferred = false;
    foreach (preg_split('/\r?\n/', $twig) as $line) {
        if (str_contains($line, '<script') && str_contains($line, $scriptName) && str_contains($line, 'defer')) {
            $deferred = true;
        }
    }
    check($deferred, "P2: $scriptName loads with defer");
}
$sortedPositions = $scriptPositions;
sort($sortedPositions);
check($scriptPositions === $sortedPositions && !in_array(-1, $scriptPositions, true), 'P2: scripts appear in exact order');
check(!str_contains($twig, 'phaser.min.js'), 'P2: template carries no phaser.min.js');
check(str_contains($twig, 'hollywool-engage-shell.css'), 'P2: template links the shared shell CSS');
check(str_contains($twig, 'hollywool-engage-match3.css'), 'P2: template links match3 CSS');
$checks++;

// --- P3: snippets across four locales ------------------------------------------------

$expectedKeys = [
    'title', 'intro', 'play', 'playAgain', 'hudTime', 'result',
    'resultPoints', 'resultZero', 'notConfigured', 'limit', 'tooFast', 'expired',
    'unknownSession', 'alreadyAccepted', 'badJournal', 'badRequest', 'awardingOff',
    'originDenied', 'error', 'boardLabel', 'cellStatus', 'cellSelected',
    'capped', 'level', 'movesLeft',
    'boosterHammer', 'boosterShuffle', 'boosterExtraMoves',
    'soundMute', 'soundUnmute',
    'tile1', 'tile2', 'tile3', 'tile4', 'tile5', 'tile6',
    'won', 'lost', 'checking', 'retry', 'pause', 'resume', 'goal', 'loading', 'progress', 'score', 'matched',
];
$enValues = [];
$byLocale = [];
foreach (['en-GB', 'de-DE', 'fr-FR', 'ru-RU'] as $locale) {
    $data = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $locale . '.json'), true);
    $group = is_array($data) ? ($data['hollywool']['engage']['game']['match3'] ?? null) : null;
    check(is_array($group), "P3: hollywool.engage.game.match3 exists in $locale");
    $byLocale[$locale] = is_array($group) ? $group : [];
    foreach ($expectedKeys as $key) {
        $val = $byLocale[$locale][$key] ?? null;
        check(is_string($val) && trim($val) !== '', "P3: $locale carries non-empty match3.$key");
    }
    check(substr_count((string) ($byLocale[$locale]['result'] ?? ''), '%d') === 3, "P3: $locale match3.result has three %d placeholders");
    check(substr_count((string) ($byLocale[$locale]['resultPoints'] ?? ''), '%d') === 1, "P3: $locale match3.resultPoints has one %d placeholder");
    if ($locale === 'en-GB') {
        $enValues = $byLocale[$locale];
    } else {
        foreach ($expectedKeys as $key) {
            check(($byLocale[$locale][$key] ?? '') !== ($enValues[$key] ?? ''), "P3: $locale match3.$key differs from en-GB");
        }
    }
    if ($locale !== 'ru-RU') {
        foreach ($byLocale[$locale] as $key => $val) {
            check(preg_match('/[\x{0410}-\x{044F}\x{0401}\x{0451}]/u', (string) $val) !== 1, "P3: $locale match3.$key carries no Cyrillic");
        }
    }
}
$checks++;

// --- P4: script hygiene and coordinate scaling ---------------------------------------

$jsPath = $src . '/Resources/public/hollywool-engage-match3.js';
$cssPath = $src . '/Resources/public/hollywool-engage-match3.css';
check(is_file($jsPath) && is_file($cssPath), 'P4: match3 JS and CSS files exist');
$js = (string) file_get_contents($jsPath);
check(filesize($jsPath) < 42000, 'P4: match3 JS with workshop screens and animation stays under 42000 bytes');
check(!str_contains($js, 'innerHTML'), 'P4: match3 JS never touches innerHTML');
check(!str_contains($js, 'http://') && !str_contains($js, 'https://'), 'P4: match3 JS has no external URLs');
check(!str_contains($js, 'localStorage'), 'P4: match3 JS never touches localStorage');
check(preg_match('/[\x{0410}-\x{044F}\x{0401}\x{0451}]/u', $js) !== 1, 'P4: match3 JS carries no Cyrillic');
check(preg_match('/\b(?:fill|fillStyle|lineStyle)\s*\(\s*[\'"]/', $js) !== 1, 'P4: fill, fillStyle and lineStyle never receive a string color');
check(
    str_contains($js, 'window.HwGameShell') && str_contains($js, 'window.HwMatch3') && str_contains($js, 'window.HwEngageApi'),
    'P4: match3 JS uses HwGameShell, HwMatch3 and HwEngageApi',
);
check(
    str_contains($js, 'canvas.getBoundingClientRect()')
    && str_contains($js, 'BOARD_PX / rect.width')
    && str_contains($js, 'BOARD_PX / rect.height'),
    'P4: pointer mapping scales click coordinates through canvas.getBoundingClientRect()',
);
$checks++;

// --- P5: page controller 200 and 404 guards ------------------------------------------

$viewsRoot = $src . '/Resources/views/';
$twigLoader = new class($viewsRoot) {
    public function __construct(private readonly string $viewsRoot)
    {
    }

    public function exists(string $name): bool
    {
        if (!str_starts_with($name, '@HollywoolEngage/')) {
            return false;
        }
        $rel = substr($name, strlen('@HollywoolEngage/'));

        return is_file($this->viewsRoot . $rel);
    }
};
$twigEnv = new \Twig\Environment($twigLoader);

$makeController = static function (EngageConfig $cfg) use ($registry, $twigEnv): GameController {
    $conn = new \Doctrine\DBAL\Connection();
    $profiles = new ProfileStore($conn);
    $service = new GameSessionService($cfg, $profiles, new Match3PagePortDouble(), $conn, $registry);
    $page = new GenericPage();
    $page->metaInformation = new MetaInformation();

    return new GameController($cfg, $service, new OriginGuard(), $registry, new GenericPageLoader($page), $profiles, $twigEnv);
};

$ctrlOn = $makeController($makeConfig());
$memberCtx = new Match3PageChannelContextDouble($channel, new Match3PageCustomerDouble($customer, false));
$response200 = $ctrlOn->page(new Match3PageRequestDouble(), $memberCtx, 'match3');
check($response200->status === 200, 'P5: match3 page answers 200 when games flag is on for member');
check(($ctrlOn->rendered[0]['template'] ?? '') === '@HollywoolEngage/storefront/page/account/club/games/match3.html.twig', 'P5: match3 page renders the match3 template');
check(($ctrlOn->rendered[0]['parameters']['page']->getMetaInformation()?->robots ?? '') === 'noindex,nofollow', 'P5: match3 page sets noindex,nofollow');

$ctrlOff = $makeController($makeConfig(['HollywoolEngage.config.games' => false]));
$off404 = false;
try {
    $ctrlOff->page(new Match3PageRequestDouble(), $memberCtx, 'match3');
} catch (NotFoundHttpException) {
    $off404 = true;
}
check($off404, 'P5: match3 page answers 404 when games flag is off');

$guest404 = false;
try {
    $ctrlOn->page(new Match3PageRequestDouble(), new Match3PageChannelContextDouble($channel, new Match3PageCustomerDouble($customer, true)), 'match3');
} catch (NotFoundHttpException) {
    $guest404 = true;
}
check($guest404, 'P5: match3 page answers 404 for guest');

$null404 = false;
try {
    $ctrlOn->page(new Match3PageRequestDouble(), new Match3PageChannelContextDouble($channel, null), 'match3');
} catch (NotFoundHttpException) {
    $null404 = true;
}
check($null404, 'P5: match3 page answers 404 for null customer');
$checks++;

// --- M19: unknown start and finish routes --------------------------------------------

$m19Start404 = false;
try {
    $ctrlOn->start(new Match3PageRequestDouble('https://shop.example'), $memberCtx, 'unknown');
} catch (NotFoundHttpException) {
    $m19Start404 = true;
}
check($m19Start404, 'M19: unknown start answers 404');

$m19Finish404 = false;
try {
    $ctrlOn->finish(new Match3PageRequestDouble('https://shop.example'), $memberCtx, 'unknown');
} catch (NotFoundHttpException) {
    $m19Finish404 = true;
}
check($m19Finish404, 'M19: unknown finish answers 404');
$checks++;

// --- P6: hw_engage_games lists match3 ------------------------------------------------

$cfgOn = $makeConfig();
$conn = new \Doctrine\DBAL\Connection();
$port = new Match3PagePortDouble();
$ext = new EngageTwigExtension(
    $cfgOn,
    new CalendarService(
        $cfgOn,
        $port,
        $conn,
        new \Hollywool\Engage\Award\PromotionPrizeIssuer(new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository()),
    ),
    new TaskService(
        $cfgOn,
        new TaskCatalog($cfgOn),
        new ProfileStore($conn),
        $port,
        $conn,
        new class implements \Symfony\Contracts\Translation\TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }
        },
    ),
    null,
    $registry,
);
$funcs = [];
foreach ($ext->getFunctions() as $fn) {
    $funcs[$fn->name] = $fn->callable;
}
$gamesState = ($funcs['hw_engage_games'])($memberCtx);
$match3Item = null;
foreach ($gamesState['list'] ?? [] as $item) {
    if (($item['type'] ?? null) === 'match3') {
        $match3Item = $item;
    }
}
check(($gamesState['enabled'] ?? null) === true, 'P6: hw_engage_games enabled is true for member');
check($match3Item === ['type' => 'match3', 'title' => 'hollywool.engage.game.match3.title', 'pointsBest' => 50], 'P6: hw_engage_games lists match3 with title key and pointsBest');
$checks++;

report($checks);
