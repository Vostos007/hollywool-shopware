"""Kit colour picker (owner 13.12): one row and a dialog with tabs instead of stacked role lists.

The real kit template renders on a stub base layout (Twig from tests/shopware/pdp_v2_render) with
the real snippets of each locale, kit-media.js and kit-page.css run in Chromium on top of the live
theme CSS. The kit is shaped like Tundra: main, yoke, contrast 1 and contrast 2 of one yarn.

Mock for screenshots: KIT_PICKER_MOCK_DIR=.agent/artifacts/kit-picker runs the layout test and
also writes the rendered pages and screenshots there.
"""

from __future__ import annotations

import json
import os
import shutil
import subprocess
from pathlib import Path
import re

import pytest

ROOT = Path(__file__).resolve().parents[2]
KITS = ROOT / "shopware/custom/plugins/HollywoolKnittingKits/src"
VIEWS = KITS / "Resources/views"
SNIPPETS = KITS / "Resources/snippet"
PERF_SNIPPETS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet"
THEME_CSS = ROOT / "tests/shopware/fixtures/pdp_v2/live_theme.css"
TWIG_AUTOLOAD = ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"
BUNDLE = "/bundles/hollywoolknittingkits/"
LOCALES = ("ru-RU", "en-GB", "de-DE", "fr-FR")

# trans looks the key up in the real snippet file and picks the plural form like Symfony does for
# these two families (ru: one/few/many, the others: one/other); interval prefixes are dropped.
_RENDER_PHP = r"""<?php
require $argv[1];
$views = $argv[2];
$snip = array_replace_recursive(json_decode(file_get_contents($argv[5]), true), json_decode(file_get_contents($argv[4]), true));
$ru = str_starts_with(basename($argv[4]), 'storefront.ru');
$read = static fn (string $p): string => str_replace(['sw_extends', 'sw_include'], ['extends', 'include'], file_get_contents($p));
$templates = ['@Storefront/storefront/base.html.twig' => '{% block base_content %}{% endblock %}'];
foreach (glob($views . '/storefront/page/kit/*.html.twig') as $f) {
    $templates['@HollywoolKnittingKits/storefront/page/kit/' . basename($f)] = $read($f);
}
$twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader($templates), ['strict_variables' => false]);
$trans = static function ($id, array $params = []) use ($snip, $ru) {
    $v = $snip;
    foreach (explode('.', (string) $id) as $k) {
        if (!is_array($v) || !array_key_exists($k, $v)) { return (string) $id; }
        $v = $v[$k];
    }
    if (!is_string($v)) { return (string) $id; }
    if (str_contains($v, '|') && isset($params['%count%'])) {
        $forms = array_map(static fn ($f) => preg_replace('/^\s*[\{\[][^\}\]]*[\}\]]\s*/', '', $f), explode('|', $v));
        $n = (int) $params['%count%'];
        $i = $ru ? (($n % 10 === 1 && $n % 100 !== 11) ? 0 : (($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20)) ? 1 : 2)) : ($n === 1 ? 0 : 1);
        $v = $forms[min($i, count($forms) - 1)];
    }
    return strtr($v, array_map('strval', $params));
};
$twig->addFilter(new \Twig\TwigFilter('trans', $trans, ['is_safe' => ['html']]));
foreach (['sw_sanitize', 'sw_encode_media_url'] as $f) {
    $twig->addFilter(new \Twig\TwigFilter($f, static fn ($v) => is_scalar($v) ? (string) $v : '', ['is_safe' => ['html']]));
}
$twig->addFilter(new \Twig\TwigFilter('currency', static fn ($v) => number_format((float) $v, 2, ',', ' ') . ' €', ['is_safe' => ['html']]));
foreach (['asset' => static fn (string $p): string => '/' . $p, 'path' => static fn (string $r, array $q = []): string => '/' . $r . ($q ? '?' . http_build_query($q) : ''),
    'seoUrl' => static fn ($r, $q = []) => '/' . $r, 'config' => static fn ($n) => null, 'theme_config' => static fn ($n) => null,
    'hollywool_shipping_estimate_weight' => static fn ($v = null) => null] as $n => $fn) {
    $twig->addFunction(new \Twig\TwigFunction($n, $fn));
}
echo $twig->render('@HollywoolKnittingKits/storefront/page/kit/index.html.twig', ['kit' => json_decode($argv[3], true), 'patternName' => 'Tundra']);
"""

# Tundra's 24 shades of BC Garn Loch Lomond GOTS (names as on the live page), colours approximate.
SHADES = [
    ("15", "графит", "#4a4a4c"), ("13", "Бежевый", "#cdb99a"), ("12", "Пини", "#c98f9a"), ("04", "Нуга", "#9a7a62"),
    ("02", "Петрольный", "#2f5e66"), ("19", "Песочный", "#d8c7a4"), ("08", "Шлам", "#8f8a7c"), ("06", "серебристый", "#b9b9b6"),
    ("25", "Светло-синий", "#8fb0cf"), ("26", "Тёмно-синий", "#243250"), ("27", "Светло-зелёный", "#b5c99a"), ("24", "луг зелёный", "#b5c99a"),
    ("09", "Медный", "#a8572f"), ("07", "Тёмно-коричневый", "#4a3328"), ("20", "Бордовый", "#6e1f2c"), ("01", "карри", "#c9962a"),
    ("17", "Мох", "#6b6a3a"), ("28", "Лесной зелёный", "#2f4a36"), ("30", "Белый Konfetti", "#efece4"), ("18", "Эрика", "#8d4f78"),
    ("11", "Огонь красный", "#c23a26"), ("03", "Джинсовый", "#4d6a8c"), ("29", "Розовый", "#e3a9b4"), ("05", "Чёрный", "#1c1c1c"),
]
ROLES = [("main", 8), ("yoke", 3), ("contrast_1", 1), ("contrast_2", 1)]
# v06 and v12 are sold out (back-in-stock form), v07 has 2 skeins: enough for a 1-skein contrast
# place only, too few for main (8) and the yoke (3).
LOW_STOCK = {"v06": 0, "v12": 0, "v07": 2}


def _kit(selection: dict[str, str] | None = None, stock: dict[str, int] | None = None, roles=ROLES, try_on=None, sketch=None,
         gallery=None, sizes=("M",), current="M", buyable=True) -> dict:
    selection = {"main": "v01", "yoke": "v02", "contrast_1": "v03", "contrast_2": "v04"} if selection is None else selection
    stock = stock or {}
    kit_roles = []
    for key, qty in roles:
        options = []
        for i, (num, name, hexv) in enumerate(SHADES, start=1):
            vid = f"v{i:02d}"
            have = stock.get(vid, 40)
            options.append({
                # As KitPageLoader: selectable = enough skeins for this role; notifiable = no stock at all.
                "id": vid, "hex": hexv, "stock": have, "selectable": have >= qty, "selected": selection.get(key) == vid,
                "notifiable": have == 0, "linePrice": 7.9 * qty,
                "product": {"parentId": "loch-lomond", "productNumber": f"BC-LL-{num}", "options": [{"translated": {"name": f"{num} {name}"}}],
                            "translated": {"name": "BC Garn Loch Lomond GOTS - " + name, "customFields": {}}},
            })
        kit_roles.append({"key": key, "kind": "yarn", "quantity": qty, "optional": False, "options": options})
    return {
        "patternKey": "tundra-sweater", "shortName": "Tundra", "roles": kit_roles, "selection": selection,
        "recipe": {"recipeKey": current.lower(), "sizeLabel": current, "revision": 1}, "recipes": [{"recipeKey": z.lower(), "sizeLabel": z} for z in sizes],
        "buyable": buyable, "hasChoice": True, "total": 120.0, "fingerprint": "f", "heldRoles": [],
        "presentation": {"tryOn": try_on} if try_on else {},
        "gallery": gallery if gallery is not None else ([{"id": "g1", "thumbnails": [], "translated": {"alt": "Tundra"}}] if try_on else []),
        "sketch": sketch,
    }


def _render(kit: dict, locale: str = "ru-RU") -> str:
    if not shutil.which("php"):
        pytest.skip("php is not installed")
    script = Path(os.environ.get("TMPDIR", "/tmp")) / f"kit_picker_render_{os.getpid()}.php"
    script.write_text(_RENDER_PHP, encoding="utf-8")
    try:
        return subprocess.run(
            ["php", str(script), str(TWIG_AUTOLOAD), str(VIEWS), json.dumps(kit), str(SNIPPETS / f"storefront.{locale}.json"), str(PERF_SNIPPETS / f"storefront.{locale}.json")],
            check=True, capture_output=True, text=True,
        ).stdout
    finally:
        script.unlink(missing_ok=True)


def _tundra_media() -> tuple[dict, dict]:
    fit = KITS / "Resources/public/kit-fit"
    try_on = json.loads(subprocess.run(
        ["php", "-r", f"require '{KITS / 'Kit/KitPresentation.php'}'; echo json_encode(\\Hollywool\\KnittingKits\\Kit\\KitPresentation::tryOnFromDisk('tundra-sweater', '{fit}'));"],
        check=True, capture_output=True, text=True,
    ).stdout)
    svg = (KITS / "Resources/kit-sketches/tundra-sweater.en.svg").read_text(encoding="utf-8")
    return try_on, {"key": "tundra-sweater", "svg": svg}


# The theme fixture (live_theme.css, 08.12) predates the step heading of 11.12: number chip, then
# title and hint in one column (theme-project .../redesign/_kit.scss, `&__step-head`). Live has it
# (13.12: title 22px tall, hint 3px below, no overlap); the stale fixture pulls the hint 12px up
# into the title. These are the current source rules; test_theme_catchup_matches_the_source keeps
# them in step with the SCSS.
THEME_CATCHUP = (
    ".hwk .hwk__step-head{display:flex;align-items:center;gap:10px}"
    ".hwk .hwk__step-head-text{min-width:0}"
    ".hwk .hwk__step-head .hwk__step-title{margin:0}"
    ".hwk .hwk__step-head .hwk__step-hint{margin:3px 0 0}"
    ".hwk .hwk__step--headed::before{content:none}"
    ".hwk .hwk__step-num{display:grid;flex:none;place-items:center;width:29px;height:29px;border-radius:50%}"
)
KIT_SCSS = ROOT / "theme-project/HollywoolTheme/src/Resources/app/storefront/src/scss/redesign/_kit.scss"


# Owner 13.12: texts never overlap. Every visible element with its own text in the scope: its text
# line boxes (trimmed to the line height, clipped by scrolling ancestors) must not cross another
# element's by more than 1px unless one holds the other, and no box may overflow sideways unless
# it ends in an ellipsis by design.
TEXT_PROBE = """(scopeSel) => {
  const scopes = [...document.querySelectorAll(scopeSel)];
  const visible = (n) => {
    if (n.closest('[hidden]')) return false;
    for (let x = n; x && x.nodeType === 1; x = x.parentElement) {
      const cs = getComputedStyle(x);
      if (cs.display === 'none' || cs.visibility === 'hidden') return false;
    }
    if (n.checkVisibility && !n.checkVisibility({ contentVisibilityAuto: true, visibilityProperty: true })) return false;
    return n.getClientRects().length > 0;
  };
  const items = [];
  const over = [];
  scopes.forEach((scope) => scope.querySelectorAll('*').forEach((n) => {
    if (n.closest('svg') || ['SCRIPT', 'STYLE', 'TEMPLATE', 'NOSCRIPT', 'OPTION'].includes(n.tagName)) return;
    const texts = [...n.childNodes].filter((c) => c.nodeType === 3 && c.textContent.trim());
    if (!texts.length || !visible(n)) return;
    const cs = getComputedStyle(n);
    // Text line boxes: a glyph run trimmed to the line height (a font's ascent/descent may exceed
    // a tight line height without the lines touching), clipped by scrolling/clipping ancestors.
    const lh = parseFloat(cs.lineHeight);
    const clips = [];
    for (let x = n.parentElement; x; x = x.parentElement) {
      const o = getComputedStyle(x);
      if (o.overflowX !== 'visible' || o.overflowY !== 'visible') clips.push(x.getBoundingClientRect());
    }
    const rects = [];
    texts.forEach((t) => { const r = document.createRange(); r.selectNodeContents(t); [...r.getClientRects()].forEach((q) => {
      let top = q.top, bottom = q.bottom, left = q.left, right = q.right;
      if (Number.isFinite(lh) && q.height > lh) { const mid = (top + bottom) / 2; top = mid - lh / 2; bottom = mid + lh / 2; }
      clips.forEach((c) => { top = Math.max(top, c.top); bottom = Math.min(bottom, c.bottom); left = Math.max(left, c.left); right = Math.min(right, c.right); });
      if (right - left > 1 && bottom - top > 1) rects.push({ top, bottom, left, right });
    }); });
    if (!rects.length) return;
    const box = n.getBoundingClientRect();
    if (box.width <= 1 || box.height <= 1) return; // visually hidden
    items.push({ n, rects, label: (n.className || n.tagName) + ': ' + n.textContent.trim().slice(0, 40) });
    if (cs.display !== 'inline' && n.scrollWidth > n.clientWidth + 1 && cs.textOverflow !== 'ellipsis') {
      over.push(items[items.length - 1].label + ' [' + n.scrollWidth + '>' + n.clientWidth + ']');
    }
  }));
  const hits = [];
  for (let i = 0; i < items.length; i++) for (let j = i + 1; j < items.length; j++) {
    const a = items[i], b = items[j];
    if (a.n.contains(b.n) || b.n.contains(a.n)) continue;
    // An open tooltip is an overlay by design (it floats over the photo or the tiles); its own
    // fit is checked apart (_assert_tooltip_fits), its text still counts for overflow above.
    if (a.n.closest('[role="tooltip"]') || b.n.closest('[role="tooltip"]')) continue;
    let worst = 0;
    a.rects.forEach((p) => b.rects.forEach((q) => {
      const w = Math.min(p.right, q.right) - Math.max(p.left, q.left);
      const h = Math.min(p.bottom, q.bottom) - Math.max(p.top, q.top);
      if (w > 1 && h > 1) worst = Math.max(worst, Math.min(w, h));
    }));
    if (worst > 0) hits.push(a.label + ' X ' + b.label + ' (' + Math.round(worst) + 'px)');
  }
  return { count: items.length, hits, over };
}"""


def _late_script_step_gap(browser, html: str, width: int) -> float:
    """Empty room under the colour step's content after a slow script (held until the page has
    painted, then served) folded the lists into the row. No height is held (owner 13.12, round 8):
    a late script may shift the page once, but must leave no empty block."""
    import time

    held = []
    page = browser.new_page(viewport={"width": width, "height": 844 if width < 768 else 900})
    fit = KITS / "Resources/public/kit-fit"
    page.route(f"**{BUNDLE}kit-fit/**", lambda r: r.fulfill(path=str(fit / r.request.url.split(BUNDLE + "kit-fit/", 1)[1].split("?")[0])))
    page.route(f"**{BUNDLE}kit-page.css", lambda r: r.fulfill(body="", content_type="text/css"))
    page.route("http://kit.test/", lambda r: r.fulfill(body=html, content_type="text/html"))
    page.route(f"**{BUNDLE}kit-media.js", lambda r: held.append(r))
    page.goto("http://kit.test/", wait_until="commit")
    page.wait_for_selector(f'script[src$="{BUNDLE}kit-media.js"]', state="attached")
    # The buyer opened the lists while the script was on its way: the tallest step it can fold.
    page.evaluate("() => document.querySelectorAll('.hwk__form .colours details').forEach((d) => { d.open = true; })")
    page.evaluate("() => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)))")
    while not held:
        time.sleep(0.05)
        page.evaluate("1")
    held[0].fulfill(path=str(KITS / "Resources/public/kit-media.js"), content_type="text/javascript")
    page.wait_for_selector(".hwk.is-picker-ready", state="attached")
    page.evaluate("() => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)))")
    gap = page.evaluate("""() => {
        const s = document.querySelector('.hwk__form .colours'), cs = getComputedStyle(s);
        const kids = [...s.children].filter((n) => n.getClientRects().length);
        const end = Math.max(...kids.map((n) => n.getBoundingClientRect().bottom + parseFloat(getComputedStyle(n).marginBottom)));
        return s.getBoundingClientRect().bottom - parseFloat(cs.paddingBottom) - parseFloat(cs.borderBottomWidth) - end;
    }""")
    page.close()
    return gap


def _assert_tooltip_fits(page, where: str) -> str:
    """The open tooltip lies inside the dialog and the viewport and leaves its button visible."""
    r = page.evaluate("""() => {
        const t = document.querySelector('dialog.hwk__picker [role="tooltip"]:not([hidden])');
        if (!t) return null;
        const a = document.querySelector('[aria-describedby="' + t.id + '"]');
        const b = t.getBoundingClientRect(), d = t.closest('dialog').getBoundingClientRect(), q = a.getBoundingClientRect();
        const covers = Math.min(b.right, q.right) - Math.max(b.left, q.left) > 1 && Math.min(b.bottom, q.bottom) - Math.max(b.top, q.top) > 1;
        return { text: t.textContent, inside: b.left >= d.left - 0.5 && b.right <= d.right + 0.5 && b.top >= d.top - 0.5 && b.bottom <= d.bottom + 0.5
                 && b.left >= 0 && b.right <= innerWidth + 0.5, covers };
    }""")
    assert r and r["text"] and r["inside"] and not r["covers"], f"{where}: {r}"
    return r["text"]


# Codex/owner 13.12 round 8: the hint (.hwk__picker-status) covered the tiles while TEXT_PROBE
# passed (a tile's text was hidden under it, so no two text boxes crossed). With the hint shown,
# its box must not cross any tile's box as far as the tile shows in the scroll area.
STATUS_PROBE = """() => {
  const d = document.querySelector('dialog.hwk__picker');
  const st = d.querySelector('.hwk__picker-status');
  if (!st || !st.textContent.trim() || !st.getClientRects().length) return { shown: false, hits: [] };
  const s = st.getBoundingClientRect();
  const body = d.querySelector('.hwk__picker-body').getBoundingClientRect();
  const hits = [];
  d.querySelectorAll('[role="tabpanel"]:not([hidden]) .hwk__picker-tile').forEach((t) => {
    const r = t.getBoundingClientRect();
    const top = Math.max(r.top, body.top, s.top), bottom = Math.min(r.bottom, body.bottom, s.bottom);
    const left = Math.max(r.left, body.left, s.left), right = Math.min(r.right, body.right, s.right);
    if (right - left > 1 && bottom - top > 1) {
      const on = document.elementFromPoint((left + right) / 2, (top + bottom) / 2);
      hits.push(t.dataset.id + ' ' + Math.round(bottom - top) + 'px under ' + (on ? on.className : '?'));
    }
  });
  return { shown: true, hits, height: s.height, bg: getComputedStyle(st).backgroundColor,
           fits: st.scrollHeight <= st.clientHeight + 1 && st.scrollWidth <= st.clientWidth + 1 };
}"""
STATUS_HEIGHT = "() => document.querySelector('dialog.hwk__picker .hwk__picker-status').getBoundingClientRect().height"


def _assert_status_clear_of_tiles(page, where: str, empty_height: float) -> None:
    r = page.evaluate(STATUS_PROBE)
    assert r["shown"], f"{where}: no hint shown, the check lost its point"
    assert not r["hits"], f"{where}: the hint covers tiles {r['hits']}"
    # Its own row: solid (tiles cut at the scroll edge read as covered under a see-through hint),
    # the whole text inside, and as tall as when empty (nothing jumps).
    assert r["bg"] not in ("rgba(0, 0, 0, 0)", "transparent"), f"{where}: the hint row is see-through"
    assert r["fits"], f"{where}: the hint text does not fit its row"
    assert empty_height > 0 and abs(r["height"] - empty_height) < 1, f"{where}: hint row {r['height']}px, empty {empty_height}px"


def _assert_no_text_overlap(page, scope: str, where: str) -> int:
    r = page.evaluate(TEXT_PROBE, scope)
    assert r["count"] > 5, f"{where}: probe found no text in {scope}"
    assert not r["hits"] and not r["over"], f"{where}: {r['hits']} {r['over']}"
    return r["count"]


def test_theme_catchup_matches_the_source() -> None:
    scss = KIT_SCSS.read_text(encoding="utf-8")
    for rule in ("&__step-head {\n        display: flex;\n        align-items: center;\n        gap: 10px;",
                 "&__step-head &__step-title {\n        margin: 0;", "&__step-head &__step-hint {\n        margin: 3px 0 0;",
                 "&__step--headed::before {\n        content: none;",
                 "&__step-num {\n        display: grid;\n        flex: none;\n        place-items: center;\n        width: 29px;\n        height: 29px;\n        border-radius: 50%;"):
        assert rule in scss, rule


def test_text_probe_catches_the_stale_step_heading_overlap_in_chromium() -> None:
    """Negative run of the overlap gate: the stale fixture alone pulls the hint into the title."""
    from playwright.sync_api import sync_playwright

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, _page(_render(_kit()), catchup=False), 390)
        hits = page.evaluate(TEXT_PROBE, ".hwk__form")["hits"]
        browser.close()
    assert any("hwk__step-title" in h and "hwk__step-hint" in h for h in hits), hits


def _page(html: str, theme: bool = True, catchup: bool = True) -> str:
    css = (KITS / "Resources/public/kit-page.css").read_text(encoding="utf-8")
    theme_css = THEME_CSS.read_text(encoding="utf-8") if theme else ""
    return f"<!doctype html><html><head><meta charset='utf-8'><meta name='viewport' content='width=device-width'><style>{theme_css}{THEME_CATCHUP if theme and catchup else ""}</style><style>{css}</style></head><body><main class='container'>{html}</main></body></html>"


def _open(browser, html: str, width: int, recalc=None, errors=None, script: bool | str = True, routes=None, height=None):
    """The page as served, kit-media.js from its <script defer> tag: True serves it, False fails
    the load, "hold" never answers (the page as it looks while the script is on its way)."""
    page = browser.new_page(viewport={"width": width, "height": height or (844 if width < 768 else 900)})
    if errors is not None:
        page.on("pageerror", lambda e: errors.append(str(e)))
    fit = KITS / "Resources/public/kit-fit"
    page.route(f"**{BUNDLE}kit-fit/**", lambda r: r.fulfill(path=str(fit / r.request.url.split(BUNDLE + "kit-fit/", 1)[1].split("?")[0])))
    page.route(f"**{BUNDLE}kit-page.css", lambda r: r.fulfill(body="", content_type="text/css"))
    page.route("**/frontend.hollywool.kit.recalc*", recalc or (lambda r: r.fulfill(status=500, body="")))
    page.route("http://kit.test/", lambda r: r.fulfill(body=html, content_type="text/html"))
    for pattern, handler in (routes or {}).items():
        page.route(pattern, handler)
    js = KITS / "Resources/public/kit-media.js"
    if script == "hold":
        page.route(f"**{BUNDLE}kit-media.js", lambda r: None)
        page.goto("http://kit.test/", wait_until="commit")
        page.wait_for_selector(f'script[src$="{BUNDLE}kit-media.js"]', state="attached")
        return page
    page.route(f"**{BUNDLE}kit-media.js", (lambda r: r.fulfill(path=str(js), content_type="text/javascript")) if script else (lambda r: r.abort()))
    page.goto("http://kit.test/")
    return page


def test_template_marks_picker_roles_without_any_stock_number() -> None:
    html = _render(_kit(stock={**LOW_STOCK, "v05": 500}))
    assert html.count("data-hw-kit-picker-open") == 1
    assert html.count("data-hw-kit-pick=") == 4
    # main gets its own group; the three other roles of one yarn share one.
    assert 'data-hw-kit-role="main" data-hw-kit-pick="main"' in html
    assert html.count('data-hw-kit-pick="yarn-loch-lomond"') == 3
    # Owner 13.12: no skein count of any shade reaches the page, only the per-role boolean.
    assert "data-stock" not in html and "500" not in html
    # Sold-out shades carry their product for the back-in-stock form; short ones do not.
    assert html.count('data-notify="') == 2 * 4
    assert "BC-LL-19" in html and "BC-LL-06" not in html  # v06 is shade 19; v08 (shade 06) is in stock
    # The list hides shades too short for its role (owner 10.12); the picker still gets them.
    assert html.count('is-unavailable" hidden') >= 2 * 4
    assert html.count("<template data-hw-kit-picker-notify>") == 1
    assert 'name="notificationConsent"' in html and "frontend.hollywool.product_subscription.subscribe" in html
    assert 'data-hollywool-subscribe-product' in html
    # Every snippet the picker reads is translated in all four locales.
    for locale in LOCALES:
        snip = json.loads((SNIPPETS / f"storefront.{locale}.json").read_text(encoding="utf-8"))["hwKit"]["picker"]
        assert set(snip) == {"open", "title", "contrastTab", "contrastOne", "heldTab", "slotsHint", "howTo", "slotEmpty", "clearHint", "full", "taken", "low", "fewLeft", "notifyTitle", "done", "cancel", "close"}
        out = _render(_kit(), locale)
        assert "hwKit.picker." not in out and "hollywool.stock." not in out, locale


def test_one_role_kits_and_optional_roles_keep_the_plain_lists() -> None:
    one = _render(_kit(selection={"main": "v01"}, roles=[("main", 5)]))
    assert 'class="hwk__pick"' not in one and "data-hw-kit-picker-open" not in one and "data-hw-kit-pick=" not in one and "data-stock=" not in one
    # Its back-in-stock template is there all the same: a recalc can bring the picker (Codex 13.12).
    assert one.count("<template data-hw-kit-picker-notify>") == 1
    kit = _kit()
    kit["roles"][3]["optional"] = True
    html = _render(kit)
    assert html.count("data-hw-kit-pick=") == 3
    assert 'data-hw-kit-role="contrast_2">' in html


def _multipart(body: str) -> dict[str, list[str]]:
    fields: dict[str, list[str]] = {}
    for name, value in re.findall(r'name="([^"]+)"\r\n\r\n(.*?)\r\n', body):
        fields.setdefault(name, []).append(value)
    return fields


def test_picker_slots_low_shades_notify_and_one_recalc_in_chromium() -> None:
    from playwright.sync_api import sync_playwright

    html = _page(_render(_kit(selection={"main": "v01", "yoke": "", "contrast_1": "", "contrast_2": ""}, stock=LOW_STOCK)), theme=False)
    posts: list[dict] = []
    subs: list[dict] = []

    def recalc(route):
        posts.append(_multipart(route.request.post_data or ""))
        route.fulfill(body=html, content_type="text/html")  # the same page as the fragment

    def subscribe(route):
        subs.append(_multipart(route.request.post_data or ""))
        route.fulfill(body='{"success": true, "message": "ok"}', content_type="application/json")

    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390, recalc=recalc, errors=errors)
        page.route("**/frontend.hollywool.product_subscription.subscribe", subscribe)
        assert page.is_visible("[data-hw-kit-picker-open]")
        assert not page.is_visible('fieldset[data-hw-kit-role="yoke"]')
        page.click("[data-hw-kit-picker-open]")
        dlg = page.locator("dialog.hwk__picker")
        assert dlg.evaluate("d => d.open")
        tabs = dlg.locator('[role="tab"]')
        assert tabs.count() == 2
        # Opens on the first tab with an empty place: the contrast tab.
        assert tabs.nth(1).get_attribute("aria-selected") == "true"
        panel = dlg.locator('[role="tabpanel"]:not([hidden])')
        slots = dlg.locator(".hwk__picker-slot")
        assert slots.count() == 3
        ids = panel.locator(".hwk__picker-tile").evaluate_all("ts => ts.map((t) => t.dataset.id)")
        # Sold-out shades come last, under their heading; v07 (2 skeins) still fits a contrast place.
        assert ids[-2:] == ["v06", "v12"] and "v07" in ids[:-2] and len(ids) == 24
        assert panel.locator(".hwk__picker-low").count() == 1
        # A short shade shows its own colour (v06 = 19 Песочный #d8c7a4), not the grey placeholder,
        # is struck through (not colour alone), and its name keeps 4.5:1 contrast.
        low = page.evaluate("""() => {
            const t = document.querySelector('dialog.hwk__picker .hwk__picker-tile.is-low[data-id="v06"]');
            const sw = t.querySelector('.hwk__picker-swatch');
            const rgb = (c) => c.match(/[\\d.]+/g).slice(0, 3).map(Number);
            const lum = (c) => { const v = rgb(c).map((x) => { x /= 255; return x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4; }); return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2]; };
            let bg = 'rgb(255, 255, 255)';
            for (let x = t; x; x = x.parentElement) { const c = getComputedStyle(x).backgroundColor; if (c !== 'rgba(0, 0, 0, 0)') { bg = c; break; } }
            const fg = getComputedStyle(t.querySelector('.hwk__picker-name')).color;
            const [a, b] = [lum(fg), lum(bg)].sort((p, q) => q - p);
            return { swatch: getComputedStyle(sw).backgroundColor, filter: getComputedStyle(sw).filter, strike: getComputedStyle(sw, '::after').backgroundImage, opacity: getComputedStyle(t).opacity, contrast: (a + 0.05) / (b + 0.05) };
        }""")
        assert low["swatch"] == "rgb(216, 199, 164)" and low["swatch"] != "rgb(243, 241, 234)", low
        assert low["filter"] == "none" and "linear-gradient" in low["strike"] and low["opacity"] == "1" and low["contrast"] >= 4.5, low
        tile = lambda v: panel.locator(f'.hwk__picker-tile[data-id="{v}"]')  # noqa: E731
        # The first place is the 3-skein yoke: v07 is off for it.
        assert tile("v07").is_disabled()
        tile("v02").click()  # -> place 1 (yoke)
        assert tile("v07").is_enabled()  # the next place is a 1-skein contrast
        tile("v07").click()  # -> place 2
        assert "1" in tile("v02").inner_text() and "2" in tile("v07").inner_text()
        # One shade, one place: arm the empty place 3, tap v02 (place 1) -> it clears, no copy.
        slots.nth(2).click()
        tile("v02").click()
        names = [slots.nth(n).get_attribute("aria-label").split(": ")[-1] for n in range(3)]
        assert tile("v02").get_attribute("aria-pressed") == "false"
        assert names[0] == names[2] and "Шлам" in names[1], names
        tile("v03").click()  # -> place 1 (the emptied one)
        tile("v04").click()  # -> place 3
        tile("v05").click()  # all full: refused with a message
        assert dlg.locator(".hwk__picker-status").inner_text().strip()
        # Keyboard: Space on a tile keeps the focus on that (rebuilt) tile.
        tile("v04").focus()
        page.keyboard.press("Space")
        assert page.evaluate("document.activeElement.dataset.id") == "v04"
        assert tile("v04").get_attribute("aria-pressed") == "false"
        page.keyboard.press("Space")
        assert tile("v04").get_attribute("aria-pressed") == "true"
        # A sold-out shade is not placed: it opens the back-in-stock form for that very variant.
        tile("v06").click()
        assert tile("v06").get_attribute("aria-pressed") == "false"
        nf = dlg.locator(".hwk__picker-notify form[data-hollywool-product-subscription]")
        assert nf.count() == 1
        assert nf.locator('input[name="productId"]').input_value() == "v06"
        assert nf.locator('input[name="productNumber"]').input_value() == "BC-LL-19"
        assert nf.locator("[data-hollywool-subscribe-product]").get_attribute("data-product-number") == "BC-LL-19"
        assert page.evaluate("document.activeElement.name") == "email"
        page.keyboard.type("buyer@example.org")
        nf.locator('input[name="notificationConsent"]').check()
        nf.locator("[data-hollywool-subscribe-product]").click()
        page.wait_for_function("document.querySelector('.hwk__picker-notify [data-hollywool-product-subscription-message]').textContent === 'ok'")
        # A shade with some stock but too little for main gets a line, never the form.
        tabs.nth(0).click()
        panel = dlg.locator('[role="tabpanel"]:not([hidden])')
        main_ids = panel.locator(".hwk__picker-tile.is-low").evaluate_all("ts => ts.map((t) => t.dataset.id)")
        assert main_ids == ["v06", "v07", "v12"], main_ids
        panel.locator('.hwk__picker-tile[data-id="v07"]').click()
        assert dlg.locator(".hwk__picker-notify form").count() == 0
        assert dlg.locator(".hwk__picker-notify").inner_text().strip()
        # Cancel keeps the radios untouched and sends no recalculation.
        dlg.locator(".hwk__picker-cancel").click()
        assert not page.locator("dialog.hwk__picker").count()
        assert page.evaluate("document.querySelector('input[name=\"role[yoke]\"]:checked')") is None
        assert posts == []
        # Again, then Done: one recalc with every role.
        page.click("[data-hw-kit-picker-open]")
        dlg = page.locator("dialog.hwk__picker")
        panel = dlg.locator('[role="tabpanel"]:not([hidden])')
        for v in ("v02", "v03", "v04"):
            panel.locator(f'.hwk__picker-tile[data-id="{v}"]').click()
        dlg.locator(".hwk__picker-done").focus()
        page.keyboard.press("Enter")
        page.wait_for_function("document.activeElement && document.activeElement.id === 'hwk-pick-open' && !document.querySelector('[data-hw-kit-form]').classList.contains('is-busy')")
        # The form swap keeps the focus on the row's button (it has an id for captureFocus).
        assert page.evaluate("document.activeElement.id") == "hwk-pick-open"
        browser.close()
    assert len(posts) == 1, posts
    sent = posts[0]
    assert sent["role[main]"] == ["v01"]
    assert sent["role[yoke]"] == ["v02"] and sent["role[contrast_1]"] == ["v03"] and sent["role[contrast_2]"] == ["v04"]
    assert len(subs) == 1 and subs[0]["productId"] == ["v06"] and subs[0]["notificationConsent"] == ["1"]
    assert not errors, errors


def test_picker_preview_recolours_try_on_and_sketch_in_chromium() -> None:
    from playwright.sync_api import sync_playwright

    try_on, sketch = _tundra_media()
    html = _page(_render(_kit(try_on=try_on, sketch=sketch)), theme=False)
    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390, errors=errors)
        page.click("[data-hw-kit-picker-open]")
        frame = "dialog.hwk__picker .hwk__fit-frame"
        page.wait_for_function(f"document.querySelector('{frame}').dataset.mode === 'selected'", timeout=20000)
        key = page.evaluate(f"document.querySelector('{frame}').dataset.hwKitDraftKey")
        page.locator('dialog.hwk__picker [role="tab"]').nth(0).click()
        page.locator('dialog.hwk__picker [role="tabpanel"]:not([hidden]) .hwk__picker-tile').nth(10).click()
        page.wait_for_function(f"document.querySelector('{frame}').dataset.hwKitDraftKey !== {json.dumps(key)} && document.querySelector('{frame}').getAttribute('aria-busy') === 'false'", timeout=20000)
        assert "#b5c99a" in page.evaluate(f"document.querySelector('{frame}').dataset.hwKitDraftKey")
        page.locator("dialog.hwk__picker .hwk__picker-views button").nth(1).click()
        assert page.evaluate("getComputedStyle(document.querySelector('dialog.hwk__picker .hwk__picker-sketch')).getPropertyValue('--hws-shade-1').trim()") == "#b5c99a"
        page.keyboard.press("Escape")
        assert not page.locator("dialog.hwk__picker").count()
        # The page's own sketch keeps the chosen shade.
        assert "#4a4a4c" in (page.get_attribute("#hwk-view-colors [data-hw-kit-scheme]", "style") or "")
        browser.close()
    assert not errors, errors


def test_picker_fits_390_and_1440_in_all_locales_in_chromium() -> None:
    from playwright.sync_api import sync_playwright

    try_on, sketch = _tundra_media()
    mock_dir = os.environ.get("KIT_PICKER_MOCK_DIR")
    out = Path(mock_dir) if mock_dir else None
    if out:
        out.mkdir(parents=True, exist_ok=True)
    measure = """() => {
        const d = document.querySelector('dialog.hwk__picker');
        const r = d.getBoundingClientRect();
        const over = [...d.querySelectorAll('.hwk__picker-tabs, .hwk__picker-body, .hwk__picker-slots, .hwk__picker-grid, .hwk__picker-foot, .hwk__picker-views')]
            .filter((n) => n.scrollWidth > n.clientWidth + 1).map((n) => n.className);
        const small = [...d.querySelectorAll('button')].filter((b) => b.getClientRects().length)
            .map((b) => [b.className || b.textContent.trim(), Math.round(b.getBoundingClientRect().height), Math.round(b.getBoundingClientRect().width)])
            .filter(([, h, w]) => h < 44 || w < 44);
        const row = document.querySelector('.hwk__pick');
        // Owner 13.12: at least two full rows of tiles in the open tab without scrolling.
        const body = d.querySelector('.hwk__picker-body').getBoundingClientRect();
        const full = [...d.querySelectorAll('[role="tabpanel"]:not([hidden]) .hwk__picker-tile')].filter((t) => {
            const b = t.getBoundingClientRect(); return b.top >= body.top - 0.5 && b.bottom <= body.bottom + 0.5; });
        const rows = new Set(full.map((t) => Math.round(t.getBoundingClientRect().top))).size;
        return { rows, inView: r.left >= 0 && r.right <= innerWidth + 0.5 && r.top >= -0.5 && r.bottom <= innerHeight + 0.5,
                 over, small, rowOver: row.scrollWidth > row.clientWidth + 1, docOver: document.documentElement.scrollWidth > innerWidth };
    }"""
    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        for locale in LOCALES:
            html = _page(_render(_kit(selection={"main": "v01", "yoke": "v02", "contrast_1": "", "contrast_2": ""}, stock=LOW_STOCK, try_on=try_on, sketch=sketch), locale))
            if out:
                script = (KITS / "Resources/public/kit-media.js").read_text(encoding="utf-8")
                (out / f"tundra-{locale}.html").write_text(html.replace("</body>", f"<script>{script}</script></body>"), encoding="utf-8")
            for width in (390, 1440):
                # The lists fold into the row when the script starts; a late script may shift the
                # page once but leaves no empty block (round 8: no height is held).
                gap = _late_script_step_gap(browser, html, width)
                assert abs(gap) <= 2, f"{locale} {width}: {gap}px of empty room under the colour step after a late script"
                page = _open(browser, html, width, errors=errors)
                _assert_no_text_overlap(page, ".hwk__form", f"{locale} {width} sheet closed")
                # The page's media tabs (Original / on the photo / on the sketch) wrap, never clip
                # (owner 13.12, fr 1440): every text line inside its button, font size untouched.
                views = page.evaluate("""() => [...document.querySelectorAll('.hwk__views button')].map((b) => {
                    const r = b.getBoundingClientRect(), g = document.createRange(); g.selectNodeContents(b);
                    const lines = [...g.getClientRects()];
                    const cs = getComputedStyle(b);
                    return { t: b.textContent.trim(), shown: !b.hidden && b.getClientRects().length > 0 && cs.visibility !== 'hidden' && r.width > 1 && r.height > 1, clip: b.scrollHeight > b.clientHeight + 1 || b.scrollWidth > b.clientWidth + 1,
                             out: lines.some((q) => q.top < r.top - 0.5 || q.bottom > r.bottom + 0.5 || q.left < r.left - 0.5 || q.right > r.right + 0.5) };
                })""")
                # Three tabs (Original, on the photo, on the sketch), all shown: one that vanished
                # must not pass as "nothing clipped" (Codex round 8b).
                shown = [v for v in views if v["shown"]]
                assert len(shown) == 3, (locale, width, views)
                assert not [v for v in shown if v["clip"] or v["out"]], (locale, width, views)
                if out:
                    page.locator(".hwk__pick").scroll_into_view_if_needed()
                    page.screenshot(path=str(out / f"row-{locale}-{width}.png"))
                page.click("[data-hw-kit-picker-open]")
                page.wait_for_function("document.querySelector('dialog.hwk__picker .hwk__fit-frame').dataset.mode === 'selected'", timeout=20000)
                _assert_no_text_overlap(page, "dialog.hwk__picker", f"{locale} {width} contrast tab")
                m = page.evaluate(measure)
                # Owner 13.12 (second look): at least the first full row of tiles in view.
                assert m["rows"] >= 1, f"{locale} {width}: {m}"
                assert m["inView"] and not m["over"] and not m["small"] and not m["rowOver"] and not m["docOver"], f"{locale} {width}: {m}"
                # The photo is as large as the rest allows: full width on a phone, most of the height.
                ph = page.evaluate("""() => { const s = document.querySelector('dialog.hwk__picker .hwk__picker-stage').getBoundingClientRect();
                    const d = document.querySelector('dialog.hwk__picker').getBoundingClientRect(); return { w: s.width / d.width, h: s.height / innerHeight }; }""")
                assert ph["h"] >= (0.4 if width < 768 else 0.5) and (width >= 768 or ph["w"] >= 0.9), f"{locale} {width}: photo {ph}"
                # One line of place chips, no permanent hint text.
                assert page.locator("dialog.hwk__picker .hwk__picker-hint").count() == 0
                tops = page.locator("dialog.hwk__picker .hwk__picker-slot").evaluate_all("bs => bs.map((b) => Math.round(b.getBoundingClientRect().top))")
                assert len(tops) == 3 and len(set(tops)) == 1, tops
                if out:
                    page.screenshot(path=str(out / f"picker-{locale}-{width}.png"))
                # The hint behind «i»: tap opens it, it fits and hides no text, Escape closes it only.
                info = page.locator("dialog.hwk__picker .hwk__picker-info")
                info.click()
                assert info.get_attribute("aria-expanded") == "true"
                hint = page.evaluate("document.querySelector('.hwk__pick').dataset.slotsHint")
                assert _assert_tooltip_fits(page, f"{locale} {width} hint") == hint
                _assert_no_text_overlap(page, "dialog.hwk__picker", f"{locale} {width} hint open")
                if out:
                    page.screenshot(path=str(out / f"picker-tip-{locale}-{width}.png"))
                page.keyboard.press("Escape")
                assert page.locator("dialog.hwk__picker").count() == 1 and info.get_attribute("aria-expanded") == "false"
                assert not page.is_visible('dialog.hwk__picker [role="tooltip"]')
                # A chip's tooltip on focus: role and skeins.
                page.locator("dialog.hwk__picker .hwk__picker-slot").nth(0).focus()
                chip = _assert_tooltip_fits(page, f"{locale} {width} chip")
                assert chip == page.locator("dialog.hwk__picker .hwk__picker-slot").nth(0).get_attribute("aria-label").split(". ", 1)[1]
                _assert_no_text_overlap(page, "dialog.hwk__picker", f"{locale} {width} chip tip open")
                if out:
                    page.screenshot(path=str(out / f"picker-chiptip-{locale}-{width}.png"))
                page.locator("dialog.hwk__picker .hwk__picker-title").click()
                # The back-in-stock form inside the sheet fits too.
                page.locator('dialog.hwk__picker [role="tabpanel"]:not([hidden]) .hwk__picker-tile[data-id="v06"]').click()
                m = page.evaluate(measure)
                assert m["inView"] and not m["over"] and not m["small"], f"{locale} {width} notify: {m}"
                _assert_no_text_overlap(page, "dialog.hwk__picker", f"{locale} {width} subscribe form")
                if out:
                    page.screenshot(path=str(out / f"picker-notify-{locale}-{width}.png"))
                page.locator('dialog.hwk__picker [role="tab"]').nth(0).click()
                _assert_no_text_overlap(page, "dialog.hwk__picker", f"{locale} {width} main tab")
                if out:
                    page.screenshot(path=str(out / f"picker-main-{locale}-{width}.png"))
                    page.locator("dialog.hwk__picker .hwk__picker-views button").nth(1).click()
                    page.screenshot(path=str(out / f"picker-sketch-{locale}-{width}.png"))
                page.close()
        browser.close()
    assert not errors, errors


def test_role_lists_stay_without_the_script_and_post_the_form_in_chromium() -> None:
    """Codex 13.12 P1: a script that fails to load must not hide the role lists (the form)."""
    from playwright.sync_api import sync_playwright

    html = _page(_render(_kit(selection={"main": "v01", "yoke": "", "contrast_1": "", "contrast_2": ""})), theme=False)
    with sync_playwright() as p:
        browser = p.chromium.launch()
        # A script that never arrives: the lists are there and work.
        hung = _open(browser, html, 390, script="hold")
        for role in ("main", "yoke", "contrast_1", "contrast_2"):
            assert hung.is_visible(f'fieldset[data-hw-kit-role="{role}"]'), role
        assert not hung.is_visible(".hwk__pick")
        hung.locator('fieldset[data-hw-kit-role="yoke"] summary').click()
        hung.locator('fieldset[data-hw-kit-role="yoke"] .hwk__option:not([hidden])').first.click()
        assert hung.evaluate("document.querySelector('input[name=\"role[yoke]\"]:checked').value") != ""
        assert hung.is_visible("[data-hw-kit-nojs] button[name='intent'][value='recalc']")
        hung.close()
        # A normal start folds them into the row.
        ok = _open(browser, html, 390)
        assert ok.is_visible(".hwk__pick") and not ok.is_visible('fieldset[data-hw-kit-role="yoke"]')
        ok.close()
        # A blocked script: the lists stay and post the form.
        page = _open(browser, html, 390, script=False)
        page.wait_for_function("document.readyState === 'complete'")
        for role in ("main", "yoke", "contrast_1", "contrast_2"):
            assert page.is_visible(f'fieldset[data-hw-kit-role="{role}"]'), role
        assert not page.is_visible(".hwk__pick")
        page.locator('fieldset[data-hw-kit-role="yoke"] summary').click()
        page.locator('fieldset[data-hw-kit-role="yoke"] .hwk__option:not([hidden])').first.click()
        with page.expect_request(lambda r: r.method == "POST") as req:
            page.click("[data-hw-kit-nojs] button[name='intent'][value='recalc']")
        sent = req.value.post_data or ""
        browser.close()
    assert "role%5Byoke%5D=v" in sent or 'name="role[yoke]"' in sent, sent


def test_picker_preview_leaves_the_page_try_on_alone_in_chromium() -> None:
    """Codex 13.12 P2: the dialog paints its own frame; the page's frames and «original» stay."""
    from playwright.sync_api import sync_playwright

    try_on, sketch = _tundra_media()
    html = _page(_render(_kit(try_on=try_on, sketch=sketch)), theme=False)
    frames = """() => [...document.querySelectorAll('.hwk__fit-frame')].filter((b) => !b.closest('dialog'))
        .map((b) => [b.dataset.mode, b.dataset.hwKitPaintedKey || '', b.querySelector('canvas').toDataURL()])"""
    draft = "dialog.hwk__picker .hwk__fit-frame"
    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390, errors=errors)
        page.wait_for_function("[...document.querySelectorAll('.hwk__fit-frame')].some((b) => b.dataset.mode === 'selected')", timeout=20000)
        before = page.evaluate(frames)
        page.click("[data-hw-kit-picker-open]")
        page.wait_for_function(f"document.querySelector('{draft}').dataset.mode === 'selected'", timeout=20000)
        page.locator('dialog.hwk__picker [role="tab"]').nth(0).click()
        page.locator('dialog.hwk__picker [role="tabpanel"]:not([hidden]) .hwk__picker-tile').nth(10).click()
        page.wait_for_function(f"document.querySelector('{draft}').dataset.mode === 'selected' && document.querySelector('{draft}').getAttribute('aria-busy') === 'false' && document.querySelector('{draft}').querySelector('canvas').toDataURL() !== {json.dumps(before[0][2])}", timeout=20000)
        assert page.evaluate(frames) == before, "picking in the dialog repainted the page's try-on"
        page.keyboard.press("Escape")
        assert page.evaluate(frames) == before
        browser.close()
    assert not errors, errors


def test_picker_preview_ignores_the_page_original_switch_in_chromium() -> None:
    """Codex 13.12 P2, the other way: the page shows the original photo, the dialog still the draft."""
    from playwright.sync_api import sync_playwright

    try_on, sketch = _tundra_media()
    html = _page(_render(_kit(try_on=try_on, sketch=sketch)), theme=False)
    modes = "() => [...document.querySelectorAll('.hwk__fit-frame')].filter((b) => !b.closest('dialog')).map((b) => b.dataset.mode)"
    draft = "dialog.hwk__picker .hwk__fit-frame"
    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390, errors=errors)
        page.evaluate("document.querySelector('[data-hw-kit-compare]').click()")
        assert set(page.evaluate(modes)) == {"original"}
        page.click("[data-hw-kit-picker-open]")
        page.wait_for_function(f"document.querySelector('{draft}').dataset.mode === 'selected'", timeout=20000)
        assert set(page.evaluate(modes)) == {"original"}
        browser.close()
    assert not errors, errors


def test_a_chosen_shade_that_ran_short_stays_chosen_until_cleared_in_chromium() -> None:
    """Codex 13.12 rounds 4-5: availability is the stock's, a choice is dropped only by the buyer."""
    from playwright.sync_api import sync_playwright

    # The yoke holds v06, which is sold out now: the radio is checked and disabled.
    html = _page(_render(_kit(selection={"main": "v01", "yoke": "v06", "contrast_1": "", "contrast_2": ""}, stock=LOW_STOCK)), theme=False)
    posts: list[dict] = []

    def recalc(route):
        posts.append(_multipart(route.request.post_data or ""))
        route.fulfill(body=html, content_type="text/html")

    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390, errors=errors, recalc=recalc, routes={
            "**/frontend.hollywool.product_subscription.subscribe": lambda r: r.fulfill(body='{"success": true, "message": "ok"}', content_type="application/json")})
        page.click("[data-hw-kit-picker-open]")
        dlg = page.locator("dialog.hwk__picker")
        panel = dlg.locator('[role="tabpanel"]:not([hidden])')
        chip = dlg.locator(".hwk__picker-slot").nth(0)
        # Its place keeps the shade, marked; the tile sits with the sold-out ones, held.
        assert "19 Песочный" in chip.get_attribute("aria-label") and "is-short" in chip.get_attribute("class")
        assert chip.locator(".hwk__picker-warn").is_visible()
        assert panel.locator(".hwk__picker-tile.is-low").evaluate_all("ts => ts.map((t) => t.dataset.id)") == ["v06", "v12"]
        assert panel.locator('.hwk__picker-tile[data-id="v06"]').get_attribute("aria-pressed") == "true"
        # Subscribe from the tile, then «Готово»: the choice is kept, nothing is recalculated.
        panel.locator('.hwk__picker-tile[data-id="v06"]').click()
        nf = dlg.locator(".hwk__picker-notify form")
        assert nf.locator('input[name="productId"]').input_value() == "v06"
        nf.locator('input[name="email"]').fill("buyer@example.org")
        nf.locator('input[name="notificationConsent"]').check()
        nf.locator("[data-hollywool-subscribe-product]").click()
        page.wait_for_function("document.querySelector('.hwk__picker-notify [data-hollywool-product-subscription-message]').textContent === 'ok'")
        dlg.locator(".hwk__picker-done").click()
        assert not page.locator("dialog.hwk__picker").count() and posts == []
        assert page.evaluate("document.querySelector('input[name=\"role[yoke]\"]:checked').value") == "v06"
        # An explicit tap on the place clears it; «Готово» sends the empty value.
        page.click("[data-hw-kit-picker-open]")
        chip = page.locator("dialog.hwk__picker .hwk__picker-slot").nth(0)
        assert page.evaluate("document.querySelector('.hwk__pick').dataset.clearHint") in chip.get_attribute("aria-label")
        chip.click()
        assert "is-empty" in chip.get_attribute("class")
        page.locator("dialog.hwk__picker .hwk__picker-done").click()
        page.wait_for_function("!document.querySelector('[data-hw-kit-form]').classList.contains('is-busy')")
        browser.close()
    assert len(posts) == 1 and posts[0]["role[yoke]"] == [""], posts
    assert not errors, errors


def test_size_change_brings_the_picker_with_its_back_in_stock_form_in_chromium() -> None:
    """Codex 13.12 P2: a one-role size, then a click on a size whose recipe has the picker."""
    from playwright.sync_api import sync_playwright

    one = _page(_render(_kit(selection={"main": "v01"}, roles=[("main", 8)], stock=LOW_STOCK, sizes=("M", "L"))), theme=False)
    four = _page(_render(_kit(selection={"main": "v02", "yoke": "", "contrast_1": "", "contrast_2": ""}, stock=LOW_STOCK, sizes=("M", "L"), current="L")), theme=False)
    posts: list[dict] = []

    def recalc(route):
        posts.append(_multipart(route.request.post_data or ""))
        route.fulfill(body=four, content_type="text/html")

    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, one, 390, recalc=recalc, errors=errors)
        assert not page.locator("[data-hw-kit-picker-open]").count()
        page.locator("a.hwk__size:not(.is-current)").click()
        page.wait_for_selector("[data-hw-kit-picker-open]", state="visible")
        assert posts and posts[0]["size"] == ["l"], posts
        assert page.locator("a.hwk__size.is-current").inner_text().strip() == "L"
        assert page.evaluate("document.querySelector('input[name=\"role[main]\"]:checked').value") == "v02"
        assert not page.is_visible('fieldset[data-hw-kit-role="yoke"]')
        page.click("[data-hw-kit-picker-open]")
        page.locator('dialog.hwk__picker [role="tabpanel"]:not([hidden]) .hwk__picker-tile[data-id="v06"]').click()
        nf = page.locator("dialog.hwk__picker .hwk__picker-notify form[data-hollywool-product-subscription]")
        assert nf.count() == 1 and nf.locator('input[name="productId"]').input_value() == "v06"
        browser.close()
    assert not errors, errors


def _url_params(page) -> dict[str, list[str]]:
    from urllib.parse import parse_qs, urlparse

    return parse_qs(urlparse(page.url).query, keep_blank_values=True)


def test_kit_url_sync_after_size_change_in_chromium() -> None:
    """PR #2319: after AJAX recalc the address keeps the new size and both role picks."""
    from playwright.sync_api import sync_playwright

    roles = [("main", 8), ("contrast_1", 1)]
    selection = {"main": "v01", "contrast_1": "v03"}
    start = _page(_render(_kit(selection=selection, roles=roles, sizes=("M", "L"), current="M")), theme=False)
    after_l = _page(
        _render(_kit(selection={"main": "v02", "contrast_1": "v04"}, roles=roles, sizes=("M", "L"), current="L")),
        theme=False,
    )

    def recalc(route):
        route.fulfill(body=after_l, content_type="text/html")

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, start, 390, recalc=recalc)
        page.wait_for_selector(".hwk.is-picker-ready")
        page.locator("a.hwk__size:not(.is-current)").click()
        page.wait_for_function("!document.querySelector('[data-hw-kit-form]').classList.contains('is-busy')")
        q = _url_params(page)
        browser.close()
    assert q.get("size") == ["l"]
    assert q.get("role[main]") == ["v02"]
    assert q.get("role[contrast_1]") == ["v04"]


def test_kit_url_sync_after_role_change_in_chromium() -> None:
    from playwright.sync_api import sync_playwright

    roles = [("main", 8), ("contrast_1", 1)]
    selection = {"main": "v01", "contrast_1": "v03"}
    start = _page(_render(_kit(selection=selection, roles=roles, sizes=("M",))), theme=False)
    after_pick = _page(_render(_kit(selection={"main": "v01", "contrast_1": "v05"}, roles=roles, sizes=("M",))), theme=False)

    def recalc(route):
        route.fulfill(body=after_pick, content_type="text/html")

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, start, 390, recalc=recalc)
        page.wait_for_selector(".hwk.is-picker-ready")
        page.evaluate("""() => {
            const inp = document.querySelector('input[name="role[contrast_1]"][value="v05"]');
            if (!inp || inp.disabled) throw new Error('shade v05 not selectable');
            inp.checked = true;
            inp.dispatchEvent(new Event('change', { bubbles: true }));
        }""")
        page.wait_for_function("!document.querySelector('[data-hw-kit-form]').classList.contains('is-busy')")
        q = _url_params(page)
        browser.close()
    assert q.get("size") == ["m"]
    assert q.get("role[main]") == ["v01"]
    assert q.get("role[contrast_1]") == ["v05"]


def test_kit_url_unchanged_on_plain_get_in_chromium() -> None:
    from playwright.sync_api import sync_playwright

    roles = [("main", 8), ("contrast_1", 1)]
    html = _page(_render(_kit(roles=roles, sizes=("M",))), theme=False)
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390, recalc=lambda r: r.fulfill(status=500, body=""))
        page.wait_for_selector(".hwk.is-picker-ready")
        search = page.evaluate("location.search")
        browser.close()
    assert search == ""


def test_picker_without_try_on_shows_the_kit_photo_and_the_sketch_in_chromium() -> None:
    """Codex 13.12 P2: no try-on is no empty preview: the stage photo as it is, and the sketch."""
    from playwright.sync_api import sync_playwright

    _, sketch = _tundra_media()
    photo = KITS / "Resources/public/kit-fit/tundra-sweater/textile.webp"
    gallery = [{"id": "g1", "thumbnails": [{"width": 800, "url": "/media/tundra-800.jpg"}], "translated": {"alt": "Tundra"}}]
    html = _page(_render(_kit(sketch=sketch, gallery=gallery)))
    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390, errors=errors, routes={"**/media/tundra-800.jpg": lambda r: r.fulfill(path=str(photo), content_type="image/webp")})
        page.click("[data-hw-kit-picker-open]")
        dlg = page.locator("dialog.hwk__picker")
        assert dlg.locator(".hwk__picker-views button").all_inner_texts() == ["Оригинал", page.evaluate("document.querySelector('.hwk__pick').dataset.sketch")]
        img = dlg.locator(".hwk__picker-photo img")
        assert img.get_attribute("src") == "/media/tundra-800.jpg" and img.is_visible()
        page.wait_for_function("document.querySelector('dialog.hwk__picker .hwk__picker-photo img').naturalWidth > 0")
        dlg.locator(".hwk__picker-views button").nth(1).click()
        assert dlg.locator(".hwk__picker-sketch svg").is_visible()
        assert not dlg.locator(".hwk__picker-photo").is_visible()
        browser.close()
    assert not errors, errors


def test_picker_opens_on_the_main_colour_whatever_the_recipe_order_in_chromium() -> None:
    from playwright.sync_api import sync_playwright

    roles = [("yoke", 3), ("main", 8), ("contrast_1", 1), ("contrast_2", 1)]
    html = _page(_render(_kit(roles=roles)), theme=False)
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390)
        page.click("[data-hw-kit-picker-open]")
        tabs = page.locator('dialog.hwk__picker [role="tab"]').all_inner_texts()
        main = page.evaluate("document.querySelector('.hwk__pick').dataset.mainTab")
        browser.close()
    assert tabs[0] == main and len(tabs) == 2, tabs


def test_subscription_network_error_says_it_was_not_saved_in_chromium() -> None:
    from playwright.sync_api import sync_playwright

    html = _page(_render(_kit(selection={"main": "v01", "yoke": "", "contrast_1": "", "contrast_2": ""}, stock=LOW_STOCK)), theme=False)
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390)
        page.route("**/frontend.hollywool.product_subscription.subscribe", lambda r: r.fulfill(status=502, body="<html>Bad gateway</html>", content_type="text/html"))
        page.click("[data-hw-kit-picker-open]")
        page.locator('dialog.hwk__picker [role="tabpanel"]:not([hidden]) .hwk__picker-tile[data-id="v06"]').click()
        nf = page.locator("dialog.hwk__picker .hwk__picker-notify form")
        nf.locator('input[name="email"]').fill("buyer@example.org")
        nf.locator('input[name="notificationConsent"]').check()
        nf.locator("[data-hollywool-subscribe-product]").click()
        page.wait_for_function("document.querySelector('.hwk__picker-notify [data-hollywool-product-subscription-message]').textContent !== ''")
        msg = nf.locator("[data-hollywool-product-subscription-message]").inner_text()
        assert nf.locator("[data-hollywool-subscribe-product]").is_enabled()
        browser.close()
    assert msg == "Не удалось сохранить подписку.", msg


def test_picker_buttons_stay_reachable_on_short_screens_in_chromium() -> None:
    """Codex 13.12 round 5: landscape phone and a short phone keep «Отмена»/«Готово» on screen."""
    from playwright.sync_api import sync_playwright

    try_on, sketch = _tundra_media()
    html = _page(_render(_kit(try_on=try_on, sketch=sketch)))
    with sync_playwright() as p:
        browser = p.chromium.launch()
        for w, h in ((667, 375), (390, 640)):
            page = _open(browser, html, w, height=h)
            page.click("[data-hw-kit-picker-open]")
            for sel in (".hwk__picker-done", ".hwk__picker-cancel"):
                r = page.evaluate("""(sel) => { const b = document.querySelector('dialog.hwk__picker ' + sel).getBoundingClientRect();
                    const hit = document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2);
                    return { inside: b.top >= 0 && b.bottom <= innerHeight && b.left >= 0 && b.right <= innerWidth, hit: !!hit && !!hit.closest(sel) }; }""", sel)
                assert r["inside"] and r["hit"], f"{w}x{h} {sel}: {r}"
            page.locator("dialog.hwk__picker .hwk__picker-cancel").click(trial=True)
            page.locator("dialog.hwk__picker .hwk__picker-cancel").click()
            assert not page.locator("dialog.hwk__picker").count()
            page.close()
        browser.close()


def test_picker_try_on_photo_404_falls_back_to_the_gallery_photo_in_chromium() -> None:
    """Codex 13.12 round 5: the dialog's frame joins the page's photo fallback."""
    from playwright.sync_api import sync_playwright

    try_on, sketch = _tundra_media()
    gallery = [{"id": "g1", "thumbnails": [{"width": 800, "url": "/media/tundra-800.jpg"}], "translated": {"alt": "Tundra"}}]
    html = _page(_render(_kit(try_on=try_on, sketch=sketch, gallery=gallery)), theme=False)
    # A real-size photo: under srcset a 1x1 stand-in decodes to naturalWidth 0.
    photo = KITS / "Resources/public/kit-fit/tundra-sweater/zone-main.png"
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390, routes={
            "**/kit-fit/tundra-sweater/textile.webp*": lambda r: r.fulfill(status=404, body=""),
            "**/media/tundra-800.jpg": lambda r: r.fulfill(path=str(photo), content_type="image/png")})
        page.wait_for_function("document.querySelector('img.hwk__photo').naturalWidth > 0")
        page.click("[data-hw-kit-picker-open]")
        page.wait_for_function("""() => { const i = document.querySelector('dialog.hwk__picker .hwk__fit-frame > img');
            return i && i.src.endsWith('/media/tundra-800.jpg') && i.naturalWidth > 0; }""", timeout=10000)
        browser.close()


def test_chip_tooltip_stays_under_the_pointer_and_escape_closes_in_steps_in_chromium() -> None:
    """Codex 13.12 round 5: hover from a chip onto its tooltip; Escape: tooltip, then dialog."""
    from playwright.sync_api import sync_playwright

    html = _page(_render(_kit(selection={"main": "v01", "yoke": "v02", "contrast_1": "", "contrast_2": ""})), theme=False)
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 1440)
        page.click("[data-hw-kit-picker-open]")
        tip = page.locator('dialog.hwk__picker [role="tooltip"]')
        chip = page.locator("dialog.hwk__picker .hwk__picker-slot").nth(0).bounding_box()
        page.mouse.move(chip["x"] + chip["width"] / 2, chip["y"] + chip["height"] / 2)
        assert tip.is_visible()
        box = tip.bounding_box()
        # Straight from the chip onto its tooltip (a slanted path would cross the next chip).
        page.mouse.move(chip["x"] + chip["width"] / 2, box["y"] + box["height"] / 2, steps=4)
        # Longer than the hide delay (250 ms): still open while the pointer is on it.
        page.wait_for_timeout(400)
        assert tip.is_visible()
        page.keyboard.press("Escape")
        assert not tip.is_visible() and page.locator("dialog.hwk__picker").count() == 1
        page.keyboard.press("Escape")
        assert not page.locator("dialog.hwk__picker").count()
        assert page.evaluate("document.activeElement.id") == "hwk-pick-open"
        browser.close()


def test_a_shade_ticked_before_the_script_is_recalculated_once_in_chromium() -> None:
    """Codex 13.12 round 6: a tick in the plain lists before kit-media.js ran gets its recalc."""
    import time
    from playwright.sync_api import sync_playwright

    sel = {"main": "v01", "yoke": "v02", "contrast_1": "v03", "contrast_2": ""}
    before = _page(_render(_kit(selection=sel, buyable=False)), theme=False)
    after = _page(_render(_kit(selection={**sel, "contrast_2": "v05"})), theme=False)
    posts: list[dict] = []

    def recalc(route):
        posts.append(_multipart(route.request.post_data or ""))
        route.fulfill(body=after, content_type="text/html")

    held = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page(viewport={"width": 390, "height": 844})
        page.route("http://kit.test/", lambda r: r.fulfill(body=before, content_type="text/html"))
        page.route("**/frontend.hollywool.kit.recalc*", recalc)
        page.route(f"**{BUNDLE}kit-media.js", lambda r: held.append(r))
        page.goto("http://kit.test/", wait_until="commit")
        page.wait_for_selector(f'script[src$="{BUNDLE}kit-media.js"]', state="attached")
        assert page.locator("button[name='intent'][value='add']").is_disabled()
        page.locator('fieldset[data-hw-kit-role="contrast_2"] summary').click()
        page.locator('fieldset[data-hw-kit-role="contrast_2"] input[value="v05"]').evaluate("i => i.closest('label').click()")
        while not held:
            time.sleep(0.05)
            page.evaluate("1")
        held[0].fulfill(path=str(KITS / "Resources/public/kit-media.js"), content_type="text/javascript")
        page.wait_for_function("document.querySelector('.hwk.is-picker-ready') && !document.querySelector('[data-hw-kit-form]').classList.contains('is-busy')")
        page.wait_for_function("!document.querySelector(\"button[name='intent'][value='add']\").disabled")
        browser.close()
    assert len(posts) == 1 and posts[0]["role[contrast_2]"] == ["v05"], posts


def test_one_shade_holds_one_place_across_tabs_in_chromium() -> None:
    """Owner 13.12, live /ru/kit/tundra-sweater/: «15 графит» on the main tab, then again for the
    yoke on «Контрастные цвета» gave two places one shade. The second tap is refused with a hint;
    a page that arrives with the repeat drops it in the draft."""
    from playwright.sync_api import sync_playwright

    html = _render(_kit(selection={"main": "v02", "yoke": "", "contrast_1": "", "contrast_2": ""}))
    hint = json.loads((SNIPPETS / "storefront.ru-RU.json").read_text(encoding="utf-8"))["hwKit"]["picker"]["taken"]
    posts: list[dict] = []

    def recalc(route):
        posts.append(_multipart(route.request.post_data or ""))
        route.fulfill(body=html, content_type="text/html")

    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        for width in (390, 1440):
            posts.clear()
            page = _open(browser, _page(html), width, recalc=recalc, errors=errors)
            page.click("[data-hw-kit-picker-open]")
            dlg = page.locator("dialog.hwk__picker")
            tabs = dlg.locator('[role="tab"]')
            panel = dlg.locator('[role="tabpanel"]:not([hidden])')
            tabs.nth(0).click()
            panel.locator('.hwk__picker-tile[data-id="v01"]').click()
            tabs.nth(1).click()
            yoke = dlg.locator(".hwk__picker-slot").nth(0)
            assert "is-empty" in yoke.get_attribute("class")
            empty_height = page.evaluate(STATUS_HEIGHT)
            taken = panel.locator('.hwk__picker-tile[data-id="v01"]')
            assert "is-taken" in taken.get_attribute("class") and taken.get_attribute("aria-disabled") == "true"
            taken.click(force=True)  # a real tap fires on aria-disabled; Playwright waits for "enabled"
            main_label = dlg.locator('[role="tab"]').nth(0).inner_text().strip()
            assert dlg.locator(".hwk__picker-status").inner_text() == hint.replace("%role%", main_label), width
            _assert_status_clear_of_tiles(page, f"{width} hint", empty_height)
            # Scrolled half way through the tiles: still clear, and the hint row keeps its height.
            dlg.locator(".hwk__picker-body").evaluate("b => { b.scrollTop = b.scrollHeight / 2; }")
            _assert_status_clear_of_tiles(page, f"{width} hint, tiles scrolled", empty_height)
            assert "is-empty" in yoke.get_attribute("class"), width
            # Switching tabs clears the hint: it belongs to the tile that was tapped.
            dlg.locator('[role="tab"]').nth(0).click()
            assert dlg.locator(".hwk__picker-status").inner_text() == "", width
            dlg.locator('[role="tab"]').nth(1).click()
            # The yoke takes another shade; «Готово» sends both, no repeat.
            panel.locator('.hwk__picker-tile[data-id="v05"]').click()
            assert "is-empty" not in yoke.get_attribute("class")
            dlg.locator(".hwk__picker-done").click()
            page.wait_for_function("!document.querySelector('[data-hw-kit-form]').classList.contains('is-busy')")
            assert len(posts) == 1, (width, posts)
            sent = {k: v[0] for k, v in posts[0].items() if k.startswith("role[")}
            assert sent["role[main]"] == "v01" and sent["role[yoke]"] == "v05", (width, sent)
            chosen = [v for v in sent.values() if v]
            assert len(chosen) == len(set(chosen)), (width, sent)
            page.close()
        # The page state already repeats a shade: the draft keeps it on the main place only.
        posts.clear()
        dup = _render(_kit(selection={"main": "v01", "yoke": "v01", "contrast_1": "", "contrast_2": ""}))
        page = _open(browser, _page(dup), 390, recalc=recalc, errors=errors)
        page.click("[data-hw-kit-picker-open]")
        dlg = page.locator("dialog.hwk__picker")
        dlg.locator('[role="tab"]').nth(1).click()
        assert "is-empty" in dlg.locator(".hwk__picker-slot").nth(0).get_attribute("class")
        dlg.locator(".hwk__picker-done").click()
        page.wait_for_function("!document.querySelector('[data-hw-kit-form]').classList.contains('is-busy')")
        browser.close()
    assert len(posts) == 1 and posts[0]["role[main]"] == ["v01"] and posts[0]["role[yoke]"] == [""], posts
    assert not errors, errors


# Live theme 13.12 (theme 4a47c331…/all.css): the preview button rule the fixture of 08.12 lacks.
LIVE_FIT_OPEN = (".hwk__fit-open{min-height:48px;padding-block:0.5rem;border:1px solid var(--hwt-line-control);border-radius:8px;"
                 "background:var(--hwt-surface-raised);color:var(--hwt-text);font-weight:780;line-height:1.25;text-align:center;white-space:normal}")


@pytest.mark.parametrize("engine", ["chromium", "webkit"])
def test_buttons_keep_their_height_in_a_stretched_step(engine: str) -> None:
    """Owner 13.12, iPhone, live: «Choose colours» 150px tall, the preview button 250px. The theme
    makes the step a grid (.hwk__step{display:grid}) and spare height in the step went into its
    rows. The script arrives after the first paint here (as on iPhone); then the step is made
    taller than its content, as any spare height would, and the buttons must not grow."""
    import time
    from playwright.sync_api import sync_playwright

    try_on, sketch = _tundra_media()
    roles = ROLES + [("contrast_3", 1)]
    with sync_playwright() as p:
        try:
            browser = getattr(p, engine).launch()
        except Exception as exc:  # WebKit needs system libraries (libgtk-4 and others) not every host has
            pytest.skip(f"{engine} cannot start here: {' '.join(str(exc).split())[:220]}")
        for locale in LOCALES:
            html = _page(_render(_kit(roles=roles, try_on=try_on, sketch=sketch), locale)).replace("</style><style>", LIVE_FIT_OPEN + "</style><style>", 1)
            held = []
            page = browser.new_page(viewport={"width": 390, "height": 844})
            fit = KITS / "Resources/public/kit-fit"
            page.route(f"**{BUNDLE}kit-fit/**", lambda r: r.fulfill(path=str(fit / r.request.url.split(BUNDLE + "kit-fit/", 1)[1].split("?")[0])))
            page.route("http://kit.test/", lambda r, *_, h=html: r.fulfill(body=h, content_type="text/html"))
            page.route(f"**{BUNDLE}kit-media.js", lambda r: held.append(r))
            page.goto("http://kit.test/", wait_until="commit")
            while not held:
                time.sleep(0.05)
                page.evaluate("1")
            page.evaluate("() => new Promise((ok) => requestAnimationFrame(() => requestAnimationFrame(ok)))")
            held[0].fulfill(path=str(KITS / "Resources/public/kit-media.js"), content_type="text/javascript")
            page.wait_for_selector(".hwk.is-picker-ready", state="attached")
            page.wait_for_selector(".hwk__fit-open:not([hidden])")
            measure = """() => {
                const r = (s) => document.querySelector(s).getBoundingClientRect();
                return { held: document.querySelector('.hwk__form .colours').style.minHeight, pick: r('.hwk__pick'),
                         open: r('.hwk__pick-open'), fit: r('.hwk__fit-open') };
            }"""
            got = page.evaluate(measure)
            assert not got["held"], (locale, "kit-media.js holds a height again", got)
            page.evaluate("() => { const s = document.querySelector('.hwk__form .colours'); s.style.minHeight = (s.offsetHeight + 600) + 'px'; }")
            for state, m in (("natural", got), ("stretched", page.evaluate(measure))):
                assert 44 <= m["open"]["height"] <= 56 and 44 <= m["fit"]["height"] <= 56, (locale, state, m)
                assert abs(m["open"]["width"] - m["pick"]["width"]) < 1, (locale, state, m)
            page.close()
        browser.close()


def test_tab_names_count_places_and_never_show_a_role_number_in_chromium() -> None:
    """Owner 13.12: Shima (one contrast role) read «Contrast colour 1» where Element Shawl read
    «Contrast colour»; Mittens' held strand wrapped to three lines in its pill."""
    from playwright.sync_api import sync_playwright

    one = _kit(selection={"main": "v01", "contrast_1": ""}, roles=[("main", 8), ("contrast_1", 1)])
    held = {**one, "heldRoles": ["contrast_1"]}
    with sync_playwright() as p:
        browser = p.chromium.launch()
        for locale in LOCALES:
            snip = json.loads((SNIPPETS / f"storefront.{locale}.json").read_text(encoding="utf-8"))["hwKit"]
            for kit, want in ((one, snip["picker"]["contrastOne"]), (_kit(), snip["picker"]["contrastTab"]), (held, snip["picker"]["heldTab"])):
                page = _open(browser, _page(_render(kit, locale)), 390)
                page.click("[data-hw-kit-picker-open]")
                tabs = page.locator('dialog.hwk__picker [role="tab"]')
                assert tabs.count() == 2, locale
                assert tabs.nth(1).inner_text().strip() == want, (locale, want)
                assert not re.search(r"\d", tabs.nth(1).inner_text()), locale
                if kit is held:
                    full = page.locator('fieldset[data-hw-kit-role="contrast_1"]').get_attribute("data-label")
                    assert tabs.nth(1).get_attribute("aria-label") == full and tabs.nth(1).get_attribute("title") == full, locale
                    # One line in its pill: as tall as the main tab's.
                    hs = [tabs.nth(k).evaluate("b => b.getBoundingClientRect().height") for k in (0, 1)]
                    assert abs(hs[0] - hs[1]) < 1, (locale, hs)
                    # The longest hint there is (the strand's full label) fits its two-line row.
                    dlg = page.locator("dialog.hwk__picker")
                    empty_height = page.evaluate(STATUS_HEIGHT)
                    tabs.nth(1).click()
                    dlg.locator('[role="tabpanel"]:not([hidden]) .hwk__picker-tile[data-id="v05"]').click()
                    tabs.nth(0).click()
                    dlg.locator('[role="tabpanel"]:not([hidden]) .hwk__picker-tile[data-id="v05"]').click(force=True)
                    assert full in dlg.locator(".hwk__picker-status").inner_text(), locale
                    _assert_status_clear_of_tiles(page, f"{locale} held hint", empty_height)
                page.close()
        # A cached page of the older template (no new names): the role's name without its place
        # number (Codex round 8b), never a blank tab, never a digit, in every locale.
        for locale in LOCALES:
            for kit in (one, held):
                old = re.sub(r'\s*data-(contrast-one|held-tab)="[^"]*"', "", _render(kit, locale))
                assert "data-contrast-one" not in old and "data-held-tab" not in old
                page = _open(browser, _page(old), 390)
                page.click("[data-hw-kit-picker-open]")
                name = page.locator('dialog.hwk__picker [role="tab"]').nth(1).inner_text().strip()
                assert name and not re.search(r"\d", name), (locale, name)
                page.close()
        browser.close()


def test_long_hint_shows_whole_on_a_narrow_screen_with_larger_text_in_chromium() -> None:
    """Codex round 8b: the hint row had a fixed two-line height and clipped the role's name at
    320px with enlarged text. The longest hint (the held strand's full name) must show whole:
    every text line inside the row, on screen and on top (not under the sticky buttons)."""
    from playwright.sync_api import sync_playwright

    held = {**_kit(selection={"main": "v01", "contrast_1": ""}, roles=[("main", 8), ("contrast_1", 1)]), "heldRoles": ["contrast_1"]}
    with sync_playwright() as p:
        browser = p.chromium.launch()
        for locale in LOCALES:
            html = _page(_render(held, locale)).replace("</style><style>", "html{font-size:130%}</style><style>", 1)
            page = _open(browser, html, 320, height=640)
            page.click("[data-hw-kit-picker-open]")
            dlg = page.locator("dialog.hwk__picker")
            tabs = dlg.locator('[role="tab"]')
            full = page.locator('fieldset[data-hw-kit-role="contrast_1"]').get_attribute("data-label")
            tabs.nth(1).click()
            dlg.locator('[role="tabpanel"]:not([hidden]) .hwk__picker-tile[data-id="v05"]').click()
            tabs.nth(0).click()
            dlg.locator('[role="tabpanel"]:not([hidden]) .hwk__picker-tile[data-id="v05"]').click(force=True)
            st = dlg.locator(".hwk__picker-status")
            assert full in st.inner_text(), locale
            r = page.evaluate("""() => {
                const st = document.querySelector('dialog.hwk__picker .hwk__picker-status');
                const box = st.getBoundingClientRect(), g = document.createRange(); g.selectNodeContents(st);
                const lines = [...g.getClientRects()];
                const bad = lines.filter((q) => {
                    if (q.top < box.top - 0.5 || q.bottom > box.bottom + 0.5 || q.left < 0 || q.right > innerWidth || q.top < 0 || q.bottom > innerHeight) return true;
                    const on = document.elementFromPoint((q.left + q.right) / 2, (q.top + q.bottom) / 2);
                    return !on || !st.contains(on);
                }).map((q) => [Math.round(q.top), Math.round(q.bottom)]);
                return { lines: lines.length, bad, clipped: st.scrollHeight > st.clientHeight + 1, box: [Math.round(box.top), Math.round(box.bottom)] };
            }""")
            assert r["lines"] >= 2 and not r["bad"] and not r["clipped"], (locale, r)
            _assert_no_text_overlap(page, "dialog.hwk__picker", f"{locale} 320 zoomed hint")
            page.close()
        browser.close()


# Owner 13.12 (round 8c): «06 серебристый» broke as «серебристы / й». A tile name may change line
# only after a space or a hyphen; nothing is cut (no clamp, no ellipsis); the font stays >= 11px.
BREAK_PROBE = """() => [...document.querySelectorAll('dialog.hwk__picker [role="tabpanel"]:not([hidden]) .hwk__picker-name')].flatMap((n) => {
  const bad = [];
  const fs = parseFloat(getComputedStyle(n).fontSize);
  if (fs < 10.95) bad.push(n.textContent + ': font ' + fs + 'px');
  if (n.scrollWidth > n.clientWidth + 1 || n.scrollHeight > n.clientHeight + 1) bad.push(n.textContent + ': cut');
  const nr = n.getBoundingClientRect(), tr = n.closest('.hwk__picker-tile').getBoundingClientRect();
  if (nr.left < tr.left - 0.5 || nr.right > tr.right + 0.5) bad.push(n.textContent + ': wider than its tile');
  const t = [...n.childNodes].find((c) => c.nodeType === 3);
  if (!t) return bad;
  const text = t.textContent;
  let prevTop = null;
  for (let i = 0; i < text.length; i++) {
    if (/\\s/.test(text[i])) continue;
    const r = document.createRange(); r.setStart(t, i); r.setEnd(t, i + 1);
    const q = r.getClientRects()[0];
    if (!q) continue;
    if (prevTop !== null && q.top > prevTop + 2) {
      const before = text.slice(0, i).trimEnd();
      if (!(text[i - 1] === ' ' || /[-\u2010\u2011\u2013\u2014]$/.test(before))) bad.push(text.slice(0, i) + '|' + text.slice(i));
    }
    prevTop = q.top;
  }
  return bad;
})"""


def test_tile_names_break_between_words_only_in_chromium() -> None:
    from playwright.sync_api import sync_playwright

    held = {**_kit(selection={"main": "v01", "contrast_1": ""}, roles=[("main", 8), ("contrast_1", 1)]), "heldRoles": ["contrast_1"]}
    bad: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        for locale in LOCALES:
            for kit in (_kit(stock=LOW_STOCK), held):
                html = _page(_render(kit, locale))
                for width in (390, 320):
                    page = _open(browser, html, width)
                    page.click("[data-hw-kit-picker-open]")
                    tabs = page.locator('dialog.hwk__picker [role="tab"]')
                    for i in range(tabs.count()):
                        tabs.nth(i).click()
                        names = page.locator('dialog.hwk__picker [role="tabpanel"]:not([hidden]) .hwk__picker-name')
                        assert names.count() > 10, (locale, width, i)
                        bad += [f"{locale} {width} tab{i}: {b}" for b in page.evaluate(BREAK_PROBE)]
                    page.close()
        browser.close()
    assert not bad, bad[:12]


def test_picker_shade_a_then_b_then_a_paints_frame_a_in_chromium() -> None:
    """Review 8f: the fit is synchronous - one fit per tap, then the frame. Tap A, then B, then
    A again: the frame is A's, byte for byte, and B's frame differs from it."""
    from playwright.sync_api import sync_playwright

    try_on, sketch = _tundra_media()
    html = _page(_render(_kit(try_on=try_on, sketch=sketch)), theme=False)
    draft = "dialog.hwk__picker .hwk__fit-frame"
    settled = f"(() => {{ const b = document.querySelector('{draft}'); return b.dataset.mode === 'selected' && b.getAttribute('aria-busy') === 'false'; }})()"
    state = f"() => {{ const b = document.querySelector('{draft}'); return [b.dataset.hwKitDraftKey, b.querySelector('canvas').toDataURL()]; }}"
    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = _open(browser, html, 390, errors=errors)
        page.click("[data-hw-kit-picker-open]")
        page.locator('dialog.hwk__picker [role="tab"]').nth(0).click()
        tiles = page.locator('dialog.hwk__picker [role="tabpanel"]:not([hidden]) .hwk__picker-tile')
        tiles.nth(10).click()
        page.wait_for_function(settled, timeout=30000)
        shown_a = page.evaluate(state)
        tiles.nth(12).click()
        page.wait_for_function(settled + f" && document.querySelector('{draft}').dataset.hwKitDraftKey !== {json.dumps(shown_a[0])}", timeout=30000)
        shown_b = page.evaluate(state)
        assert shown_b[1] != shown_a[1], "B must paint a different frame"
        tiles.nth(10).click()
        page.wait_for_function(settled + f" && document.querySelector('{draft}').dataset.hwKitDraftKey === {json.dumps(shown_a[0])}", timeout=30000)
        page.wait_for_timeout(1000)  # and nothing lands later: no deferred paint of B
        assert page.evaluate(state) == shown_a, "A, B, A must paint A's frame"
        browser.close()
    assert not errors, errors


def test_size_list_gets_a_heading_per_garment_style() -> None:
    """Owner 15.12 (Silk Road): "XS (T-Shirt)" and "XS (Longsleeve)" looked like two identical XS buttons."""
    import re
    sizes = ("XS (T-Shirt)", "S (T-Shirt)", "XS (Longsleeve)", "S (Longsleeve)")
    html = _render(_kit(sizes=sizes, current="XS (T-Shirt)"), "ru-RU")
    assert re.findall(r'<li class="hwk__size-group">([^<]*)</li>', html) == ["Футболка", "Лонгслив"]
    html_en = _render(_kit(sizes=sizes, current="XS (T-Shirt)"), "en-GB")
    assert re.findall(r'<li class="hwk__size-group">([^<]*)</li>', html_en) == ["T-shirt", "Long sleeve"]
    # Digits in brackets are measures or EU sizes, not a garment: no heading.
    for plain in (("I (42–44)", "II (46–48)"), ("XS (EU 38–40)", "S (EU 40–42)"), ("M",)):
        assert "hwk__size-group" not in _render(_kit(sizes=plain, current=plain[0]), "en-GB")


def test_size_links_name_their_garment_for_screen_readers() -> None:
    """Codex #2336: "XS (T-Shirt)" and "XS (Longsleeve)" links read the same to a screen reader;
    the accessible name adds the garment and the measures the eye takes from the group heading."""
    from html import unescape

    def size_labels(page_html: str) -> list[str]:
        return [unescape(re.search(r'aria-label="([^"]*)"', tag).group(1))
                for tag in re.findall(r'<a class="hwk__size[^>]*>', page_html) if "aria-label" in tag]

    sizes = ("XS (T-Shirt)", "S (T-Shirt)", "XS (Longsleeve)")
    kit = _kit(sizes=sizes, current="XS (T-Shirt)")
    kit["sizeMeasures"] = {"xs (t-shirt)": {"body": [96, 104], "width": [47, 52]}}
    assert size_labels(_render(kit, "ru-RU")) == [
        "XS, Обхват груди 96–104 см, Ширина в разложенном виде 47–52 см, Футболка",  # WCAG 2.5.3: visible text first, whole
        "S (T-Shirt), Футболка",
        "XS (Longsleeve), Лонгслив",
    ]
    assert size_labels(_render(_kit(sizes=sizes, current="XS (T-Shirt)"), "en-GB")) == [
        "XS (T-Shirt), T-shirt", "S (T-Shirt), T-shirt", "XS (Longsleeve), Long sleeve",
    ]
    # Round 2: a garment size without measures carries its girth in the accessible name —
    # the same line the eye reads under the size (hwKit.girth, Codex #2336).
    kit = _kit(sizes=sizes, current="XS (T-Shirt)")
    kit["sizeGirths"] = {"s (t-shirt)": 96, "xs (longsleeve)": 104}
    assert size_labels(_render(kit, "ru-RU")) == [
        "XS (T-Shirt), Футболка",
        "S (T-Shirt), 96 см в обхвате, Футболка",
        "XS (Longsleeve), 104 см в обхвате, Лонгслив",
    ]
    assert size_labels(_render(kit, "en-GB")) == [
        "XS (T-Shirt), T-shirt",
        "S (T-Shirt), 96 cm around, T-shirt",
        "XS (Longsleeve), 104 cm around, Long sleeve",
    ]
    # A size without a garment keeps its link exactly as it was.
    plain = _render(_kit(sizes=("M",), current="M"), "en-GB")
    tags = re.findall(r'<a class="hwk__size[^>]*>', plain)
    assert tags and not any("aria-label" in tag for tag in tags)
