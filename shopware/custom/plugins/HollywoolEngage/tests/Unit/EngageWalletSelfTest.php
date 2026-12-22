<?php declare(strict_types=1);

/** Wallet contracts K1 to K27 on the real services and in-memory storage. */
use Hollywool\Engage\Service\CoinService;
use Hollywool\Engage\Service\EnergyService;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\Game\PairsGame;
use Hollywool\Engage\Service\GameResult;
use Hollywool\Engage\Service\GameRules;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\GameSessionService;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Storefront\Controller\GameController;
use Hollywool\Engage\Storefront\Controller\WalletController;
use Hollywool\Engage\Storefront\Twig\EngageTwigExtension;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Reuse the session fixtures and run their full contract before the wallet checks.
define('HW_EMBEDDED_SELFTEST', true);
ob_start();
require __DIR__ . '/EngageGameSessionSelfTest.php';
ob_end_clean();
require_once $src . '/Service/CoinService.php';
require_once $src . '/Service/EnergyService.php';
require_once $src . '/Storefront/Controller/WalletController.php';
require_once $src . '/Storefront/Twig/EngageTwigExtension.php';

final class WalletConnectionDouble extends GameConnectionDouble
{
    public array $profiles = [];
    public array $ledger = [];
    public bool $failCoinWrite = false;
    public bool $failSessionInsert = false;
    public bool $failEnergyWrite = false;
    public ?\Closure $afterProfileRead = null;

    public function transactional(\Closure $closure): mixed
    {
        $before = [$this->profiles, $this->ledger, $this->rows];
        $outer = $this->inTransaction;
        $this->inTransaction = true;
        try {
            return $closure($this);
        } catch (\Throwable $error) {
            [$this->profiles, $this->ledger, $this->rows] = $before;
            throw $error;
        } finally {
            $this->inTransaction = $outer;
        }
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        if (str_contains($sql, 'INTO `engage_coin`')) {
            if ($this->failCoinWrite) {
                throw new \RuntimeException('coin write failed');
            }
            $this->statements[] = ['sql' => $sql, 'params' => $params, 'tx' => $this->inTransaction];
            $key = bin2hex($params['c']) . ':' . $params['r'] . ':' . $params['ref'];
            if (isset($this->ledger[$key]) && str_contains($sql, 'INSERT IGNORE')) {
                return 0;
            }
            $this->ledger[$key] = $params;
            return 1;
        }
        if (str_contains($sql, 'INTO `engage_profile`')) {
            $this->profiles[$params['c']] ??= ['energy' => 0, 'energy_updated_at' => null, 'energy_regen_minutes' => 0];
        }
        if (str_starts_with($sql, 'UPDATE `engage_profile`')) {
            if ($this->failEnergyWrite) {
                throw new \RuntimeException('energy write failed');
            }
            $existing = $this->profiles[$params['c']] ?? ['energy' => 0, 'energy_updated_at' => null, 'energy_regen_minutes' => 0];
            if (str_contains($sql, '<=> :seen')) {
                $matchesSeen = (!str_contains($sql, '`energy` = :seenEnergy') || (int) ($existing['energy'] ?? 0) === (int) ($params['seenEnergy'] ?? -1))
                    && ($existing['energy_updated_at'] ?? null) === ($params['seen'] ?? null)
                    && ((int) ($existing['energy_regen_minutes'] ?? 0) === (int) ($params['seenInterval'] ?? 0))
                    && (($existing['energy_regen_minutes'] ?? null) === null) === (($params['seenInterval'] ?? null) === null);
                if ($matchesSeen) {
                    $this->profiles[$params['c']] = [
                        'energy' => $params['e'],
                        'energy_updated_at' => $params['n'],
                        'energy_regen_minutes' => $params['r'],
                    ];
                }
            } elseif (str_contains($sql, 'AND `energy_regen_minutes` = 0')) {
                $matchesSeen = !str_contains($sql, 'AND `energy_updated_at` = :seen')
                    || ($existing['energy_updated_at'] === ($params['seen'] ?? null));
                if (($existing['energy_regen_minutes'] ?? 0) === 0 && $existing['energy_updated_at'] !== null && $matchesSeen) {
                    $existing['energy_updated_at'] = $params['n'];
                    if (str_contains($sql, '`energy_regen_minutes` = :r')) {
                        $existing['energy_regen_minutes'] = $params['r'];
                    }
                    $this->profiles[$params['c']] = $existing;
                }
            } else {
                $this->profiles[$params['c']] = [
                    'energy' => $params['e'],
                    'energy_updated_at' => $params['n'],
                    'energy_regen_minutes' => str_contains($sql, '`energy_regen_minutes` = :r')
                        ? $params['r']
                        : ($existing['energy_regen_minutes'] ?? 0),
                ];
            }
        }
        if ($this->failSessionInsert && str_starts_with($sql, 'INSERT INTO `engage_game_session`')) {
            throw new \RuntimeException('session write failed');
        }
        return parent::executeStatement($sql, $params, $types);
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM `engage_profile`')) {
            $this->statements[] = ['sql' => $query, 'params' => $params, 'tx' => $this->inTransaction];
            $row = $this->profiles[$params['c']] ?? false;
            if ($this->afterProfileRead !== null) {
                $hook = $this->afterProfileRead;
                $this->afterProfileRead = null;
                $hook();
            }
            return $row;
        }
        return parent::fetchAssociative($query, $params, $types);
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'FROM `engage_coin`')) {
            $this->statements[] = ['sql' => $query, 'params' => $params, 'tx' => $this->inTransaction];
            $sum = 0;
            foreach ($this->ledger as $entry) {
                if ($entry['c'] === $params['c'] && (!str_contains($query, '`delta` > 0') || $entry['d'] > 0)) {
                    $sum += $entry['d'];
                }
            }
            return $sum;
        }
        return parent::fetchOne($query, $params, $types);
    }
}

$checks = 0;
$assert = static function (bool $ok, string $message) use (&$checks): void {
    check($ok, $message);
    $checks++;
};
$channel = str_repeat('a', 32);
$customer = str_repeat('b', 32);
$other = str_repeat('c', 32);
$bytes = hex2bin($customer);
$now = new \DateTimeImmutable('2026-03-01 12:00:00.000', new \DateTimeZone('UTC'));
$configFor = static function (array $values = []) use ($channel): EngageConfig {
    $values += ['club' => true, 'energy' => true, 'energyMax' => 7, 'energyRegenMinutes' => 6,
        'gamesEnergyCost' => 2, 'gamesCoinsBest' => 9, 'coinsPerEnergy' => 4,
        'games' => true, 'gamesSessionsPerHour' => 30, 'awarding' => true,
        'gamesPairsPointsBest' => 80, 'gamesPairsPointsWorst' => 20];
    $full = [];
    foreach ($values as $key => $value) {
        $full['HollywoolEngage.config.' . $key] = $value;
    }
    return new EngageConfig(new GameConfigDouble([$channel => $full]));
};
$fixture = static function (array $values = []) use ($configFor): array {
    $db = new WalletConnectionDouble();
    $config = $configFor($values);
    $coins = new CoinService($db);
    $energy = new EnergyService($config, new ProfileStore($db), $coins, $db);
    return [$db, $coins, $energy, $config];
};
[$db, $coins, $energy, $config] = $fixture();

// K1: reads never create or update a profile, including fractional minutes and caps.
$assert($energy->state($customer, $channel, $now) === ['energy' => 7, 'max' => 7, 'regenMinutes' => 6, 'minutesToNext' => 0], 'K1: untouched member is full');
$assert($db->profiles === [] && $db->ledger === [], 'K1: state never writes');
$db->profiles[$bytes] = ['energy' => 2, 'energy_updated_at' => '2026-03-01 11:45:30.000', 'energy_regen_minutes' => 6];
$state = $energy->state($customer, $channel, $now);
$assert($state === ['energy' => 4, 'max' => 7, 'regenMinutes' => 6, 'minutesToNext' => 4], 'K1: whole units and remaining partial minute');
$assert($energy->state($other, $channel, $now)['energy'] === 7, 'K1: other customer is isolated');
$assert($db->profiles[$bytes]['energy'] === 2, 'K1: regeneration read does not persist');
$assert($energy->state($customer, $channel, $now->modify('-1 hour'))['energy'] === 2, 'K1: future timestamp never grants energy');
$capDb = new WalletConnectionDouble();
$capEnergy = new EnergyService($config, new ProfileStore($capDb), new CoinService($capDb), $capDb);
$capDb->profiles[$bytes] = ['energy' => 2, 'energy_updated_at' => '2026-03-01 11:45:30.000', 'energy_regen_minutes' => 6];
$assert($capEnergy->state($customer, $channel, $now->modify('+3 hours'))['energy'] === 7, 'K1: regeneration capped');

$db->profiles[hex2bin($other)] = ['energy' => 2, 'energy_updated_at' => '2026-03-01 11:54:00.900', 'energy_regen_minutes' => 6];
$assert($energy->state($other, $channel, $now)['energy'] === 2, 'K1: partial second before interval never grants a unit');
unset($db->profiles[hex2bin($other)]);

// K2: lock, atomic debit, preserved remainder, no writes on refusal or zero cost.
$assert($energy->spend($customer, 3, $channel, $now), 'K2: affordable spend succeeds');
$assert($db->profiles[$bytes] === ['energy' => 1, 'energy_updated_at' => '2026-03-01 11:57:30.000', 'energy_regen_minutes' => 6], 'K2: spend preserves the time remainder');
$reads = array_filter($db->statements, static fn (array $s): bool => str_contains($s['sql'], 'FROM `engage_profile`') && str_contains($s['sql'], 'FOR UPDATE') && $s['tx']);
$assert($reads !== [], 'K2: spend locks profile inside transaction');
$before = $db->profiles;
$assert(!$energy->spend($customer, 3, $channel, $now->modify('+6 minutes')), 'K2: insufficient energy refuses');
$assert($db->profiles === $before, 'K2: refusal does not even persist regeneration');
$count = count($db->statements);
$assert($energy->spend($customer, 0, $channel, $now), 'K2: zero cost succeeds');
$assert($db->profiles === $before && count($db->statements) === $count, 'K2: zero cost does no I/O');
$assert($energy->spend($other, 2, $channel, $now), 'K2: first spend succeeds');
$assert($db->profiles[hex2bin($other)] === ['energy' => 5, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 6], 'K2: first spend initializes full before debit');
[$noDb, , $noRegen] = $fixture(['energyRegenMinutes' => 0]);
$noDb->profiles[$bytes] = ['energy' => 2, 'energy_updated_at' => '2026-02-01 12:00:00.000', 'energy_regen_minutes' => 0];
$assert($noRegen->state($customer, $channel, $now) === ['energy' => 2, 'max' => 7, 'regenMinutes' => 0, 'minutesToNext' => 0], 'K1: zero regeneration stays off');

// K3: actual ledger inserts and sums, not mocked balances.
$assert($coins->balance($customer) === 0, 'K3: empty balance is zero');
$assert($coins->earn($customer, 12, 'game', 'game:first', $now), 'K3: credit inserted');
$assert(!$coins->earn($customer, 99, 'game', 'game:first', $now), 'K3: duplicate ignored');
$assert($coins->balance($customer) === 12 && count($db->ledger) === 1, 'K3: duplicate never changes amount');
$assert($coins->earn($customer, -4, 'energy', 'buy:first', $now), 'K3: debit inserted');
$assert($coins->balance($customer) === 8 && $coins->balance($other) === 0, 'K3: balance sums signed deltas for this customer');
try {
    $coins->earn($customer, 0, 'game', 'game:zero', $now);
    $assert(false, 'K3: zero delta rejected');
} catch (\InvalidArgumentException) {
    $assert(count($db->ledger) === 2, 'K3: zero delta leaves no entry');
}

// K4: exchange price and outcomes come only from the server.
$db->profiles[$bytes] = ['energy' => 2, 'energy_updated_at' => '2026-03-01 11:45:00.000', 'energy_regen_minutes' => 6];
$assert($energy->buy($customer, $channel, $now) === ['ok' => true, 'energy' => 5, 'max' => 7, 'coins' => 4], 'K4: buy debits coins and adds exactly one regenerated energy');
$last = array_values($db->ledger)[2];
$assert($last['d'] === -4 && $last['r'] === 'energy' && preg_match('/^buy:[0-9a-f]{32}$/', $last['ref']) === 1, 'K4: one unique debit entry');
$assert($db->profiles[$bytes]['energy_updated_at'] === '2026-03-01 11:57:00.000', 'K4: buy preserves regeneration remainder');
$assert($energy->buy($customer, $channel, $now)['ok'] === true && count($db->ledger) === 4, 'K4: another buy uses another reference');
foreach ([['energy' => false], ['club' => false], ['coinsPerEnergy' => 0], ['energyMax' => 1], []] as $i => $settings) {
    [$refDb, $refCoins, $refEnergy] = $fixture($settings);
    $refDb->profiles[$bytes] = ['energy' => $i === 3 ? 1 : 0, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 6];
    if ($i < 4) {
        $refCoins->earn($customer, 12, 'game', 'game:seed', $now);
    }
    $before = [$refDb->profiles, $refDb->ledger];
    $reason = $i < 3 ? 'notConfigured' : ($i === 3 ? 'energyFull' : 'notEnoughCoins');
    $assert($refEnergy->buy($customer, $channel, $now) === ['ok' => false, 'reason' => $reason], 'K4: refusal ' . $reason);
    $assert([$refDb->profiles, $refDb->ledger] === $before, 'K4: refusal leaves all rows alone');
}
[$failDb, $failCoins, $failEnergy] = $fixture();
$failDb->profiles[$bytes] = ['energy' => 0, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 6];
$failCoins->earn($customer, 12, 'game', 'game:seed', $now);
$before = [$failDb->profiles, $failDb->ledger];
$failDb->failEnergyWrite = true;
try {
    $failEnergy->buy($customer, $channel, $now);
    $assert(false, 'K4: write error must propagate');
} catch (\RuntimeException) {
    $assert([$failDb->profiles, $failDb->ledger] === $before, 'K4: failed energy write rolls debit back');
}

[$missingDb, $missingCoins, $missingEnergy] = $fixture();
$assert(($missingEnergy->buy($customer, $channel, $now)['reason'] ?? '') === 'notEnoughCoins' && $missingDb->profiles === [], 'K4: refused buy never creates a profile');
$missingCoins->earn($customer, 12, 'game', 'game:seed', $now);
$assert(($missingEnergy->buy($customer, $channel, $now)['reason'] ?? '') === 'energyFull' && $missingDb->profiles === [], 'K4: untouched full profile stays absent');

// K5 and K6: real session engine shares the wallet transaction.
foreach ([['energy' => true], ['energy' => false], ['gamesEnergyCost' => 0]] as $i => $settings) {
    [$gameDb, $gameCoins, $gameEnergy, $gameConfig] = $fixture($settings);
    $games = new GameSessionService($gameConfig, new ProfileStore($gameDb), new GamePortDouble(), $gameDb, null, null, $gameEnergy, $gameCoins);
    $gameDb->profiles[$bytes] = ['energy' => 0, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 6];
    $start = $games->start($customer, $channel, 'pairs', $now);
    $assert($i === 0 ? $start === ['ok' => false, 'reason' => 'noEnergy'] && $gameDb->rows === [] : $start['ok'] && count($gameDb->rows) === 1, 'K5: energy gate case ' . $i);
    $assert($gameDb->profiles[$bytes]['energy'] === 0, 'K5: refusal or free game never mutates energy');
}
[$gameDb, $gameCoins, $gameEnergy, $gameConfig] = $fixture();
$port = new GamePortDouble();
$games = new GameSessionService($gameConfig, new ProfileStore($gameDb), $port, $gameDb, null, null, $gameEnergy, $gameCoins);
$start = $games->start($customer, $channel, 'pairs', $now);
$assert($start['ok'] && $gameDb->profiles[$bytes]['energy'] === 5, 'K5: start spends configured cost');
$gameDb->failSessionInsert = true;
$before = [$gameDb->profiles, $gameDb->rows];
try {
    $games->start($customer, $channel, 'pairs', $now);
    $assert(false, 'K5: failed insert propagates');
} catch (\RuntimeException) {
    $assert([$gameDb->profiles, $gameDb->rows] === $before, 'K5: failed session insert rolls energy back');
}
foreach ([[], ['gamesCoinsBest' => 0], ['gamesPairsPointsBest' => 0], ['gamesCoinsBest' => 9, 'gamesPairsPointsWorst' => 20]] as $i => $settings) {
    [$gameDb, $gameCoins, $gameEnergy, $gameConfig] = $fixture($settings);
    $port = new GamePortDouble();
    $games = new GameSessionService($gameConfig, new ProfileStore($gameDb), $port, $gameDb, null, null, $gameEnergy, $gameCoins);
    $token = str_repeat('d', 64);
    $hash = $gameDb->seedRow(['token_hash' => hash('sha256', $token), 'customer_id' => $bytes,
        'sales_channel_id' => hex2bin($channel)]);
    $journal = $i === 3 ? '[[0,2,100],[0,2,200],[0,2,300],[0,1,400],[2,3,500],[4,5,600],[6,7,700],[8,9,800],[10,11,900]]' : $fullJournal;
    $result = $games->finish($customer, 'pairs', $token, $journal, $channel, new \Shopware\Core\Framework\Context(), $now);
    // Case 2 pins the decoupled coins: pointsBest 0 with a completed pairs party
    // earns the full coinsBest over the shared linear scale (perfect party = best).
    $expected = [9, 0, 9, 6][$i];
    $assert($result['ok'] && $result['coins'] === $expected, 'K6: scored coins case ' . $i);
    $assert($gameDb->rows[$hash]['coins'] === $expected && $gameCoins->balance($customer) === $expected, 'K6: session and journal agree');
    $assert(count($gameDb->ledger) === ($expected > 0 ? 1 : 0), 'K6: zero never writes ledger');
    if ($expected > 0) {
        $entry = array_values($gameDb->ledger)[0] ?? [];
        $assert(($entry['r'] ?? '') === 'game' && ($entry['ref'] ?? '') === 'game:' . bin2hex($gameDb->rows[$hash]['id']), 'K6: ledger reference belongs to session');
    }
    $before = $gameDb->ledger;
    $repeat = $games->finish($customer, 'pairs', $token, $journal, $channel, new \Shopware\Core\Framework\Context(), $now);
    $assert($repeat['reason'] === 'alreadyAccepted' && $repeat['coins'] === $expected && $gameDb->ledger === $before, 'K6: replay carries saved coins without another entry');
    $inserts = array_filter($gameDb->statements, static fn (array $s): bool => str_contains($s['sql'], 'INTO `engage_coin`'));
    $assert(count($inserts) === ($expected > 0 ? 1 : 0), 'K6: replay does not even attempt a second insert');
}

[$atomicDb, $atomicCoins, $atomicEnergy, $atomicConfig] = $fixture();
$atomicGames = new GameSessionService($atomicConfig, new ProfileStore($atomicDb), new GamePortDouble(), $atomicDb, null, null, $atomicEnergy, $atomicCoins);
$atomicToken = str_repeat('e', 64);
$atomicHash = $atomicDb->seedRow(['token_hash' => hash('sha256', $atomicToken), 'customer_id' => $bytes, 'sales_channel_id' => hex2bin($channel)]);
$atomicDb->failCoinWrite = true;
try {
    $atomicGames->finish($customer, 'pairs', $atomicToken, $fullJournal, $channel, new \Shopware\Core\Framework\Context(), $now);
    $assert(false, 'K6: failed coin insert propagates');
} catch (\RuntimeException) {
    $assert($atomicDb->rows[$atomicHash]['accepted_at'] === null && $atomicDb->ledger === [], 'K6: coin write failure rolls session acceptance back');
}

// K7: controller never reads the request body; on XHR the core answers 403 to a guest before the controller runs.
$controller = new WalletController($config, $energy, new OriginGuard());
foreach ([null, new GameCustomerDouble($customer, true)] as $guest) {
    try {
        $controller->energy(new GameRequestDouble('shop.example', 'https://shop.example'), new SalesChannelContext($channel, $guest));
        $assert(false, 'K7: direct call rejects guest');
    } catch (NotFoundHttpException) {
        $assert(true, 'K7: direct call rejects guest (on XHR the core answers 403 before the controller)');
    }
}
$member = new SalesChannelContext($channel, new GameCustomerDouble($customer, false));
$before = [$db->profiles, $db->ledger];
$response = $controller->energy(new GameRequestDouble('shop.example', 'https://other.example'), $member);
$assert($response->status === 403 && [$db->profiles, $db->ledger] === $before, 'K7: foreign Origin rejects before writes');
$bodyTrap = new class extends \Symfony\Component\HttpFoundation\Request {
    public object $headers;
    public object $request;
    public function __construct() {
        $this->headers = new class { public function get(string $name): string { return 'https://shop.example'; } };
        $this->request = new class { public function get(string $key, mixed $default = null): never { throw new \LogicException('request body read'); } public function all(): never { throw new \LogicException('request body read'); } };
    }
    public function getHost(): string { return 'shop.example'; }
    public function getContent(): never { throw new \LogicException('request body read'); }
};
$coins->earn($customer, 12, 'game', 'game:controller', $now);
$db->profiles[$bytes] = ['energy' => 0, 'energy_updated_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.v'), 'energy_regen_minutes' => 6];
try {
    $response = $controller->energy($bodyTrap, $member);
    $assert($response->payload['ok'] === true, 'K7: allowed Origin and unread body reach exchange');
} catch (\LogicException) {
    $assert(false, 'K7: controller must not read price or any request body');
}
$classRoute = (new \ReflectionClass(WalletController::class))->getAttributes(\Symfony\Component\Routing\Attribute\Route::class)[0]->newInstance();
$methodRoute = (new \ReflectionMethod(WalletController::class, 'energy'))->getAttributes(\Symfony\Component\Routing\Attribute\Route::class)[0]->newInstance();
$assert($classRoute->defaults['_loginRequired'] === true && $classRoute->defaults[\Shopware\Core\PlatformRequest::ATTRIBUTE_NO_STORE] === true, 'K7: login and no-store route defaults');
$assert($methodRoute->path === '/account/club/wallet/energy' && $methodRoute->name === 'frontend.hollywool.engage.wallet.energy' && $methodRoute->methods === ['POST'], 'K7: exchange route contract');

// K8: use the real extension, dummy unrelated services are never called.
$extensionClass = new \ReflectionClass(EngageTwigExtension::class);
$extension = $extensionClass->newInstanceWithoutConstructor();
foreach (['config' => $config, 'energy' => $energy, 'coins' => $coins] as $name => $value) {
    $extensionClass->getProperty($name)->setValue($extension, $value);
}
$walletFn = null;
foreach ($extension->getFunctions() as $function) {
    if ($function->name === 'hw_engage_wallet') { $walletFn = $function->callable; }
}
$assert($walletFn !== null, 'K8: Twig function registered');
$assert($walletFn(new SalesChannelContext($channel))['enabled'] === false, 'K8: anonymous wallet disabled');
$assert($walletFn(new SalesChannelContext($channel, new GameCustomerDouble($customer, true)))['enabled'] === false, 'K8: guest checkout wallet disabled');
$wallet = $walletFn($member);
$assert($wallet['enabled'] && $wallet['coins'] === $coins->balance($customer) && $wallet['energy'] === 1 && $wallet['max'] === 7 && $wallet['exchangeCost'] === 4 && $wallet['exchangeEnabled'], 'K8: member sees wallet state');
$club = (string) file_get_contents($src . '/Resources/views/storefront/page/account/club/index.html.twig');
$gamesBlock = strpos($club, 'block engage_club_games');
$walletBlock = strpos($club, 'block engage_club_wallet');
$calendarBlock = strpos($club, 'block engage_club_calendar');
$assert($gamesBlock !== false && $walletBlock !== false && $calendarBlock !== false
    && $gamesBlock < $walletBlock && $walletBlock < $calendarBlock, 'K8: wallet between games and calendar');
foreach (['hollywool-engage-wallet.js', 'hollywool-engage-wallet.css', 'hollywool-engage-api.js'] as $asset) {
    $assert(substr_count($club, $asset) === 1, 'K8: club loads asset once ' . $asset);
}
$assert(str_contains($club, '<progress') && str_contains($club, 'wallet.exchangeEnabled'), 'K8: accessible progress and conditional exchange');

// K9: discover actual page files independently from snippet keys.
$pages = glob($src . '/Resources/views/storefront/page/account/club/games/*.html.twig') ?: [];
$assert($pages !== [], 'K9: pages inventory nonempty');
foreach ($pages as $page) {
    $type = basename($page, '.html.twig');
    $assert(str_contains((string) file_get_contents($page), 'data-text-no-energy="{{ \'hollywool.engage.game.' . $type . '.noEnergy\'|trans }}"'), 'K9: page carries noEnergy ' . $type);
    foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $locale) {
        $data = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $locale . '.json'), true);
        $assert(!empty($data['hollywool']['engage']['game'][$type]['noEnergy']), 'K9: translated noEnergy ' . $type . ' ' . $locale);
        foreach (['title', 'coins', 'energy', 'minutesToNext', 'full', 'buy', 'bought', 'notConfigured', 'notEnoughCoins', 'energyFull', 'originDenied', 'error'] as $key) {
            $assert(!empty($data['hollywool']['engage']['wallet'][$key]), 'K9: wallet translation ' . $key . ' ' . $locale);
        }
    }
}
$api = (string) file_get_contents($src . '/Resources/public/hollywool-engage-api.js');
$assert(str_contains($api, "'noEnergy'"), 'K9: shared helper knows noEnergy');

// K10: monetary boundary and script hygiene.
$coinCode = (string) file_get_contents($src . '/Service/CoinService.php');
$assert(!str_contains($coinCode, 'Award' . 'Port'), 'K10: coin service has no issuing port');
$js = (string) file_get_contents($src . '/Resources/public/hollywool-engage-wallet.js');
foreach (['innerHTML', 'localStorage', 'https://', 'http://', 'fetch('] as $needle) {
    $assert(!str_contains($js, $needle), 'K10: wallet script excludes ' . $needle);
}
$assert(str_contains($js, 'window.HwEngageApi') && str_contains($js, 'textContent'), 'K10: only shared API and text updates');
$previous = 0;
foreach (glob($src . '/Migration/*.php') ?: [] as $file) {
    preg_match('/Migration(\d+)/', basename($file), $match);
    $stamp = (int) $match[1];
    $assert($stamp > $previous && str_contains((string) file_get_contents($file), 'return ' . $stamp . ';'), 'K10: unique increasing migration');
    $previous = $stamp;
}
$assert($previous >= 1793005000 && is_file($src . '/Migration/Migration1793005000EngageWallet.php'), 'K10: migrations strictly rise past wallet migration');
$walletMigration = (string) file_get_contents($src . '/Migration/Migration1793005000EngageWallet.php');
foreach (['`engage_coin`', 'BINARY(16)', '`delta` INT NOT NULL', '(`customer_id`, `reason`, `reference`)', 'ON DELETE CASCADE', '`energy` INT NOT NULL DEFAULT 0', '`energy_updated_at` DATETIME(3) NULL', '`energy_regen_minutes` INT NOT NULL DEFAULT 0'] as $needle) {
    $assert(str_contains($walletMigration, $needle), 'K10: wallet migration contains ' . $needle);
}
$defaults = new EngageConfig(new GameConfigDouble());
$assert(!$defaults->energy($channel) && $defaults->energyMax($channel) === 10 && $defaults->energyRegenMinutes($channel) === 15 && $defaults->gamesEnergyCost($channel) === 1 && $defaults->gamesCoinsBest($channel) === 0 && $defaults->coinsPerEnergy($channel) === 20, 'config defaults preserve off switches');
foreach (['energyMax' => [1, 100], 'energyRegenMinutes' => [0, 1440], 'gamesEnergyCost' => [0, 10], 'gamesCoinsBest' => [0, 10000], 'coinsPerEnergy' => [0, 100000]] as $key => [$min, $max]) {
    $assert($configFor([$key => -1])->$key($channel) === $min && $configFor([$key => 200000])->$key($channel) === $max, 'config clamps ' . $key);
}

$runNode = static function (string $code, array $args): array {
    $proc = proc_open(array_merge(['node', '-e', $code], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!\is_resource($proc)) {
        return [1, '', 'node failed to start'];
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), trim($out), trim($err)];
};

// K11: full energy drops remainder; lowered max resets clock to now.
[$k11Db, , $k11Energy] = $fixture(['energyMax' => 10, 'energyRegenMinutes' => 15]);
$at1340 = new \DateTimeImmutable('2026-03-01 13:40:00.000', new \DateTimeZone('UTC'));
$k11Db->profiles[$bytes] = ['energy' => 10, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 15];
$assert($k11Energy->spend($customer, 1, $channel, $at1340), 'K11: spend from full energy succeeds');
$assert($k11Db->profiles[$bytes] === ['energy' => 9, 'energy_updated_at' => '2026-03-01 13:40:00.000', 'energy_regen_minutes' => 15], 'K11: full energy writes now without remainder');
$assert($k11Energy->state($customer, $channel, $at1340->modify('+5 minutes'))['energy'] === 9, 'K11: next unit does not arrive before interval');
$assert($k11Energy->state($customer, $channel, $at1340->modify('+15 minutes'))['energy'] === 10, 'K11: next unit arrives one interval after spend');
$k11Db->profiles[$bytes] = ['energy' => 9, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 15];
$assert($k11Energy->spend($customer, 1, $channel, $at1340), 'K11: spend after regenerating to max succeeds');
$assert($k11Db->profiles[$bytes] === ['energy' => 9, 'energy_updated_at' => '2026-03-01 13:40:00.000', 'energy_regen_minutes' => 15], 'K11: regenerating to max writes now');
[$lowDb, , $lowEnergy] = $fixture(['energyMax' => 5, 'energyRegenMinutes' => 15]);
$at1210 = new \DateTimeImmutable('2026-03-01 12:10:00.000', new \DateTimeZone('UTC'));
$lowDb->profiles[$bytes] = ['energy' => 10, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 15];
$assert($lowEnergy->spend($customer, 1, $channel, $at1210), 'K11: spend after lowered max succeeds');
$assert($lowDb->profiles[$bytes] === ['energy' => 4, 'energy_updated_at' => '2026-03-01 12:10:00.000', 'energy_regen_minutes' => 15], 'K11: lowered max writes now');
[$buyMaxDb, $buyMaxCoins, $buyMaxEnergy] = $fixture(['energyMax' => 5, 'energyRegenMinutes' => 15]);
$buyMaxDb->profiles[$bytes] = ['energy' => 4, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 15];
$buyMaxCoins->earn($customer, 12, 'game', 'game:k11', $at1210);
$assert(($buyMaxEnergy->buy($customer, $channel, $at1210)['energy'] ?? 0) === 5, 'K11: buy reaches max');
$assert($buyMaxDb->profiles[$bytes] === ['energy' => 5, 'energy_updated_at' => '2026-03-01 12:10:00.000', 'energy_regen_minutes' => 15], 'K11: buy reaching max writes now');

// K12 (updated in K22): moment earlier than stored timestamp grants no units, counts full wait and keeps stored clock.
[$k12Db, , $k12Energy] = $fixture(['energyMax' => 10, 'energyRegenMinutes' => 15]);
$k12Db->profiles[$bytes] = ['energy' => 4, 'energy_updated_at' => '2026-03-01 13:00:00.000', 'energy_regen_minutes' => 15];
$k12State = $k12Energy->state($customer, $channel, $now);
$assert($k12State === ['energy' => 4, 'max' => 10, 'regenMinutes' => 15, 'minutesToNext' => 75], 'K12: earlier moment has no units and 75 minutesToNext');
$assert($k12Energy->spend($customer, 1, $channel, $now), 'K12: spend at earlier moment succeeds');
$assert($k12Db->profiles[$bytes] === ['energy' => 3, 'energy_updated_at' => '2026-03-01 13:00:00.000', 'energy_regen_minutes' => 15], 'K22: spend at earlier moment keeps stored timestamp');

// K13: regen interval 0 writes now and interval 0 on spend, so turning regen on grants no backdated units.
$k13Db = new WalletConnectionDouble();
$k13Coins = new CoinService($k13Db);
$k13Profiles = new ProfileStore($k13Db);
$k13Off = new EnergyService($configFor(['energyMax' => 10, 'energyRegenMinutes' => 0]), $k13Profiles, $k13Coins, $k13Db);
$k13Db->profiles[$bytes] = ['energy' => 5, 'energy_updated_at' => '2026-03-01 10:00:00.000', 'energy_regen_minutes' => 15];
$assert($k13Off->spend($customer, 1, $channel, $now), 'K13: spend with regen off succeeds');
$assert($k13Db->profiles[$bytes] === ['energy' => 4, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 0], 'K13: regen off writes now');
$k13On = new EnergyService($configFor(['energyMax' => 10, 'energyRegenMinutes' => 15]), $k13Profiles, $k13Coins, $k13Db);
$assert($k13On->state($customer, $channel, $now)['energy'] === 4, 'K13: turning regen on grants no units for past two hours');
$assert($k13On->state($customer, $channel, $now->modify('+15 minutes'))['energy'] === 5, 'K13: next unit arrives after interval');

// K14: the pairs page shows the shared API's translated noEnergy refusal.
$k14Code = <<<'JS'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const result = { textContent: '' };
let clickPlay;
const attrs = {
    'data-start': '/start', 'data-finish': '/finish',
    'data-text-no-energy': 'Need more energy', 'data-text-error': 'Generic error'
};
const nodes = {
    '[data-pairs-result]': result,
    '[data-pairs-reward]': {},
    '[data-pairs-title]': { textContent: 'Find the pair' },
    '[data-pairs-portrait]': { getAttribute: () => '/portrait.webp' },
    '[data-pairs-level]': { querySelector: () => ({ value: '1' }), addEventListener() {} },
    '[data-pairs-again]': { textContent: 'Play again', addEventListener() {} },
    '[data-pairs-play]': { addEventListener: (type, handler) => { clickPlay = handler; } }
};
const root = { getAttribute: k => attrs[k] ?? null, querySelector: k => nodes[k] ?? null };
const win = {
    PIXI: {}, HwPairs: {}, HwPairsArt: {},
    HwGameShell: {
        createAudioManager: () => ({ unlock() {} }),
        createStageHost: () => ({ app: { stage: {}, ticker: {} }, async init() {}, destroy() {} })
    },
    fetch: () => Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, reason: 'noEnergy' }) })
};
const ctx = vm.createContext({ window: win, document: { querySelector: () => root }, URLSearchParams });
for (const script of process.argv.slice(1)) {
    vm.runInContext(fs.readFileSync(script, 'utf8'), ctx);
}
clickPlay();
setImmediate(() => {
    assert.equal(result.textContent, 'Need more energy');
    console.log('OK K14');
});
JS;
[$k14Rc, $k14Out, $k14Err] = $runNode($k14Code, [
    $src . '/Resources/public/hollywool-engage-api.js',
    $src . '/Resources/public/hollywool-engage-pairs.js',
]);
$assert($k14Rc === 0 && $k14Out === 'OK K14', 'K14: pairs noEnergy shows data-text-no-energy: ' . $k14Err);

// K15: wallet script keeps button disabled on network drop, HTTP 503 and non-JSON; unlocks on known refusal.
$k15Code = <<<'JS'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
async function scenario(fetchImpl) {
    const nodes = {};
    for (const n of ['buy', 'coins', 'energy', 'progress', 'next', 'result']) {
        nodes['[data-wallet-' + n + ']'] = { textContent: '', disabled: false, value: 0, max: 0 };
    }
    const button = nodes['[data-wallet-buy]'];
    button.addEventListener = (_, fn) => { button.click = fn; };
    const attrs = {
        'data-energy': '/wallet/energy',
        'data-text-not-enough-coins': 'Not enough coins',
        'data-text-unknown-result': 'Unknown exchange result',
        'data-text-error': 'Generic error'
    };
    const root = { getAttribute: k => attrs[k] ?? null, querySelector: k => nodes[k] ?? null };
    let calls = 0;
    const win = {
        fetch: (...args) => { calls++; return fetchImpl(...args); }
    };
    const ctx = vm.createContext({
        window: win,
        document: { querySelectorAll: () => [root] },
        URLSearchParams
    });
    vm.runInContext(fs.readFileSync(process.argv[1], 'utf8'), ctx);
    vm.runInContext(fs.readFileSync(process.argv[2], 'utf8'), ctx);
    button.click();
    await new Promise(r => setImmediate(r));
    await new Promise(r => setImmediate(r));
    return { disabled: button.disabled, text: nodes['[data-wallet-result]'].textContent, calls };
}
(async () => {
    const net = await scenario(() => Promise.reject(new Error('offline')));
    assert.equal(net.disabled, true);
    assert.equal(net.text, 'Unknown exchange result');
    assert.equal(net.calls, 1);

    const s503 = await scenario(() => Promise.resolve({ status: 503, json: () => Promise.resolve({ ok: false, reason: 'notEnoughCoins' }) }));
    assert.equal(s503.disabled, true);
    assert.equal(s503.text, 'Unknown exchange result');

    const badJson = await scenario(() => Promise.resolve({ status: 200, json: () => Promise.reject(new Error('bad')) }));
    assert.equal(badJson.disabled, true);
    assert.equal(badJson.text, 'Unknown exchange result');

    const refused = await scenario(() => Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, reason: 'notEnoughCoins' }) }));
    assert.equal(refused.disabled, false);
    assert.equal(refused.text, 'Not enough coins');

    console.log('OK K15');
})().catch(e => { console.error(e); process.exitCode = 1; });
JS;
[$k15Rc, $k15Out, $k15Err] = $runNode($k15Code, [
    $src . '/Resources/public/hollywool-engage-api.js',
    $src . '/Resources/public/hollywool-engage-wallet.js',
]);
$assert($k15Rc === 0 && $k15Out === 'OK K15', 'K15: wallet unknown outcome keeps button disabled: ' . $k15Err);

// K16: session TTL covers showMs, durationMs and their sum with minSeconds + 1.
[$k16Db, $k16Coins, $k16Energy, $k16Cfg] = $fixture([
    'energy' => false,
    'gamesSessionTtlSeconds' => 5,
    'gamesPairsMinSeconds' => 5,
]);
$k16Games = new GameSessionService($k16Cfg, new ProfileStore($k16Db), new GamePortDouble(), $k16Db, null, null, $k16Energy, $k16Coins);
$k16Show = $k16Games->start($customer, $channel, 'pairs', $now);
$assert($k16Show['ok'] === true && ($k16Show['expiresInSeconds'] ?? 0) === 10, 'K16: showMs 3250 and minSeconds 5 give ttl 10');
$k16Row = $k16Db->rows[hash('sha256', (string) $k16Show['token'])];
$assert($k16Row['expires_at'] === '2026-03-01 12:00:10.000', 'K16: stored expires_at matches showMs ttl');

$makeTimedRule = static fn (string $type, array $deal, int $minSec): GameRules => new class($type, $deal, $minSec) implements GameRules {
    public function __construct(private readonly string $type, private readonly array $deal, private readonly int $minSec) {}
    public function type(): string { return $this->type; }
    public function page(): ?string { return null; }
    public function defaults(): array { return []; }
    public function numbers(EngageConfig $config, ?string $salesChannelId): array { return ['minSeconds' => $this->minSec, 'pointsBest' => 10]; }
    public function deal(array $numbers, \Closure $random): array { return $this->deal; }
    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult { return new GameResult(0, 0, []); }
};
$k16Registry = new GameRulesRegistry([
    new PairsGame(),
    $makeTimedRule('timed', ['durationMs' => 30000], 5),
    $makeTimedRule('timed_ceil', ['durationMs' => 30001], 5),
    $makeTimedRule('both', ['durationMs' => 20000, 'showMs' => 3250], 5),
]);
[$k16dDb, $k16dCoins, $k16dEnergy, $k16dCfg] = $fixture(['energy' => false, 'gamesSessionTtlSeconds' => 10]);
$k16dGames = new GameSessionService($k16dCfg, new ProfileStore($k16dDb), new GamePortDouble(), $k16dDb, $k16Registry, null, $k16dEnergy, $k16dCoins);
$assert(($k16dGames->start($customer, $channel, 'timed', $now)['expiresInSeconds'] ?? 0) === 36, 'K16: durationMs 30000 with minSeconds 5 gives ttl 36');
$assert(($k16dGames->start($customer, $channel, 'timed_ceil', $now)['expiresInSeconds'] ?? 0) === 37, 'K16: durationMs 30001 rounds up to ttl 37');
$assert(($k16dGames->start($customer, $channel, 'both', $now)['expiresInSeconds'] ?? 0) === 30, 'K16: durationMs plus showMs gives ttl 30');

// K17: unknown game type answers 404 before Origin on start and finish, touching no rows or energy.
[$k17Db, $k17Coins, $k17Energy, $k17Cfg] = $fixture();
$k17Db->profiles[$bytes] = ['energy' => 5, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 6];
$k17Rules = new GameRulesRegistry([new PairsGame()]);
$k17Service = new GameSessionService($k17Cfg, new ProfileStore($k17Db), new GamePortDouble(), $k17Db, $k17Rules, null, $k17Energy, $k17Coins);
$k17Controller = new GameController($k17Cfg, $k17Service, new OriginGuard(), $k17Rules);
$k17Ctx = new GameChannelContextDouble($channel, new GameCustomerDouble($customer, false));
$k17Before = [$k17Db->profiles, $k17Db->rows, $k17Db->ledger];
foreach (['https://evil.example', 'https://shop.example'] as $k17Origin) {
    $k17Start404 = false;
    try {
        $k17Controller->start(new GameRequestDouble('shop.example', $k17Origin), $k17Ctx, 'unknown_game');
    } catch (\Throwable $e) {
        $k17Start404 = $e instanceof NotFoundHttpException;
    }
    $assert($k17Start404, 'K17: unknown game start answers 404 for ' . $k17Origin);
    $k17Finish404 = false;
    try {
        $k17Controller->finish(new GameRequestDouble('shop.example', $k17Origin, ['token' => str_repeat('a', 64), 'moves' => '[]']), $k17Ctx, 'unknown_game');
    } catch (\Throwable $e) {
        $k17Finish404 = $e instanceof NotFoundHttpException;
    }
    $assert($k17Finish404, 'K17: unknown game finish answers 404 for ' . $k17Origin);
}
$assert([$k17Db->profiles, $k17Db->rows, $k17Db->ledger] === $k17Before, 'K17: unknown game touches no rows or energy');

// K18: api reasonText handles origin, Twig extension implements interface, services.xml carries twig.extension tag, snippets carry unknownResult.
$k18Code = <<<'JS'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const win = {};
vm.runInNewContext(fs.readFileSync(process.argv[1], 'utf8'), { window: win, URLSearchParams });
const api = win.HwEngageApi;
const mk = attrs => ({ getAttribute: k => Object.prototype.hasOwnProperty.call(attrs, k) ? attrs[k] : null });
assert.equal(api.reasonText(mk({ 'data-text-origin-denied': 'Denied', 'data-text-origin': 'Fallback', 'data-text-error': 'Err' }), { ok: false, reason: 'origin' }), 'Denied');
assert.equal(api.reasonText(mk({ 'data-text-origin-denied': '', 'data-text-origin': 'Fallback', 'data-text-error': 'Err' }), { ok: false, reason: 'origin' }), 'Fallback');
assert.equal(api.reasonText(mk({ 'data-text-origin': 'Fallback', 'data-text-error': 'Err' }), { ok: false, reason: 'origin' }), 'Fallback');
assert.equal(api.reasonText(mk({ 'data-text-error': 'Err' }), { ok: false, reason: 'origin' }), 'Err');
console.log('OK K18');
JS;
[$k18Rc, $k18Out, $k18Err] = $runNode($k18Code, [$src . '/Resources/public/hollywool-engage-api.js']);
$assert($k18Rc === 0 && $k18Out === 'OK K18', 'K18: api reasonText resolves origin reason: ' . $k18Err);
$extRef = new \ReflectionClass(EngageTwigExtension::class);
$assert($extRef->isSubclassOf(\Twig\Extension\AbstractExtension::class) && $extRef->implementsInterface(\Twig\Extension\ExtensionInterface::class), 'K18: EngageTwigExtension extends AbstractExtension and implements ExtensionInterface');
$servicesXml = (string) file_get_contents($src . '/Resources/config/services.xml');
$assert(substr_count($servicesXml, '<tag name="twig.extension"/>') === 2, 'K18: services.xml carries both twig.extension tags');
$assert(preg_match('/<service id="Hollywool\\\\Engage\\\\Storefront\\\\Twig\\\\EngageTwigExtension">\s*<tag name="twig\.extension"\/>\s*<\/service>/', $servicesXml) === 1, 'K18: EngageTwigExtension service carries twig.extension tag');
foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $k18Locale) {
    $k18Data = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $k18Locale . '.json'), true);
    $assert(is_string($k18Data['hollywool']['engage']['wallet']['unknownResult'] ?? null) && trim((string) $k18Data['hollywool']['engage']['wallet']['unknownResult']) !== '', 'K18: wallet unknownResult exists in ' . $k18Locale);
}
$assert(str_contains($club, 'unknownResult') && str_contains($club, 'unknown-result'), 'K18: club wallet template exposes data-text-unknown-result');

// K19: spend at 12:00 with interval 0, interval becomes 15 at 12:30; state() anchors once at 12:30 and grants +1 at 12:45.
$k19Db = new WalletConnectionDouble();
$k19Coins = new CoinService($k19Db);
$k19Profiles = new ProfileStore($k19Db);
$k19Off = new EnergyService($configFor(['energyMax' => 10, 'energyRegenMinutes' => 0]), $k19Profiles, $k19Coins, $k19Db);
$assert($k19Off->spend($customer, 4, $channel, $now), 'K19: spend at 12:00 with interval 0 succeeds');
$assert($k19Db->profiles[$bytes] === ['energy' => 6, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 0], 'K19: spend saves interval 0');
$k19On = new EnergyService($configFor(['energyMax' => 10, 'energyRegenMinutes' => 15]), $k19Profiles, $k19Coins, $k19Db);
$at1230 = new \DateTimeImmutable('2026-03-01 12:30:00.000', new \DateTimeZone('UTC'));
$at1245 = new \DateTimeImmutable('2026-03-01 12:45:00.000', new \DateTimeZone('UTC'));
$k19UpdatesBefore = count(array_filter($k19Db->statements, static fn (array $s): bool => str_starts_with($s['sql'], 'UPDATE `engage_profile`')));
$k19At1230 = $k19On->state($customer, $channel, $at1230);
$assert($k19At1230 === ['energy' => 6, 'max' => 10, 'regenMinutes' => 15, 'minutesToNext' => 15], 'K19: state at 12:30 keeps energy 6 and minutesToNext 15');
$assert($k19Db->profiles[$bytes] === ['energy' => 6, 'energy_updated_at' => '2026-03-01 12:30:00.000', 'energy_regen_minutes' => 15], 'K19: state at 12:30 anchors clock to 12:30 and interval 15');
$k19UpdatesAfterFirst = count(array_filter($k19Db->statements, static fn (array $s): bool => str_starts_with($s['sql'], 'UPDATE `engage_profile`')));
$assert($k19UpdatesAfterFirst === $k19UpdatesBefore + 1, 'K19: turning regen on writes once');
$k19At1245 = $k19On->state($customer, $channel, $at1245);
$assert($k19At1245 === ['energy' => 7, 'max' => 10, 'regenMinutes' => 15, 'minutesToNext' => 15], 'K19: state at 12:45 grants one unit');
$k19UpdatesAfterSecond = count(array_filter($k19Db->statements, static fn (array $s): bool => str_starts_with($s['sql'], 'UPDATE `engage_profile`')));
$assert($k19UpdatesAfterSecond === $k19UpdatesAfterFirst, 'K19: subsequent state read does not write');

// K20: stored interval 15, current interval 30; 60 elapsed minutes grant two units.
[$k20Db, , $k20Energy] = $fixture(['energyMax' => 10, 'energyRegenMinutes' => 30]);
$k20Db->profiles[$bytes] = ['energy' => 3, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 15];
$k20State = $k20Energy->state($customer, $channel, $now->modify('+60 minutes'));
$assert($k20State === ['energy' => 5, 'max' => 10, 'regenMinutes' => 30, 'minutesToNext' => 30], 'K20: positive stored interval uses current interval 30 for 60 minutes');

// K21: stored clock 12:00:01, spend at 12:00:00 with interval 15 keeps 12:00:01; no unit at 12:15:00, one unit at 12:15:01.
[$k21Db, $k21Coins, $k21Energy] = $fixture(['energyMax' => 10, 'energyRegenMinutes' => 15]);
$k21Db->profiles[$bytes] = ['energy' => 5, 'energy_updated_at' => '2026-03-01 12:00:01.000', 'energy_regen_minutes' => 15];
$assert($k21Energy->spend($customer, 1, $channel, $now), 'K21: spend at 12:00:00 succeeds');
$assert($k21Db->profiles[$bytes] === ['energy' => 4, 'energy_updated_at' => '2026-03-01 12:00:01.000', 'energy_regen_minutes' => 15], 'K21: spend at 12:00:00 keeps stored clock 12:00:01');
$at121500 = new \DateTimeImmutable('2026-03-01 12:15:00.000', new \DateTimeZone('UTC'));
$at121501 = new \DateTimeImmutable('2026-03-01 12:15:01.000', new \DateTimeZone('UTC'));
$assert($k21Energy->state($customer, $channel, $at121500)['energy'] === 4, 'K21: no unit yet at 12:15:00');
$assert($k21Energy->state($customer, $channel, $at121501)['energy'] === 5, 'K21: unit arrives at 12:15:01');
$k21Coins->earn($customer, 12, 'game', 'game:k21', $now);
$assert($k21Energy->buy($customer, $channel, $now)['ok'] === true, 'K21: buy at 12:00:00 succeeds');
$assert($k21Db->profiles[$bytes] === ['energy' => 5, 'energy_updated_at' => '2026-03-01 12:00:01.000', 'energy_regen_minutes' => 15], 'K21: buy at 12:00:00 keeps stored clock 12:00:01');

// K23: exchange route attributes carry POST, _loginRequired and XmlHttpRequest => true.
$k23Class = (new \ReflectionClass(WalletController::class))->getAttributes(\Symfony\Component\Routing\Attribute\Route::class)[0]->newInstance();
$k23Method = (new \ReflectionMethod(WalletController::class, 'energy'))->getAttributes(\Symfony\Component\Routing\Attribute\Route::class)[0]->newInstance();
$k23Defaults = array_replace($k23Class->defaults, $k23Method->defaults);
$assert($k23Method->path === '/account/club/wallet/energy' && $k23Method->methods === ['POST'], 'K23: exchange route method is POST');
$assert(($k23Defaults['_loginRequired'] ?? null) === true, 'K23: exchange route requires login');
$assert(($k23Defaults['XmlHttpRequest'] ?? null) === true, 'K23: exchange route allows XmlHttpRequest');

// K24: max 5, energy 5, mark 12:00:01, spend(1) at 12:00:00 keeps 12:00:01; state() at 12:15:00 gives 4, at 12:15:01 gives 5.
[$k24Db, , $k24Energy] = $fixture(['energyMax' => 5, 'energyRegenMinutes' => 15]);
$k24Db->profiles[$bytes] = ['energy' => 5, 'energy_updated_at' => '2026-03-01 12:00:01.000', 'energy_regen_minutes' => 15];
$assert($k24Energy->spend($customer, 1, $channel, $now), 'K24: spend at 12:00:00 from full energy succeeds');
$assert($k24Db->profiles[$bytes] === ['energy' => 4, 'energy_updated_at' => '2026-03-01 12:00:01.000', 'energy_regen_minutes' => 15], 'K24: spend from full energy keeps stored clock 12:00:01');
$assert($k24Energy->state($customer, $channel, $at121500)['energy'] === 4, 'K24: state at 12:15:00 gives 4');
$assert($k24Energy->state($customer, $channel, $at121501)['energy'] === 5, 'K24: state at 12:15:01 gives 5');

// K25: stored interval 0, energy at max 5, mark 12:00:01, state() at 12:00:00 keeps 12:00:01 and minutesToNext 0.
[$k25Db, , $k25Energy] = $fixture(['energyMax' => 5, 'energyRegenMinutes' => 15]);
$k25Db->profiles[$bytes] = ['energy' => 5, 'energy_updated_at' => '2026-03-01 12:00:01.000', 'energy_regen_minutes' => 0];
$k25State = $k25Energy->state($customer, $channel, $now);
$assert($k25State === ['energy' => 5, 'max' => 5, 'regenMinutes' => 15, 'minutesToNext' => 0], 'K25: state at 12:00:00 at max returns energy 5 and minutesToNext 0');
$assert($k25Db->profiles[$bytes] === ['energy' => 5, 'energy_updated_at' => '2026-03-01 12:00:01.000', 'energy_regen_minutes' => 15], 'K25: turning regen on at full energy keeps stored clock 12:00:01');

// K26: race on anchor write; a concurrent spend with interval 0 at 12:00:01 is not overwritten by state() from 12:00:00.
$k26Db = new WalletConnectionDouble();
$k26Coins = new CoinService($k26Db);
$k26Profiles = new ProfileStore($k26Db);
$k26Off = new EnergyService($configFor(['energyMax' => 5, 'energyRegenMinutes' => 0]), $k26Profiles, $k26Coins, $k26Db);
$k26On = new EnergyService($configFor(['energyMax' => 5, 'energyRegenMinutes' => 15]), $k26Profiles, $k26Coins, $k26Db);
$k26Db->profiles[$bytes] = ['energy' => 5, 'energy_updated_at' => '2026-03-01 11:00:00.000', 'energy_regen_minutes' => 0];
$at120001 = new \DateTimeImmutable('2026-03-01 12:00:01.000', new \DateTimeZone('UTC'));
$k26Db->afterProfileRead = static function () use ($k26Off, $customer, $channel, $at120001): void {
    $k26Off->spend($customer, 1, $channel, $at120001);
};
$k26On->state($customer, $channel, $now);
$assert($k26Db->profiles[$bytes] === ['energy' => 4, 'energy_updated_at' => '2026-03-01 12:00:01.000', 'energy_regen_minutes' => 0], 'K26: anchor write does not overwrite concurrent mark 12:00:01 and interval 0');
$k26On->state($customer, $channel, $at120001);
$assert($k26Db->profiles[$bytes] === ['energy' => 4, 'energy_updated_at' => '2026-03-01 12:00:01.000', 'energy_regen_minutes' => 15], 'K26: subsequent state at 12:00:01 anchors interval 15 at 12:00:01');
$assert($k26On->state($customer, $channel, $at121500)['energy'] === 4, 'K26: state at 12:15:00 stays at 4');
$assert($k26On->state($customer, $channel, $at121501)['energy'] === 5, 'K26: state at 12:15:01 grows to 5');

// K27: club on with energy flag off (and club off) answers 404 before Origin and service.
foreach ([['club' => true, 'energy' => false, 'label' => 'energy'], ['club' => false, 'energy' => true, 'label' => 'club']] as $k27Case) {
    [$k27Db, $k27Coins, $k27Energy, $k27Cfg] = $fixture(['club' => $k27Case['club'], 'energy' => $k27Case['energy']]);
    $k27Coins->earn($customer, 12, 'game', 'game:k27', $now);
    $k27Db->profiles[$bytes] = ['energy' => 0, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 6];
    $k27Before = [$k27Db->profiles, $k27Db->ledger];
    $k27Ctrl = new WalletController($k27Cfg, $k27Energy, new OriginGuard());
    foreach (['https://shop.example', 'https://other.example'] as $k27Origin) {
        $k27Got404 = false;
        try {
            $k27Ctrl->energy(new GameRequestDouble('shop.example', $k27Origin), $member);
        } catch (NotFoundHttpException) {
            $k27Got404 = true;
        }
        $assert($k27Got404, 'K27: ' . $k27Case['label'] . ' flag off answers 404 for ' . $k27Origin);
    }
    $assert([$k27Db->profiles, $k27Db->ledger] === $k27Before, 'K27: ' . $k27Case['label'] . ' flag off touches no wallet rows');
}

// K28: state() persists reached max energy and clock so raising max later does not grant backdated units.
$k28Db = new WalletConnectionDouble();
$k28Coins = new CoinService($k28Db);
$k28Profiles = new ProfileStore($k28Db);
$k28At11 = new \DateTimeImmutable('2026-03-01 11:00:00.000', new \DateTimeZone('UTC'));
$k28At12 = new \DateTimeImmutable('2026-03-01 12:00:00.000', new \DateTimeZone('UTC'));
$k28At1201 = new \DateTimeImmutable('2026-03-01 12:01:00.000', new \DateTimeZone('UTC'));
$k28Db->profiles[$bytes] = ['energy' => 4, 'energy_updated_at' => '2026-03-01 11:00:00.000', 'energy_regen_minutes' => 10];
$k28LowMax = new EnergyService($configFor(['energyMax' => 5, 'energyRegenMinutes' => 10]), $k28Profiles, $k28Coins, $k28Db);
$k28State12 = $k28LowMax->state($customer, $channel, $k28At12);
$assert($k28State12['energy'] === 5 && $k28Db->profiles[$bytes] === ['energy' => 5, 'energy_updated_at' => '2026-03-01 12:00:00.000', 'energy_regen_minutes' => 10],
    'K28: state() reaching max 5 at 12:00 persists energy 5 and stamp 12:00');
$k28HighMax = new EnergyService($configFor(['energyMax' => 10, 'energyRegenMinutes' => 10]), $k28Profiles, $k28Coins, $k28Db);
$assert($k28HighMax->state($customer, $channel, $k28At1201)['energy'] === 5,
    'K28: raising max to 10 at 12:01 keeps energy at 5 without re-counting 11:00..12:00');
$k28RaceDb = new WalletConnectionDouble();
$k28RaceDb->profiles[$bytes] = ['energy' => 4, 'energy_updated_at' => '2026-03-01 11:00:00.000', 'energy_regen_minutes' => 10];
$k28RaceEnergy = new EnergyService($configFor(['energyMax' => 5, 'energyRegenMinutes' => 10]), new ProfileStore($k28RaceDb), new CoinService($k28RaceDb), $k28RaceDb);
$k28RaceDb->afterProfileRead = static function () use ($k28RaceDb, $bytes): void {
    $k28RaceDb->profiles[$bytes] = ['energy' => 2, 'energy_updated_at' => '2026-03-01 11:59:00.000', 'energy_regen_minutes' => 10];
};
$k28RaceEnergy->state($customer, $channel, $k28At12);
$assert($k28RaceDb->profiles[$bytes] === ['energy' => 2, 'energy_updated_at' => '2026-03-01 11:59:00.000', 'energy_regen_minutes' => 10],
    'K28: conditional UPDATE does not overwrite a concurrently modified profile row');

// K30: state() conditional UPDATE also checks energy so a concurrent spend at the same timestamp/interval is not overwritten.
$k30Db = new WalletConnectionDouble();
$k30At1150 = new \DateTimeImmutable('2026-03-01 11:50:00.000', new \DateTimeZone('UTC'));
$k30At115959999 = new \DateTimeImmutable('2026-03-01 11:59:59.999', new \DateTimeZone('UTC'));
$k30At1200 = new \DateTimeImmutable('2026-03-01 12:00:00.000', new \DateTimeZone('UTC'));
$k30Db->profiles[$bytes] = ['energy' => 4, 'energy_updated_at' => '2026-03-01 11:50:00.000', 'energy_regen_minutes' => 10];
$k30Energy = new EnergyService($configFor(['energyMax' => 5, 'energyRegenMinutes' => 10]), new ProfileStore($k30Db), new CoinService($k30Db), $k30Db);
$k30Db->afterProfileRead = static function () use ($k30Energy, $customer, $channel, $k30At115959999): void {
    $k30Energy->spend($customer, 2, $channel, $k30At115959999);
};
$k30Energy->state($customer, $channel, $k30At1200);
$assert($k30Db->profiles[$bytes] === ['energy' => 2, 'energy_updated_at' => '2026-03-01 11:50:00.000', 'energy_regen_minutes' => 10],
    'K30: conditional UPDATE preserves concurrent spend(2) with unchanged timestamp and interval');

// M8-mig: migrations remain idempotent when columns already exist after partial DDL.
require_once $src . '/Migration/Migration1793005000EngageWallet.php';
require_once $src . '/Migration/Migration1793006000EngageRating.php';
require_once $src . '/Migration/Migration1793007000EngageStreakChallenge.php';
$migConn = new class extends \Doctrine\DBAL\Connection {
    /** @var list<string> */
    public array $ddl = [];
    /** @var array<string, bool> */
    public array $existingColumns = [];
    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        $this->ddl[] = $sql;
        if (preg_match('/ADD COLUMN `([^`]+)`/', $sql, $m) === 1) {
            if ($this->existingColumns[$m[1]] ?? false) {
                throw new \RuntimeException('Duplicate column name ' . $m[1]);
            }
            $this->existingColumns[$m[1]] = true;
        }
        return 1;
    }
    public function fetchOne(string $sql, array $params = [], array $types = []): mixed
    {
        $col = (string) ($params[1] ?? '');
        return ($this->existingColumns[$col] ?? false) ? 1 : false;
    }
};
$migConn->existingColumns = ['energy' => true, 'energy_updated_at' => true, 'energy_regen_minutes' => true, 'coins' => true];
$migErr = '';
try {
    (new \Hollywool\Engage\Migration\Migration1793004000EngageGameSession())->update($migConn);
    (new \Hollywool\Engage\Migration\Migration1793005000EngageWallet())->update($migConn);
    (new \Hollywool\Engage\Migration\Migration1793006000EngageRating())->update($migConn);
    (new \Hollywool\Engage\Migration\Migration1793007000EngageStreakChallenge())->update($migConn);
} catch (\Throwable $e) {
    $migErr = $e->getMessage();
}
$alterCalls = array_filter($migConn->ddl, static fn (string $sql): bool => str_contains($sql, 'ALTER TABLE'));
$assert($migErr === '' && $alterCalls === [], 'M8-mig: migrations skip ALTER TABLE when columns already exist');

report($checks);
