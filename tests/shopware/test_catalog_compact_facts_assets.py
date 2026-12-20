"""WP5 compact catalogue facts + mobile needle picker gates (afcb transplant).

Owner intent: «composition then weight/metres/needle values in fixed compact
order, not tall labelled tables». The compact facts markup and the needle
text-tray rules are transplanted from the archived candidate afcb62cc onto
current main (post-WP2 popover reshape).

The markup gates render the REAL plugin card templates through the vendored
Twig engine (catalog_compact_facts_render.php over pdp_v2_render/hw_twig.php),
so destroying a production template fails these tests, never a hand-written
copy. The measurement gates run the rendered markup under the real compiled
base.scss plus the vendored live theme CSS at the five candidate widths.
Live-browser proofs on hollywool.eu remain a release-time gate.
"""

from __future__ import annotations

import json
import subprocess
from functools import lru_cache
from pathlib import Path

import pytest

from tests.storefront_assets import hollywool_perf_global_assets

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources"
BOX_STANDARD = PLUGIN / "views/storefront/component/product/card/box-standard.html.twig"
RENDER_PHP = Path(__file__).resolve().parent / "catalog_compact_facts_render.php"
ART = ROOT / ".agent/artifacts/compact-catalog-20260929"

YARN_FACTS = [
    {"slot": "yarnWeight", "value": "Sport / 4-ply"},
    {"slot": "yardageUnit", "value": "400 m / 100 g"},
    {"slot": "composition", "value": "100% Merino"},
    {"slot": "needleSize", "value": "2.5-3.5 mm"},
]
NEEDLE_FACTS = [
    {"slot": "size", "value": "2.00 mm"},
    {"slot": "yardage", "value": "15 cm"},
    {"slot": "material", "value": "Bamboo"},
    {"slot": "unit", "value": "5 pcs"},
]
NEEDLE_ACTION = {
    "name": "ChiaoGoo fixed circular",
    "optionLabels": [
        "1.50 mm / 40 cm", "1.50 mm / 60 cm", "1.50 mm / 80 cm", "1.50 mm / 100 cm",
        "1.75 mm / 40 cm", "1.75 mm / 60 cm", "1.75 mm / 80 cm", "1.75 mm / 100 cm",
        "2.00 mm / 40 cm", "2.00 mm / 60 cm", "2.00 mm / 80 cm", "2.00 mm / 100 cm",
    ],
    "optionCount": 12,
    "colourCount": 12,
    "swatches": [],
    "preferredProductId": "needle-preferred-child",
    "isYarn": False,
    "isColourOptions": False,
    "optionGroupName": "Size",
    "isColourGroup": False,
    "directVariant": "",
    "isOrderable": True,
    "brand": "ChiaoGoo",
}

VIEWPORTS = [(320, 844), (390, 844), (430, 844), (768, 1024), (1440, 900)]


@lru_cache(maxsize=1)
def rendered_cards() -> dict[str, object]:
    ART.mkdir(parents=True, exist_ok=True)
    payload = ART / "card-render-payload.json"
    payload.write_text(
        json.dumps({"facts": [YARN_FACTS, NEEDLE_FACTS], "action": NEEDLE_ACTION}),
        encoding="utf-8",
    )
    result = subprocess.run(
        ["php", str(RENDER_PHP), str(payload)],
        capture_output=True,
        text=True,
        check=True,
    )
    return json.loads(result.stdout)


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        # G1 — compact class emitted server-side, labels stay for screen readers.
        pytest.param('box_standard', 'hw-product-card-facts hw-product-card-facts--compact', True, id='box-in-000'),
        pytest.param('box_standard', "{% if fact.slot == 'yarnWeight' %} visually-hidden{% endif %}", True, id='box-in-001'),
        pytest.param('box_standard', 'hw-product-card-fact__label visually-hidden', True, id='box-in-002'),
        pytest.param('box_standard', "hwYardageParts|reverse|join(' · ')", True, id='box-in-003'),
        # G2 — compact CSS, scoped to win the cascade over the v18/v19 facts grid.
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-facts.hw-product-card-facts--compact', True, id='meta-in-004'),
        pytest.param('meta', '.hw-product-card-facts--compact .hw-product-card-fact--composition', True, id='meta-in-005'),
        pytest.param('meta', '.hw-product-card-facts--compact .hw-product-card-fact--material', True, id='meta-in-006'),
        pytest.param('meta', '.hw-product-card-facts--compact .hw-product-card-fact--needleSize', True, id='meta-in-007'),
        pytest.param('meta', '.hw-product-card-facts--compact .hw-product-card-fact--size', True, id='meta-in-008'),
        # G3 — needle picker adapted to the current (post-WP2) popover markup.
        pytest.param('meta', '.product-box .hw-product-card-options--action[data-option-display="text"].is-hw-expanded .hw-product-card-options__tray', True, id='meta-in-009'),
        pytest.param('meta', '.is-hw-expanded .hw-product-card-options__preview { display: none; }', True, id='meta-in-010'),
        pytest.param('meta', '.is-hw-expanded .hw-product-card-options__palette', True, id='meta-in-011'),
        pytest.param('meta', 'grid-template-columns: repeat(2, minmax(0, 1fr));', True, id='meta-in-012'),
        pytest.param('meta', '.is-hw-expanded .hw-product-card-swatch--text', True, id='meta-in-013'),
        pytest.param('meta', '.is-hw-expanded .hw-product-card-swatch__secondary { text-align: center; }', True, id='meta-in-014'),
        # G4 — the cancelled selected-first rules must stay out.
        pytest.param('meta', '.hw-colour-configurator.is-hw-colour-collapsed .hw-colour-configurator__section:has(input:checked) { order: -1;', False, id='meta-notin-015'),
        pytest.param('meta', '.hw-colour-configurator.is-hw-colour-collapsed .product-detail-configurator-option:has(input:checked) { order: -1;', False, id='meta-notin-016'),
    ],
)
def test_compact_catalog_transplant_assets(haystack, needle, expected) -> None:
    box_standard = BOX_STANDARD.read_text(encoding="utf-8")
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'box_standard': box_standard, 'meta': meta}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("facts_index", "needle", "expected"),
    [
        pytest.param(0, '<dl class="hw-product-card-facts hw-product-card-facts--compact"', True, id='yarn-in-000'),
        pytest.param(0, 'hw-product-card-fact--yarnWeight visually-hidden', True, id='yarn-in-001'),
        pytest.param(0, '<dt class="hw-product-card-fact__label visually-hidden">', True, id='yarn-in-002'),
        pytest.param(0, '>100 g · 400 m<', True, id='yarn-in-003'),
        pytest.param(0, '>400 m / 100 g<', False, id='yarn-notin-004'),
        pytest.param(1, '<dl class="hw-product-card-facts hw-product-card-facts--compact"', True, id='needles-in-005'),
        pytest.param(1, 'hw-product-card-fact--material visually-hidden', False, id='needles-notin-006'),
        pytest.param(1, 'data-hollywool-product-card-fact="size"', True, id='needles-in-007'),
    ],
)
def test_compact_facts_render_from_real_template(facts_index, needle, expected) -> None:
    html = rendered_cards()["facts"][facts_index]
    assert (needle in html) is expected


def test_variant_card_links_to_product_page_without_option_tray() -> None:
    # Owner 02.10: a product with variants has no card tray; the CTA opens the PDP.
    action = str(rendered_cards()["action"])
    assert 'hw-product-card-detail-link' in action
    assert 'data-hw-icon="arrow-head-right"' in action
    assert 'data-hw-card-options-palette' not in action
    assert 'data-hw-card-selected' not in action
    assert 'hw-product-card-swatch' not in action
    # P1: the CTA targets the preferred orderable child, not the (maybe sold-out) default.
    assert 'href="#/frontend.detail.page/needle-preferred-child"' in action


def test_card_links_follow_server_preferred_child_and_home_strip_is_a_link() -> None:
    main = (PLUGIN / "app/storefront/src/main.js").read_text()
    dist = (PLUGIN / "app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js").read_text()
    assert main == dist
    assert "card.querySelector('.hw-product-card-detail-link[href]')" in main
    start = main.index("function bindHomeProductColourLinks(root)")
    home = main[start:main.index("function findMatchingHomeProductOptionSwatch", start)]
    assert "removeAttribute('aria-pressed')" in home
    assert "setAttribute('tabindex', '-1')" in home
    assert "setAttribute('aria-label', linkLabel)" in home
    assert "event.ctrlKey || event.metaKey" in home
    assert "'auxclick'" in home


# --------------------------------------------------------------------------
# Measurement gates (chromium): real rendered markup under the real compiled
# plugin stylesheet. Live-browser proofs stay a release-time gate.
# --------------------------------------------------------------------------

FACTS_MEASURE_JS = """() => {
  const dl = document.querySelector('.hw-product-card-facts');
  const visible = [...dl.querySelectorAll('.hw-product-card-fact')]
    .filter((f) => !f.className.includes('visually-hidden'));
  const items = visible.map((f) => ({
    slot: f.dataset.hollywoolProductCardFact,
    rect: f.getBoundingClientRect(),
  }));
  const labels = [...dl.querySelectorAll('.hw-product-card-fact__label')]
    .map((l) => l.getBoundingClientRect());
  const lead = visible.find((f) => /composition|material/.test(f.className)) || visible[0];
  return {
    display: getComputedStyle(dl).display,
    height: dl.getBoundingClientRect().height,
    width: dl.getBoundingClientRect().width,
    overflow: document.documentElement.scrollWidth > window.innerWidth + 1,
    hiddenLabels: labels.filter((r) => r.width <= 1 && r.height <= 1).length,
    labels: labels.length,
    order: items
      .sort((a, b) => (a.rect.top - b.rect.top) || (a.rect.left - b.rect.left))
      .map((x) => x.slot),
    leadWidth: lead ? lead.getBoundingClientRect().width : 0,
  };
}"""

CTA_MEASURE_JS = """() => {
  const card = document.querySelector('.product-box');
  const cta = document.querySelector('.hw-product-card-detail-link');
  const c = cta.getBoundingClientRect();
  const k = card.getBoundingClientRect();
  return {
    tray: document.querySelectorAll('.hw-product-card-options__tray, .hw-product-card-swatch').length,
    ctaVisible: c.width > 0 && c.height > 0,
    ctaInsideCard: c.left >= k.left - 1 && c.right <= k.right + 1,
    labelFits: [...cta.children].every((e) => e.scrollWidth <= e.clientWidth + 1),
    overflow: document.documentElement.scrollWidth > window.innerWidth + 1,
  };
}"""

_PAGE_TEMPLATE = """<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="hw_live_theme.css">
<link rel="stylesheet" href="hw_base_scss.css">
</head>
<body>
<div class="cms-element-product-listing">
  <div class="cms-listing-row">
    <div class="cms-listing-col">
      <div class="card product-box box-standard">
        <div class="card-body">
          <div class="product-info">
            <div class="hw-product-card-brand">{brand}</div>
            <a class="product-name hw-product-card-title" href="#/detail">{name}</a>
            {facts}
            {action}
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
</body>
</html>
"""


def _card_page_uri(tmp_path: Path, kind: str) -> str:
    from tests.shopware.pdp_v2_render import compile_base_scss, live_theme_css

    cache = ART / "render-cache"
    cache.mkdir(parents=True, exist_ok=True)
    rendered = rendered_cards()
    facts = rendered["facts"][0 if kind == "yarn" else 1]
    action = rendered["action"] if kind == "needles" else ""
    page = _PAGE_TEMPLATE.format(
        brand="ChiaoGoo" if kind == "needles" else "Hollywool Mill",
        name="Fixed circular needles" if kind == "needles" else "Merino yarn",
        facts=facts,
        action=action,
    )
    (tmp_path / "hw_live_theme.css").write_text(live_theme_css(cache) or "", encoding="utf-8")
    (tmp_path / "hw_base_scss.css").write_text(compile_base_scss(cache), encoding="utf-8")
    out = tmp_path / f"catalogue_card_{kind}.html"
    out.write_text(page, encoding="utf-8")
    return out.resolve().as_uri()


@pytest.fixture(scope="module")
def compact_chromium():
    try:
        from playwright.sync_api import sync_playwright
    except ImportError as exc:
        pytest.skip(f"playwright missing: {exc}")

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        yield browser
        browser.close()


@pytest.mark.parametrize("width,height", VIEWPORTS)
@pytest.mark.parametrize("kind,expected_order", [
    ("yarn", ["composition", "yardageUnit", "needleSize"]),
    ("needles", ["material", "yardage", "unit", "size"]),
])
def test_compact_facts_stay_a_bounded_row_without_overflow(
    compact_chromium, tmp_path: Path, kind: str, expected_order: list[str], width: int, height: int
) -> None:
    uri = _card_page_uri(tmp_path, kind)
    context = compact_chromium.new_context(viewport={"width": width, "height": height})
    page = context.new_page()
    try:
        page.goto(uri, wait_until="load")
        metrics = page.evaluate(FACTS_MEASURE_JS)
        assert metrics["display"] == "flex", metrics
        assert not metrics["overflow"], (kind, width, metrics)
        assert metrics["hiddenLabels"] == metrics["labels"], metrics
        assert metrics["order"] == expected_order, (kind, width, metrics)
        assert metrics["leadWidth"] >= 0.9 * metrics["width"], metrics
        # Compact means one leading full row plus one bounded values row
        # (measured 58.5px at 320 where the values wrap to two lines, 38px
        # everywhere wider); the tall labelled table measured ~2.5-3x this.
        bound = 72 if width <= 320 else 48
        assert metrics["height"] <= bound, (kind, width, metrics)
    finally:
        context.close()


@pytest.mark.parametrize("width,height", [v for v in VIEWPORTS if v[0] < 768])
def test_needle_card_shows_detail_cta_instead_of_tray_on_mobile(
    compact_chromium, tmp_path: Path, width: int, height: int
) -> None:
    # Owner 02.10: the needle-size tray was removed with every variant tray;
    # on phones the card shows the PDP CTA, and it must fit the card.
    uri = _card_page_uri(tmp_path, "needles")
    context = compact_chromium.new_context(viewport={"width": width, "height": height})
    page = context.new_page()
    try:
        page.goto(uri, wait_until="load")
        metrics = page.evaluate(CTA_MEASURE_JS)
        assert metrics["tray"] == 0, (width, metrics)
        assert metrics["ctaVisible"], (width, metrics)
        assert metrics["ctaInsideCard"], (width, metrics)
        assert metrics["labelFits"], (width, metrics)
        assert not metrics["overflow"], (width, metrics)
    finally:
        context.close()
