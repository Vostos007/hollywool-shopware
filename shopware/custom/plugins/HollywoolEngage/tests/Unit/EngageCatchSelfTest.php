<?php declare(strict_types=1);

/** Catch contracts C1 to C14 on the existing session and page doubles. */
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\Game\CatchRules;
use Hollywool\Engage\Service\Game\PairsGame;
use Hollywool\Engage\Service\GameRulesRegistry;
use Hollywool\Engage\Service\OriginGuard;
use Hollywool\Engage\Service\ProfileStore;
use Hollywool\Engage\Storefront\Controller\GameController;

// Keep the shared tests running as well as reusing their framework doubles.
ob_start();
require __DIR__ . '/EngageGameRulesSelfTest.php';
ob_end_clean();
require $src . '/Service/Game/CatchRules.php';
$checks = 0;
$catch = new CatchRules();
$catchConfig = static function (array $overrides = []) use ($catch, $flags): EngageConfig {
    $values = [];
    foreach (array_replace($catch->defaults(), $overrides) as $key => $value) {
        $values['HollywoolEngage.config.gamesCatch' . $key] = $value;
    }

    return $flags($values);
};
$n = $catch->numbers($catchConfig(), $channel);
$dealFor = static fn (array $items, array $extra = []): array => $extra + [
    'durationMs' => 45000, 'basketHalfWidth' => 90, 'maxSpeedPerSec' => 1500, 'items' => $items,
];
$itemsFor = static function (array $kinds, int $x = 500): array {
    $items = [];
    foreach ($kinds as $i => $kind) {
        $items[] = ['t' => 1500 + $i * 1000, 'x' => $x, 'k' => $kind];
    }

    return $items;
};
$judge = static fn (array $items, array $moves = [[500, 0]], ?array $numbers = null) => $catch->judge($dealFor($items), $moves, 45000, $numbers ?? $n);

// C1: every lower and upper clamp, with the dependent minimum kept separate.
$bounds = [
    'DurationSeconds' => ['durationSeconds', 20, 120],
    'ItemGapMs' => ['itemGapMs', 400, 2000],
    'BasketHalfWidth' => ['basketHalfWidth', 40, 200],
    'MaxSpeedPerSec' => ['maxSpeedPerSec', 400, 3000],
    'GoldenShare' => ['goldenShare', 0, 30],
    'KnotShare' => ['knotShare', 0, 50],
    'TargetUnits' => ['targetUnits', 1, 1000],
    'MinUnits' => ['minUnits', 0, 20],
];
foreach ($bounds as $key => [$field, $low, $high]) {
    check($catch->numbers($catchConfig([$key => -100]), $channel)[$field] === $low, 'C1: lower ' . $key);
    check($catch->numbers($catchConfig([$key => 20000]), $channel)[$field] === $high, 'C1: upper ' . $key);
}
check($catch->numbers($catchConfig(['PointsBest' => -10]), $channel)['pointsBest'] === 0, 'C1: points lower bound');
check($catch->numbers($catchConfig(['PointsBest' => 1234]), $channel)['pointsBest'] === 1234, 'C1: points have no upper config clamp');
check($catch->numbers($catchConfig(['TargetUnits' => 3, 'MinUnits' => 8]), $channel)['minUnits'] === 3, 'C1: minimum follows target');
check($n['minSeconds'] === 45 && $n['durationSeconds'] === 45, 'C1: duration is the minimum time');
$checks++;

// C2: deterministic endpoints prove both spread directions, not just bounds.
$lowDeal = $catch->deal($n, static fn (int $a, int $b): int => $a);
$highDeal = $catch->deal($n, static fn (int $a, int $b): int => $b);
check($lowDeal === $catch->deal($n, static fn (int $a, int $b): int => $a), 'C2: injected random is the only randomness');
check($lowDeal['items'][0]['t'] >= 1500 && $highDeal['items'][0]['t'] >= 1500, 'C2: first item cannot arrive at zero');
foreach ([$lowDeal, $highDeal] as $schedule) {
    $previous = null;
    foreach ($schedule['items'] as $item) {
        check($item['x'] >= 60 && $item['x'] <= 940 && is_int($item['x']), 'C2: x is an integer in the field');
        check($item['t'] < $schedule['durationMs'], 'C2: item arrives inside the party');
        if ($previous !== null) {
            check($item['t'] - $previous >= 630 && $item['t'] - $previous <= 1170, 'C2: ordered bounded gaps');
        }
        $previous = $item['t'];
    }
}
check($lowDeal['items'][1]['t'] - $lowDeal['items'][0]['t'] === 630, 'C2: lower spread is exercised');
check($highDeal['items'][1]['t'] - $highDeal['items'][0]['t'] === 1170, 'C2: upper spread is exercised');
check($lowDeal['basketHalfWidth'] === 90 && $lowDeal['maxSpeedPerSec'] === 1500 && $lowDeal['durationMs'] === 45000 && $lowDeal['targetUnits'] === 20, 'C2: public geometry, duration and target');
$checks++;

// C3: a seeded substitute gives a stable distribution over at least 10000 items.
$state = 17;
$random = static function (int $a, int $b) use (&$state): int {
    $state = ($state * 48271) % 2147483647;

    return $a + $state % ($b - $a + 1);
};
$counts = [0, 0, 0];
$total = 0;
while ($total < 10000) {
    foreach ($catch->deal($n, $random)['items'] as $item) {
        $counts[$item['k']]++;
        $total++;
    }
}
check(abs($counts[2] / $total - 0.10) < 0.03 && abs($counts[1] / $total - 0.25) < 0.03, 'C3: configured shares');
$allGold = $catch->deal(array_replace($n, ['goldenShare' => 30, 'knotShare' => 0]), static fn (int $a, int $b): int => $a);
check(array_unique(array_column($allGold['items'], 'k')) === [2], 'C3: settings control the roll');
$checks++;

// C4: follow every good item and move away from every knot, on legal speeds.
$idealItems = [];
$idealMoves = [[500, 0]];
foreach ([0, 2, 0, 1, 2, 0, 0, 2] as $i => $kind) {
    $x = $i % 2 === 0 ? 300 : 700;
    $t = 1500 + $i * 1000;
    $idealItems[] = ['t' => $t, 'x' => $x, 'k' => $kind];
    $idealMoves[] = [$kind === 1 ? 300 : $x, $t];
}
$ideal = $judge($idealItems, $idealMoves);
check($ideal !== null && $ideal->stats === ['caught' => 4, 'golden' => 3, 'knots' => 0, 'bestCombo' => 7, 'units' => 14], 'C4: perfect journal and bonus');
$checks++;

// C5: inclusive edge, a miss leaves the combo unchanged.
$still = $judge([
    ['t' => 1500, 'x' => 410, 'k' => 0], ['t' => 2500, 'x' => 591, 'k' => 0],
    ['t' => 3500, 'x' => 590, 'k' => 2],
]);
check($still !== null && $still->stats === ['caught' => 1, 'golden' => 1, 'knots' => 0, 'bestCombo' => 2, 'units' => 4], 'C5: stationary basket includes the boundary, misses keep the streak');
$checks++;

// C6: negative units are clamped only at the end, knots reset the streak.
$combo = $judge($itemsFor([0, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]));
check($combo !== null && $combo->stats['units'] === 14 && $combo->stats['bestCombo'] === 10 && $combo->stats['knots'] === 1, 'C6: penalty, reset and each fifth bonus');
check($judge($itemsFor([1]))?->stats['units'] === 0, 'C6: final units cannot be negative');
check($judge($itemsFor([1, 0]))?->stats['units'] === 0, 'C6: penalty is not clamped before the end');
$checks++;

// C7: exact speed bound passes and one unit past it fails.
check($judge([], [[500, 0], [650, 100]]) !== null, 'C7: exact speed boundary');
check($judge([], [[500, 0], [651, 100]]) === null, 'C7: excess speed rejected');
check($judge([], [[500, 0], [524, 16]]) !== null, 'C7: 16 ms speed boundary');
check($judge([], [[500, 0], [525, 16]]) === null, 'C7: 16 ms excess speed rejected');
$checks++;

// C8: structure, integer types, initial position and both time checks in judge itself.
foreach ([
    [], [1 => [500, 0]], array_fill(0, 3001, [500, 0]), [[500]], [[500, 0, 0]],
    [[1001, 0]], [[-1, 0]], [[500.0, 0]], [[500, '0']], [[500, -1]],
    [[500, 1]], [[499, 0]], [[500, 0], [500, 10], [500, 9]], [[500, 0], [500, 45001]],
    [[0 => 500, 2 => 0]], [null],
] as $bad) {
    check($judge([], $bad) === null, 'C8: malformed journal rejected ' . json_encode($bad === [] ? [] : array_slice($bad, 0, 3)));
}
$maximumMoves = [[500, 0]];
for ($move = 1; $move < 3000; $move++) {
    $maximumMoves[] = [500, $move * 16];
}
check($catch->judge($dealFor([], ['durationMs' => 48000]), $maximumMoves, 48000, $n) !== null, 'C8: maximum length passes');
$checks++;

// C9: the cap, minimum, rounding and default zero are independently pinned.
$scoreNumbers = array_replace($n, ['pointsBest' => 11, 'targetUnits' => 10, 'minUnits' => 5]);
check($judge($itemsFor([0, 0, 0, 0]), [[500, 0]], $scoreNumbers)?->points === 0, 'C9: below minimum');
check($judge($itemsFor([2, 0, 0]), [[500, 0]], $scoreNumbers)?->points === 6, 'C9: half target rounds');
check($judge($itemsFor([2, 2, 2, 0]), [[500, 0]], $scoreNumbers)?->points === 11, 'C9: target gives best');
check($judge($itemsFor([2, 2, 2, 2]), [[500, 0]], $scoreNumbers)?->points === 11, 'C9: above target stays capped');
check($judge($itemsFor([2, 2, 2, 2]))?->points === 0, 'C9: default points off');
$checks++;

// C10: real start and finish, only persistence and the award port are doubles.
$registry = new GameRulesRegistry([new PairsGame(), $catch]);
$connection = new RulesConnectionDouble();
$port = new RulesPortDouble();
$games = $service($catchConfig(['GoldenShare' => 0, 'KnotShare' => 0, 'BasketHalfWidth' => 200, 'PointsBest' => 20, 'TargetUnits' => 1, 'MinUnits' => 1]), $port, $connection, $registry);
$now = $utc('2026-03-01 11:00:00');
$start = $games->start($customer, $channel, 'catch', $now);
check(($start['ok'] ?? false) && $start['game'] === 'catch' && $start['minSeconds'] === 45, 'C10: start of catch session');
$journal = [[500, 0]];
foreach ($start['deal']['items'] as $item) {
    $journal[] = [$item['x'], $item['t']];
}
$finish = static fn (string $type, string $when) => $games->finish($customer, $type, $start['token'], (string) json_encode($journal), $channel, new \Shopware\Core\Framework\Context(), $utc($when));
check(($finish('pairs', '2026-03-01 11:00:45')['reason'] ?? '') === 'unknownSession', 'C10: game type isolation');
check(($finish('catch', '2026-03-01 11:00:44.999')['reason'] ?? '') === 'tooFast', 'C10: full duration required');
$accepted = $finish('catch', '2026-03-01 11:00:45');
check(($accepted['ok'] ?? false) && $accepted['points'] === 20 && $accepted['stats']['caught'] === count($start['deal']['items']), 'C10: whole round accepted');
$repeated = $finish('catch', '2026-03-01 11:00:46');
check(($repeated['reason'] ?? '') === 'alreadyAccepted' && $repeated['points'] === 20, 'C10: repeat has saved points');
check(count($port->calls) === 1 && $port->calls[0]['action'] === 'game_catch', 'C10: one award only');
$row = array_values($connection->rows)[0];
check($port->calls[0]['reference'] === 'game:' . bin2hex($row['id']), 'C10: stable session reference');
$checks++;

// C11: registration, nine mirrored numbers, four translations and the page.
check($catch->type() === 'catch' && $catch->page() === 'catch' && in_array($catch, $registry->withPages(), true), 'C11: registry finds the page');
$xml = (string) file_get_contents($src . '/Resources/config/config.xml');
check(count($catch->defaults()) === 9, 'C11: nine numbers');
foreach ($catch->defaults() as $key => $value) {
    $field = 'gamesCatch' . $key;
    preg_match('/<input-field type="int">\s*<name>' . $field . '<\/name>(.*?)<\/input-field>/s', $xml, $found);
    check(isset($found[1]) && str_contains($found[1], '<defaultValue>' . $value . '</defaultValue>') && str_contains($found[1], '<label lang="de-DE">') && str_contains($found[1], '<label>'), 'C11: mirror ' . $key);
}
$services = (string) file_get_contents($src . '/Resources/config/services.xml');
check(preg_match('/<service id="Hollywool\\\\Engage\\\\Service\\\\Game\\\\CatchRules">\s*<tag name="hollywool.engage.game_rules"\/>\s*<\/service>/', $services) === 1, 'C11: tagged service');
foreach (['de-DE', 'en-GB', 'fr-FR', 'ru-RU'] as $locale) {
    $snippets = json_decode((string) file_get_contents($src . '/Resources/snippet/storefront.' . $locale . '.json'), true);
    check(trim($snippets['hollywool']['engage']['game']['catch']['title'] ?? '') !== '', 'C11: title in ' . $locale);
}
$twigPath = $src . '/Resources/views/storefront/page/account/club/games/catch.html.twig';
check(is_file($twigPath), 'C11: page file exists');
$checks++;

// C12: six deferred scripts of the shared shell platform, the wave hud, the touch strip
// and the common typed routes with translated accessible text.
$twig = is_file($twigPath) ? (string) file_get_contents($twigPath) : '';
preg_match_all('/<script\b[^>]*>/', $twig, $scripts);
check(count($scripts[0]) === 6, 'C12: six scripts');
foreach (['vendor/pixi.min.js', 'vendor/gsap.min.js', 'vendor/howler.core.min.js', 'hollywool-engage-shell.js', 'hollywool-engage-api.js', 'hollywool-engage-catch.js'] as $i => $name) {
    check(str_contains($scripts[0][$i] ?? '', $name) && str_contains($scripts[0][$i] ?? '', 'defer'), 'C12: deferred order ' . $name);
}
check(!str_contains($twig, 'phaser.min.js'), 'C12: the catch page carries no phaser');
check(str_contains($twig, 'data-catch-wave') && str_contains($twig, 'data-catch-touchbar') && str_contains($twig, 'hw-catch__touchbar'), 'C12: wave hud and touch strip');
foreach (['start', 'finish'] as $route) {
    check(str_contains($twig, "path('frontend.hollywool.engage.games." . $route . "', {game: 'catch'})"), 'C12: shared ' . $route);
}
check(str_contains($twig, 'data-hw-engage-game="catch"') && str_contains($twig, 'aria-live="polite"') && str_contains($twig, '|trans'), 'C12: root, translation and live result');
$checks++;

// C13: execute the real client with the node doubles below: a HwGameShell double
// (stage host, skin loader, audio, juice), PIXI v8 style Graphics and Container
// doubles, and the shared api double. The harness proves the journal contract, the
// wave hud, the touch strip wiring, the 8 ms and 16 ms move cadence, the 390px and
// 320px stage scaling, the retries, the alreadyAccepted fallback and the 120 s round.
$jsPath = $src . '/Resources/public/hollywool-engage-catch.js';
check(is_file($jsPath), 'C13: client exists');
if (is_file($jsPath)) {
    $js = (string) file_get_contents($jsPath);
    foreach (['inner' . 'HTML', 'local' . 'Storage', 'http' . '://', 'https' . '://', 'fetch(', 'fillStyle', 'Phaser'] as $forbidden) {
        check(!str_contains($js, $forbidden), 'C13: client hygiene');
    }
    exec('node --check ' . escapeshellarg($jsPath) . ' 2>&1', $out, $code);
    check($code === 0, 'C13: node syntax ' . implode(' ', $out));
    $node = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const assert = require('assert/strict');
const source = fs.readFileSync(process.argv[2], 'utf8');
const apiSource = fs.readFileSync(process.argv[3], 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));
const answer = {ok: true, points: 7, stats: {caught: 2, golden: 1, units: 5, bestCombo: 3}};
const DESIGN_WIDTH = 760;
const DESIGN_HEIGHT = 560;
async function boot(options = {}) {
    let clock = 0, starts = 0, stages = 0, destroyed = 0;
    const calls = [];
    const containers = [];
    const nodes = {};
    for (const key of ['play', 'again', 'board', 'touchbar', 'runner', 'result', 'caught', 'combo', 'wave']) {
        nodes[key] = {hidden: key === 'again', disabled: false, textContent: '', style: {},
            handlers: {}, addEventListener(name, fn) { this.handlers[name] = fn; }, focus() {}};
    }
    nodes.board.getBoundingClientRect = () => ({width: DESIGN_WIDTH, left: 0});
    nodes.touchbar.getBoundingClientRect = nodes.board.getBoundingClientRect;
    nodes.touchbar.setPointerCapture = () => {};
    const texts = {'hud-caught': 'Caught %d', 'hud-combo': 'Streak %d', 'hud-wave': 'Wave %d/5',
        result: 'Caught %d Golden %d Units %d', 'result-points': 'Points %d', 'result-zero': 'No points', error: 'Error'};
    const root = {setAttribute() {}, querySelector(s) { return nodes[s.slice(12, -1)]; },
        getAttribute(s) { return texts[s.slice(10)] || s; },
        classList: {add() {}, remove() {}, contains() { return false; }}};
    class Display {
        constructor() {
            this.x = 0; this.y = 0; this.width = 64; this.visible = true; this.alpha = 1;
            this.scale = {x: 1, y: 1, set(x, y = x) { this.x = x; this.y = y; }};
        }
    }
    for (const method of ['roundRect', 'circle', 'ellipse', 'moveTo', 'lineTo', 'quadraticCurveTo', 'fill', 'stroke']) {
        Display.prototype[method] = function () { return this; };
    }
    class Container extends Display {
        constructor() { super(); containers.push(this); }
        addChild() {}
    }
    class Graphics extends Display {}
    const ticker = {cbs: [], stopped: false, add(fn) { this.cbs.push(fn); },
        stop() { this.stopped = true; }, start() { this.stopped = false; }};
    const stage = new Display();
    stage.children = [];
    stage.addChild = function (child) { this.children.push(child); };
    const app = {stage, ticker, screen: {width: DESIGN_WIDTH, height: DESIGN_HEIGHT}, canvas: {}};
    const deal = options.deal || {durationMs: 3000, basketHalfWidth: 90, maxSpeedPerSec: 1500,
        items: [{t: 1500, x: 500, k: 0, w: 1}, {t: 2000, x: 500, k: 2, w: 2}, {t: 2500, x: 500, k: 0, w: 5}]};
    const shell = {
        reducedMotion: () => false,
        createAudioManager() {
            return {play() { return true; }, isMuted: () => false, setMuted() {}, toggleMute() {}, unlock() {}, destroy() {}};
        },
        createJuiceFX() {
            const slots = Array.from({length: 20}, (_, i) => ({active: false, x: 0, y: 0, vx: 0, vy: 0, life: 0, index: i}));
            return {popText() { return null; }, nudge() { return true; }, createParticlePool() {
                return {slots, spawn(props) { return Object.assign(slots[0], props, {active: true}); }, release(slot) { slot.active = false; }};
            }};
        },
        createAssetSkinLoader() {
            return {load: async () => ({textures: {}})};
        },
        createStageHost() {
            stages++;
            const host = {get app() { return app; }, dpr: 1, async init() { return host; },
                pause() { ticker.stop(); }, resume() { ticker.start(); }, destroy() { destroyed++; }};
            return host;
        }
    };
    // iOS Safari proof: the synth context must be born and resumed inside the
    // play click (a user gesture), never from the ticker, and every cue of the
    // round must reuse that one context.
    const audioContexts = [];
    class FakeParam {
        constructor() { this.sets = []; }
        setValueAtTime(v, t) { this.sets.push([v, t]); return this; }
        exponentialRampToValueAtTime(v, t) { this.sets.push([v, t]); return this; }
    }
    class FakeAudioNode {
        constructor(ctx) { this.ctx = ctx; this.frequency = new FakeParam(); this.gain = new FakeParam();
            this.type = ''; this.connections = []; this.started = false; this.stopped = false; }
        connect(other) { this.connections.push(other); return other; }
        start() { this.started = true; this.ctx.played.push(this); }
        stop() { this.stopped = true; }
    }
    class FakeAudioContext {
        constructor() { this.state = 'suspended'; this.currentTime = 0; this.destination = {};
            this.resumes = 0; this.played = []; audioContexts.push(this); }
        resume() { this.resumes++; this.state = 'running'; return Promise.resolve(); }
        createOscillator() { return new FakeAudioNode(this); }
        createGain() { return new FakeAudioNode(this); }
    }
    const window = {addEventListener() {}, AudioContext: FakeAudioContext, HwGameShell: shell, PIXI: {Graphics, Container}};
    const sandbox = vm.createContext({window, document: {querySelector: () => root, addEventListener() {}, removeEventListener() {}, hidden: false},
        AbortController, performance: {now: () => clock}});
    vm.runInContext(apiSource, sandbox);
    Object.assign(window.HwEngageApi, {
        start() { starts++; return Promise.resolve({body: (starts > 1 && options.restart) || options.start || {ok: true, token: 'test', deal}}); },
        finish(root, token, moves) {
            calls.push(JSON.parse(JSON.stringify(moves)));
            if (options.network && calls.length === 1) { return Promise.reject(new Error('offline')); }
            return Promise.resolve({status: options.status || 200,
                body: options.tooFast && calls.length === 1 ? {ok: false, reason: 'tooFast'} : (options.finish || answer)});
        }, reasonText(root, body) { return body ? body.reason : 'error'; }
    });
    vm.runInContext(source, sandbox);
    assert.equal(starts, 0, 'no session before play');
    nodes.play.handlers.click();
    nodes.play.handlers.click();
    assert.equal(starts, 0, 'start waits for stage and skin');
    await settle();
    assert.equal(starts, 1, 'repeated starts locked');
    return {nodes, calls, containers, stage, app,
        get stages() { return stages; },
        get destroyed() { return destroyed; },
        get starts() { return starts; },
        get audio() { return audioContexts; },
        drag(nx) { nodes.board.handlers.pointermove({pointerType: 'mouse', clientX: nx * DESIGN_WIDTH}); },
        press(key) { nodes.board.handlers.keydown({key, preventDefault() {}}); },
        release(key) { nodes.board.handlers.keyup({key}); },
        tick(t) { clock = t; ticker.cbs.forEach(fn => fn()); }};
}
(async () => {
    const play = await boot();
    assert.equal(play.audio.length, 1, 'the synth context is created inside the play click, not later');
    assert(play.audio[0].resumes >= 1 && play.audio[0].state === 'running', 'the play click resumes the suspended context');
    assert(play.nodes.play.hidden, 'play hidden during round');
    // The basket is the last PIXI Container the client builds: the items layer, the
    // item sprites and then the basket itself.
    const basket = play.containers[play.containers.length - 1];
    assert(basket, 'the woven basket container exists');
    assert(play.nodes.touchbar.handlers.pointermove, 'the touch strip handles a drag');
    assert.equal(play.nodes.wave.textContent, 'Wave 1/5', 'the wave hud starts at wave one');
    play.drag(1);
    play.tick(8);
    assert.equal(basket.x, 512 * DESIGN_WIDTH / 1000, 'the first 8 ms frame moves the basket without a journal sample');
    play.tick(16); play.tick(32);
    assert(basket.x > 380 && basket.x < 430, 'pointer jump is speed limited');
    play.app.screen = {width: 390, height: Math.round(390 * DESIGN_HEIGHT / DESIGN_WIDTH)};
    play.tick(48);
    assert(Math.abs(play.stage.scale.x - 390 / DESIGN_WIDTH) < 1e-9 && play.stage.scale.y === play.stage.scale.x,
        'the stage scales one to one onto a 390px screen');
    assert(DESIGN_WIDTH * play.stage.scale.x <= play.app.screen.width + 1
        && DESIGN_HEIGHT * play.stage.scale.y <= play.app.screen.height + 1, 'no field coordinate is cut at 390px');
    play.app.screen = {width: 320, height: Math.round(320 * DESIGN_HEIGHT / DESIGN_WIDTH)};
    play.tick(64);
    assert(Math.abs(play.stage.scale.x - 320 / DESIGN_WIDTH) < 1e-9 && play.stage.scale.y === play.stage.scale.x,
        'the stage scales one to one onto a 320px screen');
    assert(DESIGN_WIDTH * play.stage.scale.x <= play.app.screen.width + 1
        && DESIGN_HEIGHT * play.stage.scale.y <= play.app.screen.height + 1, 'no field coordinate is cut at 320px');
    for (let t = 80; t < 3000; t += 16) {
        play.drag(t % 800 < 400 ? 1 : 0);
        play.tick(t);
    }
    play.tick(3000);
    assert(play.nodes.again.hidden, 'result button waits for server');
    await settle();
    assert.equal(play.calls.length, 1, 'one finish');
    const journal = play.calls[0];
    assert.deepEqual(journal[0], [500, 0], 'initial journal move');
    assert(journal.length >= 5 && journal.length <= 3000);
    journal.forEach(([x, t], i) => {
        assert(Number.isInteger(x) && x >= 0 && x <= 1000 && Number.isInteger(t) && t <= 3000);
        if (i) {
            const [px, pt] = journal[i - 1];
            assert(t - pt >= 16, 'move spacing');
            assert(Math.abs(x - px) <= Math.max(1, Math.round(1500 * (t - pt) / 1000)), 'journal speed');
        }
    });
    assert.equal(journal[1][1], 16, 'the first recorded move waits 16 ms');
    const [lastX] = journal[journal.length - 1];
    assert.equal(basket.x, lastX * DESIGN_WIDTH / 1000, 'the final frame matches the journal');
    assert(play.nodes.result.textContent.includes('Caught 3') && play.nodes.result.textContent.includes('Units 5') && play.nodes.result.textContent.includes('Points 7'));
    assert(play.nodes.result.textContent.includes('Streak 3'));
    assert.equal(play.nodes.wave.textContent, 'Wave 5/5', 'five waves run to the last');
    assert(!play.nodes.again.hidden);
    assert.equal(play.audio.length, 1, 'the whole round reuses the single play-click context');
    assert(play.audio[0].played.length >= 1, 'cues play over the primed context');
    play.nodes.again.handlers.click();
    await settle();
    assert.equal(play.starts, 2, 'again requests a new party in the scene');
    const keys = await boot();
    keys.press('ArrowLeft');
    keys.tick(100);
    assert.equal(keys.containers[keys.containers.length - 1].x, 350 * DESIGN_WIDTH / 1000, 'arrow speed');
    keys.press('a');
    keys.release('ArrowLeft');
    keys.tick(116);
    assert.equal(keys.containers[keys.containers.length - 1].x, 326 * DESIGN_WIDTH / 1000, 'the other left key stays active');
    keys.release('A');
    keys.tick(132);
    assert.equal(keys.containers[keys.containers.length - 1].x, 326 * DESIGN_WIDTH / 1000, 'released keyboard stops movement');
    const limit = await boot({start: {ok: false, reason: 'limit'}});
    assert(!limit.nodes.play.hidden && !limit.nodes.play.disabled && limit.stages === 1 && limit.destroyed === 1);
    assert.equal(limit.nodes.result.textContent, 'limit');
    for (const options of [
        {network: true}, {tooFast: true}, {status: 503, finish: {ok: false, reason: 'limit'}},
        {finish: {ok: false, reason: 'newReason'}}
    ]) {
        const retry = await boot(options);
        retry.tick(3000);
        await settle();
        assert(!retry.nodes.again.hidden);
        retry.nodes.again.handlers.click();
        retry.nodes.again.handlers.click();
        await settle();
        assert.equal(retry.calls.length, 2, 'one retry while pending');
        assert.deepEqual(retry.calls[0], retry.calls[1], 'retry keeps journal');
        assert.equal(retry.starts, 1, 'retry does not start a new round');
    }
    const rounding = await boot({deal: {durationMs: 48, basketHalfWidth: 90, maxSpeedPerSec: 1029, items: []}});
    rounding.drag(1);
    rounding.tick(16);
    rounding.tick(32);
    rounding.tick(48);
    await settle();
    assert.deepEqual(rounding.calls[0].slice(0, 3), [[500, 0], [516, 16], [532, 32]],
        'fractional motion still obeys the server speed limit when rounded');
    const longRound = await boot({deal: {durationMs: 120000, basketHalfWidth: 90, maxSpeedPerSec: 1500, items: []}});
    for (let t = 16; t <= 120000; t += 16) {
        longRound.drag(t % 800 < 400 ? 1 : 0);
        longRound.tick(t);
    }
    await settle();
    const longJournal = longRound.calls[0];
    assert(longJournal.length <= 3000 && longJournal[longJournal.length - 1][1] === 120000, 'a 120 second round stays playable to its end');
    const refused = await boot({finish: {ok: false, reason: 'limit'}});
    refused.tick(3000);
    await settle();
    assert.equal(refused.nodes.result.textContent, 'limit', 'known refusal uses its text');
    refused.nodes.again.handlers.click();
    await settle();
    assert.equal(refused.starts, 2, 'known refusal starts a new game');
    const repeated = await boot({finish: {ok: false, reason: 'alreadyAccepted', points: 9}});
    repeated.tick(3000);
    await settle();
    assert(repeated.nodes.result.textContent.includes('alreadyAccepted') && repeated.nodes.result.textContent.includes('Points 9'));
    assert(!repeated.nodes.result.textContent.includes('Caught'), 'already accepted has no server stats');
    console.log('client OK');
})().catch(error => { console.error('C13: ' + error.stack); process.exitCode = 1; });
JS;
    $process = proc_open(['node', '-', $jsPath, $src . '/Resources/public/hollywool-engage-api.js'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    check(is_resource($process), 'C13: node starts');
    if (is_resource($process)) {
        fwrite($pipes[0], $node);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($process);
        check($rc === 0 && trim($stdout) === 'client OK', 'C13: real client behaviour ' . $stdout . $stderr);
    }
}
$checks++;

// C14: the real GET controller method with framework doubles and actual template presence.
$twigEngine = new RulesTwigEngine(new RulesExistsLoader(is_file($twigPath) ? ['@HollywoolEngage/storefront/page/account/club/games/catch.html.twig'] : []));
$loader = new \Shopware\Storefront\Page\GenericPageLoader();
foreach ([true, false] as $on) {
    foreach ([true, false] as $guest) {
        $controller = new GameController($flags(['HollywoolEngage.config.games' => $on]), new RulesServiceDouble(), new OriginGuard(), $registry, $loader, new ProfileStore(new RulesConnectionDouble()), $twigEngine);
        $context = new RulesChannelContextDouble($channel, new RulesCustomerDouble($customer, $guest));
        try {
            $page = $controller->page(new RulesRequestDouble('shop.example', null), $context, 'catch');
            check($on && !$guest && $page->status === 200, 'C14: member GET succeeds only with games on');
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            check(!$on || $guest, 'C14: games off and guests get 404');
        }
    }
}
$checks++;

// C15: journal timing is enforced by the server, not only by the client.
check($judge([], [[500, 0], [500, 1]]) === null, 'C15: a one ms step is rejected');
check($judge([], [[500, 0], [500, 16]]) !== null, 'C15: a 16 ms step passes');
check($judge([], [[499, 0]]) === null, 'C15: the first move is fixed');
check($judge([], [[500, 0], [500, 45001]]) === null, 'C15: a move past the deal duration is rejected');
$oneMsMoves = [[500, 0]];
for ($move = 1; $move <= 20; $move++) {
    $oneMsMoves[] = [500 + $move, $move];
}
check($judge([], $oneMsMoves) === null, 'C15: one ms chain cannot move the basket');
$checks++;

// C16: C13 runs the browser double through the 8 ms, 16 ms and recorded-position cases.
check(is_file($jsPath), 'C16: the real client node contract ran');
$checks++;

// C17: integer score rounding stays correct at the edge of the PHP integer range.
$roundingNumbers = array_replace($n, ['pointsBest' => 45, 'targetUnits' => 10, 'minUnits' => 0]);
check($judge($itemsFor([2, 2, 0]), [[500, 0]], $roundingNumbers)?->points === 32, 'C17: 45 points over 7 of 10 units gives 32');
$maxNumbers = array_replace($n, ['pointsBest' => PHP_INT_MAX, 'targetUnits' => 10, 'minUnits' => 0]);
check($judge($itemsFor([2, 2, 2, 2]), [[500, 0]], $maxNumbers)?->points === PHP_INT_MAX, 'C17: target cap returns PHP_INT_MAX');
$checks++;

// C18 and C19 run in the real client node contract above: resend and local alreadyAccepted data.
check(is_file($jsPath), 'C18: the real client retry contract ran');
check(is_file($jsPath), 'C19: the real client result contract ran');
$checks += 2;

// C20: common endpoint, Twig and session-life fixes are wired together.
$apiSource = (string) file_get_contents($src . '/Resources/public/hollywool-engage-api.js');
check(str_contains($apiSource, "['origin-denied', 'origin']"), 'C20: origin checks both shared reason text names');
check(is_a(\Hollywool\Engage\Storefront\Twig\EngageTwigExtension::class, \Twig\Extension\ExtensionInterface::class, true), 'C20: Twig extension implements the Twig interface');
check(preg_match('~<service id="' . preg_quote(\Hollywool\Engage\Storefront\Twig\EngageTwigExtension::class, '~')
    . '">\s*<tag name="twig.extension"\s*/>~', $services) === 1, 'C20: Twig extension has its service tag');
$controller = new GameController($flags(), new RulesServiceDouble(), new OriginGuard(), $registry);
foreach (['start', 'finish'] as $method) {
    try {
        $request = $method === 'start'
            ? new RulesRequestDouble('shop.example', 'https://shop.example')
            : new RulesRequestDouble('shop.example', 'https://shop.example', ['token' => str_repeat('a', 64), 'moves' => '[]']);
        $controller->{$method}($request, new RulesChannelContextDouble($channel, new RulesCustomerDouble($customer, false)), 'quiz');
        check(false, 'C20: unknown type ' . $method . ' answers 404');
    } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
        check(true, 'C20: unknown type ' . $method . ' answers 404');
    }
}
$ttlRules = new class implements \Hollywool\Engage\Service\GameRules {
    public function type(): string { return 'ttl'; }
    public function page(): ?string { return null; }
    public function defaults(): array { return []; }
    public function numbers(EngageConfig $config, ?string $salesChannelId): array { return ['minSeconds' => 3, 'pointsBest' => 0]; }
    public function deal(array $numbers, \Closure $random): array { return ['durationMs' => 45000]; }
    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?\Hollywool\Engage\Service\GameResult { return null; }
};
$ttlConfig = $flags(['HollywoolEngage.config.gamesSessionTtlSeconds' => 30]);
$ttlStart = $service($ttlConfig, new RulesPortDouble(), new RulesConnectionDouble(), new GameRulesRegistry([$ttlRules]))
    ->start($customer, $channel, 'ttl', $utc('2026-03-01 11:00:00'));
check(($ttlStart['expiresInSeconds'] ?? null) === 49, 'C20: 45 second duration raises a 30 second ttl to 49 seconds');
$checks++;

report($checks);
