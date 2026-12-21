"""The calendar script must mark nothing from a grid built for another day.

Node drives the untouched script (scenarios J1 to J8) and seven mutated copies. The
fake document and window live in the harness; one scenario per run, a non-zero exit
is a red check. Missing node is a skip with the label of the sample.

J1: page date 2026-12-07, answer date 2026-12-08 with door 8: the page reloads,
    no button changes.
J2: page date and answer date equal (2026-12-07, door 7): door 7 opens, the result
    shows the prize, no reload.
J3: page date 2026-12-24 with door 1 absent from the grid, answer date 2026-12-24
    with door 1: the page reloads via the missing-button branch (M33).
J4: answer noDoor carrying the page date: the page reloads (the grid was built
    for another door plan); no door is marked from the stale grid: the today button
    keeps its class and empty state, door 8 stays closed, the result shows the reason
    text on the way to the reload.
J5: answers awardingOff, notConfigured, origin or a network error: the button is
    clickable again, the result shows the reason.
J6: the second tab holds the grid from before the opening (page 2026-12-07), the
    answer carries 2026-12-08 with door 8: the page reloads and door 7 is not
    marked missed.
J7: page date 2026-12-24, noDoor answers date 2026-12-25 (the tab sat open over
    midnight): the page reloads, no button changes.
J8: one cell of the grid has no button (status none, a day without a door in the
    plan): the script runs without an error and opens today's door exactly as in J2.
"""

from __future__ import annotations

import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage.js"

SCENARIOS = [
    "J1",
    "J2",
    "J3",
    "J4",
    "J5-awardingOff",
    "J5-notConfigured",
    "J5-origin",
    "J5-network",
    "J6",
    "J7",
    "J8",
    "J9-bonus-retry",
    "J10-bonus-reload",
    "J11-expired-html",
]

# The date the page under test carries in data-date.
PAGES = {
    "J1": "2026-12-07",
    "J2": "2026-12-07",
    "J3": "2026-12-24",
    "J4": "2026-12-07",
    "J5-awardingOff": "2026-12-07",
    "J5-notConfigured": "2026-12-07",
    "J5-origin": "2026-12-07",
    "J5-network": "2026-12-07",
    "J6": "2026-12-07",
    "J7": "2026-12-24",
    "J8": "2026-12-07",
    "J9-bonus-retry": "2026-12-07",
    "J10-bonus-reload": "2026-12-07",
    "J11-expired-html": "2026-12-07",
}

# (name, needle, replacement, the scenario that must go red)
JS_MUTATIONS = [
    (
        "JS1 сравнение дат снято: при разных датах страница не перезагружается (J1, J3, J6)",
        "if (data && data.date && (!pageDate || pageDate !== data.date)) {",
        "if (false) {",
        "J1",
    ),
    (
        "JS2 при успехе дверь не помечается открытой",
        "markOpened(opened, data);",
        ";",
        "J2",
    ),
    (
        "JS3 noDoor с датой страницы не перезагружает страницу",
        "if (reason === 'noDoor') {",
        "if (false) {",
        "J4",
    ),
    (
        "JS4 при прочих причинах кнопка остаётся заблокированной",
        "\n                        button.disabled = false;",
        "\n                        ;",
        "J5-awardingOff",
    ),
    (
        "JS5 сверка дат работает только при успехе (ответ без ok пропускает сверку)",
        "if (data && data.date && (!pageDate || pageDate !== data.date)) {",
        "if (data && data.ok === true && data.date && (!pageDate || pageDate !== data.date)) {",
        "J7",
    ),
    (
        "JS6 поиск двери берёт кнопку каждой клетки без проверки на пустоту (J8 красный)",
        "            var doors = grid.querySelectorAll('button[data-door]');\n"
        "            Array.prototype.forEach.call(doors, function (candidate) {\n"
        "                if (found === null && candidate.getAttribute('data-door') === String(number)) {",
        "            var doors = grid.querySelectorAll('.hw-engage-calendar__cell');\n"
        "            Array.prototype.forEach.call(doors, function (candidate) {\n"
        "                if (found === null && candidate.querySelector('button').getAttribute('data-door') === String(number)) {",
        "J8",
    ),
    (
        "JS7 noDoor с датой страницы снова помечает сегодняшнюю кнопку пропущенной",
        "window.location.reload();\n"
        "                        return;\n"
        "                    } else {",
        "markMissedToday(null);\n"
        "                        return;\n"
        "                    } else {",
        "J4",
    ),
    (
        "JS8 после сбоя надбавки кнопка гаснет сразу (нельзя повторить)",
        "target.disabled = !data.bonusPending;",
        "target.disabled = true;",
        "J9-bonus-retry",
    ),
    (
        "JS9 после перезагрузки кнопка с data-bonus-pending не находится",
        "var button = grid.querySelector('button.is-today') || grid.querySelector('button[data-bonus-pending=\"1\"]');",
        "var button = grid.querySelector('button.is-today');",
        "J10-bonus-reload",
    ),
    (
        "M33 перезагрузки нет, когда двери из ответа нет в сетке",
        "                    if (!opened) {\n"
        "                        // The answered door is not in the grid (the month turned): a\n"
        "                        // reload rebuilds the calendar from the server state.\n"
        "                        window.location.reload();\n"
        "                        return;\n"
        "                    }",
        "                    if (!opened) {\n"
        "                        return;\n"
        "                    }",
        "J3",
    ),
    (
        "JS10 календарь не шлёт X-Requested-With: XMLHttpRequest",
        "headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }\n            }).then(function (response) {\n                return response.json();\n            }).then(function (data) {\n                var pageDate",
        "headers: { Accept: 'application/json' }\n            }).then(function (response) {\n                return response.json();\n            }).then(function (data) {\n                var pageDate",
        "J2",
    ),
]

HARNESS = r"""
// Harness for hollywool-engage.js: fake DOM and fetch, one scenario per run.
// argv[2] is the script source path, argv[3] the scenario name; a non-zero exit
// means the scenario failed. Texts are stand-ins for the snippet values.
'use strict';
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const TEXT = {
  'missed': 'Пропущено',
  'prize-none': 'Подарок за дверь',
  'prize-points': 'Баллы: %d',
  'bonus-points': 'и бонус %d',
  'streak': 'Серия: %d',
  'awarding-off': 'Выдача выключена',
  'not-configured': 'Не настроено',
  'no-door': 'Сегодня без двери',
  'origin-denied': 'Запрос не с той страницы',
  'error': 'Что-то пошло не так',
};

const PAGES = {
  'J1': '2026-12-07',
  'J2': '2026-12-07',
  'J3': '2026-12-24',
  'J4': '2026-12-07',
  'J5-awardingOff': '2026-12-07',
  'J5-notConfigured': '2026-12-07',
  'J5-origin': '2026-12-07',
  'J5-network': '2026-12-07',
  'J6': '2026-12-07',
  'J7': '2026-12-24',
  'J8': '2026-12-07',
  'J9-bonus-retry': '2026-12-07',
  'J10-bonus-reload': '2026-12-07',
  'J11-expired-html': '2026-12-07',
};

const RESPONSES = {
  'J1': { ok: true, date: '2026-12-08', door: 8, repeat: false, streak: 2,
          prize: { type: 'none', value: 0, issued: true }, bonus: { points: 0, issued: false } },
  'J2': { ok: true, date: '2026-12-07', door: 7, repeat: false, streak: 1,
          prize: { type: 'none', value: 0, issued: true }, bonus: { points: 5, issued: true } },
  'J3': { ok: true, date: '2026-12-24', door: 1, repeat: false, streak: 1,
          prize: { type: 'none', value: 0, issued: true }, bonus: { points: 0, issued: false } },
  'J4': { ok: false, reason: 'noDoor', date: '2026-12-07' },
  'J5-awardingOff': { ok: false, reason: 'awardingOff' },
  'J5-notConfigured': { ok: false, reason: 'notConfigured' },
  'J5-origin': { ok: false, reason: 'origin' },
  'J6': { ok: true, date: '2026-12-08', door: 8, repeat: false, streak: 2,
          prize: { type: 'none', value: 0, issued: true }, bonus: { points: 0, issued: false } },
  'J7': { ok: false, reason: 'noDoor', date: '2026-12-25' },
  'J8': { ok: true, date: '2026-12-07', door: 7, repeat: false, streak: 1,
          prize: { type: 'none', value: 0, issued: true }, bonus: { points: 5, issued: true } },
};

function makeCell(button) {
  return { querySelector: (selector) => (selector === 'button' ? button : null) };
}

function makeButton(day, className) {
  const state = { textContent: '' };
  const classes = new Set(className.split(' ').filter(Boolean));
  const attrs = { 'data-door': String(day) };
  const b = {
    disabled: false,
    addEventListener: (name, fn) => { b['on' + name] = fn; },
    getAttribute: (name) => (Object.prototype.hasOwnProperty.call(attrs, name) ? attrs[name] : null),
    setAttribute: (name, val) => { attrs[name] = String(val); },
    removeAttribute: (name) => { delete attrs[name]; },
    querySelector: (selector) => (selector === '.hw-engage-calendar__state' ? state : null),
    classList: {
      add: (c) => classes.add(c),
      remove: (c) => classes.delete(c),
      contains: (c) => classes.has(c),
    },
  };
  b.state = state;
  return b;
}

function makeEnv(mode) {
  const buttons = [];
  const byDay = {};
  if (mode === 'full' || mode === 'missing-door-1') {
    const startDay = mode === 'missing-door-1' ? 2 : 1;
    for (let day = startDay; day <= 24; day++) {
      const cls = day === 24
        ? 'hw-engage-calendar__door is-today'
        : 'hw-engage-calendar__door is-locked';
      const b = makeButton(day, cls);
      if (day !== 24) { b.disabled = true; }
      buttons.push(b);
      byDay[day] = b;
    }
  } else if (mode === 'doorless') {
    const b6 = makeButton(6, 'hw-engage-calendar__door is-missed');
    b6.disabled = true;
    const b7 = makeButton(7, 'hw-engage-calendar__door is-today');
    const b8 = makeButton(8, 'hw-engage-calendar__door is-locked');
    b8.disabled = true;
    buttons.push(b6, b7, b8);
    byDay[6] = b6;
    byDay[7] = b7;
    byDay[8] = b8;
  } else if (mode === 'bonus-reload') {
    const b6 = makeButton(6, 'hw-engage-calendar__door is-missed');
    b6.disabled = true;
    const b7 = makeButton(7, 'hw-engage-calendar__door is-opened');
    b7.setAttribute('data-bonus-pending', '1');
    const b8 = makeButton(8, 'hw-engage-calendar__door is-locked');
    b8.disabled = true;
    buttons.push(b6, b7, b8);
    byDay[6] = b6;
    byDay[7] = b7;
    byDay[8] = b8;
  } else {
    const b6 = makeButton(6, 'hw-engage-calendar__door is-missed');
    b6.disabled = true;
    const b7 = makeButton(7, 'hw-engage-calendar__door is-today');
    const b8 = makeButton(8, 'hw-engage-calendar__door is-locked');
    b8.disabled = true;
    buttons.push(b6, b7, b8);
    byDay[6] = b6;
    byDay[7] = b7;
    byDay[8] = b8;
  }

  const result = { textContent: '' };
  const streakEl = { textContent: '' };
  // The cells mirror the template: every door sits in a cell, a day without a door
  // in the plan renders a cell with no button at all (mode doorless).
  const cells = (mode === 'doorless' ? [makeCell(null)] : []).concat(buttons.map(makeCell));
  const grid = {
    querySelector: (selector) => {
      if (selector === 'button.is-today') {
        return buttons.find((b) => b.classList.contains('is-today')) || null;
      }
      if (selector === 'button[data-bonus-pending="1"]') {
        return buttons.find((b) => b.getAttribute('data-bonus-pending') === '1') || null;
      }
      return null;
    },
    querySelectorAll: (selector) => {
      if (selector === 'button.is-today') {
        return buttons.filter((b) => b.classList.contains('is-today'));
      }
      if (selector === 'button[data-door]') {
        return buttons.slice();
      }
      if (selector === '.hw-engage-calendar__cell') {
        return cells;
      }
      return [];
    },
  };
  const root = {
    getAttribute: (name) => {
      if (name === 'data-endpoint') { return '/account/club/calendar/open'; }
      if (name === 'data-hw-engage-calendar') { return 'true'; }
      if (name === 'data-date') { return PAGES[process.argv[3]] || null; }
      if (name.indexOf('data-text-') === 0) {
        return TEXT[name.slice('data-text-'.length)] || null;
      }
      return null;
    },
    querySelector: (selector) => {
      if (selector === '.hw-engage-calendar__grid') { return grid; }
      if (selector === '[data-hw-engage-result]') { return result; }
      if (selector === '[data-hw-engage-streak]') { return streakEl; }
      return null;
    },
    querySelectorAll: (selector) => (selector === '[data-hw-engage-calendar]' ? [root] : []),
  };
  const reloads = [];
  const document = { querySelectorAll: (s) => (s === '[data-hw-engage-calendar]' ? [root] : []) };
  const window = { location: { reload: () => reloads.push(true) } };
  return { buttons, byDay, result, streakEl, reloads, document, window };
}

async function main() {
  const name = process.argv[3];
  assert.ok(RESPONSES[name] !== undefined || name === 'J5-network' || name === 'J9-bonus-retry' || name === 'J10-bonus-reload' || name === 'J11-expired-html', 'unknown scenario: ' + name);
  const env = makeEnv(name === 'J3' ? 'missing-door-1' : (name === 'J7' ? 'full' : (name === 'J8' ? 'doorless' : (name === 'J10-bonus-reload' ? 'bonus-reload' : 'small'))));
  let fetchCalls = 0;
  function assertXhrHeaders(init) {
    assert.ok(init && init.headers, 'fetch must pass headers');
    assert.strictEqual(init.headers['X-Requested-With'], 'XMLHttpRequest', 'must send X-Requested-With');
    assert.strictEqual(init.headers.Accept, 'application/json', 'must send Accept: application/json');
  }
  env.window.fetch = name === 'J5-network'
    ? (_url, init) => { assertXhrHeaders(init); return Promise.reject(new TypeError('network down')); }
    : (name === 'J11-expired-html'
      ? (_url, init) => {
        assertXhrHeaders(init);
        return Promise.resolve({
          status: 200,
          json: () => Promise.reject(new SyntaxError('Unexpected token <')),
        });
      }
      : (name === 'J9-bonus-retry'
        ? (_url, init) => {
          assertXhrHeaders(init);
          fetchCalls += 1;
          if (fetchCalls === 1) {
            return Promise.resolve({
              json: () => Promise.resolve({
                ok: true, date: '2026-12-07', door: 7, repeat: false, streak: 2,
                prize: { type: 'none', value: 0, issued: true },
                bonus: { points: 0, issued: false },
                bonusPending: true,
              }),
            });
          }
          return Promise.resolve({
            json: () => Promise.resolve({
              ok: true, date: '2026-12-07', door: 7, repeat: true, streak: 2,
              prize: { type: 'none', value: 0, issued: true },
              bonus: { points: 5, issued: true },
              bonusPending: false,
            }),
          });
        }
        : (name === 'J10-bonus-reload'
          ? (_url, init) => {
            assertXhrHeaders(init);
            fetchCalls += 1;
            return Promise.resolve({
              json: () => Promise.resolve({
                ok: true, date: '2026-12-07', door: 7, repeat: true, streak: 2,
                prize: { type: 'none', value: 0, issued: true },
                bonus: { points: 5, issued: true },
                bonusPending: false,
              }),
            });
          }
          : (_url, init) => { assertXhrHeaders(init); return Promise.resolve({ json: () => Promise.resolve(RESPONSES[name]) }); })));
  vm.runInNewContext(fs.readFileSync(process.argv[2], 'utf8'),
    { window: env.window, document: env.document, Promise });
  const today = name === 'J3' || name === 'J7' ? env.byDay[24] : env.byDay[7];
  if (name === 'J9-bonus-retry') {
    today.onclick();
    await new Promise((resolve) => setImmediate(resolve));
    await new Promise((resolve) => setImmediate(resolve));
    assert.strictEqual(env.byDay[7].classList.contains('is-opened'), true, 'door 7 is opened');
    assert.strictEqual(env.byDay[7].disabled, false, 'door 7 stays enabled while bonus is pending');
    assert.strictEqual(env.byDay[7].getAttribute('data-bonus-pending'), '1', 'door 7 carries data-bonus-pending');
    today.onclick();
    await new Promise((resolve) => setImmediate(resolve));
    await new Promise((resolve) => setImmediate(resolve));
    assert.strictEqual(fetchCalls, 2, 'retry click sends second open POST');
    assert.strictEqual(env.byDay[7].disabled, true, 'door 7 disables after bonus is issued');
    assert.strictEqual(env.byDay[7].getAttribute('data-bonus-pending'), null, 'data-bonus-pending cleared');
    assert.strictEqual(env.result.textContent, TEXT['prize-none'] + ' и бонус 5', 'result shows bonus points');
    return;
  }
  if (name === 'J10-bonus-reload') {
    assert.strictEqual(typeof today.onclick, 'function', 'reloaded bonus-pending door gets click handler');
    today.onclick();
    await new Promise((resolve) => setImmediate(resolve));
    await new Promise((resolve) => setImmediate(resolve));
    assert.strictEqual(fetchCalls, 1, 'reloaded pending door sends open POST');
    assert.strictEqual(env.byDay[7].disabled, true, 'door disables after bonus is issued on reload');
    assert.strictEqual(env.result.textContent, TEXT['prize-none'] + ' и бонус 5', 'result shows bonus points on reload');
    return;
  }
  today.onclick();
  await new Promise((resolve) => setImmediate(resolve));
  await new Promise((resolve) => setImmediate(resolve));

  if (name === 'J1') {
    assert.strictEqual(env.reloads.length, 1, 'reload for a mismatched answer date');
    assert.strictEqual(env.byDay[7].classList.contains('is-today'), true, 'door 7 stays today');
    assert.strictEqual(env.byDay[7].classList.contains('is-missed'), false, 'door 7 not marked missed');
    assert.strictEqual(env.byDay[7].state.textContent, '', 'door 7 state stays empty');
    assert.strictEqual(env.byDay[8].classList.contains('is-locked'), true, 'door 8 stays locked');
    assert.strictEqual(env.byDay[8].classList.contains('is-opened'), false, 'door 8 not marked opened');
    assert.strictEqual(env.result.textContent, '', 'result stays empty');
    assert.strictEqual(env.streakEl.textContent, '', 'streak untouched');
  } else if (name === 'J2' || name === 'J8') {
    assert.strictEqual(env.reloads.length, 0, 'no reload');
    assert.strictEqual(env.byDay[7].classList.contains('is-opened'), true, 'door 7 is-opened');
    assert.strictEqual(env.byDay[7].classList.contains('is-missed'), false, 'door 7 is not missed');
    assert.strictEqual(env.byDay[7].disabled, true, 'door 7 disabled');
    assert.strictEqual(env.byDay[7].state.textContent, TEXT['prize-none'] + ' и бонус 5',
      'door 7 state shows prize and bonus');
    assert.strictEqual(env.result.textContent, TEXT['prize-none'] + ' и бонус 5',
      'result shows prize and bonus');
    assert.strictEqual(env.streakEl.textContent, 'Серия: 1', 'streak updated from the answer');
  } else if (name === 'J3') {
    assert.strictEqual(env.reloads.length, 1,
      'reload called when the answered door is missing from the grid on the same date');
    assert.strictEqual(env.byDay[24].classList.contains('is-today'), true, 'door 24 stays today');
    assert.strictEqual(env.byDay[24].classList.contains('is-missed'), false, 'door 24 not marked missed');
    assert.strictEqual(env.result.textContent, '', 'result stays empty');
  } else if (name === 'J11-expired-html') {
    assert.strictEqual(env.reloads.length, 0, 'HTML 200 expired session does not reload');
    assert.strictEqual(env.byDay[7].classList.contains('is-today'), true, 'door 7 stays today');
    assert.strictEqual(env.byDay[7].disabled, false, 'door 7 stays enabled');
    assert.strictEqual(env.result.textContent, TEXT['error'], 'HTML 200 expired session shows error text');
  } else if (name === 'J4') {
    assert.strictEqual(env.reloads.length, 1, 'noDoor for the page day reloads the stale grid');
    assert.strictEqual(env.byDay[7].classList.contains('is-today'), true, 'door 7 stays today');
    assert.strictEqual(env.byDay[7].classList.contains('is-missed'), false, 'door 7 is not marked missed');
    assert.strictEqual(env.byDay[7].state.textContent, '', 'door 7 state stays empty');
    assert.strictEqual(env.byDay[8].classList.contains('is-locked'), true, 'door 8 untouched');
    assert.strictEqual(env.result.textContent, TEXT['no-door'], 'result shows the reason on the way to the reload');
  } else if (name === 'J6') {
    assert.strictEqual(env.reloads.length, 1, 'the stale tab reloads');
    assert.strictEqual(env.byDay[7].classList.contains('is-missed'), false, 'door 7 is not marked missed');
    assert.strictEqual(env.byDay[7].classList.contains('is-today'), true, 'door 7 stays today');
    assert.strictEqual(env.byDay[8].classList.contains('is-opened'), false, 'door 8 is not marked opened');
    assert.strictEqual(env.byDay[8].classList.contains('is-locked'), true, 'door 8 stays locked');
  } else if (name === 'J7') {
    assert.strictEqual(env.reloads.length, 1, 'reload when noDoor answers for another day');
    assert.strictEqual(env.byDay[24].classList.contains('is-today'), true, 'door 24 stays today');
    assert.strictEqual(env.byDay[24].classList.contains('is-missed'), false, 'door 24 is not marked missed');
    assert.strictEqual(env.byDay[24].state.textContent, '', 'door 24 state stays empty');
    assert.strictEqual(env.byDay[1].classList.contains('is-locked'), true, 'door 1 stays locked');
    assert.strictEqual(env.byDay[1].classList.contains('is-missed'), false, 'door 1 is not marked missed');
    assert.strictEqual(env.result.textContent, '', 'result stays empty');
  } else {
    const reasonKey = {
      'J5-awardingOff': 'awarding-off',
      'J5-notConfigured': 'not-configured',
      'J5-origin': 'origin-denied',
      'J5-network': 'error',
    }[name];
    assert.strictEqual(env.byDay[7].classList.contains('is-today'), true, 'door 7 stays today');
    assert.strictEqual(env.byDay[7].classList.contains('is-missed'), false, 'door 7 is not missed');
    assert.strictEqual(env.byDay[7].disabled, false, 'door 7 is clickable again');
    assert.strictEqual(env.result.textContent, TEXT[reasonKey], 'result shows the reason');
  }
}

main().catch((error) => {
  console.error(error && error.message ? error.message : String(error));
  process.exit(1);
});
"""


def run_node(harness: Path, script: Path, scenario: str) -> tuple[int, str]:
    node = shutil.which("node")
    assert node is not None, "node must exist when this test runs"
    done = subprocess.run(
        [node, str(harness), str(script), scenario],
        capture_output=True,
        text=True,
        timeout=60,
        check=False,
    )
    return done.returncode, (done.stdout + done.stderr).strip()


@pytest.fixture(scope="module")
def harness(tmp_path_factory) -> Path:
    path = tmp_path_factory.mktemp("engage-calendar-js") / "engage_calendar_js_harness.js"
    path.write_text(HARNESS.lstrip("\n"), encoding="utf-8")
    return path


@pytest.mark.parametrize("scenario", SCENARIOS)
def test_script_answers_with_the_server_door(harness: Path, scenario: str) -> None:
    if shutil.which("node") is None:
        pytest.skip("ОТКАЗ: node не установлен")
    code, out = run_node(harness, SCRIPT, scenario)
    assert code == 0, f"{scenario}: {out}"


@pytest.mark.parametrize("mutation", JS_MUTATIONS, ids=lambda m: m[0].split()[0])
def test_mutation_turns_scenario_red(harness: Path, tmp_path: Path, mutation: tuple) -> None:
    if shutil.which("node") is None:
        pytest.skip("ОТКАЗ: node не установлен")
    name, needle, replacement, scenario = mutation
    source = SCRIPT.read_text(encoding="utf-8")
    seen = source.count(needle)
    assert seen == 1, f"{name}: needle found {seen} times: {needle!r}"
    broken = tmp_path / "hollywool-engage.mutated.js"
    broken.write_text(source.replace(needle, replacement), encoding="utf-8")
    code, out = run_node(harness, broken, scenario)
    assert code != 0, f"{name}: mutation survived {scenario}\n{out}"
