"""Computed-DOM regression for the EU-UI-15 Flight picker summary squeeze.

On <576px the large-configurator picker builds a mobile summary grid of
`2.75rem 2.65rem minmax(0, 1fr)` (back button, photo slot, details). Text-only
options (LYKKE Flight sizes like "3.25 mm / 13 cm") have no photo, the media
slot gets `hidden`, and the details block was auto-placed into the reserved
2.65rem track — breaking the label nearly char-per-line at 485px (audit
screenshot 21). The fix collapses the grid to two tracks when the media slot
is hidden; the with-photo summary must keep its three-track layout.

The markup below replicates exactly what main.js
(createMobileColourPickerSummary / updateMobileColourPickerSummary) builds,
verified against the live DOM at hollywool.eu (grid `44px 42.39px 253.07px`,
details w=42, title 4 lines before the fix). The stylesheet is the full
compiled plugin base.scss, not a hand-picked slice.
"""

from __future__ import annotations

import json
import shutil
from pathlib import Path

from playwright.sync_api import sync_playwright

from tests.shopware.pdp_v2_render import (
    DIST_JS,
    build_full_page_fixture,
    build_page_context,
    compile_base_scss,
    render_page_html,
)

ROOT = Path(__file__).resolve().parents[2]
ARTIFACTS = ROOT / ".agent/artifacts/eu-ui-15"

# Pad the text "Size" group to 26 labelled options BEFORE the dist bundle's
# DOMContentLoaded enhancer runs (init-script listeners register first), so the
# real main.js builds the large picker wrapper for a Flight-like text axis.
# Kept local to this file: the PR branch carries only the EU-UI-15 commits.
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

PICKER = """
<div class="product-detail-configurator-group is-hw-large-colour-configurator">
  <div class="hw-colour-configurator is-hw-option-configurator is-hw-colour-expanded">
    <div class="hw-colour-configurator__mobile-summary" aria-live="polite">
      <button type="button" class="hw-colour-configurator__mobile-back"
              aria-label="Show fewer options"></button>
      {media}
      <div class="hw-colour-configurator__mobile-summary-details">
        <div class="hw-colour-configurator__mobile-summary-title">3.25 mm / 13 cm</div>
        <div class="hw-colour-configurator__mobile-summary-stock">15 available</div>
      </div>
    </div>
    <div class="hw-colour-configurator__viewport"></div>
    <button type="button" class="hw-colour-configurator__toggle">Show fewer options</button>
  </div>
</div>
"""
TEXT_MEDIA = '<div class="hw-colour-configurator__mobile-summary-media" hidden></div>'
PHOTO_MEDIA = (
    '<div class="hw-colour-configurator__mobile-summary-media">'
    "<img alt='' src=\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' "
    "width='42' height='42'%3E%3Crect fill='%23ddd' width='42' height='42'/%3E%3C/svg%3E\">"
    "</div>"
)

PAGE = (
    "<!doctype html><html class='is-hw-mobile-colour-picker-active' "
    "style='overflow-y:scroll'><head><style>{css}</style></head>"
    "<body class='is-ctl-product'>{picker}</body></html>"
)

MEASURE = """() => {
  const summary = document.querySelector('.hw-colour-configurator__mobile-summary');
  const rect = el => { const r = el.getBoundingClientRect();
    return {left: r.left, right: r.right, width: r.width, top: r.top, height: r.height}; };
  const oneLine = el => {
    if (!el) return null;
    const lh = parseFloat(getComputedStyle(el).lineHeight) || 16;
    return Math.abs(el.getBoundingClientRect().height - lh) <= 1.5;
  };
  const trackCount = value => value.trim().split(/\\s+/).length;
  const media = summary.querySelector('.hw-colour-configurator__mobile-summary-media');
  const details = summary.querySelector('.hw-colour-configurator__mobile-summary-details');
  const title = summary.querySelector('.hw-colour-configurator__mobile-summary-title');
  const stock = summary.querySelector('.hw-colour-configurator__mobile-summary-stock');
  return {
    viewportWidth: innerWidth,
    display: getComputedStyle(summary).display,
    grid: getComputedStyle(summary).gridTemplateColumns,
    tracks: trackCount(getComputedStyle(summary).gridTemplateColumns),
    mediaHidden: media ? media.hidden : null,
    media: media ? rect(media) : null,
    details: rect(details),
    title: {...rect(title), oneLine: oneLine(title)},
    stock: {...rect(stock), oneLine: oneLine(stock)},
    optionGrid: (() => {
      const grid = document.querySelector('.is-hw-option-configurator .hw-colour-configurator__grid');
      if (!grid) {
        const probe = document.createElement('div');
        probe.className = 'hw-colour-configurator__grid';
        document.querySelector('.hw-colour-configurator').appendChild(probe);
        const cols = getComputedStyle(probe).gridTemplateColumns;
        probe.remove();
        return trackCount(cols);
      }
      return trackCount(getComputedStyle(grid).gridTemplateColumns);
    })(),
  };
}"""


def _measure(browser, css: str, width: int, picker: str) -> dict:
    page = browser.new_page(viewport={"width": width, "height": 844})
    page.set_content(PAGE.format(css=css, picker=picker))
    page.wait_for_timeout(120)
    measured = page.evaluate(MEASURE)
    page.close()
    return measured


def test_picker_summary_text_option_is_not_squeezed_and_photo_option_keeps_three_tracks(
    tmp_path: Path,
):
    css = compile_base_scss(tmp_path)
    ARTIFACTS.mkdir(parents=True, exist_ok=True)
    measurements: dict[str, dict] = {}

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(
            headless=True,
            ignore_default_args=["--hide-scrollbars"],
            args=["--no-proxy-server", "--disable-features=OverlayScrollbar,OverlayScrollbars"],
        )
        try:
            # Mobile sheet (<576px): text-only options like the Flight size picker.
            for width in (390, 485):
                assert width < 576
                text = _measure(browser, css, width, PICKER.format(media=TEXT_MEDIA))
                measurements[f"text-{width}"] = text
                assert text["display"] == "grid", text
                # The defect state reserved the 2.65rem photo track (≈42px) for details.
                assert text["details"]["width"] >= 150, json.dumps(text)
                # Label and availability must read without char-per-line wrapping.
                assert text["title"]["oneLine"], json.dumps(text)
                assert text["stock"]["oneLine"], json.dumps(text)
                # No horizontal overflow inside the summary.
                assert text["details"]["right"] <= text["viewportWidth"], json.dumps(text)

                # Regression guard: the colour summary with a photo keeps 3 tracks,
                # and the details never overlap the photo slot.
                photo = _measure(browser, css, width, PICKER.format(media=PHOTO_MEDIA))
                measurements[f"photo-{width}"] = photo
                assert photo["tracks"] == 3, json.dumps(photo)
                assert not photo["mediaHidden"], json.dumps(photo)
                assert photo["title"]["oneLine"], json.dumps(photo)
                assert photo["details"]["left"] >= photo["media"]["right"] - 0.5, json.dumps(
                    photo
                )

            # Desktop (>=1280): the mobile sheet stays off and the option grid
            # keeps its three-column layout — the fix must not touch desktop.
            for width in (1280, 1440):
                desktop = _measure(browser, css, width, PICKER.format(media=PHOTO_MEDIA))
                measurements[f"desktop-{width}"] = desktop
                assert desktop["display"] == "none", json.dumps(desktop)
                assert desktop["optionGrid"] == 3, json.dumps(desktop)
        finally:
            browser.close()

    (ARTIFACTS / "eu-ui-15-dom-measurements.json").write_text(
        json.dumps(measurements, indent=2) + "\n", encoding="utf-8"
    )


def test_picker_summary_screenshots_all_widths(tmp_path: Path):
    css = compile_base_scss(tmp_path)
    ARTIFACTS.mkdir(parents=True, exist_ok=True)

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(
            headless=True,
            ignore_default_args=["--hide-scrollbars"],
            args=["--no-proxy-server"],
        )
        try:
            for width, picker, name in (
                (390, TEXT_MEDIA, "after-390"),
                (485, TEXT_MEDIA, "after-485"),
                (1280, PHOTO_MEDIA, "after-1280"),
                (1440, PHOTO_MEDIA, "after-1440"),
            ):
                page = browser.new_page(
                    viewport={"width": width, "height": 844 if width < 576 else 900}
                )
                page.set_content(PAGE.format(css=css, picker=PICKER.format(media=picker)))
                page.wait_for_timeout(120)
                page.screenshot(path=str(ARTIFACTS / f"{name}.png"), full_page=True)
                page.close()
        finally:
            browser.close()
    assert sorted(path.name for path in ARTIFACTS.glob("after-*.png")) == [
        "after-1280.png",
        "after-1440.png",
        "after-390.png",
        "after-485.png",
    ]


def test_live_picker_flow_select_reopen_summary_is_not_squeezed(tmp_path: Path):
    """Codex review #1599 (P1): the audit flow through the REAL production stack.

    The real Twig page (needles, two configurator groups) is served with the real
    dist bundle; the text group is padded past the 24-option threshold so the real
    main.js builds the picker wrapper. The option is switched through the real
    variant-switch pipeline (fetch stubbed exactly like the playwright gate), the
    picker is closed and reopened, and the summary — built by main.js from the
    checked option — must be wide enough to read its label and availability on
    one line. The hand-written fixture tests above stay as the pure geometry
    regression; this one proves the deployed stack behaves the same.
    """
    shutil.copy2(DIST_JS, tmp_path / "hollywool-perf.js")
    context_kwargs = dict(
        locale="en",
        product_type="needles",
        multi_group=True,
        selected_options=("color-a", "size-small"),
    )
    uri, _meta = build_full_page_fixture(tmp_path=tmp_path, **context_kwargs)
    server_html = render_page_html(
        build_page_context(**context_kwargs), tmp_path
    )
    ARTIFACTS.mkdir(parents=True, exist_ok=True)

    READ_SUMMARY = """() => {
      const pick = t => (t || '').replace(/\\s+/g, ' ').trim();
      const summary = document.querySelector(
        '.is-hw-option-configurator .hw-colour-configurator__mobile-summary');
      if (!summary) return {summary: false};
      const rect = el => { const r = el.getBoundingClientRect();
        return {left: r.left, width: r.width, height: r.height}; };
      const oneLine = el => {
        if (!el) return null;
        const lh = parseFloat(getComputedStyle(el).lineHeight) || 16;
        return Math.abs(el.getBoundingClientRect().height - lh) <= 1.5;
      };
      const checked = document.querySelector(
        '.is-hw-option-configurator .product-detail-configurator-option-input:checked');
      const checkedLabel = checked ? pick(checked.closest('.product-detail-configurator-option')
        ?.querySelector('.product-detail-configurator-option-label')?.textContent) : null;
      const title = summary.querySelector('.hw-colour-configurator__mobile-summary-title');
      const stock = summary.querySelector('.hw-colour-configurator__mobile-summary-stock');
      const details = summary.querySelector('.hw-colour-configurator__mobile-summary-details');
      return {
        summary: true,
        expanded: document.documentElement.classList.contains('is-hw-mobile-colour-picker-active'),
        tracks: getComputedStyle(summary).gridTemplateColumns.trim().split(/\\s+/).length,
        detailsWidth: details ? details.getBoundingClientRect().width : 0,
        title: title ? {text: pick(title.textContent), oneLine: oneLine(title)} : null,
        stockOneLine: oneLine(stock),
        checkedLabel,
      };
    }"""

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(
            headless=True,
            ignore_default_args=["--hide-scrollbars"],
            args=["--no-proxy-server", "--disable-features=OverlayScrollbar,OverlayScrollbars"],
        )
        try:
            page = browser.new_page(viewport={"width": 485, "height": 844})
            page.add_init_script(PAD_SIZE_GROUP_JS)
            page.goto(uri, wait_until="load")
            page.wait_for_selector(".is-hw-option-configurator .hw-colour-configurator__toggle", timeout=20000)
            # The variant-switch endpoint only; anything else re-serves the fixture
            # page with the OTHER size option selected — production re-renders the
            # buy widget with the newly chosen variant, so does this stub.
            page.evaluate(
                """html => {
                  window.PluginManager = {initializePluginsInParentElement: () => {}};
                  const switched = html
                    .replace(/(value="size-small"[^>]*?) checked="checked"/, '$1')
                    .replace(/(value="size-large")/, '$1 checked="checked"');
                  window.fetch = url => (String(url).includes('variant-switch')
                    || String(url).includes('frontend.detail.switch'))
                    ? Promise.resolve({json: () => Promise.resolve({url: window.location.href})})
                    : Promise.resolve({text: () => Promise.resolve(switched)});
                }""",
                server_html,
            )

            def close_if_open(step: str) -> None:
                if not page.evaluate(
                    "() => document.documentElement.classList"
                    ".contains('is-hw-mobile-colour-picker-active')"
                ):
                    return
                # The audit flow reopens the picker: the back control closes the
                # sheet; production restores it on the next expand.
                page.locator(
                    ".is-hw-option-configurator .hw-colour-configurator__mobile-back"
                ).first.click()
                page.wait_for_timeout(400)
                assert not page.evaluate(
                    "() => document.documentElement.classList"
                    ".contains('is-hw-mobile-colour-picker-active')"
                ), (step, "sheet did not close")

            def expand_and_assert(step: str) -> dict:
                close_if_open(step)
                page.locator(
                    ".is-hw-option-configurator [data-hw-colour-configurator-toggle]"
                ).first.click()
                page.wait_for_timeout(400)
                state = page.evaluate(READ_SUMMARY)
                assert state["summary"], (step, state)
                assert state["expanded"], (step, state)
                assert state["tracks"] == 2, (step, state)
                assert state["detailsWidth"] >= 150, (step, state)
                assert state["title"]["oneLine"], (step, state)
                assert state["stockOneLine"], (step, state)
                # The summary is built from the checked option of the real form.
                assert state["title"]["text"].lower() == state["checkedLabel"].lower(), (
                    step, state
                )
                return state

            first = expand_and_assert("initial-expand")

            # Audit flow: choose the other size, then reopen the picker.
            other = "size-large" if first["checkedLabel"].lower() == "small" else "size-small"
            page.locator(f'.is-hw-option-configurator input[value="{other}"]').evaluate(
                "e => {e.checked = true; e.dispatchEvent(new Event('change', {bubbles: true}));}"
            )
            page.wait_for_function(
                "() => !document.querySelector('form[data-variant-switch]')"
                ".dataset.hollywoolSwitchPending",
                timeout=10000,
            )
            page.wait_for_timeout(400)

            reopened = expand_and_assert("after-switch-reopen")
            assert reopened["checkedLabel"].lower() == other.replace("size-", ""), (
                reopened
            )
            page.screenshot(path=str(ARTIFACTS / "live-flow-485.png"))
            page.close()
        finally:
            browser.close()
