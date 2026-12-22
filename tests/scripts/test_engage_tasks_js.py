"""Node scenario for codeword task claim without page reload (S-INT3).

Verifies that:
1. Twig renders a hidden claim button for the codeword card in todo state.
2. In Node, submitting the right codeword and receiving {"ok":true,"recorded":true}
   reveals an enabled claim button on the card without page reload.
3. Clicking the revealed claim button sends POST to the claim endpoint with key=codeword
   and updates the card to done and the result text.
4. Mutating hollywool-engage.js so the claim button does not appear turns the check red.
"""

from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_DIR = ROOT / "shopware/custom/plugins/HollywoolEngage"
ENGAGE_JS = PLUGIN_DIR / "src/Resources/public/hollywool-engage.js"
CLUB_TWIG = PLUGIN_DIR / "src/Resources/views/storefront/page/account/club/index.html.twig"

HARNESS = r"""
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const scriptPath = process.argv[2];
const withPreRenderedButton = process.argv[3] === '1';
const mode = process.argv[4] || 'recorded-true';

function makeEl(tag, className, attrs) {
    const classes = new Set((className || '').split(' ').filter(Boolean));
    const listeners = {};
    const el = {
        tagName: tag.toUpperCase(),
        type: '',
        get className() {
            return Array.from(classes).join(' ');
        },
        set className(val) {
            classes.clear();
            String(val || '').split(' ').filter(Boolean).forEach((c) => classes.add(c));
        },
        textContent: '',
        value: '',
        hidden: false,
        disabled: false,
        attrs: Object.assign({}, attrs || {}),
        children: [],
        parentNode: null,
        classList: {
            add: (c) => classes.add(c),
            remove: (...cs) => cs.forEach((c) => classes.delete(c)),
            contains: (c) => classes.has(c),
        },
        getAttribute(name) {
            return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null;
        },
        setAttribute(name, val) {
            this.attrs[name] = String(val);
        },
        addEventListener(type, fn) {
            (listeners[type] = listeners[type] || []).push(fn);
        },
        appendChild(child) {
            child.parentNode = this;
            this.children.push(child);
            return child;
        },
        remove() {
            if (this.parentNode) {
                const idx = this.parentNode.children.indexOf(this);
                if (idx >= 0) this.parentNode.children.splice(idx, 1);
                this.parentNode = null;
            }
        },
        closest(sel) {
            let cur = this;
            while (cur) {
                if (sel === '[data-task-card]' && cur.getAttribute('data-task-card') !== null) {
                    return cur;
                }
                cur = cur.parentNode;
            }
            return null;
        },
        querySelector(sel) {
            return this.querySelectorAll(sel)[0] || null;
        },
        querySelectorAll(sel) {
            const out = [];
            function walk(node) {
                for (const child of node.children) {
                    if (
                        (sel.startsWith('.') && child.classList.contains(sel.slice(1))) ||
                        (sel === '[data-hw-engage-task-result]' && child.getAttribute('data-hw-engage-task-result') !== null) ||
                        (sel === '[data-hw-engage-answer-button]' && child.getAttribute('data-hw-engage-answer-button') !== null) ||
                        (sel === '[data-hw-engage-answer-input]' && child.getAttribute('data-hw-engage-answer-input') !== null)
                    ) {
                        out.push(child);
                    }
                    walk(child);
                }
            }
            walk(this);
            return out;
        },
        click() {
            if (this.disabled) return;
            (listeners.click || []).forEach((fn) => fn({}));
        },
    };
    return el;
}

const root = makeEl('section', 'hw-club__tasks', {
    'data-hw-engage-tasks': 'true',
    'data-claim-endpoint': '/account/club/tasks/claim',
    'data-code-endpoint': '/account/club/tasks/codeword',
    'data-done-endpoint': '/account/club/tasks/done',
    'data-text-claim': 'Collect reward',
    'data-text-claimable': 'Reward waiting',
    'data-text-todo': 'Not completed yet',
    'data-text-done': 'Collected',
    'data-text-code-done': 'The word is right. The reward is waiting above.',
    'data-text-awarding-off': 'Reward issuing is switched off right now.',
    'data-text-error': 'Something went wrong',
});

const card = makeEl('li', 'hw-engage-tasks__card is-todo', { 'data-task-card': 'codeword' });
if (withPreRenderedButton) {
    const claimLine = makeEl('p', 'hw-engage-tasks__claimline');
    const hiddenClaimBtn = makeEl('button', 'hw-engage-tasks__claim', { 'data-task-key': 'codeword' });
    hiddenClaimBtn.hidden = true;
    hiddenClaimBtn.textContent = 'Collect reward';
    claimLine.appendChild(hiddenClaimBtn);
    card.appendChild(claimLine);
}
const stateEl = makeEl('p', 'hw-engage-tasks__state');
stateEl.textContent = 'Not completed yet';
card.appendChild(stateEl);

const answerInput = makeEl('input', 'hw-engage-tasks__answer-input', { 'data-hw-engage-answer-input': '' });
answerInput.value = 'woolly';
const answerBtn = makeEl('button', 'hw-engage-tasks__answer-button', {
    'data-task-key': 'codeword',
    'data-hw-engage-answer-button': '',
});
card.appendChild(answerInput);
card.appendChild(answerBtn);

const resultEl = makeEl('p', 'hw-engage-tasks__result', { 'data-hw-engage-task-result': '' });
root.appendChild(card);
root.appendChild(resultEl);

const requests = [];
const win = {
    location: { reload() {} },
    fetch(url, init) {
        const body = {};
        if (init && init.body && typeof init.body.forEach === 'function') {
            init.body.forEach((v, k) => { body[k] = v; });
        }
        requests.push({ url, body, headers: init && init.headers ? init.headers : {} });
        assert.ok(init && init.headers, 'fetch must pass headers');
        assert.equal(init.headers['X-Requested-With'], 'XMLHttpRequest', 'X-Requested-With header required');
        assert.equal(init.headers.Accept, 'application/json', 'Accept header required');
        if (url === '/account/club/tasks/codeword') {
            if (mode === 'awarding-off') {
                return Promise.resolve({
                    status: 200,
                    json: () => Promise.resolve({ ok: false, reason: 'awardingOff' }),
                });
            }
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({ ok: true, recorded: mode !== 'recorded-false' }),
            });
        }
        if (url === '/account/club/tasks/claim') {
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({ ok: true, key: 'codeword', points: 10, repeat: false }),
            });
        }
        return Promise.reject(new Error('unexpected url: ' + url));
    },
};

const doc = {
    querySelectorAll(sel) {
        return sel === '[data-hw-engage-tasks]' ? [root] : [];
    },
    createElement(tag) {
        return makeEl(tag, '');
    },
};

vm.runInNewContext(fs.readFileSync(scriptPath, 'utf8'), {
    window: win,
    document: doc,
    URLSearchParams,
});

async function flush() {
    for (let i = 0; i < 8; i++) await Promise.resolve();
}

(async () => {
    answerBtn.click();
    await flush();

    assert.equal(requests.length, 1);
    assert.equal(requests[0].url, '/account/club/tasks/codeword');
    assert.equal(requests[0].body.word, 'woolly');
    if (mode === 'awarding-off') {
        assert.equal(card.classList.contains('is-todo'), true);
        assert.equal(stateEl.textContent, 'Not completed yet');
        assert.equal(resultEl.textContent, 'Reward issuing is switched off right now.');
        const claimBtn = card.querySelector('.hw-engage-tasks__claim');
        assert.ok(claimBtn && claimBtn.hidden === true, 'claim button must remain hidden on awardingOff');
        console.log(JSON.stringify({ ok: true, mode, requests }));
        return;
    }
    assert.equal(card.classList.contains('is-claimable'), true);
    assert.equal(stateEl.textContent, 'Reward waiting');
    assert.equal(resultEl.textContent, 'The word is right. The reward is waiting above.');

    const claimBtn = card.querySelector('.hw-engage-tasks__claim');
    assert.ok(claimBtn, 'claim button must exist after codeword recorded:true');
    assert.equal(claimBtn.hidden, false, 'claim button must be visible');
    assert.equal(claimBtn.disabled, false, 'claim button must be enabled');

    claimBtn.click();
    await flush();

    assert.equal(requests.length, 2);
    assert.equal(requests[1].url, '/account/club/tasks/claim');
    assert.equal(requests[1].body.key, 'codeword');
    assert.equal(card.classList.contains('is-done'), true);
    assert.equal(stateEl.textContent, 'Collected');
    assert.equal(resultEl.textContent, 'Collected');
    assert.equal(card.querySelector('.hw-engage-tasks__claim'), null);
    console.log(JSON.stringify({ ok: true, requests }));
})().catch((err) => {
    console.error(err);
    process.exit(1);
});
"""


def run_tasks_node(
    tmp_path: Path, js_path: Path, pre_rendered: bool, mode: str = "recorded-true"
) -> subprocess.CompletedProcess[str]:
    if shutil.which("node") is None:
        pytest.fail("node is required for the tasks js scenario")
    harness = tmp_path / "tasks_codeword.js"
    harness.write_text(HARNESS, encoding="utf-8")
    return subprocess.run(
        ["node", str(harness), str(js_path), "1" if pre_rendered else "0", mode],
        capture_output=True,
        text=True,
        timeout=30,
        check=False,
    )


def test_club_template_renders_hidden_claim_button_for_codeword_todo() -> None:
    twig = CLUB_TWIG.read_text(encoding="utf-8")
    assert "task.key == 'codeword' and task.status == 'todo'" in twig


@pytest.mark.parametrize("pre_rendered", [True, False])
@pytest.mark.parametrize("mode", ["recorded-true", "recorded-false"])
def test_codeword_reveals_claim_button_and_claims_without_reload(
    tmp_path: Path, pre_rendered: bool, mode: str
) -> None:
    done = run_tasks_node(tmp_path, ENGAGE_JS, pre_rendered, mode)
    assert done.returncode == 0, done.stdout + done.stderr
    payload = json.loads(done.stdout.splitlines()[-1])
    assert payload["ok"] is True


def test_codeword_awarding_off_keeps_todo_and_shows_reason(tmp_path: Path) -> None:
    done = run_tasks_node(tmp_path, ENGAGE_JS, True, "awarding-off")
    assert done.returncode == 0, done.stdout + done.stderr
    payload = json.loads(done.stdout.splitlines()[-1])
    assert payload["ok"] is True


def test_codeword_claim_mutation_button_stays_hidden_turns_red(tmp_path: Path) -> None:
    original = ENGAGE_JS.read_text(encoding="utf-8")
    needle = "                if (claim) {\n                    claim.hidden = false;\n                    claim.disabled = false;\n                }"
    assert original.count(needle) == 1
    mutated = tmp_path / "hollywool-engage-mutated.js"
    mutated.write_text(original.replace(needle, "                if (claim) {\n                    claim.remove();\n                }"), encoding="utf-8")
    done = run_tasks_node(tmp_path, mutated, True)
    assert done.returncode != 0, "mutation removing claim button must fail"


def test_codeword_repeat_old_handler_mutation_turns_red(tmp_path: Path) -> None:
    original = ENGAGE_JS.read_text(encoding="utf-8")
    old_block = (
        "                    if (data.ok === true) {\n"
        "                        var alreadyDone = card && card.classList.contains('is-done');\n"
        "                        if (alreadyDone) {\n"
        "                            show(text('done'));\n"
        "                        } else {\n"
        "                            show(text('code-done'));\n"
        "                            if (card) {\n"
        "                                markCard(card, 'claimable', text('claimable'));\n"
        "                            }\n"
        "                        }"
    )
    assert original.count(old_block) == 1
    mutated = tmp_path / "hollywool-engage-mutated-repeat.js"
    mutated.write_text(
        original.replace(
            old_block,
            "                    if (data.ok === true) {\n"
            "                        show(data.recorded === true ? text('code-done') : text('done'));\n"
            "                        if (card && data.recorded === true) {\n"
            "                            markCard(card, 'claimable', text('claimable'));\n"
            "                        }",
        ),
        encoding="utf-8",
    )
    done = run_tasks_node(tmp_path, mutated, True, "recorded-false")
    assert done.returncode != 0, "mutation reverting repeat codeword handler must fail"


EXTRA_HARNESS = r"""
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const scriptPath = process.argv[2];
const scenario = process.argv[3];

function makeEl(tag, className, attrs) {
    const classes = new Set((className || '').split(' ').filter(Boolean));
    const listeners = {};
    const el = {
        tagName: tag.toUpperCase(),
        type: '',
        textContent: '',
        value: '',
        hidden: false,
        disabled: false,
        style: {},
        attrs: Object.assign({}, attrs || {}),
        children: [],
        parentNode: null,
        classList: {
            add: (c) => classes.add(c),
            remove: (...cs) => cs.forEach((c) => classes.delete(c)),
            contains: (c) => classes.has(c),
        },
        getAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null; },
        setAttribute(name, val) { this.attrs[name] = String(val); },
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        appendChild(child) { child.parentNode = this; this.children.push(child); return child; },
        remove() {
            if (this.parentNode) {
                const idx = this.parentNode.children.indexOf(this);
                if (idx >= 0) this.parentNode.children.splice(idx, 1);
                this.parentNode = null;
            }
        },
        closest(sel) {
            let cur = this;
            while (cur) {
                if (sel === '[data-task-card]' && cur.getAttribute('data-task-card') !== null) return cur;
                cur = cur.parentNode;
            }
            return null;
        },
        querySelector(sel) { return this.querySelectorAll(sel)[0] || null; },
        querySelectorAll(sel) {
            const out = [];
            function walk(node) {
                for (const child of node.children) {
                    if (
                        (sel.startsWith('.') && child.classList.contains(sel.slice(1))) ||
                        (sel.startsWith('[') && sel.endsWith(']') && child.getAttribute(sel.slice(1, -1)) !== null)
                    ) {
                        out.push(child);
                    }
                    walk(child);
                }
            }
            walk(this);
            return out;
        },
        click() {
            if (this.disabled) return;
            (listeners.click || []).forEach((fn) => fn({}));
        },
    };
    return el;
}

async function flush() {
    for (let i = 0; i < 10; i++) await Promise.resolve();
}

(async () => {
    const requests = [];
    if (scenario === 'wheel-xhr' || scenario === 'wheel-expired-html') {
        const root = makeEl('section', 'hw-club__wheel', {
            'data-hw-engage-wheel': 'true',
            'data-endpoint': '/account/club/wheel/spin',
            'data-sector-keys': 'alpha,beta',
            'data-sector-weights': '30,70',
            'data-spun': '0',
            'data-text-prize-none': 'No prize',
            'data-text-error': 'Generic wheel error',
        });
        const disc = makeEl('div', 'hw-engage-wheel__disc', { 'data-hw-engage-wheel-disc': '' });
        const spinBtn = makeEl('button', 'hw-engage-wheel__spin', { 'data-hw-engage-wheel-spin': '' });
        const note = makeEl('p', 'hw-engage-wheel__note', { 'data-hw-engage-wheel-note': '' });
        note.hidden = true;
        const result = makeEl('p', 'hw-engage-wheel__result', { 'data-hw-engage-wheel-result': '' });
        root.appendChild(disc);
        root.appendChild(spinBtn);
        root.appendChild(note);
        root.appendChild(result);
        const win = {
            setTimeout: (fn) => { fn(); return 1; },
            fetch(url, init) {
                requests.push({ url, headers: init && init.headers ? init.headers : {} });
                if (scenario === 'wheel-expired-html') {
                    return Promise.resolve({ status: 200, json: () => Promise.reject(new SyntaxError('<')) });
                }
                return Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: true, sector: 'alpha', prize: { type: 'none' } }) });
            },
        };
        const doc = {
            querySelectorAll(sel) { return sel === '[data-hw-engage-wheel]' ? [root] : []; },
        };
        vm.runInNewContext(fs.readFileSync(scriptPath, 'utf8'), { window: win, document: doc, URLSearchParams });
        spinBtn.click();
        await flush();
        assert.equal(requests.length, 1);
        assert.equal(requests[0].headers['X-Requested-With'], 'XMLHttpRequest');
        assert.equal(requests[0].headers.Accept, 'application/json');
        if (scenario === 'wheel-expired-html') {
            assert.equal(result.textContent, 'Generic wheel error');
            assert.equal(spinBtn.disabled, false);
        } else {
            assert.equal(result.textContent, 'No prize');
        }
        return;
    }

    const root = makeEl('section', 'hw-club__tasks', {
        'data-hw-engage-tasks': 'true',
        'data-claim-endpoint': '/account/club/tasks/claim',
        'data-code-endpoint': '/account/club/tasks/codeword',
        'data-done-endpoint': '/account/club/tasks/done',
        'data-text-claim': 'Collect reward',
        'data-text-claimable': 'Reward waiting',
        'data-text-done': 'Collected',
        'data-text-error': 'Generic task error',
    });
    const card = makeEl('li', 'hw-engage-tasks__card is-claimable', { 'data-task-card': 'daily_visit' });
    const claimBtn = makeEl('button', 'hw-engage-tasks__claim', { 'data-task-key': 'daily_visit' });
    const stateEl = makeEl('p', 'hw-engage-tasks__state');
    stateEl.textContent = 'Reward waiting';
    const manualBtn = makeEl('button', 'hw-engage-tasks__manual', { 'data-task-button': 'window', 'data-task-key': 'join_blog', 'data-task-value': 'https://shop.example' });
    const manualCard = makeEl('li', 'hw-engage-tasks__card is-todo', { 'data-task-card': 'join_blog' });
    manualCard.appendChild(manualBtn);
    manualCard.appendChild(makeEl('p', 'hw-engage-tasks__state'));
    card.appendChild(claimBtn);
    card.appendChild(stateEl);
    const resultEl = makeEl('p', 'hw-engage-tasks__result', { 'data-hw-engage-task-result': '' });
    root.appendChild(card);
    root.appendChild(manualCard);
    root.appendChild(resultEl);

    let claimStep = 0;
    const win = {
        open() {},
        fetch(url, init) {
            requests.push({ url, headers: init && init.headers ? init.headers : {} });
            if (scenario === 'tasks-expired-html') {
                return Promise.resolve({ status: 200, json: () => Promise.reject(new SyntaxError('<')) });
            }
            claimStep += 1;
            if (url === '/account/club/tasks/done') {
                return Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: true, recorded: true }) });
            }
            return Promise.resolve({
                status: 200,
                json: () => Promise.resolve({ ok: true, key: 'daily_visit', points: 2, repeat: false, pending: claimStep === 1 }),
            });
        },
    };
    const doc = {
        querySelectorAll(sel) { return sel === '[data-hw-engage-tasks]' ? [root] : []; },
        createElement(tag) { return makeEl(tag, ''); },
    };
    vm.runInNewContext(fs.readFileSync(scriptPath, 'utf8'), { window: win, document: doc, URLSearchParams });

    if (scenario === 'tasks-expired-html') {
        claimBtn.click();
        await flush();
        assert.equal(requests[0].headers['X-Requested-With'], 'XMLHttpRequest');
        assert.equal(requests[0].headers.Accept, 'application/json');
        assert.equal(resultEl.textContent, 'Generic task error');
        assert.equal(card.classList.contains('is-done'), false);
        assert.ok(card.querySelector('.hw-engage-tasks__claim'));
        return;
    }

    // Two pending rewards: first claim leaves button visible & enabled; second completes card.
    claimBtn.click();
    await flush();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].headers['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(requests[0].headers.Accept, 'application/json');
    assert.equal(card.classList.contains('is-claimable'), true, 'card remains claimable while pending');
    assert.equal(card.classList.contains('is-done'), false, 'card must not turn done while pending');
    const keptBtn = card.querySelector('.hw-engage-tasks__claim');
    assert.ok(keptBtn && keptBtn.hidden === false && keptBtn.disabled === false, 'claim button stays visible and enabled');

    keptBtn.click();
    await flush();
    assert.equal(requests.length, 2);
    assert.equal(requests[1].url, '/account/club/tasks/claim');
    assert.equal(card.classList.contains('is-done'), true);
    assert.equal(card.querySelector('.hw-engage-tasks__claim'), null);
    assert.equal(resultEl.textContent, 'Collected');

    manualBtn.click();
    await flush();
    assert.equal(requests.length, 3);
    assert.equal(requests[2].url, '/account/club/tasks/done');
    assert.equal(requests[2].headers['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(requests[2].headers.Accept, 'application/json');
})().catch((err) => {
    console.error(err);
    process.exit(1);
});
"""


def _run_extra_node(tmp_path: Path, js_path: Path, scenario: str) -> subprocess.CompletedProcess[str]:
    if shutil.which("node") is None:
        pytest.fail("node is required for the extra tasks/wheel js scenario")
    harness = tmp_path / "tasks_extra.js"
    harness.write_text(EXTRA_HARNESS, encoding="utf-8")
    return subprocess.run(
        ["node", str(harness), str(js_path), scenario],
        capture_output=True,
        text=True,
        timeout=30,
        check=False,
    )


@pytest.mark.parametrize(
    "scenario",
    ["two-pending", "tasks-expired-html", "wheel-xhr", "wheel-expired-html"],
)
def test_tasks_and_wheel_pending_xhr_and_expired_html(tmp_path: Path, scenario: str) -> None:
    done = _run_extra_node(tmp_path, ENGAGE_JS, scenario)
    assert done.returncode == 0, done.stdout + done.stderr


def test_tasks_two_pending_mutation_turns_red(tmp_path: Path) -> None:
    original = ENGAGE_JS.read_text(encoding="utf-8")
    needle = "var hasPending = data.pending === true || (typeof data.pending === 'number' && data.pending > 0);"
    assert original.count(needle) == 1
    mutated = tmp_path / "hollywool-engage-no-pending.js"
    mutated.write_text(original.replace(needle, "var hasPending = false;"), encoding="utf-8")
    done = _run_extra_node(tmp_path, mutated, "two-pending")
    assert done.returncode != 0, "mutation ignoring data.pending must fail"


@pytest.mark.parametrize(
    ("scenario", "needle"),
    [
        (
            "wheel-xhr",
            "            result.textContent = text('loading');\n"
            "            window.fetch(endpoint, {\n"
            "                method: 'POST',\n"
            "                credentials: 'same-origin',\n"
            "                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }",
        ),
        (
            "two-pending",
            "                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },\n"
            "                body: body,",
        ),
    ],
)
def test_xhr_header_mutation_turns_red(tmp_path: Path, scenario: str, needle: str) -> None:
    original = ENGAGE_JS.read_text(encoding="utf-8")
    assert original.count(needle) == 1
    mutated = tmp_path / "hollywool-engage-no-xhr.js"
    mutated.write_text(
        original.replace(needle, needle.replace("'X-Requested-With': 'XMLHttpRequest', ", "")),
        encoding="utf-8",
    )
    done = _run_extra_node(tmp_path, mutated, scenario)
    assert done.returncode != 0, f"mutation removing X-Requested-With must fail {scenario}"
