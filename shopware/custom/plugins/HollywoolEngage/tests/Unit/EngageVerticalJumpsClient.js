'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const publicDir = path.resolve(__dirname, '../../src/Resources/public');
const engine = require(path.join(publicDir, 'hollywool-engage-jumps-engine.js'));

function element() {
    const listeners = new Map();
    const attributes = new Map();
    return {
        style: {setProperty() {}}, focus() {}, hidden: false,
        getAttribute: name => attributes.get(name) ?? null,
        setAttribute: (name, value) => attributes.set(name, String(value)),
        addEventListener: (type, callback) => listeners.set(type, callback),
        fire: (type, key) => listeners.get(type)?.({key, preventDefault() {}})
    };
}

function fixture({deal = {}, answers = [], expiry = 200} = {}) {
    let now = 0;
    let animation;
    let simulation;
    let ready;
    const stage = new Promise(resolve => { ready = resolve; });
    const timers = [];
    const calls = [];
    const draws = [];
    const root = element();
    const document = {...element(), hidden: false, querySelector: () => root};
    const nodes = new Map();
    const node = name => {
        if (!nodes.has(name)) { nodes.set(name, element()); }
        return nodes.get(name);
    };
    root.querySelector = selector => node(selector.replace(/\[data-hw-jumps-(.*)\]/, '$1'));
    node('level').querySelector = () => ({value: '1'});
    root.setAttribute('data-start', '/start');
    root.setAttribute('data-finish', '/finish');
    for (const [key, value] of Object.entries({
        error: 'Error', expired: 'Session expired', limit: 'Limit reached',
        'result-points': 'Points: %d', won: 'Won', lost: 'Lost', retry: 'Retry'
    })) { root.setAttribute('data-text-' + key, value); }

    class Container { addChild() {} }
    class Graphics {
        clear() {}
        roundRect() { return this; }
        circle() { return this; }
        ellipse(x, y, width) {
            if (width === 30) { draws.push({x, y, runMs: simulation.state.runMs}); }
            return this;
        }
        fill() { return this; }
    }
    const app = {screen: {width: 450}, stage: {scale: {set() {}}, addChild() {}}};
    const sandbox = vm.createContext({
        document, URLSearchParams, performance: {now: () => now},
        requestAnimationFrame(callback) { animation = callback; return 1; },
        cancelAnimationFrame() { animation = undefined; }
    });
    sandbox.window = {
        setTimeout: (callback, delay) => timers.push({callback, at: now + delay}),
        PIXI: {Graphics, Container},
        HwGameShell: {
            createStageHost: () => ({init: () => stage, app}),
            createAssetSkinLoader: () => ({load: async () => ({textures: {}})}),
            reducedMotion: () => true
        },
        HwVerticalJumps: {create: (...args) => { simulation = engine.create(...args); return simulation; }},
        async fetch(url, {body}) {
            calls.push([url, body.toString()]);
            if (url === '/start') {
                return {status: 200, json: async () => ({
                    ok: true, token: 'test-token', expiresInSeconds: expiry, minSeconds: 3,
                    deal: {
                        rulesVersion: 2, bounceVelocity: 36, durationMs: 120000, targetHeight: 10000,
                        platforms: [{x: 500, y: 0, kind: 0, button: 0, phase: 0}],
                        ...deal
                    }
                })};
            }
            const answer = answers.shift();
            if (answer instanceof Error) { throw answer; }
            assert.ok(answer, 'unexpected finish request');
            return {status: answer.status ?? 200, json: async () => {
                if (answer.invalidJson) { throw new Error('invalid JSON'); }
                return answer.body ?? answer;
            }};
        }
    };
    for (const script of ['api', 'jumps']) {
        const name = 'hollywool-engage-' + script + '.js';
        vm.runInContext(fs.readFileSync(path.join(publicDir, name), 'utf8'), sandbox, {filename: name});
    }
    return {
        node, ready, draws, calls, state: () => simulation.state, stats: () => simulation.stats(),
        starts: () => calls.filter(([url]) => url === '/start'),
        finishes: () => calls.filter(([url]) => url === '/finish'),
        frame(at) {
            now = at;
            const callback = animation;
            animation = undefined;
            callback?.();
        },
        visibility(hidden, at) {
            now = at;
            document.hidden = hidden;
            document.fire('visibilitychange');
        },
        async time(at) {
            now = at;
            for (const timer of timers.splice(0)) {
                if (timer.at <= at) { timer.callback(); } else { timers.push(timer); }
            }
            await flush();
        }
    };
}

const flush = () => new Promise(resolve => setImmediate(resolve));

async function play(game) {
    game.ready();
    await game.node('play').fire('click');
    assert.equal(game.node('overlay').hidden, true, 'play begins');
}

const scenarios = {
    async start() {
        const game = fixture();
        const first = game.node('play').fire('click');
        const second = game.node('play').fire('click');
        await flush();
        assert.equal(game.calls.length, 0, 'start waits for stage');
        game.ready();
        await Promise.all([first, second]);
        assert.equal(game.starts().length, 1, 'double click sends one start');
        assert.equal(game.node('overlay').hidden, true, 'early click starts after stage is ready');
    },

    async frames() {
        const game = fixture();
        await play(game);
        for (const elapsed of [20, 40, 60]) { game.frame(elapsed); }
        assert.deepEqual(game.draws.map(draw => draw.runMs), [0, 20, 40, 60], 'physics advances before each draw');
        assert.equal(new Set(game.draws.map(draw => draw.y)).size, 4, 'player marker rises between samples');
        game.node('board').fire('keydown', 'ArrowRight');
        game.frame(260);
        game.frame(300);
        game.frame(340);
        assert.equal(game.state().x, 770, 'physics holds the journal position');
        const visual = game.draws.slice(-3).map(draw => draw.x);
        assert.ok(visual[0] < visual[1] && visual[1] < visual[2], 'draw position moves between journal samples');
    },

    async terminal() {
        const game = fixture({deal: {targetHeight: 100}, answers: [{ok: false, reason: 'alreadyAccepted', points: 15}]});
        await play(game);
        game.frame(2000);
        const stop = game.state().runMs;
        assert.equal(stop, 60);
        game.frame(3000);
        await game.time(3000);
        const [, payload] = game.finishes()[0];
        assert.deepEqual(JSON.parse(new URLSearchParams(payload).get('moves')), [[500, 0]], 'slow frame stops at the terminal step');
        assert.equal(game.node('reward').textContent, 'Points: 15', 'alreadyAccepted shows saved points');
        assert.equal(game.node('title').textContent, 'Won');
    },

    async keys() {
        const game = fixture();
        await play(game);
        const board = game.node('board');
        board.fire('keydown', 'ArrowLeft');
        board.fire('keydown', 'ArrowRight');
        board.fire('keyup', 'ArrowLeft');
        game.frame(260);
        assert.ok(game.state().x > 500, 'releasing left keeps right held');
        board.fire('keydown', 'd');
        board.fire('keyup', 'ArrowRight');
        game.frame(520);
        assert.ok(game.state().x > 900, 'releasing an alias keeps the other held');
    },

    async inputBetweenFrames() {
        const game = fixture();
        await play(game);
        const board = game.node('board');
        await game.time(180);
        board.fire('keydown', 'ArrowRight');
        await game.time(550);
        board.fire('keyup', 'ArrowRight');
        game.frame(570);
        assert.ok(game.state().x > 500, 'release between slow frames preserves held movement');
    },

    async pause() {
        const game = fixture({expiry: 4});
        await play(game);
        game.frame(40);
        game.visibility(true, 40);
        game.frame(2040);
        assert.equal(game.state().runMs, 40, 'hidden tab freezes physics');
        game.visibility(false, 2040);
        game.frame(2080);
        assert.equal(game.state().runMs, 80, 'resuming subtracts hidden time');
        game.visibility(true, 2080);
        game.visibility(false, 5000);
        assert.equal(game.node('result').textContent, 'Session expired');
        assert.equal(game.node('again').hidden, false);
        assert.equal(game.finishes().length, 0);
    },

    async retries() {
        const saved = {ok: false, reason: 'alreadyAccepted', points: 25};
        for (const answer of [
            new Error('offline'),
            {status: 503, body: {ok: false, reason: 'limit'}},
            {status: 500, body: {ok: true, points: 99}},
            {ok: false, reason: 'newReason'},
            {invalidJson: true},
            {reason: 'limit'},
            {ok: false, reason: 'limit'},
            {ok: false, reason: 'tooFast'}
        ]) {
            const game = fixture({deal: {durationMs: 340}, answers: [answer, saved]});
            await play(game);
            game.frame(340);
            await game.time(3000);
            if (answer.reason === 'limit' && answer.ok === false) {
                assert.equal(game.node('result').textContent, 'Limit reached');
                await game.node('again').fire('click');
                assert.equal(game.starts().length, 2, 'known refusal permits a new run');
                continue;
            }
            if (answer.reason === 'tooFast') {
                assert.equal(game.node('again').hidden, true, 'tooFast retries without input');
                await game.time(3999);
                assert.equal(game.finishes().length, 1, 'server has time before retry');
                await game.time(4000);
            } else {
                assert.equal(game.node('result').textContent, 'Error');
                assert.equal(game.node('again').textContent, 'Retry');
                await game.node('again').fire('click');
                await flush();
            }
            assert.equal(game.starts().length, 1, 'retry does not start another run');
            assert.equal(game.finishes().length, 2, 'retry sends a second finish');
            assert.deepEqual(game.finishes()[0], game.finishes()[1], 'retry sends same token and journal');
            assert.equal(game.node('reward').textContent, 'Points: 25', 'alreadyAccepted shows saved points');
            await game.node('again').fire('click');
            assert.equal(game.starts().length, 2, 'accepted result permits a new run');
        }
    }
};

async function record(deal, index) {
    const game = fixture({deal, answers: [{ok: false, reason: 'alreadyAccepted', points: 0}]});
    await play(game);
    const board = game.node('board');
    const cadence = [7, 16, 29, 53, 420][Math.floor(index / 3) % 5];
    const towardFirst = deal.platforms[1].x < 500 ? 'ArrowLeft' : 'ArrowRight';
    const awayFromFirst = towardFirst === 'ArrowLeft' ? 'ArrowRight' : 'ArrowLeft';
    const steer = (key) => {
        board.fire('keyup', 'ArrowLeft');
        board.fire('keyup', 'ArrowRight');
        board.fire('keydown', key);
    };
    steer(index % 2 ? towardFirst : awayFromFirst);
    for (let elapsed = cadence; game.node('overlay').hidden; elapsed += cadence) {
        if (elapsed - cadence < 600 && elapsed >= 600 && index % 4 === 1) { steer(awayFromFirst); }
        assert.ok(elapsed <= deal.durationMs + cadence, 'client eventually finishes');
        game.frame(elapsed);
        await game.time(elapsed);
    }
    await game.time(Math.max(3000, deal.durationMs) + cadence);
    const [, payload] = game.finishes()[0];
    const journal = JSON.parse(new URLSearchParams(payload).get('moves'));
    const stats = game.stats();
    assert.ok(journal.at(-1)[1] <= stats.runMs, 'journal stops at the last physics step');
    return {journal, stats};
}

(async () => {
    const names = process.argv.slice(2);
    if (names[0] === '--replays') {
        const deals = JSON.parse(fs.readFileSync(0, 'utf8'));
        const replays = [];
        for (const [index, deal] of deals.entries()) { replays.push(await record(deal, index)); }
        console.log(JSON.stringify(replays));
        return;
    }
    for (const name of names.length ? names : Object.keys(scenarios)) {
        await scenarios[name]();
        console.log('PASS: ' + name);
    }
})().catch(error => {
    console.error('FAIL: ' + error.message);
    process.exitCode = 1;
});
