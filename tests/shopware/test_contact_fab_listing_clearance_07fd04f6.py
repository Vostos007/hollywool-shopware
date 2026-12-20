"""Computed-DOM regression for BL 07fd04f6: the contact FAB over the mobile filter toggle.

Live repro (hollywool.eu /Yarn/, 390x844, 08.10, after native consent dismissal):
the fixed contact FAB (right 20px, 48x48, `.hw-contact-fab`, owner decision 29.09
replacement for the Chatwoot bubble) covered the right 48x33px of the full-width
mobile filter toggle (`button.filter-panel-wrapper-toggle`, rect 20..370 x 791..839)
and intercepted clicks in that zone (elementFromPoint = the FAB svg).

The fix keeps the listing's sidebar-filter block clear of the FAB zone on mobile
(`.cms-element-sidebar-filter { padding-right: 68px }` = 48px FAB + 20px gap), so
the toggle never extends under the FAB: full text, full hit area, FAB untouched.

The markup replicates the live listing structure (cms-block-sidebar-filter chain,
verified against the live DOM); the stylesheet is the full compiled plugin
base.scss, not a hand-picked slice. PDP half of the pair (BL aa11aa1f) needs no
code: since #1511 v3 the FAB is not rendered on purchase routes at all.
"""

from __future__ import annotations

import json
from pathlib import Path

from playwright.sync_api import sync_playwright
from tests.shopware.pdp_v2_render import compile_base_scss

ROOT = Path(__file__).resolve().parents[2]

LISTING = """
  <div style="height:700px" aria-hidden="true"></div>
  <div class="cms-block pos-2 cms-block-sidebar-filter position-relative">
    <div class="cms-block-container">
      <div class="cms-block-container-row row cms-row">
        <div class="col-12" data-cms-element-id="1ef67c8f63d64e19b085fb8b3476b173">
          <div class="cms-element-sidebar-filter">
            <button class="btn btn-outline-primary filter-panel-wrapper-toggle" type="button"
                    data-off-canvas-filter="true" aria-haspopup="dialog">
              <span class="icon icon-sliders-horizontal icon-sm" aria-hidden="true"></span>
              Filter products
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
  <div style="height:900px" aria-hidden="true"></div>
  <a href="/contact" class="hw-contact-fab" aria-label="Contact us">
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"></svg>
    <span class="visually-hidden">Contact us</span>
  </a>
"""


def test_filter_toggle_stays_clear_of_contact_fab_on_mobile(tmp_path: Path) -> None:
    css = compile_base_scss(tmp_path)
    # Live layout facts (hollywool.eu /Yarn/ @390, 08.10): the toggle is a
    # full-width control (rect 20..370) inside the container-padded column,
    # and the FAB is a fixed 48x48 button at right 20px. The container padding
    # below replicates the live cms-block-container inset.
    layout_css = """
      .cms-block-container { padding-left: 20px; padding-right: 20px; }
      .cms-element-sidebar-filter .filter-panel-wrapper-toggle { width: 100%; }
    """
    artifacts = ROOT / ".agent/artifacts/07fd04f6-aa11aa1f"
    artifacts.mkdir(parents=True, exist_ok=True)
    measurements = []

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True)
        try:
            for width in (390, 767):
                page = browser.new_page(viewport={"width": width, "height": 844})
                page.set_content(
                    "<!doctype html><html><head><style>"
                    + css
                    + layout_css
                    + "</style></head><body>"
                    + LISTING
                    + "</body></html>"
                )
                measured = page.evaluate(
                    """() => {
                      const fab = document.querySelector('.hw-contact-fab');
                      const toggle = document.querySelector('.filter-panel-wrapper-toggle');
                      const fr = fab.getBoundingClientRect();
                      const tr = toggle.getBoundingClientRect();
                      const fabStyle = getComputedStyle(fab);
                      return {
                        fab: {left: fr.left, top: fr.top, width: fr.width, height: fr.height,
                              visible: fr.width > 0 && fr.height > 0, display: fabStyle.display},
                        toggleRight: tr.right,
                        toggleTextFullyVisible: tr.left >= 0 && tr.right <= window.innerWidth,
                        toggleClearsFab: tr.right <= fr.left + 0.5,
                      };
                    }"""
                )
                measurements.append({"width": width, **measured})
                page.close()
        finally:
            browser.close()

    (artifacts / "toggle-clearance.json").write_text(
        json.dumps(measurements, indent=1) + "\n", encoding="utf-8"
    )
    for measured in measurements:
        assert measured["fab"]["visible"], "the contact FAB must stay visible and clickable"
        assert measured["fab"]["width"] == 48 and measured["fab"]["height"] == 48, (
            "the FAB hit area must not shrink"
        )
        assert measured["toggleTextFullyVisible"], "the filter toggle text must be fully visible"
        assert measured["toggleClearsFab"], (
            f"at {measured['width']}px the filter toggle (right={measured['toggleRight']}) "
            f"must not extend under the FAB (left={measured['fab']['left']})"
        )
