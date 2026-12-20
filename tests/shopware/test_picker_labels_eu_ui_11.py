"""EU-UI-11: picker exit labels must follow the option axis, not assume colours.

Audit (07.10): on the LYKKE Flight picker the top accessible control still said
"Show fewer colours" while the bottom toggle said "Show fewer options". The top
control is the mobile sheet's back button, whose aria-label/title was built once
with the colour snippet regardless of the group axis. Flight's axis is needle
size/length, so every control of that picker must use the options wording.

The test renders the REAL Twig page (pdp_v2 fixture, needles product with two
groups), pads the text "Size" group past the 24-option large-picker threshold
before the real dist bundle runs, expands both pickers and reads the accessible
names. The colour picker (30 media options) is asserted as the unchanged
regression twin. Dist JS must equal src/main.js (release pair).
"""

from __future__ import annotations

import json
import shutil
from pathlib import Path

import pytest
from playwright.sync_api import sync_playwright

from tests.shopware.pdp_v2_render import (
    DIST_JS,
    ROOT,
    build_full_page_fixture,
    compile_base_scss,
)

ARTIFACTS = ROOT / ".agent/artifacts/eu-ui-11"

# Pad the text "Size" group to 26 labelled options before the bundle's
# DOMContentLoaded enhancer runs (init-script listeners register first).
PAD_SIZE_GROUP_JS = """
(function () {
  function pad() {
    var input = document.querySelector('input[name="size-group"]');
    if (!input) return;
    var group = input.closest('.product-detail-configurator-group');
    if (!group) return;
    var container = group.querySelector('.product-detail-configurator-options');
    if (!container) return;
    var option = container.querySelector('.product-detail-configurator-option');
    if (!option) return;
    while (container.children.length < 26) {
      var n = container.children.length;
      var clone = option.cloneNode(true);
      clone.querySelectorAll('input').forEach(function (el) {
        el.setAttribute('id', el.getAttribute('id') + '-c' + n);
        if (el.getAttribute('aria-labelledby')) {
          el.setAttribute('aria-labelledby', el.getAttribute('aria-labelledby') + '-c' + n);
        }
        el.removeAttribute('checked');
      });
      clone.querySelectorAll('label').forEach(function (el) {
        el.setAttribute('for', el.getAttribute('for') + '-c' + n);
      });
      container.appendChild(clone);
    }
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', pad);
  } else {
    pad();
  }
})();
"""

READ_PICKERS_JS = """() => {
  const pick = t => (t || '').replace(/\\s+/g, ' ').trim();
  return [...document.querySelectorAll('.product-detail-configurator-group')].map(group => ({
    name: pick(group.querySelector('.product-detail-configurator-group-title, legend, .form-label')?.textContent),
    option: !!group.querySelector('.hw-colour-configurator.is-hw-option-configurator'),
    visual: !!group.querySelector('.hw-colour-configurator.is-hw-visual-configurator'),
    back: (() => {
      const b = group.querySelector('.hw-colour-configurator__mobile-back');
      return b ? {aria: b.getAttribute('aria-label'), title: b.getAttribute('title'),
                  visible: !!(b.offsetWidth || b.offsetHeight)} : null;
    })(),
    exit: (() => {
      const b = group.querySelector('.hw-colour-configurator__desktop-exit');
      return b ? {text: pick(b.textContent), visible: !!(b.offsetWidth || b.offsetHeight)} : null;
    })(),
    toggle: (() => {
      const b = group.querySelector('[data-hw-colour-configurator-toggle]');
      return b ? {text: pick(b.textContent)} : null;
    })(),
    section: pick(group.querySelector('.hw-colour-configurator__title')?.textContent)
  })).filter(g => g.back || g.exit);
}"""


@pytest.fixture(scope="module")
def compiled_scss(tmp_path_factory) -> str:
    return compile_base_scss(tmp_path_factory.mktemp("eu-ui-11-scss"))


def _expand_size_picker(page) -> None:
    toggle = page.locator(
        '.is-hw-option-configurator [data-hw-colour-configurator-toggle]'
    ).first
    toggle.scroll_into_view_if_needed()
    toggle.click()
    page.wait_for_timeout(400)


def _expand_colour_picker(page) -> None:
    toggle = page.locator(
        '.is-hw-visual-configurator [data-hw-colour-configurator-toggle]'
    ).first
    toggle.scroll_into_view_if_needed()
    toggle.click()
    page.wait_for_timeout(400)


def _open_page(context, uri: str, width: int, height: int, pad_size_group: bool):
    page = context.new_page()
    if pad_size_group:
        page.add_init_script(PAD_SIZE_GROUP_JS)
    page.set_viewport_size({"width": width, "height": height})
    page.goto(uri, wait_until="load")
    page.wait_for_selector(".hw-colour-configurator", timeout=20000)
    return page


def test_option_picker_exit_controls_use_options_wording_on_tools(
    tmp_path: Path, compiled_scss: str
):
    shutil.copy2(DIST_JS, tmp_path / "hollywool-perf.js")
    (tmp_path / "hw_base_scss.css").write_text(compiled_scss, encoding="utf-8")
    uri, _meta = build_full_page_fixture(
        locale="en",
        product_type="needles",
        multi_group=True,
        tmp_path=tmp_path,
    )
    ARTIFACTS.mkdir(parents=True, exist_ok=True)
    measurements: dict[str, object] = {}

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(
            headless=True,
            ignore_default_args=["--hide-scrollbars"],
            args=["--no-proxy-server", "--disable-features=OverlayScrollbar,OverlayScrollbars"],
        )
        try:
            context = browser.new_context()
            # Mobile: the sheet is active, the back button is the visible top control.
            page = _open_page(context, uri, 390, 844, pad_size_group=True)
            _expand_size_picker(page)
            mobile = page.evaluate(READ_PICKERS_JS)
            measurements["size-picker-390"] = mobile
            option_rows = [row for row in mobile if row["option"]]
            assert len(option_rows) == 1, json.dumps(mobile)
            row = option_rows[0]
            assert row["name"].lower().endswith("size"), json.dumps(row)
            assert row["back"]["visible"], json.dumps(row)
            assert row["back"]["aria"] == "Show fewer options", json.dumps(row)
            assert row["back"]["title"] == "Show fewer options", json.dumps(row)
            assert row["toggle"]["text"] == "Show fewer options", json.dumps(row)
            assert row["exit"]["visible"] is False, json.dumps(row)
            assert row["section"].lower().startswith("available options"), json.dumps(row)
            page.screenshot(path=str(ARTIFACTS / "after-option-picker-390.png"))
            page.close()

            # Desktop: the desktop exit is the visible top control; the back
            # button stays in the accessibility tree with the same wording.
            page = _open_page(context, uri, 1280, 900, pad_size_group=True)
            _expand_size_picker(page)
            desktop = page.evaluate(READ_PICKERS_JS)
            measurements["size-picker-1280"] = desktop
            row = next(row for row in desktop if row["option"])
            assert row["exit"]["visible"], json.dumps(row)
            assert row["exit"]["text"] == "Show fewer options", json.dumps(row)
            assert row["back"]["aria"] == "Show fewer options", json.dumps(row)
            assert row["back"]["visible"] is False, json.dumps(row)
            assert row["toggle"]["text"] == "Show fewer options", json.dumps(row)
            page.screenshot(path=str(ARTIFACTS / "after-option-picker-1280.png"))
            page.close()

            # Regression twin: a real colour axis keeps the colour wording. Since V109 (owner
            # 07.12, «the card as in the mockup») the colour group of a yarn is the photo
            # palette: the native colour picker stays hidden and the «all shades» control opens
            # and closes the palette in shade terms; a tile still picks the native option.
            colour_dir = tmp_path / "colour"
            colour_dir.mkdir(parents=True, exist_ok=True)
            colour_uri, _meta = build_full_page_fixture(
                locale="en",
                product_type="yarn",
                colour_count=30,
                tmp_path=colour_dir,
            )
            page = context.new_page()
            page.set_viewport_size({"width": 390, "height": 844})
            page.goto(colour_uri, wait_until="load")
            page.wait_for_selector(".hw-pdp-stack.is-hw-palette-ready", state="attached", timeout=20000)
            colour = page.evaluate(READ_PICKERS_JS)
            measurements["colour-picker-390"] = colour
            row = next(row for row in colour if row["visual"])
            assert not page.is_visible(".hw-colour-configurator.is-hw-visual-configurator"), json.dumps(row)
            toggle = page.locator(".hw-pdp-shade__all")
            assert toggle.is_visible()
            assert toggle.inner_text().strip() == "All 30 shades"
            assert toggle.get_attribute("aria-expanded") == "false"
            assert not page.is_visible("dialog.hw-pdp-sheet[open]")
            toggle.click()
            sheet = page.locator("dialog.hw-pdp-sheet[open]")
            assert sheet.is_visible()
            assert toggle.get_attribute("aria-expanded") == "true"
            assert "30 shades" in sheet.locator(".hw-pdp-sheet__title").inner_text()
            tiles = sheet.locator(".hw-pdp-tile")
            assert tiles.count() == 30
            assert not page.is_visible(".hw-colour-configurator.is-hw-visual-configurator"), "the palette replaces the native colour picker"
            # a tile picks the native option behind it
            target = page.evaluate(
                """() => { var inputs = document.querySelectorAll('.hw-pdp-stack .product-detail-configurator-group')[0]
                  .querySelectorAll('.product-detail-configurator-option input');
                  var i = Array.prototype.findIndex.call(inputs, function (x) { return !x.checked; });
                  return { index: i, id: inputs[i].id }; }"""
            )
            tiles.nth(target["index"]).click()
            assert page.evaluate("id => document.getElementById(id).checked", target["id"]), json.dumps(target)
            measurements["colour-palette-390"] = {"tiles": tiles.count(), "picked": target}
            sheet.locator(".hw-pdp-sheet__done").click()
            assert not page.is_visible("dialog.hw-pdp-sheet[open]")
            assert page.locator(".hw-pdp-shade__all").inner_text().strip() == "All 30 shades"
            page.close()
        finally:
            browser.close()

    (ARTIFACTS / "eu-ui-11-picker-labels.json").write_text(
        json.dumps(measurements, indent=2) + "\n", encoding="utf-8"
    )


def test_release_pair_src_and_dist_are_identical() -> None:
    src = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"
    )
    assert DIST_JS.read_text(encoding="utf-8") == src.read_text(encoding="utf-8")
