"""Node scenarios for hollywool-engage-match3.js finish error handling and resend (J9).

Runs the real match3 engine, shared api helper, the REAL shared HwGameShell
platform script and the match3 page script in Node with a minimal DOM and a
faithful PIXI stub (the shell only needs Application.init, canvas, stage and
ticker, plus Container/Graphics/Sprite classes). Verifies that 200..499 JSON
answers with ok === false and a known refusal reason count as refusals
(including 403 origin), alreadyAccepted shows the saved result, and 500+, <200,
non-JSON, non-boolean ok, unknown reason or network failures show the error
text and retry button resending the exact same token and journal without
automatic retries. Extra scenarios cover drag-to-swap through the real input
manager, a v2 level deal with boosters (and refusal once the stock is spent),
the mute button toggle and the capped: true finish message.
"""

from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PUBLIC_DIR = ROOT / "shopware/custom/plugins/HollywoolEngage/src/Resources/public"
API_JS = PUBLIC_DIR / "hollywool-engage-api.js"
ENGINE_JS = PUBLIC_DIR / "hollywool-engage-match3-engine.js"
SHELL_JS = PUBLIC_DIR / "hollywool-engage-shell.js"
MATCH3_JS = PUBLIC_DIR / "hollywool-engage-match3.js"

HARNESS = r"""
const fs = require('fs');
const vm = require('vm');

const apiPath = process.argv[2];
const enginePath = process.argv[3];
const shellPath = process.argv[4];
const match3Path = process.argv[5];
const scenario = process.argv[6];

function makeEl(attrs, tagName) {
    const listeners = {};
    const children = [];
    const el = {
        attrs: Object.assign({}, attrs || {}),
        children,
        tagName: tagName || 'DIV',
        textContent: '',
        hidden: false,
        disabled: false,
        style: { setProperty() {} },
        parentNode: null,
        value: '',
        clientWidth: 480,
        clientHeight: 480,
        scrollWidth: 480,
        scrollLeft: 0,
        getAttribute(name) {
            return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null;
        },
        setAttribute(name, value) {
            this.attrs[name] = String(value);
        },
        addEventListener(type, fn) {
            listeners[type] = listeners[type] || [];
            listeners[type].push(fn);
        },
        removeEventListener(type, fn) {
            listeners[type] = (listeners[type] || []).filter((kept) => kept !== fn);
        },
        click() {
            if (this.disabled) {
                return;
            }
            (listeners.click || []).forEach((fn) => fn({}));
        },
        dispatch(type, event) {
            (listeners[type] || []).forEach((fn) => fn(event || {}));
        },
        appendChild(child) {
            child.parentNode = this;
            children.push(child);
            return child;
        },
        removeChild(child) {
            const at = children.indexOf(child);
            if (at >= 0) {
                children.splice(at, 1);
            }
            child.parentNode = null;
            return child;
        },
        focus() {},
        setPointerCapture() {},
        getBoundingClientRect() {
            return { left: 0, top: 0, width: 480, height: 480 };
        },
    };
    return el;
}

function makeRoot() {
    const els = {
        '[data-hw-engage-match3-board]': makeEl({ role: 'group' }, 'DIV'),
        '[data-hw-engage-match3-reward]': makeEl(),
        '[data-hw-engage-match3-gain]': makeEl(),
        '[data-hw-engage-match3-time]': makeEl(),
        '[data-hw-engage-match3-time-fill]': makeEl(),
        '[data-hw-engage-match3-play]': makeEl({}, 'BUTTON'),
        '[data-hw-engage-match3-level]': makeEl({}, 'FIELDSET'),
        '[data-hw-engage-match3-moves]': makeEl(),
        '[data-hw-engage-match3-target]': makeEl(),
        '[data-hw-engage-match3-stars]': makeEl(),
        '[data-hw-engage-match3-mute]': makeEl({}, 'BUTTON'),
        '[data-hw-engage-match3-announce]': makeEl(),
        '[data-hw-engage-match3-result]': makeEl(),
        '[data-hw-engage-match3-retry]': makeEl({}, 'BUTTON'),
        '[data-hw-engage-match3-again]': makeEl({}, 'BUTTON'),
        '[data-hw-engage-match3-booster="hammer"]': makeEl({}, 'BUTTON'),
        '[data-hw-engage-match3-booster="shuffle"]': makeEl({}, 'BUTTON'),
        '[data-hw-engage-match3-booster="extraMoves"]': makeEl({}, 'BUTTON'),
    };
    els['[data-hw-engage-match3-level]'].querySelector = () => ({ value: '1' });
    els['[data-hw-engage-match3-retry]'].hidden = true;
    els['[data-hw-engage-match3-again]'].hidden = true;

    const root = makeEl({
        'data-hw-engage-game': 'match3',
        'data-start': '/account/club/games/match3/start',
        'data-finish': '/account/club/games/match3/finish',
        'data-duration': '1000',
        'data-text-hud-units': 'Units %d',
        'data-text-hud-time': 'Time %d',
        'data-text-result': 'U:%d C:%d V:%d',
        'data-text-result-points': 'PTS:%d',
        'data-text-result-zero': 'PTS:0',
        'data-text-capped': 'Capped text',
        'data-text-level': 'Level',
        'data-text-moves-left': 'Moves: %d',
        'data-text-progress': 'Scored %d of %d',
        'data-text-matched': 'Match made.',
        'data-text-stars': 'Stars: %d',
        'data-text-booster-hammer': 'Hammer',
        'data-text-booster-shuffle': 'Shuffle',
        'data-text-booster-extra-moves': 'Extra moves',
        'data-text-sound-mute': 'Mute sounds',
        'data-text-sound-unmute': 'Unmute sounds',
        'data-text-cell-status': 'Row %d, column %d: %s',
        'data-text-cell-selected': 'Selected row %d, column %d: %s',
        'data-text-tile1': 'Red yarn',
        'data-text-tile2': 'Blue yarn',
        'data-text-tile3': 'Green yarn',
        'data-text-tile4': 'Orange yarn',
        'data-text-tile5': 'Purple yarn',
        'data-text-tile6': 'Gold yarn',
        'data-text-awarding-off': 'Awarding off text',
        'data-text-already-accepted': 'Already accepted text',
        'data-text-too-fast': 'Too fast text',
        'data-text-origin-denied': 'Origin denied text',
        'data-text-origin': 'Origin fallback text',
        'data-text-error': 'Network error text',
    });
    root.querySelector = (sel) => els[sel] || null;
    return { root, els };
}

let boardSize = 8;
let boardCellSize = 58;

function cellClientPos(index) {
    const row = Math.floor(index / boardSize);
    const col = index % boardSize;
    const step = boardCellSize + 2;
    return {
        clientX: 1 + col * step + boardCellSize / 2,
        clientY: 1 + row * step + boardCellSize / 2,
    };
}

function findValidSwap(HwMatch3, seed) {
    const gen = HwMatch3.generate(seed);
    for (let i = 0; i < 64; i++) {
        const row = Math.floor(i / 8);
        const col = i % 8;
        const neighbors = [];
        if (col + 1 < 8) neighbors.push(i + 1);
        if (row + 1 < 8) neighbors.push(i + 8);
        for (const n of neighbors) {
            if (HwMatch3.play(gen.board, gen.state, i, n) !== null) {
                return [i, n];
            }
        }
    }
    throw new Error('no valid move for seed');
}

function findValidSwapV2(HwMatch3, seed, levelId) {
    const gen = HwMatch3.generateV2(seed, levelId);
    for (let i = 0; i < gen.board.length; i++) {
        const row = Math.floor(i / gen.size);
        const col = i % gen.size;
        const neighbors = [];
        if (col + 1 < gen.size) neighbors.push(i + 1);
        if (row + 1 < gen.size) neighbors.push(i + gen.size);
        for (const n of neighbors) {
            if (HwMatch3.playV2(gen.board, gen.specials, gen.state, gen.size, gen.kinds, i, n) !== null) {
                return [i, n];
            }
        }
    }
    throw new Error('no valid v2 move for seed');
}

async function flush() {
    for (let i = 0; i < 12; i++) {
        await Promise.resolve();
    }
}

async function run() {
    const { root, els } = makeRoot();
    const fetchLog = [];
    const responses = [];
    const timeouts = [];
    const winListeners = {};
    let intervalFn = null;
    let fakeNow = 100000;
    const canvas = makeEl({}, 'CANVAS');

    const token = 'a'.repeat(64);
    const seed = 424242;
    const v1Deal = { seed, durationMs: 1000 };
    const v2Deal = {
        rulesVersion: 2,
        levelId: 1,
        size: 6,
        kinds: 5,
        movesLimit: 20,
        targetUnits: 24,
        stars: [24, 33, 42],
        boosters: { hammer: 1, shuffle: 1, extraMoves: 1 },
        durationMs: 1000,
        seed,
    };

    if (scenario === 'status503') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 503, body: { ok: false, reason: 'awardingOff' } });
        responses.push({ ok: true, status: 200, body: { ok: true, points: 25, stats: { units: 6, cascades: 1, valid: 1 } } });
    } else if (scenario === 'alreadyAccepted') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 200, body: { ok: false, reason: 'alreadyAccepted', points: 42, stats: { units: 18, cascades: 3, valid: 5 } } });
    } else if (scenario === 'networkError') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ reject: new Error('network down') });
        responses.push({ ok: true, status: 200, body: { ok: true, points: 15, stats: { units: 3, cascades: 1, valid: 1 } } });
    } else if (scenario === 'nonJson200') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 200, nonJson: true });
    } else if (scenario === 'unknownReason') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 200, body: { ok: false, reason: 'mysteryReason' } });
    } else if (scenario === 'nonBooleanOk') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 200, body: { ok: 'false', reason: 'awardingOff' } });
    } else if (scenario === 'status199') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 199, body: { ok: false, reason: 'awardingOff' } });
    } else if (scenario === 'refusal200') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 200, body: { ok: false, reason: 'awardingOff' } });
    } else if (scenario === 'origin403') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 403, body: { ok: false, reason: 'origin' } });
    } else if (scenario === 'origin403Fallback') {
        root.attrs['data-text-origin-denied'] = '';
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 403, body: { ok: false, reason: 'origin' } });
    } else if (scenario === 'status403OkTrue') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 403, body: { ok: true, points: 10, stats: { units: 3, cascades: 1, valid: 1 } } });
    } else if (scenario === 'retryInFlight') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ reject: new Error('network down') });
        responses.push({ deferred: true });
        responses.push({ ok: true, status: 200, body: { ok: true, token: 'b'.repeat(64), minSeconds: 0, deal: v1Deal } });
    } else if (scenario === 'dragSwap') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 200, body: { ok: true, points: 25, stats: { units: 6, cascades: 1, valid: 1 } } });
    } else if (scenario === 'v2Boosters') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v2Deal } });
        responses.push({ ok: true, status: 200, body: { ok: true, points: 30, stats: { units: 9, cascades: 2, valid: 1 } } });
    } else if (scenario === 'muteToggle') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
    } else if (scenario === 'cappedMessage') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: v1Deal } });
        responses.push({ ok: true, status: 200, body: { ok: true, points: 25, stats: { units: 6, cascades: 1, valid: 1 }, capped: true } });
    }

    const FakeDate = class extends Date {
        static now() {
            return fakeNow;
        }
    };

    // A faithful minimal PixiJS v8 stub: the shell stage host needs Application
    // with an async init, canvas, stage and ticker; the game needs Container,
    // Graphics, Sprite and Texture.from. Every drawing method is a no-op.
    class Container {
        constructor() {
            this.children = [];
            this.x = 0;
            this.y = 0;
            this.alpha = 1;
            this.visible = true;
        }
        addChild(child) {
            this.children.push(child);
            return child;
        }
        addChildAt(child, index) {
            this.children.splice(index, 0, child);
            return child;
        }
        destroy() {
            this.children = [];
        }
    }
    class Graphics extends Container {
        clear() {}
        fillStyle() {}
        roundRect() {}
        fill() {}
        circle() {}
        star() {}
        moveTo() {}
        lineTo() {}
        stroke() {}
    }
    class Sprite extends Container {
        constructor() {
            super();
            this.anchor = { set() {} };
        }
    }
    class Application {
        constructor() {
            this.canvas = canvas;
            this.stage = new Container();
            this.ticker = { add() {}, stop() {}, start() {} };
            this.renderer = { resize() {} };
        }
        async init() {}
        destroy() {}
    }
    const PIXI = {
        Container: Container,
        Graphics: Graphics,
        Sprite: Sprite,
        Texture: { from: () => ({}) },
        Application: Application,
    };

    const deferredFinishes = [];
    const win = {
        PIXI,
        matchMedia: () => ({ matches: true }),
        setInterval(fn) {
            intervalFn = fn;
            return 1;
        },
        clearInterval() {
            intervalFn = null;
        },
        setTimeout(fn, ms) {
            timeouts.push({ fn, ms });
            return timeouts.length;
        },
        clearTimeout() {},
        addEventListener(type, fn) {
            winListeners[type] = winListeners[type] || [];
            winListeners[type].push(fn);
        },
        removeEventListener(type, fn) {
            winListeners[type] = (winListeners[type] || []).filter((kept) => kept !== fn);
        },
        fetch(url, init) {
            const bodyObj = {};
            if (init && init.body && typeof init.body.forEach === 'function') {
                init.body.forEach((v, k) => {
                    bodyObj[k] = v;
                });
            }
            fetchLog.push({ url, body: bodyObj });
            const next = responses.shift();
            if (!next) {
                return Promise.reject(new Error('unexpected fetch'));
            }
            if (next.deferred) {
                return new Promise((resolve) => {
                    deferredFinishes.push(resolve);
                });
            }
            if (next.reject) {
                return Promise.reject(next.reject);
            }
            return Promise.resolve({
                status: next.status,
                json() {
                    if (next.nonJson) {
                        return Promise.reject(new Error('invalid json'));
                    }
                    return Promise.resolve(next.body);
                },
            });
        },
    };

    const sandbox = {
        window: win,
        document: {
            querySelectorAll(sel) {
                return sel === '[data-hw-engage-game="match3"]' ? [root] : [];
            },
            createElement(tag) {
                return makeEl({}, String(tag || 'span').toUpperCase());
            },
            addEventListener() {},
            removeEventListener() {},
            hidden: false,
            body: makeEl({}, 'BODY'),
        },
        URLSearchParams,
        Date: FakeDate,
        Number,
        Math,
        JSON,
        String,
        Boolean,
        Array,
        Object,
        Error,
        Promise,
        Set,
        Map,
        setTimeout: (fn, ms) => win.setTimeout(fn, ms),
        clearTimeout: () => {},
    };
    sandbox.globalThis = sandbox;
    win.window = win;

    vm.runInNewContext(fs.readFileSync(apiPath, 'utf8'), sandbox);
    vm.runInNewContext(fs.readFileSync(enginePath, 'utf8'), sandbox);
    vm.runInNewContext(fs.readFileSync(shellPath, 'utf8'), sandbox);
    vm.runInNewContext(fs.readFileSync(match3Path, 'utf8'), sandbox);

    await flush();

    els['[data-hw-engage-match3-play]'].click();
    await flush();

    let pointerId = 41;
    function tapCell(index) {
        const pos = cellClientPos(index);
        const pid = pointerId++;
        canvas.dispatch('pointerdown', { pointerId: pid, button: 0, clientX: pos.clientX, clientY: pos.clientY });
        canvas.dispatch('pointerup', { pointerId: pid, button: 0, clientX: pos.clientX, clientY: pos.clientY });
    }
    function dragCell(index, targetIndex) {
        const from = cellClientPos(index);
        const to = cellClientPos(targetIndex);
        const pid = pointerId++;
        canvas.dispatch('pointerdown', { pointerId: pid, button: 0, clientX: from.clientX, clientY: from.clientY });
        canvas.dispatch('pointermove', { pointerId: pid, button: 0, clientX: to.clientX, clientY: to.clientY });
        canvas.dispatch('pointerup', { pointerId: pid, button: 0, clientX: to.clientX, clientY: to.clientY });
    }
    function finishCalls() {
        return fetchLog.filter((c) => c.url.endsWith('/finish'));
    }

    const extra = {};
    let swap = null;

    if (scenario === 'v2Boosters') {
        boardSize = 6;
        boardCellSize = 78;
        extra.levelValue = els['[data-hw-engage-match3-level]'].querySelector('input:checked').value;
        extra.movesAtStart = els['[data-hw-engage-match3-moves]'].textContent;
        extra.targetAtStart = els['[data-hw-engage-match3-target]'].textContent;
        swap = findValidSwapV2(win.HwMatch3, seed, 1);
        fakeNow += 200;
        tapCell(swap[0]);
        tapCell(swap[1]);
        extra.movesAfterSwap = els['[data-hw-engage-match3-moves]'].textContent;
        els['[data-hw-engage-match3-booster="shuffle"]'].click();
        els['[data-hw-engage-match3-booster="extraMoves"]'].click();
        extra.movesAfterExtra = els['[data-hw-engage-match3-moves]'].textContent;
        fakeNow += 200;
        els['[data-hw-engage-match3-booster="hammer"]'].click();
        tapCell(7);
        // A spent booster refuses a second use without touching the journal.
        els['[data-hw-engage-match3-booster="shuffle"]'].click();
        els['[data-hw-engage-match3-booster="extraMoves"]'].click();
        els['[data-hw-engage-match3-booster="hammer"]'].click();
        extra.boosterDisabled = {
            hammer: els['[data-hw-engage-match3-booster="hammer"]'].disabled,
            shuffle: els['[data-hw-engage-match3-booster="shuffle"]'].disabled,
            extraMoves: els['[data-hw-engage-match3-booster="extraMoves"]'].disabled,
        };
        extra.boosterHidden = {
            hammer: els['[data-hw-engage-match3-booster="hammer"]'].hidden,
        };
    } else if (scenario === 'dragSwap') {
        swap = findValidSwap(win.HwMatch3, seed);
        fakeNow += 200;
        dragCell(swap[0], swap[1]);
    } else if (scenario === 'muteToggle') {
        fakeNow += 200;
        swap = findValidSwap(win.HwMatch3, seed);
        els['[data-hw-engage-match3-mute]'].click();
        extra.firstPressed = els['[data-hw-engage-match3-mute]'].getAttribute('data-active');
        extra.firstLabel = els['[data-hw-engage-match3-mute]'].getAttribute('aria-label');
        els['[data-hw-engage-match3-mute]'].click();
        extra.secondPressed = els['[data-hw-engage-match3-mute]'].getAttribute('data-active');
        extra.secondLabel = els['[data-hw-engage-match3-mute]'].getAttribute('aria-label');
    } else if (scenario !== 'muteToggle') {
        swap = findValidSwap(win.HwMatch3, seed);
        fakeNow += 200;
        tapCell(swap[0]);
        tapCell(swap[1]);
    }

    if (scenario !== 'muteToggle') {
        fakeNow += 1000;
        intervalFn();
        await flush();
    }

    extra.swap = swap;
    extra.gainText = els['[data-hw-engage-match3-gain]'].textContent;
    if (finishCalls().length) {
        extra.finishMoves = JSON.parse(finishCalls()[0].body.moves);
        extra.startBody = fetchLog.filter((c) => c.url.endsWith('/start'))[0].body;
    }

    const afterFirstFinish = {
        result: [els['[data-hw-engage-match3-result]'].textContent, els['[data-hw-engage-match3-reward]'].textContent].filter(Boolean).join(' '),
        retryHidden: els['[data-hw-engage-match3-retry]'].hidden,
        retryDisabled: els['[data-hw-engage-match3-retry]'].disabled,
        againHidden: els['[data-hw-engage-match3-again]'].hidden,
        againDisabled: els['[data-hw-engage-match3-again]'].disabled,
        timeoutsCount: timeouts.length,
        finishCalls: finishCalls(),
    };

    let afterRetry = null;
    if (scenario === 'status503' || scenario === 'networkError') {
        els['[data-hw-engage-match3-retry]'].click();
        await flush();
        afterRetry = {
            result: [els['[data-hw-engage-match3-result]'].textContent, els['[data-hw-engage-match3-reward]'].textContent].filter(Boolean).join(' '),
            retryHidden: els['[data-hw-engage-match3-retry]'].hidden,
            againHidden: els['[data-hw-engage-match3-again]'].hidden,
            finishCalls: finishCalls(),
        };
    }

    let retryInFlight = null;
    if (scenario === 'retryInFlight') {
        els['[data-hw-engage-match3-retry]'].click();
        await flush();
        const againDuringRetry = {
            againDisabled: els['[data-hw-engage-match3-again]'].disabled,
            startCountBeforeClick: fetchLog.filter((c) => c.url.endsWith('/start')).length,
        };
        els['[data-hw-engage-match3-again]'].click();
        await flush();
        const startCountAfterClick = fetchLog.filter((c) => c.url.endsWith('/start')).length;
        deferredFinishes[0]({
            status: 200,
            json: () => Promise.resolve({ ok: true, points: 77, stats: { units: 12, cascades: 2, valid: 3 } }),
        });
        await flush();
        const afterResolve = {
            againDisabled: els['[data-hw-engage-match3-again]'].disabled,
            result: [els['[data-hw-engage-match3-result]'].textContent, els['[data-hw-engage-match3-reward]'].textContent].filter(Boolean).join(' '),
        };
        els['[data-hw-engage-match3-again]'].click();
        await flush();
        retryInFlight = {
            againDuringRetry,
            startCountAfterClick,
            afterResolve,
            startCountAfterSecondStart: fetchLog.filter((c) => c.url.endsWith('/start')).length,
            newGameResult: [els['[data-hw-engage-match3-result]'].textContent, els['[data-hw-engage-match3-reward]'].textContent].filter(Boolean).join(' '),
        };
    }

    console.log(JSON.stringify({ afterFirstFinish, afterRetry, retryInFlight, extra }));
}

run().catch((err) => {
    console.error(err);
    process.exit(1);
});
"""


def run_match3_scenario(tmp_path: Path, scenario: str, match3_path: Path | None = None) -> dict:
    if shutil.which("node") is None:
        pytest.fail("node is required for the match3 js scenario (missing node is a FAIL)")
    harness = tmp_path / f"match3_{scenario}.js"
    harness.write_text(HARNESS, encoding="utf-8")
    done = subprocess.run(
        [
            "node",
            str(harness),
            str(API_JS),
            str(ENGINE_JS),
            str(SHELL_JS),
            str(match3_path or MATCH3_JS),
            scenario,
        ],
        capture_output=True,
        text=True,
        timeout=60,
        check=False,
    )
    assert done.returncode == 0, f"node harness failed: {done.stdout}\n{done.stderr}"
    lines = [line for line in done.stdout.splitlines() if line.strip()]
    assert lines, "node harness produced no output"
    return json.loads(lines[-1])


def test_j9_status_503_shows_error_and_retry_resends_same_token_and_journal(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "status503")
    first = report["afterFirstFinish"]
    assert first["result"] == "Network error text"
    assert first["retryHidden"] is False
    assert first["retryDisabled"] is False
    assert first["againHidden"] is False
    assert first["againDisabled"] is False
    assert first["timeoutsCount"] == 0
    assert len(first["finishCalls"]) == 1

    retry = report["afterRetry"]
    assert len(retry["finishCalls"]) == 2
    assert retry["finishCalls"][0]["body"] == retry["finishCalls"][1]["body"]
    assert retry["finishCalls"][0]["body"]["token"] == "a" * 64
    assert json.loads(retry["finishCalls"][0]["body"]["moves"]) != []
    assert "PTS:25" in retry["result"]
    assert retry["retryHidden"] is True


def test_j9_already_accepted_200_shows_saved_result(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "alreadyAccepted")
    first = report["afterFirstFinish"]
    assert first["result"] == "U:18 C:3 V:5 PTS:42"
    assert first["retryHidden"] is True
    assert first["againHidden"] is False


def test_j9_network_error_behaves_like_503(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "networkError")
    first = report["afterFirstFinish"]
    assert first["result"] == "Network error text"
    assert first["retryHidden"] is False
    assert first["retryDisabled"] is False
    assert first["timeoutsCount"] == 0

    retry = report["afterRetry"]
    assert len(retry["finishCalls"]) == 2
    assert retry["finishCalls"][0]["body"] == retry["finishCalls"][1]["body"]
    assert "PTS:15" in retry["result"]
    assert retry["retryHidden"] is True


@pytest.mark.parametrize("scenario", ["nonJson200", "unknownReason", "nonBooleanOk", "status199"])
def test_j9_non_refusal_answers_show_error_and_retry(tmp_path: Path, scenario: str) -> None:
    report = run_match3_scenario(tmp_path, scenario)
    first = report["afterFirstFinish"]
    assert first["result"] == "Network error text"
    assert first["retryHidden"] is False
    assert first["retryDisabled"] is False
    assert first["timeoutsCount"] == 0


def test_j9_200_known_refusal_shows_reason_text_without_retry(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "refusal200")
    first = report["afterFirstFinish"]
    assert first["result"] == "Awarding off text"
    assert first["retryHidden"] is True
    assert first["againHidden"] is False


def test_j9_403_origin_shows_origin_denied_text_without_retry(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "origin403")
    first = report["afterFirstFinish"]
    assert first["result"] == "Origin denied text"
    assert first["result"] != "Network error text"
    assert first["retryHidden"] is True
    assert first["againHidden"] is False
    assert first["againDisabled"] is False
    assert first["timeoutsCount"] == 0


def test_j9_403_origin_falls_back_to_data_text_origin(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "origin403Fallback")
    first = report["afterFirstFinish"]
    assert first["result"] == "Origin fallback text"
    assert first["result"] != "Network error text"
    assert first["retryHidden"] is True
    assert first["againHidden"] is False
    assert first["againDisabled"] is False
    assert first["timeoutsCount"] == 0


def test_j9_403_with_ok_true_shows_error_and_retry(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "status403OkTrue")
    first = report["afterFirstFinish"]
    assert first["result"] == "Network error text"
    assert first["retryHidden"] is False
    assert first["retryDisabled"] is False
    assert first["timeoutsCount"] == 0


def test_j9_403_origin_mutation_reverts_200_299_turns_red(tmp_path: Path) -> None:
    original = MATCH3_JS.read_text(encoding="utf-8")
    needle = "var okStatus = status >= 200 && status < 500;"
    assert original.count(needle) == 1, "expected unique okStatus needle in match3 js"
    mutated = tmp_path / "hollywool-engage-match3-mutated-299.js"
    mutated.write_text(
        original.replace(needle, "var okStatus = status >= 200 && status <= 299;"),
        encoding="utf-8",
    )
    report = run_match3_scenario(tmp_path, "origin403", match3_path=mutated)
    first = report["afterFirstFinish"]
    assert first["result"] != "Origin denied text" or first["retryHidden"] is False


def test_j9_retry_in_flight_blocks_play_again_until_finish_resolves(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "retryInFlight")
    info = report["retryInFlight"]
    assert info["againDuringRetry"]["againDisabled"] is True
    assert info["againDuringRetry"]["startCountBeforeClick"] == 1
    assert info["startCountAfterClick"] == 1
    assert info["afterResolve"]["againDisabled"] is False
    assert "PTS:77" in info["afterResolve"]["result"]
    assert info["startCountAfterSecondStart"] == 2
    assert info["newGameResult"] == ""


def test_j9_retry_in_flight_mutation_active_again_button_turns_red(tmp_path: Path) -> None:
    original = MATCH3_JS.read_text(encoding="utf-8")
    needle1 = "      finishing = true;\n      againBtn.disabled = true;"
    needle2 = "      if (starting || finishing || playing) { return; }"
    assert original.count(needle1) == 1 and original.count(needle2) == 1
    mutated = tmp_path / "hollywool-engage-match3-mutated-again.js"
    broken = original.replace(needle1, "            finishing = false;\n            againBtn.disabled = false;")
    broken = broken.replace(needle2, "            if (false) {\n                return;\n            }")
    mutated.write_text(broken, encoding="utf-8")
    report = run_match3_scenario(tmp_path, "retryInFlight", match3_path=mutated)
    info = report["retryInFlight"]
    assert info["againDuringRetry"]["againDisabled"] is False or info["startCountAfterClick"] > 1


def test_drag_to_swap_records_the_move(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "dragSwap")
    extra = report["extra"]
    first = report["afterFirstFinish"]
    swap = extra["swap"]
    assert swap is not None and len(swap) == 2
    assert len(first["finishCalls"]) == 1
    moves = extra["finishMoves"]
    assert moves == [[swap[0], swap[1], moves[0][2]]]
    assert moves[0][2] >= 0
    assert "PTS:25" in first["result"]
    assert extra["gainText"] == "Match made."


def test_v2_deal_drives_level_hud_and_boosters_with_stock_refusal(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "v2Boosters")
    extra = report["extra"]
    first = report["afterFirstFinish"]

    assert extra["levelValue"] == "1"
    assert extra["movesAtStart"] == "Moves: 20"
    assert extra["targetAtStart"] == "Scored 0 of 24"
    assert extra["movesAfterSwap"] == "Moves: 19"
    assert extra["movesAfterExtra"] == "Moves: 24"
    assert extra["startBody"] == {"level": "1"}

    moves = extra["finishMoves"]
    swap = extra["swap"]
    assert len(moves) == 4, f"expected one swap and three booster ops, got {moves}"
    assert moves[0][:2] == [swap[0], swap[1]]
    assert moves[1][:2] == [-2, 0]
    assert moves[2][:2] == [-3, 0]
    assert moves[3][:2] == [-1, 7]
    for entry in moves:
        assert len(entry) == 3 and entry[2] >= 0

    assert extra["boosterDisabled"] == {
        "hammer": True,
        "shuffle": True,
        "extraMoves": True,
    }
    assert extra["boosterHidden"] == {"hammer": False}
    assert "PTS:30" in first["result"]


def test_mute_button_toggles_state_and_label(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "muteToggle")
    extra = report["extra"]
    assert extra["firstPressed"] == "true"
    assert extra["firstLabel"] == "Unmute sounds"
    assert extra["secondPressed"] == "false"
    assert extra["secondLabel"] == "Mute sounds"


def test_capped_finish_message_appends_capped_text(tmp_path: Path) -> None:
    report = run_match3_scenario(tmp_path, "cappedMessage")
    first = report["afterFirstFinish"]
    assert first["result"] == "U:6 C:1 V:1 PTS:25\nCapped text"
    assert first["retryHidden"] is True
    assert first["againHidden"] is False
