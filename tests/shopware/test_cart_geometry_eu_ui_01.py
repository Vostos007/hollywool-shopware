"""Computed-DOM regression for the EU-UI-01 cart remove-button clipping."""

from __future__ import annotations

import json
from pathlib import Path

from playwright.sync_api import sync_playwright
from tests.shopware.pdp_v2_render import compile_base_scss

ROOT = Path(__file__).resolve().parents[2]


def test_cart_remove_buttons_fit_at_desktop_and_stack_at_narrow_widths(tmp_path: Path):
    css = compile_base_scss(tmp_path)
    checkout = """
      <main class="checkout">
        <div class="checkout-container">
          <section class="checkout-main">
            <div class="checkout-product-table">
              <ul class="card-body">
                <li class="line-item"><div class="line-item-row">
                  <div class="line-item-info">Erika Milk</div>
                  <div class="line-item-quantity">1</div>
                  <div class="line-item-unit-price">€ 5</div>
                  <div class="line-item-total-price">€ 5</div>
                  <div class="line-item-remove">
                    <button class="btn remove" aria-label="Remove Erika Milk">x</button>
                  </div>
                </div></li>
                <li class="line-item"><div class="line-item-row">
                  <div class="line-item-info">Catania Black</div>
                  <div class="line-item-quantity">1</div>
                  <div class="line-item-unit-price">€ 3</div>
                  <div class="line-item-total-price">€ 3</div>
                  <div class="line-item-remove">
                    <button class="btn remove" aria-label="Remove Catania Black">x</button>
                  </div>
                </div></li>
              </ul>
            </div>
          </section>
          <aside class="checkout-aside"><div style="width:400px">Summary rail</div></aside>
        </div>
      </main>
      <div style="height:1200px" aria-hidden="true"></div>
    """
    layout_css = """
      .checkout { box-sizing: border-box; width: min(1222px, 100vw); margin: auto; padding: 24px; }
      .checkout-product-table { width: 100%; }
      .card-body { padding: 0; margin: 0; list-style: none; }
      .line-item { box-sizing: border-box; width: 100%; min-width: 0; padding: 0; }
      .line-item-row { box-sizing: border-box; width: 100% !important; margin: 0 !important; }
      .line-item-remove { display: block; }
    """
    artifacts = ROOT / ".agent/artifacts/eu-cart-1007"
    artifacts.mkdir(parents=True, exist_ok=True)
    measurements = []

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(
            headless=True,
            ignore_default_args=["--hide-scrollbars"],
            args=["--no-proxy-server", "--disable-features=OverlayScrollbar,OverlayScrollbars"],
        )
        try:
            for width, expected_mobile in ((1280, False), (500, True), (1180, True), (1440, False)):
                page = browser.new_page(viewport={"width": width, "height": 757})
                page.set_content(
                    "<!doctype html><html style='overflow-y:scroll'><head><style>"
                    + css
                    + layout_css
                    + "</style></head><body class='is-ctl-checkout'>"
                    + checkout
                    + "</body></html>"
                )
                measured = page.evaluate(
                    """() => {
                      const table = document.querySelector('.checkout-product-table');
                      const rows = [...document.querySelectorAll('.line-item-row')];
                      const buttons = [...document.querySelectorAll('.remove')];
                      const rail = document.querySelector('.checkout-aside');
                      const rect = element => {
                        const r = element.getBoundingClientRect();
                        return {left: r.left, right: r.right, width: r.width};
                      };
                      return {
                        innerWidth,
                        clientWidth: document.documentElement.clientWidth,
                        media: matchMedia('(max-width: 1279.98px)').matches,
                        table: rect(table), rail: rect(rail),
                        boxSizing: {
                          table: getComputedStyle(table).boxSizing,
                          row: getComputedStyle(rows[0]).boxSizing,
                          button: getComputedStyle(buttons[0]).boxSizing
                        },
                        gap: getComputedStyle(
                          document.querySelector('.checkout-container')
                        ).columnGap,
                        rows: rows.map(rect),
                        cells: [...rows[0].children].map(rect),
                        buttons: buttons.map(rect),
                        overflow: getComputedStyle(table).overflow,
                        grid: getComputedStyle(rows[0]).gridTemplateColumns
                      };
                    }"""
                )
                measurements.append({"viewport": width, **measured})
                assert measured["media"] is expected_mobile, measured
                assert len(measured["buttons"]) == 2
                if width == 1280:
                    assert measured["innerWidth"] == 1280
                    assert measured["clientWidth"] == 1265, measured
                    assert measured["overflow"] == "hidden"
                    for row, button in zip(measured["rows"], measured["buttons"], strict=True):
                        assert button["left"] >= row["left"], measured
                        assert button["right"] <= measured["table"]["right"] - 1, json.dumps(
                            measured
                        )
                    page.screenshot(path=str(artifacts / "eu-ui-01-1280.png"), full_page=True)
                    page.evaluate(
                        """() => {
                          window.removeActivations = 0;
                          document.querySelectorAll('button.remove').forEach(button =>
                            button.addEventListener('click', () => window.removeActivations++)
                          );
                        }"""
                    )
                    for index, button in enumerate(page.locator("button.remove").all(), start=1):
                        button.focus()
                        page.keyboard.press("Enter")
                        assert page.evaluate("window.removeActivations") == index
                elif width == 500:
                    assert measured["innerWidth"] == 500
                    assert measured["clientWidth"] == 485, measured
                    assert all(
                        button["left"] >= measured["table"]["left"]
                        for button in measured["buttons"]
                    )
                    assert all(
                        button["right"] <= measured["table"]["right"] - 1
                        for button in measured["buttons"]
                    )
                    page.screenshot(path=str(artifacts / "eu-ui-01-500.png"), full_page=True)
                else:
                    for button in measured["buttons"]:
                        assert button["left"] >= measured["table"]["left"]
                        assert button["right"] <= measured["table"]["right"] - 1
                page.close()
            (artifacts / "eu-ui-01-dom-measurements.json").write_text(
                json.dumps(measurements, indent=2) + "\n", encoding="utf-8"
            )
        finally:
            browser.close()
