"""The shared request helper hollywool-engage-api.js (order S6-C) runs in node.

The script is loaded with fake window.fetch and a fake root element, and the
harness asserts the request bodies, the non JSON answer shape and the reason
texts. Missing node or a nonzero harness exit is a FAIL, not a skip. The static
hygiene rules (no innerHTML, no external addresses) are checked on the file text.
"""

from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
API_REL = "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-api.js"

REASONS = [
    "originDenied",
    "origin",
    "notConfigured",
    "limit",
    "tooFast",
    "expired",
    "unknownSession",
    "alreadyAccepted",
    "badJournal",
    "badRequest",
    "awardingOff",
    "noEnergy",
    "notEnoughCoins",
    "energyFull",
]

HARNESS = r"""
const path = process.argv[1];
const journal = [[3, 7, 1200], [11, 2, 4500]];
const calls = [];
let answerBody = {ok: true};
let answerJson = true;
globalThis.window = {
    fetch: function (url, init) {
        calls.push({url: url, init: init});
        return Promise.resolve({
            status: 200,
            json: function () {
                if (!answerJson) {
                    return Promise.reject(new Error('no json'));
                }
                return Promise.resolve(answerBody);
            }
        });
    }
};
globalThis.URLSearchParams = URLSearchParams;
require(path);
const api = window.HwEngageApi;
const root = {
    attrs: {
        'data-start': '/start-here',
        'data-finish': '/finish-here',
        'data-text-error': 'outer text',
    },
    getAttribute: function (name) {
        if (name in this.attrs) {
            return this.attrs[name];
        }
        return null;
    }
};
for (const reason of REASON_LIST) {
    root.attrs['data-text-' + reason.replace(/[A-Z]/g, function (l) { return '-' + l.toLowerCase(); })] = 'text ' + reason;
}
const report = {calls: [], posts: {}, reasons: {}, nonJsonBody: null};
const started = api.start(root);
report.posts.startUrl = calls[0].url;
report.posts.startMethod = calls[0].init.method;
report.posts.startCredentials = calls[0].init.credentials;
report.posts.startHeaders = calls[0].init.headers;
report.posts.startBody = String(calls[0].init.body);
const finished = api.finish(root, 't'.repeat(64), journal);
report.posts.finishUrl = calls[1].url;
report.posts.finishToken = calls[1].init.body.get('token');
report.posts.finishMovesRaw = calls[1].init.body.get('moves');
report.posts.finishMovesParsed = JSON.parse(calls[1].init.body.get('moves'));
report.posts.finishHeaders = calls[1].init.headers;
report.posts.startWaited = started !== undefined && typeof started.then === 'function';
report.posts.finishWaited = finished !== undefined && typeof finished.then === 'function';
for (const reason of REASON_LIST) {
    report.reasons[reason] = api.reasonText(root, {ok: false, reason: reason});
}
report.reasons.origin = api.reasonText(root, {ok: false, reason: 'origin'});
report.reasons.originPrefersDenied = api.reasonText({
    getAttribute: function (name) {
        const map = {
            'data-text-origin-denied': 'denied text',
            'data-text-origin': 'origin text',
            'data-text-error': 'outer text'
        };
        return map[name] ?? null;
    }
}, {ok: false, reason: 'origin'});
report.reasons.originFallsBackToOrigin = api.reasonText({
    getAttribute: function (name) {
        const map = {
            'data-text-origin-denied': '',
            'data-text-origin': 'origin text',
            'data-text-error': 'outer text'
        };
        return map[name] ?? null;
    }
}, {ok: false, reason: 'origin'});
report.reasons.originFallsBackToError = api.reasonText({
    getAttribute: function (name) {
        return ({'data-text-error': 'outer text'})[name] ?? null;
    }
}, {ok: false, reason: 'origin'});
report.reasons.originBoth = api.reasonText({
    getAttribute: function (name) {
        if (name === 'data-text-origin-denied') return 'text originDenied';
        if (name === 'data-text-origin') return 'text originFallback';
        if (name === 'data-text-error') return 'outer text';
        return null;
    }
}, {ok: false, reason: 'origin'});
report.reasons.originEmptyFirst = api.reasonText({
    getAttribute: function (name) {
        if (name === 'data-text-origin-denied') return '';
        if (name === 'data-text-origin') return 'text originFallback';
        if (name === 'data-text-error') return 'outer text';
        return null;
    }
}, {ok: false, reason: 'origin'});
report.reasons.originBothEmpty = api.reasonText({
    getAttribute: function (name) {
        if (name === 'data-text-origin-denied') return '';
        if (name === 'data-text-origin') return '';
        if (name === 'data-text-error') return 'outer text';
        return null;
    }
}, {ok: false, reason: 'origin'});
report.reasons.originOnly = api.reasonText({
    getAttribute: function (name) {
        if (name === 'data-text-origin') { return 'text originOnly'; }
        if (name === 'data-text-error') { return 'outer text'; }
        return null;
    }
}, {ok: false, reason: 'origin'});
report.reasons.unknown = api.reasonText(root, {ok: false, reason: 'somethingElse'});
report.reasons.noReason = api.reasonText(root, null);
report.originTexts = [
    {'data-text-origin-denied': 'denied text', 'data-text-error': 'outer text'},
    {'data-text-origin': 'origin text', 'data-text-error': 'outer text'},
    {'data-text-origin-denied': 'denied text', 'data-text-origin': 'origin text'},
    {'data-text-error': 'outer text'},
    {'data-text-origin-denied': '', 'data-text-origin': 'origin text'},
    {'data-text-origin': '', 'data-text-error': 'outer text'},
    {}
].map(function (attrs) {
    return api.reasonText({getAttribute: function (name) {
        return name in attrs ? attrs[name] : null;
    }}, {reason: 'origin'});
});
answerJson = false;
api.post('/plain', new URLSearchParams()).then(function (answer) {
    report.nonJsonBody = answer;
    report.reasonTextErrorMissing = api.reasonText({getAttribute: function () { return null; }}, {reason: 'tooFast'});
    console.log(JSON.stringify(report));
}).catch(function (error) {
    report.error = String(error);
    console.log(JSON.stringify(report));
});
"""


def test_api_js_static_hygiene() -> None:
    script = (ROOT / API_REL).read_text(encoding="utf-8")
    assert len(script) < 15000, "the shared script stays small"
    assert "innerHTML" not in script, "the shared script must build text only through textContent"
    assert "http://" not in script and "https://" not in script, "the shared script requests no foreign hosts"
    assert "XMLHttpRequest" in script, "the shared script marks its requests"


def _run_harness(tmp_path: Path, script_path: Path | None = None) -> dict:
    if shutil.which("node") is None:
        pytest.fail("node is required for the shared script test (node missing is a FAIL, not a skip)")
    if script_path is None:
        script_path = ROOT / API_REL
    program = HARNESS.replace("REASON_LIST", json.dumps(REASONS))
    program = program.replace("const path = process.argv[1];", f"const path = {json.dumps(str(script_path))};")
    harness = tmp_path / "engage_api_harness.js"
    harness.write_text(program, encoding="utf-8")
    done = subprocess.run(
        ["node", str(harness)],
        capture_output=True,
        text=True,
        timeout=60,
        check=False,
    )
    assert done.returncode == 0, f"the harness must exit 0: {done.stdout}\n{done.stderr}"
    lines = [line for line in done.stdout.splitlines() if line.strip()]
    assert lines, "the harness must print its report"
    return json.loads(lines[-1])


def test_api_js_posts_the_form_bodies(tmp_path: Path) -> None:
    report = _run_harness(tmp_path)

    assert report["posts"]["startUrl"] == "/start-here"
    assert report["posts"]["startMethod"] == "POST"
    assert report["posts"]["startCredentials"] == "same-origin"
    assert report["posts"]["startHeaders"]["Accept"] == "application/json"
    assert report["posts"]["startHeaders"]["X-Requested-With"] == "XMLHttpRequest"
    assert report["posts"]["startBody"] == ""
    assert report["posts"]["finishUrl"] == "/finish-here"
    assert report["posts"]["finishToken"] == "t" * 64
    assert report["posts"]["finishMovesParsed"] == [[3, 7, 1200], [11, 2, 4500]]
    assert isinstance(report["posts"]["finishMovesRaw"], str)
    assert report["posts"]["startWaited"] is True
    assert report["posts"]["finishWaited"] is True


def test_api_js_answers_and_reason_texts(tmp_path: Path) -> None:
    report = _run_harness(tmp_path)

    assert report["nonJsonBody"] == {"status": 200, "body": None}
    for reason in REASONS:
        expected = "text originDenied" if reason == "origin" else f"text {reason}"
        assert report["reasons"][reason] == expected, reason
    assert report["reasons"]["originPrefersDenied"] == "denied text"
    assert report["reasons"]["originFallsBackToOrigin"] == "origin text"
    assert report["reasons"]["originFallsBackToError"] == "outer text"
    assert report["reasons"]["originBoth"] == "text originDenied"
    assert report["reasons"]["originEmptyFirst"] == "text originFallback"
    assert report["reasons"]["originBothEmpty"] == "outer text"
    assert report["reasons"]["originOnly"] == "text originOnly"
    assert report["reasons"]["unknown"] == "outer text"
    assert report["reasons"]["noReason"] == "outer text"
    assert report["reasonTextErrorMissing"] == ""


def _assert_origin_texts(report: dict) -> None:
    assert report["originTexts"] == [
        "denied text",
        "origin text",
        "denied text",
        "outer text",
        "origin text",
        "outer text",
        "",
    ]


def test_api_js_origin_attribute_names(tmp_path: Path) -> None:
    _assert_origin_texts(_run_harness(tmp_path))


@pytest.mark.parametrize("names", ["['origin']", "['origin-denied']"])
def test_api_js_origin_mutations_turn_check_red(tmp_path: Path, names: str) -> None:
    script = (ROOT / API_REL).read_text(encoding="utf-8")
    original = "['origin-denied', 'origin']"
    assert script.count(original) == 1, "expected exactly one mutation site"
    mutated = tmp_path / "engage_api_mutated.js"
    mutated.write_text(script.replace(original, names), encoding="utf-8")
    report = _run_harness(tmp_path, mutated)
    with pytest.raises(AssertionError):
        _assert_origin_texts(report)


def test_start_waits_for_storefront_overlays():
    node = shutil.which("node")
    assert node, "node is required for the Engage API tests"
    script = r"""
const assert = require('node:assert/strict');
let cookie = true;
let settings = true;
let language = true;
let requests = 0;
const panel = {
    getBoundingClientRect: () => ({width: 390, height: 184}),
};
globalThis.window = {
    setTimeout,
    fetch: async () => {
        requests++;
        return {status: 200, json: async () => ({ok: true})};
    },
};
require(process.argv[1]);
window.document = {
    querySelectorAll: selector => {
        const open = [];
        if (cookie && selector.includes('.cookie-permission-container')) open.push(panel);
        if (settings && selector.includes('.offcanvas-cookie')) open.push(panel);
        if (language && selector.includes('.hw-ls.is-hw-ls-visible')) open.push(panel);
        return open;
    },
};
window.getComputedStyle = () => ({visibility: 'visible'});
(async function () {
    const start = window.HwEngageApi.start({getAttribute: () => '/start'});
    assert.equal(requests, 0, 'consent and language are visible');
    cookie = false;
    await new Promise(resolve => setTimeout(resolve, 120));
    assert.equal(requests, 0, 'cookie settings and language are still visible');
    settings = false;
    await new Promise(resolve => setTimeout(resolve, 120));
    assert.equal(requests, 0, 'language is still visible');
    language = false;
    assert.equal((await start).status, 200);
    assert.equal(requests, 1, 'starts once after both are closed');
})().catch(error => { console.error(error); process.exitCode = 1; });
"""
    result = subprocess.run(
        [node, "-e", script, str(ROOT / API_REL)], capture_output=True, text=True, timeout=10,
    )
    assert result.returncode == 0, result.stderr


def test_no_energy_updates_time_from_the_same_page():
    node = shutil.which("node")
    assert node, "node is required for the Engage API tests"
    script = r"""
const assert = require('node:assert/strict');
const requests = [];
const time = {textContent: 'old'};
globalThis.window = {
    location: {href: 'http://fixture/game'},
    fetch: async (url, options) => {
        requests.push([url, options.method || 'GET']);
        return options.method === 'POST'
            ? {status: 200, json: async () => ({ok: false, reason: 'noEnergy'})}
            : {ok: true, text: async () => '<p>12 minutes</p>'};
    },
    DOMParser: class {
        parseFromString(html, type) {
            assert.equal(type, 'text/html');
            assert.equal(html, '<p>12 minutes</p>');
            return {querySelector: () => ({textContent: '12 minutes'})};
        }
    },
};
require(process.argv[1]);
(async function () {
    const root = {
        getAttribute: () => '/start',
        querySelector: () => time,
        setAttribute: (name, value) => assert.deepEqual([name, value], ['data-hw-game-refusal', 'noEnergy']),
    };
    assert.equal((await window.HwEngageApi.start(root)).body.reason, 'noEnergy');
    assert.deepEqual(requests, [['/start', 'POST'], ['http://fixture/game', 'GET']]);
    assert.equal(time.textContent, '12 minutes');
})().catch(error => { console.error(error); process.exitCode = 1; });
"""
    result = subprocess.run(
        [node, "-e", script, str(ROOT / API_REL)], capture_output=True, text=True, timeout=10,
    )
    assert result.returncode == 0, result.stderr
