"""Regression test for Gift Ideas EN/DE card alignment insertBefore NotFoundError."""
from __future__ import annotations

import shutil
from pathlib import Path

import pytest
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
MAIN_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"
DIST_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js"


def _launch_chromium(p):
    try:
        return p.chromium.launch()
    except Exception:
        exe = shutil.which("chromium") or shutil.which("google-chrome")
        if exe:
            return p.chromium.launch(executable_path=exe)
        raise


def test_src_and_dist_main_js_are_identical_for_card_align() -> None:
    src = MAIN_JS.read_text(encoding="utf-8")
    dist = DIST_JS.read_text(encoding="utf-8")
    assert src == dist
    assert "info.insertBefore(facts, info.querySelector(" not in src
    assert "while (factsAnchor && factsAnchor.parentNode && factsAnchor.parentNode !== info)" in src


@pytest.mark.parametrize("viewport", [{"width": 390, "height": 844}, {"width": 1440, "height": 900}])
def test_card_align_handles_nested_buy_row_without_insertbefore_error(viewport: dict[str, int]) -> None:
    """Reproduces KnitPro card on Gift Ideas where .hw-product-card-buy-row is nested inside .product-action."""
    js_code = MAIN_JS.read_text(encoding="utf-8")
    html = """<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <script>
    window.hwI18n = new Proxy({}, {
      get: function () {
        return new Proxy({}, { get: function () { return ''; } });
      }
    });
  </script>
  <style>
    .cms-element-product-listing { display: grid; grid-template-columns: repeat(2, 1fr); gap: 16px; }
    .product-info { display: flex; flex-direction: column; }
  </style>
</head>
<body>
  <div class="cms-element-product-listing">
    <div class="cms-listing-col" data-card="yarn">
      <div class="product-box">
        <div class="product-info">
          <div class="hw-card-brand">Brand A</div>
          <a class="product-name" href="/a">Yarn With Facts</a>
          <div class="hw-product-card-facts">
            <div class="hw-product-card-fact">100% Wool</div>
            <div class="hw-product-card-fact">50 g / 120 m</div>
          </div>
          <div class="product-price-info"><span class="product-price">€5.00</span></div>
          <div class="product-action"><div class="hw-product-card-buy-row"><button type="button">Buy</button></div></div>
        </div>
      </div>
    </div>
    <div class="cms-listing-col" data-card="knitpro">
      <div class="product-box">
        <div class="product-info">
          <div class="hw-card-brand">KnitPro</div>
          <a class="product-name" href="/b">KnitPro Needle Set Without Facts</a>
          <div class="product-price-info"><span class="product-price">€95.25</span></div>
          <div class="product-action"><div class="hw-product-card-buy-row"><button type="button">Buy</button></div></div>
        </div>
      </div>
    </div>
    <div class="cms-listing-col" data-card="after">
      <div class="product-box">
        <div class="product-info">
          <div class="hw-card-brand">muud</div>
          <a class="product-name" href="/c">Card After KnitPro Must Still Align</a>
          <div class="product-price-info"><span class="product-price">€80.00</span></div>
          <div class="product-action"><div class="hw-product-card-buy-row"><button type="button">Buy</button></div></div>
        </div>
      </div>
    </div>
  </div>
</body>
</html>"""

    page_errors: list[str] = []
    with sync_playwright() as p:
        browser = _launch_chromium(p)
        page = browser.new_page(viewport=viewport)
        page.on("pageerror", lambda err: page_errors.append(str(err)))
        page.route(
            "https://test.local/Gift-ideas/",
            lambda route: route.fulfill(status=200, content_type="text/html; charset=utf-8", body=html),
        )
        page.goto("https://test.local/Gift-ideas/", wait_until="load")
        page.add_script_tag(content=js_code)
        page.wait_for_timeout(150)

        result = page.evaluate("""() => {
            const cols = Array.from(document.querySelectorAll('.cms-listing-col'));
            return cols.map((col) => {
                const info = col.querySelector('.product-info');
                const facts = info.querySelector('.hw-product-card-facts');
                const action = info.querySelector('.product-action');
                const children = Array.from(info.children);
                return {
                    card: col.getAttribute('data-card'),
                    factsCountVar: info.style.getPropertyValue('--hw-card-mobile-facts-count'),
                    hasFacts: Boolean(facts),
                    factsDirectChild: facts ? facts.parentNode === info : false,
                    factsBeforeAction: facts && action ? children.indexOf(facts) < children.indexOf(action) : false,
                    priceCount: info.querySelectorAll('.product-price').length,
                    buyBtnCount: info.querySelectorAll('.hw-product-card-buy-row button').length,
                };
            });
        }""")
        browser.close()

    assert page_errors == [], f"Unexpected page errors: {page_errors}"
    by_card = {row["card"]: row for row in result}
    assert by_card["knitpro"]["hasFacts"] is True
    assert by_card["knitpro"]["factsDirectChild"] is True
    assert by_card["knitpro"]["factsBeforeAction"] is True
    assert by_card["knitpro"]["factsCountVar"] == "2"
    assert by_card["knitpro"]["priceCount"] == 1
    assert by_card["knitpro"]["buyBtnCount"] == 1
    # Card after KnitPro was NOT skipped due to an aborted loop
    assert by_card["after"]["priceCount"] == 1
    assert by_card["after"]["buyBtnCount"] == 1
