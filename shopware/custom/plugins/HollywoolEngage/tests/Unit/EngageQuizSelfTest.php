<?php declare(strict_types=1);

/**
 * Engage quiz game self-test (orders S10, S10-A2, S10-A3, S10-A4 and S10-A5):
 * Q1 through Q18 and Q21 through Q31 covering QuizRules numbers/deal/judge/journal,
 * answer clock without total party duration cap, real-time timeout journal and
 * answer-only step bounds, locale matching, bounded random substitute, bank size
 * and duplicate ids, whole-number scoring, DealFilter and locale flow, deal-time
 * numbers and legacy fallback, JS timer bar and accessible countdown, client
 * resend and alreadyAccepted handling, controller 404 on unknown game, shared API
 * origin text, Twig extension registration, session TTL with durationMs allowance
 * and button touch target height.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageQuizSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\PromotionPrizeIssuer;
use Hollywool\Engage\Service\CalendarService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\Game\DealFilter;
use Hollywool\Engage\Service\Game\PairsGame;
use Hollywool\Engage\Service\Game\QuizRules;
use Hollywool\Engage\Service\GameResult;
use Hollywool\Engage\Service\GameRules;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\GameSessionService;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Service\TaskCatalog;
use Hollywool\Engage\Service\TaskService;
use Hollywool\Engage\Storefront\Controller\GameController;
use Hollywool\Engage\Storefront\Twig\EngageTwigExtension;
use Shopware\Core\System\SalesChannel\Context\LanguageInfo;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

ini_set('display_errors', 'stderr');
date_default_timezone_set('UTC');

require __DIR__ . '/FrameworkStubs.php';
require __DIR__ . '/CalendarStubs.php';

if (!class_exists(\Twig\Environment::class)) {
    final class QuizTwigEngine
    {
        public function __construct(private readonly object $loader)
        {
        }

        public function getLoader(): object
        {
            return $this->loader;
        }
    }

    class_alias(QuizTwigEngine::class, 'Twig\Environment');
}

final class QuizExistsLoader
{
    public function __construct(private readonly array $names = [])
    {
    }

    public function exists(string $name): bool
    {
        return \in_array($name, $this->names, true);
    }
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
    'Service/Game/DealFilter.php',
    'Service/Game/DealHints.php',
    'Service/Game/DealReveal.php',
    'Service/QuizProductSuggester.php',
    'Service/Game/PairsGame.php',
    'Service/Game/QuizRules.php',
    'Service/GameSessionRefused.php',
    'Service/GameSessionService.php',
    'Service/OriginGuard.php',
    'Service/PairsRules.php',
    'Service/ProfileStore.php',
    'Service/StreakService.php',
    'Service/TaskCatalog.php',
    'Service/TaskClaimRefused.php',
    'Service/TaskService.php',
    'Storefront/Controller/GameController.php',
    'Storefront/Controller/QuizController.php',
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

final class QuizConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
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

final class QuizPortDouble implements AwardPort
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, \Shopware\Core\Framework\Context $context, array $payload = []): bool
    {
        $this->calls[] = [
            'customer' => $customerId,
            'action' => $actionKey,
            'reference' => $referenceId,
            'points' => $points,
            'channel' => $salesChannelId,
            'payload' => $payload,
        ];

        return true;
    }
}

final class QuizConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];

    /** Simulated coin balance of the only test customer. */
    public int $coinBalance = 0;
    public int $profileLocks = 0;
    public bool $pauseCoinRead = false;
    public bool $failDealWrite = false;
    private ?\Fiber $walletOwner = null;

    /** @var array<string, int> coin journal reference to delta */
    public array $coinEntries = [];

    public function __construct()
    {
    }

    public function transactional(\Closure $closure): mixed
    {
        $backup = [$this->rows, $this->coinEntries, $this->coinBalance];
        try {
            return $closure($this);
        } catch (\Throwable $error) {
            [$this->rows, $this->coinEntries, $this->coinBalance] = $backup;
            throw $error;
        } finally {
            if ($this->walletOwner === \Fiber::getCurrent()) {
                $this->walletOwner = null;
            }
        }
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        if (str_starts_with($sql, 'INSERT INTO `engage_game_session`')) {
            $hash = (string) $params['h'];
            $this->rows[$hash] = [
                'id' => (string) $params['id'],
                'customer_id' => (string) $params['c'],
                'sales_channel_id' => (string) $params['s'],
                'game_type' => (string) $params['g'],
                'deal' => (string) $params['deal'],
                'started_at' => (string) $params['started'],
                'expires_at' => (string) $params['expires'],
                'accepted_at' => null,
                'result_points' => 0,
                'result_moves' => 0,
            ];

            return 1;
        }
        if (str_starts_with($sql, 'INSERT') && str_contains($sql, '`engage_coin`')) {
            // INSERT IGNORE semantics: the unique (customer, reason, reference)
            // key of the coin journal turns a repeated entry into zero rows.
            $reference = (string) $params['ref'];
            if (isset($this->coinEntries[$reference])) {
                return 0;
            }
            $this->coinEntries[$reference] = (int) $params['d'];
            $this->coinBalance += (int) $params['d'];

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE `engage_game_session`') && str_contains($sql, '`deal` = :deal')) {
            if ($this->failDealWrite) {
                return 0;
            }
            foreach ($this->rows as $hash => $candidate) {
                if ($candidate['id'] !== (string) $params['id'] || $candidate['accepted_at'] !== null) {
                    continue;
                }
                $this->rows[$hash]['deal'] = (string) $params['deal'];

                return 1;
            }

            return 0;
        }
        if (str_starts_with($sql, 'UPDATE `engage_game_session`')) {
            foreach ($this->rows as $hash => $candidate) {
                if ($candidate['id'] !== (string) $params['id']) {
                    continue;
                }
                if ($candidate['accepted_at'] !== null && str_contains($sql, '`accepted_at` IS NULL')) {
                    return 0;
                }
                $this->rows[$hash]['accepted_at'] = (string) $params['n'];
                $this->rows[$hash]['result_points'] = (int) $params['p'];
                $this->rows[$hash]['result_moves'] = (int) $params['m'];
                if (\array_key_exists('coins', $params)) {
                    $this->rows[$hash]['coins'] = (int) $params['coins'];
                }

                return 1;
            }

            return 0;
        }

        return 1;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM `engage_profile`')) {
            if (str_contains($query, 'FOR UPDATE')) {
                while ($this->walletOwner !== null && $this->walletOwner !== \Fiber::getCurrent()) {
                    \Fiber::suspend('wallet locked');
                }
                $this->walletOwner = \Fiber::getCurrent();
                ++$this->profileLocks;
            }
            return ['customer_id' => (string) ($params['c'] ?? '')];
        }
        if (str_contains($query, 'FROM `engage_game_session`')) {
            $row = $this->rows[(string) ($params['h'] ?? '')] ?? false;
            if ($row !== false && str_contains($query, '`customer_id` = :c')
                && (string) ($row['customer_id'] ?? '') !== (string) ($params['c'] ?? '')) {
                return false;
            }

            return $row;
        }

        return false;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'COALESCE(SUM(`delta`)')) {
            $balance = (string) $this->coinBalance;
            if ($this->pauseCoinRead) {
                $this->pauseCoinRead = false;
                \Fiber::suspend('balance read');
            }

            return $balance;
        }
        if (str_contains($query, 'COUNT(*)')) {
            return '0';
        }

        return false;
    }
}

final class QuizCustomerDouble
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

final class QuizChannelContextDouble extends SalesChannelContext
{
    public function __construct(string $salesChannelId, ?object $customer = null, private readonly ?string $localeCode = null)
    {
        parent::__construct($salesChannelId, $customer);
    }

    public function getContext(): \Shopware\Core\Framework\Context
    {
        return new \Shopware\Core\Framework\Context();
    }

    public function getLanguageInfo(): LanguageInfo
    {
        return new LanguageInfo('Test', $this->localeCode ?? 'en-GB');
    }

    public string $languageId = 'en';
    public string $currencyId = 'chf';
    public array $ruleIds = ['retail'];

    public function getLanguageIdChain(): array { return [$this->languageId]; }
    public function getCurrencyId(): string { return $this->currencyId; }
    public function getRuleIds(): array { return $this->ruleIds; }
    public function getTaxState(): string { return 'gross'; }
    public function getShippingLocation(): object
    {
        return new class {
            public function getCountry(): object { return new class { public function getId(): string { return 'CH'; } }; }
            public function getState(): ?object { return null; }
            public function getAddress(): ?object { return null; }
        };
    }

    public function getItemRounding(): object
    {
        return new class {
            public function getDecimals(): int { return 2; }
            public function getInterval(): float { return 0.01; }
            public function roundForNet(): bool { return true; }
        };
    }

    public function getCurrency(): object
    {
        return new class {
            public function getIsoCode(): string { return 'CHF'; }
        };
    }
}

final class QuizRequestDouble extends \Symfony\Component\HttpFoundation\Request
{
    public array $query = [];
    public $headers;
    public $request;

    public function __construct(private readonly string $host, private readonly ?string $origin, array $post = [])
    {
        $this->request = new class($post) {
            public function __construct(private readonly array $values)
            {
            }

            public function all(): array
            {
                return $this->values;
            }

            public function get(string $key): mixed
            {
                return $this->values[$key] ?? null;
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

final class QuizProductRepositoryDouble extends \Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository
{
    /** @var list<object> */
    public array $products = [];

    public ?\Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $lastCriteria = null;
    public int $calls = 0;

    public function search(\Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $criteria, SalesChannelContext $context): \Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult
    {
        $this->lastCriteria = $criteria;
        ++$this->calls;

        $matches = array_filter($this->products, static function (QuizProductDouble $product) use ($criteria): bool {
            foreach ($criteria->filters as $filter) {
                if ($filter instanceof \Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter) {
                    foreach ($filter->queries as $match) {
                        if ($match->field === 'product.name' && mb_stripos($product->getName(), $match->value) !== false) {
                            return true;
                        }
                    }

                    return false;
                }
            }

            return true;
        });

        return new \Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult(array_slice($matches, $criteria->offset, $criteria->limit));
    }
}

final class QuizMediaDouble extends \Shopware\Core\Content\Media\MediaEntity
{
    public function __construct(string $url, private readonly array $widths = [800, 80, 160, 240])
    {
        parent::__construct($url);
    }

    public function getThumbnails(): array
    {
        return array_map(static fn (int $width) => new class($width) {
            public function __construct(private readonly int $width) {}
            public function getWidth(): int { return $this->width; }
            public function getUrl(): string { return "/thumb/$this->width.jpg"; }
        }, $this->widths);
    }
}

final class QuizProductDouble extends \Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity
{
    public ?string $group = null;
    public ?string $parent = null;
    public float $basePrice = 10.50;

    public function getDisplayGroup(): ?string { return $this->group; }
    public function getParentId(): ?string { return $this->parent; }

    public function getCalculatedPrices(): array
    {
        return $this->getCover() === null
            ? []
            : [new QuizPriceDouble(9.95, 4), new QuizPriceDouble(8.95, 10), new QuizPriceDouble(7.95, 20)];
    }

    public function getCalculatedPrice(): QuizPriceDouble
    {
        return new QuizPriceDouble($this->basePrice, 1);
    }

    public function getMinPurchase(): int
    {
        return 5;
    }
}

final class QuizCacheDouble implements \Symfony\Contracts\Cache\CacheInterface
{
    private array $items = [];

    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        return $this->items[$key] ??= $callback(new class {
            public function expiresAfter(int $seconds): void {}
        });
    }

    public function delete(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }
}

final class QuizPriceDouble
{
    public function __construct(private readonly float $unitPrice, private readonly int $quantity) {}

    public function getUnitPrice(): float { return $this->unitPrice; }

    public function getQuantity(): int { return $this->quantity; }
}

final class QuizServiceSpy extends GameSessionService
{
    /** @var list<array<string, mixed>> */
    public array $startCalls = [];
    /** @var list<array<string, mixed>> */
    public array $finishCalls = [];

    public function __construct(?string $quizDir = null)
    {
        parent::__construct(
            new EngageConfig(new QuizConfigDouble()),
            new ProfileStore(new QuizConnectionDouble()),
            new QuizPortDouble(),
            new QuizConnectionDouble(),
            new GameRulesRegistry([new QuizRules($quizDir)]),
        );
    }

    public function start(string $customerId, string $salesChannelId, string $gameType, \DateTimeImmutable $now, ?string $locale = null, array $options = []): array
    {
        $this->startCalls[] = ['game' => $gameType, 'locale' => $locale];

        return ['ok' => true, 'token' => str_repeat('a', 64), 'game' => $gameType, 'deal' => [], 'minSeconds' => 5, 'expiresInSeconds' => 300];
    }

    public function finish(string $customerId, string $gameType, string $token, string $journal, string $salesChannelId, \Shopware\Core\Framework\Context $context, \DateTimeImmutable $now, ?string $locale = null): array
    {
        $this->finishCalls[] = ['game' => $gameType, 'locale' => $locale];

        return ['ok' => true, 'game' => $gameType, 'points' => 0, 'moves' => 0, 'seconds' => 6, 'stats' => [], 'repeat' => false];
    }
}

final class LocaleSpyRule implements GameRules
{
    /** @var list<array<string, mixed>> */
    public array $dealNumbers = [];
    /** @var list<array<string, mixed>> */
    public array $judgeNumbers = [];

    public function type(): string { return 'spy'; }
    public function page(): ?string { return null; }
    public function defaults(): array { return []; }
    public function numbers(EngageConfig $config, ?string $salesChannelId): array { return ['pointsBest' => 10, 'minSeconds' => 0]; }
    public function deal(array $numbers, \Closure $random): array { $this->dealNumbers[] = $numbers; return ['x' => 1]; }
    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult { $this->judgeNumbers[] = $numbers; return new GameResult(0, 0, []); }
}

// --- Helpers -------------------------------------------------------------------------

$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);
$hasRealQuizBank = is_file($src . '/Resources/quiz/en-GB.json');
if ($hasRealQuizBank) {
    $quizDir = $src . '/Resources/quiz';
} else {
    // Public snapshot excludes src/Resources/quiz; build a temporary synthetic bank under sys_get_temp_dir().
    $openQuizDir = sys_get_temp_dir() . '/hw-engage-quiz-open-' . bin2hex(random_bytes(6));
    mkdir($openQuizDir, 0777, true);
    register_shutdown_function(static function () use ($openQuizDir): void {
        foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $synLocale) {
            @unlink($openQuizDir . '/' . $synLocale . '.json');
        }
        @rmdir($openQuizDir);
    });
    foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $synLocale) {
        $synItems = [];
        for ($i = 1; $i <= 45; $i++) {
            $synItems[] = [
                'id' => sprintf('q%02d', $i),
                'q' => sprintf('%s question %d?', $synLocale, $i),
                'a' => [
                    sprintf('%s ok %d', $synLocale, $i),
                    sprintf('%s b %d', $synLocale, $i),
                    sprintf('%s c %d', $synLocale, $i),
                    sprintf('%s d %d', $synLocale, $i),
                ],
                'topic' => QuizRules::TOPICS[($i - 1) % 5],
                'level' => 1 + intdiv($i - 1, 15),
                'tip' => sprintf('%s tip %d', $synLocale, $i),
            ];
        }
        file_put_contents($openQuizDir . '/' . $synLocale . '.json', json_encode($synItems));
    }
    $quizDir = $openQuizDir;
}
$quiz = new QuizRules($quizDir);

$flags = static function (array $overrides = []) use ($channel): EngageConfig {
    $values = array_merge([
        'HollywoolEngage.config.club' => true,
        'HollywoolEngage.config.games' => true,
        'HollywoolEngage.config.awarding' => true,
        'HollywoolEngage.config.gamesSessionTtlSeconds' => 300,
        'HollywoolEngage.config.gamesSessionsPerHour' => 10,
        'HollywoolEngage.config.gamesSessionsPerDay' => 10,
        'HollywoolEngage.config.gamesQuizQuestionCount' => 8,
        'HollywoolEngage.config.gamesQuizQuestionMs' => 15000,
        'HollywoolEngage.config.gamesQuizMinAnswerMs' => 2000,
        'HollywoolEngage.config.gamesQuizFastMs' => 5000,
        'HollywoolEngage.config.gamesQuizTargetUnits' => 16,
        'HollywoolEngage.config.gamesQuizMinUnits' => 4,
        'HollywoolEngage.config.gamesQuizPointsBest' => 80,
    ], $overrides);

    return new EngageConfig(new QuizConfigDouble([$channel => $values]));
};

$hasKeyRecursive = static function (mixed $node, string $needle) use (&$hasKeyRecursive): bool {
    if (!\is_array($node)) {
        return false;
    }
    foreach ($node as $key => $value) {
        if ($key === $needle || $hasKeyRecursive($value, $needle)) {
            return true;
        }
    }

    return false;
};

$utc = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

// --- Q1: numbers() clamps ------------------------------------------------------------

$q1low = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionCount' => 1,
    'HollywoolEngage.config.gamesQuizQuestionMs' => 100,
    'HollywoolEngage.config.gamesQuizMinAnswerMs' => 50,
    'HollywoolEngage.config.gamesQuizFastMs' => 100,
    'HollywoolEngage.config.gamesQuizTargetUnits' => 0,
    'HollywoolEngage.config.gamesQuizMinUnits' => -3,
    'HollywoolEngage.config.gamesQuizPointsBest' => -15,
]), $channel);
check($q1low === [
    'questionCount' => 3,
    'questionMs' => 5000,
    'minAnswerMs' => 500,
    'fastMs' => 500,
    'targetUnits' => 1,
    'minUnits' => 0,
    'pointsBest' => 0,
    'hintCoins' => 0,
    'minSeconds' => 5,
], 'Q1: lower limits are clamped and minSeconds is 5');

$q1high = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionCount' => 99,
    'HollywoolEngage.config.gamesQuizQuestionMs' => 90000,
    'HollywoolEngage.config.gamesQuizMinAnswerMs' => 99000,
    'HollywoolEngage.config.gamesQuizFastMs' => 99000,
    'HollywoolEngage.config.gamesQuizTargetUnits' => 250,
    'HollywoolEngage.config.gamesQuizMinUnits' => 250,
    'HollywoolEngage.config.gamesQuizPointsBest' => 120,
    'HollywoolEngage.config.gamesQuizHintCoins' => 250,
]), $channel);
check($q1high === [
    'questionCount' => 30,
    'questionMs' => 60000,
    'minAnswerMs' => 59500,
    'fastMs' => 60000,
    'targetUnits' => 100,
    'minUnits' => 100,
    'pointsBest' => 120,
    'hintCoins' => 250,
    'minSeconds' => 5,
], 'Q1: upper limits are clamped');

$q1cross = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionMs' => 10000,
    'HollywoolEngage.config.gamesQuizMinAnswerMs' => 12000,
    'HollywoolEngage.config.gamesQuizFastMs' => 1000,
    'HollywoolEngage.config.gamesQuizTargetUnits' => 10,
    'HollywoolEngage.config.gamesQuizMinUnits' => 20,
]), $channel);
check($q1cross['minAnswerMs'] === 9500, 'Q1: MinAnswerMs above QuestionMs minus 500 clamps to QuestionMs minus 500');
check($q1cross['fastMs'] === 9500, 'Q1: FastMs below clamped MinAnswerMs clamps to MinAnswerMs');
check($q1cross['minUnits'] === 10, 'Q1: MinUnits above TargetUnits clamps to TargetUnits');
$q1coins = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizHintCoins' => -4,
]), $channel);
check($q1coins['hintCoins'] === 0, 'Q1: HintCoins below clamps to 0');
$q1coinsHigh = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizHintCoins' => 99999,
]), $channel);
check($q1coinsHigh['hintCoins'] === 10000, 'Q1: HintCoins above clamps to 10000');

$q1fastCross = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionMs' => 15000,
    'HollywoolEngage.config.gamesQuizMinAnswerMs' => 3000,
    'HollywoolEngage.config.gamesQuizFastMs' => 1000,
]), $channel);
check($q1fastCross['fastMs'] === 3000, 'Q1: FastMs below MinAnswerMs clamps to MinAnswerMs');
$checks++;

// --- Q2: deal() and publicDeal() -----------------------------------------------------

$enBank = json_decode((string) file_get_contents($quizDir . '/en-GB.json'), true);
$enById = [];
foreach ($enBank as $entry) {
    $enById[$entry['id']] = $entry;
}
$q2numbers = $quiz->numbers($flags(), $channel) + ['locale' => 'en-GB'];
$minPick = static fn (int $min, int $max): int => $min;
$maxPick = static fn (int $min, int $max): int => $max;

$q2dealA = $quiz->deal($q2numbers, $minPick);
$q2dealB = $quiz->deal($q2numbers, $minPick);
check($q2dealA === $q2dealB, 'Q2: identical random substitute yields identical deal');
check(($q2dealA['durationMs'] ?? null) === 8 * 15000 + 15000 && ($q2dealA['questionMs'] ?? null) === 15000, 'Q2: deal carries durationMs with one questionMs allowance and questionMs');
$q2questions = $q2dealA['questions'] ?? [];
check(\count($q2questions) === 8, 'Q2: deal carries QuestionCount questions');
$q2ids = array_map(static fn (array $q): string => (string) $q['id'], $q2questions);
check(\count(array_unique($q2ids)) === 8, 'Q2: questions have no duplicates');
$q2maxDeal = $quiz->deal($q2numbers, $maxPick);
$q2maxIds = array_map(static fn (array $q): string => (string) $q['id'], $q2maxDeal['questions']);
check(\count(array_unique($q2maxIds)) === 8, 'Q2: max substitute also draws distinct questions');
$q2realDeal = $quiz->deal($q2numbers, static fn (int $min, int $max): int => random_int($min, $max));
$q2realIds = array_map(static fn (array $q): string => (string) $q['id'], $q2realDeal['questions']);
check(\count(array_unique($q2realIds)) === 8, 'Q2: real random draws 8 distinct questions');

$q2optionsOk = true;
foreach ($q2realDeal['questions'] as $question) {
    $opts = $question['options'] ?? [];
    $c = $question['correct'] ?? -1;
    $id = (string) ($question['id'] ?? '');
    if (\count($opts) !== 4 || \count(array_unique($opts)) !== 4 || !\is_int($c) || $c < 0 || $c > 3) {
        $q2optionsOk = false;
        break;
    }
    if (($opts[$c] ?? '') !== ($enById[$id]['a'][0] ?? null)) {
        $q2optionsOk = false;
        break;
    }
}
check($q2optionsOk, 'Q2: each question has four unique options and correct points to the true answer of that id');

$q2public = $quiz->publicDeal($q2dealA);
check(!$hasKeyRecursive($q2public, 'correct'), 'Q2: publicDeal strips the correct key');
check(\count($q2public['questions'] ?? []) === 8 && ($q2public['questions'][0]['q'] ?? '') === $q2dealA['questions'][0]['q'], 'Q2: publicDeal keeps the questions');

$q2fallback = $quiz->deal($quiz->numbers($flags(), $channel) + ['locale' => 'es-ES'], $minPick);
check($q2fallback === $q2dealA, 'Q2: missing locale file falls back to en-GB');
$q2de = $quiz->deal($quiz->numbers($flags(), $channel) + ['locale' => 'de-DE'], $minPick);
check($q2de['questions'][0]['q'] !== $q2dealA['questions'][0]['q'], 'Q2: existing locale file uses its own translations');
$checks++;

// --- Q3: question files --------------------------------------------------------------

$q3ok = true;
foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $locale) {
    $path = $quizDir . '/' . $locale . '.json';
    if (!is_file($path)) {
        $q3ok = false;
        continue;
    }
    $parsed = json_decode((string) file_get_contents($path), true);
    if (!\is_array($parsed) || \count($parsed) !== 45) {
        $q3ok = false;
        continue;
    }
    $cells = [];
    foreach ($parsed as $item) {
        if (!\is_array($item) || !\in_array($item['topic'] ?? null, QuizRules::TOPICS, true)
            || !\is_int($item['level'] ?? null) || $item['level'] < 1 || $item['level'] > 3
            || !\is_string($item['tip'] ?? null) || trim($item['tip']) === '') {
            $q3ok = false;
            continue;
        }
        $cells[$item['topic'] . ':' . $item['level']] = true;
    }
    if (\count($cells) !== 15) {
        $q3ok = false;
    }
}
check($q3ok, 'Q3: four locale quiz files exist, parse and carry 45 questions over 15 topic x difficulty cells with tips');
$checks++;

// --- Q4: judge() scoring -------------------------------------------------------------

$fixedQuestions = [];
for ($i = 0; $i < 8; $i++) {
    $fixedQuestions[] = [
        'id' => 'q0' . ($i + 1),
        'q' => 'Question ' . $i,
        'options' => ['a', 'b', 'c', 'd'],
        'correct' => $i % 4,
    ];
}
$fixedDeal = ['durationMs' => 120000, 'questionMs' => 15000, 'questions' => $fixedQuestions];
$q4nums = $quiz->numbers($flags(['HollywoolEngage.config.gamesQuizPointsBest' => 100]), $channel);

$fastJournal = [];
$t = 0;
for ($i = 0; $i < 8; $i++) {
    $t += 3000;
    $fastJournal[] = [$i % 4, $t];
}
$q4fast = $quiz->judge($fixedDeal, $fastJournal, $t, $q4nums);
check($q4fast !== null && $q4fast->points === 100 && $q4fast->moves === 8
    && $q4fast->stats === ['answered' => 8, 'correct' => 8, 'fast' => 8, 'units' => 16, 'streak' => 8],
    'Q4: all fast correct answers reach TargetUnits and PointsBest');

$slowJournal = [];
$t = 0;
for ($i = 0; $i < 8; $i++) {
    $t += 6000;
    $slowJournal[] = [$i % 4, $t];
}
$q4slow = $quiz->judge($fixedDeal, $slowJournal, $t, $q4nums);
check($q4slow !== null && $q4slow->points === 50 && $q4slow->moves === 8
    && $q4slow->stats === ['answered' => 8, 'correct' => 8, 'fast' => 0, 'units' => 8, 'streak' => 8],
    'Q4: slow correct answers give 1 unit each');

$mixedJournal = [
    [0, 3000],          // fast correct -> 2 units
    [1, 10000],         // slow correct -> 1 unit
    [0, 14000],         // wrong (correct is 2) -> 0 units
    [3, 15500],         // too fast from previous (1500ms < 2000ms) -> 0 units
    [-1, 30500],        // timeout -> 0 units
    [1, 32499],         // too fast from previous (1999ms < 2000ms) -> 0 units
    [2, 34500],         // exactly MinAnswerMs (2000ms >= 2000ms) and < FastMs -> 2 units
    // question 8 omitted -> 0 units
];
$q4mixed = $quiz->judge($fixedDeal, $mixedJournal, 40000, $q4nums);
check($q4mixed !== null && $q4mixed->moves === 7
    && $q4mixed->stats === ['answered' => 6, 'correct' => 3, 'fast' => 2, 'units' => 5, 'streak' => 2]
    && $q4mixed->points === (int) round(100 * 5 / 16),
    'Q4: mixed journal handles wrong, too-fast, timeout and missing entries');

$belowMin = $quiz->judge($fixedDeal, [[0, 3000], [1, 10000]], 12000, $q4nums);
check($belowMin !== null && $belowMin->stats['units'] === 3 && $belowMin->points === 0,
    'Q4: units below MinUnits yield 0 points');

$firstTooFast = $quiz->judge($fixedDeal, [[0, 1999], [1, 5000], [2, 8000], [3, 11000]], 12000, $q4nums);
check($firstTooFast !== null && $firstTooFast->stats['correct'] === 3 && $firstTooFast->stats['units'] === 6,
    'Q4: first answer earlier than MinAnswerMs yields 0 units');

$zeroBest = $quiz->judge($fixedDeal, $fastJournal, $t, $quiz->numbers($flags(['HollywoolEngage.config.gamesQuizPointsBest' => 0]), $channel));
check($zeroBest !== null && $zeroBest->points === 0, 'Q4: PointsBest 0 yields 0 points');
$checks++;

// --- Q5: broken journal --------------------------------------------------------------

$nineMoves = array_fill(0, 9, [0, 3000]);
foreach ([
    'associative array' => ['first' => [0, 3000]],
    'more than QuestionCount' => $nineMoves,
    'move with 1 element' => [[3000]],
    'move with 3 elements' => [[0, 1, 3000]],
    'non-int answer' => [['0', 3000]],
    'non-int time' => [[0, 3000.5]],
    'index 4' => [[4, 3000]],
    'index -2' => [[-2, 3000]],
] as $label => $brokenJournal) {
    check($quiz->judge($fixedDeal, $brokenJournal, 60000, $q4nums) === null, "Q5: $label yields null");
}
$checks++;

// Restore the persisted shape of a session opened by the previous client.
$legacyQuiz = static function (QuizConnectionDouble $db, string $token): void {
    $hash = hash('sha256', $token);
    $deal = json_decode($db->rows[$hash]['deal'], true);
    unset($deal['questionClock'], $deal['showMs']);
    $db->rows[$hash]['deal'] = json_encode($deal);
};

// --- Q6: service start + finish with DealFilter + isolation --------------------------

$q6port = new QuizPortDouble();
$q6conn = new QuizConnectionDouble();
$q6registry = new GameRulesRegistry([new PairsGame(), new QuizRules($quizDir)]);
$q6service = new GameSessionService($flags(), new ProfileStore($q6conn), $q6port, $q6conn, $q6registry);
$q6start = $q6service->start($customer, $channel, 'quiz', $utc('2026-03-01 11:00:00.000'), 'en-GB');
$legacyQuiz($q6conn, $q6start['token']);
check(($q6start['ok'] ?? null) === true && ($q6start['game'] ?? null) === 'quiz', 'Q6: quiz start succeeds');
check(!$hasKeyRecursive($q6start, 'correct'), 'Q6: start answer carries no correct key at any depth');

$q6row = array_values($q6conn->rows)[0] ?? [];
$q6stored = json_decode((string) ($q6row['deal'] ?? ''), true);
check(\is_array($q6stored) && \count($q6stored['questions'] ?? []) === 8, 'Q6: stored row holds full deal');
$q6journal = [];
$t = 0;
foreach ($q6stored['questions'] as $question) {
    check(\is_int($question['correct'] ?? null), 'Q6: stored deal keeps correct answer index');
    $t += 3000;
    $q6journal[] = [(int) $question['correct'], $t];
}

// Cross-game mismatch: quiz token sent to pairs route must be refused with unknownSession.
$q6cross = $q6service->finish($customer, 'pairs', (string) $q6start['token'], json_encode($q6journal), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:30.000'), 'en-GB');
check(($q6cross['ok'] ?? null) === false && ($q6cross['reason'] ?? '') === 'unknownSession', 'Q6: quiz session is rejected on pairs route');

$q6finish = $q6service->finish($customer, 'quiz', (string) $q6start['token'], json_encode($q6journal), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:30.000'), 'en-GB');
check(($q6finish['ok'] ?? null) === true && ($q6finish['points'] ?? null) === 80 && ($q6finish['moves'] ?? null) === 8, 'Q6: quiz finish scores full points');
check(\count($q6port->calls) === 1
    && ($q6port->calls[0]['action'] ?? '') === 'game_quiz'
    && ($q6port->calls[0]['reference'] ?? '') === 'game:' . bin2hex((string) $q6row['id']),
    'Q6: port called once with game_quiz and game:<hex id>');
$checks++;

// --- Q7: locale propagation ----------------------------------------------------------

$spyRule = new LocaleSpyRule();
$q7conn = new QuizConnectionDouble();
$q7service = new GameSessionService($flags(), new ProfileStore($q7conn), new QuizPortDouble(), $q7conn, new GameRulesRegistry([$spyRule]));
$q7startDe = $q7service->start($customer, $channel, 'spy', $utc('2026-03-01 11:00:00.000'), 'de-DE');
$q7service->finish($customer, 'spy', (string) $q7startDe['token'], '[]', $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-01 11:00:10.000'), 'de-DE');
$q7service->start($customer, $channel, 'spy', $utc('2026-03-01 11:01:00.000'), null);
$q7service->start($customer, $channel, 'spy', $utc('2026-03-01 11:02:00.000'), '');
check(($spyRule->dealNumbers[0]['locale'] ?? null) === 'de-DE', 'Q7: service passes locale into deal() numbers');
check(($spyRule->judgeNumbers[0]['locale'] ?? null) === 'de-DE', 'Q7: service passes locale into judge() numbers');
check(($spyRule->dealNumbers[1]['locale'] ?? null) === 'en-GB', 'Q7: null locale defaults to en-GB');
check(($spyRule->dealNumbers[2]['locale'] ?? null) === 'en-GB', 'Q7: empty locale defaults to en-GB');

$q7ctrlSpy = new QuizServiceSpy();
$q7ctrl = new GameController($flags(), $q7ctrlSpy, new OriginGuard());
$q7origin = new QuizRequestDouble('shop.example', 'https://shop.example', ['token' => str_repeat('a', 64), 'moves' => '[]']);
$q7ctxFr = new QuizChannelContextDouble($channel, new QuizCustomerDouble($customer, false), 'fr-FR');
$q7ctrl->start($q7origin, $q7ctxFr, 'quiz');
$q7ctrl->finish($q7origin, $q7ctxFr, 'quiz');
check(($q7ctrlSpy->startCalls[0]['locale'] ?? null) === 'fr-FR'
    && ($q7ctrlSpy->finishCalls[0]['locale'] ?? null) === 'fr-FR',
    'Q7: controller passes page localeCode to start and finish');
check((new SalesChannelContext($channel))->getLanguageInfo()->localeCode === 'en-GB'
    && (new SalesChannelContext($channel))->getLanguageInfo()->name === 'English',
    'Q7: FrameworkStubs SalesChannelContext::getLanguageInfo mirrors core');
$checks++;

// --- Q8: registry, config.xml, snippets, template, services.xml ----------------------

$q8registry = new GameRulesRegistry([new PairsGame(), new QuizRules($quizDir)]);
check($q8registry->get('quiz') instanceof QuizRules && $q8registry->get('quiz')->page() === 'quiz', 'Q8: registry resolves quiz with page quiz');
check(\count($q8registry->withPages()) === 2, 'Q8: withPages includes quiz');

$configXml = (string) file_get_contents($src . '/Resources/config/config.xml');
$q8configOk = true;
foreach ($quiz->defaults() as $key => $default) {
    $field = 'gamesQuiz' . ucfirst($key);
    if (preg_match('/<input-field type="int">\s*<name>' . $field . '<\/name>(.*?)<\/input-field>/s', $configXml, $found) !== 1
        || preg_match('/<defaultValue>(-?\d+)<\/defaultValue>/', $found[1], $val) !== 1
        || (int) $val[1] !== $default) {
        $q8configOk = false;
    }
}
check($q8configOk, 'Q8: config.xml carries all seven quiz fields with defaults() values');

$quizSnippetKeys = [
    'title', 'intro', 'play', 'playAgain', 'questionOf', 'secondsLeft', 'result',
    'resultPoints', 'resultZero', 'notConfigured', 'limit', 'tooFast', 'expired',
    'unknownSession', 'alreadyAccepted', 'badJournal', 'badRequest', 'awardingOff',
    'originDenied', 'error', 'difficulty', 'difficulty1', 'difficulty2', 'difficulty3',
    'streak', 'hint', 'revealCorrect', 'revealWrong', 'notEnoughCoins', 'topicFibers',
    'topicNeedles', 'topicSocks', 'topicCare', 'topicBrands', 'kbdHint', 'productsTitle',
];
$q8snippetsOk = true;
foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $locale) {
    $data = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $locale . '.json'), true);
    $group = $data['hollywool']['engage']['game']['quiz'] ?? null;
    if (!\is_array($group)) {
        $q8snippetsOk = false;
        continue;
    }
    foreach ($quizSnippetKeys as $key) {
        if (!\is_string($group[$key] ?? null) || trim($group[$key]) === '') {
            $q8snippetsOk = false;
        }
    }
}
check($q8snippetsOk, 'Q8: all 36 quiz snippet keys exist and are non-empty in four locales');

$quizTwigPath = $src . '/Resources/views/storefront/page/account/club/games/quiz.html.twig';
check(is_file($quizTwigPath), 'Q8: quiz template exists');
$quizTwig = (string) file_get_contents($quizTwigPath);
$apiPos = strpos($quizTwig, 'hollywool-engage-api.js');
$quizPos = strpos($quizTwig, 'hollywool-engage-quiz.js');
check($apiPos !== false && $quizPos !== false && $apiPos < $quizPos, 'Q8: template includes api script before quiz script');
check(!str_contains($quizTwig, 'phaser'), 'Q8: quiz template does not load phaser');
foreach (['hollywool-engage-api.js', 'hollywool-engage-quiz.js'] as $scriptName) {
    $deferred = false;
    foreach (preg_split('/\r?\n/', $quizTwig) as $line) {
        if (str_contains($line, $scriptName) && str_contains($line, 'defer')) {
            $deferred = true;
        }
    }
    check($deferred, "Q8: $scriptName is loaded with defer");
}
$servicesXml = (string) file_get_contents($src . '/Resources/config/services.xml');
check(str_contains($servicesXml, 'Hollywool\Engage\Service\Game\QuizRules'), 'Q8: services.xml registers QuizRules');
$checks++;

// --- Q9: quiz JS syntax, hygiene and node simulation ---------------------------------

$quizJsPath = $src . '/Resources/public/hollywool-engage-quiz.js';
$quizJs = (string) file_get_contents($quizJsPath);
$syntax = [];
$syntaxRc = 0;
exec('node --check ' . escapeshellarg($quizJsPath) . ' 2>&1', $syntax, $syntaxRc);
check($syntaxRc === 0, 'Q9: node --check passes on hollywool-engage-quiz.js: ' . implode("\n", $syntax));
check(!str_contains($quizJs, 'innerHTML'), 'Q9: quiz script has no innerHTML');
check(!str_contains($quizJs, 'innerText'), 'Q9: quiz script has no innerText');
check(!str_contains($quizJs, 'http://') && !str_contains($quizJs, 'https://'), 'Q9: quiz script has no external URLs');
check(!str_contains($quizJs, 'localStorage'), 'Q9: quiz script does not touch localStorage');
check(str_contains($quizJs, 'HwEngageApi'), 'Q9: quiz script uses window.HwEngageApi');

$nodeHarness = <<<'JS'
const assert = require('assert');
const quizJsPath = process.argv[2];
const apiJsPath = process.argv[3];

function makeClassList() {
    return {
        _names: [],
        add(name) { if (this._names.indexOf(name) === -1) this._names.push(name); },
        remove(name) { const i = this._names.indexOf(name); if (i !== -1) this._names.splice(i, 1); },
        contains(name) { return this._names.indexOf(name) !== -1; },
    };
}
function makeEl(tag, attrs = {}) {
    const el = {
        tagName: tag.toUpperCase(),
        attrs: Object.assign({}, attrs),
        children: [],
        listeners: {},
        style: {},
        className: '',
        classList: makeClassList(),
        hidden: false,
        disabled: false,
        checked: false,
        value: '',
        type: '',
        _text: '',
        get textContent() { return this._text; },
        set textContent(v) { this._text = String(v); },
        set innerHTML(_) { throw new Error('innerHTML forbidden'); },
        set innerText(_) { throw new Error('innerText forbidden'); },
        get firstChild() { return this.children[0] || null; },
        appendChild(child) { this.children.push(child); return child; },
        removeChild(child) {
            const idx = this.children.indexOf(child);
            if (idx !== -1) this.children.splice(idx, 1);
            return child;
        },
        getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; },
        setAttribute(name, value) { this.attrs[name] = String(value); },
        addEventListener(ev, fn) {
            this.listeners[ev] = this.listeners[ev] || [];
            this.listeners[ev].push(fn);
        },
        click() {
            if (this.disabled) return;
            for (const fn of (this.listeners.click || [])) fn();
        },
        querySelector(sel) { return this._bySel && this._bySel[sel] || null; },
        querySelectorAll(sel) {
            if (sel === 'button') return this.children.filter(c => c.tagName === 'BUTTON');
            if (sel === 'input[data-hw-engage-quiz-level]') return levelRadios;
            return [];
        },
        getBoundingClientRect() { return { width: 100 }; },
    };
    return el;
}

let nowMs = 10000;
Date.now = () => nowMs;
let nextTimerId = 1;
const timers = new Map();
const setTimeoutMock = (fn, delay) => {
    const id = nextTimerId++;
    timers.set(id, { fn, at: nowMs + Math.max(0, Number(delay) || 0), delay: Number(delay) || 0 });
    return id;
};
const clearTimeoutMock = (id) => { timers.delete(id); };
function fireTimer(delay) {
    const entry = Array.from(timers.values()).find(t => t.delay === delay);
    assert.ok(entry, 'timer ' + delay + ' scheduled, have ' + Array.from(timers.values()).map(t => t.delay).join(','));
    timers.clear();
    entry.fn();
}

const levelRadios = [makeEl('input'), makeEl('input'), makeEl('input')];
levelRadios[0].checked = true;
levelRadios.forEach((r, i) => { r.value = String(i + 1); });

const root = makeEl('section', {
    'data-hw-engage-game': 'quiz',
    'data-start': '/account/club/games/quiz/start',
    'data-finish': '/account/club/games/quiz/finish',
    'data-hint': '/account/club/games/quiz/hint',
    'data-reveal': '/account/club/games/quiz/reveal',
    'data-products': '/account/club/games/quiz/products',
    'data-text-play': 'Play',
    'data-text-play-again': 'Play again',
    'data-text-question-of': 'Question %d of %d',
    'data-text-streak': 'Streak: %d',
    'data-text-hint': '50/50 hint (%d coins)',
    'data-text-reveal-correct': 'Correct.',
    'data-text-reveal-wrong': 'Wrong.',
    'data-text-not-enough-coins': 'Not enough coins.',
    'data-text-topic-fibers': 'Fibres',
    'data-text-topic-care': 'Care',
    'data-text-topic-brands': 'Brands',
    'data-text-topic-socks': 'Socks',
    'data-text-result': 'Correct: %d of %d (fast: %d).',
    'data-text-result-points': 'Points: %d.',
    'data-text-result-zero': 'Zero points.',
    'data-text-limit': 'Limit reached.',
    'data-text-bad-journal': 'Bad journal.',
    'data-text-too-fast': 'Too fast.',
    'data-text-error': 'Generic error.',
});
root.contains = target => target === root;
const playBtn = makeEl('button');
const cardEl = makeEl('div'); cardEl.hidden = true;
const progressEl = makeEl('p');
const barEl = makeEl('div');
const topicEl = makeEl('span');
const streakEl = makeEl('span');
const questionEl = makeEl('h2');
const optionsEl = makeEl('div');
const hintBtn = makeEl('button'); hintBtn.hidden = true;
const feedbackEl = makeEl('p');
const resultEl = makeEl('p');
const againBtn = makeEl('button'); againBtn.hidden = true;
const productsEl = makeEl('section'); productsEl.hidden = true;
const productsListEl = makeEl('ul');
root._bySel = {
    '[data-hw-engage-quiz-play]': playBtn,
    '[data-hw-engage-quiz-card]': cardEl,
    '[data-hw-engage-quiz-progress]': progressEl,
    '[data-hw-engage-quiz-bar]': barEl,
    '[data-hw-engage-quiz-topic]': topicEl,
    '[data-hw-engage-quiz-streak]': streakEl,
    '[data-hw-engage-quiz-question]': questionEl,
    '[data-hw-engage-quiz-options]': optionsEl,
    '[data-hw-engage-quiz-hint]': hintBtn,
    '[data-hw-engage-quiz-feedback]': feedbackEl,
    '[data-hw-engage-quiz-result]': resultEl,
    '[data-hw-engage-quiz-again]': againBtn,
    '[data-hw-engage-quiz-products]': productsEl,
    '[data-hw-engage-quiz-products-list]': productsListEl,
};

let startBodies = [];
let revealCalls = [];
let hintCalls = [];
let productCalls = [];
let finishCalls = [];
let startHandler = () => ({ ok: false, reason: 'limit' });
let finishHandler = () => ({ ok: true, points: 40, stats: { correct: 2, fast: 2 } });
let hintHandler = () => ({ ok: true, removed: [1, 3] });
let productHandler = () => ({
    ok: true,
    products: [
        { name: 'Merino Soft', url: '/merino-soft', cover: '/media/merino.jpg' },
        { name: 'Bamboo Crochet Set', url: '/bamboo-crochet-set' },
    ],
});
const revealCorrect = { 0: 0, 1: 1, 2: 2, 3: 1 };
let keydownHandlers = [];

globalThis.URLSearchParams = URLSearchParams;
globalThis.window = {
    setTimeout: setTimeoutMock,
    clearTimeout: clearTimeoutMock,
    addEventListener(ev, fn) {
        if (ev === 'keydown') keydownHandlers.push(fn);
    },
    fetch: (url, opts) => {
        const u = String(url);
        if (u.endsWith('/start')) {
            startBodies.push(opts.body);
            const out = startHandler();
            return Promise.resolve({ status: 200, json: () => Promise.resolve(out) });
        }
        if (u.endsWith('/hint')) {
            hintCalls.push(opts.body.get('question'));
            const out = hintHandler();
            return Promise.resolve({ status: 200, json: () => Promise.resolve(out) });
        }
        if (u.endsWith('/reveal')) {
            const question = Number(opts.body.get('question'));
            const answer = Number(opts.body.get('answer'));
            revealCalls.push({ q: opts.body.get('question'), a: opts.body.get('answer') });
            const correctIndex = revealCorrect[question];
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({
                    ok: true,
                    correct: answer === correctIndex,
                    correctIndex: correctIndex,
                    tip: 'Tip ' + question,
                }),
            });
        }
        if (u.endsWith('/products')) {
            productCalls.push(opts.body.get('topics'));
            const out = productHandler();
            return Promise.resolve({ status: 200, json: () => Promise.resolve(out) });
        }
        const movesRaw = opts.body.get('moves');
        finishCalls.push({ url: u, at: nowMs, moves: JSON.parse(movesRaw) });
        const out = finishHandler();
        return Promise.resolve({ status: 200, json: () => Promise.resolve(out) });
    },
};

globalThis.document = {
    querySelectorAll(sel) { return sel === '[data-hw-engage-game="quiz"]' ? [root] : []; },
    createElement(tag) { return makeEl(tag); },
};

require(apiJsPath);
require(quizJsPath);

async function flush() {
    for (let i = 0; i < 10; i++) await Promise.resolve();
}

(async () => {
    // 1. No session before clicking Play.
    assert.strictEqual(startBodies.length, 0);

    // 2. Refusal on start unlocks Play button and shows reason.
    startHandler = () => ({ ok: false, reason: 'limit' });
    playBtn.click();
    await flush();
    assert.strictEqual(resultEl.textContent, 'Limit reached.');
    assert.strictEqual(playBtn.disabled, false);
    assert.strictEqual(playBtn.hidden, false);

    // 3. Start with difficulty 3 selected: level travels in the start body,
    //    the topic chip, the hint label with the coin cost and the keyboard
    //    handler are in place.
    levelRadios[2].checked = true;
    levelRadios[0].checked = false;
    startHandler = () => ({
        ok: true,
        token: 'a'.repeat(64),
        minSeconds: 7,
        deal: {
            questionMs: 3000,
            minAnswerMs: 1000,
            hintCoins: 5,
            questions: [
                { id: 'q01', q: 'First?', topic: 'fibers', options: ['A', 'B', 'C', 'D'] },
                { id: 'q02', q: 'Second?', topic: 'care', options: ['E', 'F', 'G', 'H'] },
                { id: 'q03', q: 'Third?', topic: 'brands', options: ['I', 'J', 'K', 'L'] },
                { id: 'q04', q: 'Fourth?', topic: 'socks', options: ['M', 'N', 'O', 'P'] },
            ],
        },
    });
    playBtn.click();
    await flush();
    assert.strictEqual(startBodies[1].get('level'), '3');
    assert.strictEqual(questionEl.textContent, 'First?');
    assert.strictEqual(progressEl.textContent, 'Question 1 of 4');
    assert.strictEqual(topicEl.textContent, 'Fibres');
    assert.strictEqual(optionsEl.children.length, 4);
    assert.strictEqual(hintBtn.hidden, false);
    assert.strictEqual(hintBtn.textContent, '50/50 hint (5 coins)');
    assert.strictEqual(productsEl.hidden, true);
    assert.strictEqual(keydownHandlers.length, 1);

    // 4. Q1 answered with keyboard 1 at +1000ms; the reveal paints the correct
    //    option and the master tip; a second keystroke while locked is ignored.
    nowMs += 1000;
    const queuedClick = optionsEl.children[1].listeners.click[0];
    keydownHandlers[0]({ key: '1', target: root, preventDefault() {} });
    await flush();
    keydownHandlers[0]({ key: '2', target: root, preventDefault() {} });
    queuedClick();
    assert.strictEqual(revealCalls.length, 1);
    assert.strictEqual(revealCalls[0].q, '0');
    assert.strictEqual(revealCalls[0].a, '0');
    assert.ok(optionsEl.children[0].classList.contains('hw-quiz__option--correct'));
    assert.ok(!optionsEl.children[1].classList.contains('hw-quiz__option--wrong'));
    assert.strictEqual(feedbackEl.textContent, 'Correct. Tip 0');
    assert.strictEqual(streakEl.textContent, '');
    fireTimer(1100);

    // 5. Q2 answered by click: streak of two appears; digits typed into a shop
    //    field never reach the game.
    nowMs += 1000;
    const fieldEl = makeEl('input');
    keydownHandlers[0]({ key: '3', target: fieldEl, preventDefault() {} });
    assert.strictEqual(revealCalls.length, 1);
    optionsEl.children[1].click();
    await flush();
    assert.strictEqual(topicEl.textContent, 'Care');
    assert.ok(optionsEl.children[1].classList.contains('hw-quiz__option--correct'));
    assert.strictEqual(feedbackEl.textContent, 'Correct. Tip 1');
    assert.strictEqual(streakEl.textContent, 'Streak: 2');
    fireTimer(1100);

    // 6. Q3: the 50/50 hint removes two wrong options, then a wrong answer
    //    highlights both the wrong pick and the true answer and ends the streak.
    assert.strictEqual(hintBtn.hidden, false);
    hintBtn.click();
    await flush();
    assert.deepStrictEqual(hintCalls, ['2']);
    assert.strictEqual(optionsEl.children[1].disabled, true);
    assert.strictEqual(optionsEl.children[3].disabled, true);
    assert.ok(optionsEl.children[1].classList.contains('hw-quiz__option--removed'));
    assert.ok(optionsEl.children[3].classList.contains('hw-quiz__option--removed'));
    assert.strictEqual(optionsEl.children[0].disabled, false);
    assert.strictEqual(hintBtn.hidden, true);
    nowMs += 1000;
    keydownHandlers[0]({ key: '2', target: root, preventDefault() {} });
    assert.strictEqual(revealCalls.length, 2, 'a removed option cannot be picked by its shortcut');
    optionsEl.children[0].click();
    await flush();
    assert.ok(optionsEl.children[0].classList.contains('hw-quiz__option--wrong'));
    assert.ok(optionsEl.children[2].classList.contains('hw-quiz__option--correct'));
    assert.strictEqual(feedbackEl.textContent, 'Wrong. Tip 2');
    assert.strictEqual(streakEl.textContent, '');
    fireTimer(1100);

    // 7. Q4 runs out of time: the timeout move is recorded, the reveal still
    //    shows the answer, and the journal carries all four moves.
    nowMs += 3000;
    fireTimer(3000);
    await flush();
    assert.strictEqual(revealCalls.length, 4);
    assert.strictEqual(revealCalls[3].a, '-1');
    assert.ok(optionsEl.children[1].classList.contains('hw-quiz__option--correct'));
    fireTimer(1100);

    // At startAt + 6000 the server minimum has not elapsed.
    await flush();
    assert.strictEqual(finishCalls.length, 0);
    nowMs += 1000;
    fireTimer(1000);
    await flush();
    assert.strictEqual(finishCalls.length, 1);
    assert.deepStrictEqual(finishCalls[0].moves, [[0, 1000], [1, 2000], [0, 3000], [-1, 6000]]);

    // 8. The product block of the round: topics of the questions travel in the
    //    request, the answer renders links and covers, an empty answer hides it.
    assert.deepStrictEqual(productCalls, ['fibers,care,brands,socks']);
    assert.strictEqual(productsEl.hidden, false);
    assert.strictEqual(productsListEl.children.length, 2);
    const firstLink = productsListEl.children[0].children[0];
    assert.strictEqual(firstLink.attrs['href'], '/merino-soft');
    assert.strictEqual(firstLink.children[0].children[0].src, '/media/merino.jpg');
    assert.strictEqual(firstLink.children[0].children[0].alt, '');
    assert.strictEqual(firstLink.children[1].textContent, 'Merino Soft');
    const secondLink = productsListEl.children[1].children[0];
    assert.strictEqual(secondLink.children[0].children.length, 0);
    assert.strictEqual(secondLink.children[1].textContent, 'Bamboo Crochet Set');

    // A new round hides the block again until its own products answer.
    productCalls = [];
    againBtn.click();
    await flush();
    assert.strictEqual(productsEl.hidden, true);
    assert.strictEqual(productCalls.length, 0);
    assert.strictEqual(startBodies.length, 3);
})().catch(err => {
    console.error(err);
    process.exit(1);
});
JS;

$nodeTmp = tempnam(sys_get_temp_dir(), 'hw_quiz_js_');
file_put_contents($nodeTmp, $nodeHarness);
$nodeOut = [];
$nodeRc = 0;
exec(
    'node ' . escapeshellarg($nodeTmp) . ' ' . escapeshellarg($quizJsPath) . ' ' . escapeshellarg($src . '/Resources/public/hollywool-engage-api.js') . ' 2>&1',
    $nodeOut,
    $nodeRc,
);
@unlink($nodeTmp);
check($nodeRc === 0, 'Q9: quiz script passes node simulation: ' . implode("\n", $nodeOut));
$checks++;

// --- Q10: page route and hw_engage_games ---------------------------------------------

$q10twig = new QuizTwigEngine(new QuizExistsLoader([
    '@HollywoolEngage/storefront/page/account/club/games/quiz.html.twig',
]));
$q10member = new QuizCustomerDouble($customer, false);
$q10guest = new QuizCustomerDouble($customer, true);
$q10context = new QuizChannelContextDouble($channel, $q10member, 'en-GB');
$q10req = new QuizRequestDouble('shop.example', null);

$q10ctrl = new GameController(
    $flags([
        'HollywoolEngage.config.gamesQuizQuestionMs' => 12000,
        'HollywoolEngage.config.gamesQuizMinAnswerMs' => 2500,
        'HollywoolEngage.config.gamesQuizPointsBest' => 17,
        'HollywoolEngage.config.gamesCoinsBest' => 4,
    ]),
    new QuizServiceSpy(),
    new OriginGuard(),
    $q8registry,
    new \Shopware\Storefront\Page\GenericPageLoader(),
    new ProfileStore(new QuizConnectionDouble()),
    $q10twig,
);
$q10res = $q10ctrl->page($q10req, $q10context, 'quiz');
check($q10res->status === 200
    && ($q10ctrl->rendered[0]['template'] ?? '') === '@HollywoolEngage/storefront/page/account/club/games/quiz.html.twig',
    'Q10: GET quiz page answers 200 and renders quiz template when games flag is on');
check(($q10ctrl->rendered[0]['parameters']['quizPreview'] ?? null) === ['questionMs' => 12000, 'minAnswerMs' => 2500, 'points' => 17, 'coins' => 4],
    'Q10: preview uses the active sales channel settings');

$q10offCtrl = new GameController(
    $flags(['HollywoolEngage.config.games' => false]),
    new QuizServiceSpy(),
    new OriginGuard(),
    $q8registry,
    new \Shopware\Storefront\Page\GenericPageLoader(),
    new ProfileStore(new QuizConnectionDouble()),
    $q10twig,
);
foreach ([
    'games flag off' => [$q10offCtrl, $q10context],
    'guest' => [$q10ctrl, new QuizChannelContextDouble($channel, $q10guest)],
    'null customer' => [$q10ctrl, new QuizChannelContextDouble($channel, null)],
] as $label => [$ctrl, $ctx]) {
    try {
        $ctrl->page($q10req, $ctx, 'quiz');
        check(false, "Q10: $label must throw NotFoundHttpException");
    } catch (NotFoundHttpException) {
        check(true, '');
    }
}

$q10ext = new EngageTwigExtension(
    $flags(['HollywoolEngage.config.gamesQuizPointsBest' => 95]),
    new CalendarService(
        $flags(),
        new QuizPortDouble(),
        new QuizConnectionDouble(),
        new PromotionPrizeIssuer(new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository()),
    ),
    new TaskService(
        $flags(),
        new TaskCatalog($flags()),
        new ProfileStore(new QuizConnectionDouble()),
        new QuizPortDouble(),
        new QuizConnectionDouble(),
        new class implements \Symfony\Contracts\Translation\TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }
        },
    ),
    null,
    $q8registry,
);
$q10fn = null;
foreach ($q10ext->getFunctions() as $fn) {
    if ($fn->name === 'hw_engage_games') {
        $q10fn = $fn->callable;
    }
}
$q10list = ($q10fn)($q10context);
$quizEntry = null;
foreach ($q10list['list'] ?? [] as $entry) {
    if (($entry['type'] ?? '') === 'quiz') {
        $quizEntry = $entry;
    }
}
check($quizEntry === [
    'type' => 'quiz',
    'title' => 'hollywool.engage.game.quiz.title',
    'pointsBest' => 95,
], 'Q10: hw_engage_games lists quiz with title key and pointsBest');
$checks++;

// --- Q11: judge() answer clock and duration bounds (S10-A2) --------------------------

check($quiz->judge($fixedDeal, [[0, 15001]], 20000, $q4nums) === null,
    'Q11: first step above QuestionMs yields null');
check($quiz->judge($fixedDeal, [[0, 3000], [1, 18001]], 20000, $q4nums) === null,
    'Q11: later step above QuestionMs yields null');
$q11exact = $quiz->judge($fixedDeal, [[0, 15000], [1, 30000]], 35000, $q4nums);
check($q11exact !== null && $q11exact->stats['correct'] === 2 && $q11exact->stats['units'] === 2,
    'Q11: step equal to QuestionMs passes');
check($quiz->judge($fixedDeal, [[0, 5000], [1, 4999]], 10000, $q4nums) === null,
    'Q11: decreasing timestamps yield null');
check($quiz->judge($fixedDeal, [[0, -1]], 10000, $q4nums) === null,
    'Q11: negative timestamp yields null');
$q11twoDeal = [
    'durationMs' => 30000,
    'questionMs' => 15000,
    'questions' => \array_slice($fixedQuestions, 0, 2),
];
check($quiz->judge($q11twoDeal, [[0, 15000], [1, 30001]], 40000, $q4nums) === null,
    'Q11: t above sum of QuestionMs yields null');
$q11cappedDeal = [
    'durationMs' => 20000,
    'questionMs' => 15000,
    'questions' => \array_slice($fixedQuestions, 0, 2),
];
$q11overDuration = $quiz->judge($q11cappedDeal, [[0, 15000], [1, 25000]], 30000, $q4nums);
check($q11overDuration !== null && $q11overDuration->stats['correct'] === 2 && $q11overDuration->stats['units'] === 2,
    'Q11: answer with t above deal durationMs is accepted when each step is within QuestionMs');
$checks++;

// --- Q12: time clamps (S10-A2) -------------------------------------------------------

$q12min = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionMs' => 5000,
    'HollywoolEngage.config.gamesQuizMinAnswerMs' => 15000,
    'HollywoolEngage.config.gamesQuizFastMs' => 1000,
]), $channel);
check($q12min['minAnswerMs'] === 4500, 'Q12: QuestionMs 5000 and MinAnswerMs 15000 clamp to 4500');
check($q12min['fastMs'] === 4500, 'Q12: FastMs below clamped MinAnswerMs clamps to 4500');

$q12fastLow = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionMs' => 5000,
    'HollywoolEngage.config.gamesQuizMinAnswerMs' => 2000,
    'HollywoolEngage.config.gamesQuizFastMs' => 1000,
]), $channel);
check($q12fastLow['fastMs'] === 2000, 'Q12: FastMs below MinAnswerMs clamps to MinAnswerMs');

$q12fastHigh = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionMs' => 5000,
    'HollywoolEngage.config.gamesQuizMinAnswerMs' => 2000,
    'HollywoolEngage.config.gamesQuizFastMs' => 9000,
]), $channel);
check($q12fastHigh['fastMs'] === 5000, 'Q12: FastMs above QuestionMs clamps to QuestionMs');
$checks++;

// --- Q13: case-insensitive and trimmed locale lookup (S10-A2) ------------------------

$q13base = $quiz->numbers($flags(), $channel);
$q13deLower = $quiz->deal($q13base + ['locale' => 'de-de'], $minPick);
$q13deSpaced = $quiz->deal($q13base + ['locale' => ' de-DE '], $minPick);
$q13empty = $quiz->deal($q13base + ['locale' => ''], $minPick);
$q13unknown = $quiz->deal($q13base + ['locale' => 'xx-XX'], $minPick);
check($q13deLower === $q2de, 'Q13: lowercase de-de finds de-DE bank');
check($q13deSpaced === $q2de, 'Q13: trimmed de-DE finds de-DE bank');
check($q13empty === $q2dealA, 'Q13: empty locale falls back to en-GB');
check($q13unknown === $q2dealA, 'Q13: unknown locale falls back to en-GB');
$checks++;

// --- Q14: out-of-bounds random substitute is clamped without warnings (S10-A2) -------

$q14warnings = [];
set_error_handler(static function (int $severity, string $message) use (&$q14warnings): bool {
    $q14warnings[] = $message;

    return true;
});
try {
    $q14low = $quiz->deal($q2numbers, static fn (int $min, int $max): int => $min - 10);
    $q14high = $quiz->deal($q2numbers, static fn (int $min, int $max): int => $max + 10);
} finally {
    restore_error_handler();
}
check($q14warnings === [], 'Q14: out-of-bounds random substitute produces no PHP warnings: ' . implode('; ', $q14warnings));
check($q14low === $q2dealA, 'Q14: random below min clamps to min');
check($q14high === $q2maxDeal, 'Q14: random above max clamps to max');
foreach (['low' => $q14low, 'high' => $q14high] as $q14label => $q14deal) {
    $q14ids = array_map(static fn (array $q): string => (string) $q['id'], $q14deal['questions'] ?? []);
    $q14optsOk = \count($q14ids) === 8 && \count(array_unique($q14ids)) === 8;
    foreach ($q14deal['questions'] ?? [] as $q14q) {
        $opts = $q14q['options'] ?? [];
        if (\count($opts) !== 4 || \count(array_unique($opts)) !== 4) {
            $q14optsOk = false;
        }
    }
    check($q14optsOk, "Q14: $q14label bounded deal has 8 unique questions and 4 unique options each");
}
$checks++;

// --- Q15: bank size durationMs and duplicate id removal (S10-A2) ---------------------

$q15fullNums = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionCount' => 30,
    'HollywoolEngage.config.gamesQuizQuestionMs' => 12000,
]), $channel) + ['locale' => 'en-GB'];
$q15fullDeal = $quiz->deal($q15fullNums, $minPick);
$q15poolSize = \count(array_filter($enById, static fn (array $question): bool => $question['level'] === 1));
check($q15poolSize < 30 && \count($q15fullDeal['questions'] ?? []) === $q15poolSize
    && ($q15fullDeal['durationMs'] ?? null) === ($q15poolSize + 1) * 12000,
    'Q15: question count and timer follow the smaller level pool');

$q15tmpDir = sys_get_temp_dir() . '/hw_quiz_bank_' . bin2hex(random_bytes(6));
mkdir($q15tmpDir, 0700, true);
try {
    $q15bank = [
        ['id' => 'd01', 'q' => 'First one', 'a' => ['A1', 'B1', 'C1', 'D1']],
        ['id' => 'd02', 'q' => 'First two', 'a' => ['A2', 'B2', 'C2', 'D2']],
        ['id' => 'd02', 'q' => 'Duplicate two', 'a' => ['X2', 'Y2', 'Z2', 'W2']],
        ['id' => 'd03', 'q' => 'First three', 'a' => ['A3', 'B3', 'C3', 'D3']],
        ['id' => 'd01', 'q' => 'Duplicate one', 'a' => ['X1', 'Y1', 'Z1', 'W1']],
        ['id' => 'd04', 'q' => 'First four', 'a' => ['A4', 'B4', 'C4', 'D4']],
    ];
    file_put_contents($q15tmpDir . '/en-GB.json', json_encode($q15bank));
    $q15smallQuiz = new QuizRules($q15tmpDir);
    $q15smallNums = $q15smallQuiz->numbers($flags([
        'HollywoolEngage.config.gamesQuizQuestionCount' => 10,
        'HollywoolEngage.config.gamesQuizQuestionMs' => 15000,
    ]), $channel) + ['locale' => 'en-GB'];
    $q15smallDeal = $q15smallQuiz->deal($q15smallNums, $minPick);
    $q15ids = array_map(static fn (array $q): string => (string) $q['id'], $q15smallDeal['questions'] ?? []);
    $q15texts = array_map(static fn (array $q): string => (string) $q['q'], $q15smallDeal['questions'] ?? []);
    sort($q15ids);
    check($q15ids === ['d01', 'd02', 'd03', 'd04'], 'Q15: duplicate ids are dropped, every unique id appears once');
    sort($q15texts);
    check($q15texts === ['First four', 'First one', 'First three', 'First two'], 'Q15: first question for each duplicate id is kept');
    check(($q15smallDeal['durationMs'] ?? null) === 4 * 15000 + 15000, 'Q15: durationMs uses effective bank size plus one questionMs allowance, not QuestionCount');
    check($q15smallQuiz->judge($q15smallDeal, [[0, 2000], [0, 4000], [0, 6000], [0, 8000], [0, 10000]], 12000, $q15smallNums) === null,
        'Q15: judge rejects journal longer than effective bank size');
} finally {
    @unlink($q15tmpDir . '/en-GB.json');
    @rmdir($q15tmpDir);
}
$checks++;

// --- Q16: whole-number scoring and PHP_INT_MAX (S10-A2) ------------------------------

$q16nums45 = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizPointsBest' => 45,
    'HollywoolEngage.config.gamesQuizTargetUnits' => 10,
    'HollywoolEngage.config.gamesQuizMinUnits' => 1,
]), $channel);
// 3 fast correct (6 units) + 1 slow correct (1 unit) = 7 units out of 10.
$q16journal7 = [
    [0, 3000],
    [1, 6000],
    [2, 9000],
    [3, 16000],
];
$q16res45 = $quiz->judge($fixedDeal, $q16journal7, 20000, $q16nums45);
check($q16res45 !== null && $q16res45->stats['units'] === 7 && $q16res45->points === 32,
    'Q16: PointsBest 45, 7 units, target 10 give 32 without float drift');

$q16numsMax = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizPointsBest' => PHP_INT_MAX,
    'HollywoolEngage.config.gamesQuizTargetUnits' => 10,
    'HollywoolEngage.config.gamesQuizMinUnits' => 1,
]), $channel);
$q16resMax = $quiz->judge($fixedDeal, $fastJournal, 30000, $q16numsMax);
check($q16resMax !== null && $q16resMax->stats['units'] === 16 && $q16resMax->points === PHP_INT_MAX,
    'Q16: PointsBest PHP_INT_MAX with units above target gives PHP_INT_MAX');
$checks++;

// --- Q17: client resend on 503/network error and alreadyAccepted without stats -------

$q17Harness = <<<'JS'
const assert = require('assert');
const quizJsPath = process.argv[2];
const apiJsPath = process.argv[3];

function makeEl(tag, attrs = {}) {
    return {
        tagName: tag.toUpperCase(),
        attrs: Object.assign({}, attrs),
        children: [],
        listeners: {},
        style: {},
        className: '',
        hidden: false,
        disabled: false,
        type: '',
        _text: '',
        get textContent() { return this._text; },
        set textContent(v) { this._text = String(v); },
        set innerHTML(_) { throw new Error('innerHTML forbidden'); },
        set innerText(_) { throw new Error('innerText forbidden'); },
        get firstChild() { return this.children[0] || null; },
        appendChild(child) { this.children.push(child); return child; },
        removeChild(child) {
            const idx = this.children.indexOf(child);
            if (idx !== -1) this.children.splice(idx, 1);
            return child;
        },
        getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; },
        setAttribute(name, value) { this.attrs[name] = String(value); },
        classList: { _names: [], add(name) { this._names.push(name); }, contains(name) { return this._names.indexOf(name) !== -1; } },
        addEventListener(ev, fn) {
            this.listeners[ev] = this.listeners[ev] || [];
            this.listeners[ev].push(fn);
        },
        click() {
            if (this.disabled) return;
            for (const fn of (this.listeners.click || [])) fn();
        },
        querySelector(sel) { return this._bySel && this._bySel[sel] || null; },
        querySelectorAll(sel) {
            if (sel === 'button') return this.children.filter(c => c.tagName === 'BUTTON');
            return [];
        },
        getBoundingClientRect() { return { width: 100 }; },
    };
}

let nowMs = 50000;
Date.now = () => nowMs;
let nextTimerId = 1;
const timers = new Map();
const setTimeoutMock = (fn, delay) => {
    const id = nextTimerId++;
    timers.set(id, { fn, delay: Number(delay) || 0 });
    return id;
};
const clearTimeoutMock = (id) => { timers.delete(id); };

const root = makeEl('section', {
    'data-hw-engage-game': 'quiz',
    'data-start': '/account/club/games/quiz/start',
    'data-finish': '/account/club/games/quiz/finish',
    'data-text-play': 'Play',
    'data-text-play-again': 'Play again',
    'data-text-question-of': 'Question %d of %d',
    'data-text-result': 'Correct: %d of %d (fast: %d).',
    'data-text-result-points': 'Points: %d.',
    'data-text-result-zero': 'Zero points.',
    'data-text-limit': 'Limit reached.',
    'data-text-expired': 'Session expired.',
    'data-text-already-accepted': 'Already counted.',
    'data-text-origin-denied': 'Origin denied.',
    'data-text-error': 'Generic error.',
});
const playBtn = makeEl('button');
const cardEl = makeEl('div'); cardEl.hidden = true;
const progressEl = makeEl('p');
const barEl = makeEl('div');
const questionEl = makeEl('h2');
const optionsEl = makeEl('div');
const resultEl = makeEl('p');
const againBtn = makeEl('button'); againBtn.hidden = true;
root._bySel = {
    '[data-hw-engage-quiz-play]': playBtn,
    '[data-hw-engage-quiz-card]': cardEl,
    '[data-hw-engage-quiz-progress]': progressEl,
    '[data-hw-engage-quiz-bar]': barEl,
    '[data-hw-engage-quiz-question]': questionEl,
    '[data-hw-engage-quiz-options]': optionsEl,
    '[data-hw-engage-quiz-result]': resultEl,
    '[data-hw-engage-quiz-again]': againBtn,
};

let startCalls = [];
let finishCalls = [];
let startSeq = 0;
let finishReply = null;

globalThis.URLSearchParams = URLSearchParams;
globalThis.window = {
    setTimeout: setTimeoutMock,
    clearTimeout: clearTimeoutMock,
    addEventListener() {},
    fetch: (url, opts) => {
        const u = String(url);
        if (u.endsWith('/start')) {
            startSeq += 1;
            const tok = String(startSeq).padStart(64, 'a');
            startCalls.push(tok);
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({
                    ok: true,
                    token: tok,
                    minSeconds: 5,
                    deal: {
                        questionMs: 10000,
                        questions: [
                            { id: 'q01', q: 'One?', options: ['A', 'B', 'C', 'D'] },
                            { id: 'q02', q: 'Two?', options: ['E', 'F', 'G', 'H'] },
                        ],
                    },
                }),
            });
        }
        finishCalls.push({
            token: opts.body.get('token'),
            moves: JSON.parse(opts.body.get('moves')),
        });
        return finishReply();
    },
};
globalThis.document = {
    querySelectorAll(sel) { return sel === '[data-hw-engage-game="quiz"]' ? [root] : []; },
    createElement(tag) { return makeEl(tag); },
};

require(apiJsPath);
require(quizJsPath);

async function flush() {
    for (let i = 0; i < 12; i++) await Promise.resolve();
}

function fireReveal() {
    const entry = Array.from(timers.values()).find(t => t.delay === 1100);
    assert.ok(entry, 'reveal pause scheduled, have ' + Array.from(timers.values()).map(t => t.delay).join(','));
    timers.clear();
    entry.fn();
}

async function playTwoQuestions() {
    nowMs += 3000;
    optionsEl.children[0].click();
    fireReveal();
    nowMs += 3000;
    optionsEl.children[1].click();
    fireReveal();
    await flush();
}

(async () => {
    // 1. HTTP 503 with JSON on finish enters retry state; clicking again resends same token and journal.
    finishReply = () => Promise.resolve({
        status: 503,
        json: () => Promise.resolve({ ok: false, reason: 'limit' }),
    });
    playBtn.click();
    await flush();
    await playTwoQuestions();
    assert.strictEqual(startCalls.length, 1);
    assert.strictEqual(finishCalls.length, 1);
    assert.strictEqual(resultEl.textContent, 'Generic error.');
    assert.strictEqual(againBtn.hidden, false);
    assert.strictEqual(againBtn.disabled, false);

    // Retry succeeds with alreadyAccepted without stats.
    finishReply = () => Promise.resolve({
        status: 200,
        json: () => Promise.resolve({ ok: false, reason: 'alreadyAccepted', points: 40, moves: 2, seconds: 6 }),
    });
    againBtn.click();
    await flush();
    assert.strictEqual(startCalls.length, 1, 'retry must not start a new session');
    assert.strictEqual(finishCalls.length, 2, 'retry must send finish a second time');
    assert.strictEqual(finishCalls[1].token, finishCalls[0].token, 'retry keeps the same token');
    assert.deepStrictEqual(finishCalls[1].moves, finishCalls[0].moves, 'retry keeps the same journal');
    assert.strictEqual(resultEl.textContent, 'Points: 40.');
    assert.notStrictEqual(resultEl.textContent, 'Already counted.');
    assert.strictEqual(againBtn.hidden, false);
    assert.strictEqual(againBtn.disabled, false);

    // 2. Network rejection on finish also retries with the same token and journal.
    finishReply = () => Promise.reject(new Error('offline'));
    againBtn.click();
    await flush();
    assert.strictEqual(startCalls.length, 2, 'after accepted result, again starts a new round');
    await playTwoQuestions();
    assert.strictEqual(finishCalls.length, 3);
    assert.strictEqual(resultEl.textContent, 'Generic error.');

    // Non-JSON 200 also stays in retry state.
    finishReply = () => Promise.resolve({
        status: 200,
        json: () => Promise.reject(new Error('not json')),
    });
    againBtn.click();
    await flush();
    assert.strictEqual(startCalls.length, 2);
    assert.strictEqual(finishCalls.length, 4);
    assert.strictEqual(finishCalls[3].token, finishCalls[2].token);

    // Unknown reason also stays in retry state.
    finishReply = () => Promise.resolve({
        status: 200,
        json: () => Promise.resolve({ ok: false, reason: 'somethingNew' }),
    });
    againBtn.click();
    await flush();
    assert.strictEqual(startCalls.length, 2);
    assert.strictEqual(finishCalls.length, 5);
    assert.strictEqual(finishCalls[4].token, finishCalls[2].token);

    // Known refusal ends retry state so next click starts a new round.
    finishReply = () => Promise.resolve({
        status: 200,
        json: () => Promise.resolve({ ok: false, reason: 'expired' }),
    });
    againBtn.click();
    await flush();
    assert.strictEqual(resultEl.textContent, 'Session expired.');
    assert.strictEqual(finishCalls.length, 6);

    finishReply = () => Promise.resolve({
        status: 200,
        json: () => Promise.resolve({ ok: false, reason: 'alreadyAccepted', points: 0, moves: 2, seconds: 6 }),
    });
    againBtn.click();
    await flush();
    assert.strictEqual(startCalls.length, 3, 'known refusal resets retry state');
    await playTwoQuestions();
    assert.strictEqual(resultEl.textContent, 'Zero points.');
    assert.notStrictEqual(resultEl.textContent, 'Already counted.');

    // 3. Shared API reasonText maps reason 'origin' to data-text-origin-denied.
    assert.strictEqual(window.HwEngageApi.reasonText(root, { ok: false, reason: 'origin' }), 'Origin denied.');
})().catch(err => {
    console.error(err);
    process.exit(1);
});
JS;

$q17Tmp = tempnam(sys_get_temp_dir(), 'hw_quiz_q17_');
file_put_contents($q17Tmp, $q17Harness);
$q17Out = [];
$q17Rc = 0;
exec(
    'node ' . escapeshellarg($q17Tmp) . ' ' . escapeshellarg($quizJsPath) . ' ' . escapeshellarg($src . '/Resources/public/hollywool-engage-api.js') . ' 2>&1',
    $q17Out,
    $q17Rc,
);
@unlink($q17Tmp);
check($q17Rc === 0, 'Q17: quiz client resend, alreadyAccepted and origin reasonText pass: ' . implode("\n", $q17Out));
$checks++;

// --- Q18: controller 404, Twig tag, session TTL with durationMs, CSS 44px buttons ----

$q18ctrl = new GameController($flags(), new QuizServiceSpy(), new OriginGuard(), $q8registry);
$q18foreignReq = new QuizRequestDouble('shop.example', 'https://evil.example', ['token' => str_repeat('a', 64), 'moves' => '[]']);
foreach (['start', 'finish'] as $q18action) {
    try {
        $q18ctrl->{$q18action}($q18foreignReq, $q10context, 'unknown_game');
        check(false, "Q18: controller $q18action on unknown game must throw NotFoundHttpException before Origin");
    } catch (NotFoundHttpException) {
        check(true, '');
    }
}

check($q10ext instanceof \Twig\Extension\AbstractExtension, 'Q18: EngageTwigExtension extends AbstractExtension');
check($q10ext instanceof \Twig\Extension\ExtensionInterface, 'Q18: EngageTwigExtension implements ExtensionInterface');
$q18services = simplexml_load_string($servicesXml);
$q18twigTag = false;
if ($q18services !== false) {
    $q18services->registerXPathNamespace('s', 'http://symfony.com/schema/dic/services');
    $q18tags = $q18services->xpath('//s:service[@id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension"]/s:tag[@name="twig.extension"]');
    $q18twigTag = \is_array($q18tags) && \count($q18tags) === 1;
}
check($q18twigTag, 'Q18: services.xml tags EngageTwigExtension with twig.extension');

$q18conn = new QuizConnectionDouble();
$q18ttlService = new GameSessionService(
    $flags(['HollywoolEngage.config.gamesSessionTtlSeconds' => 30]),
    new ProfileStore($q18conn),
    new QuizPortDouble(),
    $q18conn,
    $q8registry,
);
$q18startQuiz = $q18ttlService->start($customer, $channel, 'quiz', $utc('2026-03-01 11:00:00.000'), 'en-GB');
check(($q18startQuiz['expiresInSeconds'] ?? null) === 237,
    'Q18: quiz TTL includes its 96 seconds of transport and feedback allowance');
$q18rowQuiz = $q18conn->rows[hash('sha256', (string) ($q18startQuiz['token'] ?? ''))] ?? [];
check(($q18rowQuiz['expires_at'] ?? '') === '2026-03-01 11:03:57.000',
    'Q18: quiz session row expires_at reflects raised 237s TTL');
$q18startPairs = $q18ttlService->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00.000'), 'en-GB');
check(($q18startPairs['expiresInSeconds'] ?? null) === 30,
    'Q18: pairs without durationMs keeps configured 30s TTL');

$q18css = (string) file_get_contents($src . '/Resources/public/hollywool-engage-quiz.css');
$q18minHeights = [];
if (preg_match_all('/([^{}@]+)\{([^{}]+)\}/', $q18css, $q18blocks, PREG_SET_ORDER) !== false) {
    foreach ($q18blocks as $q18block) {
        $selectors = array_map('trim', explode(',', $q18block[1]));
        if (preg_match('/min-height\s*:\s*(\d+)px/', $q18block[2], $mh) === 1) {
            foreach ($selectors as $sel) {
                $q18minHeights[$sel] = (int) $mh[1];
            }
        }
    }
}
foreach (['.hw-quiz__play', '.hw-quiz__again', '.hw-quiz__option'] as $q18sel) {
    check(($q18minHeights[$q18sel] ?? 0) >= 44, "Q18: $q18sel has min-height at least 44px");
}
$checks++;

// --- Q21: judge() uses stored deal question count, not numbers['questionCount'] ------

$q21nums3 = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionCount' => 3,
    'HollywoolEngage.config.gamesQuizPointsBest' => 80,
]), $channel);
$q21res8 = $quiz->judge($fixedDeal, $fastJournal, 25000, $q21nums3);
check($q21res8 !== null && $q21res8->moves === 8 && $q21res8->stats['correct'] === 8 && $q21res8->points === 80,
    'Q21: deal with 8 questions accepts 8 moves even when settings say QuestionCount 3');

$q21deal3 = [
    'durationMs' => 3 * 15000,
    'questionMs' => 15000,
    'questions' => \array_slice($fixedQuestions, 0, 3),
];
$q21nums8 = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionCount' => 8,
    'HollywoolEngage.config.gamesQuizPointsBest' => 80,
]), $channel);
$q21journal4 = [[0, 3000], [1, 6000], [2, 9000], [3, 12000]];
check($quiz->judge($q21deal3, $q21journal4, 15000, $q21nums8) === null,
    'Q21: deal with 3 questions rejects 4 moves even when settings say QuestionCount 8');
$checks++;

// --- Q22: start() saves numbers, public deal hides numbers/correct, finish() uses them

$q22conn = new QuizConnectionDouble();
$q22port = new QuizPortDouble();
$q22startFlags = $flags([
    'HollywoolEngage.config.gamesQuizQuestionCount' => 8,
    'HollywoolEngage.config.gamesQuizPointsBest' => 40,
]);
$q22startSvc = new GameSessionService($q22startFlags, new ProfileStore($q22conn), $q22port, $q22conn, $q8registry);
$q22start = $q22startSvc->start($customer, $channel, 'quiz', $utc('2026-03-01 11:00:00.000'), 'de-DE');
$legacyQuiz($q22conn, $q22start['token']);
check(($q22start['ok'] ?? null) === true, 'Q22: quiz start succeeds');
check(!$hasKeyRecursive($q22start, 'numbers'), 'Q22: public start answer carries no numbers key');
check(!$hasKeyRecursive($q22start, 'correct'), 'Q22: public start answer carries no correct key');

$q22row = $q22conn->rows[hash('sha256', (string) ($q22start['token'] ?? ''))] ?? [];
$q22stored = json_decode((string) ($q22row['deal'] ?? ''), true);
check(\is_array($q22stored['numbers'] ?? null)
    && ($q22stored['numbers']['pointsBest'] ?? null) === 40
    && ($q22stored['numbers']['minSeconds'] ?? null) === 5
    && ($q22stored['numbers']['locale'] ?? null) === 'de-DE',
    'Q22: stored row carries deal-time numbers including minSeconds, pointsBest and locale');

$q22journal = [];
$q22t = 0;
foreach ($q22stored['questions'] as $q22q) {
    $q22t += 3000;
    $q22journal[] = [(int) $q22q['correct'], $q22t];
}
$q22finishFlags = $flags([
    'HollywoolEngage.config.gamesQuizQuestionCount' => 3,
    'HollywoolEngage.config.gamesQuizPointsBest' => 10,
]);
$q22finishSvc = new GameSessionService($q22finishFlags, new ProfileStore($q22conn), $q22port, $q22conn, $q8registry);
$q22finish = $q22finishSvc->finish(
    $customer,
    'quiz',
    (string) $q22start['token'],
    (string) json_encode($q22journal),
    $channel,
    new \Shopware\Core\Framework\Context(),
    $utc('2026-03-01 11:00:30.000'),
    'en-GB',
);
check(($q22finish['ok'] ?? null) === true && ($q22finish['points'] ?? null) === 40 && ($q22finish['moves'] ?? null) === 8,
    'Q22: quiz finish scores by deal-time PointsBest 40 even when settings dropped to 10 and 3 questions');

$q22pairsConn = new QuizConnectionDouble();
$q22pairsPort = new QuizPortDouble();
$q22pairsStartSvc = new GameSessionService(
    $flags([
        'HollywoolEngage.config.gamesPairsCards' => 12,
        'HollywoolEngage.config.gamesPairsMinSeconds' => 5,
        'HollywoolEngage.config.gamesPairsPointsBest' => 40,
        'HollywoolEngage.config.gamesPairsPointsWorst' => 10,
    ]),
    new ProfileStore($q22pairsConn),
    $q22pairsPort,
    $q22pairsConn,
    $q8registry,
);
$q22pairsStart = $q22pairsStartSvc->start($customer, $channel, 'pairs', $utc('2026-03-01 11:00:00.000'), 'en-GB');
check(!$hasKeyRecursive($q22pairsStart, 'numbers'), 'Q22: non-DealFilter public start answer also hides numbers');
$q22pairsDeck = (array) ($q22pairsStart['deal']['deck'] ?? []);
$q22byPair = [];
foreach ($q22pairsDeck as $pos => $pair) {
    $q22byPair[$pair][] = $pos;
}
$q22pairsJournal = [];
$q22pt = 1000;
foreach ($q22byPair as $positions) {
    $q22pairsJournal[] = [$positions[0], $q22pt - 100];
    $q22pairsJournal[] = [$positions[1], $q22pt];
    $q22pt += 1000;
}
$q22pairsFinishSvc = new GameSessionService(
    $flags([
        'HollywoolEngage.config.gamesPairsCards' => 12,
        'HollywoolEngage.config.gamesPairsMinSeconds' => 30,
        'HollywoolEngage.config.gamesPairsPointsBest' => 10,
        'HollywoolEngage.config.gamesPairsPointsWorst' => 5,
    ]),
    new ProfileStore($q22pairsConn),
    $q22pairsPort,
    $q22pairsConn,
    $q8registry,
);
$q22pairsFinish = $q22pairsFinishSvc->finish(
    $customer,
    'pairs',
    (string) $q22pairsStart['token'],
    (string) json_encode($q22pairsJournal),
    $channel,
    new \Shopware\Core\Framework\Context(),
    $utc('2026-03-01 11:00:10.000'),
    'en-GB',
);
check(($q22pairsFinish['ok'] ?? null) === true && ($q22pairsFinish['points'] ?? null) === 40,
    'Q22: MinSeconds 5 at deal vs 30 at finish does not give tooFast and awards deal-time PointsBest 40');

$q22awardOffConn = new QuizConnectionDouble();
$q22awardPort = new QuizPortDouble();
$q22awardStart = (new GameSessionService($q22startFlags, new ProfileStore($q22awardOffConn), $q22awardPort, $q22awardOffConn, $q8registry))
    ->start($customer, $channel, 'quiz', $utc('2026-03-01 11:00:00.000'), 'en-GB');
$legacyQuiz($q22awardOffConn, $q22awardStart['token']);
$q22awardRow = $q22awardOffConn->rows[hash('sha256', (string) ($q22awardStart['token'] ?? ''))] ?? [];
$q22awardStored = json_decode((string) ($q22awardRow['deal'] ?? ''), true);
$q22awardJournal = [];
$q22at = 0;
foreach ($q22awardStored['questions'] as $q22aq) {
    $q22at += 3000;
    $q22awardJournal[] = [(int) $q22aq['correct'], $q22at];
}
$q22awardFinish = (new GameSessionService(
    $flags(['HollywoolEngage.config.awarding' => false]),
    new ProfileStore($q22awardOffConn),
    $q22awardPort,
    $q22awardOffConn,
    $q8registry,
))->finish(
    $customer,
    'quiz',
    (string) $q22awardStart['token'],
    (string) json_encode($q22awardJournal),
    $channel,
    new \Shopware\Core\Framework\Context(),
    $utc('2026-03-01 11:00:30.000'),
    'en-GB',
);
check(($q22awardFinish['ok'] ?? null) === true && ($q22awardFinish['points'] ?? null) === 0
    && $q22awardPort->calls === []
    && ($q22awardOffConn->rows[hash('sha256', (string) $q22awardStart['token'])]['accepted_at'] ?? null) !== null,
    'Q22: awarding flag still uses live settings at finish: the party is accepted with points 0 and no port call');
$checks++;

// --- Q23: legacy row without numbers falls back to current settings ------------------

$q23conn = new QuizConnectionDouble();
$q23port = new QuizPortDouble();
$q23token = bin2hex(random_bytes(32));
$q23conn->rows[hash('sha256', $q23token)] = [
    'id' => random_bytes(16),
    'customer_id' => hex2bin($customer),
    'sales_channel_id' => hex2bin($channel),
    'game_type' => 'quiz',
    'deal' => (string) json_encode($fixedDeal),
    'started_at' => '2026-03-01 11:00:00.000',
    'expires_at' => '2026-03-01 11:10:00.000',
    'accepted_at' => null,
    'result_points' => 0,
    'result_moves' => 0,
];
$q23svc = new GameSessionService(
    $flags(['HollywoolEngage.config.gamesQuizPointsBest' => 60]),
    new ProfileStore($q23conn),
    $q23port,
    $q23conn,
    $q8registry,
);
$q23finish = $q23svc->finish(
    $customer,
    'quiz',
    $q23token,
    (string) json_encode($fastJournal),
    $channel,
    new \Shopware\Core\Framework\Context(),
    $utc('2026-03-01 11:00:30.000'),
    'en-GB',
);
check(($q23finish['ok'] ?? null) === true && ($q23finish['points'] ?? null) === 60 && ($q23finish['moves'] ?? null) === 8,
    'Q23: legacy session row without numbers is judged by current settings');
$checks++;

// --- Q24: exact step boundaries on timeout and answer --------------------------------

$q24deal = [
    'durationMs' => 15000,
    'questionMs' => 5000,
    'questions' => \array_slice($fixedQuestions, 0, 3),
];
$q24nums = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionCount' => 3,
    'HollywoolEngage.config.gamesQuizQuestionMs' => 5000,
    'HollywoolEngage.config.gamesQuizMinAnswerMs' => 2000,
    'HollywoolEngage.config.gamesQuizFastMs' => 5000,
    'HollywoolEngage.config.gamesQuizTargetUnits' => 6,
    'HollywoolEngage.config.gamesQuizMinUnits' => 1,
    'HollywoolEngage.config.gamesQuizPointsBest' => 60,
]), $channel);
$q24exactTimeoutAndAnswer = $quiz->judge($q24deal, [[0, 786], [-1, 5786], [2, 10786]], 12000, $q24nums);
check($q24exactTimeoutAndAnswer !== null
    && $q24exactTimeoutAndAnswer->moves === 3
    && $q24exactTimeoutAndAnswer->stats['answered'] === 2
    && $q24exactTimeoutAndAnswer->stats['correct'] === 1,
    'Q24: timeout and answer at exact QuestionMs step are accepted');
$q24lateTimeout = $quiz->judge($q24deal, [[0, 786], [-1, 5787], [2, 6503]], 12000, $q24nums);
check($q24lateTimeout !== null
    && $q24lateTimeout->moves === 3
    && $q24lateTimeout->stats === ['answered' => 2, 'correct' => 0, 'fast' => 0, 'units' => 0, 'streak' => 0]
    && $q24lateTimeout->points === 0,
    'Q24: timeout at QuestionMs + 1 is accepted with zero units');
check($quiz->judge($q24deal, [[0, 786], [1, 5787]], 12000, $q24nums) === null,
    'Q24: answer at QuestionMs + 1 is rejected');
$checks++;

// --- Q25: template countdown, snippets, no style.transition and JS clamp/tick --------

$q25dom = new \DOMDocument();
$q25html = preg_replace('/\{#.*?#\}/s', '', $quizTwig) ?? '';
$q25html = preg_replace('/\{%.*?%\}/s', '', $q25html) ?? '';
$q25html = preg_replace('/\{\{.*?\}\}/s', 'stub', $q25html) ?? '';
@$q25dom->loadHTML('<?xml encoding="utf-8" ?>' . $q25html, \LIBXML_NOERROR);
$q25xpath = new \DOMXPath($q25dom);
$q25timers = $q25xpath->query('//*[@role="timer"]');
check($q25timers !== false && $q25timers->length === 1, 'Q25: template carries one role="timer" element');
$q25timerNode = ($q25timers !== false && $q25timers->length === 1) ? $q25timers->item(0) : null;
$q25inHidden = $q25timerNode !== null
    && $q25xpath->evaluate('count(ancestor-or-self::*[@aria-hidden="true"])', $q25timerNode) > 0;
check($q25timerNode instanceof \DOMElement
    && $q25timerNode->hasAttribute('data-hw-engage-quiz-left')
    && !$q25timerNode->hasAttribute('aria-live')
    && !$q25inHidden,
    'Q25: role="timer" has data-hw-engage-quiz-left, no aria-live, and sits outside aria-hidden="true"');
$q25roots = $q25xpath->query('//*[@data-hw-engage-game="quiz" and @data-text-seconds-left]');
check($q25roots !== false && $q25roots->length === 1, 'Q25: quiz root carries data-text-seconds-left');

$q25secondsOk = true;
foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $q25locale) {
    $q25data = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $q25locale . '.json'), true);
    $q25val = $q25data['hollywool']['engage']['game']['quiz']['secondsLeft'] ?? null;
    if (!\is_string($q25val) || !str_contains($q25val, '%d')) {
        $q25secondsOk = false;
    }
}
check($q25secondsOk, 'Q25: secondsLeft exists in four locale snippets and contains %d');
check(!str_contains($quizJs, 'style.transition'), 'Q25: quiz script contains no style.transition');
check(preg_match('/\.hw-quiz__timer-bar\s*\{[^}]*transition\s*:/', $q18css) === 0, 'Q25: timer bar follows the clock without a CSS transition');

$q25Harness = <<<'JS'
const assert = require('assert');
const quizJsPath = process.argv[2];
const apiJsPath = process.argv[3];

function makeEl(tag, attrs = {}) {
    return {
        tagName: tag.toUpperCase(),
        attrs: Object.assign({}, attrs),
        children: [],
        listeners: {},
        style: {},
        className: '',
        hidden: false,
        disabled: false,
        type: '',
        _text: '',
        _textWrites: 0,
        get textContent() { return this._text; },
        set textContent(v) { this._text = String(v); this._textWrites += 1; },
        set innerHTML(_) { throw new Error('innerHTML forbidden'); },
        set innerText(_) { throw new Error('innerText forbidden'); },
        get firstChild() { return this.children[0] || null; },
        appendChild(child) { this.children.push(child); return child; },
        removeChild(child) {
            const idx = this.children.indexOf(child);
            if (idx !== -1) this.children.splice(idx, 1);
            return child;
        },
        getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; },
        setAttribute(name, value) { this.attrs[name] = String(value); },
        classList: { _names: [], add(name) { this._names.push(name); }, contains(name) { return this._names.indexOf(name) !== -1; } },
        addEventListener(ev, fn) {
            this.listeners[ev] = this.listeners[ev] || [];
            this.listeners[ev].push(fn);
        },
        click() {
            if (this.disabled) return;
            for (const fn of (this.listeners.click || [])) fn();
        },
        querySelector(sel) { return this._bySel && this._bySel[sel] || null; },
        querySelectorAll(sel) {
            if (sel === 'button') return this.children.filter(c => c.tagName === 'BUTTON');
            return [];
        },
        getBoundingClientRect() { return { width: 100 }; },
    };
}

let nowMs = 20000;
Date.now = () => nowMs;
let nextTimerId = 1;
const timers = new Map();
const setTimeoutMock = (fn, delay) => {
    const id = nextTimerId++;
    timers.set(id, { id, fn, delay: Number(delay) || 0 });
    return id;
};
const clearTimeoutMock = (id) => { timers.delete(id); };
function fireReveal() {
    const entry = Array.from(timers.values()).find(t => t.delay === 1100);
    assert.ok(entry, 'reveal pause scheduled, have ' + Array.from(timers.values()).map(t => t.delay).join(','));
    timers.clear();
    entry.fn();
}

const root = makeEl('section', {
    'data-hw-engage-game': 'quiz',
    'data-start': '/account/club/games/quiz/start',
    'data-finish': '/account/club/games/quiz/finish',
    'data-text-play': 'Play',
    'data-text-play-again': 'Play again',
    'data-text-question-of': 'Question %d of %d',
    'data-text-seconds-left': '%d s left',
    'data-text-result': 'Correct: %d of %d (fast: %d).',
    'data-text-result-points': 'Points: %d.',
    'data-text-result-zero': 'Zero points.',
    'data-text-error': 'Generic error.',
});
const playBtn = makeEl('button');
const cardEl = makeEl('div'); cardEl.hidden = true;
const progressEl = makeEl('p');
const barEl = makeEl('div');
const leftEl = makeEl('span');
const questionEl = makeEl('h2');
const optionsEl = makeEl('div');
const resultEl = makeEl('p');
const againBtn = makeEl('button'); againBtn.hidden = true;
root._bySel = {
    '[data-hw-engage-quiz-play]': playBtn,
    '[data-hw-engage-quiz-card]': cardEl,
    '[data-hw-engage-quiz-progress]': progressEl,
    '[data-hw-engage-quiz-bar]': barEl,
    '[data-hw-engage-quiz-left]': leftEl,
    '[data-hw-engage-quiz-question]': questionEl,
    '[data-hw-engage-quiz-options]': optionsEl,
    '[data-hw-engage-quiz-result]': resultEl,
    '[data-hw-engage-quiz-again]': againBtn,
};

let finishCalls = [];
globalThis.URLSearchParams = URLSearchParams;
globalThis.window = {
    setTimeout: setTimeoutMock,
    clearTimeout: clearTimeoutMock,
    addEventListener() {},
    fetch: (url, opts) => {
        const u = String(url);
        if (u.endsWith('/start')) {
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({
                    ok: true,
                    token: 'b'.repeat(64),
                    minSeconds: 5,
                    deal: {
                        questionMs: 5000,
                        questions: [
                            { id: 'q01', q: 'One?', options: ['A', 'B', 'C', 'D'] },
                            { id: 'q02', q: 'Two?', options: ['E', 'F', 'G', 'H'] },
                            { id: 'q03', q: 'Three?', options: ['I', 'J', 'K', 'L'] },
                        ],
                    },
                }),
            });
        }
        finishCalls.push(JSON.parse(opts.body.get('moves')));
        return Promise.resolve({
            status: 200,
            json: () => Promise.resolve({ ok: true, points: 30, stats: { correct: 2, fast: 1 } }),
        });
    },
};
globalThis.document = {
    querySelectorAll(sel) { return sel === '[data-hw-engage-game="quiz"]' ? [root] : []; },
    createElement(tag) { return makeEl(tag); },
};

require(apiJsPath);
require(quizJsPath);

async function flush() {
    for (let i = 0; i < 12; i++) await Promise.resolve();
}

(async () => {
    playBtn.click();
    await flush();

    // Initial bar width and countdown at t=0 of Q1.
    assert.strictEqual(barEl.style.transition, undefined);
    assert.strictEqual(barEl.style.width, '100%');
    assert.strictEqual(leftEl.textContent, '5 s left');
    const writesAtStart = leftEl._textWrites;

    // Tick at +200ms: bar moves to 96%, seconds stays 5 (no redundant text write).
    nowMs += 200;
    const tick1 = Array.from(timers.values()).find(t => t.delay === 200);
    assert.ok(tick1, '200ms bar tick scheduled');
    timers.delete(tick1.id);
    tick1.fn();
    assert.strictEqual(barEl.style.width, '96%');
    assert.strictEqual(leftEl.textContent, '5 s left');
    assert.strictEqual(leftEl._textWrites, writesAtStart);

    // Tick at +1000ms total: bar moves to 80%, seconds updates to 4.
    nowMs += 800;
    const tick2 = Array.from(timers.values()).find(t => t.delay === 200);
    assert.ok(tick2, 'next 200ms tick scheduled');
    timers.delete(tick2.id);
    tick2.fn();
    assert.strictEqual(barEl.style.width, '80%');
    assert.strictEqual(leftEl.textContent, '4 s left');
    assert.strictEqual(leftEl._textWrites, writesAtStart + 1);

    // Answer Q1 at +1200ms total; the reveal pause ends before Q2 renders.
    nowMs += 200;
    optionsEl.children[0].click();
    fireReveal();
    assert.strictEqual(barEl.style.width, '100%');
    assert.strictEqual(leftEl.textContent, '5 s left');

    // Q2 times out 700ms late (+5700ms after Q1 -> elapsed 6900ms, real time kept).
    nowMs += 5700;
    const q2Timer = Array.from(timers.values()).find(t => t.delay === 5000);
    assert.ok(q2Timer, 'Q2 timeout scheduled');
    timers.delete(q2Timer.id);
    q2Timer.fn();
    fireReveal();

    // Q3 answered at +700ms after Q2 timeout (elapsed 7600ms, step 700ms from 6900).
    nowMs += 700;
    optionsEl.children[2].click();
    fireReveal();
    await flush();

    // Both tick and question timers must be cleared after round end.
    assert.strictEqual(timers.size, 0, 'all question and tick timers cleared after finish');
    assert.strictEqual(finishCalls.length, 1);
    assert.deepStrictEqual(finishCalls[0], [[0, 1200], [-1, 6900], [2, 7600]]);

    // Round 2: clicking an option strictly after questionMs without the timer firing
    // writes a timeout [-1, elapsed] instead of an answer; clicking before questionMs
    // keeps the chosen answer.
    againBtn.click();
    await flush();
    nowMs += 5001;
    optionsEl.children[0].click();
    fireReveal();
    nowMs += 5700;
    optionsEl.children[1].click();
    fireReveal();
    nowMs += 4999;
    optionsEl.children[2].click();
    fireReveal();
    await flush();
    assert.strictEqual(timers.size, 0, 'round 2 clears all timers after finish');
    assert.strictEqual(finishCalls.length, 2);
    assert.deepStrictEqual(finishCalls[1], [[-1, 5001], [-1, 10701], [2, 15700]]);
})().catch(err => {
    console.error(err);
    process.exit(1);
});
JS;

$q25Tmp = tempnam(sys_get_temp_dir(), 'hw_quiz_q25_');
file_put_contents($q25Tmp, $q25Harness);
$q25Out = [];
$q25Rc = 0;
exec(
    'node ' . escapeshellarg($q25Tmp) . ' ' . escapeshellarg($quizJsPath) . ' ' . escapeshellarg($src . '/Resources/public/hollywool-engage-api.js') . ' 2>&1',
    $q25Out,
    $q25Rc,
);
@unlink($q25Tmp);
check($q25Rc === 0, 'Q25: quiz real time, late click timeout, 200ms bar tick and countdown text pass: ' . implode("\n", $q25Out));
$checks++;

// --- Q26: late timeout keeps real time and fast bonus on next answer (S10-A4) --------

$q26deal = [
    'durationMs' => 45000,
    'questionMs' => 15000,
    'questions' => [
        ['id' => 'q01', 'q' => 'One', 'options' => ['a', 'b', 'c', 'd'], 'correct' => 0],
        ['id' => 'q02', 'q' => 'Two', 'options' => ['a', 'b', 'c', 'd'], 'correct' => 0],
        ['id' => 'q03', 'q' => 'Three', 'options' => ['a', 'b', 'c', 'd'], 'correct' => 0],
    ],
];
$q26nums = $quiz->numbers($flags([
    'HollywoolEngage.config.gamesQuizQuestionCount' => 3,
    'HollywoolEngage.config.gamesQuizQuestionMs' => 15000,
    'HollywoolEngage.config.gamesQuizMinAnswerMs' => 2000,
    'HollywoolEngage.config.gamesQuizFastMs' => 5000,
    'HollywoolEngage.config.gamesQuizTargetUnits' => 16,
    'HollywoolEngage.config.gamesQuizMinUnits' => 4,
    'HollywoolEngage.config.gamesQuizPointsBest' => 100,
]), $channel);
$q26late = $quiz->judge($q26deal, [[0, 3000], [-1, 18700], [0, 23200]], 25000, $q26nums);
check($q26late !== null
    && $q26late->moves === 3
    && $q26late->stats === ['answered' => 2, 'correct' => 2, 'fast' => 2, 'units' => 4, 'streak' => 1]
    && $q26late->points === 25,
    'Q26: late timeout journal [[0,3000],[-1,18700],[0,23200]] scores 2 correct, 2 fast, 4 units, 25 points');
$q26control = $quiz->judge($q26deal, [[0, 3000], [-1, 18000], [0, 22500]], 25000, $q26nums);
check($q26control !== null
    && $q26control->moves === 3
    && $q26control->stats === ['answered' => 2, 'correct' => 2, 'fast' => 2, 'units' => 4, 'streak' => 1]
    && $q26control->points === 25,
    'Q26: on-time control journal [[0,3000],[-1,18000],[0,22500]] yields identical stats and 25 points');
$checks++;

// --- Q27: answer step bounds stay enforced, judge has no total durationMs cap --------

check($quiz->judge($q26deal, [[0, 15001]], 20000, $q26nums) === null,
    'Q27: first answer with step QuestionMs + 1 is rejected');
check($quiz->judge($q26deal, [[0, 3000], [0, 18001]], 20000, $q26nums) === null,
    'Q27: later answer with step QuestionMs + 1 is rejected');
$q27lateAnswer = $quiz->judge($q26deal, [[0, 3000], [-1, 44000], [0, 46000]], 50000, $q26nums);
check($q27lateAnswer !== null
    && $q27lateAnswer->moves === 3
    && $q27lateAnswer->stats === ['answered' => 2, 'correct' => 2, 'fast' => 2, 'units' => 4, 'streak' => 1]
    && $q27lateAnswer->points === 25,
    'Q27: answer with t above durationMs is accepted when step is within QuestionMs');
$q27lateLastTimeout = $quiz->judge($q26deal, [[0, 3000], [0, 6000], [-1, 46000]], 50000, $q26nums);
check($q27lateLastTimeout !== null
    && $q27lateLastTimeout->moves === 3
    && $q27lateLastTimeout->stats === ['answered' => 2, 'correct' => 2, 'fast' => 2, 'units' => 4, 'streak' => 2]
    && $q27lateLastTimeout->points === 25,
    'Q27: last timeout with t above durationMs is accepted and adds zero units');
$checks++;

// --- Q28: zero-step timeout accepted with zero units (S10-A4) ------------------------

$q28firstZero = $quiz->judge($q26deal, [[-1, 0], [0, 3000], [0, 6000]], 10000, $q26nums);
check($q28firstZero !== null
    && $q28firstZero->moves === 3
    && $q28firstZero->stats === ['answered' => 2, 'correct' => 2, 'fast' => 2, 'units' => 4, 'streak' => 2]
    && $q28firstZero->points === 25,
    'Q28: leading timeout at t=0 is accepted with zero units');
$q28midZero = $quiz->judge($q26deal, [[0, 3000], [-1, 3000], [0, 6000]], 10000, $q26nums);
check($q28midZero !== null
    && $q28midZero->moves === 3
    && $q28midZero->stats === ['answered' => 2, 'correct' => 2, 'fast' => 2, 'units' => 4, 'streak' => 1]
    && $q28midZero->points === 25,
    'Q28: zero-step timeout after answer is accepted with zero units');
$q28onlyZero = $quiz->judge($q26deal, [[-1, 0]], 10000, $q26nums);
check($q28onlyZero !== null
    && $q28onlyZero->moves === 1
    && $q28onlyZero->stats === ['answered' => 0, 'correct' => 0, 'fast' => 0, 'units' => 0, 'streak' => 0]
    && $q28onlyZero->points === 0,
    'Q28: single timeout with zero step yields zero units and zero points');
check($quiz->judge($q26deal, [[0, 3000], [-1, 2999]], 10000, $q26nums) === null,
    'Q28: timeout with decreasing timestamp is still rejected');
$checks++;

// --- Q29: review journal with 3s timer delay matches zero-delay control (S10-A5) -----

$q29lateJournal = [
    [0, 14500],
    [1, 29000],
    [2, 43500],
    [3, 58000],
    [-1, 76000],
    [-1, 91000],
    [-1, 106000],
    [3, 120500],
];
$q29controlJournal = [
    [0, 14500],
    [1, 29000],
    [2, 43500],
    [3, 58000],
    [-1, 73000],
    [-1, 88000],
    [-1, 103000],
    [3, 117500],
];
$q29late = $quiz->judge($fixedDeal, $q29lateJournal, 125000, $q4nums);
$q29control = $quiz->judge($fixedDeal, $q29controlJournal, 125000, $q4nums);
check($q29late !== null
    && $q29control !== null
    && $q29late->moves === 8
    && $q29late->stats === ['answered' => 5, 'correct' => 5, 'fast' => 0, 'units' => 5, 'streak' => 4]
    && $q29control->stats === $q29late->stats
    && $q29late->points === 31
    && $q29late->points === $q29control->points,
    'Q29: 3s late review journal gives 5 correct and the same 31 points as 0s control');
$checks++;

// --- Q30: answer past questionCount * questionMs with valid step is accepted (S10-A5)

$q30deal = [
    'durationMs' => 3 * 15000 + 15000,
    'questionMs' => 15000,
    'questions' => \array_slice($fixedQuestions, 0, 3),
];
$q30overCount = $quiz->judge($q30deal, [[0, 15000], [-1, 35000], [2, 46000]], 50000, $q26nums);
check($q30overCount !== null
    && $q30overCount->moves === 3
    && $q30overCount->stats === ['answered' => 2, 'correct' => 2, 'fast' => 0, 'units' => 2, 'streak' => 1],
    'Q30: answer past questionCount * questionMs with step within questionMs is accepted');
$q30overDuration = $quiz->judge($q30deal, [[0, 15000], [-1, 55000], [2, 65000]], 70000, $q26nums);
check($q30overDuration !== null
    && $q30overDuration->moves === 3
    && $q30overDuration->stats === ['answered' => 2, 'correct' => 2, 'fast' => 0, 'units' => 2, 'streak' => 1],
    'Q30: answer past deal durationMs with step within questionMs is accepted');
$checks++;

// --- Q31: step bound, monotonic time and move count still hold (S10-A5) --------------

check($quiz->judge($q30deal, [[0, 15001]], 20000, $q26nums) === null,
    'Q31: first answer with step questionMs + 1 is rejected');
check($quiz->judge($q30deal, [[-1, 20000], [1, 35001]], 40000, $q26nums) === null,
    'Q31: answer after timeout with step questionMs + 1 is rejected');
check($quiz->judge($q30deal, [[0, 10000], [1, 9999]], 20000, $q26nums) === null,
    'Q31: answer with decreasing timestamp is rejected');
check($quiz->judge($q30deal, [[0, 10000], [-1, 9999]], 20000, $q26nums) === null,
    'Q31: timeout with decreasing timestamp is rejected');
check($quiz->judge($q30deal, [[0, 3000], [1, 6000], [2, 9000], [3, 12000]], 15000, $q26nums) === null,
    'Q31: extra move beyond question count is rejected');
$checks++;

// --- Q32: quiz screen timer tracks lastMoveMs across render delay (S-INT3) ----------

$q32Harness = <<<'JS'
const assert = require('node:assert/strict');
const quizJsPath = process.argv[2];
const apiJsPath = process.argv[3];

let nowMs = 1000000;
Date.now = () => nowMs;
let nextTimerId = 1;
const timers = new Map();
function setTimeoutMock(fn, delay) {
    const id = nextTimerId++;
    timers.set(id, { id, fn, delay });
    return id;
}
function clearTimeoutMock(id) {
    timers.delete(id);
}
function fireReveal() {
    const entry = Array.from(timers.values()).find(t => t.delay === 1100);
    assert.ok(entry, 'reveal pause scheduled, have ' + Array.from(timers.values()).map(t => t.delay).join(','));
    timers.clear();
    entry.fn();
}

let renderDelayOnQ2 = false;
function makeEl(tag, isQuestion) {
    const listeners = {};
    let text = '';
    const el = {
        tagName: tag.toUpperCase(),
        type: '',
        className: '',
        hidden: false,
        disabled: false,
        style: {},
        attrs: {},
        children: [],
        get textContent() { return text; },
        set textContent(v) {
            text = String(v);
            if (isQuestion && renderDelayOnQ2 && text === 'Two?') {
                nowMs += 300;
            }
        },
        getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; },
        setAttribute(k, v) { this.attrs[k] = String(v); },
        classList: { _names: [], add(name) { this._names.push(name); }, contains(name) { return this._names.indexOf(name) !== -1; } },
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        appendChild(child) { this.children.push(child); return child; },
        removeChild(child) { const i = this.children.indexOf(child); if (i >= 0) this.children.splice(i, 1); },
        get firstChild() { return this.children[0] || null; },
        querySelector(sel) { return this._bySel && this._bySel[sel] || null; },
        querySelectorAll(sel) { return sel === 'button' ? this.children.slice() : []; },
        click() { (listeners.click || []).forEach(fn => fn({})); },
    };
    return el;
}

const root = makeEl('section', false);
root.attrs = {
    'data-hw-engage-game': 'quiz',
    'data-start': '/start',
    'data-finish': '/finish',
    'data-text-question-of': 'Question %d of %d',
    'data-text-seconds-left': '%d s left',
    'data-text-result': '%d of %d, fast %d',
    'data-text-result-points': '%d points',
    'data-text-result-zero': '0 points',
    'data-text-error': 'Err',
};
const playBtn = makeEl('button', false);
const cardEl = makeEl('div', false); cardEl.hidden = true;
const progressEl = makeEl('p', false);
const barEl = makeEl('div', false);
const leftEl = makeEl('span', false);
const questionEl = makeEl('p', true);
const optionsEl = makeEl('div', false);
const resultEl = makeEl('p', false);
const againBtn = makeEl('button', false); againBtn.hidden = true;
root._bySel = {
    '[data-hw-engage-quiz-play]': playBtn,
    '[data-hw-engage-quiz-card]': cardEl,
    '[data-hw-engage-quiz-progress]': progressEl,
    '[data-hw-engage-quiz-bar]': barEl,
    '[data-hw-engage-quiz-left]': leftEl,
    '[data-hw-engage-quiz-question]': questionEl,
    '[data-hw-engage-quiz-options]': optionsEl,
    '[data-hw-engage-quiz-result]': resultEl,
    '[data-hw-engage-quiz-again]': againBtn,
};

const finishCalls = [];
globalThis.URLSearchParams = URLSearchParams;
globalThis.window = {
    setTimeout: setTimeoutMock,
    clearTimeout: clearTimeoutMock,
    addEventListener() {},
    fetch: (url, opts) => {
        if (String(url).endsWith('/start')) {
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({
                    ok: true,
                    token: 'c'.repeat(64),
                    minSeconds: 0,
                    deal: {
                        questionMs: 5000,
                        questions: [
                            { id: 'q01', q: 'One?', options: ['A', 'B'] },
                            { id: 'q02', q: 'Two?', options: ['C', 'D'] },
                        ],
                    },
                }),
            });
        }
        finishCalls.push(JSON.parse(opts.body.get('moves')));
        return Promise.resolve({
            status: 200,
            json: () => Promise.resolve({ ok: true, points: 10, stats: { correct: 1, fast: 0 } }),
        });
    },
};
globalThis.document = {
    querySelectorAll(sel) { return sel === '[data-hw-engage-game="quiz"]' ? [root] : []; },
    createElement(tag) { return makeEl(tag, false); },
};

require(apiJsPath);
require(quizJsPath);

async function flush() {
    for (let i = 0; i < 12; i++) await Promise.resolve();
}

(async () => {
    // Round 1: Q2 render takes 300ms, click 4800ms after Q2 shown (5100ms after lastMoveMs).
    // Shown left at click time must NOT be positive (0 s left), and move is timeout (-1).
    renderDelayOnQ2 = true;
    playBtn.click();
    await flush();

    nowMs += 1000;
    optionsEl.children[0].click(); // Q1 answered at 1000ms; Q2 render adds +300ms -> 1300ms.
    fireReveal();

    // Check that Q2 timer accounts for the 300ms render delay (delay <= 4700ms).
    const q2Timer = Array.from(timers.values()).find(t => t.delay > 200);
    assert.ok(q2Timer && q2Timer.delay === 4700, 'Q2 timeout delay must be 4700ms after 300ms render, got ' + (q2Timer && q2Timer.delay));

    // Advance 4800ms after Q2 shown (4600ms + tick, then +200ms + tick).
    nowMs += 4600;
    let tick = Array.from(timers.values()).find(t => t.delay === 200);
    assert.ok(tick);
    timers.delete(tick.id);
    tick.fn();
    assert.strictEqual(leftEl.textContent, '1 s left');

    nowMs += 200;
    tick = Array.from(timers.values()).find(t => t.delay === 200);
    if (tick) {
        timers.delete(tick.id);
        tick.fn();
    }
    assert.strictEqual(leftEl.textContent, '0 s left', 'shown left at +4800ms after 300ms render must be 0 s left');
    optionsEl.children[1].click();
    fireReveal();
    await flush();
    assert.strictEqual(finishCalls[0][1][0], -1, 'click at +4800ms after 300ms render is timeout');

    // Round 2: Q2 render takes 300ms, click 4600ms after Q2 shown (4900ms after lastMoveMs, 100ms left).
    againBtn.click();
    await flush();
    nowMs += 1000;
    optionsEl.children[0].click();
    fireReveal();
    nowMs += 4600;
    tick = Array.from(timers.values()).find(t => t.delay === 200);
    assert.ok(tick);
    timers.delete(tick.id);
    tick.fn();
    assert.strictEqual(leftEl.textContent, '1 s left');
    optionsEl.children[1].click();
    fireReveal();
    await flush();
    assert.strictEqual(finishCalls[1][1][0], 1, 'click at +4600ms while 1 s left is recorded as answer');
})().catch(err => {
    console.error(err);
    process.exit(1);
});
JS;

$q32Tmp = tempnam(sys_get_temp_dir(), 'hw_quiz_q32_');
file_put_contents($q32Tmp, $q32Harness);
$q32Out = [];
$q32Rc = 0;
exec(
    'node ' . escapeshellarg($q32Tmp) . ' ' . escapeshellarg($quizJsPath) . ' ' . escapeshellarg($src . '/Resources/public/hollywool-engage-api.js') . ' 2>&1',
    $q32Out,
    $q32Rc,
);
@unlink($q32Tmp);
check($q32Rc === 0, 'Q32: quiz screen timer aligns with lastMoveMs across render delay: ' . implode("\n", $q32Out));
$checks++;

// --- Q33: quiz pick() captures click timestamp before stopping timers (S-INT4) -------

$q33Harness = <<<'JS'
const assert = require('node:assert/strict');
const quizJsPath = process.argv[2];
const apiJsPath = process.argv[3];

let nowMs = 1000000;
Date.now = () => nowMs;
let nextTimerId = 1;
const timers = new Map();
function setTimeoutMock(fn, delay) {
    const id = nextTimerId++;
    timers.set(id, { id, fn, delay });
    return id;
}
function clearTimeoutMock(id) {
    if (timers.has(id)) {
        timers.delete(id);
        // Simulate 2ms handler cleanup delay when stopping timers.
        nowMs += 2;
    }
}
function fireReveal() {
    const entry = Array.from(timers.values()).find(t => t.delay === 1100);
    assert.ok(entry, 'reveal pause scheduled, have ' + Array.from(timers.values()).map(t => t.delay).join(','));
    timers.clear();
    entry.fn();
}

function makeEl(tag) {
    const listeners = {};
    return {
        tagName: tag.toUpperCase(),
        type: '',
        className: '',
        hidden: false,
        disabled: false,
        style: {},
        attrs: {},
        children: [],
        textContent: '',
        getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; },
        setAttribute(k, v) { this.attrs[k] = String(v); },
        classList: { _names: [], add(name) { this._names.push(name); }, contains(name) { return this._names.indexOf(name) !== -1; } },
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        appendChild(child) { this.children.push(child); return child; },
        removeChild(child) { const i = this.children.indexOf(child); if (i >= 0) this.children.splice(i, 1); },
        get firstChild() { return this.children[0] || null; },
        querySelector(sel) { return this._bySel && this._bySel[sel] || null; },
        querySelectorAll(sel) { return sel === 'button' ? this.children.slice() : []; },
        click() { (listeners.click || []).forEach(fn => fn({})); },
    };
}

const root = makeEl('section');
root.attrs = {
    'data-hw-engage-game': 'quiz',
    'data-start': '/start',
    'data-finish': '/finish',
    'data-text-question-of': 'Question %d of %d',
    'data-text-seconds-left': '%d s left',
    'data-text-result': '%d of %d, fast %d',
    'data-text-result-points': '%d points',
    'data-text-result-zero': '0 points',
    'data-text-error': 'Err',
};
const playBtn = makeEl('button');
const cardEl = makeEl('div'); cardEl.hidden = true;
const progressEl = makeEl('p');
const barEl = makeEl('div');
const leftEl = makeEl('span');
const questionEl = makeEl('h2');
const optionsEl = makeEl('div');
const resultEl = makeEl('p');
const againBtn = makeEl('button'); againBtn.hidden = true;
root._bySel = {
    '[data-hw-engage-quiz-play]': playBtn,
    '[data-hw-engage-quiz-card]': cardEl,
    '[data-hw-engage-quiz-progress]': progressEl,
    '[data-hw-engage-quiz-bar]': barEl,
    '[data-hw-engage-quiz-left]': leftEl,
    '[data-hw-engage-quiz-question]': questionEl,
    '[data-hw-engage-quiz-options]': optionsEl,
    '[data-hw-engage-quiz-result]': resultEl,
    '[data-hw-engage-quiz-again]': againBtn,
};

const finishCalls = [];
globalThis.URLSearchParams = URLSearchParams;
globalThis.window = {
    setTimeout: setTimeoutMock,
    clearTimeout: clearTimeoutMock,
    addEventListener() {},
    fetch: (url, opts) => {
        if (String(url).endsWith('/start')) {
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({
                    ok: true,
                    token: 'd'.repeat(64),
                    minSeconds: 0,
                    deal: {
                        questionMs: 5000,
                        questions: [{ id: 'q01', q: 'One?', options: ['A', 'B'] }],
                    },
                }),
            });
        }
        finishCalls.push(JSON.parse(opts.body.get('moves')));
        return Promise.resolve({
            status: 200,
            json: () => Promise.resolve({ ok: true, points: 10, stats: { correct: 1, fast: 0 } }),
        });
    },
};
globalThis.document = {
    querySelectorAll(sel) { return sel === '[data-hw-engage-game="quiz"]' ? [root] : []; },
    createElement(tag) { return makeEl(tag); },
};

require(apiJsPath);
require(quizJsPath);

async function flush() {
    for (let i = 0; i < 12; i++) await Promise.resolve();
}

(async () => {
    playBtn.click();
    await flush();
    nowMs += 4999;
    optionsEl.children[1].click();
    fireReveal();
    await flush();
    assert.deepStrictEqual(finishCalls[0], [[1, 4999]], 'click at 4999ms with 2ms timer cleanup delay must record answer [1, 4999]');
})().catch(err => {
    console.error(err);
    process.exit(1);
});
JS;

$q33Tmp = tempnam(sys_get_temp_dir(), 'hw_quiz_q33_');
file_put_contents($q33Tmp, $q33Harness);
$q33Out = [];
$q33Rc = 0;
exec(
    'node ' . escapeshellarg($q33Tmp) . ' ' . escapeshellarg($quizJsPath) . ' ' . escapeshellarg($src . '/Resources/public/hollywool-engage-api.js') . ' 2>&1',
    $q33Out,
    $q33Rc,
);
@unlink($q33Tmp);
check($q33Rc === 0, 'Q33: quiz pick() captures click timestamp before timer cleanup delay: ' . implode("\n", $q33Out));
$checks++;

// Also verify quiz.html.twig accessibility attributes for keyboard play.
$quizTwigText = (string) file_get_contents($quizTwigPath);
check(preg_match('/data-hw-engage-quiz-progress[^>]*aria-live="polite"/', $quizTwigText) === 1
    && preg_match('/data-hw-engage-quiz-question[^>]*tabindex="-1"/', $quizTwigText) === 1,
    'Q33: quiz template marks progress aria-live polite and question tabindex -1');
$checks++;

// --- Q34: exact questionMs boundary click is recorded as answer (S-INT5) --------------

$q34Harness = <<<'JS'
const assert = require('node:assert/strict');
const quizJsPath = process.argv[2];
const apiJsPath = process.argv[3];

let nowMs = 1000000;
Date.now = () => nowMs;
let nextTimerId = 1;
const timers = new Map();
function setTimeoutMock(fn, delay) {
    const id = nextTimerId++;
    timers.set(id, { id, fn, delay });
    return id;
}
function clearTimeoutMock(id) {
    timers.delete(id);
}
function fireReveal() {
    const entry = Array.from(timers.values()).find(t => t.delay === 1100);
    assert.ok(entry, 'reveal pause scheduled, have ' + Array.from(timers.values()).map(t => t.delay).join(','));
    timers.clear();
    entry.fn();
}

function makeEl(tag) {
    const listeners = {};
    return {
        tagName: tag.toUpperCase(),
        type: '',
        className: '',
        hidden: false,
        disabled: false,
        style: {},
        attrs: {},
        children: [],
        textContent: '',
        getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; },
        setAttribute(k, v) { this.attrs[k] = String(v); },
        classList: { _names: [], add(name) { this._names.push(name); }, contains(name) { return this._names.indexOf(name) !== -1; } },
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        appendChild(child) { this.children.push(child); return child; },
        removeChild(child) { const i = this.children.indexOf(child); if (i >= 0) this.children.splice(i, 1); },
        get firstChild() { return this.children[0] || null; },
        querySelector(sel) { return this._bySel && this._bySel[sel] || null; },
        querySelectorAll(sel) { return sel === 'button' ? this.children.slice() : []; },
        click() { (listeners.click || []).forEach(fn => fn({})); },
    };
}

const root = makeEl('section');
root.attrs = {
    'data-hw-engage-game': 'quiz',
    'data-start': '/start',
    'data-finish': '/finish',
    'data-text-question-of': 'Question %d of %d',
    'data-text-seconds-left': '%d s left',
    'data-text-result': '%d of %d, fast %d',
    'data-text-result-points': '%d points',
    'data-text-result-zero': '0 points',
    'data-text-error': 'Err',
};
const playBtn = makeEl('button');
const cardEl = makeEl('div'); cardEl.hidden = true;
const progressEl = makeEl('p');
const barEl = makeEl('div');
const leftEl = makeEl('span');
const questionEl = makeEl('h2');
const optionsEl = makeEl('div');
const resultEl = makeEl('p');
const againBtn = makeEl('button'); againBtn.hidden = true;
root._bySel = {
    '[data-hw-engage-quiz-play]': playBtn,
    '[data-hw-engage-quiz-card]': cardEl,
    '[data-hw-engage-quiz-progress]': progressEl,
    '[data-hw-engage-quiz-bar]': barEl,
    '[data-hw-engage-quiz-left]': leftEl,
    '[data-hw-engage-quiz-question]': questionEl,
    '[data-hw-engage-quiz-options]': optionsEl,
    '[data-hw-engage-quiz-result]': resultEl,
    '[data-hw-engage-quiz-again]': againBtn,
};

const finishCalls = [];
globalThis.URLSearchParams = URLSearchParams;
globalThis.window = {
    setTimeout: setTimeoutMock,
    clearTimeout: clearTimeoutMock,
    addEventListener() {},
    fetch: (url, opts) => {
        if (String(url).endsWith('/start')) {
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({
                    ok: true,
                    token: 'e'.repeat(64),
                    minSeconds: 0,
                    deal: {
                        questionMs: 5000,
                        questions: [{ id: 'q01', q: 'One?', options: ['A', 'B'] }],
                    },
                }),
            });
        }
        finishCalls.push(JSON.parse(opts.body.get('moves')));
        return Promise.resolve({
            status: 200,
            json: () => Promise.resolve({ ok: true, points: 10, stats: { correct: 1, fast: 0 } }),
        });
    },
};
globalThis.document = {
    querySelectorAll(sel) { return sel === '[data-hw-engage-game="quiz"]' ? [root] : []; },
    createElement(tag) { return makeEl(tag); },
};

require(apiJsPath);
require(quizJsPath);

async function flush() {
    for (let i = 0; i < 12; i++) await Promise.resolve();
}

(async () => {
    playBtn.click();
    await flush();
    // Exact boundary 5000ms: timeout callback is ready in timers map, not yet executed.
    nowMs += 5000;
    const timeoutEntry = Array.from(timers.values()).find(t => t.delay === 5000);
    assert.ok(timeoutEntry, 'timeout callback must still be pending before execution');
    optionsEl.children[0].click();
    fireReveal();
    await flush();
    assert.deepStrictEqual(finishCalls[0], [[0, 5000]], 'click at exact 5000ms boundary must record answer [0, 5000], not timeout');
})().catch(err => {
    console.error(err);
    process.exit(1);
});
JS;

$q34Tmp = tempnam(sys_get_temp_dir(), 'hw_quiz_q34_');
file_put_contents($q34Tmp, $q34Harness);
$q34Out = [];
$q34Rc = 0;
exec(
    'node ' . escapeshellarg($q34Tmp) . ' ' . escapeshellarg($quizJsPath) . ' ' . escapeshellarg($src . '/Resources/public/hollywool-engage-api.js') . ' 2>&1',
    $q34Out,
    $q34Rc,
);
@unlink($q34Tmp);
check($q34Rc === 0, 'Q34: exact questionMs boundary click records answer instead of timeout: ' . implode("\n", $q34Out));
$checks++;

// --- Q35: quiz without question bank is hidden and start answers notConfigured (S-INT5)

$q35EmptyDir = sys_get_temp_dir() . '/hw_quiz_empty_' . bin2hex(random_bytes(4));
mkdir($q35EmptyDir, 0777, true);
$q35MissingDir = sys_get_temp_dir() . '/hw_quiz_missing_' . bin2hex(random_bytes(4));
foreach (['empty dir' => $q35EmptyDir, 'missing dir' => $q35MissingDir] as $q35Label => $q35Dir) {
    $q35Rule = new QuizRules($q35Dir);
    check($q35Rule->isReady('en-GB') === false, "Q35: $q35Label QuizRules::isReady answers false without throwing");
    $q35Reg = new GameRulesRegistry([new PairsGame(), $q35Rule]);
    $q35Pages = array_map(static fn ($r): string => $r->type(), $q35Reg->withPages('en-GB'));
    check($q35Pages === ['pairs'], "Q35: $q35Label withPages omits quiz");

    $q35Ext = new \Hollywool\Engage\Storefront\Twig\EngageTwigExtension(
        $flags(),
        new \Hollywool\Engage\Service\CalendarService($flags(), new QuizPortDouble(), new QuizConnectionDouble(), new \Hollywool\Engage\Award\PromotionPrizeIssuer(new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository())),
        new \Hollywool\Engage\Service\TaskService(
            $flags(),
            new \Hollywool\Engage\Service\TaskCatalog($flags()),
            new ProfileStore(new QuizConnectionDouble()),
            new QuizPortDouble(),
            new QuizConnectionDouble(),
            new class implements \Symfony\Contracts\Translation\TranslatorInterface {
                public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
                {
                    return $id;
                }
            },
        ),
        null,
        $q35Reg,
    );
    $q35Fn = null;
    foreach ($q35Ext->getFunctions() as $q35Func) {
        if ($q35Func->name === 'hw_engage_games') {
            $q35Fn = $q35Func->callable;
        }
    }
    $q35Games = $q35Fn(new QuizChannelContextDouble($channel, new QuizCustomerDouble($customer, false)));
    $q35Types = array_map(static fn (array $g): string => (string) $g['type'], $q35Games['list'] ?? []);
    check($q35Types === ['pairs'], "Q35: $q35Label hw_engage_games list excludes quiz");

    $q35Conn = new QuizConnectionDouble();
    $q35Svc = new GameSessionService($flags(), new ProfileStore($q35Conn), new QuizPortDouble(), $q35Conn, $q35Reg);
    $q35Start = $q35Svc->start($customer, $channel, 'quiz', $utc('2026-03-01 11:00:00.000'), 'en-GB');
    check(($q35Start['ok'] ?? null) === false && ($q35Start['reason'] ?? '') === 'notConfigured' && $q35Conn->rows === [],
        "Q35: $q35Label start(quiz) answers notConfigured with zero rows");

    $q35Controller = new GameController(
        $flags(),
        $q35Svc,
        new OriginGuard(),
        $q35Reg,
        new \Shopware\Storefront\Page\GenericPageLoader(),
        new ProfileStore($q35Conn),
        new QuizTwigEngine(new QuizExistsLoader(['@HollywoolEngage/storefront/page/account/club/games/quiz.html.twig'])),
    );
    $q35Page404 = false;
    try {
        $q35Controller->page(new QuizRequestDouble('shop.example', null), new QuizChannelContextDouble($channel, new QuizCustomerDouble($customer, false)), 'quiz');
    } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
        $q35Page404 = true;
    }
    check($q35Page404, "Q35: $q35Label quiz page answers 404");
}
@rmdir($q35EmptyDir);

$q35ReadyReg = new GameRulesRegistry([new PairsGame(), new QuizRules($quizDir)]);
check(array_map(static fn ($r): string => $r->type(), $q35ReadyReg->withPages('en-GB')) === ['pairs', 'quiz'],
    'Q35: with bank present, quiz stays in withPages');
$q35ReadyConn = new QuizConnectionDouble();
$q35ReadyStart = (new GameSessionService($flags(), new ProfileStore($q35ReadyConn), new QuizPortDouble(), $q35ReadyConn, $q35ReadyReg))
    ->start($customer, $channel, 'quiz', $utc('2026-03-01 11:00:00.000'), 'en-GB');
check(($q35ReadyStart['ok'] ?? null) === true && \count($q35ReadyConn->rows) === 1,
    'Q35: with bank present, start(quiz) succeeds');
$checks++;


// --- Q36: 50/50 hint and answer reveal over the stored deal (quiz v2) ----------------

$q36conn = new QuizConnectionDouble();
$q36conn->coinBalance = 12;
$q36reg = new GameRulesRegistry([new PairsGame(), new QuizRules($quizDir)]);
$q36svc = new GameSessionService(
    $flags(['HollywoolEngage.config.gamesQuizHintCoins' => 5]),
    new ProfileStore($q36conn),
    new QuizPortDouble(),
    $q36conn,
    $q36reg,
);
$q36start = $q36svc->start($customer, $channel, 'quiz', $utc('2026-03-02 10:00:00.000'), 'en-GB', ['level' => 2]);
$legacyQuiz($q36conn, $q36start['token']);
check(($q36start['ok'] ?? null) === true, 'Q36: quiz v2 start with level 2 succeeds');
$q36deal = $q36start['deal'] ?? [];
check(($q36deal['difficulty'] ?? null) === 2, 'Q36: public deal fixes the difficulty');
check(!$hasKeyRecursive($q36deal, 'correct') && !$hasKeyRecursive($q36deal, 'tip'), 'Q36: public deal hides correct and tip at any depth');
check(\is_int($q36deal['hintCoins'] ?? null) && $q36deal['hintCoins'] === 5, 'Q36: public deal carries the hint coin cost');
$q36topic = $q36deal['questions'][0]['topic'] ?? null;
check(\is_string($q36topic) && \in_array($q36topic, QuizRules::TOPICS, true), 'Q36: public deal questions carry a topic');

$q36token = (string) $q36start['token'];
$q36row = null;
foreach ($q36conn->rows as $q36candidate) {
    if (str_contains((string) $q36candidate['deal'], '"questions"')) {
        $q36row = $q36candidate;
    }
}
$q36stored = json_decode((string) ($q36row['deal'] ?? ''), true);
check(\is_array($q36stored) && \count($q36stored['questions'] ?? []) === 8, 'Q36: stored deal keeps the eight questions');
$q36correct0 = (int) $q36stored['questions'][0]['correct'];
$q36tip0 = (string) $q36stored['questions'][0]['tip'];

$q36locksBefore = $q36conn->profileLocks;
$q36hint = $q36svc->hint($customer, 'quiz', $q36token, 0, $channel, $utc('2026-03-02 10:00:05.000'));
check($q36conn->profileLocks === $q36locksBefore + 1, 'Q36: debit holds the shared profile lock');
check(($q36hint['ok'] ?? null) === true
    && \count($q36hint['removed'] ?? []) === 2
    && $q36hint['removed'][0] !== $q36correct0 && $q36hint['removed'][1] !== $q36correct0
    && ($q36hint['charged'] ?? null) === true,
    'Q36: hint removes two wrong options and charges the coins once');
check($q36conn->coinBalance === 7, 'Q36: the coin debit went through the coin service');

$q36hintRepeat = $q36svc->hint($customer, 'quiz', $q36token, 0, $channel, $utc('2026-03-02 10:00:06.000'));
check(($q36hintRepeat['ok'] ?? null) === true
    && $q36hintRepeat['removed'] === $q36hint['removed']
    && ($q36hintRepeat['charged'] ?? null) === false,
    'Q36: a repeated hint request replays the same removal without a second debit');
check($q36conn->coinBalance === 7, 'Q36: the repeated hint costs nothing');

$q36reveal = $q36svc->reveal($customer, 'quiz', $q36token, 0, $q36correct0, $channel, $utc('2026-03-02 10:00:20.000'));
check(($q36reveal['ok'] ?? null) === true
    && ($q36reveal['correct'] ?? null) === true
    && ($q36reveal['correctIndex'] ?? null) === $q36correct0
    && ($q36reveal['tip'] ?? null) === $q36tip0
    && ($q36reveal['repeat'] ?? null) === false,
    'Q36: reveal hands out the correct index and the master tip after the answer');

$q36revealRetry = $q36svc->reveal($customer, 'quiz', $q36token, 0, $q36correct0, $channel, $utc('2026-03-02 10:00:21.000'));
check(($q36revealRetry['ok'] ?? null) === true && ($q36revealRetry['repeat'] ?? null) === true
    && ($q36revealRetry['tip'] ?? null) === $q36tip0,
    'Q36: a lost reply replays the same reveal for free');

$q36revealConflict = $q36svc->reveal($customer, 'quiz', $q36token, 0, ($q36correct0 + 1) % 4, $channel, $utc('2026-03-02 10:00:22.000'));
check(($q36revealConflict['ok'] ?? null) === false && ($q36revealConflict['reason'] ?? '') === 'badRequest',
    'Q36: the same question cannot be revealed again with a different answer');

$q36revealSkip = $q36svc->reveal($customer, 'quiz', $q36token, 8, 0, $channel, $utc('2026-03-02 10:00:23.000'));
check(($q36revealSkip['ok'] ?? null) === false && ($q36revealSkip['reason'] ?? '') === 'badRequest',
    'Q36: an out-of-range reveal is refused');

$q36hintRevealed = $q36svc->hint($customer, 'quiz', $q36token, 0, $channel, $utc('2026-03-02 10:00:24.000'));
check(($q36hintRevealed['ok'] ?? null) === false && ($q36hintRevealed['reason'] ?? '') === 'badRequest',
    'Q36: an already revealed question cannot be hinted');

$q36reveal1 = $q36svc->reveal($customer, 'quiz', $q36token, 1, -1, $channel, $utc('2026-03-02 10:00:25.000'));
check(($q36reveal1['ok'] ?? null) === true && ($q36reveal1['correct'] ?? null) === false,
    'Q36: a timeout answer reveals as not correct');

$q36omitted = $q36svc->finish($customer, 'quiz', $q36token, json_encode([[$q36correct0, 3000]]), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-02 10:00:39.000'), 'en-GB');
check(($q36omitted['reason'] ?? '') === 'badJournal', 'Q36: the finish journal must include all revealed answers');
$q36finish = $q36svc->finish($customer, 'quiz', $q36token, json_encode([[$q36correct0, 3000], [-1, 6000]]), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-02 10:00:40.000'), 'en-GB');
check(($q36finish['ok'] ?? null) === true, 'Q36: a journal matching the reveals finishes the round');

$q36revealAfter = $q36svc->reveal($customer, 'quiz', $q36token, 2, 0, $channel, $utc('2026-03-02 10:00:41.000'));
check(($q36revealAfter['ok'] ?? null) === false && ($q36revealAfter['reason'] ?? '') === 'alreadyAccepted',
    'Q36: reveal after acceptance answers alreadyAccepted');
$q36hintAfter = $q36svc->hint($customer, 'quiz', $q36token, 2, $channel, $utc('2026-03-02 10:00:42.000'));
check(($q36hintAfter['ok'] ?? null) === false && ($q36hintAfter['reason'] ?? '') === 'alreadyAccepted',
    'Q36: hint after acceptance answers alreadyAccepted');

$q36unknown = $q36svc->hint($customer, 'quiz', str_repeat('c', 64), 0, $channel, $utc('2026-03-02 10:00:43.000'));
check(($q36unknown['ok'] ?? null) === false && ($q36unknown['reason'] ?? '') === 'unknownSession',
    'Q36: hint with an unknown token answers unknownSession');

$q36expiredConn = new QuizConnectionDouble();
$q36expiredSvc = new GameSessionService($flags(['HollywoolEngage.config.gamesQuizHintCoins' => 5]), new ProfileStore($q36expiredConn), new QuizPortDouble(), $q36expiredConn, $q36reg);
$q36expiredStart = $q36expiredSvc->start($customer, $channel, 'quiz', $utc('2026-03-02 11:00:00.000'), 'en-GB');
$q36expired = $q36expiredSvc->hint($customer, 'quiz', (string) $q36expiredStart['token'], 0, $channel, $utc('2026-03-02 11:10:00.000'));
check(($q36expired['ok'] ?? null) === false && ($q36expired['reason'] ?? '') === 'expired',
    'Q36: hint after the session ttl answers expired');

$q36pairsStart = $q36svc->start($customer, $channel, 'pairs', $utc('2026-03-02 12:00:00.000'), 'en-GB');
$q36pairsHint = $q36svc->hint($customer, 'pairs', (string) $q36pairsStart['token'], 0, $channel, $utc('2026-03-02 12:00:05.000'));
check(($q36pairsHint['ok'] ?? null) === false && ($q36pairsHint['reason'] ?? '') === 'notConfigured',
    'Q36: a game without hint support answers notConfigured');

// A journal that disagrees with the stored reveals is a broken journal.
$q36conn2 = new QuizConnectionDouble();
$q36svc2 = new GameSessionService($flags(['HollywoolEngage.config.gamesQuizHintCoins' => 5]), new ProfileStore($q36conn2), new QuizPortDouble(), $q36conn2, $q36reg);
$q36start2 = $q36svc2->start($customer, $channel, 'quiz', $utc('2026-03-02 13:00:00.000'), 'en-GB', ['level' => 1]);
$legacyQuiz($q36conn2, $q36start2['token']);
check(($q36start2['ok'] ?? null) === true && ($q36conn2->coinBalance === 0), 'Q36: second session starts with an empty coin balance');
$q36noCoins = $q36svc2->hint($customer, 'quiz', (string) $q36start2['token'], 0, $channel, $utc('2026-03-02 13:00:05.000'));
check(($q36noCoins['ok'] ?? null) === false && ($q36noCoins['reason'] ?? '') === 'notEnoughCoins',
    'Q36: hint without coin balance answers notEnoughCoins');

$q36revealMismatch = $q36svc2->reveal($customer, 'quiz', (string) $q36start2['token'], 0, 1, $channel, $utc('2026-03-02 13:00:10.000'));
check(($q36revealMismatch['ok'] ?? null) === true, 'Q36: reveal of the disagreeing answer is stored');
$q36badFinish = $q36svc2->finish($customer, 'quiz', (string) $q36start2['token'], json_encode([[2, 3000]]), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-02 13:00:30.000'), 'en-GB');
check(($q36badFinish['ok'] ?? null) === false && ($q36badFinish['reason'] ?? '') === 'badJournal',
    'Q36: a journal that contradicts the reveals is rejected as badJournal');
$q36matchFinish = $q36svc2->finish($customer, 'quiz', (string) $q36start2['token'], json_encode([[1, 3000]]), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-03-02 13:00:35.000'), 'en-GB');
check(($q36matchFinish['ok'] ?? null) === true, 'Q36: a journal agreeing with the reveals is accepted');
$checks++;

// Two sessions compete for the same five coins while the first debit is pending.
$q36race = new QuizConnectionDouble();
$q36race->coinBalance = 5;
$q36raceSvc = new GameSessionService($flags(['HollywoolEngage.config.gamesQuizHintCoins' => 5]), new ProfileStore($q36race), new QuizPortDouble(), $q36race, $q36reg);
$q36raceNow = $utc('2026-03-02 14:00:00.000');
$q36raceTokens = [];
foreach ([1, 2] as $level) {
    $raceToken = $q36raceSvc->start($customer, $channel, 'quiz', $q36raceNow, 'en-GB', ['level' => $level])['token'];
    $q36raceSvc->reveal($customer, 'quiz', $raceToken, 0, -1, $channel, $q36raceNow, null, true);
    $q36raceTokens[] = $raceToken;
}
$q36race->pauseCoinRead = true;
$q36raceHint = static fn (string $token): array => $q36raceSvc->hint($customer, 'quiz', $token, 0, $channel, $q36raceNow->modify('+5 seconds'));
$q36first = new \Fiber(static fn (): array => $q36raceHint($q36raceTokens[0]));
$q36second = new \Fiber(static fn (): array => $q36raceHint($q36raceTokens[1]));
check($q36first->start() === 'balance read', 'Q38: first session pauses after reading the wallet');
$q36wait = $q36second->start();
$q36first->resume();
if ($q36second->isSuspended()) {
    $q36second->resume();
}
check($q36wait === 'wallet locked' && $q36first->getReturn()['charged'] === true
    && $q36second->getReturn() === ['ok' => false, 'reason' => 'notEnoughCoins']
    && $q36race->coinBalance === 0 && \count($q36race->coinEntries) === 1,
    'Q38: two overlapping sessions cannot spend the same coins');
$q36race->coinBalance = 5;
$q36race->failDealWrite = true;
try {
    $q36raceHint($q36raceTokens[1]);
    check(false, 'Q38: a failed deal write aborts the transaction');
} catch (\RuntimeException $error) {
    check($error->getMessage() === 'quiz hint could not be stored' && $q36race->coinBalance === 5
        && \count($q36race->coinEntries) === 1, 'Q38: a failed deal write rolls the debit back');
}
$q36race->failDealWrite = false;
check($q36raceHint($q36raceTokens[1])['charged'] === true && $q36race->coinBalance === 0,
    'Q38: a retry after rollback purchases exactly one hint');
$checks++;

$q38legacy = $q36raceSvc->start($customer, $channel, 'quiz', $q36raceNow, 'en-GB');
$q38hash = hash('sha256', $q38legacy['token']);
$q38deal = json_decode($q36race->rows[$q38hash]['deal'], true);
unset($q38deal['numbers']['hintCoins'], $q38deal['questionClock']);
$q36race->rows[$q38hash]['deal'] = json_encode($q38deal);
check($q36raceHint($q38legacy['token']) === ['ok' => false, 'reason' => 'notConfigured'],
    'Q38: a legacy deal has no paid hint price to read from live settings');

// --- Q39: a missing reveal does not stop the next answer; timing comes from the server ---
$q39conn = new QuizConnectionDouble();
$q39conn->coinBalance = 12;
$q39svc = new GameSessionService($flags(['HollywoolEngage.config.gamesQuizHintCoins' => 5]), new ProfileStore($q39conn), new QuizPortDouble(), $q39conn, $q36reg);
$q39now = $utc('2026-03-02 15:00:00.000');
$q39start = $q39svc->start($customer, $channel, 'quiz', $q39now, 'en-GB');
$q39token = $q39start['token'];
$q39stored = json_decode($q39conn->rows[hash('sha256', $q39token)]['deal'], true);
$q39q1 = $q39stored['questions'][1]['correct'];
$q39q2 = $q39stored['questions'][2]['correct'];
$q39open = static fn (int $q, int $at): array => $q39svc->reveal($customer, 'quiz', $q39token, $q, -1, $channel, $q39now->modify("+$at seconds"), null, true);
$q39reveal = static fn (int $q, int $a, int $at, int $ms): array => $q39svc->reveal($customer, 'quiz', $q39token, $q, $a, $channel, $q39now->modify("+$at seconds"), $ms);
$q39finish = static fn (array $journal): array => $q39svc->finish($customer, 'quiz', $q39token, json_encode($journal), $channel, new \Shopware\Core\Framework\Context(), $q39now->modify('+80 seconds'));

$q39first = $q39open(0, 0);
$q39second = $q39open(1, 12);
$q39answer = $q39reveal(1, $q39q1, 19, 3000);
check(($q39answer['ok'] ?? false) && ($q39answer['correct'] ?? false), 'Q39: skipped reveal permits the next answer');
check(isset($q39first['question']['options']) && !isset($q39first['question']['correct']) && !isset($q39first['question']['tip'])
    && !isset($q39start['deal']['questions'][1]['options']) && isset($q39second['question']['options']),
    'Q39: the question becomes visible only after its clock starts');
check($q39reveal(0, 0, 20, 2000) === ['ok' => false, 'reason' => 'badRequest'],
    'Q39: a skipped question cannot be revealed later');

$q39third = $q39open(2, 20);
check(($q39svc->hint($customer, 'quiz', $q39token, 2, $channel, $q39now->modify('+21 seconds'))['charged'] ?? false),
    'Q39: a paid hint works after a previous timed reveal');
check($q39reveal(1, $q39q1, 21, 3000) === $q39answer,
    'Q39: retry replays exactly the same reveal after advancing');
check($q39reveal(1, $q39q1, 21, 2000) === ['ok' => false, 'reason' => 'badRequest'],
    'Q39: retry cannot replace the original duration');
$q39retryFive = $q39open(2, 25);
$q39retryTwenty = $q39open(2, 40);
check(($q39third['elapsedMs'] ?? null) === 0
    && $q39retryFive === array_replace($q39third, ['elapsedMs' => 5000])
    && $q39retryTwenty === array_replace($q39third, ['elapsedMs' => 20000]),
    'Q39: a lost open response retains the original clock at both retries');
$q39late = $q39reveal(2, $q39q2, 80, 2000);
$q39finished = $q39finish([[$q39stored['questions'][0]['correct'], 2000], [$q39q1, 5000], [$q39q2, 7000]]);
check(($q39finished['ok'] ?? false) && $q39finished['stats']['correct'] === 1 && $q39finished['stats']['units'] === 2,
    'Q39: a minute on the server scores zero for that question and preserves the other answer');
check(($q39late['effectiveAnswerMs'] ?? null) === 54500 && ($q39answer['effectiveAnswerMs'] ?? null) === 3000,
    'Q39: reveal returns the same effective time that the judge uses');

$timedDeal = $fixedDeal + ['questionClock' => true, 'reveals' => [
    [0, 0, 0, 2999, 3000],
    [1, 1, 10000, 20900, 3000],
    [2, 2, 22000, 25000, 3000],
]];
$timedJournal = [[0, 3000], [1, 6000], [2, 9000]];
$timedResult = $quiz->judge($timedDeal, $timedJournal, 26000, $q4nums);
check($timedResult !== null && $timedResult->stats === ['answered' => 3, 'correct' => 3, 'fast' => 2, 'units' => 5, 'streak' => 3],
    'Q39: lag above the allowance reduces only that answer and a client clock 1 ms ahead is accepted');
check($quiz->judge($timedDeal, [[0, 2999], [1, 5999], [2, 8999]], 26000, $q4nums) === null,
    'Q39: a journal duration differing from the sealed answer still fails');

$wasTooFast = $fixedDeal + ['questionClock' => true, 'reveals' => [[0, 0, 0, 9000, 1999]]];
$tooFastResult = $quiz->judge($wasTooFast, [[0, 1999]], 9000, $q4nums);
check($tooFastResult !== null && $tooFastResult->stats['correct'] === 0 && $tooFastResult->stats['streak'] === 0,
    'Q39: lag cannot turn a too-fast answer into a scored answer or a streak');

$q39slowConn = new QuizConnectionDouble();
$q39slowSvc = new GameSessionService($flags(), new ProfileStore($q39slowConn), new QuizPortDouble(), $q39slowConn, $q36reg);
$q39slowToken = $q39slowSvc->start($customer, $channel, 'quiz', $q39now, 'en-GB')['token'];
$q39slowStored = json_decode($q39slowConn->rows[hash('sha256', $q39slowToken)]['deal'], true);
$q39slowCorrect = $q39slowStored['questions'][1]['correct'];
$q39slowSvc->reveal($customer, 'quiz', $q39slowToken, 0, -1, $channel, $q39now, null, true);
$q39slowSvc->reveal($customer, 'quiz', $q39slowToken, 1, -1, $channel, $q39now->modify('+12 seconds'), null, true);
$q39slowSvc->reveal($customer, 'quiz', $q39slowToken, 1, $q39slowCorrect, $channel, $q39now->modify('+19 seconds'), 3000);
$q39slowJournal = [[$q39slowStored['questions'][0]['correct'], 2000], [$q39slowCorrect, 5000]];
$q39slowFinish = $q39slowSvc->finish($customer, 'quiz', $q39slowToken, json_encode($q39slowJournal), $channel, new \Shopware\Core\Framework\Context(), $q39now->modify('+20 seconds'));
check(($q39slowFinish['ok'] ?? false) && ($q39slowFinish['stats']['correct'] ?? null) === 1
    && ($q39slowFinish['stats']['fast'] ?? null) === 1,
    'Q39: four seconds of transport preserve an honest fast answer and the skipped question scores zero');
$checks++;

// --- Q37: quiz controller routes and product suggester (quiz v2) ---------------------

$q37conn = new QuizConnectionDouble();
$q37conn->coinBalance = 5;
$q37svc = new GameSessionService($flags(['HollywoolEngage.config.gamesQuizHintCoins' => 5]), new ProfileStore($q37conn), new QuizPortDouble(), $q37conn, new GameRulesRegistry([new QuizRules($quizDir)]));
$q37start = $q37svc->start($customer, $channel, 'quiz', new \DateTimeImmutable('now'), 'en-GB', ['level' => 3]);
$legacyQuiz($q37conn, $q37start['token']);
$q37token = (string) $q37start['token'];

$q37repo = new QuizProductRepositoryDouble();
$q37repo->products = [
    new QuizProductDouble('f' . str_repeat('1', 31), 'Merino Soft Wool', new \Shopware\Core\Content\Product\ProductMediaEntity(new QuizMediaDouble('/media/merino.jpg'))),
    new QuizProductDouble('f' . str_repeat('2', 31), 'Regia Sock Yarn', null),
    new QuizProductDouble('f' . str_repeat('3', 31), 'Lavender Soap Bar'),
    new QuizProductDouble('f' . str_repeat('4', 31), 'Circular Needle Set', new \Shopware\Core\Content\Product\ProductMediaEntity(new QuizMediaDouble('/media/needles.jpg', [160, 80, 120]))),
];
$q37suggester = new \Hollywool\Engage\Service\QuizProductSuggester($q37repo);
$q37ctx = new QuizChannelContextDouble($channel, new QuizCustomerDouble($customer, false));

$q37products = $q37suggester->suggest($q37ctx, ['fibers', 'socks']);
$q37names = array_map(static fn (array $product): string => $product['name'], $q37products);
sort($q37names);
check($q37names === ['Merino Soft Wool', 'Regia Sock Yarn'], 'Q37: topic keywords pick matching products only');
$q37byName = [];
foreach ($q37products as $product) {
    $q37byName[$product['name']] = $product;
}
check(($q37byName['Merino Soft Wool']['cover'] ?? '') === '/thumb/240.jpg'
    && $q37byName['Regia Sock Yarn']['cover'] === null, 'Q37: covers are optional');
check($q37suggester->suggest($q37ctx, ['nonsense']) === [] && $q37suggester->suggest($q37ctx, []) === [],
    'Q37: unknown or empty topics answer an empty list');
check($q37suggester->suggest($q37ctx, ['care']) === [], 'Q37: a single match keeps the product block hidden');

$q37criteria = $q37repo->lastCriteria;
[$visibility, $availability, $stock, $keywords] = $q37criteria->filters;
check($visibility instanceof \Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter
    && $visibility->salesChannelId === $channel
    && $availability->field === 'product.available' && $availability->value === true
    && $stock->field === 'product.stock' && $stock->parameters === ['gt' => 0],
    'Q37: product selection uses channel visibility, availability and positive stock');
check($keywords->operator === 'OR' && $keywords->queries[0]->field === 'product.name'
    && $q37criteria->associations === ['cover.media.thumbnails'] && $q37criteria->limit === 60,
    'Q37: topic matching happens in the repository before applying the limit');
$q37needleCovers = array_column($q37suggester->suggest($q37ctx, ['fibers', 'needles']), 'cover', 'name');
check(($q37needleCovers['Circular Needle Set'] ?? null) === '/thumb/160.jpg',
    'Q37: the largest thumbnail is used when all are smaller than 240 px');

$q37ctrl = new \Hollywool\Engage\Storefront\Controller\QuizController(
    $flags(['HollywoolEngage.config.gamesQuizHintCoins' => 5]),
    $q37svc,
    new OriginGuard(),
    $q37suggester,
);
$q37hintRes = $q37ctrl->hint(new QuizRequestDouble('shop.example', 'https://shop.example', ['token' => $q37token, 'question' => '0']), $q37ctx);
$q37hintBody = json_decode((string) $q37hintRes->getContent(), true);
check(($q37hintBody['ok'] ?? null) === true && \count($q37hintBody['removed'] ?? []) === 2,
    'Q37: the hint route delegates to the session service');

$q37foreign = $q37ctrl->hint(new QuizRequestDouble('shop.example', 'https://evil.example', ['token' => $q37token, 'question' => '0']), $q37ctx);
check($q37foreign->getStatusCode() === 403 && (json_decode((string) $q37foreign->getContent(), true)['reason'] ?? '') === 'origin',
    'Q37: a foreign origin is refused with 403 before anything runs');
$q37badToken = $q37ctrl->hint(new QuizRequestDouble('shop.example', 'https://shop.example', ['token' => 'xyz', 'question' => '0']), $q37ctx);
check((json_decode((string) $q37badToken->getContent(), true)['reason'] ?? '') === 'badRequest',
    'Q37: a malformed token answers badRequest');
$q37badQuestion = $q37ctrl->hint(new QuizRequestDouble('shop.example', 'https://shop.example', ['token' => $q37token, 'question' => 'x']), $q37ctx);
check((json_decode((string) $q37badQuestion->getContent(), true)['reason'] ?? '') === 'badRequest',
    'Q37: a malformed question answers badRequest');

$q37revealRes = $q37ctrl->reveal(new QuizRequestDouble('shop.example', 'https://shop.example', ['token' => $q37token, 'question' => '0', 'answer' => '1']), $q37ctx);
$q37revealBody = json_decode((string) $q37revealRes->getContent(), true);
check(($q37revealBody['ok'] ?? null) === true && \is_int($q37revealBody['correctIndex'] ?? null),
    'Q37: the reveal route answers the correct index');

$q37timed = $q37svc->start($customer, $channel, 'quiz', new \DateTimeImmutable('now'), 'en-GB');
$q37params = ['token' => $q37timed['token'], 'question' => '0'];
$q37openRes = $q37ctrl->reveal(new QuizRequestDouble('shop.example', 'https://shop.example', $q37params + ['phase' => 'open']), $q37ctx);
$q37openBody = json_decode((string) $q37openRes->getContent(), true);
check(($q37openBody['ok'] ?? false) && isset($q37openBody['question']['options']) && !isset($q37openBody['question']['correct']),
    'Q37: the timed open request delivers a question without its key');
$q37timedRes = $q37ctrl->reveal(new QuizRequestDouble('shop.example', 'https://shop.example', $q37params + ['answer' => '1', 'answerMs' => '10']), $q37ctx);
$q37timedBody = json_decode((string) $q37timedRes->getContent(), true);
check(($q37timedBody['ok'] ?? false) && \is_int($q37timedBody['correctIndex'] ?? null),
    'Q37: the timed reveal route carries the answer duration');

$q37productsRes = $q37ctrl->products(new QuizRequestDouble('shop.example', 'https://shop.example', ['topics' => 'fibers,socks']), $q37ctx);
$q37productsBody = json_decode((string) $q37productsRes->getContent(), true);
$q37productNames = array_map(static fn (array $product): string => $product['name'], $q37productsBody['products'] ?? []);
sort($q37productNames);
check(($q37productsBody['ok'] ?? null) === true && $q37productNames === ['Merino Soft Wool', 'Regia Sock Yarn'],
    'Q37: the products route answers real products for the round topics');

check(($q37productsBody['currency'] ?? null) === 'CHF'
    && ($q37productsBody['products'][0]['price'] ?? null) === 8.95
    && ($q37productsBody['products'][1]['price'] ?? null) === 10.50,
    'Q37: the products route returns calculated tier and base prices and context currency');
foreach ($q37productsBody['products'] as $product) {
    check(str_starts_with($product['url'], '/detail/'), 'Q37: suggestions link to the generated detail route');
}

$q37ctrlBare = new \Hollywool\Engage\Storefront\Controller\QuizController($flags(), $q37svc, new OriginGuard(), null);
$q37bare = $q37ctrlBare->products(new QuizRequestDouble('shop.example', 'https://shop.example', ['topics' => 'fibers']), $q37ctx);
check((json_decode((string) $q37bare->getContent(), true) === ['ok' => true, 'products' => []]),
    'Q37: without a suggester the products route answers an empty list');

$q37emptyRepo = new QuizProductRepositoryDouble();
$q37emptySuggester = new \Hollywool\Engage\Service\QuizProductSuggester($q37emptyRepo);
check($q37emptySuggester->suggest($q37ctx, ['fibers']) === [], 'Q37: no matching products means an empty list');

$q37servicesXml = (string) file_get_contents($src . '/Resources/config/services.xml');
check(str_contains($q37servicesXml, 'Hollywool\\Engage\\Service\\QuizProductSuggester')
    && str_contains($q37servicesXml, 'Hollywool\\Engage\\Storefront\\Controller\\QuizController'),
    'Q37: services.xml registers the suggester and the quiz controller');
$q37controllerSrc = (string) file_get_contents($src . '/Storefront/Controller/QuizController.php');
check(str_contains($q37controllerSrc, 'frontend.hollywool.engage.quiz.hint')
    && str_contains($q37controllerSrc, 'frontend.hollywool.engage.quiz.reveal')
    && str_contains($q37controllerSrc, 'frontend.hollywool.engage.quiz.products'),
    'Q37: the quiz controller carries the hint, reveal and products routes');
$checks++;


// --- Q40: stock and valid prices can fill multiple distinct product families ---
$q40repo = new QuizProductRepositoryDouble();
$q40free = new QuizProductDouble('free', 'Merino Free');
$q40free->basePrice = 0;
$q40free->group = 'merino';
$q40negative = new QuizProductDouble('negative', 'Wool Negative');
$q40negative->basePrice = -1;
$q40repo->products = [$q40free, $q40negative];
for ($q40i = 0; $q40i < 61; ++$q40i) {
    $q40variant = new QuizProductDouble("merino-$q40i", "Merino Colour $q40i");
    $q40variant->group = 'merino';
    $q40repo->products[] = $q40variant;
}
$q40repo->products[] = new QuizProductDouble('sock', 'Regia Sock Yarn');
$q40repo->products[] = new QuizProductDouble('cotton', 'Cotton');
$q40suggester = new \Hollywool\Engage\Service\QuizProductSuggester($q40repo, new QuizCacheDouble());
$q40ctx = new QuizChannelContextDouble($channel);
$q40results = $q40suggester->suggest($q40ctx, ['fibers', 'socks']);
check(array_column($q40results, 'id') === ['merino-0', 'sock', 'cotton'],
    'Q40: zero and negative prices and sixty sibling variants cannot crowd out other products');
$q40calls = $q40repo->calls;
$q40suggester->suggest($q40ctx, ['socks', 'fibers', 'socks']);
check($q40repo->calls === $q40calls, 'Q40: equivalent topic sets share the cache');
foreach (['languageId' => 'de', 'currencyId' => 'eur', 'ruleIds' => ['sale']] as $q40field => $q40value) {
    $q40ctx->$q40field = $q40value;
    $q40suggester->suggest($q40ctx, ['socks', 'fibers']);
}
$q40suggester->suggest(new QuizChannelContextDouble(str_repeat('b', 32)), ['socks', 'fibers']);
$q40suggester->suggest($q40ctx, ['socks']);
check($q40repo->calls === $q40calls * 5 + 1, 'Q40: channel, language, currency, rules and topics isolate the cache');
$checks++;

$q41repo = new QuizProductRepositoryDouble();
$q41repo->products = array_fill(0, 300, new QuizProductDouble('wool', 'Merino Wool'));
$q41repo->products[] = new QuizProductDouble('sock', 'Regia Sock Yarn');
$q41suggester = new \Hollywool\Engage\Service\QuizProductSuggester($q41repo);
check($q41suggester->suggest($q40ctx, ['fibers']) === [] && $q41repo->calls === 5,
    'Q41: product suggestions search at most five pages');
$checks++;

report($checks);
