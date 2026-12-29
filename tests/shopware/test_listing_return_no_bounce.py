"""Возврат в листинг не отбрасывает покупателя со страниц, открытых с PDP.

Дефект 08.10.2026: клик по карточке запоминал `{url: листинг, targetUrl: PDP}`, а
`restoreListingReturnState` на ЛЮБОЙ странице с referrer = PDP делал
`location.replace(листинг)`. Ссылки на пряжу с PDP схемы, логотип и checkout
открывались на долю секунды и возвращали в листинг.

Харнесс исполняет настоящие функции из main.js (вырезанные по имени) в Node.
"""

from __future__ import annotations

import json
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
STOREFRONT = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront"
MAIN_JS = STOREFRONT / "src/main.js"
DIST_JS = STOREFRONT / "dist/storefront/js/hollywool-perf/hollywool-perf.js"

HARNESS = r"""
const fs = require('fs');
const src = fs.readFileSync(process.argv[2], 'utf8');

function extract(name) {
  const start = src.indexOf('function ' + name + '(');
  if (start < 0) return null;
  let depth = 0;
  for (let i = src.indexOf('{', start); i < src.length; i++) {
    if (src[i] === '{') depth++;
    else if (src[i] === '}' && --depth === 0) return src.slice(start, i + 1);
  }
  return null;
}

const LISTING = 'https://hollywool.eu/Knitting-Patterns/?p=2';
const PDP = 'https://hollywool.eu/Cloudy-Turtleneck/HW-1';

function run(href, hasWrapper) {
  const log = { replaced: null, cleared: false };
  let state = { url: LISTING, normalizedUrl: LISTING, targetUrl: PDP, createdAt: Date.now() };
  const env = {
    window: { location: { href, replace: (u) => { log.replaced = u; } } },
    document: { querySelector: () => (hasWrapper ? {} : null) },
    URL,
    getStoredListingReturnState: () => state,
    setStoredListingReturnState: (s) => { state = s; },
    clearStoredListingReturnState: () => { log.cleared = true; },
    isEligibleListingReturnState: (s) => !!s,
    normalizeListingReturnUrl: (u) => String(u || '').split('#')[0],
    getListingUrlPage: () => 2,
    scrollToListingReturnCard: () => {},
  };
  env.window.requestAnimationFrame = () => {};
  const code = [extract('isSameListingPath') || '', extract('restoreListingReturnState')].join('\n');
  const names = Object.keys(env);
  new Function(...names, code + '\nrestoreListingReturnState(0);')(...names.map((n) => env[n]));
  return log;
}

console.log(JSON.stringify({
  yarnPdp: run('https://hollywool.eu/Rowan-Kidsilk-Haze/HW-2', false),
  checkout: run('https://hollywool.eu/checkout/confirm', false),
  sameListing: run('https://hollywool.eu/Knitting-Patterns/', true),
  otherListing: run('https://hollywool.eu/Yarn/', true),
  pdpReload: run(PDP, false),
}));
"""


def test_hollywool_perf_dist_is_byte_copy_of_main_js() -> None:
    assert DIST_JS.read_bytes() == MAIN_JS.read_bytes()


@pytest.mark.skipif(
    subprocess.run(["which", "node"], capture_output=True).returncode != 0,
    reason="node недоступен: поведенческий прогон невозможен",
)
def test_card_media_keyboard_does_not_capture_child_button() -> None:
    script = r"""
const fs = require('fs'), assert = require('assert');
const src = fs.readFileSync(process.argv[1], 'utf8');
const code = src.slice(src.indexOf('function bindMediaElementToLink('),
                       src.indexOf('function bindProductCardImageLinks('));
let handlers = {}, navigations = 0, prevented = 0;
const media = {dataset: {}, closest: () => null, setAttribute: () => {},
               addEventListener: (name, fn) => handlers[name] = fn};
const link = {href: '/product'};
new Function('media', 'link', 'followCardMediaLink', 'accessibilityLabels',
  code + '\nbindMediaElementToLink(media, link, "product");')(
    media, link, () => navigations++, {open: 'Open'});
for (const key of ['Enter', ' ']) {
  handlers.keydown({key, target: {}, preventDefault: () => prevented++});
}
assert.strictEqual(navigations, 0);
assert.strictEqual(prevented, 0);
for (const key of ['Enter', ' ']) {
  handlers.keydown({key, target: media, preventDefault: () => prevented++});
}
assert.strictEqual(navigations, 2);
assert.strictEqual(prevented, 2);
"""
    subprocess.run(["node", "-e", script, str(MAIN_JS)], check=True, timeout=30)


@pytest.mark.skipif(
    subprocess.run(["which", "node"], capture_output=True).returncode != 0,
    reason="node недоступен: поведенческий прогон невозможен",
)
def test_listing_return_redirects_only_back_onto_the_same_listing(tmp_path) -> None:
    harness = tmp_path / "harness.js"
    harness.write_text(HARNESS, encoding="utf-8")
    done = subprocess.run(["node", str(harness), str(MAIN_JS)], capture_output=True, text=True, timeout=30)
    assert done.returncode == 0, f"node harness failed: {done.stderr}"
    r = json.loads(done.stdout)

    # Страницы, открытые с PDP, остаются открытыми, состояние забыто.
    for page in ("yarnPdp", "checkout", "otherListing"):
        assert r[page]["replaced"] is None, page
        assert r[page]["cleared"] is True, page

    # Тот же листинг (без ?p) — возврат к запомненной странице сохранён.
    assert r["sameListing"]["replaced"] == "https://hollywool.eu/Knitting-Patterns/?p=2"

    # Перезагрузка самой PDP не трогает состояние: Back с PDP ещё восстановит листинг.
    assert r["pdpReload"]["replaced"] is None
    assert r["pdpReload"]["cleared"] is False
