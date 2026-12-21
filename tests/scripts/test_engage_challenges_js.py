from __future__ import annotations

import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-challenges.js"


def test_challenges_script_is_syntax_safe_and_uses_shared_api() -> None:
    checked = subprocess.run(["node", "--check", str(SCRIPT)], capture_output=True, text=True, check=False)
    assert checked.returncode == 0, checked.stderr
    source = SCRIPT.read_text(encoding="utf-8")
    assert "innerHTML" not in source
    assert "localStorage" not in source
    assert "http://" not in source and "https://" not in source
    assert "window.HwEngageApi.post" in source


def test_challenge_click_posts_once_and_updates_safe_text() -> None:
    harness = f"""
const fs = require('fs');
const vm = require('vm');
let ready;
const result = {{ textContent: '' }};
const state = {{ textContent: '' }};
const item = {{ querySelector: () => state }};
const button = {{
  disabled: false,
  hidden: false,
  getAttribute: (name) => name === 'data-challenge-key' ? 'play_game' : '',
  closest: () => item,
  addEventListener: (_name, callback) => {{ callback(); }}
}};
const root = {{
  getAttribute: (name) => ({{
    'data-endpoint': '/account/club/challenges/claim',
    'data-text-claimed': 'Claimed',
    'data-text-got': 'Got %d',
    'data-text-error': 'Error'
  }}[name] || ''),
  querySelector: () => result,
  querySelectorAll: () => [button]
}};
global.document = {{
  addEventListener: (_name, callback) => {{ ready = callback; }},
  querySelectorAll: () => [root]
}};
let calls = 0;
global.window = {{ HwEngageApi: {{ post: (url, body) => {{
  calls += 1;
  if (url !== '/account/club/challenges/claim' || body.get('key') !== 'play_game') throw new Error('bad request');
  return Promise.resolve({{ status: 200, body: {{ ok: true, points: 5 }} }});
}} }} }};
vm.runInThisContext(fs.readFileSync({str(SCRIPT)!r}, 'utf8'));
ready();
setTimeout(() => {{
  if (calls !== 1 || !button.hidden || state.textContent !== 'Claimed' || result.textContent !== 'Got 5') process.exit(1);
}}, 0);
"""
    done = subprocess.run(["node", "-e", harness], capture_output=True, text=True, check=False, timeout=30)
    assert done.returncode == 0, done.stdout + done.stderr


def test_challenge_refusal_uses_its_specific_message() -> None:
    harness = f"""
const fs = require('fs');
const vm = require('vm');
let ready;
const result = {{ textContent: '' }};
const state = {{ textContent: '' }};
const item = {{ querySelector: () => state }};
const button = {{
  disabled: false,
  hidden: false,
  getAttribute: (name) => name === 'data-challenge-key' ? 'open_door' : '',
  closest: () => item,
  addEventListener: (_name, callback) => {{ callback(); }}
}};
const root = {{
  getAttribute: (name) => ({{
    'data-endpoint': '/account/club/challenges/claim',
    'data-text-not-done': 'Finish it',
    'data-text-error': 'Error'
  }}[name] || ''),
  querySelector: () => result,
  querySelectorAll: () => [button]
}};
global.document = {{
  addEventListener: (_name, callback) => {{ ready = callback; }},
  querySelectorAll: () => [root]
}};
global.window = {{ HwEngageApi: {{ post: () => Promise.resolve({{ status: 200, body: {{ ok: false, reason: 'notDone' }} }}) }} }};
vm.runInThisContext(fs.readFileSync({str(SCRIPT)!r}, 'utf8'));
ready();
setTimeout(() => {{
  if (button.disabled || result.textContent !== 'Finish it') process.exit(1);
}}, 0);
"""
    done = subprocess.run(["node", "-e", harness], capture_output=True, text=True, check=False, timeout=30)
    assert done.returncode == 0, done.stdout + done.stderr


def test_challenge_awarding_off_keeps_button_disabled() -> None:
    harness = f"""
const fs = require('fs');
const vm = require('vm');
let ready;
const result = {{ textContent: '' }};
const state = {{ textContent: '' }};
const item = {{ querySelector: () => state }};
const button = {{
  disabled: false,
  hidden: false,
  getAttribute: (name) => name === 'data-challenge-key' ? 'open_door' : '',
  closest: () => item,
  addEventListener: (_name, callback) => {{ callback(); }}
}};
const root = {{
  getAttribute: (name) => ({{
    'data-endpoint': '/account/club/challenges/claim',
    'data-text-awarding-off': 'Awarding off',
    'data-text-error': 'Error'
  }}[name] || ''),
  querySelector: () => result,
  querySelectorAll: () => [button]
}};
global.document = {{
  addEventListener: (_name, callback) => {{ ready = callback; }},
  querySelectorAll: () => [root]
}};
global.window = {{ HwEngageApi: {{ post: () => Promise.resolve({{ status: 200, body: {{ ok: false, reason: 'awardingOff' }} }}) }} }};
vm.runInThisContext(fs.readFileSync({str(SCRIPT)!r}, 'utf8'));
ready();
setTimeout(() => {{
  if (!button.disabled || result.textContent !== 'Awarding off') process.exit(1);
}}, 0);
"""
    done = subprocess.run(["node", "-e", harness], capture_output=True, text=True, check=False, timeout=30)
    assert done.returncode == 0, done.stdout + done.stderr
