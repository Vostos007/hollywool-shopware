<?php declare(strict_types=1);

/**
 * Engage jumps game self-test (order S9): server rules, session integration,
 * assets, node script harness and page controller checks on stubs.
 *
 * J1. numbers(): every setting is clamped; MaxGapMs <= MinGapMs becomes MinGapMs + 100;
 *     MinCleared > TargetUnits becomes TargetUnits; minSeconds is 3.
 * J2. deal(): first obstacle >= 1500 ms, gaps inside clamped bounds, last <= durationMs,
 *     deterministic under fixed random closure, strictly ordered by time.
 * J3. Shares over 10000 obstacles: OverhangShare and StarShare within 3 pp; stars only
 *     appear on barriers.
 * J4. Perfect run: all obstacles cleared, all barrier stars collected, hit 0.
 * J5. No jumps: first barrier causes collision (hit 1, runMs = barrier time); overhangs
 *     without jumps are cleared.
 * J6. Overhangs: jump under overhang collides at overhang time; jump ended before
 *     overhang clears it.
 * J7. Boundaries: jump started at barrier time clears; jump landing at barrier time
 *     clears; 1 ms later collides.
 * J8. In-air jump ignored: does not extend flight, next barrier after JumpMs + 100
 *     collides without a fresh ground jump.
 * J9. Post-collision obstacles and stars are not counted.
 * J10. Broken journal: non-list, > 500 moves, 2-element move, negative time give null.
 * J11. Scoring: cleared < MinCleared gives 0; TargetUnits and above give PointsBest;
 *      half gives rounded half; PointsBest 0 gives 0.
 * J12. GameSessionService: full jumps start/finish awards game_jumps with game:<hex>;
 *      jumps session rejected on pairs finish.
 * J13. Registry, services.xml, config.xml, 4 snippets and jumps.html.twig script order.
 * J14. Node check and mocked Phaser run: hygiene, numeric colors, {x, y} points,
 *      ground-only jump recording.
 * J15. GameController::page('jumps'): 200 when enabled for member, 404 when off or guest.
 * J16. Landing boundary: jump at a + JumpMs is ignored; jump at a + JumpMs + 1 is accepted.
 * J17. judge() timestamps: t > durationMs returns null; t = durationMs passes;
 *      decreasing timestamps return null.
 * J18. Whole-number scoring: PointsBest 45, units 7, target 10 gives 32; PHP_INT_MAX
 *      clamps without overflow; half and quarter table matches exact rounding.
 * J19. Client air intervals and collision cut-off in node: frame-gap barrier clears,
 *      frame-gap shelf collides, post-collision and a + JumpMs jumps stay out of journal,
 *      client counts match server judge().
 * J20. Client network drop retry and alreadyAccepted result display in node.
 * J21. Shared API script: reasonText() maps reason 'origin' to data-text-origin-denied.
 * J22. GameController::start() and finish() return 404 for unknown game type.
 * J23. Client start before scene ready waits without crash; double click sends one start.
 * J24. Frame order, equal-time jumps, ground-only input and no post-hit input.
 * J25. Twig extension interface and explicit service tag.
 * J26. Session life covers the deal and the minimum wait; pairs keep their life.
 * J27. Temporary finish failures resend the same session and journal.
 * J28. Only obstacles reached by elapsed time can clear or collide.
 *
 * Run: php shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageJumpsSelfTest.php
 */

use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\Game\JumpsRules;
use Hollywool\Engage\Service\Game\PairsGame;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\GameSessionService;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Storefront\Controller\GameController;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

ini_set('display_errors', 'stderr');
date_default_timezone_set('UTC');

require __DIR__ . '/FrameworkStubs.php';
require __DIR__ . '/CalendarStubs.php';

if (!class_exists(\Twig\Environment::class)) {
    final class JumpsTwigEngine
    {
        public function __construct(private readonly object $loader)
        {
        }

        public function getLoader(): object
        {
            return $this->loader;
        }
    }

    class_alias(JumpsTwigEngine::class, 'Twig\Environment');
}

final class JumpsExistsLoader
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
    'Service/EngageConfig.php',
    'Service/GameResult.php',
    'Service/GameRules.php',
    'Service/Game/ReadyCheck.php',
    'Service/GameRulesRegistry.php',
    'Service/Game/PairsGame.php',
    'Service/Game/JumpsRules.php',
    'Service/GameSessionRefused.php',
    'Service/GameSessionService.php',
    'Service/OriginGuard.php',
    'Service/PairsRules.php',
    'Service/ProfileStore.php',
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

final class JumpsConfigDouble extends \Shopware\Core\System\SystemConfig\SystemConfigService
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

final class JumpsPortDouble implements AwardPort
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

final class JumpsConnectionDouble extends \Doctrine\DBAL\Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $rows = [];

    public function __construct()
    {
    }

    public function transactional(\Closure $closure): mixed
    {
        $backup = $this->rows;
        try {
            return $closure($this);
        } catch (\Throwable $error) {
            $this->rows = $backup;
            throw $error;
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
        if (str_starts_with($sql, 'UPDATE `engage_game_session`')) {
            foreach ($this->rows as $hash => $candidate) {
                if ($candidate['id'] === (string) $params['id'] && $candidate['accepted_at'] === null) {
                    $this->rows[$hash]['accepted_at'] = (string) $params['n'];
                    $this->rows[$hash]['result_points'] = (int) $params['p'];
                    $this->rows[$hash]['result_moves'] = (int) $params['m'];

                    return 1;
                }
            }

            return 0;
        }

        return 1;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM `engage_profile`')) {
            return ['customer_id' => (string) ($params['c'] ?? '')];
        }
        if (str_contains($query, 'FROM `engage_game_session`')) {
            $row = $this->rows[(string) ($params['h'] ?? '')] ?? false;
            if ($row !== false && (string) ($row['customer_id'] ?? '') !== (string) ($params['c'] ?? '')) {
                return false;
            }

            return $row;
        }

        return false;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'COUNT(*)')) {
            return '0';
        }

        return false;
    }
}

final class JumpsCustomerDouble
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

final class JumpsChannelContextDouble extends SalesChannelContext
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

$checks = 0;
$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);
$rules = new JumpsRules();
$utc = static fn (string $moment): \DateTimeImmutable => new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));

$makeConfig = static function (array $overrides = []) use ($channel): EngageConfig {
    $base = [
        'HollywoolEngage.config.club' => true,
        'HollywoolEngage.config.games' => true,
        'HollywoolEngage.config.awarding' => true,
        'HollywoolEngage.config.gamesSessionTtlSeconds' => 300,
        'HollywoolEngage.config.gamesSessionsPerHour' => 10,
        'HollywoolEngage.config.gamesJumpsDurationSeconds' => 40,
        'HollywoolEngage.config.gamesJumpsJumpMs' => 700,
        'HollywoolEngage.config.gamesJumpsMinGapMs' => 900,
        'HollywoolEngage.config.gamesJumpsMaxGapMs' => 1600,
        'HollywoolEngage.config.gamesJumpsOverhangShare' => 30,
        'HollywoolEngage.config.gamesJumpsStarShare' => 40,
        'HollywoolEngage.config.gamesJumpsTargetUnits' => 24,
        'HollywoolEngage.config.gamesJumpsMinCleared' => 5,
        'HollywoolEngage.config.gamesJumpsPointsBest' => 50,
    ];

    return new EngageConfig(new JumpsConfigDouble([$channel => array_merge($base, $overrides)]));
};

// --- J1: numbers() clamps -------------------------------------------------------------

$low = $rules->numbers($makeConfig([
    'HollywoolEngage.config.gamesJumpsDurationSeconds' => 5,
    'HollywoolEngage.config.gamesJumpsJumpMs' => 100,
    'HollywoolEngage.config.gamesJumpsMinGapMs' => 100,
    'HollywoolEngage.config.gamesJumpsMaxGapMs' => 100,
    'HollywoolEngage.config.gamesJumpsOverhangShare' => -5,
    'HollywoolEngage.config.gamesJumpsStarShare' => -5,
    'HollywoolEngage.config.gamesJumpsTargetUnits' => 0,
    'HollywoolEngage.config.gamesJumpsMinCleared' => -3,
    'HollywoolEngage.config.gamesJumpsPointsBest' => -10,
]), $channel);
check($low['durationSeconds'] === 20, 'J1: DurationSeconds clamps low to 20');
check($low['jumpMs'] === 300, 'J1: JumpMs clamps low to 300');
check($low['minGapMs'] === 400, 'J1: MinGapMs clamps low to 400');
check($low['maxGapMs'] === 500, 'J1: MaxGapMs <= MinGapMs becomes MinGapMs + 100');
check($low['overhangShare'] === 0, 'J1: OverhangShare clamps low to 0');
check($low['starShare'] === 0, 'J1: StarShare clamps low to 0');
check($low['targetUnits'] === 1, 'J1: TargetUnits clamps low to 1');
check($low['minCleared'] === 0, 'J1: MinCleared clamps low to 0');
check($low['pointsBest'] === 0, 'J1: PointsBest clamps low to 0');
check($low['minSeconds'] === 3, 'J1: minSeconds is 3');

$high = $rules->numbers($makeConfig([
    'HollywoolEngage.config.gamesJumpsDurationSeconds' => 300,
    'HollywoolEngage.config.gamesJumpsJumpMs' => 2500,
    'HollywoolEngage.config.gamesJumpsMinGapMs' => 3000,
    'HollywoolEngage.config.gamesJumpsMaxGapMs' => 5000,
    'HollywoolEngage.config.gamesJumpsOverhangShare' => 95,
    'HollywoolEngage.config.gamesJumpsStarShare' => 150,
    'HollywoolEngage.config.gamesJumpsTargetUnits' => 2000,
    'HollywoolEngage.config.gamesJumpsMinCleared' => 1500,
    'HollywoolEngage.config.gamesJumpsPointsBest' => 120,
]), $channel);
check($high['durationSeconds'] === 120, 'J1: DurationSeconds clamps high to 120');
check($high['jumpMs'] === 1200, 'J1: JumpMs clamps high to 1200');
check($high['minGapMs'] === 2000, 'J1: MinGapMs clamps high to 2000');
check($high['maxGapMs'] === 2500, 'J1: MaxGapMs clamps high to 2500');
check($high['overhangShare'] === 60, 'J1: OverhangShare clamps high to 60');
check($high['starShare'] === 100, 'J1: StarShare clamps high to 100');
check($high['targetUnits'] === 1000, 'J1: TargetUnits clamps high to 1000');
check($high['minCleared'] === 1000, 'J1: MinCleared clamps high to TargetUnits');

$overlap = $rules->numbers($makeConfig([
    'HollywoolEngage.config.gamesJumpsMinGapMs' => 1200,
    'HollywoolEngage.config.gamesJumpsMaxGapMs' => 1000,
    'HollywoolEngage.config.gamesJumpsTargetUnits' => 10,
    'HollywoolEngage.config.gamesJumpsMinCleared' => 15,
]), $channel);
check($overlap['maxGapMs'] === 1300, 'J1: MaxGapMs below MinGapMs becomes MinGapMs + 100');
check($overlap['minCleared'] === 10, 'J1: MinCleared above TargetUnits becomes TargetUnits');
$checks++;

// --- J2: deal() bounds and determinism ------------------------------------------------

$j2numbers = $rules->numbers($makeConfig(), $channel);
$seededRandom = static function (): \Closure {
    $state = 12345;

    return static function (int $min, int $max) use (&$state): int {
        if ($min >= $max) {
            return $min;
        }
        $state = ($state * 1103515245 + 12345) & 0x7fffffff;

        return $min + ($state % ($max - $min + 1));
    };
};
$dealA = $rules->deal($j2numbers, $seededRandom());
$dealB = $rules->deal($j2numbers, $seededRandom());
$dealMin = $rules->deal($j2numbers, static fn (int $min, int $max): int => $min);
check($dealA === $dealB, 'J2: identical random closures produce identical deals');
$obsA = $dealA['obstacles'];
check(\count($obsA) > 0 && $obsA[0]['t'] >= 1500, 'J2: first obstacle >= 1500 ms');
check($dealMin['obstacles'][0]['t'] >= 1500, 'J2: first obstacle >= 1500 ms even at minimum random');
check($obsA[\count($obsA) - 1]['t'] <= $dealA['durationMs'], 'J2: last obstacle <= durationMs');
$gapsOk = true;
for ($i = 1; $i < \count($obsA); $i++) {
    $gap = $obsA[$i]['t'] - $obsA[$i - 1]['t'];
    if ($obsA[$i]['t'] <= $obsA[$i - 1]['t'] || $gap < $j2numbers['minGapMs'] || $gap > $j2numbers['maxGapMs']) {
        $gapsOk = false;
    }
}
check($gapsOk, 'J2: obstacles ordered and gaps stay inside [minGapMs, maxGapMs]');
$checks++;

// --- J3: shares over 10000 obstacles -------------------------------------------------

$prngState = 987654321;
$prng = static function (int $min, int $max) use (&$prngState): int {
    if ($min >= $max) {
        return $min;
    }
    $prngState = ($prngState * 1664525 + 1013904223) & 0x7fffffff;

    return $min + (($prngState >> 4) % ($max - $min + 1));
};
$j3numbers = $rules->numbers($makeConfig(['HollywoolEngage.config.gamesJumpsDurationSeconds' => 120]), $channel);
$totalObs = 0;
$totalOverhangs = 0;
$totalBarriers = 0;
$totalStars = 0;
$starOnOverhang = false;
while ($totalObs < 10000) {
    $batch = $rules->deal($j3numbers, $prng);
    foreach ($batch['obstacles'] as $item) {
        $totalObs++;
        if ($item['kind'] === 1) {
            $totalOverhangs++;
            if ($item['star'] !== 0) {
                $starOnOverhang = true;
            }
        } else {
            $totalBarriers++;
            if ($item['star'] === 1) {
                $totalStars++;
            }
        }
    }
}
$overhangPct = ($totalOverhangs / $totalObs) * 100;
$starPct = ($totalStars / $totalBarriers) * 100;
check(!$starOnOverhang, 'J3: overhangs never carry stars');
check(abs($overhangPct - 30.0) <= 3.0, 'J3: overhang share stays within 3 pp of 30%: ' . round($overhangPct, 2));
check(abs($starPct - 40.0) <= 3.0, 'J3: barrier star share stays within 3 pp of 40%: ' . round($starPct, 2));
$checks++;

// --- J4: perfect party ---------------------------------------------------------------

$j4numbers = $rules->numbers($makeConfig([
    'HollywoolEngage.config.gamesJumpsMinCleared' => 1,
    'HollywoolEngage.config.gamesJumpsTargetUnits' => 10,
    'HollywoolEngage.config.gamesJumpsPointsBest' => 100,
]), $channel);
$j4deal = [
    'durationMs' => 12000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 2000, 'kind' => 0, 'star' => 1],
        ['t' => 4000, 'kind' => 1, 'star' => 0],
        ['t' => 6000, 'kind' => 0, 'star' => 0],
        ['t' => 8000, 'kind' => 0, 'star' => 1],
        ['t' => 10000, 'kind' => 1, 'star' => 0],
    ],
];
$j4journal = [[2000 - 350], [6000 - 350], [8000 - 350]];
$j4res = $rules->judge($j4deal, $j4journal, 12000, $j4numbers);
check($j4res !== null && $j4res->stats === ['cleared' => 5, 'stars' => 2, 'hit' => 0, 'units' => 9, 'runMs' => 12000], 'J4: perfect run clears all obstacles and stars');
check($j4res !== null && $j4res->points === 90, 'J4: units 9 of 10 scores 90 of 100');
$checks++;

// --- J5: no jumps --------------------------------------------------------------------

$j5barrierDeal = [
    'durationMs' => 10000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 1800, 'kind' => 0, 'star' => 1],
        ['t' => 3500, 'kind' => 0, 'star' => 0],
    ],
];
$j5hit = $rules->judge($j5barrierDeal, [], 10000, $j4numbers);
check($j5hit !== null && $j5hit->stats['cleared'] === 0 && $j5hit->stats['stars'] === 0 && $j5hit->stats['hit'] === 1 && $j5hit->stats['runMs'] === 1800, 'J5: no jumps hits first barrier at its time');

$j5overhangDeal = [
    'durationMs' => 10000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 2000, 'kind' => 1, 'star' => 0],
        ['t' => 4000, 'kind' => 1, 'star' => 0],
    ],
];
$j5pass = $rules->judge($j5overhangDeal, [], 10000, $j4numbers);
check($j5pass !== null && $j5pass->stats['cleared'] === 2 && $j5pass->stats['hit'] === 0 && $j5pass->stats['runMs'] === 10000, 'J5: overhangs without jumps pass');
$checks++;

// --- J6: overhang collision vs cleared -------------------------------------------------

$j6deal = [
    'durationMs' => 10000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 2000, 'kind' => 1, 'star' => 0],
    ],
];
$j6hit = $rules->judge($j6deal, [[1600]], 10000, $j4numbers);
check($j6hit !== null && $j6hit->stats['hit'] === 1 && $j6hit->stats['runMs'] === 2000, 'J6: jump under overhang collides at overhang time');
$j6clear = $rules->judge($j6deal, [[1299]], 10000, $j4numbers);
check($j6clear !== null && $j6clear->stats['hit'] === 0 && $j6clear->stats['cleared'] === 1, 'J6: jump finished before overhang clears it');
$checks++;

// --- J7: exact boundary milliseconds -------------------------------------------------

$j7deal = [
    'durationMs' => 10000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 2000, 'kind' => 0, 'star' => 0],
    ],
];
$j7startAtObs = $rules->judge($j7deal, [[2000]], 10000, $j4numbers);
$j7landAtObs = $rules->judge($j7deal, [[1300]], 10000, $j4numbers);
$j7oneMsLate = $rules->judge($j7deal, [[1299]], 10000, $j4numbers);
check($j7startAtObs !== null && $j7startAtObs->stats['hit'] === 0 && $j7startAtObs->stats['cleared'] === 1, 'J7: jump starting at barrier time clears');
check($j7landAtObs !== null && $j7landAtObs->stats['hit'] === 0 && $j7landAtObs->stats['cleared'] === 1, 'J7: jump landing at barrier time clears');
check($j7oneMsLate !== null && $j7oneMsLate->stats['hit'] === 1 && $j7oneMsLate->stats['runMs'] === 2000, 'J7: 1 ms after landing collides');
$checks++;

// --- J8: in-air jump ignored ---------------------------------------------------------

$j8deal = [
    'durationMs' => 10000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 1800, 'kind' => 0, 'star' => 0],
    ],
];
$j8ignored = $rules->judge($j8deal, [[1000], [1400]], 10000, $j4numbers);
check($j8ignored !== null && $j8ignored->stats['hit'] === 1 && $j8ignored->stats['runMs'] === 1800, 'J8: jump in air is ignored and does not extend flight');
$j8fresh = $rules->judge($j8deal, [[1000], [1701]], 10000, $j4numbers);
check($j8fresh !== null && $j8fresh->stats['hit'] === 0 && $j8fresh->stats['cleared'] === 1, 'J8: fresh jump after landing extends to next obstacle');
$checks++;

// --- J9: post-collision obstacles and stars not counted ------------------------------

$j9deal = [
    'durationMs' => 12000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 2000, 'kind' => 0, 'star' => 1],
        ['t' => 4000, 'kind' => 0, 'star' => 0],
        ['t' => 6000, 'kind' => 0, 'star' => 1],
        ['t' => 8000, 'kind' => 1, 'star' => 0],
    ],
];
$j9res = $rules->judge($j9deal, [[1700], [5700]], 12000, $j4numbers);
check($j9res !== null && $j9res->stats === ['cleared' => 1, 'stars' => 1, 'hit' => 1, 'units' => 3, 'runMs' => 4000], 'J9: obstacles and stars after collision are ignored');
$checks++;

// --- J10: broken journals ------------------------------------------------------------

$j10deal = ['durationMs' => 10000, 'jumpMs' => 700, 'obstacles' => [['t' => 2000, 'kind' => 0, 'star' => 0]]];
$tooMany = array_map(static fn (int $i): array => [$i * 10], range(0, 500));
check($rules->judge($j10deal, ['bad' => [100]], 10000, $j4numbers) === null, 'J10: non-list journal returns null');
check($rules->judge($j10deal, $tooMany, 10000, $j4numbers) === null, 'J10: > 500 moves returns null');
check($rules->judge($j10deal, [[100, 200]], 10000, $j4numbers) === null, 'J10: two-element move returns null');
check($rules->judge($j10deal, [[-1]], 10000, $j4numbers) === null, 'J10: negative time returns null');
check($rules->judge($j10deal, [[]], 10000, $j4numbers) === null, 'J10: empty move returns null');
check($rules->judge($j10deal, [['100']], 10000, $j4numbers) === null, 'J10: string time returns null');
$checks++;

// --- J11: points scoring -------------------------------------------------------------

$j11numbers = $rules->numbers($makeConfig([
    'HollywoolEngage.config.gamesJumpsTargetUnits' => 10,
    'HollywoolEngage.config.gamesJumpsMinCleared' => 3,
    'HollywoolEngage.config.gamesJumpsPointsBest' => 55,
]), $channel);

$j11BelowMinDeal = [
    'durationMs' => 10000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 2000, 'kind' => 0, 'star' => 1],
        ['t' => 4000, 'kind' => 0, 'star' => 1],
    ],
];
$j11BelowMin = $rules->judge($j11BelowMinDeal, [[1800], [3800]], 10000, $j11numbers);
check($j11BelowMin !== null && $j11BelowMin->points === 0, 'J11: cleared < MinCleared gives 0 points');

$j11HalfDeal = [
    'durationMs' => 15000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 2000, 'kind' => 0, 'star' => 1],
        ['t' => 4000, 'kind' => 1, 'star' => 0],
        ['t' => 6000, 'kind' => 1, 'star' => 0],
    ],
];
$j11Half = $rules->judge($j11HalfDeal, [[1800]], 15000, $j11numbers);
check($j11Half !== null && $j11Half->stats['units'] === 5 && $j11Half->points === 28, 'J11: half of TargetUnits rounds half of PointsBest (27.5 -> 28)');

$j11OverDeal = [
    'durationMs' => 30000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 2000, 'kind' => 0, 'star' => 1],
        ['t' => 4000, 'kind' => 0, 'star' => 1],
        ['t' => 6000, 'kind' => 0, 'star' => 1],
        ['t' => 8000, 'kind' => 0, 'star' => 1],
        ['t' => 10000, 'kind' => 0, 'star' => 1],
    ],
];
$j11Over = $rules->judge($j11OverDeal, [[1800], [3800], [5800], [7800], [9800]], 30000, $j11numbers);
check($j11Over !== null && $j11Over->stats['units'] === 15 && $j11Over->points === 55, 'J11: units above TargetUnits clamp to PointsBest');

$j11ZeroNumbers = $rules->numbers($makeConfig(['HollywoolEngage.config.gamesJumpsPointsBest' => 0]), $channel);
$j11Zero = $rules->judge($j11OverDeal, [[1800], [3800], [5800], [7800], [9800]], 30000, $j11ZeroNumbers);
check($j11Zero !== null && $j11Zero->points === 0, 'J11: PointsBest 0 gives 0 points');
$checks++;

// --- J12: GameSessionService full run and cross-game rejection -----------------------

$j12port = new JumpsPortDouble();
$j12conn = new JumpsConnectionDouble();
$j12config = $makeConfig([
    'HollywoolEngage.config.gamesJumpsDurationSeconds' => 20,
    'HollywoolEngage.config.gamesJumpsMinCleared' => 1,
    'HollywoolEngage.config.gamesJumpsTargetUnits' => 5,
    'HollywoolEngage.config.gamesJumpsPointsBest' => 40,
]);
$j12registry = new GameRulesRegistry([new PairsGame(), new JumpsRules()]);
$j12service = new GameSessionService($j12config, new ProfileStore($j12conn), $j12port, $j12conn, $j12registry);
$j12start = $j12service->start($customer, $channel, 'jumps', $utc('2026-04-01 10:00:00.000'));
check(($j12start['ok'] ?? null) === true && ($j12start['game'] ?? '') === 'jumps', 'J12: start issues jumps session');
$j12token = (string) ($j12start['token'] ?? '');
$j12jumps = [];
foreach ((array) ($j12start['deal']['obstacles'] ?? []) as $obs) {
    if (($obs['kind'] ?? 0) === 0) {
        $j12jumps[] = [(int) $obs['t'] - 200];
    }
}
$j12wrong = $j12service->finish($customer, 'pairs', $j12token, json_encode($j12jumps), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-04-01 10:00:25.000'));
check(($j12wrong['ok'] ?? null) === false && ($j12wrong['reason'] ?? '') === 'unknownSession', 'J12: jumps session rejected on pairs finish');

$j12finish = $j12service->finish($customer, 'jumps', $j12token, json_encode($j12jumps), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-04-01 10:00:25.000'));
check(($j12finish['ok'] ?? null) === true && ($j12finish['points'] ?? 0) === 40, 'J12: jumps finish succeeds with points');
$j12row = array_values($j12conn->rows)[0] ?? [];
check(\count($j12port->calls) === 1
    && ($j12port->calls[0]['action'] ?? '') === 'game_jumps'
    && ($j12port->calls[0]['reference'] ?? '') === 'game:' . bin2hex((string) ($j12row['id'] ?? '')),
    'J12: port called once with game_jumps and game:<hex id>');
$checks++;

// --- J13: registry, config.xml, snippets and template --------------------------------

$servicesXml = (string) file_get_contents($src . '/Resources/config/services.xml');
check(str_contains($servicesXml, 'Hollywool\\Engage\\Service\\Game\\JumpsRules'), 'J13: services.xml registers JumpsRules');
check($j12registry->get('jumps') instanceof JumpsRules, 'J13: registry resolves jumps');

$configXml = (string) file_get_contents($src . '/Resources/config/config.xml');
$j13ConfigOk = true;
foreach ($rules->defaults() as $key => $default) {
    $field = 'gamesJumps' . ucfirst($key);
    if (preg_match('/<input-field type="int">\s*<name>' . $field . '<\/name>(.*?)<\/input-field>/s', $configXml, $m) !== 1
        || preg_match('/<defaultValue>(-?\d+)<\/defaultValue>/', $m[1], $v) !== 1
        || (int) $v[1] !== $default) {
        $j13ConfigOk = false;
    }
}
check($j13ConfigOk, 'J13: config.xml carries all 9 jumps fields with defaults() values');

foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $locale) {
    $data = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $locale . '.json'), true);
    $title = $data['hollywool']['engage']['game']['jumps']['title'] ?? null;
    check(\is_string($title) && trim($title) !== '', "J13: $locale snippet carries game.jumps.title");
}

$twigPath = $src . '/Resources/views/storefront/page/account/club/games/jumps.html.twig';
check(is_file($twigPath), 'J13: jumps.html.twig exists');
$twigText = (string) file_get_contents($twigPath);
preg_match_all('/<script\b[^>]*>/i', $twigText, $scriptTags);
$tags = $scriptTags[0] ?? [];
check(\count($tags) === 3
    && str_contains($tags[0], 'vendor/phaser.min.js') && str_contains($tags[0], 'defer')
    && str_contains($tags[1], 'hollywool-engage-api.js') && str_contains($tags[1], 'defer')
    && str_contains($tags[2], 'hollywool-engage-jumps.js') && str_contains($tags[2], 'defer'),
    'J13: jumps.html.twig has three deferred script tags in exact order');
$checks++;

// --- J14: JS static hygiene + node simulation ----------------------------------------

$jumpsJsPath = $src . '/Resources/public/hollywool-engage-jumps.js';
$apiJsPath = $src . '/Resources/public/hollywool-engage-api.js';
$jumpsJs = (string) file_get_contents($jumpsJsPath);
check(!str_contains($jumpsJs, 'innerHTML'), 'J14: no innerHTML in jumps.js');
check(!str_contains($jumpsJs, 'localStorage'), 'J14: no localStorage in jumps.js');
check(!str_contains($jumpsJs, 'http://') && !str_contains($jumpsJs, 'https://'), 'J14: no external URLs in jumps.js');
check(preg_match('/(?:fillStyle|lineStyle)\s*\([^)]*[\'"]#/', $jumpsJs) !== 1, 'J14: no color strings in graphics calls');

$nodeCheck = proc_open(['node', '--check', $jumpsJsPath], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $checkPipes);
$checkStderr = stream_get_contents($checkPipes[2]);
fclose($checkPipes[1]);
fclose($checkPipes[2]);
check(proc_close($nodeCheck) === 0, 'J14: node --check passes: ' . $checkStderr);

$harnessJs = <<<'JS'
const apiPath = process.argv[2];
const jumpsPath = process.argv[3];
let fakeNow = 10000;
Date.now = () => fakeNow;

const fetchCalls = [];
const listeners = { window: {}, play: null, again: null };
const colorCalls = [];
const pointsCalls = [];

function makeEl(tag) {
    return {
        tagName: tag,
        hidden: false,
        disabled: false,
        textContent: '',
        style: {},
        attrs: {},
        listeners: {},
        getAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null; },
        setAttribute(name, val) { this.attrs[name] = String(val); },
        addEventListener(type, fn) { this.listeners[type] = fn; }
    };
}

const root = makeEl('section');
root.attrs = {
    'data-hw-engage-game': 'jumps',
    'data-start': '/start',
    'data-finish': '/finish',
    'data-text-hud-cleared': 'Cleared: %d',
    'data-text-hud-stars': 'Stars: %d',
    'data-text-result': 'Cleared %d, stars %d, units %d',
    'data-text-result-points': 'Points: %d',
    'data-text-result-zero': 'Zero',
    'data-text-hit': 'Hit!',
    'data-text-too-fast': 'Too fast',
    'data-text-error': 'Error'
};
const board = makeEl('div');
const playBtn = makeEl('button');
const againBtn = makeEl('button');
againBtn.hidden = true;
const resultEl = makeEl('p');
const clearedEl = makeEl('span');
const starsEl = makeEl('span');
const timeBarEl = makeEl('div');

const map = {
    '[data-hw-jumps-board]': board,
    '[data-hw-jumps-play]': playBtn,
    '[data-hw-jumps-again]': againBtn,
    '[data-hw-jumps-result]': resultEl,
    '[data-hw-jumps-cleared]': clearedEl,
    '[data-hw-jumps-stars]': starsEl,
    '[data-hw-jumps-time-bar]': timeBarEl
};
root.querySelector = (sel) => map[sel] || null;

let sceneInstance = null;
let sceneInputDown = null;

function makeGfx() {
    return {
        x: 0, y: 0, visible: true, alpha: 1,
        fillStyle(c, a) { colorCalls.push({ fn: 'fillStyle', c }); },
        lineStyle(w, c, a) { colorCalls.push({ fn: 'lineStyle', c }); },
        fillRect() {},
        fillCircle() {},
        strokeCircle() {},
        fillPoints(pts) { pointsCalls.push(pts); },
        destroy() {}
    };
}

function makeContainer(x, y, children) {
    return { x, y, visible: true, list: children || [], add(c) { this.list.push(c); }, destroy() {} };
}

globalThis.URLSearchParams = URLSearchParams;
globalThis.document = {
    querySelectorAll(sel) { return sel === '[data-hw-engage-game="jumps"]' ? [root] : []; }
};
globalThis.window = {
    matchMedia: () => ({ matches: false }),
    setTimeout: (fn) => { fn(); return 1; },
    addEventListener(type, fn) { listeners.window[type] = fn; },
    fetch(url, init) {
        fetchCalls.push({ url, body: String(init.body) });
        if (url === '/start') {
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({
                    ok: true,
                    token: 'a'.repeat(64),
                    minSeconds: 3,
                    deal: {
                        durationMs: 6000,
                        jumpMs: 700,
                        obstacles: [
                            { t: 1800, kind: 0, star: 1 },
                            { t: 3200, kind: 1, star: 0 },
                            { t: 4800, kind: 0, star: 0 }
                        ]
                    }
                })
            });
        }
        return Promise.resolve({
            status: 200,
            json: () => Promise.resolve({
                ok: true,
                points: 20,
                moves: 2,
                seconds: 6,
                stats: { cleared: 3, stars: 1, hit: 0, units: 5, runMs: 6000 }
            })
        });
    },
    Phaser: {
        Scene: function () {},
        Scale: { FIT: 1, CENTER_HORIZONTALLY: 1 },
        Class: function (def) {
            const Ctor = function () { def.initialize.call(this); };
            Ctor.prototype = def;
            return Ctor;
        },
        Game: function (cfg) {
            this.canvas = makeEl('canvas');
            sceneInstance = cfg.scene;
            sceneInstance.add = { graphics: makeGfx, container: makeContainer };
            sceneInstance.input = { on(ev, fn) { if (ev === 'pointerdown') sceneInputDown = fn; } };
            sceneInstance.create();
        }
    }
};

require(apiPath);
require(jumpsPath);

async function run() {
    const callsBeforePlay = fetchCalls.length;
    playBtn.listeners.click();
    await new Promise((r) => setImmediate(r));
    fakeNow += 1500;
    listeners.window.keydown({ code: 'Space', key: ' ', repeat: false, preventDefault() {} });
    fakeNow += 300; // 1800: in air (< 1500 + 700), must be ignored
    listeners.window.keydown({ code: 'Space', key: ' ', repeat: false, preventDefault() {} });
    sceneInstance.update();
    fakeNow += 2700; // 4500: on ground (>= 1500 + 700), jump 2 via pointer
    sceneInputDown();
    fakeNow += 1600; // 6100: finish run
    sceneInstance.update();
    await new Promise((r) => setImmediate(r));
    const finishCall = fetchCalls.find((c) => c.url === '/finish');
    const sentMoves = finishCall ? JSON.parse(new URLSearchParams(finishCall.body).get('moves')) : null;
    const badColors = colorCalls.filter((x) => typeof x.c !== 'number' || x.c === 0);
    const badPoints = pointsCalls.filter((pts) => !Array.isArray(pts) || pts.some((p) => typeof p.x !== 'number' || typeof p.y !== 'number'));
    console.log(JSON.stringify({
        callsBeforePlay,
        sentMoves,
        badColors: badColors.length,
        badPoints: badPoints.length,
        resultText: resultEl.textContent,
        againVisible: !againBtn.hidden
    }));
}
run();
JS;

$tmpHarness = tempnam(sys_get_temp_dir(), 'jumps-node-');
file_put_contents($tmpHarness, $harnessJs);
$nodeRun = proc_open(['node', $tmpHarness, $apiJsPath, $jumpsJsPath], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $runPipes);
$nodeStdout = stream_get_contents($runPipes[1]);
$nodeStderr = stream_get_contents($runPipes[2]);
fclose($runPipes[1]);
fclose($runPipes[2]);
$nodeRc = proc_close($nodeRun);
@unlink($tmpHarness);

$nodeData = json_decode(trim($nodeStdout), true);
check($nodeRc === 0 && \is_array($nodeData), 'J14: node simulation exited cleanly: ' . $nodeStderr . ' | ' . $nodeStdout);
check(($nodeData['callsBeforePlay'] ?? -1) === 0, 'J14: no start request before Play click');
check(($nodeData['sentMoves'] ?? null) === [[1500], [4500]], 'J14: only ground jumps recorded into finish journal');
check(($nodeData['badColors'] ?? -1) === 0, 'J14: all graphics color calls use non-zero numbers');
check(($nodeData['badPoints'] ?? -1) === 0, 'J14: all fillPoints calls pass {x, y} objects');
check(($nodeData['againVisible'] ?? false) === true && str_contains((string) ($nodeData['resultText'] ?? ''), 'Points: 20'), 'J14: finish displays result and Play again button');
$checks++;

// --- J15: GameController::page('jumps') ----------------------------------------------

final class JumpsRequestDouble extends \Symfony\Component\HttpFoundation\Request
{
}

$j15twig = new JumpsTwigEngine(new JumpsExistsLoader([
    '@HollywoolEngage/storefront/page/account/club/games/jumps.html.twig',
]));
$j15service = new GameSessionService($makeConfig(), new ProfileStore(new JumpsConnectionDouble()), new JumpsPortDouble(), new JumpsConnectionDouble(), $j12registry);
$j15pageLoader = new \Shopware\Storefront\Page\GenericPageLoader();
$j15pageLoader->page->metaInformation = new \Shopware\Storefront\Page\MetaInformation();
$j15member = new JumpsCustomerDouble($customer, false);
$j15guest = new JumpsCustomerDouble($customer, true);

$j15on = new GameController($makeConfig(), $j15service, new OriginGuard(), $j12registry, $j15pageLoader, new ProfileStore(new JumpsConnectionDouble()), $j15twig);
$j15resp = $j15on->page(new JumpsRequestDouble(), new JumpsChannelContextDouble($channel, $j15member), 'jumps');
check($j15resp->status === 200, 'J15: GET jumps page answers 200 when games enabled for member');

$j15off = new GameController($makeConfig(['HollywoolEngage.config.games' => false]), $j15service, new OriginGuard(), $j12registry, $j15pageLoader, new ProfileStore(new JumpsConnectionDouble()), $j15twig);
$j15offThrew = false;
try {
    $j15off->page(new JumpsRequestDouble(), new JumpsChannelContextDouble($channel, $j15member), 'jumps');
} catch (NotFoundHttpException) {
    $j15offThrew = true;
}
check($j15offThrew, 'J15: GET jumps page answers 404 when games disabled');

$j15guestThrew = false;
try {
    $j15on->page(new JumpsRequestDouble(), new JumpsChannelContextDouble($channel, $j15guest), 'jumps');
} catch (NotFoundHttpException) {
    $j15guestThrew = true;
}
check($j15guestThrew, 'J15: GET jumps page answers 404 for guest');
$checks++;

// --- J16: landing boundary jump a + JumpMs ignored, a + JumpMs + 1 accepted ----------

$j16deal = [
    'durationMs' => 10000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 1800, 'kind' => 0, 'star' => 0],
    ],
];
$j16atEdge = $rules->judge($j16deal, [[1000], [1700]], 10000, $j4numbers);
check($j16atEdge !== null && $j16atEdge->stats['hit'] === 1 && $j16atEdge->stats['runMs'] === 1800, 'J16: jump at a + JumpMs is ignored and barrier collides');
$j16afterEdge = $rules->judge($j16deal, [[1000], [1701]], 10000, $j4numbers);
check($j16afterEdge !== null && $j16afterEdge->stats['hit'] === 0 && $j16afterEdge->stats['cleared'] === 1, 'J16: jump at a + JumpMs + 1 is accepted and barrier clears');
$checks++;

// --- J17: judge() timestamps vs durationMs and non-decreasing order ------------------

$j17deal = [
    'durationMs' => 10000,
    'jumpMs' => 700,
    'obstacles' => [
        ['t' => 2000, 'kind' => 1, 'star' => 0],
    ],
];
check($rules->judge($j17deal, [[10001]], 15000, $j4numbers) === null, 'J17: move with t > durationMs returns null even when elapsedMs is larger');
$j17atEnd = $rules->judge($j17deal, [[10000]], 15000, $j4numbers);
check($j17atEnd !== null && $j17atEnd->stats['cleared'] === 1 && $j17atEnd->stats['hit'] === 0, 'J17: move with t = durationMs passes');
check($rules->judge($j17deal, [[3000], [2999]], 10000, $j4numbers) === null, 'J17: decreasing timestamps return null');
$checks++;

// --- J18: whole-number scoring without float drift or overflow -----------------------

$j18makeDeal = static function (int $units): array {
    $obs = [];
    for ($i = 0; $i < $units; $i++) {
        $obs[] = ['t' => 1500 + $i * 500, 'kind' => 1, 'star' => 0];
    }

    return ['durationMs' => 30000, 'jumpMs' => 700, 'obstacles' => $obs];
};
$j18score = static function (int $pointsBest, int $units, int $targetUnits) use ($rules, $j18makeDeal): int {
    $res = $rules->judge($j18makeDeal($units), [], 30000, [
        'pointsBest' => $pointsBest,
        'targetUnits' => $targetUnits,
        'minCleared' => 1,
    ]);
    check($res !== null && $res->stats['units'] === $units, "J18: judge produced $units units");

    return $res !== null ? $res->points : -1;
};
check($j18score(45, 7, 10) === 32, 'J18: PointsBest 45, units 7, target 10 gives 32');
check($j18score(\PHP_INT_MAX, 15, 10) === \PHP_INT_MAX, 'J18: PointsBest PHP_INT_MAX with units above target gives PHP_INT_MAX');
check($j18score(\PHP_INT_MAX, 5, 10) === intdiv(\PHP_INT_MAX, 10) * 5 + 4, 'J18: PointsBest PHP_INT_MAX at half target stays exact without overflow');
$j18table = [
    [10, 2, 4, 5],
    [11, 2, 4, 6],
    [10, 1, 4, 3],
    [9, 1, 4, 2],
    [11, 1, 4, 3],
    [15, 1, 4, 4],
    [15, 2, 4, 8],
    [15, 3, 4, 11],
];
foreach ($j18table as [$best, $u, $target, $expected]) {
    check($j18score($best, $u, $target) === $expected, "J18: best $best, units $u, target $target gives $expected");
}
$checks++;

// --- Helper to run node client scenarios for J19, J20, J21, J23 ----------------------

$runNodeScript = static function (string $code, array $args): array {
    $tmp = tempnam(sys_get_temp_dir(), 'jumps-node-');
    file_put_contents($tmp, $code);
    $proc = proc_open(array_merge(['node', $tmp], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    @unlink($tmp);

    return [$rc, trim($stdout), trim($stderr)];
};

// --- J19: client air intervals, frame gap barrier/shelf, no post-hit/edge jumps ------

$j19js = <<<'JS'
const apiPath = process.argv[2];
const jumpsPath = process.argv[3];

function runScenario(cfg) {
    let fakeNow = 10000;
    Date.now = () => fakeNow;
    const fetchCalls = [];
    const windowListeners = {};
    function makeEl(tag) {
        return {
            tagName: tag, hidden: false, disabled: false, textContent: '', style: {}, attrs: {}, listeners: {},
            getAttribute(n) { return Object.prototype.hasOwnProperty.call(this.attrs, n) ? this.attrs[n] : null; },
            setAttribute(n, v) { this.attrs[n] = String(v); },
            addEventListener(t, fn) { this.listeners[t] = fn; }
        };
    }
    const root = makeEl('section');
    root.attrs = {
        'data-hw-engage-game': 'jumps', 'data-start': '/start', 'data-finish': '/finish',
        'data-text-hud-cleared': 'Cleared: %d', 'data-text-hud-stars': 'Stars: %d',
        'data-text-result': 'Cleared %d, stars %d, units %d', 'data-text-result-points': 'Points: %d',
        'data-text-result-zero': 'Zero', 'data-text-hit': 'Hit!', 'data-text-too-fast': 'Too fast',
        'data-text-already-accepted': 'Already accepted', 'data-text-error': 'Error',
        'data-text-limit': 'Limit reached'
    };
    const board = makeEl('div'), playBtn = makeEl('button'), againBtn = makeEl('button');
    againBtn.hidden = true;
    const resultEl = makeEl('p'), clearedEl = makeEl('span'), starsEl = makeEl('span'), timeBarEl = makeEl('div');
    const map = {
        '[data-hw-jumps-board]': board, '[data-hw-jumps-play]': playBtn, '[data-hw-jumps-again]': againBtn,
        '[data-hw-jumps-result]': resultEl, '[data-hw-jumps-cleared]': clearedEl,
        '[data-hw-jumps-stars]': starsEl, '[data-hw-jumps-time-bar]': timeBarEl
    };
    root.querySelector = (sel) => map[sel] || null;
    let sceneInstance = null;
    function makeGfx() {
        return { x: 0, y: 0, visible: true, alpha: 1, fillStyle() {}, lineStyle() {}, fillRect() {}, fillCircle() {}, strokeCircle() {}, fillPoints() {}, destroy() {} };
    }
    function makeContainer(x, y, children) {
        return { x, y, visible: true, list: children || [], add(c) { this.list.push(c); }, destroy() {} };
    }
    globalThis.URLSearchParams = URLSearchParams;
    globalThis.document = { querySelectorAll(sel) { return sel === '[data-hw-engage-game="jumps"]' ? [root] : []; } };
    globalThis.window = {
        matchMedia: () => ({ matches: false }),
        setTimeout: (fn, delay) => { fakeNow += delay; fn(); return 1; },
        addEventListener(t, fn) { windowListeners[t] = fn; },
        fetch(url, init) {
            fetchCalls.push({ url, body: String(init.body) });
            if (url === '/start') {
                return Promise.resolve({
                    status: 200,
                    json: () => Promise.resolve({ ok: true, token: 'b'.repeat(64), minSeconds: 3, deal: cfg.deal })
                });
            }
            const index = fetchCalls.filter((c) => c.url === '/finish').length - 1;
            const answer = cfg.finishResponses ? cfg.finishResponses[index] : { body: cfg.finishAnswer };
            if (answer.offline) {
                return Promise.reject(new Error('offline'));
            }
            return Promise.resolve({
                status: answer.status || 200,
                json: () => answer.invalidJson ? Promise.reject(new Error('not JSON')) : Promise.resolve(answer.body)
            });
        },
        Phaser: {
            Scene: function () {},
            Scale: { FIT: 1, CENTER_HORIZONTALLY: 1 },
            Class: function (def) { const C = function () { def.initialize.call(this); }; C.prototype = def; return C; },
            Game: function (gcfg) {
                this.canvas = makeEl('canvas');
                sceneInstance = gcfg.scene;
                sceneInstance.add = { graphics: makeGfx, container: makeContainer };
                sceneInstance.input = { on() {} };
                sceneInstance.create();
            }
        }
    };
    delete require.cache[require.resolve(apiPath)];
    delete require.cache[require.resolve(jumpsPath)];
    require(apiPath);
    const finish = window.HwEngageApi.finish;
    let submittedJournal = null;
    window.HwEngageApi.finish = (root, token, journal) => {
        submittedJournal = journal;
        return finish(root, token, journal);
    };
    require(jumpsPath);
    const jump = () => windowListeners.keydown({ code: 'Space', key: ' ', repeat: false, preventDefault() {} });
    return cfg.play({
        playBtn, againBtn, resultEl, clearedEl, starsEl, jump,
        getJournal() { return submittedJournal && submittedJournal.map((move) => move.slice()); },
        setTime(ms) { fakeNow = 10000 + ms; },
        update() { sceneInstance.update(); },
        fetchCalls
    });
}

(async () => {
    const barrierDeal = {
        durationMs: 4000, jumpMs: 700,
        obstacles: [
            { t: 1500, kind: 0, star: 1 },
            { t: 2200, kind: 0, star: 0 }
        ]
    };
    const a = await runScenario({
        deal: barrierDeal,
        finishAnswer: { ok: true, points: 30, moves: 2, seconds: 4, stats: { cleared: 2, stars: 1, hit: 0, units: 4, runMs: 4000 } },
        async play(ctx) {
            ctx.playBtn.listeners.click();
            await new Promise((r) => setImmediate(r));
            ctx.setTime(1000); ctx.jump(); // interval [1000, 1700]
            ctx.setTime(1700); ctx.jump(); // exact a + JumpMs: must be ignored
            ctx.setTime(1750); ctx.jump(); // interval [1750, 2450] before update() ran for t=1500
            ctx.setTime(2300); ctx.update(); // both 1500 (old interval) and 2200 (new interval) clear
            ctx.setTime(4100); ctx.update();
            await new Promise((r) => setImmediate(r));
            const fin = ctx.fetchCalls.find((c) => c.url === '/finish');
            return {
                moves: fin ? JSON.parse(new URLSearchParams(fin.body).get('moves')) : null,
                clearedText: ctx.clearedEl.textContent,
                starsText: ctx.starsEl.textContent,
                resultText: ctx.resultEl.textContent
            };
        }
    });

    const shelfDeal = {
        durationMs: 4000, jumpMs: 700,
        obstacles: [
            { t: 1500, kind: 1, star: 0 },
            { t: 2500, kind: 0, star: 1 }
        ]
    };
    const b = await runScenario({
        deal: shelfDeal,
        finishAnswer: { ok: true, points: 0, moves: 1, seconds: 4, stats: { cleared: 0, stars: 0, hit: 1, units: 0, runMs: 1500 } },
        async play(ctx) {
            ctx.playBtn.listeners.click();
            await new Promise((r) => setImmediate(r));
            ctx.setTime(1000); ctx.jump(); // [1000, 1700] hits shelf at 1500
            ctx.setTime(1501); ctx.update(); // the frame resolves the shelf collision at 1500
            ctx.setTime(1750); ctx.jump(); // jump after collision: must not record
            ctx.setTime(2000); ctx.jump(); // jump after endRun: must not record
            ctx.setTime(2600); ctx.update();
            await new Promise((r) => setImmediate(r));
            const fin = ctx.fetchCalls.find((c) => c.url === '/finish');
            return {
                moves: fin ? JSON.parse(new URLSearchParams(fin.body).get('moves')) : null,
                clearedText: ctx.clearedEl.textContent,
                starsText: ctx.starsEl.textContent,
                resultText: ctx.resultEl.textContent
            };
        }
    });

    console.log(JSON.stringify({ a, b }));
})();
JS;

[$j19rc, $j19out, $j19err] = $runNodeScript($j19js, [$apiJsPath, $jumpsJsPath]);
$j19data = json_decode($j19out, true);
check($j19rc === 0 && \is_array($j19data), 'J19: node simulation exited cleanly: ' . $j19err . ' | ' . $j19out);
$j19aMoves = $j19data['a']['moves'] ?? null;
check($j19aMoves === [[1000], [1750]], 'J19: edge jump at a + JumpMs omitted and frame-gap barrier run sends [[1000],[1750]]');
check(($j19data['a']['clearedText'] ?? '') === 'Cleared: 2' && ($j19data['a']['starsText'] ?? '') === 'Stars: 1', 'J19: frame-gap barrier and star cleared using previous air interval');
$j19aJudge = $rules->judge([
    'durationMs' => 4000, 'jumpMs' => 700,
    'obstacles' => [
        ['t' => 1500, 'kind' => 0, 'star' => 1],
        ['t' => 2200, 'kind' => 0, 'star' => 0],
    ],
], \is_array($j19aMoves) ? $j19aMoves : [], 4000, $j4numbers);
check($j19aJudge !== null && $j19aJudge->stats['cleared'] === 2 && $j19aJudge->stats['stars'] === 1 && $j19aJudge->stats['hit'] === 0, 'J19: client HUD agrees with server judge() on frame-gap barrier');

$j19bMoves = $j19data['b']['moves'] ?? null;
check($j19bMoves === [[1000]], 'J19: frame-gap shelf collision blocks post-collision jumps from journal');
check(($j19data['b']['clearedText'] ?? '') === 'Cleared: 0' && ($j19data['b']['starsText'] ?? '') === 'Stars: 0', 'J19: shelf collision stops obstacle and star counting');
$j19bJudge = $rules->judge([
    'durationMs' => 4000, 'jumpMs' => 700,
    'obstacles' => [
        ['t' => 1500, 'kind' => 1, 'star' => 0],
        ['t' => 2500, 'kind' => 0, 'star' => 1],
    ],
], \is_array($j19bMoves) ? $j19bMoves : [], 4000, $j4numbers);
check($j19bJudge !== null && $j19bJudge->stats['cleared'] === 0 && $j19bJudge->stats['hit'] === 1, 'J19: client shelf collision agrees with server judge()');
$checks++;

// --- J20: client network drop retry and alreadyAccepted result display ---------------

$j20js = <<<'JS'
const apiPath = process.argv[2];
const jumpsPath = process.argv[3];
let fakeNow = 10000;
Date.now = () => fakeNow;
const fetchCalls = [];
const windowListeners = {};
let finishAttempt = 0;

function makeEl(tag) {
    return {
        tagName: tag, hidden: false, disabled: false, textContent: '', style: {}, attrs: {}, listeners: {},
        getAttribute(n) { return Object.prototype.hasOwnProperty.call(this.attrs, n) ? this.attrs[n] : null; },
        setAttribute(n, v) { this.attrs[n] = String(v); },
        addEventListener(t, fn) { this.listeners[t] = fn; }
    };
}
const root = makeEl('section');
root.attrs = {
    'data-hw-engage-game': 'jumps', 'data-start': '/start', 'data-finish': '/finish',
    'data-text-hud-cleared': 'Cleared: %d', 'data-text-hud-stars': 'Stars: %d',
    'data-text-result': 'Cleared %d, stars %d, units %d', 'data-text-result-points': 'Points: %d',
    'data-text-result-zero': 'Zero', 'data-text-hit': 'Hit!', 'data-text-too-fast': 'Too fast',
    'data-text-already-accepted': 'Already accepted refusal', 'data-text-error': 'Network error'
};
const board = makeEl('div'), playBtn = makeEl('button'), againBtn = makeEl('button');
againBtn.hidden = true;
const resultEl = makeEl('p'), clearedEl = makeEl('span'), starsEl = makeEl('span'), timeBarEl = makeEl('div');
const map = {
    '[data-hw-jumps-board]': board, '[data-hw-jumps-play]': playBtn, '[data-hw-jumps-again]': againBtn,
    '[data-hw-jumps-result]': resultEl, '[data-hw-jumps-cleared]': clearedEl,
    '[data-hw-jumps-stars]': starsEl, '[data-hw-jumps-time-bar]': timeBarEl
};
root.querySelector = (sel) => map[sel] || null;
let sceneInstance = null;
function makeGfx() {
    return { x: 0, y: 0, visible: true, alpha: 1, fillStyle() {}, lineStyle() {}, fillRect() {}, fillCircle() {}, strokeCircle() {}, fillPoints() {}, destroy() {} };
}
function makeContainer(x, y, children) {
    return { x, y, visible: true, list: children || [], add(c) { this.list.push(c); }, destroy() {} };
}
globalThis.URLSearchParams = URLSearchParams;
globalThis.document = { querySelectorAll(sel) { return sel === '[data-hw-engage-game="jumps"]' ? [root] : []; } };
globalThis.window = {
    matchMedia: () => ({ matches: false }),
    setTimeout: (fn) => { fn(); return 1; },
    addEventListener(t, fn) { windowListeners[t] = fn; },
    fetch(url, init) {
        fetchCalls.push({ url, body: String(init.body) });
        if (url === '/start') {
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({
                    ok: true, token: 'c'.repeat(64), minSeconds: 3,
                    deal: { durationMs: 4000, jumpMs: 700, obstacles: [{ t: 1800, kind: 0, star: 1 }] }
                })
            });
        }
        finishAttempt += 1;
        if (finishAttempt === 1) {
            return Promise.reject(new Error('offline'));
        }
        return Promise.resolve({
            status: 200,
            json: () => Promise.resolve({
                ok: false, reason: 'alreadyAccepted', points: 25, moves: 1, seconds: 4
            })
        });
    },
    Phaser: {
        Scene: function () {},
        Scale: { FIT: 1, CENTER_HORIZONTALLY: 1 },
        Class: function (def) { const C = function () { def.initialize.call(this); }; C.prototype = def; return C; },
        Game: function (gcfg) {
            this.canvas = makeEl('canvas');
            sceneInstance = gcfg.scene;
            sceneInstance.add = { graphics: makeGfx, container: makeContainer };
            sceneInstance.input = { on() {} };
            sceneInstance.create();
        }
    }
};

require(apiPath);
require(jumpsPath);

(async () => {
    playBtn.listeners.click();
    await new Promise((r) => setImmediate(r));
    fakeNow = 11500;
    windowListeners.keydown({ code: 'Space', key: ' ', repeat: false, preventDefault() {} });
    fakeNow = 14100;
    sceneInstance.update();
    await new Promise((r) => setImmediate(r));
    await new Promise((r) => setImmediate(r));
    const afterDrop = {
        resultText: resultEl.textContent,
        againVisible: !againBtn.hidden && !againBtn.disabled,
        startCount: fetchCalls.filter((c) => c.url === '/start').length,
        finishCount: fetchCalls.filter((c) => c.url === '/finish').length
    };
    againBtn.listeners.click();
    await new Promise((r) => setImmediate(r));
    await new Promise((r) => setImmediate(r));
    const finCalls = fetchCalls.filter((c) => c.url === '/finish');
    const firstParams = new URLSearchParams(finCalls[0].body);
    const secondParams = finCalls[1] ? new URLSearchParams(finCalls[1].body) : null;
    const afterRetry = {
        resultText: resultEl.textContent,
        clearedText: clearedEl.textContent,
        againVisible: !againBtn.hidden && !againBtn.disabled,
        startCount: fetchCalls.filter((c) => c.url === '/start').length,
        finishCount: finCalls.length,
        sameToken: secondParams !== null && firstParams.get('token') === secondParams.get('token'),
        sameMoves: secondParams !== null && firstParams.get('moves') === secondParams.get('moves')
    };
    againBtn.listeners.click();
    await new Promise((r) => setImmediate(r));
    const afterNextStart = {
        startCount: fetchCalls.filter((c) => c.url === '/start').length
    };
    console.log(JSON.stringify({ afterDrop, afterRetry, afterNextStart }));
})();
JS;

[$j20rc, $j20out, $j20err] = $runNodeScript($j20js, [$apiJsPath, $jumpsJsPath]);
$j20data = json_decode($j20out, true);
check($j20rc === 0 && \is_array($j20data), 'J20: node simulation exited cleanly: ' . $j20err . ' | ' . $j20out);
check(($j20data['afterDrop']['resultText'] ?? '') === 'Network error' && ($j20data['afterDrop']['againVisible'] ?? false) === true, 'J20: network drop shows error and enables retry button');
check(($j20data['afterRetry']['finishCount'] ?? 0) === 2 && ($j20data['afterRetry']['startCount'] ?? 0) === 1, 'J20: retry button resends finish without calling start');
check(($j20data['afterRetry']['sameToken'] ?? false) === true && ($j20data['afterRetry']['sameMoves'] ?? false) === true, 'J20: retry sends the exact same token and journal');
check(str_contains((string) ($j20data['afterRetry']['resultText'] ?? ''), 'Points: 25')
    && !str_contains((string) ($j20data['afterRetry']['resultText'] ?? ''), 'Already accepted'),
    'J20: alreadyAccepted with saved points renders as result with points');
check(($j20data['afterNextStart']['startCount'] ?? 0) === 2, 'J20: Play again after done starts a fresh session');
$checks++;

// --- J21: shared api reasonText() maps 'origin' to data-text-origin-denied -----------

$j21js = <<<'JS'
const apiPath = process.argv[2];
globalThis.window = { fetch: () => Promise.resolve() };
globalThis.URLSearchParams = URLSearchParams;
require(apiPath);
const root = {
    attrs: { 'data-text-origin-denied': 'Origin denied text', 'data-text-error': 'Generic error' },
    getAttribute(n) { return Object.prototype.hasOwnProperty.call(this.attrs, n) ? this.attrs[n] : null; }
};
console.log(JSON.stringify({
    origin: window.HwEngageApi.reasonText(root, { ok: false, reason: 'origin' }),
    originDenied: window.HwEngageApi.reasonText(root, { ok: false, reason: 'originDenied' })
}));
JS;

[$j21rc, $j21out, $j21err] = $runNodeScript($j21js, [$apiJsPath]);
$j21data = json_decode($j21out, true);
check($j21rc === 0 && \is_array($j21data), 'J21: api node check exited cleanly: ' . $j21err);
check(($j21data['origin'] ?? '') === 'Origin denied text', 'J21: reasonText maps reason origin to data-text-origin-denied');
check(($j21data['originDenied'] ?? '') === 'Origin denied text', 'J21: reasonText still maps originDenied to data-text-origin-denied');
$checks++;

// --- J22: GameController::start() and finish() return 404 on unknown game type -------

final class JumpsPostRequestDouble extends \Symfony\Component\HttpFoundation\Request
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

$j22start404 = false;
try {
    $j15on->start(new JumpsPostRequestDouble('shop.example', 'https://shop.example'), new JumpsChannelContextDouble($channel, $j15member), 'unknown_game');
} catch (NotFoundHttpException) {
    $j22start404 = true;
}
check($j22start404, 'J22: POST start for unknown game type answers 404');

$j22finish404 = false;
try {
    $j15on->finish(
        new JumpsPostRequestDouble('shop.example', 'https://shop.example', ['token' => str_repeat('a', 64), 'moves' => '[]']),
        new JumpsChannelContextDouble($channel, $j15member),
        'unknown_game',
    );
} catch (NotFoundHttpException) {
    $j22finish404 = true;
}
check($j22finish404, 'J22: POST finish for unknown game type answers 404');
$checks++;

// --- J23: Play before scene ready waits without crash; double click sends one start --

$j23js = <<<'JS'
const apiPath = process.argv[2];
const jumpsPath = process.argv[3];
let fakeNow = 10000;
Date.now = () => fakeNow;
const fetchCalls = [];
let resolveStart = null;

function makeEl(tag) {
    return {
        tagName: tag, hidden: false, disabled: false, textContent: '', style: {}, attrs: {}, listeners: {},
        getAttribute(n) { return Object.prototype.hasOwnProperty.call(this.attrs, n) ? this.attrs[n] : null; },
        setAttribute(n, v) { this.attrs[n] = String(v); },
        addEventListener(t, fn) { this.listeners[t] = fn; }
    };
}
const root = makeEl('section');
root.attrs = {
    'data-hw-engage-game': 'jumps', 'data-start': '/start', 'data-finish': '/finish',
    'data-text-hud-cleared': 'Cleared: %d', 'data-text-hud-stars': 'Stars: %d',
    'data-text-result': 'Cleared %d, stars %d, units %d', 'data-text-result-points': 'Points: %d',
    'data-text-result-zero': 'Zero', 'data-text-hit': 'Hit!', 'data-text-too-fast': 'Too fast',
    'data-text-error': 'Error'
};
const board = makeEl('div'), playBtn = makeEl('button'), againBtn = makeEl('button');
againBtn.hidden = true;
const resultEl = makeEl('p'), clearedEl = makeEl('span'), starsEl = makeEl('span'), timeBarEl = makeEl('div');
const map = {
    '[data-hw-jumps-board]': board, '[data-hw-jumps-play]': playBtn, '[data-hw-jumps-again]': againBtn,
    '[data-hw-jumps-result]': resultEl, '[data-hw-jumps-cleared]': clearedEl,
    '[data-hw-jumps-stars]': starsEl, '[data-hw-jumps-time-bar]': timeBarEl
};
root.querySelector = (sel) => map[sel] || null;
let sceneInstance = null;
function makeGfx() {
    return { x: 0, y: 0, visible: true, alpha: 1, fillStyle() {}, lineStyle() {}, fillRect() {}, fillCircle() {}, strokeCircle() {}, fillPoints() {}, destroy() {} };
}
function makeContainer(x, y, children) {
    return { x, y, visible: true, list: children || [], add(c) { this.list.push(c); }, destroy() {} };
}
globalThis.URLSearchParams = URLSearchParams;
globalThis.document = { querySelectorAll(sel) { return sel === '[data-hw-engage-game="jumps"]' ? [root] : []; } };
globalThis.window = {
    matchMedia: () => ({ matches: false }),
    setTimeout: (fn) => { fn(); return 1; },
    addEventListener() {},
    fetch(url, init) {
        fetchCalls.push({ url, body: String(init.body) });
        return new Promise((resolve) => {
            resolveStart = () => resolve({
                status: 200,
                json: () => Promise.resolve({
                    ok: true, token: 'd'.repeat(64), minSeconds: 3,
                    deal: { durationMs: 4000, jumpMs: 700, obstacles: [{ t: 1800, kind: 0, star: 0 }] }
                })
            });
        });
    },
    Phaser: {
        Scene: function () {},
        Scale: { FIT: 1, CENTER_HORIZONTALLY: 1 },
        Class: function (def) { const C = function () { def.initialize.call(this); }; C.prototype = def; return C; },
        Game: function (gcfg) {
            this.canvas = makeEl('canvas');
            sceneInstance = gcfg.scene;
            sceneInstance.add = { graphics: makeGfx, container: makeContainer };
            sceneInstance.input = { on() {} };
            // Delayed scene creation: create() is NOT called yet.
        }
    }
};

require(apiPath);
require(jumpsPath);

(async () => {
    let threw = false;
    try {
        playBtn.listeners.click();
        playBtn.listeners.click();
    } catch (e) {
        threw = true;
    }
    const callsBeforeReady = fetchCalls.length;
    sceneInstance.create();
    playBtn.listeners.click();
    const callsWhileStarting = fetchCalls.length;
    if (resolveStart) {
        resolveStart();
    }
    await new Promise((r) => setImmediate(r));
    await new Promise((r) => setImmediate(r));
    console.log(JSON.stringify({
        threw,
        callsBeforeReady,
        callsWhileStarting,
        playHidden: playBtn.hidden,
        resultText: resultEl.textContent
    }));
})();
JS;

[$j23rc, $j23out, $j23err] = $runNodeScript($j23js, [$apiJsPath, $jumpsJsPath]);
$j23data = json_decode($j23out, true);
check($j23rc === 0 && \is_array($j23data), 'J23: node simulation exited cleanly: ' . $j23err . ' | ' . $j23out);
check(($j23data['threw'] ?? true) === false, 'J23: Play click before scene ready does not throw');
check(($j23data['callsBeforeReady'] ?? -1) === 0, 'J23: Play before scene ready waits instead of calling start prematurely');
check(($j23data['callsWhileStarting'] ?? -1) === 1, 'J23: scene ready triggers exactly one start even after double click');
check(($j23data['playHidden'] ?? false) === true && ($j23data['resultText'] ?? 'x') === '', 'J23: run begins cleanly after scene becomes ready');
$checks++;

// J24: use the same Phaser and fetch doubles as J19, with explicit frame times.
$j24base = substr($j19js, 0, strpos($j19js, "\n(async () => {"));
$j24js = $j24base . <<<'JS'
(async () => {
    const results = [];
    for (const test of [
        { name: 'shelfSame', kind: 1, jump: 1500 },
        { name: 'barrierSame', kind: 0, jump: 1500 },
        { name: 'shelfBefore', kind: 1, jump: 1499 },
        { name: 'shelfAfter', kind: 1, jump: 1501 },
        { name: 'frameGap', kind: 0, jump: 2000, noFrame: true },
        { name: 'lateShelf', kind: 1, jump: 2000, noFrame: true },
        { name: 'lastBarrier', kind: 0, jump: 4000, at: 4000 }
    ]) {
        const at = test.at || 1500;
        results.push(await runScenario({
            deal: { durationMs: 4000, jumpMs: 700, obstacles: [{ t: at, kind: test.kind, star: 0 }] },
            finishAnswer: { ok: true, points: 0 },
            async play(ctx) {
                const flush = () => new Promise((r) => setImmediate(r));
                ctx.playBtn.listeners.click(); await flush();
                if (!test.noFrame && test.jump >= at) { ctx.setTime(at); ctx.update(); }
                const atFrame = ctx.clearedEl.textContent;
                const atFinishes = ctx.fetchCalls.filter((c) => c.url === '/finish').length;
                ctx.setTime(test.jump); ctx.jump();
                const afterPress = ctx.clearedEl.textContent;
                const pressFinishes = ctx.fetchCalls.filter((c) => c.url === '/finish').length;
                ctx.setTime(Math.max(at, test.jump) + 1); ctx.update();
                const resolved = ctx.clearedEl.textContent;
                if (test.jump < 3000) { ctx.setTime(3000); ctx.jump(); }
                await flush();
                ctx.setTime(4100); ctx.update(); await flush();
                const finishes = ctx.fetchCalls.filter((c) => c.url === '/finish');
                return {
                    name: test.name, atFrame, atFinishes, afterPress, pressFinishes, resolved,
                    moves: finishes[0] ? JSON.parse(new URLSearchParams(finishes[0].body).get('moves')) : null,
                    finishes: finishes.length, recordedMoves: ctx.getJournal()
                };
            }
        }));
    }
    console.log(JSON.stringify(results));
})();
JS;
[$j24rc, $j24out, $j24err] = $runNodeScript($j24js, [$apiJsPath, $jumpsJsPath]);
$j24data = json_decode($j24out, true);
check($j24rc === 0 && \is_array($j24data) && \count($j24data) === 7, 'J24: boundary scenarios complete: ' . $j24err);
foreach ($j24data ?? [] as $case) {
    $name = $case['name'];
    $hit = \in_array($name, ['shelfSame', 'shelfBefore', 'frameGap'], true);
    check($case['atFinishes'] === 0 && $case['pressFinishes'] === 0, "J24: $name input does not resolve obstacles or finish");
    check($case['afterPress'] === $case['atFrame'], "J24: $name input leaves obstacle count alone");
    check($case['resolved'] === ($hit ? 'Cleared: 0' : 'Cleared: 1'), "J24: $name frame resolves the obstacle once");
    check($case['finishes'] === 1, "J24: $name sends finish once");
    if ($hit) {
        $expectedMove = $name === 'shelfBefore' ? 1499 : ($name === 'frameGap' ? 2000 : 1500);
        check($case['moves'] === [[$expectedMove]], "J24: $name sends only input before collision");
        check($case['recordedMoves'] === $case['moves'], "J24: $name records no input after collision, including during finish");
    }
    if ($name === 'shelfAfter') {
        check($case['moves'] === [[1501], [3000]], 'J24: jump 1 ms after a checked shelf is recorded without recounting it');
    }
    if ($name === 'shelfSame' || $name === 'barrierSame' || $name === 'lastBarrier') {
        check($case['atFrame'] === 'Cleared: 0', "J24: $name equal-time frame defers the obstacle");
    }
    $kind = \in_array($name, ['barrierSame', 'frameGap', 'lastBarrier'], true) ? 0 : 1;
    $at = $name === 'lastBarrier' ? 4000 : 1500;
    $server = $rules->judge(['durationMs' => 4000, 'jumpMs' => 700, 'obstacles' => [['t' => $at, 'kind' => $kind, 'star' => 0]]], $case['moves'] ?? [], 4000, $j4numbers);
    check($server !== null && $server->stats['hit'] === (int) $hit
        && $server->stats['cleared'] === ($hit ? 0 : 1)
        && $server->stats['runMs'] === ($hit ? 1500 : 4000), "J24: $name client and server agree on event time and outcome");
}
$checks++;

// J25: read the actual service node, not an unrelated tag elsewhere in the file.
check((new \ReflectionClass(\Hollywool\Engage\Storefront\Twig\EngageTwigExtension::class))->implementsInterface(\Twig\Extension\ExtensionInterface::class), 'J25: Twig extension implements ExtensionInterface');
$j25xml = simplexml_load_string($servicesXml);
$j25xml->registerXPathNamespace('di', 'http://symfony.com/schema/dic/services');
check(\count($j25xml->xpath('//di:service[@id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension"]/di:tag[@name="twig.extension"]')) === 1, 'J25: Twig extension service carries its explicit tag');
$checks++;

// J26: exercise the shared engine without changing the shipped jumps numbers.
$j26rules = new class implements \Hollywool\Engage\Service\GameRules {
    public array $layout = ['durationMs' => 40000];
    public function type(): string { return 'term'; }
    public function page(): ?string { return null; }
    public function defaults(): array { return []; }
    public function numbers(EngageConfig $config, ?string $salesChannelId): array { return ['minSeconds' => 5, 'pointsBest' => 0]; }
    public function deal(array $numbers, \Closure $random): array { return $this->layout; }
    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?\Hollywool\Engage\Service\GameResult { return new \Hollywool\Engage\Service\GameResult(0, 0, []); }
};
foreach ([[40000, 46], [40001, 47], [0, 30], [-1, 30], ['40000', 30], [null, 30]] as [$duration, $expected]) {
    $j26rules->layout = $duration === null ? [] : ['durationMs' => $duration];
    $conn = new JumpsConnectionDouble();
    $service = new GameSessionService($makeConfig(['HollywoolEngage.config.gamesSessionTtlSeconds' => 30]), new ProfileStore($conn), new JumpsPortDouble(), $conn, new GameRulesRegistry([$j26rules]));
    $started = $service->start($customer, $channel, 'term', $utc('2026-04-01 10:00:00'));
    check(($started['expiresInSeconds'] ?? null) === $expected, 'J26: duration ' . var_export($duration, true) . " gives $expected seconds");
    $row = array_values($conn->rows)[0];
    check($row['expires_at'] === $utc('2026-04-01 10:00:00')->modify("+$expected seconds")->format(\Shopware\Core\Defaults::STORAGE_DATE_TIME_FORMAT), 'J26: stored expiry agrees with answer');
    if ($duration === 40000) {
        $finished = $service->finish($customer, 'term', $started['token'], '[]', $channel, new \Shopware\Core\Framework\Context(), $utc('2026-04-01 10:00:40'));
        check(($finished['ok'] ?? null) === true, 'J26: forty second party is accepted with setting thirty');
    }
}
$j26conn = new JumpsConnectionDouble();
$j26pairs = new GameSessionService($makeConfig(['HollywoolEngage.config.gamesSessionTtlSeconds' => 30]), new ProfileStore($j26conn), new JumpsPortDouble(), $j26conn, new GameRulesRegistry([new PairsGame()]));
check($j26pairs->start($customer, $channel, 'pairs', $utc('2026-04-01 10:00:00'))['expiresInSeconds'] === 30, 'J26: pairs without duration keep their previous life');
$j26actual = new GameSessionService($makeConfig(['HollywoolEngage.config.gamesSessionTtlSeconds' => 30]), new ProfileStore($j26conn), new JumpsPortDouble(), $j26conn, $j12registry);
$j26start = $j26actual->start($customer, $channel, 'jumps', $utc('2026-04-01 10:00:00'));
check($j26start['expiresInSeconds'] === 44, 'J26: shipped jumps minimum three and duration forty give forty-four seconds');
$j26journal = [];
foreach ($j26start['deal']['obstacles'] as $obstacle) {
    if ($obstacle['kind'] === 0) {
        $j26journal[] = [$obstacle['t']];
    }
}
$j26finish = $j26actual->finish($customer, 'jumps', $j26start['token'], json_encode($j26journal), $channel, new \Shopware\Core\Framework\Context(), $utc('2026-04-01 10:00:40'));
check(($j26finish['ok'] ?? null) === true && ($j26finish['points'] ?? 0) > 0, 'J26: real jumps party at forty seconds is accepted with points');
$checks++;

// J27: transport trouble and unknown answers must preserve the completed run.
$j27js = $j24base . <<<'JS'
(async () => {
    const results = [];
    const answers = [
        { name: 'busy', status: 503, body: { ok: false, reason: 'limit' } },
        { name: 'busyOk', status: 500, body: { ok: true, points: 99 } },
        { name: 'unknown', body: { ok: false, reason: 'newReason' } },
        { name: 'notJson', invalidJson: true },
        { name: 'offline', offline: true },
        { name: 'missingOk', body: { reason: 'limit' } },
        { name: 'limit', body: { ok: false, reason: 'limit' } },
        { name: 'tooFast', body: { ok: false, reason: 'tooFast' } }
    ];
    for (const answer of answers) {
        results.push(await runScenario({
            deal: { durationMs: 4000, jumpMs: 700, obstacles: [] },
            finishResponses: [answer, { body: { ok: false, reason: 'alreadyAccepted', points: 25 } }],
            async play(ctx) {
                const flush = () => new Promise((r) => setImmediate(r));
                ctx.playBtn.listeners.click(); await flush();
                ctx.setTime(1000); ctx.jump(); ctx.setTime(4100); ctx.update(); await flush();
                const firstText = ctx.resultEl.textContent;
                const enabled = !ctx.againBtn.hidden && !ctx.againBtn.disabled;
                ctx.againBtn.listeners.click(); await flush();
                const finishes = ctx.fetchCalls.filter((c) => c.url === '/finish');
                return {
                    name: answer.name, firstText, enabled,
                    starts: ctx.fetchCalls.filter((c) => c.url === '/start').length,
                    finishes: finishes.length,
                    sameBody: finishes.length === 2 && finishes[0].body === finishes[1].body,
                    result: ctx.resultEl.textContent
                };
            }
        }));
    }
    console.log(JSON.stringify(results));
})();
JS;
[$j27rc, $j27out, $j27err] = $runNodeScript($j27js, [$apiJsPath, $jumpsJsPath]);
$j27data = json_decode($j27out, true);
check($j27rc === 0 && \is_array($j27data) && \count($j27data) === 8, 'J27: resend scenarios complete: ' . $j27err);
foreach ($j27data ?? [] as $case) {
    $name = $case['name'];
    check($case['enabled'], "J27: $name enables the button");
    if ($name === 'limit') {
        check($case['firstText'] === 'Limit reached' && $case['starts'] === 2 && $case['finishes'] === 1, 'J27: known refusal shows its text and permits a new party');
    } elseif ($name === 'tooFast') {
        check(str_contains($case['firstText'], 'Points: 25') && $case['finishes'] === 2 && $case['sameBody'], 'J27: tooFast waits and automatically resends the same run');
    } else {
        check($case['firstText'] === 'Error', "J27: $name shows retry error rather than refusal");
        check($case['starts'] === 1 && $case['finishes'] === 2 && $case['sameBody'], "J27: $name resends the exact token and journal without start");
        check(str_contains($case['result'], 'Points: 25'), "J27: $name displays saved points after resend");
    }
}
$checks++;

// J28: the elapsed limit includes its endpoint and excludes every later obstacle.
foreach ([0, 1500, 2000, 2500, 3000, 5000] as $elapsed) {
    foreach ([0, 1] as $laterKind) {
        $limit = min(4000, $elapsed);
        $result = $rules->judge(['durationMs' => 4000, 'jumpMs' => 700, 'obstacles' => [
            ['t' => 1500, 'kind' => 1, 'star' => 0],
            ['t' => 2500, 'kind' => $laterKind, 'star' => 1],
            ['t' => 4500, 'kind' => 0, 'star' => 1],
        ]], [], $elapsed, $j4numbers);
        $hit = $limit >= 2500 && $laterKind === 0;
        check($result !== null && $result->stats === [
            'cleared' => $limit < 1500 ? 0 : ($limit < 2500 || $laterKind === 0 ? 1 : 2),
            'stars' => 0, 'hit' => (int) $hit,
            'units' => $limit < 1500 ? 0 : ($limit < 2500 || $laterKind === 0 ? 1 : 2),
            'runMs' => $hit ? 2500 : $limit,
        ], "J28: elapsed $elapsed kind $laterKind respects the horizon");
    }
}
$checks++;

report($checks);
