"""Node scenarios for hollywool-engage-match3.js finish error handling and resend (J9).

Runs the real match3 engine, shared api helper and match3 page script in Node with a
minimal DOM and Phaser stub. Verifies that 200..499 JSON answers with ok === false and a
known refusal reason count as refusals (including 403 origin), alreadyAccepted shows the
saved result, and 500+, <200, non-JSON, non-boolean ok, unknown reason or network failures
show the error text and retry button resending the exact same token and journal without
automatic retries.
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
MATCH3_JS = PUBLIC_DIR / "hollywool-engage-match3.js"

HARNESS = r"""
const fs = require('fs');
const vm = require('vm');

const apiPath = process.argv[2];
const enginePath = process.argv[3];
const match3Path = process.argv[4];
const scenario = process.argv[5];

function makeEl(attrs) {
    const listeners = {};
    return {
        attrs: Object.assign({}, attrs || {}),
        textContent: '',
        hidden: false,
        disabled: false,
        style: {},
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
        click() {
            if (this.disabled) {
                return;
            }
            (listeners.click || []).forEach((fn) => fn({}));
        },
        dispatch(type, event) {
            (listeners[type] || []).forEach((fn) => fn(event || {}));
        },
        getBoundingClientRect() {
            return { left: 0, top: 0, width: 480, height: 480 };
        }
    };
}

function makeRoot() {
    const els = {
        '[data-hw-engage-match3-board]': makeEl(),
        '[data-hw-engage-match3-units]': makeEl(),
        '[data-hw-engage-match3-gain]': makeEl(),
        '[data-hw-engage-match3-time]': makeEl(),
        '[data-hw-engage-match3-time-fill]': makeEl(),
        '[data-hw-engage-match3-play]': makeEl(),
        '[data-hw-engage-match3-result]': makeEl(),
        '[data-hw-engage-match3-retry]': makeEl(),
        '[data-hw-engage-match3-again]': makeEl(),
    };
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

function cellClientPos(index) {
    const row = Math.floor(index / 8);
    const col = index % 8;
    const step = 60;
    return {
        clientX: 1 + col * step + 29,
        clientY: 1 + row * step + 29,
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

async function flush() {
    for (let i = 0; i < 8; i++) {
        await Promise.resolve();
    }
}

async function run() {
    const { root, els } = makeRoot();
    const fetchLog = [];
    const responses = [];
    const timeouts = [];
    let intervalFn = null;
    let fakeNow = 100000;
    const canvas = makeEl();

    const token = 'a'.repeat(64);
    const seed = 424242;

    if (scenario === 'status503') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ ok: true, status: 503, body: { ok: false, reason: 'awardingOff' } });
        responses.push({ ok: true, status: 200, body: { ok: true, points: 25, stats: { units: 6, cascades: 1, valid: 1 } } });
    } else if (scenario === 'alreadyAccepted') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ ok: true, status: 200, body: { ok: false, reason: 'alreadyAccepted', points: 42, stats: { units: 18, cascades: 3, valid: 5 } } });
    } else if (scenario === 'networkError') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ reject: new Error('network down') });
        responses.push({ ok: true, status: 200, body: { ok: true, points: 15, stats: { units: 3, cascades: 1, valid: 1 } } });
    } else if (scenario === 'nonJson200') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ ok: true, status: 200, nonJson: true });
    } else if (scenario === 'unknownReason') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ ok: true, status: 200, body: { ok: false, reason: 'mysteryReason' } });
    } else if (scenario === 'nonBooleanOk') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ ok: true, status: 200, body: { ok: 'false', reason: 'awardingOff' } });
    } else if (scenario === 'status199') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ ok: true, status: 199, body: { ok: false, reason: 'awardingOff' } });
    } else if (scenario === 'refusal200') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ ok: true, status: 200, body: { ok: false, reason: 'awardingOff' } });
    } else if (scenario === 'origin403') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ ok: true, status: 403, body: { ok: false, reason: 'origin' } });
    } else if (scenario === 'origin403Fallback') {
        root.attrs['data-text-origin-denied'] = '';
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ ok: true, status: 403, body: { ok: false, reason: 'origin' } });
    } else if (scenario === 'status403OkTrue') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ ok: true, status: 403, body: { ok: true, points: 10, stats: { units: 3, cascades: 1, valid: 1 } } });
    } else if (scenario === 'retryInFlight') {
        responses.push({ ok: true, status: 200, body: { ok: true, token, minSeconds: 0, deal: { seed, durationMs: 1000 } } });
        responses.push({ reject: new Error('network down') });
        responses.push({ deferred: true });
        responses.push({ ok: true, status: 200, body: { ok: true, token: 'b'.repeat(64), minSeconds: 0, deal: { seed, durationMs: 1000 } } });
    }

    const FakeDate = class extends Date {
        static now() {
            return fakeNow;
        }
    };

    const makeGraphics = () => ({
        setPosition() {},
        clear() {},
        fillStyle() {},
        fillRoundedRect() {},
        lineStyle() {},
        strokeRoundedRect() {},
        fillPoints() {},
        strokeCircle() {},
    });

    const Phaser = {
        AUTO: 0,
        GAMES: [],
        Scene: function Scene() {},
        Class: function (def) {
            function Ctor() {
                def.initialize.call(this);
            }
            Ctor.prototype.create = def.create;
            return Ctor;
        },
        Game: function (cfg) {
            this.canvas = canvas;
            const sc = cfg.scene;
            sc.add = { graphics: makeGraphics };
            sc.tweens = null;
            setTimeout(() => {}, 0);
            this._scene = sc;
            queueMicrotask(() => sc.create());
        },
    };

    const deferredFinishes = [];
    const win = {
        Phaser,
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
    };
    sandbox.globalThis = sandbox;
    win.window = win;

    vm.runInNewContext(fs.readFileSync(apiPath, 'utf8'), sandbox);
    vm.runInNewContext(fs.readFileSync(enginePath, 'utf8'), sandbox);
    vm.runInNewContext(fs.readFileSync(match3Path, 'utf8'), sandbox);

    await flush();

    els['[data-hw-engage-match3-play]'].click();
    await flush();

    const [a, b] = findValidSwap(win.HwMatch3, seed);
    fakeNow += 200;
    canvas.dispatch('pointerdown', cellClientPos(a));
    canvas.dispatch('pointerdown', cellClientPos(b));

    fakeNow += 1000;
    intervalFn();
    await flush();

    const afterFirstFinish = {
        result: els['[data-hw-engage-match3-result]'].textContent,
        retryHidden: els['[data-hw-engage-match3-retry]'].hidden,
        retryDisabled: els['[data-hw-engage-match3-retry]'].disabled,
        againHidden: els['[data-hw-engage-match3-again]'].hidden,
        againDisabled: els['[data-hw-engage-match3-again]'].disabled,
        timeoutsCount: timeouts.length,
        finishCalls: fetchLog.filter((c) => c.url.endsWith('/finish')),
    };

    let afterRetry = null;
    if (scenario === 'status503' || scenario === 'networkError') {
        els['[data-hw-engage-match3-retry]'].click();
        await flush();
        afterRetry = {
            result: els['[data-hw-engage-match3-result]'].textContent,
            retryHidden: els['[data-hw-engage-match3-retry]'].hidden,
            againHidden: els['[data-hw-engage-match3-again]'].hidden,
            finishCalls: fetchLog.filter((c) => c.url.endsWith('/finish')),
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
            result: els['[data-hw-engage-match3-result]'].textContent,
        };
        els['[data-hw-engage-match3-again]'].click();
        await flush();
        retryInFlight = {
            againDuringRetry,
            startCountAfterClick,
            afterResolve,
            startCountAfterSecondStart: fetchLog.filter((c) => c.url.endsWith('/start')).length,
            newGameResult: els['[data-hw-engage-match3-result]'].textContent,
        };
    }

    console.log(JSON.stringify({ afterFirstFinish, afterRetry, retryInFlight }));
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
    needle1 = "            finishing = true;\n            againBtn.disabled = true;"
    needle2 = "            if (finishing) {\n                return;\n            }"
    assert original.count(needle1) == 1 and original.count(needle2) == 1
    mutated = tmp_path / "hollywool-engage-match3-mutated-again.js"
    broken = original.replace(needle1, "            finishing = false;\n            againBtn.disabled = false;")
    broken = broken.replace(needle2, "            if (false) {\n                return;\n            }")
    mutated.write_text(broken, encoding="utf-8")
    report = run_match3_scenario(tmp_path, "retryInFlight", match3_path=mutated)
    info = report["retryInFlight"]
    assert info["againDuringRetry"]["againDisabled"] is False or info["startCountAfterClick"] > 1
