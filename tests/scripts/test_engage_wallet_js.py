"""Exercise the wallet client with the real shared helper and a small DOM stand-in."""

from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PUBLIC = ROOT / "shopware/custom/plugins/HollywoolEngage/src/Resources/public"

HARNESS = r"""
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const apiCode = fs.readFileSync(API_PATH, 'utf8');
const walletCode = fs.readFileSync(WALLET_PATH, 'utf8');
const tick = () => new Promise(yes => setImmediate(yes));

function mount() {
    const calls = [];
    let resolve;
    let reject;
    const attrs = {
        'data-energy': '/wallet-energy', 'data-text-coins': 'Coins: %d',
        'data-text-energy': 'Energy: %d of %d', 'data-text-bought': 'Now %d of %d',
        'data-text-full': 'Full', 'data-text-not-enough-coins': 'Not enough coins',
        'data-text-energy-full': 'Already full', 'data-text-not-configured': 'Not configured',
        'data-text-origin-denied': 'Origin denied',
        'data-text-unknown-result': 'Unknown outcome. Reload the page.',
        'data-text-error': 'Try again'
    };
    const nodes = {};
    for (const name of ['buy', 'coins', 'energy', 'progress', 'next', 'result']) {
        nodes['[data-wallet-' + name + ']'] = {textContent: '', disabled: false, value: 0, max: 0};
    }
    const button = nodes['[data-wallet-buy]'];
    button.addEventListener = (name, fn) => { button.click = fn; };
    const root = {
        getAttribute: name => attrs[name] ?? null,
        querySelector: name => nodes[name] ?? null
    };
    const win = {fetch: (url, init) => {
        calls.push({url, init});
        return new Promise((yes, no) => {
            resolve = (body, status = 200, nonJson = false) => yes({
                status,
                json: () => nonJson ? Promise.reject(new Error('not json')) : Promise.resolve(body)
            });
            reject = no;
        });
    }};
    const ctx = vm.createContext({
        window: win,
        document: {querySelectorAll: () => [root]},
        URLSearchParams
    });
    vm.runInContext(apiCode, ctx);
    vm.runInContext(walletCode, ctx);
    return {
        calls, nodes, button,
        resolve: (...args) => resolve(...args),
        reject: err => reject(err)
    };
}

(async () => {
    const m = mount();
    m.button.click(); m.button.click();
    assert.equal(m.calls.length, 1);
    assert.equal(m.calls[0].url, '/wallet-energy');
    assert.equal(m.calls[0].init.method, 'POST');
    assert.equal(String(m.calls[0].init.body), '');
    assert.equal(m.button.disabled, true);
    m.resolve({ok: true, coins: 5, energy: 3, max: 7});
    await tick(); await tick();
    assert.equal(m.nodes['[data-wallet-coins]'].textContent, 'Coins: 5');
    assert.equal(m.nodes['[data-wallet-energy]'].textContent, 'Energy: 3 of 7');
    assert.equal(m.nodes['[data-wallet-progress]'].value, 3);
    assert.equal(m.nodes['[data-wallet-progress]'].max, 7);
    assert.equal(m.nodes['[data-wallet-result]'].textContent, 'Now 3 of 7');
    assert.equal(m.button.disabled, false);

    const refusals = [
        ['notEnoughCoins', 'Not enough coins'],
        ['energyFull', 'Already full'],
        ['notConfigured', 'Not configured'],
        ['originDenied', 'Origin denied'],
        ['origin', 'Origin denied']
    ];
    for (const [reason, text] of refusals) {
        m.button.click();
        m.resolve({ok: false, reason});
        await tick(); await tick();
        assert.equal(m.nodes['[data-wallet-result]'].textContent, text);
        assert.equal(m.button.disabled, false);
        assert.equal(m.nodes['[data-wallet-coins]'].textContent, 'Coins: 5');
    }

    m.button.click(); m.resolve({ok: true, coins: 1, energy: 7, max: 7});
    await tick(); await tick();
    assert.equal(m.nodes['[data-wallet-next]'].textContent, 'Full');
    assert.equal(m.button.disabled, false);

    // Network drop: keeps button disabled, shows unknownResult, never retries.
    const unknownText = 'Unknown outcome. Reload the page.';
    const net = mount();
    net.button.click();
    net.reject(new Error('offline'));
    await tick(); await tick();
    assert.equal(net.nodes['[data-wallet-result]'].textContent, unknownText);
    assert.equal(net.button.disabled, true);
    net.button.click();
    assert.equal(net.calls.length, 1);

    // HTTP 503: keeps button disabled and shows unknownResult even with JSON body.
    const s503 = mount();
    s503.button.click();
    s503.resolve({ok: false, reason: 'notEnoughCoins'}, 503);
    await tick(); await tick();
    assert.equal(s503.nodes['[data-wallet-result]'].textContent, unknownText);
    assert.equal(s503.button.disabled, true);
    assert.equal(s503.calls.length, 1);

    // Non-JSON response: keeps button disabled and shows unknownResult.
    const badJson = mount();
    badJson.button.click();
    badJson.resolve(null, 200, true);
    await tick(); await tick();
    assert.equal(badJson.nodes['[data-wallet-result]'].textContent, unknownText);
    assert.equal(badJson.button.disabled, true);

    // Unknown refusal reason: keeps button disabled and shows unknownResult.
    const unknown = mount();
    unknown.button.click();
    unknown.resolve({ok: false, reason: 'unknown'}, 200);
    await tick(); await tick();
    assert.equal(unknown.nodes['[data-wallet-result]'].textContent, unknownText);
    assert.equal(unknown.button.disabled, true);

    console.log('OK wallet client');
})().catch(error => { console.error(error); process.exitCode = 1; });
"""


def test_wallet_js_node_check_and_behaviour(tmp_path: Path) -> None:
    assert shutil.which("node"), "node is required"
    for name in ("hollywool-engage-api.js", "hollywool-engage-wallet.js"):
        done = subprocess.run(
            ["node", "--check", str(PUBLIC / name)], capture_output=True, text=True, check=False
        )
        assert done.returncode == 0, done.stdout + done.stderr
    program = HARNESS.replace("API_PATH", json.dumps(str(PUBLIC / "hollywool-engage-api.js")))
    program = program.replace("WALLET_PATH", json.dumps(str(PUBLIC / "hollywool-engage-wallet.js")))
    harness = tmp_path / "wallet.js"
    harness.write_text(program, encoding="utf-8")
    done = subprocess.run(
        ["node", str(harness)], capture_output=True, text=True, timeout=30, check=False
    )
    assert done.returncode == 0 and done.stdout.strip() == "OK wallet client", (
        done.stdout + done.stderr
    )


def test_wallet_client_hygiene() -> None:
    code = (PUBLIC / "hollywool-engage-wallet.js").read_text(encoding="utf-8")
    assert "window.HwEngageApi" in code and "textContent" in code
    for forbidden in ("innerHTML", "localStorage", "http://", "https://", "fetch("):
        assert forbidden not in code
