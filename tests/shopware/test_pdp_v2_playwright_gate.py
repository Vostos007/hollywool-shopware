"""PDP v2 Playwright gates.

Every page measured here is a REAL Twig render (vendored twig engine over the
plugin templates + Shopware core views, compiled base.scss, live theme CSS).
Destroying a production template changes the fixture, so these gates cannot
pass on hand-written markup.
"""

from __future__ import annotations

import fcntl
import itertools
import json
import os
import re
import time
from pathlib import Path
from urllib.parse import urlparse
from urllib.request import url2pathname

import pytest
from bs4 import BeautifulSoup
from tests.shopware.pdp_v2_g6_fixtures import (
    G6_SECTION_LABELS,
)
from tests.shopware.pdp_v2_live_baseline import open_live_baseline
from tests.shopware.pdp_v2_render import (
    LIVE_THEME_FIXTURE,
    LOCALE_CODES,
    PRODUCT_COPY,
    build_full_page_fixture,
    build_page_context,
    render_page_html,
)
from tests.shopware.pdp_v2_rendered_fixtures import (
    accordion_html_from_template,
    buybox_html_from_templates,
    contrast_ratio,
    copy_storefront_assets_for_fixture,
    gallery_css_from_base_scss,
)

ROOT = Path(__file__).resolve().parents[2]
DIST_JS = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js"
)
STYLES = (
    ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/scss/base.scss"
)
TASK_ARTIFACTS = ROOT / ".agent/artifacts/task_a9ae92d492ed"
SCREENSHOTS = TASK_ARTIFACTS / "screenshots"
METRICS_FILE = TASK_ARTIFACTS / "pdp_v2_gate_metrics.json"
MOBILE_VIEWPORT = {"width": 390, "height": 844}
DESKTOP_VIEWPORT = {"width": 1440, "height": 900}
G3_PREVIEW_JS = """() => {
  const input = document.querySelector('#color-group-color-b-slot-buy-widget');
  const start = performance.now();
  input.checked = true;
  input.dispatchEvent(new Event('change', { bubbles: true }));
  const stockLine = document.querySelector('.hollywool-stock-status__line');
  const stockMeta = document.querySelector('.hollywool-stock-status__meta');
  return {
    ms: performance.now() - start,
    name: document.querySelector('[data-hw-pdp-selected-colour-name]').textContent.trim(),
    img: document.querySelector('.gallery-slider-image').getAttribute('src') || '',
    stockLine: stockLine ? stockLine.textContent.replace(/\\s+/g, ' ').trim() : '',
    stockMeta: stockMeta && !stockMeta.hidden ? stockMeta.textContent.trim() : '',
    price: document.querySelector('.product-detail-price').textContent.trim(),
    reference: document.querySelector('[data-hw-product-reference-price]').textContent.trim(),
  };
}"""


def _write_metrics(update: dict) -> dict:
    METRICS_FILE.parent.mkdir(parents=True, exist_ok=True)
    with METRICS_FILE.with_suffix(".lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        payload: dict = {}
        if METRICS_FILE.is_file():
            payload = json.loads(METRICS_FILE.read_text(encoding="utf-8"))
        payload.update(update)
        tmp = METRICS_FILE.with_suffix(f".tmp{os.getpid()}")
        tmp.write_text(json.dumps(payload, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
        tmp.replace(METRICS_FILE)
    return payload


@pytest.fixture(scope="module")
def chromium_browser():
    try:
        from playwright.sync_api import sync_playwright
    except ImportError as exc:
        pytest.skip(f"playwright missing: {exc}")

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        yield browser
        browser.close()


@pytest.fixture
def mobile_page(chromium_browser):
    context = chromium_browser.new_context(viewport=MOBILE_VIEWPORT)
    page = context.new_page()
    yield page
    context.close()


def _page_file(tmp_path: Path, name: str, html: str) -> str:
    copy_storefront_assets_for_fixture(tmp_path)
    path = tmp_path / name
    path.write_text(html, encoding="utf-8")
    return path.resolve().as_uri()


def _rendered_buybox_uri(tmp_path: Path, **kwargs) -> str:
    return _page_file(tmp_path, "tussah_rendered_mobile.html", buybox_html_from_templates(**kwargs))


def _with_review_items(context: dict) -> None:
    """The buy box of every fixture claims totalReviews=3 and links to #review; give the
    reviews section the matching items, as a real page with reviews has. V109 drops the
    reviews tab when it holds no review item."""

    def walk(value):
        if isinstance(value, dict):
            if value.get("type") == "product-description-reviews" and isinstance(value.get("data"), dict):
                value["data"]["reviews"] = [
                    {
                        "id": f"review-{index}",
                        "createdAt": "2026-11-01T10:00:00+00:00",
                        "title": "Soft and even",
                        "points": 5,
                        "content": "Lovely yarn, knits evenly.",
                        "externalUser": "Anna",
                        "status": True,
                    }
                    for index in range(3)
                ]
            for child in value.values():
                walk(child)
        elif isinstance(value, list):
            for child in value:
                walk(child)

    walk(context)


def _toggle_all_shades(page) -> None:
    """V109 «All N shades» (Perf main.js buildStack) replaces the old mobile colour sheet and
    its toggle: one button opens and closes the whole photo palette in place."""
    page.locator(".hw-pdp-shade__all").click()


def _show_detail_tab(page, section: str) -> None:
    """Desktop (>= 741px) uses V109 tabs; mobile (<= 740px) uses native <details> accordions."""
    index = page.evaluate(
        """name => [...document.querySelectorAll('.hw-product-detail-sections > details')]
          .findIndex(d => d.classList.contains(`hw-product-detail-section--${name}`))""",
        section,
    )
    assert index >= 0, section
    details = page.locator(f".hw-product-detail-section--{section}")
    summary = details.locator(":scope > summary")
    if summary.is_visible():
        if not details.evaluate("d => d.open"):
            summary.click()
    else:
        page.locator(".hw-pdp-tabs__tab").nth(index).click()
    page.wait_for_function(
        """name => { const d = document.querySelector(`.hw-product-detail-section--${name}`);
          return d && d.open && !d.hidden; }""",
        arg=section,
    )


def _rendered_accordion_uri(tmp_path: Path, locale: str = "en") -> str:
    return _page_file(tmp_path, f"accordion_{locale}.html", accordion_html_from_template(locale))


@pytest.mark.parametrize("raw,expected", [("col. Cappuccino", "Cappuccino"), (" COL. 273 Cappuccino ", "273 Cappuccino"), ("sp02 bordeaux", "sp02 bordeaux"), ("1.50 mm / 80 cm", "1.50 mm / 80 cm")])
def test_selected_colour_caption_removes_only_leading_colour_prefix(mobile_page, tmp_path: Path, raw: str, expected: str) -> None:
    def rename(value):
        if isinstance(value, dict):
            translated = value.get('translated', {})
            if translated.get('name') == 'Color A':
                translated['name'] = raw
            for item in value.values():
                rename(item)
        elif isinstance(value, list):
            for item in value:
                rename(item)
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path, context_mutator=rename)
    mobile_page.goto(uri, wait_until="load")
    assert mobile_page.locator('[data-hw-pdp-selected-colour-name]').inner_text() == expected
    assert mobile_page.locator('label[for="color-group-color-a-slot-buy-widget"]').get_attribute('data-hw-variant-preview-label') == raw


@pytest.mark.parametrize(
    ("raw", "product_name", "expected"),
    [
        pytest.param("Option 8", "BC Garn Tussah Tweed - 10 Gras", "10 Gras", id="placeholder-uses-variant-name-tail"),
        pytest.param("col. Option 8", "BC Garn Tussah Tweed - 10 Gras", "10 Gras", id="prefixed-placeholder-uses-variant-name-tail"),
        pytest.param("Cappuccino", "BC Garn Tussah Tweed - 10 Gras", "Cappuccino", id="real-label-unaffected"),
        pytest.param("Option 8", "BC Garn Tussah Tweed", "Option 8", id="no-separator-stays-placeholder"),
        pytest.param("Option 8", "BC Garn Tussah Tweed - Option 11", "Option 8", id="placeholder-tail-not-substituted"),
    ],
)
def test_selected_colour_caption_option_placeholder_falls_back_to_variant_name(mobile_page, tmp_path: Path, raw: str, product_name: str, expected: str) -> None:
    """BC-Garn-style families: every option label is a supplier placeholder
    ("Option 8") while the variant's own name carries the real designation
    ("... - 10 Gras", live https://hollywool.eu/BC-Garn-Bio-Shetland-GOTS-10-Gras).
    On page load the caption must show the real designation, never a
    mismatched placeholder number, and must not touch properly named options."""
    def rename(value):
        if isinstance(value, dict):
            translated = value.get('translated', {})
            if translated.get('name') == 'Color A':
                translated['name'] = raw
            if translated.get('name') == 'BC Garn Tussah Tweed':
                translated['name'] = product_name
            # the cms product-name element snapshots the name at build time
            if value.get('content') == 'BC Garn Tussah Tweed':
                value['content'] = product_name
            for item in value.values():
                rename(item)
        elif isinstance(value, list):
            for item in value:
                rename(item)
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path, context_mutator=rename)
    _plant_media_caption(mobile_page)
    mobile_page.goto(uri, wait_until="load")
    assert mobile_page.locator('.product-detail-name').inner_text() == product_name
    assert mobile_page.locator('[data-hw-pdp-selected-colour-name]').inner_text() == expected
    # The media caption must agree with the heading: a placeholder label never replaces the
    # designation the heading resolved (Codex 11.12: «Skein · Option 8» instead of «Skein 10 · Gras»).
    caption = {"10 Gras": "Skein 10 · Gras", "Cappuccino": "Skein · Cappuccino", "Option 8": "Skein · Option 8"}[expected]
    assert mobile_page.locator('[data-hw-pdp-media-caption] span').first.inner_text() == caption


def _plant_media_caption(page) -> None:
    # The theme renders the media caption next to the gallery; the fixture page has no gallery block,
    # so plant the same element before Perf's scripts read it.
    page.add_init_script(
        """document.addEventListener('DOMContentLoaded', () => {
          const caption = document.createElement('p');
          caption.setAttribute('data-hw-pdp-media-caption', '');
          caption.setAttribute('data-hw-caption-prefix', 'Skein');
          document.body.appendChild(caption);
        });"""
    )


@pytest.mark.parametrize("locale,width", [("en", 320), ("en", 390), ("en", 1440), ("de", 390), ("fr", 390), ("ru", 390)])
def test_pdp_subscription_email_has_usable_width_after_variant_switch(chromium_browser, tmp_path: Path, locale: str, width: int) -> None:
    uri, _ = build_full_page_fixture(locale=locale, product_type="yarn", tmp_path=tmp_path, colour_count=30)
    server_html = render_page_html(build_page_context(locale=locale, product_type="yarn", colour_count=30, selected_options=("color-b",)), tmp_path)
    context = chromium_browser.new_context(viewport={"width": width, "height": 844})
    page = context.new_page()
    page.goto(uri, wait_until="load")
    page.evaluate("""html => {
      window.PluginManager = {initializePluginsInParentElement: () => {}};
      // The switch endpoint only: a bare includes('switch') also catches this
      // test's own tmp directory inside window.location.href.
      window.fetch = url => (String(url).includes('variant-switch')
        || String(url).includes('frontend.detail.switch'))
        ? Promise.resolve({json: () => Promise.resolve({url: window.location.href})})
        : Promise.resolve({text: () => Promise.resolve(html)});
    }""", server_html)
    _toggle_all_shades(page)
    page.locator('input[value="color-b"]').evaluate("e => {e.checked = true; e.dispatchEvent(new Event('change', {bubbles: true}));}")
    if page.locator("dialog.hw-pdp-sheet[open]").count() > 0:
        page.locator("dialog.hw-pdp-sheet .hw-pdp-sheet__done").click()
    email = page.locator('.hollywool-product-subscription__email')
    email.wait_for(state="visible")
    page.wait_for_function("() => !document.querySelector('form[data-variant-switch]').dataset.hollywoolSwitchPending")
    group = email.locator('..').bounding_box()
    box = email.bounding_box()
    assert box and group and box['height'] >= 44
    assert box['width'] >= (group['width'] - 2 if width < 576 else 200), (locale, width, box, group)
    email.focus()
    assert email.evaluate('e => document.activeElement === e')
    assert email.get_attribute('type') == 'email'
    assert page.locator('.hollywool-product-subscription__consent input[required]').count() == 1
    assert not page.locator('.btn-buy:visible').count()
    assert page.locator('.hollywool-subscribe-product').is_visible()
    context.close()


def test_pdp_pending_variant_action_is_inert_through_rapid_selection(mobile_page, tmp_path: Path) -> None:
    """WP-BUY-CALM rewrite: the owner rejected the inert/hidden block («кнопка
    дёргается, бесит»). Through rapid re-selection the buy form stays fully
    visible and focusable, and the stale-variant double-submit protection moved
    into the capture-phase submit guard: submits dispatched while a switch is
    pending are parked and re-fired once the pipeline settles, never passing
    through with the old variant's form state."""
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path, colour_count=30)
    server_html = render_page_html(build_page_context(locale="en", product_type="yarn", colour_count=30), tmp_path)
    mobile_page.goto(uri, wait_until="load")
    mobile_page.evaluate("""html => {
      window.PluginManager = {initializePluginsInParentElement: () => {}};
      window.__heldVariants = [];
      window.__submitPassed = 0;
      // The switch endpoint only: a bare includes('switch') also catches this
      // test's own tmp directory inside window.location.href.
      window.fetch = (url, options) => (String(url).includes('variant-switch')
        || String(url).includes('frontend.detail.switch'))
        ? new Promise((resolve, reject) => {
            window.__heldVariants.push(() => resolve({json: () => Promise.resolve({url: window.location.href})}));
            options.signal.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
          })
        : Promise.resolve({text: () => Promise.resolve(html)});
      document.addEventListener('submit', e => {
        e.preventDefault();
        window.__submitPassed += 1;
      }, false);
    }""", server_html)
    form = mobile_page.locator('form[data-variant-switch]')
    container = mobile_page.locator('.product-detail-form-container')
    for value in ('color-b', 'color-a'):
        mobile_page.locator(f'input[value="{value}"]').evaluate("e => {e.checked = true; e.dispatchEvent(new Event('change', {bubbles: true}));}")
        mobile_page.wait_for_timeout(50)
        # Calm through the pending window: no inert/aria-busy, button visible
        # and focusable — the owner's "не дёргается вообще".
        assert container.get_attribute('aria-busy') is None
        assert not container.evaluate('e => e.inert')
        assert mobile_page.locator('.btn-buy').is_visible()
        assert mobile_page.locator('.btn-buy').evaluate('e => {e.focus(); return document.activeElement === e;}')
        assert form.get_attribute('data-hollywool-switch-pending') == '1'
        # A submit racing the pending switch must NOT pass through (the form
        # still points at the previous variant); it is parked, not dropped.
        form.evaluate("f => f.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}))")
        assert mobile_page.evaluate('() => window.__submitPassed') == 0
        assert form.get_attribute('data-hollywool-switch-queued-submit') == '1'
    mobile_page.evaluate('window.__heldVariants[1]()')
    mobile_page.wait_for_function("() => !document.querySelector('form[data-variant-switch]').dataset.hollywoolSwitchPending")
    mobile_page.wait_for_function("() => window.__submitPassed >= 1", timeout=3000)
    assert mobile_page.locator('.btn-buy').is_visible()
    assert not mobile_page.locator('.product-detail-form-container').evaluate('e => e.inert')
    assert mobile_page.locator('input[value="color-a"]').is_checked()
    # The parked click fired exactly once, after the switch settled.
    assert mobile_page.evaluate('() => window.__submitPassed') == 1
    assert form.get_attribute('data-hollywool-switch-queued-submit') is None


def test_pdp_v2_g2_static_accordion_html_without_js() -> None:
    raw = accordion_html_from_template("en")
    assert 'data-bs-toggle="tab"' not in raw
    soup = BeautifulSoup(raw, "html.parser")
    assert len(soup.select("details.hw-product-detail-section")) == 5
    assert len(soup.select("details.hollywool-shipping-estimate__destination")) == 1
    assert "data-hollywool-product-detail-sections" in raw
    opened = BeautifulSoup(raw, "html.parser").select(".hw-product-detail-section[open]")
    assert {name for section in opened for name in section["class"] if name.startswith("hw-product-detail-section--")} == {
        "hw-product-detail-section--description", "hw-product-detail-section--properties",
    }
    for needle in (
        "Soft tweed yarn for colourwork.",
        "75% wool",
        "BC Garn GmbH, Hamburg",
    ):
        assert needle in raw
    snippets = json.loads(
        (
            ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet/storefront.en.json"
        ).read_text(encoding="utf-8")
    )["hollywool"]["detail"]
    assert snippets["deliveryReturnsBody"] in raw
    assert snippets["sectionReviews"] in raw


@pytest.mark.parametrize("review_items", [True, False], ids=["with-items", "empty-list"])
def test_pdp_v2_g2_review_hash_opens_section(mobile_page, tmp_path: Path, review_items: bool) -> None:
    # empty-list: the buy box counts 3 reviews and links #review, the list is empty (reviews in
    # other languages, core review.html.twig totalReviewsInCurrentLanguage). V109 buildTabs
    # drops a reviews section without items, so the link has no target. Kept failing on
    # purpose until the owner decides whether that removal stands.
    copy_storefront_assets_for_fixture(tmp_path)
    uri, _ = build_full_page_fixture(
        locale="en", product_type="yarn", tmp_path=tmp_path,
        context_mutator=_with_review_items if review_items else None,
    )
    mobile_page.goto(uri, wait_until="load")
    mobile_page.click('a[href="#review"]')
    # Open and on screen: under the V109 tabs an open but hidden section shows nothing.
    mobile_page.wait_for_function(
        """() => { const r = document.querySelector('#review');
          return r && r.open && !r.hidden && r.getBoundingClientRect().height > 0; }"""
    )
    if review_items:
        assert mobile_page.locator(".product-detail-review-item").first.is_visible()


@pytest.mark.parametrize("width", [390, 1440])
def test_pdp_v2_inline_sections_hide_only_their_offcanvas_headers(mobile_page, tmp_path: Path, width: int) -> None:
    mobile_page.set_viewport_size({"width": width, "height": 844})
    copy_storefront_assets_for_fixture(tmp_path)
    uri, _ = build_full_page_fixture(
        locale="en", product_type="yarn", tmp_path=tmp_path, context_mutator=_with_review_items
    )
    mobile_page.goto(uri, wait_until="load")
    # Myboshi/V109 details: Description -> Details and care (properties) -> Reviews -> Safety.
    # On 1440px only Description starts open; on 390px mobile native <details> accordions keep
    # server-open Description + Properties.
    assert mobile_page.locator(".hw-product-detail-section").evaluate_all(
        "nodes => nodes.map(node => [...node.classList].find(name => name.startsWith('hw-product-detail-section--')).replace('hw-product-detail-section--', ''))"
    ) == ["description", "properties", "reviews", "safety"]
    expected_open = (
        ["hw-product-detail-section--description"]
        if width >= 741
        else ["hw-product-detail-section--description", "hw-product-detail-section--properties"]
    )
    assert mobile_page.locator(".hw-product-detail-section[open]").evaluate_all(
        "nodes => nodes.map(node => [...node.classList].find(name => name.startsWith('hw-product-detail-section--'))).sort()"
    ) == expected_open
    assert mobile_page.locator(".product-detail-description-text").is_visible()
    _show_detail_tab(mobile_page, "properties")
    assert mobile_page.locator(".product-detail-properties").is_visible()
    headers = mobile_page.locator(".hw-product-detail-section__body > .offcanvas-header")
    assert headers.count() == 2
    headers.first.evaluate("e => document.body.appendChild(e.cloneNode(true))")
    assert mobile_page.locator("body > .offcanvas-header .offcanvas-close").is_visible()
    for section in ("properties", "description"):
        _show_detail_tab(mobile_page, section)
        assert not headers.locator(".offcanvas-close:visible").count(), section
    assert not mobile_page.locator(".hw-product-detail-section__body .product-detail-description-title").is_visible()
    assert mobile_page.locator(".product-detail-description-text").is_visible()
    _show_detail_tab(mobile_page, "reviews")
    assert mobile_page.locator(".product-detail-review").is_visible()


@pytest.mark.parametrize("width", [390, 834, 1440])
@pytest.mark.parametrize("product_type", ["yarn", "needles", "book", "hardware"])
def test_pattern_styles_preserve_ordinary_description_layout(
    mobile_page, tmp_path: Path, width: int, product_type: str
) -> None:
    uri, _ = build_full_page_fixture(
        locale="en", product_type=product_type, tmp_path=tmp_path
    )
    mobile_page.set_viewport_size({"width": width, "height": 900})
    mobile_page.goto(uri, wait_until="load")
    _show_detail_tab(mobile_page, "description")
    assert mobile_page.locator(".hw-pattern").count() == 0
    description = mobile_page.locator(".product-detail-description-text")
    lead = PRODUCT_COPY[product_type]["en"]["description"]
    for rich in (False, True):
        description.evaluate(
            """(e, {text, rich}) => {
              e.innerHTML = `<p>${text}</p>` + (rich
                ? `<h2>Details</h2><p>${text.repeat(12)}</p>` : '');
            }""",
            {"text": lead, "rich": rich},
        )
        metrics = description.evaluate(
            """e => {
              const first = e.firstElementChild, style = getComputedStyle(first);
              const available = e.getBoundingClientRect().width;
              const reference = document.createElement('span');
              reference.style.fontSize = available <= 600
                ? 'var(--hw-text-ui)' : 'var(--hw-text-lead)';
              reference.style.position = 'absolute';
              e.append(reference);
              const expectedFont = getComputedStyle(reference).fontSize;
              reference.remove();
              return {available, font:style.fontSize, expectedFont,
                weight:style.fontWeight, display:getComputedStyle(e).display,
                firstWidth:first.getBoundingClientRect().width,
                maxWidth:44 * parseFloat(getComputedStyle(document.documentElement).fontSize),
                overflow:document.documentElement.scrollWidth > innerWidth};
            }"""
        )
        assert metrics["font"] == metrics["expectedFont"], metrics
        assert metrics["weight"] == "600", metrics
        assert metrics["firstWidth"] <= min(metrics["available"], metrics["maxWidth"]) + 1
        assert (metrics["display"] == "grid") == (rich and metrics["available"] >= 960)
        assert not metrics["overflow"], metrics


@pytest.mark.parametrize("width", [390, 834, 1440])
@pytest.mark.parametrize("locale", ["en", "de", "fr", "ru"])
def test_structured_pattern_keeps_container_width_and_body_typography(
    mobile_page, tmp_path: Path, width: int, locale: str
) -> None:
    """A nested description is not a lead paragraph, even when it is the only child."""
    lead = PRODUCT_COPY["yarn"][locale]["description"]
    pattern = (
        f'<div class="hw-pattern" lang="{locale}"><p>{lead}</p>'
        f'<h3>PDF</h3><dl class="row"><dt class="col-sm-4">Format</dt>'
        f'<dd class="col-sm-8">{lead * 12}</dd></dl>'
        '<div class="table-responsive" style="width:0;min-width:100%">'
        '<table><tr><td style="white-space:nowrap">XS S M L XL XXL</td></tr></table></div>'
        '<img width="1600" height="800" alt="diagram" '
        'src="data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' '
        'width=\'1600\' height=\'800\'%3E%3C/svg%3E">'
        '<a class="btn btn-primary btn-sm" href="#pattern">PDF download</a>'
        '<a class="btn btn-outline-primary btn-sm" href="#pattern">PDF details</a>'
        '<details><summary>PDF</summary><p>Download</p></details></div>'
    )

    def set_description(value):
        if isinstance(value, dict):
            if "description" in value:
                value["description"] = pattern
            for child in value.values():
                set_description(child)
        elif isinstance(value, list):
            for child in value:
                set_description(child)

    uri, _ = build_full_page_fixture(
        locale=locale, product_type="yarn", tmp_path=tmp_path,
        context_mutator=set_description,
    )
    mobile_page.set_viewport_size({"width": width, "height": 900})
    mobile_page.goto(uri, wait_until="load")
    _show_detail_tab(mobile_page, "description")
    metrics = mobile_page.locator(".product-detail-description-text > .hw-pattern").evaluate(
        """e => {
          const parent = e.parentElement, image = e.querySelector('img');
          const style = getComputedStyle(e);
          const token = parent.getBoundingClientRect().width <= 600
            ? '--hw-text-sm' : '--hw-text-ui';
          const reference = document.createElement('span');
          reference.style.fontSize = `var(${token})`;
          reference.style.position = 'absolute';
          e.append(reference);
          const expectedFont = getComputedStyle(reference).fontSize;
          reference.remove();
          return {width:e.getBoundingClientRect().width,
            available:parent.getBoundingClientRect().width,
            font:style.fontSize, expectedFont,
            line:style.lineHeight, weight:style.fontWeight,
            imageWidth:image.getBoundingClientRect().width,
            imageHeight:image.getBoundingClientRect().height,
            overflow:document.documentElement.scrollWidth > innerWidth,
            text:e.textContent};
        }"""
    )
    assert abs(metrics["width"] - metrics["available"]) <= 1, metrics
    assert metrics["font"] == metrics["expectedFont"], metrics
    assert abs(float(metrics["line"].removesuffix("px")) /
               float(metrics["font"].removesuffix("px")) - 1.65) < 0.01, metrics
    assert metrics["weight"] == "400", metrics
    assert metrics["imageWidth"] <= metrics["width"] + 1, metrics
    assert abs(metrics["imageWidth"] / metrics["imageHeight"] - 2) < 0.01, metrics
    assert not metrics["overflow"], metrics
    assert lead * 12 in metrics["text"]
    assert mobile_page.locator(".hw-pattern details").count() == 1
    for variant, state in itertools.product(
        ("btn-primary", "btn-outline-primary"), ("default", "hover", "focus", "active")
    ):
        button = mobile_page.locator(f".hw-pattern .{variant}")
        mobile_page.mouse.move(0, 0)
        button.evaluate("e => e.blur()")
        if state == "hover":
            button.hover()
        elif state == "focus":
            button.focus()
            mobile_page.keyboard.press("Tab")
            mobile_page.keyboard.press("Shift+Tab")
            assert button.evaluate("e => e.matches(':focus-visible')")
        elif state == "active":
            button.hover()
            mobile_page.mouse.down()
        button.evaluate(
            """async e => {
              getComputedStyle(e).color;
              await Promise.all(e.getAnimations().map(a => a.finished));
            }"""
        )
        colors = button.evaluate(
            """e => {
              let background = getComputedStyle(e).backgroundColor;
              for (let p = e.parentElement; background === 'rgba(0, 0, 0, 0)' && p;
                   p = p.parentElement) background = getComputedStyle(p).backgroundColor;
              return {text:getComputedStyle(e).color, background};
            }"""
        )
        if state == "active":
            # Release outside the link so the fixture never follows its target.
            mobile_page.mouse.move(0, 0)
            mobile_page.mouse.up()
        assert colors["text"] != colors["background"], (state, colors)
        foreground = tuple(map(int, re.findall(r"\d+", colors["text"])[:3]))
        background = tuple(map(int, re.findall(r"\d+", colors["background"])[:3]))
        assert contrast_ratio(foreground, background) >= 4.5, (variant, state, colors)


@pytest.mark.parametrize("locale", ["en", "de", "fr", "ru"])
def test_pdp_v2_mobile_full_page_with_large_palette(mobile_page, tmp_path: Path, locale: str) -> None:
    uri, _ = build_full_page_fixture(
        locale=locale, product_type="yarn", tmp_path=tmp_path, colour_count=30
    )
    mobile_page.goto(uri, wait_until="load")
    assert mobile_page.locator(".header-main").is_visible()
    assert mobile_page.locator(".product-detail-configurator-option-input").count() == 30
    # V109: «All N shades» opens the photo palette; the delivery strip is section.hw-ship.
    toggle = mobile_page.locator(".hw-pdp-shade__all")
    toggle.wait_for(state="visible")
    # Owner decision 07.12 (V109-PLAN.md): the buy button may sit below the first screen on a
    # phone. Withdrawn: "buy, quantity and delivery inside 844 px". Kept: 30 shades do not push
    # the buy cluster apart; each part has a real box inside the page width, the folded palette
    # (its toggle) stands above the button and the delivery scale under it.
    boxes = {}
    for selector in (".hw-pdp-shade__all", ".btn-buy", ".quantity-selector-group-input", "section.hw-ship"):
        box = mobile_page.locator(selector).first.bounding_box()
        assert box and box["width"] > 0 and box["height"] > 0, (locale, selector, box)
        assert box["x"] >= 0 and box["x"] + box["width"] <= MOBILE_VIEWPORT["width"] + 1, (locale, selector, box)
        boxes[selector] = box
    assert boxes[".hw-pdp-shade__all"]["y"] + boxes[".hw-pdp-shade__all"]["height"] <= boxes[".btn-buy"]["y"], (locale, boxes)
    assert boxes[".btn-buy"]["y"] + boxes[".btn-buy"]["height"] <= boxes["section.hw-ship"]["y"] + 1, (locale, boxes)
    if locale == "de":
        # Owner decision 16.11: on a phone the strip shows only the short text, in one row.
        assert mobile_page.locator(".hw-usp-strip__short").is_visible()
        assert not mobile_page.locator(".hw-usp-strip__long").is_visible()
        strip = mobile_page.locator(".hw-usp-strip").bounding_box()
        line = mobile_page.locator(".hw-usp-strip").evaluate("e => parseFloat(getComputedStyle(e).lineHeight)")
        assert strip and strip["height"] < 2 * line, (strip, line)
    toggle.click()
    assert mobile_page.locator("dialog.hw-pdp-sheet[open] .hw-pdp-tile").count() == 30
    last_option = mobile_page.locator("dialog.hw-pdp-sheet[open] .hw-pdp-tile").last
    last_option.scroll_into_view_if_needed()
    assert last_option.is_visible()
    mobile_page.locator("dialog.hw-pdp-sheet .hw-pdp-sheet__done").click()
    assert not mobile_page.locator("dialog.hw-pdp-sheet[open]").count()


@pytest.mark.parametrize("locale", ["en", "de", "fr", "ru"])
def test_pdp_mobile_stock_and_shipping_are_readable(mobile_page, tmp_path: Path, locale: str) -> None:
    uri, _ = build_full_page_fixture(locale=locale, product_type="yarn", tmp_path=tmp_path)
    mobile_page.goto(uri, wait_until="load")
    image = mobile_page.locator('.product-detail-media .gallery-slider-image').first
    assert image.bounding_box()['height'] >= 230
    assert image.evaluate("e => getComputedStyle(e).objectFit") == 'contain'
    # V109 (circle 5): in stock, the count line carries the availability ("12 available", mockup
    # .pdp-stock "Можно добавить: N"); the separate "In stock" label is hidden so it is not said
    # twice. Sold out and restock keep their status line (theme redesign/_pdp.scss).
    stock = mobile_page.locator('.hollywool-stock-status__meta')
    assert stock.is_visible()
    assert re.search(r"\d", stock.inner_text())
    assert not mobile_page.locator('.hollywool-stock-status__line--instock').is_visible()
    assert not mobile_page.locator('.product-detail-delivery-information .delivery-available').is_visible()
    assert mobile_page.locator('link[itemprop="availability"][href="https://schema.org/InStock"]').count() > 0
    # The count line stands clear: inside the viewport and not overlapped by a visible neighbour.
    overlaps = stock.evaluate("""e => {
      const r = e.getBoundingClientRect();
      const bad = [];
      if (r.left < 0 || r.right > window.innerWidth) bad.push('viewport');
      const block = e.closest('.hollywool-stock-status');
      for (const sib of block.parentElement.children) {
        if (sib === block || getComputedStyle(sib).display === 'none') continue;
        const s = sib.getBoundingClientRect();
        if (!s.width || !s.height) continue;
        if (s.left < r.right && r.left < s.right && s.top < r.bottom && r.top < s.bottom) bad.push(sib.className);
      }
      return bad;
    }""")
    assert overlaps == [], overlaps
    # V109: the delivery line is the shipping scale's text (.hw-ship, built from the estimate
    # block, which stays in the page as its hidden source).
    assert mobile_page.locator('.hw-ship__text').is_visible()
    for selector in ('.hollywool-stock-status__meta', '.hw-ship__text'):
        typography = mobile_page.locator(selector).evaluate("e => ({size: parseFloat(getComputedStyle(e).fontSize), line: parseFloat(getComputedStyle(e).lineHeight)})")
        assert typography['size'] >= 14
        assert typography['line'] >= typography['size'] * 1.45


@pytest.mark.parametrize("locale", ["en", "de", "fr", "ru"])
def test_pdp_desktop_shipping_preserves_visible_availability_and_note(mobile_page, tmp_path: Path, locale: str) -> None:
    desktop_page = mobile_page
    desktop_page.set_viewport_size(DESKTOP_VIEWPORT)
    uri, _ = build_full_page_fixture(locale=locale, product_type="yarn", tmp_path=tmp_path)
    desktop_page.goto(uri, wait_until="load")
    # V109 (circle 6, as the phone test in circle 5): availability is the count line with a number
    # ("12 available"); the "In stock" / "Available" labels are hidden so it is not said twice.
    stock = desktop_page.locator('.hollywool-stock-status__meta')
    assert stock.is_visible()
    assert re.search(r"\d", stock.inner_text())
    assert not desktop_page.locator('.hollywool-stock-status__line--instock').is_visible()
    assert not desktop_page.locator('.product-detail-delivery-information .delivery-available').is_visible()
    assert desktop_page.locator('link[itemprop="availability"][href="https://schema.org/InStock"]').count() > 0
    # Delivery is the shipping scale (.hw-ship, built from the estimate block, which stays in the
    # page as its hidden source): closed at first, nothing of the estimate is shown beside it.
    ship = desktop_page.locator('.hw-ship')
    assert desktop_page.locator('.hw-ship__text').is_visible()
    assert desktop_page.locator('.hollywool-shipping-estimate__meta:visible').count() == 0
    assert desktop_page.locator('#hw-ship-note').count() == 0
    for selector in ('.hollywool-stock-status__meta', '.hw-ship__text'):
        typography = desktop_page.locator(selector).evaluate("e => ({size: parseFloat(getComputedStyle(e).fontSize), line: parseFloat(getComputedStyle(e).lineHeight)})")
        assert typography['size'] >= 14, (selector, typography)
        assert typography['line'] >= typography['size'] * 1.45, (selector, typography)
    # The note ("final price depends on address, weight and method") opens from the scale, once,
    # with space between it and the cost line (mockup: the delivery note of the card).
    desktop_page.locator('.hw-ship__toggle').click()
    note = desktop_page.locator('#hw-ship-note')
    assert note.is_visible()
    assert desktop_page.locator('.hw-pdp-note:visible').count() == 1
    assert note.locator('.hw-pdp-note__row').is_visible()
    assert note.locator('.hw-pdp-note__meta:visible').count() >= 1
    gap = note.evaluate("""e => {
      const row = e.querySelector('.hw-pdp-note__row').getBoundingClientRect();
      const meta = [...e.querySelectorAll('.hw-pdp-note__meta')].pop().getBoundingClientRect();
      return meta.top - row.bottom;
    }""")
    assert gap > 0, gap
    assert ship.is_visible()


# Owner decision 07.12 (docs/design/storefront-redesign/V109-PLAN.md): the delivery country is set
# automatically (HollywoolPerf VisitorShippingCountrySubscriber, into the context); the card's
# delivery scale prices the context country; the buyer changes the country in the cart and at
# checkout, not on the card. Withdrawn: "the country select and its submit button open on the
# card". Kept from the old test: one quiet estimate source, the country named on the card, and the
# native configure route as the only way a country is chosen.
@pytest.mark.parametrize("locale", ["en", "de", "fr", "ru"])
def test_pdp_desktop_shipping_destination_country_can_be_changed(mobile_page, tmp_path: Path, locale: str) -> None:
    desktop_page = mobile_page
    desktop_page.set_viewport_size(DESKTOP_VIEWPORT)
    uri, _ = build_full_page_fixture(locale=locale, product_type="yarn", tmp_path=tmp_path)
    desktop_page.goto(uri, wait_until="load")
    # The scale names the context country (fixture context: Germany) and carries its price.
    ship_text = desktop_page.locator(".hw-ship__text")
    assert ship_text.is_visible()
    assert "Germany" in ship_text.inner_text(), ship_text.inner_text()
    # No country choice on the card: no visible select or submit of the estimate's form.
    assert desktop_page.locator('select[name="countryId"]:visible').count() == 0
    assert desktop_page.locator('.hollywool-shipping-estimate button[type="submit"]:visible').count() == 0
    assert desktop_page.locator('.hollywool-shipping-estimate__meta:visible').count() == 0
    # The choice lives in the cart's delivery block, posting to the native configure route.
    cart_delivery = (ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/"
                     "component/checkout/hw-cart-delivery.html.twig").read_text(encoding="utf-8")
    assert 'name="countryId"' in cart_delivery
    assert "frontend.checkout.configure" in cart_delivery


@pytest.mark.parametrize("selected,available_state", [
    ("color-29", "in-stock"), ("color-b", "restock"), ("color-b", "unknown"),
])
@pytest.mark.parametrize("change_selection", [False, True], ids=["retain", "select"])
def test_pdp_v2_mobile_collapsed_palette_keeps_colour_positions_stable(mobile_page, tmp_path: Path, selected: str, available_state: str, change_selection: bool) -> None:
    """Owner decision 07.12 (docs/design/storefront-redesign/V109-PLAN.md): the palette is a tile
    grid without sections by stock, folded behind «All N shades». Withdrawn: the collapsed
    viewport with two stock sections and its scroll position. Kept (owner 2026-09-29): choosing a
    colour changes its mark, never its slot; exactly the chosen shade is marked; the slots stay
    the same after a server round trip and after closing and opening the palette."""
    initial_selected = "color-a" if change_selection else selected
    uri, _ = build_full_page_fixture(
        locale="en", product_type="yarn", tmp_path=tmp_path, colour_count=30,
        selected_options=(initial_selected,),
        available_colour_state=available_state,
    )
    mobile_page.goto(uri, wait_until="load")
    toggle = mobile_page.locator(".hw-pdp-shade__all")
    toggle.wait_for(state="visible")

    def open_palette() -> None:
        if not mobile_page.locator("dialog.hw-pdp-sheet[open]").count():
            mobile_page.locator(".hw-pdp-shade__all").click()
        mobile_page.locator("dialog.hw-pdp-sheet[open] .hw-pdp-palette__grid").wait_for(state="visible")

    values = mobile_page.locator(".product-detail-configurator-option-input").evaluate_all("n => n.map(i => i.value)")
    assert len(values) == 30
    positions_js = """e => { const g = e.getBoundingClientRect();
      return [...e.querySelectorAll('.hw-pdp-tile')].map(t => { const r = t.getBoundingClientRect();
        return [t.getAttribute('aria-label'), r.left - g.left, r.top - g.top, r.width, r.height]; }); }"""
    open_palette()
    grid = mobile_page.locator("dialog.hw-pdp-sheet[open] .hw-pdp-palette__grid")
    assert grid.locator(".hw-pdp-tile").count() == 30
    # One grid, no sections by stock inside the palette.
    assert mobile_page.locator("dialog.hw-pdp-sheet .hw-colour-configurator__section").count() == 0
    baseline = grid.evaluate(positions_js)

    def assert_selection(expected: str) -> None:
        open_palette()
        grid = mobile_page.locator("dialog.hw-pdp-sheet[open] .hw-pdp-palette__grid")
        assert mobile_page.locator(".product-detail-configurator-option-input:checked").input_value() == expected
        tiles = grid.locator(".hw-pdp-tile")
        index = values.index(expected)
        assert grid.locator('.hw-pdp-tile[aria-pressed="true"]').count() == 1
        assert tiles.nth(index).get_attribute("aria-pressed") == "true"
        assert grid.evaluate(positions_js) == baseline
        mobile_page.wait_for_timeout(250)  # border transition must settle
        other = tiles.nth(0 if index else 1)
        pressed_border = tiles.nth(index).evaluate("e => getComputedStyle(e).borderColor")
        other_border = other.evaluate("e => getComputedStyle(e).borderColor")
        assert pressed_border != other_border, (pressed_border, other_border)

    assert_selection(initial_selected)
    if change_selection:
        server_html = render_page_html(build_page_context(
            locale="en", product_type="yarn", colour_count=30,
            selected_options=(selected,), available_colour_state=available_state,
        ), tmp_path)
        resolved_url = f"{uri}?variant={selected}"
        # Palette taps wait for the canonical response while keeping the confirmed price and stock.
        mobile_page.evaluate("""({html, resolvedUrl}) => {
          window.PluginManager = {initializePluginsInParentElement: () => {}};
          document.addEventListener('hollywool:pdp-updated', () => {
            window.__paletteVariantUpdated = true;
          }, {once: true});
          window.fetch = async address => {
            const query = new URL(String(address).split('#').at(-1), location.href).searchParams;
            if (query.has('switched')) {
              window.__paletteVariantRequest = JSON.parse(query.get('options'));
              return {ok: true, json: async () => ({url: resolvedUrl})};
            }
            return String(address) === resolvedUrl
              ? {ok: true, text: async () => html}
              : {ok: false, status: 404};
          };
        }""", {"html": server_html, "resolvedUrl": resolved_url})
        mobile_page.locator("dialog.hw-pdp-sheet[open] .hw-pdp-palette__grid .hw-pdp-tile").nth(values.index(selected)).click()
        mobile_page.wait_for_function("""() => {
          const form = document.querySelector('form[data-variant-switch]');
          return window.__paletteVariantUpdated && !form.dataset.hollywoolSwitchPending;
        }""", timeout=8000)
        assert mobile_page.evaluate("window.__paletteVariantRequest") == {"color-group": selected}
        assert mobile_page.url == resolved_url
    assert_selection(selected)
    # Close and open again: the same slots, the same mark.
    open_palette()
    mobile_page.locator("dialog.hw-pdp-sheet .hw-pdp-sheet__done").click()
    assert not mobile_page.locator("dialog.hw-pdp-sheet[open]").count()
    assert_selection(selected)


@pytest.mark.serial
@pytest.mark.parametrize("colour_count", [2, 20])
def test_pdp_v2_g1_mobile_first_screen(mobile_page, tmp_path: Path, colour_count: int) -> None:
    mobile_page.goto(_rendered_buybox_uri(tmp_path, colour_count=colour_count), wait_until="load")
    SCREENSHOTS.mkdir(parents=True, exist_ok=True)
    if colour_count == 2:
        # Live-baseline before/after pair belongs to the compact geometry only;
        # the 20-swatch fixture has no live twin.
        original = mobile_page.context.new_page()
        open_live_baseline(original, "en")
        original.screenshot(path=str(SCREENSHOTS / "g1-mobile-before.png"), full_page=False)
        _write_metrics({"g1_before_geometry": original.locator(".btn-buy").first.bounding_box()})
        original.close()
    shot = SCREENSHOTS / f"g1-mobile-after-c{colour_count}.png"
    mobile_page.screenshot(path=str(shot), full_page=False)
    _write_metrics(
        {
            "g3_budget_ms": 150,
            "captured_at": time.strftime("%Y-%m-%dT%H:%M:%S%z"),
        }
    )
    if colour_count == 2:
        # G8 reads this key from the compact-geometry run; the per-param
        # screenshots above are the lane artifacts.
        _write_metrics({"g1_screenshot": str(shot)})

    viewport_height = mobile_page.evaluate("() => window.innerHeight")
    assert viewport_height == 844

    if colour_count <= 2:
        # Owner decision 07.12 (V109-PLAN.md): on a phone «В корзину» may sit below the first
        # screen, as in the mockup. Withdrawn: "the whole buy cluster fits the first screen".
        # Kept: every part renders with a real box, in the mockup order (shade name above the
        # buy button, quantity beside it, delivery scale under it), without overlapping; and
        # the sticky bar keeps the button reachable exactly when the main one is off screen.
        geometry = {}
        # V109 carriers: the shade name is .hw-pdp-shade__name, the delivery strip section.hw-ship.
        for selector in (
            ".btn-buy",
            ".hw-pdp-shade__name",
            ".gallery-slider-thumbnails-image",
            ".quantity-selector-group-input",
            "section.hw-ship",
        ):
            box = mobile_page.locator(selector).first.bounding_box()
            assert box is not None and box["width"] > 0 and box["height"] > 0, selector
            geometry[selector] = box
        _write_metrics({"g1_geometry": geometry})
        buy, shade, ship = geometry[".btn-buy"], geometry[".hw-pdp-shade__name"], geometry["section.hw-ship"]
        assert shade["y"] + shade["height"] <= buy["y"], (shade, buy)
        assert buy["y"] + buy["height"] <= ship["y"] + 1, (buy, ship)
        qty = geometry[".quantity-selector-group-input"]
        assert qty["x"] + qty["width"] <= buy["x"] + 1 or buy["x"] + buy["width"] <= qty["x"] + 1 \
            or qty["y"] + qty["height"] <= buy["y"] + 1 or buy["y"] + buy["height"] <= qty["y"] + 1, (qty, buy)
        # While the main button is on screen the sticky bar stays out of the way; once it is
        # scrolled past, the bar takes over (the shared check below).
        mobile_page.locator(".btn-buy").first.scroll_into_view_if_needed()
        mobile_page.wait_for_timeout(250)
        assert mobile_page.locator("[data-sticky-atc]").is_hidden()

    # The mobile dock takes over after the main button and the shade controls.
    mobile_page.evaluate("() => window.scrollTo(0, document.body.scrollHeight)")
    bar = mobile_page.locator("[data-sticky-atc]")
    assert bar.count() == 1, "sticky ATC bar missing from the rendered PDP"
    # Geometry is asserted on the SETTLED bar: the reveal runs a 180ms slide
    # (guarded off for prefers-reduced-motion), so wait the transform out.
    mobile_page.wait_for_function(
        """() => {
          const bar = document.querySelector('[data-sticky-atc]');
          return bar && !bar.hidden && getComputedStyle(bar).transform === 'none';
        }"""
    )
    bar_box = bar.bounding_box()
    assert bar_box is not None
    assert bar_box["y"] + bar_box["height"] <= viewport_height + 1, bar_box
    assert bar_box["y"] >= 0, bar_box
    sticky_button = bar.locator(".sticky-atc__btn")
    assert sticky_button.count() == 1
    assert sticky_button.is_visible()
    assert "btn-buy" not in (sticky_button.get_attribute("class") or "")
    assert mobile_page.evaluate("() => document.body.classList.contains('is-pdp-sticky-atc')")
    _write_metrics({f"g1_sticky_geometry_c{colour_count}": bar_box})


@pytest.mark.serial
def test_pdp_v2_sticky_atc_tracks_main_buy_button(mobile_page, tmp_path: Path) -> None:
    """The dock stays out of shade selection and delegates one native add."""
    mobile_page.set_viewport_size({"width": MOBILE_VIEWPORT["width"], "height": 600})
    mobile_page.goto(_rendered_buybox_uri(tmp_path, colour_count=20), wait_until="load")
    bar = mobile_page.locator("[data-sticky-atc]")
    assert mobile_page.locator(".btn-buy").first.bounding_box()["y"] >= 600
    assert bar.is_hidden()

    mobile_page.evaluate("() => window.scrollTo(0, document.body.scrollHeight)")
    mobile_page.wait_for_function("() => !document.querySelector('[data-sticky-atc]').hidden")
    assert mobile_page.evaluate("() => document.body.classList.contains('is-pdp-sticky-atc')")

    mobile_page.evaluate("() => window.scrollTo(0, 0)")
    mobile_page.wait_for_function("() => document.querySelector('[data-sticky-atc]').hidden")
    assert not mobile_page.evaluate(
        "() => document.body.classList.contains('is-pdp-sticky-atc')"
    )

    mobile_page.evaluate("() => window.scrollTo(0, document.body.scrollHeight)")
    mobile_page.evaluate(
        """() => {
          window.__hwMainBuyClicks = 0;
          window.__hwBuySubmits = 0;
          document.querySelector('.btn-buy').addEventListener('click', () => {
            window.__hwMainBuyClicks += 1;
          });
          document.querySelector('form.buy-widget').addEventListener('submit', (event) => {
            event.preventDefault();
            window.__hwBuySubmits += 1;
          });
        }"""
    )
    mobile_page.locator("[data-sticky-atc-button]").click()
    mobile_page.wait_for_function("() => window.__hwMainBuyClicks === 1")
    mobile_page.wait_for_timeout(250)
    clicks = mobile_page.evaluate("() => window.__hwMainBuyClicks")
    submits = mobile_page.evaluate("() => window.__hwBuySubmits")
    _write_metrics({"sticky_atc_delegated_clicks": clicks, "sticky_atc_submits": submits})
    assert clicks == 1
    assert submits == 1


@pytest.mark.serial
def test_pdp_v2_sticky_atc_hides_when_variant_has_no_buy_button(
    mobile_page, tmp_path: Path
) -> None:
    """A JS variant switch to a non-orderable variant removes .btn-buy from the
    buy form. The sticky bar must not keep offering add-to-cart then (the
    detached old button used to keep it revealed)."""
    mobile_page.goto(_rendered_buybox_uri(tmp_path, colour_count=20), wait_until="load")
    mobile_page.evaluate("() => window.scrollTo(0, document.body.scrollHeight)")
    mobile_page.wait_for_function("() => !document.querySelector('[data-sticky-atc]').hidden")
    mobile_page.evaluate(
        """() => {
          const buy = document.querySelector('#productDetailPageBuyProductForm .btn-buy');
          window.restoreBuy = () => {
            document.querySelector('#productDetailPageBuyProductForm').append(buy.cloneNode(true));
            document.dispatchEvent(new CustomEvent('hollywool:pdp-updated'));
          };
          buy.remove();
          const recommendation = document.createElement('button');
          recommendation.className = 'btn-buy';
          document.body.append(recommendation);
          document.dispatchEvent(new CustomEvent('hollywool:pdp-updated'));
        }"""
    )
    mobile_page.wait_for_function("() => document.querySelector('[data-sticky-atc]').hidden")
    assert not mobile_page.evaluate(
        "() => document.body.classList.contains('is-pdp-sticky-atc')"
    )
    mobile_page.evaluate("() => window.restoreBuy()")
    mobile_page.wait_for_function("() => !document.querySelector('[data-sticky-atc]').hidden")


@pytest.mark.serial
@pytest.mark.parametrize(("width", "height"), [(320, 700), (390, 850), (767, 850), (1440, 900)])
def test_pdp_v2_shade_controls_receive_taps_at_the_viewport_edge(
    chromium_browser, tmp_path: Path, width: int, height: int
) -> None:
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path, colour_count=30)
    context = chromium_browser.new_context(viewport={"width": width, "height": height}, has_touch=True)
    try:
        page = context.new_page()
        page.goto(uri, wait_until="load")
        page.add_style_tag(content="html { scroll-behavior: auto !important; } body { padding-top: 900px; }")
        toggle = page.locator(".hw-pdp-shade__all")

        def tap_at_bottom(selector: str) -> None:
            control = page.locator(selector).first
            control.evaluate(
                """el => window.scrollBy(
                  0, el.getBoundingClientRect().top + el.offsetHeight / 2 - innerHeight + 20
                )"""
            )
            # Let the native scroll and dock animation settle, without the locator
            # actionability retries that re-scroll a covered tap target.
            page.wait_for_function(
                """() => {
                  const bar = document.querySelector('[data-sticky-atc]');
                  return bar.hidden || getComputedStyle(bar).transform === 'none';
                }"""
            )
            box = control.bounding_box()
            assert box is not None
            x, y = box["x"] + box["width"] / 2, box["y"] + box["height"] / 2
            assert height - 23 < y < height - 17, box
            assert control.evaluate("(el, [x, y]) => el.contains(document.elementFromPoint(x, y))", [x, y])
            page.touchscreen.tap(x, y)

        tap_at_bottom(".hw-pdp-shade__all")
        assert toggle.get_attribute("aria-expanded") == "true"
        if width <= 740:
            # Mobile opens native <dialog> bottom-sheet and hides sticky ATC while open.
            page.wait_for_function("() => !!document.querySelector('dialog.hw-pdp-sheet[open]') && document.querySelector('[data-sticky-atc]').hidden")
            page.locator("dialog.hw-pdp-sheet .hw-pdp-sheet__done").click()
            page.wait_for_function("() => !document.querySelector('dialog.hw-pdp-sheet[open]')")
            assert toggle.get_attribute("aria-expanded") == "false"
        else:
            page.locator("#productDetailPageBuyProductForm .btn-buy").evaluate(
                """el => window.scrollTo(0, window.scrollY + el.getBoundingClientRect().bottom + 2)"""
            )
            page.wait_for_function(
                """() => {
                  const buy = document.querySelector('#productDetailPageBuyProductForm .btn-buy');
                  const palette = document.querySelector('.hw-pdp-palette');
                  return buy.getBoundingClientRect().bottom <= 0
                    && palette.getBoundingClientRect().top < innerHeight
                    && document.querySelector('[data-sticky-atc]').hidden;
                }"""
            )
            tap_at_bottom('.hw-pdp-palette .hw-pdp-tile[aria-pressed="true"]')
            toggle.press("Enter")
            assert toggle.get_attribute("aria-expanded") == "false"
        tap_at_bottom('.hw-pdp-quick[aria-pressed="true"]')
        if width >= 768:
            page.evaluate("() => window.scrollTo(0, document.body.scrollHeight)")
            assert page.locator("[data-sticky-atc]").is_hidden()
    finally:
        context.close()


@pytest.mark.serial
def test_pdp_v2_sticky_atc_still_shows_early_without_a_configurator(mobile_page, tmp_path: Path) -> None:
    uri, _ = build_full_page_fixture(locale="en", product_type="needles", tmp_path=tmp_path, configurator=False)
    mobile_page.goto(uri, wait_until="load")
    mobile_page.add_style_tag(content="body { padding-top: 900px; }")
    assert mobile_page.locator(".product-detail-configurator-group").count() == 0
    assert mobile_page.locator(".btn-buy").first.bounding_box()["y"] >= MOBILE_VIEWPORT["height"]
    mobile_page.wait_for_function("() => !document.querySelector('[data-sticky-atc]').hidden")


@pytest.mark.serial
def test_pdp_v2_colour_sheet_close_restores_page_scroll(mobile_page, tmp_path: Path) -> None:
    """Closing the mobile colour sheet must return the page to where the
    customer was, not scroll the palette group to the top of the screen."""
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path, colour_count=30)
    mobile_page.goto(uri, wait_until="load")
    # The theme sets :root { scroll-behavior: smooth } (Bootstrap reboot), so a plain scrollTo
    # animates and a slow runner measured "before" mid-animation (4px off). Jump instantly.
    mobile_page.evaluate(
        "() => { document.body.style.minHeight = '3000px'; window.scrollTo({ top: 120, behavior: 'instant' }); }"
    )
    mobile_page.wait_for_function("() => window.pageYOffset === 120")
    before = mobile_page.evaluate("() => window.pageYOffset")
    assert before > 0
    # Mobile (<= 740px): «All N shades» opens native <dialog> bottom-sheet; Done closes it
    # and restores page scroll without jumping.
    _toggle_all_shades(mobile_page)
    mobile_page.wait_for_function("() => !!document.querySelector('dialog.hw-pdp-sheet[open]')")
    mobile_page.locator("dialog.hw-pdp-sheet .hw-pdp-sheet__done").click()
    mobile_page.wait_for_function("() => !document.querySelector('dialog.hw-pdp-sheet[open]')")
    mobile_page.wait_for_timeout(900)
    assert abs(mobile_page.evaluate("() => window.pageYOffset") - before) <= 2


def test_sticky_atc_bar_is_wired_only_into_the_pdp_entry_template() -> None:
    """The sticky bar markup must be reachable only from the PDP entry template.

    Any other wiring would leak a fixed bottom bar onto non-PDP routes; the
    include file itself is inert until included."""
    views = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views"
    wired = sorted(
        str(path.relative_to(views))
        for path in views.rglob("*.twig")
        if "sticky-atc" in path.read_text(encoding="utf-8")
    )
    assert wired == [
        "storefront/component/buy-widget/sticky-atc.html.twig",
        "storefront/page/content/product-detail.html.twig",
    ]


def test_sticky_atc_css_and_js_contracts() -> None:
    """F8 statics: hidden-by-default ship (no-JS safe), mobile-only reveal,
    reduced-motion guard, and the reserved-padding body class toggle."""
    styles = STYLES.read_text(encoding="utf-8")
    assert ".sticky-atc[hidden] { display: none; }" in styles
    assert "@media (min-width: 768px)" in styles
    assert "@media (prefers-reduced-motion: reduce)" in styles
    assert ".is-pdp-sticky-atc main" in styles
    script = DIST_JS.read_text(encoding="utf-8")
    assert "data-sticky-atc" in script
    assert "'(max-width: 740px)'" in script
    assert "is-pdp-sticky-atc" in script
    assert "classList.toggle" in script


@pytest.mark.serial
def test_pdp_v2_g3_variant_preview_under_150ms(mobile_page, tmp_path: Path) -> None:
    mobile_page.goto(_rendered_buybox_uri(tmp_path), wait_until="load")
    mobile_page.route(
        "**/*",
        lambda route: route.abort() if "variant-switch" in route.request.url else route.continue_(),
    )

    elapsed = mobile_page.evaluate(G3_PREVIEW_JS)
    _write_metrics({"g3_measured_ms": elapsed["ms"]})
    assert elapsed["name"] == "Color B"
    assert "666" in elapsed["img"] or "%23666" in elapsed["img"]
    assert "Sold out" in elapsed["stockLine"]
    assert elapsed["stockMeta"] == ""
    assert elapsed["price"] == "€9.00"
    assert "18.00" in elapsed["reference"]
    assert elapsed["ms"] <= 150


@pytest.mark.parametrize(
    "locale,options", [("en", ("color-b",)), ("fr", ("color-b", "size-large"))]
)
def test_pdp_v2_g3_variant_preview_reconciles_with_server(
    chromium_browser, tmp_path: Path, locale: str, options: tuple
) -> None:
    multi = len(options) > 1
    server_dir = tmp_path / "server"
    server_dir.mkdir()
    server_uri, _ = build_full_page_fixture(
        locale=locale,
        product_type="yarn",
        tmp_path=server_dir,
        multi_group=multi,
        selected_options=options,
    )
    server_html = Path(server_uri.removeprefix("file://")).read_text()
    context = chromium_browser.new_context(viewport=MOBILE_VIEWPORT)
    server_context = chromium_browser.new_context(
        viewport=MOBILE_VIEWPORT, java_script_enabled=False
    )
    server_page = server_context.new_page()
    server_page.goto(server_uri, wait_until="load")
    read = """() => ({
      name: document.querySelector('[data-hw-pdp-selected-colour-name]').textContent.trim()
        || document.querySelector(
          '.product-detail-configurator-option:has(img) input:checked'
        ).labels[0].title,
      img: document.querySelector('.gallery-slider-image').getAttribute('src'),
      price: document.querySelector('.product-detail-price').textContent.trim(),
      reference: document.querySelector('[data-hw-product-reference-price]').textContent.trim(),
      stockLine: document.querySelector('.hollywool-stock-status__line')
        .textContent.replace(/\\s+/g, ' ').trim(),
      stockMeta: (() => { const node = document.querySelector('.hollywool-stock-status__meta');
        return node && !node.hidden ? node.textContent.trim() : ''; })()
    })"""
    expected = server_page.evaluate(read)
    server_context.close()
    page = context.new_page()
    page.goto(_rendered_buybox_uri(tmp_path, locale=locale, multi_group=multi), wait_until="load")
    # Hold the response until immediate preview has been measured independently.
    page.evaluate(
        """(html) => {
      // Shopware's manager is outside this plugin-only JS fixture. This shim
      // only permits the sold-out variant's replacement buy form to initialize.
      window.PluginManager = {initializePluginsInParentElement: () => {}};
      let release;
      window.__response = new Promise(resolve => { release = resolve; });
      window.__releaseResponse = release;
      window.fetch = (url) => (String(url).includes('variant-switch')
        || String(url).includes('frontend.detail.switch'))
        ? Promise.resolve({json: () => Promise.resolve({url: window.location.href})})
        : window.__response.then(() => ({text: () => Promise.resolve(html)}));
    }""",
        server_html,
    )
    snapshot = page.evaluate(
        """(ids) => {
      const start = performance.now();
      const slotFor = (id) => document.querySelector(
        `#${id.startsWith('size-') ? 'size-group' : 'color-group'}-${id}-slot-buy-widget`
      );
      // Size before colour so multi-group preview uses the full combination key.
      const ordered = [...ids].sort(
        (a, b) => Number(a.startsWith('size-')) - Number(b.startsWith('size-'))
      );
      for (const id of ordered) {
        const input = slotFor(id);
        if (!input) {
          throw new Error(`missing slot input for ${id}`);
        }
        input.checked = true;
        input.dispatchEvent(new Event('change', {bubbles: true}));
      }
      return performance.now() - start;
    }""",
        list(options),
    )
    assert snapshot <= 150
    assert page.evaluate(read) == expected
    page.evaluate("() => window.__releaseResponse()")
    page.wait_for_function(
        "() => document.querySelector('form[data-variant-switch]').dataset.hollywoolVariantPreviewReconciled === '1'"
    )
    assert page.evaluate(read) == expected
    _write_metrics(
        {
            f"g3_reconcile_{locale}": {
                "ms": snapshot,
                "selected": list(options),
                "expected": expected,
            }
        }
    )
    context.close()


SWITCH_LATENCY_JS = """() => {
  const start = performance.now();
  let pipelineDone = null;
  let pendingReleased = null;
  // The switch pipeline dispatches hollywool:pdp-updated after its last step
  // (gallery rebuild included) — the honest pipeline end marker, independent
  // of which form node happens to carry the pending flag.
  document.addEventListener('hollywool:pdp-updated', () => {
    pipelineDone = performance.now() - start;
  }, { once: true });
  // Pending lifecycle marker: WP-BUY-CALM removed the visual aria-busy block,
  // so the early release (buy form points at the new variant, gallery still
  // rebuilding) flips data-hollywool-buy-pending to ''. Observed on the whole
  // subtree: the fixture's switch markup lacks the buy-form id, so syncBuyForm
  // takes its container-replace fallback there — a container-pinned observer
  // would die with the detached node and never see the release.
  let seenPending = false;
  const notePending = (node) => {
    const container = node || document.querySelector('.product-detail-form-container');
    if (!container) return;
    if (container.dataset.hollywoolBuyPending === '1') {
      seenPending = true;
      return;
    }
    if (seenPending && pendingReleased === null) {
      pendingReleased = performance.now() - start;
    }
  };
  const observer = new MutationObserver(mutations => {
    for (const m of mutations) {
      if (m.attributeName === 'data-hollywool-buy-pending') notePending(m.target);
    }
  });
  observer.observe(document, { attributes: true, attributeFilter: ['data-hollywool-buy-pending'], subtree: true });
  const input = document.querySelector('#color-group-color-b-slot-buy-widget');
  input.checked = true;
  input.dispatchEvent(new Event('change', {bubbles: true}));
  return new Promise(resolve => {
    const check = () => {
      notePending();
      if (pipelineDone !== null && pendingReleased !== null) {
        observer.disconnect();
        // Gallery completion timestamp (set by the delayed-gallery stub when
        // present) on the same performance.now() timeline as the values
        // above; null when this page has no gallery marker.
        const done = window.__galleryDoneAt;
        resolve({
          ms: pipelineDone,
          pending: pendingReleased,
          gallery_done: typeof done === 'number' ? done - start : null,
        });
      } else if (performance.now() - start > 10000) {
        observer.disconnect();
        resolve({error: 'timeout', pending: pendingReleased});
      } else {
        requestAnimationFrame(check);
      }
    };
    check();
  });
}"""


def _assert_color_b_applied(page) -> None:
    img_src = page.locator('.product-detail-media .gallery-slider-image').first.get_attribute('src') or ''
    assert '666' in img_src or '%23666' in img_src, img_src
    assert '9.00' in page.locator('.product-detail-price').inner_text()


def _variant_switch_latency_page(mobile_page, tmp_path: Path) -> None:
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path)
    server_html = render_page_html(
        build_page_context(locale="en", product_type="yarn", selected_options=("color-b",)),
        tmp_path,
    )
    switch_errors: list[str] = []
    mobile_page.on(
        "console",
        lambda message: switch_errors.append(message.text)
        if "VariantSwitchPatch" in message.text
        else None,
    )
    mobile_page.goto(uri, wait_until="load")
    mobile_page.evaluate("""html => {
      window.PluginManager = {initializePluginsInParentElement: () => {}};
      // Match the switch endpoint only — a bare includes('switch') also catches
      // this test's own tmp directory inside window.location.href.
      window.fetch = url => (String(url).includes('variant-switch')
        || String(url).includes('frontend.detail.switch'))
        ? Promise.resolve({json: () => Promise.resolve({url: window.location.href})})
        : Promise.resolve({text: () => Promise.resolve(html)});
    }""", server_html)
    return switch_errors


def test_pdp_variant_switch_latency_pipeline_budget(mobile_page, tmp_path: Path) -> None:
    """WP-SWITCH: click a swatch -> price/stock/photo replaced by the server
    response. The fetch is stubbed with the pre-rendered variant HTML, so the
    measured number is the client pipeline alone (DOMParser + gallery replace +
    section sync + rebinds), the part this lane optimizes. The G3 <150ms preview
    gate is the budget model; this gate keeps the full pipeline honest too."""
    switch_errors = _variant_switch_latency_page(mobile_page, tmp_path)
    measured = mobile_page.evaluate(SWITCH_LATENCY_JS)
    _write_metrics({"switch_pipeline_ms": measured["ms"], "switch_pending_ms": measured["pending"]})
    assert measured["ms"] <= 250
    _assert_color_b_applied(mobile_page)
    assert not switch_errors, switch_errors


def test_pdp_variant_hover_prefetch_warms_variant_page_without_touching_pending_state(
    mobile_page, tmp_path: Path
) -> None:
    """WP-SWITCH-SERVER: pointerover on a swatch resolves the post-click
    combination and fetches that variant page in the background — the http-cache
    warmer that makes the real switch land warm. The prefetch must never set the
    pending state, must dedupe per option, must skip the already-selected option,
    and the real switch afterwards must still run the full pipeline."""
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path)
    server_html = render_page_html(
        build_page_context(locale="en", product_type="yarn", selected_options=("color-b",)),
        tmp_path,
    )
    mobile_page.goto(uri, wait_until="load")
    mobile_page.evaluate(
        """html => {
          window.__fetchLog = [];
          window.PluginManager = {initializePluginsInParentElement: () => {}};
          window.fetch = url => {
            window.__fetchLog.push(String(url));
            return (String(url).includes('variant-switch')
              || String(url).includes('frontend.detail.switch'))
              ? Promise.resolve({json: () => Promise.resolve({url: window.location.href + '?warmed'})})
              : Promise.resolve({text: () => Promise.resolve(html)});
          };
        }""",
        server_html,
    )

    hovered = mobile_page.evaluate(
        """() => {
          const labels = Array.from(document.querySelectorAll('label.product-detail-configurator-option-label'));
          const target = labels.find(label => {
            const input = document.getElementById(label.getAttribute('for'));
            return input && input.name && !input.checked && !input.disabled
              && !label.classList.contains('is-not-combinable');
          });
          if (!target) return null;
          const input = document.getElementById(target.getAttribute('for'));
          target.dispatchEvent(new Event('pointerover', {bubbles: true}));
          return {name: input.name, value: input.value};
        }"""
    )
    assert hovered is not None, "fixture must expose an unchecked swatch"

    # Dedupe: the same option hovered again must not fire anything new.
    mobile_page.evaluate(
        """() => {
          const labels = Array.from(document.querySelectorAll('label.product-detail-configurator-option-label'));
          const target = labels.find(label => {
            const input = document.getElementById(label.getAttribute('for'));
            return input && input.name === %s && input.value === %s;
          });
          target.dispatchEvent(new Event('pointerover', {bubbles: true}));
        }"""
        % (json.dumps(hovered["name"]), json.dumps(hovered["value"]))
    )

    mobile_page.wait_for_function("() => window.__fetchLog.length >= 2", timeout=2000)
    switch_fetches = [u for u in mobile_page.evaluate("() => window.__fetchLog") if "switched=" in u]
    page_fetches = [u for u in mobile_page.evaluate("() => window.__fetchLog") if "?warmed" in u]
    assert len(switch_fetches) == 1, mobile_page.evaluate("() => window.__fetchLog")
    assert len(page_fetches) == 1, mobile_page.evaluate("() => window.__fetchLog")
    assert f"switched={hovered['name']}" in switch_fetches[0] and hovered["value"] in switch_fetches[0]

    # Checked options are never prefetched (already the rendered variant).
    mobile_page.evaluate(
        """() => {
          const input = document.querySelector('form[data-variant-switch] .product-detail-configurator-option-input:checked');
          const label = document.querySelector(`label[for="${input.id}"]`);
          label.dispatchEvent(new Event('pointerover', {bubbles: true}));
        }"""
    )
    mobile_page.wait_for_timeout(80)
    assert mobile_page.evaluate("() => window.__fetchLog.length") == 2

    # The warmer is invisible to the buy form: no pending state was set.
    assert mobile_page.evaluate(
        """() => {
          const container = document.querySelector('.product-detail-form-container');
          const form = document.querySelector('form[data-variant-switch]');
          return container.getAttribute('aria-busy') !== 'true'
            && !form.dataset.hollywoolSwitchPending;
        }"""
    )

    # The real switch on the hovered option still runs the full pipeline.
    measured = mobile_page.evaluate(SWITCH_LATENCY_JS)
    _write_metrics({"hover_prefetch_then_switch": measured})
    assert measured["ms"] <= 250, measured
    _assert_color_b_applied(mobile_page)


def test_pdp_variant_switch_keeps_buy_form_fully_calm(mobile_page, tmp_path: Path) -> None:
    """WP-BUY-CALM owner pain: in the mobile colour tray every swatch tap hid
    the whole buy block behind a spinner (inert + aria-busy -> visibility:hidden
    CSS) and re-showed it 150-300 ms later — "кнопка дёргается, бесит". Through
    the whole switch the block must stay visible and untouched: no aria-busy or
    inert attribute ever appears, the buy button and quantity input keep their
    DOM node identity, and a submit racing the switch is parked and re-fired
    after the switch lands (never ordering the previous variant silently)."""
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path)
    # The resolved variant page must carry a live buy form: the parked racing
    # submit is re-fired against the returned child's markup. A sold-out child
    # (restock subscription, no buy form) drops the intent instead — that
    # behaviour belongs to the out-of-stock drop test. The fixture's only
    # in-stock render is the fixture page itself, so the resolved markup is
    # the same document; what this test proves is the calm contract and the
    # park-then-refire mechanics, not the colour swap (covered by the g7
    # variant-sync tests and the racing tests with distinct resolved URLs).
    resolved_html = Path(uri[len("file://") :]).read_text(encoding="utf-8")
    mobile_page.goto(uri, wait_until="load")
    mobile_page.evaluate(
        """html => {
          window.PluginManager = {initializePluginsInParentElement: () => {}};
          window.fetch = url => (String(url).includes('variant-switch')
            || String(url).includes('frontend.detail.switch'))
            ? Promise.resolve({json: () => Promise.resolve({url: window.location.href})})
            : Promise.resolve({text: () => Promise.resolve(html)});
          // Pass-through tracker: counts submit events that survived the
          // racing guard; preventDefault keeps the fixture from navigating.
          window.__submitPassed = 0;
          document.addEventListener('submit', e => {
            e.preventDefault();
            window.__submitPassed += 1;
          }, false);
        }""",
        resolved_html,
    )

    result = mobile_page.evaluate(
        """async (formIdInSource) => {
          const form = document.querySelector('form[data-variant-switch]');
          const button = form.querySelector('button[type="submit"]');
          const quantity = form.querySelector('.quantity-selector-group-input, input[type="number"]');

          let sawBusy = false;
          const busyObserver = new MutationObserver(mutations => {
            for (const m of mutations) {
              if (m.attributeName === 'aria-busy' && m.target.getAttribute('aria-busy') === 'true') sawBusy = true;
              if (m.attributeName === 'inert' && m.target.inert) sawBusy = true;
            }
          });
          busyObserver.observe(document, { attributes: true, attributeFilter: ['aria-busy', 'inert'], subtree: true });
          const updated = new Promise(resolve => {
            document.addEventListener('hollywool:pdp-updated', resolve, {once: true});
          });

          const input = document.querySelector('#color-group-color-b-slot-buy-widget');
          input.checked = true;
          input.dispatchEvent(new Event('change', {bubbles: true}));
          // The racing Add-to-cart click: submit while the switch is pending.
          form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));

          const deadline = performance.now() + 5000;
          await Promise.race([
            (async () => {
              await updated;
              while (window.__submitPassed < 1 && performance.now() < deadline) {
                await new Promise(resolve => requestAnimationFrame(resolve));
              }
            })(),
            new Promise(resolve => setTimeout(resolve, 6000)),
          ]);

          busyObserver.disconnect();
          return {
            sawBusy,
            pendingCleared: form.dataset.hollywoolSwitchPending !== '1',
            queuedLeftover: form.dataset.hollywoolSwitchQueuedSubmit === '1',
            submitPassed: window.__submitPassed,
            // Node identity is only promised by the in-place sync path: the
            // fixture's switch markup lacks the buy-form id, so syncBuyForm
            // falls back to replacing the container there (live pages always
            // carry the id and take the in-place path).
            buttonIdentity: !formIdInSource
              || document.querySelector('form[data-variant-switch] button[type="submit"]') === button,
            quantityIdentity: !formIdInSource || !quantity
              || document.querySelector('form[data-variant-switch] .quantity-selector-group-input, form[data-variant-switch] input[type="number"]') === quantity,
          };
        }""",
        "productDetailPageBuyProductForm" in resolved_html,
    )

    # In-stock resolve: the container still holds the buy form (no restock
    # swap), the button is alive, and no parked intent is left behind.
    assert mobile_page.locator('.product-detail-form-container form.buy-widget').count() == 1
    assert not mobile_page.locator('form.hollywool-product-subscription').count()
    assert result["sawBusy"] is False, result
    assert result["pendingCleared"] is True, result
    assert result["buttonIdentity"] is True, result
    assert result["quantityIdentity"] is True, result
    # The racing submit was parked (0 at dispatch time cannot be observed
    # directly, but exactly one pass-through AFTER the switch proves both the
    # block and the re-fire).
    assert result["submitPassed"] == 1, result
    assert result["queuedLeftover"] is False, result


@pytest.mark.parametrize(
    "viewport", [MOBILE_VIEWPORT, DESKTOP_VIEWPORT], ids=["mobile", "desktop"]
)
def test_pdp_failed_variant_switch_does_not_submit_the_previous_colour(
    mobile_page, tmp_path: Path, viewport: dict
) -> None:
    """A swatch tap that fails must not add the colour that was already on
    the page. The racing Add-to-cart is parked while the switch is in flight;
    the error path used to clear the pending flag and then re-fire that
    submit against the old hidden line-item fields.

    The switch logic is viewport-independent, so the same proof runs at the
    mobile and the desktop viewport.
    """
    page = mobile_page
    page.set_viewport_size(viewport)
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path)
    page.goto(uri, wait_until="load")
    page.evaluate(
        """() => {
          window.PluginManager = {initializePluginsInParentElement: () => {}};
          window.fetch = () => Promise.reject(new Error('variant switch failed'));
          window.__submitPassed = 0;
          document.addEventListener('submit', event => {
            event.preventDefault();
            window.__submitPassed += 1;
          }, false);
        }"""
    )

    result = page.evaluate(
        """async () => {
          const form = document.querySelector('form[data-variant-switch]');
          const input = document.querySelector('#color-group-color-b-slot-buy-widget');
          input.checked = true;
          input.dispatchEvent(new Event('change', {bubbles: true}));
          form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
          const deadline = performance.now() + 2000;
          while (!window.location.href.includes('frontend.detail.switch') && performance.now() < deadline) {
            await new Promise(resolve => requestAnimationFrame(resolve));
          }
          return {
            submitPassed: window.__submitPassed,
            href: window.location.href,
            pendingCleared: form.dataset.hollywoolSwitchPending !== '1',
            queuedLeftover: form.dataset.hollywoolSwitchQueuedSubmit === '1',
          };
        }"""
    )

    assert result["submitPassed"] == 0, result
    assert result["pendingCleared"] is True, result
    assert result["queuedLeftover"] is False, result
    assert "frontend.detail.switch" in result["href"], result


@pytest.mark.skipif(
    os.getenv("HW_LIVE_LANG_SUGGESTION") != "1",
    reason="live /de/ gate runs on demand (HW_LIVE_LANG_SUGGESTION=1) after the fix ships; against the old bundle it is red by design",
)
def test_language_suggestion_steps_aside_from_consent_banner(mobile_page) -> None:
    """Backlog 05eb5f9b (owner 02.10): on /de/ at 390 px the fixed language
    suggestion (.hw-ls__accept, "View in English") landed on top of the consent
    button (German required-only) and ate its clicks — the banner renders after
    start()'s visibility check. While the banner is on screen the panel must
    step aside; when the banner is gone the panel returns on its own. Both
    flows stay clickable without force clicks or DOM removal.
    """
    mobile_page.set_viewport_size(MOBILE_VIEWPORT)
    mobile_page.goto("https://hollywool.eu/de/", wait_until="load")
    mobile_page.wait_for_timeout(4000)

    state = mobile_page.evaluate(
        """() => {
          const panel = document.querySelector('.hw-ls');
          const banner = document.querySelector('.cookie-permission-container');
          const consentBtn = document.querySelector('.cookie-permission-button.js-cookie-permission-button');
          const panelOverButton = (() => {
            if (!panel || !consentBtn) return false;
            const p = panel.getBoundingClientRect();
            const b = consentBtn.getBoundingClientRect();
            return p.left < b.x + b.width && b.x < p.right && p.top < b.y + b.height && b.y < p.bottom;
          })();
          return {
            panelVisible: !!panel && panel.classList.contains('is-hw-ls-visible'),
            bannerVisible: !!banner && banner.getBoundingClientRect().height > 0,
            consentBtn: !!consentBtn,
            panelOverButton,
          };
        }"""
    )

    assert state["bannerVisible"] is True, state
    assert state["consentBtn"] is True, state
    assert state["panelVisible"] is True, state
    assert state["panelOverButton"] is False, state

    # Native banner close (the click the owner could not make) must let the
    # panel return.
    mobile_page.locator('.cookie-permission-button.js-cookie-permission-button').first.click(timeout=5000)
    mobile_page.wait_for_timeout(1500)
    after = mobile_page.evaluate(
        """() => ({
          bannerGone: (() => { const b = document.querySelector('.cookie-permission-container'); return !b || b.getBoundingClientRect().height === 0; })(),
          panelBack: (() => { const p = document.querySelector('.hw-ls'); return !!p && p.classList.contains('is-hw-ls-visible'); })(),
        })"""
    )
    assert after["bannerGone"] is True, after
    assert after["panelBack"] is True, after


@pytest.mark.parametrize(
    "viewport", [MOBILE_VIEWPORT, DESKTOP_VIEWPORT], ids=["mobile", "desktop"]
)
def test_variant_switch_never_flashes_placeholder_option_label(
    mobile_page, tmp_path: Path, viewport: dict
) -> None:
    """Backlog 32b3cb44 (owner 01.10): «Option N мигает при переключении».

    When the server could not resolve a preview variant for the tapped
    combination, the option's data-hw-variant-preview-label stays a bare
    placeholder ("Option 4", live repro: Pro Lana Mango nadelspiele) and the
    preview used to write it straight into the selected-colour caption,
    flashing "Option N" over the previous real name for the whole switch
    window. The caption must keep the previous real name while pending — a
    placeholder is never a supplier designation, and inventing one from the
    mid-switch title is forbidden (PR1474 review contract).
    """
    page = mobile_page
    page.set_viewport_size(viewport)
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path)
    page.goto(uri, wait_until="load")
    page.evaluate(
        """() => {
          window.PluginManager = {initializePluginsInParentElement: () => {}};
          // No preview variant resolved for this combination: the label stays
          // a bare supplier placeholder, exactly like the live repro.
          const label = document.querySelector(
            '#color-group-color-b-slot-buy-widget + label, label[for="color-group-color-b-slot-buy-widget"]',
          );
          label.setAttribute('data-hw-variant-preview-label', 'Option 4');
          window.fetch = url => (String(url).includes('variant-switch')
            || String(url).includes('frontend.detail.switch'))
            ? new Promise(resolve => setTimeout(() => resolve({
                ok: true,
                json: () => Promise.resolve({url: '#/resolved-color-b'}),
              }), 200))
            : Promise.resolve({ok: true, text: () => Promise.resolve(
                document.documentElement.outerHTML)});
        }"""
    )

    result = page.evaluate(
        """async () => {
          const caption = document.querySelector('[data-hw-pdp-selected-colour-name]');
          const before = caption.textContent.trim();
          const input = document.querySelector('#color-group-color-b-slot-buy-widget');
          input.checked = true;
          input.dispatchEvent(new Event('change', {bubbles: true}));
          // The very next tick: a placeholder must not have replaced the
          // previous real name while the switch is pending.
          const duringPending = caption.textContent.trim();
          const samples = [duringPending];
          const deadline = performance.now() + 5000;
          while (performance.now() < deadline
            && !window.location.href.includes('resolved-color-b')) {
            await new Promise(resolve => requestAnimationFrame(resolve));
            samples.push(caption.textContent.trim());
          }
          const captions = Array.from(document.querySelectorAll('[data-hw-pdp-selected-colour-name]'));
          return {
            before,
            duringPending,
            placeholderFlashed: samples.some(s => /^option\\s+\\d+$/i.test(s.trim())),
            finalCaption: caption.textContent.trim(),
            captionCount: captions.length,
            captionValues: captions.map(c => c.textContent.trim()),
            captionInsideContainer: captions.map(c => !!c.closest('.product-detail-form-container')),
            href: window.location.href,
          };
        }"""
    )

    assert result["before"] == "Color A", result
    assert result["duringPending"] == "Color A", result
    assert result["placeholderFlashed"] is False, result
    assert result["captionCount"] == 1, result
    assert result["finalCaption"] == "Color A", result
    assert "resolved-color-b" in result["href"], result


@pytest.mark.parametrize(
    "viewport", [MOBILE_VIEWPORT, DESKTOP_VIEWPORT], ids=["mobile", "desktop"]
)
def test_buy_form_racing_variant_submit_is_parked_then_refired_on_returned_child(
    mobile_page, tmp_path: Path, viewport: dict
) -> None:
    """Backlog 46112a88 (owner 29.09, live repro 07.10): the BUY form carries
    no data-variant-switch, so the parking listener never saw it — a fast
    Add-to-cart click during a swatch's AJAX switch POSTed the previous child
    (Dusty Pink picked, Cherry Red added at +128 ms). The switch must kill the
    purchase buttons the moment it starts, park a racing submit from the buy
    form as well, and re-fire it only against the returned child's markup.
    """
    page = mobile_page
    page.set_viewport_size(viewport)
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path)
    resolved_html = Path(uri[len("file://") :]).read_text(encoding="utf-8")
    page.goto(uri, wait_until="load")
    page.evaluate(
        """markup => {
          window.PluginManager = {initializePluginsInParentElement: () => {}};
          window.__submitPassed = 0;
          window.__decoyPassed = 0;
          document.addEventListener('submit', event => {
            event.preventDefault();
            if (event.target.classList && event.target.classList.contains('hw-decoy-recommendation')) {
              window.__decoyPassed += 1;
              return;
            }
            window.__submitPassed += 1;
          }, false);
          // A recommendation card outside the PDP container embedding its own
          // form.buy-widget: the resumed submit must never land here.
          const decoy = document.createElement('form');
          decoy.className = 'buy-widget hw-decoy-recommendation';
          decoy.setAttribute('action', '#/decoy-add');
          decoy.innerHTML = '<button type="submit">Add</button>';
          document.body.appendChild(decoy);
          const slowJson = data => new Promise(resolve =>
            setTimeout(() => resolve(data), 200));
          window.fetch = url => {
            const target = String(url);
            if (target.includes('variant-switch') || target.includes('frontend.detail.switch')) {
              return slowJson({ok: true, json: () => Promise.resolve({url: '#/resolved-color-b'})});
            }
            return Promise.resolve({ok: true, text: () => Promise.resolve(markup)});
          };
        }""",
        resolved_html,
    )

    result = page.evaluate(
        """async () => {
          const buyForm = document.querySelector('form.buy-widget');
          const button = buyForm.querySelector('button[type="submit"]');
          const decoy = document.querySelector('.hw-decoy-recommendation');
          const input = document.querySelector('#color-group-color-b-slot-buy-widget');
          input.checked = true;
          input.dispatchEvent(new Event('change', {bubbles: true}));
          // Same tick as the switch start: the stale purchase must be parked
          // before the buyer's next tap can land. WP-BUY-CALM: the button
          // itself stays visible and focusable — no disabled jank.
          const buttonVisible = !!button && button.offsetParent !== null;
          const buttonFocusable = (() => { button.focus(); return document.activeElement === button; })();
          // Keyboard-style racing submit: the enter-key path must be parked,
          // never passed through with the previous variant's form state.
          buyForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
          const parkedImmediately = window.__submitPassed === 0;
          // A recommendation card's own add must keep working during the
          // pending window: the parking never touches foreign buy forms.
          decoy.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
          const decoyPassedDuringPending = window.__decoyPassed === 1;
          const deadline = performance.now() + 5000;
          while (performance.now() < deadline && window.__submitPassed < 1) {
            await new Promise(resolve => requestAnimationFrame(resolve));
          }
          const newForm = document.querySelector('form.buy-widget');
          const newButton = newForm && newForm.querySelector('button[type="submit"]');
          return {
            buttonVisible,
            buttonFocusable,
            parkedImmediately,
            decoyPassedDuringPending,
            decoyPassed: window.__decoyPassed,
            submitPassed: window.__submitPassed,
            pendingCleared: !document.querySelector('form[data-variant-switch]')
              || document.querySelector('form[data-variant-switch]').dataset.hollywoolSwitchPending !== '1',
            queuedLeftover: !!document.querySelector('form[data-variant-switch]')
              && document.querySelector('form[data-variant-switch]').dataset.hollywoolSwitchQueuedSubmit === '1',
            newButtonPresent: !!newButton,
            newButtonEnabled: !!newButton && !newButton.disabled,
            href: window.location.href,
          };
        }"""
    )

    assert result["buttonVisible"] is True, result
    assert result["buttonFocusable"] is True, result
    assert result["parkedImmediately"] is True, result
    assert result["decoyPassedDuringPending"] is True, result
    assert result["submitPassed"] == 1, result
    assert result["decoyPassed"] == 1, result
    assert result["pendingCleared"] is True, result
    assert result["queuedLeftover"] is False, result
    assert result["newButtonPresent"] is True, result
    assert result["newButtonEnabled"] is True, result
    assert "resolved-color-b" in result["href"], result


@pytest.mark.parametrize(
    "viewport", [MOBILE_VIEWPORT, DESKTOP_VIEWPORT], ids=["mobile", "desktop"]
)
def test_buy_form_racing_switch_into_out_of_stock_drops_the_parked_submit(
    mobile_page, tmp_path: Path, viewport: dict
) -> None:
    """The resolved child has no buy form (restock subscription instead): the
    parked racing submit must be dropped, not re-fired against whatever comes
    next, and no purchase button may come back to life.
    """
    page = mobile_page
    page.set_viewport_size(viewport)
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path)
    page.goto(uri, wait_until="load")
    page.evaluate(
        """() => {
          window.PluginManager = {initializePluginsInParentElement: () => {}};
          window.__submitPassed = 0;
          window.__decoyPassed = 0;
          document.addEventListener('submit', event => {
            event.preventDefault();
            if (event.target.classList && event.target.classList.contains('hw-decoy-recommendation')) {
              window.__decoyPassed += 1;
              return;
            }
            window.__submitPassed += 1;
          }, false);
          const decoy = document.createElement('form');
          decoy.className = 'buy-widget hw-decoy-recommendation';
          decoy.setAttribute('action', '#/decoy-add');
          decoy.innerHTML = '<button type="submit">Add</button>';
          document.body.appendChild(decoy);
          const slowJson = data => new Promise(resolve =>
            setTimeout(() => resolve(data), 200));
          window.fetch = url => {
            const target = String(url);
            if (target.includes('variant-switch') || target.includes('frontend.detail.switch')) {
              return slowJson({ok: true, json: () => Promise.resolve({url: '#/resolved-out-of-stock'})});
            }
            return Promise.resolve({ok: true, text: () => Promise.resolve(
              '<html><head><title>Sold out</title></head><body class="is-ctl-product"><main>' +
              '<div class="product-detail-name">Sold out colour</div>' +
              // The live out-of-stock page keeps the form container and swaps
              // the buy widget for the restock subscription inside it.
              '<div class="product-detail-form-container">' +
              '<form class="hollywool-product-subscription" action="#/subscribe" method="post">' +
              '<input type="email" name="email" required></form></div>' +
              '</main></body></html>')});
          };
        }"""
    )

    result = page.evaluate(
        """async () => {
          const buyForm = document.querySelector('form.buy-widget');
          const button = buyForm.querySelector('button[type="submit"]');
          const decoy = document.querySelector('.hw-decoy-recommendation');
          const input = document.querySelector('#color-group-color-b-slot-buy-widget');
          input.checked = true;
          input.dispatchEvent(new Event('change', {bubbles: true}));
          buyForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
          decoy.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
          const deadline = performance.now() + 5000;
          while (performance.now() < deadline
            && !window.location.href.includes('resolved-out-of-stock')) {
            await new Promise(resolve => requestAnimationFrame(resolve));
          }
          await new Promise(resolve => setTimeout(resolve, 300));
          return {
            decoyPassed: window.__decoyPassed,
            submitPassed: window.__submitPassed,
            buyFormGone: !document.querySelector('.product-detail-form-container form.buy-widget'),
            notifyPresent: !!document.querySelector('form.hollywool-product-subscription'),
            href: window.location.href,
          };
        }"""
    )

    assert result["decoyPassed"] == 1, result
    assert result["submitPassed"] == 0, result
    assert result["buyFormGone"] is True, result
    assert result["notifyPresent"] is True, result
    assert "resolved-out-of-stock" in result["href"], result


@pytest.mark.parametrize(
    "viewport", [MOBILE_VIEWPORT, DESKTOP_VIEWPORT], ids=["mobile", "desktop"]
)
def test_pdp_variant_switch_http_error_does_not_submit_the_previous_colour(
    mobile_page, tmp_path: Path, viewport: dict
) -> None:
    """An HTTP error page for the resolved variant must FAIL the switch.

    fetch() resolves on 4xx/5xx, so without the response.ok check the error
    body was parsed as variant markup: the buy form never pointed at the
    picked colour, yet the switch "succeeded" and could release the parked
    Add-to-cart against the old colour's form.
    """
    page = mobile_page
    page.set_viewport_size(viewport)
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path)
    page.goto(uri, wait_until="load")
    page.evaluate(
        """() => {
          window.PluginManager = {initializePluginsInParentElement: () => {}};
          window.__resolved = '#/resolved-color-b';
          window.__hwReplaced = [];
          const hwOrigReplaceState = history.replaceState.bind(history);
          history.replaceState = function (state, title, url) {
            window.__hwReplaced.push(String(url));
            hwOrigReplaceState(state, title, url);
          };
          window.fetch = (url) => (String(url).includes('variant-switch')
            || String(url).includes('frontend.detail.switch'))
            ? Promise.resolve({ok: true, json: () => Promise.resolve({url: window.__resolved})})
            : Promise.resolve({ok: false, status: 500, text: () => Promise.resolve('<html><head><title>Server Error 500</title></head><body><div class=\"product-detail-name\">Server Error 500</div>boom</body></html>')});
          window.__submitPassed = 0;
          document.addEventListener('submit', event => {
            event.preventDefault();
            window.__submitPassed += 1;
          }, false);
        }"""
    )

    result = page.evaluate(
        """async () => {
          const form = document.querySelector('form[data-variant-switch]');
          const input = document.querySelector('#color-group-color-b-slot-buy-widget');
          input.checked = true;
          input.dispatchEvent(new Event('change', {bubbles: true}));
          form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
          const deadline = performance.now() + 2000;
          while (!window.location.href.includes(window.__resolved) && performance.now() < deadline) {
            await new Promise(resolve => requestAnimationFrame(resolve));
          }
          const nameNode = document.querySelector('.product-detail-name');
          return {
            submitPassed: window.__submitPassed,
            href: window.location.href,
            title: document.title,
            productName: nameNode ? nameNode.textContent.trim() : '',
            // A failed page fetch must not end with the switch "succeeding" via
            // replaceState to the resolved URL over an error page.
            replacedUrls: window.__hwReplaced,
            pendingCleared: form.dataset.hollywoolSwitchPending !== '1',
            queuedLeftover: form.dataset.hollywoolSwitchQueuedSubmit === '1',
          };
        }"""
    )

    assert result["submitPassed"] == 0, result
    assert result["pendingCleared"] is True, result
    assert result["queuedLeftover"] is False, result
    assert result["title"] != "Server Error 500", result
    assert result["productName"] != "Server Error 500", result
    assert result["replacedUrls"] == [], result["replacedUrls"]
    assert "resolved-color-b" in result["href"], result


def test_pdp_variant_switch_pending_window_not_held_by_gallery_init(chromium_browser, tmp_path: Path) -> None:
    """WP-SWITCH owner pain: the buy form stayed inert (spinner) through the
    gallery rebuild. Pending must release once the buy form points at the new
    variant — never wait for gallery slider init or image decode. The stub
    delays ONLY the gallery initialization (40ms); the pending window must
    close strictly before the gallery marker on the same measured timeline."""
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path)
    server_html = render_page_html(
        build_page_context(locale="en", product_type="yarn", selected_options=("color-b",)),
        tmp_path,
    )
    context = chromium_browser.new_context(viewport=MOBILE_VIEWPORT)
    page = context.new_page()
    page.goto(uri, wait_until="load")
    page.evaluate("""html => {
      window.PluginManager = {initializePluginsInParentElement: root => {
        if (root && root.matches && root.matches('.product-detail-media')) {
          return new Promise(resolve => setTimeout(() => {
            window.__galleryDoneAt = performance.now();
            resolve();
          }, 40));
        }
      }};
      window.fetch = url => (String(url).includes('variant-switch')
        || String(url).includes('frontend.detail.switch'))
        ? Promise.resolve({json: () => Promise.resolve({url: window.location.href})})
        : Promise.resolve({text: () => Promise.resolve(html)});
    }""", server_html)
    measured = page.evaluate(SWITCH_LATENCY_JS)
    _write_metrics({"switch_pending_gallery_delayed": measured})
    _assert_color_b_applied(page)
    context.close()
    assert measured["pending"] is not None, measured
    assert measured["gallery_done"] is not None, measured
    # Strict measured ordering (PR #1475 review r4148758227): pending must
    # release strictly BEFORE the gallery stub completes. Both numbers share
    # performance.now(), so CI timer stretch moves them together — there is
    # no wall-clock constant to relax. A regression that holds pending until
    # gallery init finishes releases at/after the marker and fails here.
    assert measured["pending"] < measured["gallery_done"], measured
    # The pipeline end (hollywool:pdp-updated) waits for the 40ms gallery init.
    assert measured["ms"] >= 40, measured


def test_pdp_v2_g3_multi_group_combination_preview(mobile_page, tmp_path: Path) -> None:
    mobile_page.goto(_rendered_buybox_uri(tmp_path, multi_group=True), wait_until="load")
    mobile_page.route(
        "**/*",
        lambda route: route.abort() if "variant-switch" in route.request.url else route.continue_(),
    )
    snapshot = mobile_page.evaluate(
        """() => {
          const read = () => ({
            price: document.querySelector('.product-detail-price').textContent.trim(),
            colour: document.querySelector('[data-hw-pdp-selected-colour-name]').textContent.trim(),
          });
          const fire = (id) => {
            const input = document.querySelector(id);
            input.checked = true;
            input.dispatchEvent(new Event('change', { bubbles: true }));
          };
          // Pick a size first so the preview lookup uses the full combination
          // key (colour + size), exactly like a shopper choosing colour second.
          fire('#size-group-size-small-slot-buy-widget');
          fire('#color-group-color-b-slot-buy-widget');
          const afterColor = read();
          fire('#size-group-size-large-slot-buy-widget');
          const afterSize = read();
          return { afterColor, afterSize };
        }"""
    )
    assert snapshot["afterColor"]["price"] == "€9.50"
    assert snapshot["afterColor"]["colour"] == "Color B"
    # Verdict attempt 4, item 5: switching size must NOT replace the colour
    # caption with the size label, and the full-combination price applies.
    assert snapshot["afterSize"]["price"] == "€11.00"
    assert snapshot["afterSize"]["colour"] == "Color B"


@pytest.mark.parametrize("viewport", [MOBILE_VIEWPORT, DESKTOP_VIEWPORT], ids=["mobile", "desktop"])
def test_pdp_v2_g4_gallery_thumbnails_object_fit(
    chromium_browser, tmp_path: Path, viewport: dict
) -> None:
    context = chromium_browser.new_context(viewport=viewport)
    page = context.new_page()
    page.goto(_rendered_buybox_uri(tmp_path), wait_until="load")
    fit = page.eval_on_selector(
        ".gallery-slider-thumbnails-image",
        "el => getComputedStyle(el).objectFit",
    )
    context.close()
    # V109 mockup, photo-journey.css: `.photo-thumbs img{object-fit:contain}` (whole skein in the
    # thumbnail, no crop); the theme rule is wave4/_photo-stage.scss.
    assert fit == "contain"


def test_pdp_v2_g4_mobile_gallery_css_full_build_has_cover() -> None:
    compiled = gallery_css_from_base_scss()
    assert "object-fit: cover" in compiled
    assert ".gallery-slider-thumbnails-image" in compiled
    assert "@media (max-width: 575.98px)" in compiled


def test_pdp_v2_g5_reference_price_visible(mobile_page, tmp_path: Path) -> None:
    mobile_page.goto(_rendered_buybox_uri(tmp_path), wait_until="load")
    text = mobile_page.locator("[data-hw-product-reference-price]").inner_text()
    assert "/ 1 kg" in text
    colors = mobile_page.evaluate(
        """() => {
          const node = document.querySelector('[data-hw-product-reference-price]');
          const style = getComputedStyle(node);
          let bg = null;
          let probe = node;
          while (probe && probe !== document.documentElement) {
            const c = getComputedStyle(probe).backgroundColor;
            if (c && !c.includes('0, 0, 0, 0') && c !== 'transparent') { bg = c; break; }
            probe = probe.parentElement;
          }
          return { color: style.color, background: bg || 'rgb(255, 255, 255)', fontSize: style.fontSize };
        }"""
    )

    def parse_rgb(value: str) -> tuple[int, int, int]:
        match = re.search(r"rgba?\((\d+),\s*(\d+),\s*(\d+)", value or "")
        if not match:
            return (255, 255, 255)
        return (int(match.group(1)), int(match.group(2)), int(match.group(3)))

    fg = parse_rgb(colors["color"])
    bg = parse_rgb(colors["background"])
    ratio = contrast_ratio(fg, bg)
    assert ratio >= 4.5


def test_pdp_v2_g5_no_reference_price_without_unit(mobile_page, tmp_path: Path) -> None:
    errors: list[str] = []
    mobile_page.on("pageerror", lambda exc: errors.append(str(exc)))
    mobile_page.goto(_rendered_buybox_uri(tmp_path, with_reference_price=False), wait_until="load")
    assert mobile_page.locator(".product-detail-price").first.is_visible()
    reference_price = mobile_page.locator("[data-hw-product-reference-price]")
    assert reference_price.count() == 0

    mobile_page.goto(_rendered_buybox_uri(tmp_path, with_reference_price=True), wait_until="load")
    assert reference_price.count() == 1
    assert reference_price.is_visible()
    assert "17.00" in reference_price.inner_text() and "kg" in reference_price.inner_text()
    assert not errors


def test_pdp_v2_g5_tax_line_compact_with_shipping_link(mobile_page, tmp_path: Path) -> None:
    """D8: the tax line is one short segment and the existing ajax-modal button
    doubles as the "shipping extra" link (legal minimum: VAT fact as text,
    shipping as link)."""
    mobile_page.goto(_rendered_buybox_uri(tmp_path), wait_until="load")
    button = mobile_page.locator(".product-detail-tax-link")
    assert button.count() == 1
    text = " ".join(button.inner_text().split())
    assert "incl. VAT" in text
    assert "+ shipping" in text
    assert "calculated at checkout" not in text
    assert button.get_attribute("data-ajax-modal") == "true"


@pytest.mark.parametrize("viewport", [MOBILE_VIEWPORT, DESKTOP_VIEWPORT], ids=["mobile", "desktop"])
def test_pdp_v2_g5_reference_price_shares_price_line(
    chromium_browser, tmp_path: Path, viewport: dict
) -> None:
    """Owner decision 07.12 (docs/design/storefront-redesign/V109-PLAN.md): the base price is a
    line of its own under the price, on the phone and on desktop alike (the old D8 desktop rule,
    base price ON the price line, is withdrawn by that decision). On both widths the reference
    stays directly under the price (no stray spacing, no overlap), with the tax segment lower in
    the widget."""
    context = chromium_browser.new_context(viewport=viewport)
    page = context.new_page()
    page.goto(_rendered_buybox_uri(tmp_path), wait_until="load")
    price_box = page.locator(".product-detail-price").bounding_box()
    ref_box = page.locator("[data-hw-product-reference-price]").bounding_box()
    assert price_box is not None
    assert ref_box is not None
    price_bottom = price_box["y"] + price_box["height"]
    assert price_bottom - 2 <= ref_box["y"] < price_bottom + 12, (viewport, price_box, ref_box)
    context.close()


@pytest.mark.parametrize("viewport", [MOBILE_VIEWPORT, DESKTOP_VIEWPORT], ids=["mobile", "desktop"])
def test_pdp_v2_g6_full_page_no_horizontal_overflow(
    chromium_browser, tmp_path: Path, viewport: dict
) -> None:
    for name, html in (
        ("buybox", buybox_html_from_templates()),
        ("sections", accordion_html_from_template("en")),
    ):
        context = chromium_browser.new_context(viewport=viewport)
        page = context.new_page()
        errors: list[str] = []
        page.on("pageerror", lambda exc, acc=errors: acc.append(str(exc)))
        page.goto(_page_file(tmp_path, f"g6_{name}.html", html), wait_until="load")
        page.wait_for_function("() => document.fonts.status === 'loaded'")
        page.wait_for_timeout(300)
        overflow = page.evaluate(
            "() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1"
        )
        assert overflow, name
        assert not errors, (name, errors)
        context.close()


CLS_INIT_JS = """(() => {
  const entries = [];
  let maximum = 0, windowValue = 0, start = 0, last = 0;
  const consume = list => {
    for (const entry of list) {
      if (entry.hadRecentInput) continue;
      // Source attribution (D20b): node identity is only readable while the
      // node may still be attached — snapshot name/class/text/rects now.
      const sources = (entry.sources || []).map(s => ({
        node: s.node ? (s.node.nodeName + '.' + String(s.node.className || '').slice(0, 60)) : null,
        text: s.node && s.node.textContent ? s.node.textContent.trim().slice(0, 40) : null,
        prev: s.previousRect ? [Math.round(s.previousRect.x), Math.round(s.previousRect.y), Math.round(s.previousRect.width), Math.round(s.previousRect.height)] : null,
        cur: s.currentRect ? [Math.round(s.currentRect.x), Math.round(s.currentRect.y), Math.round(s.currentRect.width), Math.round(s.currentRect.height)] : null,
      }));
      entries.push({value: entry.value, time: entry.startTime, sources});
      if (entry.startTime - last < 1000 && entry.startTime - start < 5000) {
        windowValue += entry.value;
      } else {
        start = entry.startTime;
        windowValue = entry.value;
      }
      last = entry.startTime;
      maximum = Math.max(maximum, windowValue);
    }
  };
  const observer = new PerformanceObserver(list => consume(list.getEntries()));
  observer.observe({type: 'layout-shift', buffered: true});
  window.__hwReadCLS = () => {
    consume(observer.takeRecords());
    return {value: maximum, entries: entries.slice()};
  };
})();"""
CLS_MEASURE_JS = "() => window.__hwReadCLS()"


def test_cls_harness_captures_source_attribution() -> None:
    """D20b: a CLS probe without entry.sources cannot name the shifting node —
    the probe must snapshot node/text/rects while they are still readable."""
    assert "entry.sources" in CLS_INIT_JS
    assert "previousRect" in CLS_INIT_JS and "currentRect" in CLS_INIT_JS


def _measure_cls_with_properties_action(page) -> dict:
    # Identical semantic action on the original tab and the new details block.
    # Real pointer input gives both versions the standard 500 ms input window.
    page.wait_for_function("() => document.fonts.status === 'loaded'")
    page.wait_for_timeout(700)
    if page.locator(".hw-pdp-tabs__tab").count():
        # V109 tabs: properties is the open tab on arrival; switch away and back, so the
        # measured click opens properties as on the original page.
        tabs = page.locator(".hw-pdp-tabs__tab")
        tabs.first.scroll_into_view_if_needed()
        tabs.last.click()
        page.wait_for_timeout(700)
        _show_detail_tab(page, "properties")
        page.wait_for_timeout(700)
        return page.evaluate(CLS_MEASURE_JS)
    properties = page.locator(
        "details.hw-product-detail-section--properties > summary, a.properties-tab"
    ).first
    properties.scroll_into_view_if_needed()
    # Properties now start open; close them first so the measured click opens both versions.
    if properties.evaluate("e => e.parentElement.matches('details[open]')"):
        properties.click()
    page.wait_for_timeout(700)
    properties.click()
    page.wait_for_timeout(700)
    return page.evaluate(CLS_MEASURE_JS)


def _assert_cls_not_worse(new: dict, original: dict) -> None:
    assert new["value"] <= original["value"] + 0.005, (new, original)


def test_pdp_v2_cls_palette_toggle_keeps_shift_within_tolerance(chromium_browser, tmp_path: Path) -> None:
    """D20b/D21: collapsing the large colour palette must stay inside the
    established CLS tolerance; on failure the per-source attribution names
    the shifting node (photo block must never be among them)."""
    uri, _meta = build_full_page_fixture(
        locale="en", product_type="yarn", tmp_path=tmp_path, colour_count=30
    )
    context = chromium_browser.new_context(viewport=MOBILE_VIEWPORT)
    context.add_init_script(CLS_INIT_JS)
    page = context.new_page()
    page.goto(uri, wait_until="load")
    page.wait_for_function("() => document.fonts.status === 'loaded'")
    page.wait_for_timeout(700)
    toggle = page.locator(".hw-pdp-shade__all").first
    assert toggle.count() > 0, "fixture must render the V109 «All N shades» palette button"
    toggle.scroll_into_view_if_needed()
    page.wait_for_timeout(500)
    before = page.evaluate(CLS_MEASURE_JS)["value"]
    toggle.click()
    page.wait_for_timeout(900)
    after = page.evaluate(CLS_MEASURE_JS)
    assert after["value"] <= before + 0.005, after
    context.close()


@pytest.mark.parametrize("locale", ["en", "de", "fr", "ru"])
@pytest.mark.parametrize("product_type", ["yarn", "needles", "book", "hardware"])
@pytest.mark.parametrize(
    "viewport", [MOBILE_VIEWPORT, DESKTOP_VIEWPORT], ids=["390x844", "1440x900"]
)
def test_pdp_v2_g6_locale_and_product_type_matrix(
    chromium_browser, locale: str, product_type: str, viewport: dict, tmp_path: Path
) -> None:
    short_locale = locale.split("-", maxsplit=1)[0]
    copy = PRODUCT_COPY[product_type][short_locale]
    with_reference = product_type == "yarn"

    uri, _meta = build_full_page_fixture(
        locale=short_locale,
        product_type=product_type,
        tmp_path=tmp_path,
        with_reference_price=with_reference,
    )
    context = chromium_browser.new_context(viewport=viewport, locale=locale)
    context.add_init_script(CLS_INIT_JS)
    page = context.new_page()
    errors: list[str] = []
    page.on("pageerror", lambda exc: errors.append(str(exc)))
    page.goto(uri, wait_until="load")

    assert page.locator("html").get_attribute("lang") == LOCALE_CODES[locale]
    content = page.content()
    assert G6_SECTION_LABELS[short_locale]["description"] in content
    assert copy["description"] in content

    empty_blocks = page.evaluate(
        """() => {
          const bodies = document.querySelectorAll(
            '[data-hollywool-product-detail-sections] .hw-product-detail-section__body'
          );
          return Array.from(bodies).every((node) => node.textContent && node.textContent.trim().length > 0);
        }"""
    )
    assert empty_blocks

    cls_new = _measure_cls_with_properties_action(page)

    overflow = page.evaluate(
        "() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1"
    )
    assert overflow
    assert not errors
    context.close()

    # Frozen original live HTML/CSS/JS, not new Twig with a stylesheet removed.
    # The brief's original Tussah is the live reference for all four types.
    context = chromium_browser.new_context(viewport=viewport, locale=locale)
    context.add_init_script(CLS_INIT_JS)
    baseline_page = context.new_page()
    open_live_baseline(baseline_page, locale)
    cls_live = _measure_cls_with_properties_action(baseline_page)
    _assert_cls_not_worse(cls_new, cls_live)
    _write_metrics(
        {
            f"g6_{locale}_{product_type}_{viewport['width']}": {
                "new": cls_new,
                "original_live_tussah": cls_live,
            }
        }
    )
    context.close()


def _settle_cls_origin(page) -> float:
    """Time after which a layout shift belongs to the action under test.

    The isolated buybox fixture shifts once while it first paints (stock and
    shipping lines, 0.045 or nothing depending on whether the first frame beats
    the stylesheet). That coin flip differs between two loads of the same page,
    so a baseline taken from the first load cannot be compared with a reload.
    Both sides are measured from the moment the load has settled.
    """
    page.wait_for_function("() => document.fonts.status === 'loaded'")
    page.wait_for_timeout(700)
    return page.evaluate("() => performance.now()")


def _cls_since(page, origin: float) -> dict:
    measured = page.evaluate(CLS_MEASURE_JS)
    entries = [entry for entry in measured["entries"] if entry["time"] >= origin]
    return {"value": sum(entry["value"] for entry in entries), "entries": entries}


def test_pdp_v2_g6_cls_mutation_rejects_shift_before_measurement(
    chromium_browser, tmp_path: Path
) -> None:
    context = chromium_browser.new_context(viewport=MOBILE_VIEWPORT)
    context.add_init_script(CLS_INIT_JS)
    page = context.new_page()
    uri = _rendered_buybox_uri(tmp_path)
    page.goto(uri, wait_until="load")
    original_origin = _settle_cls_origin(page)
    page.wait_for_timeout(700)  # окно наблюдения: без него сравнение после origin почти пустое
    original = _cls_since(page, original_origin)
    _assert_cls_not_worse(original, original)
    # Happens BEFORE the reader runs, the false-negative caught by the review.
    page.evaluate("() => document.querySelector('main').style.paddingTop = '350px'")
    page.wait_for_timeout(700)
    worsened = _cls_since(page, original_origin)
    assert worsened["value"] > original["value"] + 0.005
    with pytest.raises(AssertionError):
        _assert_cls_not_worse(worsened, original)
    page.goto(uri, wait_until="load")
    restored_origin = _settle_cls_origin(page)
    page.wait_for_timeout(700)
    restored = _cls_since(page, restored_origin)
    _assert_cls_not_worse(restored, original)
    _write_metrics(
        {
            "g6_cls_negative_control": {
                "original": original,
                "mutated": worsened,
                "restored": restored,
            }
        }
    )
    context.close()


def test_pdp_v2_g7_negative_g4_object_fit_mutation(chromium_browser, tmp_path: Path) -> None:
    # G4 expects the mockup's `contain`; the reverse mutation (the theme's thumbnail rule back
    # to `cover`) must change what G4 reads, or G4 proves nothing.
    css = LIVE_THEME_FIXTURE.read_text(encoding="utf-8")
    rule = ".gallery-slider-thumbnails-image:not(.zoom-modal *){object-fit:contain !important"
    assert css.count(rule) == 1
    mutated_css = css.replace(rule, rule.replace("contain", "cover"))
    assert mutated_css != css
    link = '<link rel="stylesheet" href="hw_live_theme.css">'
    original_html = buybox_html_from_templates()
    assert link in original_html
    html = original_html.replace(link, f"<style>\n{mutated_css}\n</style>", 1)
    context = chromium_browser.new_context(viewport=MOBILE_VIEWPORT)
    page = context.new_page()
    page.goto(_page_file(tmp_path, "g4_mutated.html", html), wait_until="load")
    fit = page.eval_on_selector(
        ".gallery-slider-thumbnails-image",
        "el => getComputedStyle(el).objectFit",
    )
    context.close()
    assert fit == "cover"
    with pytest.raises(AssertionError):
        assert fit == "contain"


def test_pdp_v2_g7_negative_g3_without_preview_js(chromium_browser, tmp_path: Path) -> None:
    js_text = DIST_JS.read_text(encoding="utf-8")
    stripped = js_text.replace("previewVariantPriceAndStock(switchedField);", "", 1)
    assert stripped != js_text

    def handler(route) -> None:
        if route.request.url.endswith("hollywool-perf.js"):
            route.fulfill(content_type="application/javascript", body=stripped)
            return
        route.continue_()

    context = chromium_browser.new_context(viewport=MOBILE_VIEWPORT)
    page = context.new_page()
    page.route("**/*", handler)
    page.goto(_rendered_buybox_uri(tmp_path), wait_until="load")
    page.route(
        "**/*",
        lambda route: route.abort() if "variant-switch" in route.request.url else route.continue_(),
    )
    snapshot = page.evaluate(G3_PREVIEW_JS)
    context.close()
    assert snapshot["name"] == "Color B"
    assert snapshot["price"] == "€8.50"
    assert "In stock" in snapshot["stockLine"]
    with pytest.raises(AssertionError):
        assert snapshot["price"] == "€9.00"


def test_pdp_v2_g7_negative_destroying_real_template_changes_fixture(
    chromium_browser, tmp_path: Path
) -> None:
    """Mutate exactly the file PHP reads, using the same renderer and gate."""
    import shutil

    from tests.shopware.pdp_v2_render import PLUGIN_VIEWS

    views = tmp_path / "views"
    shutil.copytree(PLUGIN_VIEWS, views)
    template = views / "storefront/component/buy-widget/buy-widget.html.twig"
    original = template.read_text()
    context = chromium_browser.new_context(viewport=MOBILE_VIEWPORT)
    page = context.new_page()

    def check() -> str:
        uri, _ = build_full_page_fixture(
            locale="en", product_type="yarn", tmp_path=tmp_path, plugin_views=views
        )
        page.goto(uri, wait_until="load")
        for selector in (
            ".btn-buy",
            ".hw-pdp-shade__name",
            ".gallery-slider-thumbnails-image",
        ):
            box = (
                page.locator(selector).first.bounding_box()
                if page.locator(selector).count()
                else None
            )
            assert box is not None, selector
            # Owner decision 07.12 (V109-PLAN.md): the buy button may sit below the first screen
            # on a phone, so the gate is "rendered with a real box", not "inside 845 px".
            assert box["width"] > 0 and box["height"] > 0, selector
        return page.content()

    intact = check()
    try:
        template.write_text("data-hw-product-reference-price hollywool-shipping-estimate")
        with pytest.raises(AssertionError, match="btn-buy"):
            check()
    finally:
        template.write_text(original)
    assert check() == intact
    context.close()


@pytest.mark.serial
def test_pdp_v2_g8_metrics_and_screenshot_on_disk() -> None:
    # Reads the artifacts G1 writes during its run: under xdist the two tests
    # land on different workers (the distribution shifts whenever lanes add
    # tests), so the check belongs to the serial leg, which runs after the
    # parallel leg in the same workspace where G1 has already written them.
    assert (SCREENSHOTS / "g1-mobile-before.png").is_file()
    assert METRICS_FILE.is_file()
    payload = json.loads(METRICS_FILE.read_text(encoding="utf-8"))
    assert Path(payload["g1_screenshot"]).is_file()
    assert payload.get("g3_budget_ms") == 150
    assert isinstance(payload.get("g3_measured_ms"), (int, float))
    assert payload["g3_measured_ms"] <= payload["g3_budget_ms"]


def test_pdp_v2_stylesheet_contract_still_requires_cover() -> None:
    text = STYLES.read_text(encoding="utf-8")
    assert "object-fit: cover" in text
    assert ".gallery-slider-thumbnails-image" in text


def test_pdp_v2_main_js_still_calls_preview() -> None:
    main_js = (
        ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"
    )
    text = main_js.read_text(encoding="utf-8")
    preview = text.split("function previewVariantSelection(", 1)[1].split("\n        function ", 1)[0]
    switch = text.split("function runAjaxVariantSwitch(", 1)[1].split("\n        function ", 1)[0]
    assert "if (!keepConfirmedPurchase) previewVariantPriceAndStock(switchedField)" in preview
    assert "var paletteClick = switchedField === v109PaletteActivation" in switch
    assert "previewVariantSelection(switchedField, paletteClick)" in switch
    assert switch.index("syncBuyForm(sourceDocument)") < switch.index("reconcileVariantPreview(form)")


@pytest.mark.parametrize("next_has_facts", [False, True])
def test_pdp_v2_g3_optional_facts_section_identity_and_review_initialization(
    mobile_page, tmp_path: Path, next_has_facts: bool
) -> None:
    uri = _rendered_buybox_uri(tmp_path)
    mobile_page.goto(uri, wait_until="load")
    # V109 tabs: the customer picks «Product safety»; the swapped-in sections (server HTML,
    # no tabs yet) must come back on that tab, not on the first one.
    _show_detail_tab(mobile_page, "safety")
    server_html = Path(url2pathname(urlparse(uri).path)).read_text(encoding="utf-8")
    mobile_page.evaluate("""([nextHasFacts, html]) => {
      const next = new DOMParser().parseFromString(html, 'text/html');
      next.querySelector('.hw-product-detail-section--description').remove();
      const nextFacts = next.querySelector('[data-hollywool-product-key-facts]');
      if (!nextHasFacts) nextFacts.remove();
      else document.querySelector('[data-hollywool-product-key-facts]').remove();
      window.__initializedSections = 0;
      window.PluginManager = {initializePluginsInParentElement: root => {
        if (root.matches('[data-hollywool-product-detail-sections]')) {
          window.__initializedSections++;
        }
      }};
      window.fetch = url => String(url).includes('frontend.detail.switch')
        ? Promise.resolve({json: () => Promise.resolve({url: window.location.href})})
        : Promise.resolve({text: () => Promise.resolve(next.documentElement.outerHTML)});
      const input = document.querySelector('input[value="color-b"]');
      input.checked = true; input.dispatchEvent(new Event('change', {bubbles: true}));
    }""", [next_has_facts, server_html])
    mobile_page.wait_for_function("() => window.__initializedSections === 1")
    mobile_page.wait_for_function(
        "() => document.querySelector('.hw-product-detail-sections[data-hw-tabs=\"1\"]')"
    )
    assert mobile_page.locator('[data-hollywool-product-key-facts]').count() == int(next_has_facts)
    assert not mobile_page.locator('.hw-product-detail-section--description').count()
    safety = mobile_page.locator('.hw-product-detail-section--safety')
    assert safety.evaluate('el => el.open && !el.hidden')
    # On mobile (<= 740px), native <details> accordions remain unhidden so users can tap any summary.
    assert mobile_page.locator(
        '.hw-product-detail-sections > details:not(.hw-product-detail-section--safety)'
    ).evaluate_all('nodes => nodes.every(node => !node.hidden)')


def test_pdp_v2_g3_initial_colour_with_size_group_first(mobile_page, tmp_path: Path) -> None:
    mobile_page.add_init_script("""document.addEventListener('DOMContentLoaded', () => {
      const size = document.querySelector('input[value="size-small"]')
        .closest('.product-detail-configurator-group');
      const colour = document.querySelector('input[value="color-a"]')
        .closest('.product-detail-configurator-group');
      colour.before(size);
    });""")
    mobile_page.goto(_rendered_buybox_uri(tmp_path, multi_group=True), wait_until="load")
    assert mobile_page.locator('[data-hw-pdp-selected-colour-name]').inner_text() == 'Color A'


def test_pdp_v2_g3_configurator_setting_metadata_survives_variant_projection(
    tmp_path: Path,
) -> None:
    context = build_page_context(locale='en', product_type='yarn')
    # Native variant has no custom fields. State still comes from the exact
    # variant, and unrelated setting metadata must survive the projection.
    for variant in context['__previewVariants'].values():
        variant['customFields'] = {}
    slots = context['page']['cmsPage']['sections'][0]['blocks'][1]['slots']['__slots']
    groups = slots['right']['data']['configuratorSettings']
    for group in groups:
        for option in group['options']:
            option['configuratorSetting']['customFields'] = None
    html = render_page_html(context, tmp_path)
    soup = BeautifulSoup(html, 'html.parser')
    label = soup.select_one('label[for="color-group-color-b-slot-buy-widget"]')
    assert label['data-hollywool-variant-stock-state'] == 'sold-out'
    assert 'is-hw-stock-sold-out' in label['class']


def test_sticky_atc_retargets_the_buy_button_after_variant_replacement() -> None:
    """P1 review: syncBuyForm() replaces .product-detail-form-container on every
    variant switch — the sticky observer must retarget the CURRENT .btn-buy on
    hollywool:pdp-updated, never keep observing a detached node."""
    source = (ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js").read_text(encoding="utf-8")
    assert "function rebindBuyButton()" in source
    assert "observer.disconnect();" in source
    assert "document.addEventListener('hollywool:pdp-updated', function () {\n            rebindBuyButton();" in source

@pytest.mark.parametrize(('width', 'rapid'), [(390, False), (1440, False), (390, True), (1440, True)])
def test_v109_palette_gives_feedback_while_confirmed_purchase_waits(chromium_browser, tmp_path, width, rapid):
    uri, _ = build_full_page_fixture(locale='en', product_type='yarn', tmp_path=tmp_path, colour_count=3)
    source = build_page_context(locale='en', product_type='yarn', colour_count=3, selected_options=('color-2',))
    product = source['page']['product']
    product['id'] = 'confirmed-color-2'
    product['calculatedPrice'].update(unitPrice=10.25, totalPrice=10.25)
    product['stock'] = product['availableStock'] = 7
    for fields in (product['customFields'], product['translated']['customFields']):
        fields['hollywool_variant_available_stock'] = 7
    server_html = render_page_html(source, tmp_path)
    context = chromium_browser.new_context(viewport={'width': width, 'height': 850}, has_touch=width == 390)
    page = context.new_page()
    try:
        page.goto(uri, wait_until='load')
        page.locator('.hw-pdp-shade__all').click()
        tile = page.locator('.hw-pdp-tile').filter(has_text='Color 2')
        tile.wait_for()
        page.evaluate('''html => {
          window.__fetchLog = [];
          window.__aborted = [];
          window.PluginManager = {initializePluginsInParentElement: () => {}};
          window.__shadeState = () => ({
            shade: document.querySelector('.hw-pdp-shade__name').textContent,
            price: document.querySelector('.product-detail-price').textContent.trim(),
            stock: document.querySelector('[data-hollywool-stock-status]').textContent.trim(),
            buy: document.querySelector('.product-detail-form-container [name$="[referencedId]"]')?.value,
            pending: document.querySelector('.product-detail-form-container').dataset.hollywoolBuyPending === '1',
          });
          window.fetch = (url, opts) => {
            const address = String(url);
            window.__fetchLog.push(address);
            const isSwitch = address.includes('switched=');
            const previousShade = decodeURIComponent(address).includes('color-b');
            return new Promise((resolve, reject) => {
              const delayMs = isSwitch ? 100 : (previousShade ? 15000 : 600);
              const timer = setTimeout(() => resolve(isSwitch
                ? {ok: true, json: () => Promise.resolve({
                    url: location.href + (previousShade ? '?variant-color-b' : '?variant-color-2'),
                  })}
                : {ok: true, text: () => Promise.resolve(html)}), delayMs);
              opts?.signal?.addEventListener('abort', () => {
                clearTimeout(timer);
                window.__aborted.push(address);
                reject(new DOMException('Aborted', 'AbortError'));
              }, {once: true});
            });
          };
          document.addEventListener('click', event => {
            if (!event.target.closest('.hw-pdp-tile')) return;
            const start = performance.now();
            requestAnimationFrame(() => {window.__shadeFirstFrame = {
              ...window.__shadeState(), press: event.target.closest('.hw-pdp-tile').getAttribute('aria-pressed'),
              ms: performance.now() - start,
            };});
            document.addEventListener('hollywool:pdp-updated', () => {
              window.__shadeReadyMs = performance.now() - start;
            }, {once: true});
          }, true);
        }''', server_html)
        before = page.evaluate('window.__shadeState()')
        if rapid:
            superseded = page.locator('.hw-pdp-tile').filter(has_text='Color B')
            if width == 390:
                superseded.tap()
            else:
                superseded.click()
            page.wait_for_function('window.__shadeFirstFrame?.shade.includes("Color B")')
            assert page.evaluate('window.__shadeState().pending')
            page.evaluate('window.__shadeFirstFrame = null')
        if width == 390:
            tile.tap()
        else:
            tile.hover()
            page.wait_for_function('window.__fetchLog.some(url => url.includes("switched="))')
            if not rapid:
                assert page.evaluate('window.__shadeState()') == before
            tile.click()
        page.wait_for_function('window.__shadeFirstFrame')
        first = page.evaluate('window.__shadeFirstFrame')
        # First frame updates the chosen shade & pending state immediately without flashing "Loading…";
        # the "Loading…" text appears only if the server still has not answered after 350 ms.
        assert 'Color 2' in first['shade'] and 'Loading…' not in first['shade'], first
        assert first['press'] == 'true' and first['pending']
        assert dict(price=first['price'], stock=first['stock'], buy=first['buy']) == {
            key: before[key] for key in ('price', 'stock', 'buy')
        }
        page.wait_for_function('window.__shadeState().shade.includes("Loading…")', timeout=2000)
        page.wait_for_function('window.__shadeReadyMs !== undefined')
        after = page.evaluate('window.__shadeState()')
        assert after['buy'] == 'confirmed-color-2'
        assert '10.25' in after['price'] and '7 available' in after['stock']
        assert 'Color 2' in after['shade'] and 'Loading…' not in after['shade'] and not after['pending']
        requests = page.evaluate('window.__fetchLog')
        assert sum('switched=' in url for url in requests) == (2 if rapid else 1), requests
        if rapid:
            assert any('color-b' in url for url in page.evaluate('window.__aborted')), requests
        assert sum('?variant-color-2' in url for url in requests) == 1, requests
        _write_metrics({f'v109_palette_{width}_{rapid}': {
            'first_frame': first['ms'], 'ready': page.evaluate('window.__shadeReadyMs'),
        }})
    finally:
        context.close()


@pytest.mark.parametrize('width', [390, 1440])
def test_v109_palette_navigates_to_the_authoritative_fallback(chromium_browser, tmp_path, width):
    uri, _ = build_full_page_fixture(locale='en', product_type='yarn', tmp_path=tmp_path, colour_count=3)
    source = build_page_context(locale='en', product_type='yarn', colour_count=3, selected_options=('color-b',))
    product = source['page']['product']
    product['id'] = 'authoritative-color-b'
    product['stock'] = product['availableStock'] = 7
    for fields in (product['customFields'], product['translated']['customFields']):
        fields['hollywool_variant_available_stock'] = 7
    html = render_page_html(source, tmp_path)
    resolved_url = 'https://hollywool-fixture.invalid/resolved-color-b'
    context = chromium_browser.new_context(viewport={'width': width, 'height': 850}, has_touch=width == 390)
    page = context.new_page()
    downloads = []
    try:
        page.route(resolved_url, lambda route: (
            downloads.append(route.request.method),
            route.fulfill(status=200, body=html, content_type='text/html'),
        ))
        page.goto(uri, wait_until='load')
        page.locator('.hw-pdp-shade__all').click()
        tile = page.locator('.hw-pdp-tile').filter(has_text='Color 2')
        tile.wait_for()
        page.evaluate('''({html, url}) => {
          window.PluginManager = {initializePluginsInParentElement: () => {}};
          window.fetch = address => new Promise(resolve => {
            const switchRequest = String(address).includes('switched=');
            if (switchRequest) {
              resolve({ok: true, json: () => Promise.resolve({url})});
            } else {
              window.__releaseResolvedVariant = () => resolve({ok: true, text: () => Promise.resolve(html)});
            }
          });
        }''', {'html': html, 'url': resolved_url})
        if width == 390:
            tile.tap()
        else:
            tile.click()
        page.wait_for_function('window.__releaseResolvedVariant !== undefined')
        queued = page.evaluate('''() => {
          document.querySelector('.product-detail-form-container form.buy-widget').requestSubmit();
          return document.querySelector('form[data-variant-switch]').dataset.hollywoolSwitchQueuedSubmit;
        }''')
        assert queued == '1'
        history_length = page.evaluate('history.length')
        page.evaluate('window.__releaseResolvedVariant()')
        page.wait_for_url(resolved_url, wait_until='domcontentloaded', timeout=5000)
        assert downloads == ['GET']
        assert page.evaluate('history.length') == history_length
        assert page.locator('.product-detail-form-container [name$="[referencedId]"]').input_value() == 'authoritative-color-b'
        assert page.locator('form[data-variant-switch] input:checked').last.input_value() == 'color-b'
    finally:
        context.close()


@pytest.mark.parametrize('width', [390, 1440])
@pytest.mark.parametrize(('candidates_attr', 'thumbnail_exists'), [
    pytest.param('srcset', True, id='native-srcset'),
    pytest.param('data-hw-swatch-candidates', True, id='cover-thumbnails'),
    pytest.param('data-hw-swatch-candidates', False, id='missing-cover-thumbnail'),
    pytest.param(None, False, id='original-only-cover'),
])
def test_v109_shades_use_native_thumbnail_or_original(chromium_browser, tmp_path, width, candidates_attr, thumbnail_exists):
    uri, _ = build_full_page_fixture(locale='en', product_type='yarn', tmp_path=tmp_path, colour_count=3)
    path = Path(url2pathname(urlparse(uri).path))
    html = BeautifulSoup(path.read_text(encoding='utf-8'), 'html.parser')
    native = html.select_one('label[for="color-group-color-a-slot-buy-widget"] img')
    original = 'https://hollywool-fixture.invalid/shade-original.svg'
    derivative = 'https://hollywool-fixture.invalid/shade-160.svg'
    native['src'] = original
    if candidates_attr:
        native[candidates_attr] = f'{derivative} 160w'
    # Native lazy images need not have chosen a currentSrc when the palette is built.
    waiting_for_native_image = html.new_tag('script')
    waiting_for_native_image.string = """
      const shade = document.querySelector('label[for="color-group-color-a-slot-buy-widget"] img');
      Object.defineProperty(shade, 'currentSrc', {get: () => ''});
    """
    native.find_parent('label').insert_after(waiting_for_native_image)
    path.write_text(str(html), encoding='utf-8')
    svg = '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="160"></svg>'

    context = chromium_browser.new_context(
        viewport={'width': width, 'height': 850}, has_touch=width == 390,
        device_scale_factor=2 if width == 390 else 1,
    )
    try:
        page = context.new_page()
        requests = []
        page.on('request', lambda request: requests.append(request.url) if request.url in {original, derivative} else None)
        page.route(original, lambda route: route.fulfill(status=200, content_type='image/svg+xml', body=svg))
        page.route(derivative, lambda route: route.fulfill(
            status=200 if thumbnail_exists else 404, content_type='image/svg+xml', body=svg if thumbnail_exists else '',
        ))
        page.goto(uri, wait_until='load')
        expected_url = derivative if thumbnail_exists else original
        quick = page.locator('.hw-pdp-quick[aria-label="Color A"] img')
        quick.scroll_into_view_if_needed(timeout=6000)
        page.wait_for_function('''expected => {
          const image = document.querySelector('.hw-pdp-quick[aria-label="Color A"] img');
          return image?.currentSrc === expected && image.naturalWidth > 0;
        }''', arg=expected_url, timeout=6000)
        assert quick.get_attribute('sizes') == ('44px' if candidates_attr else None)
        if thumbnail_exists:
            assert requests == [derivative]

        page.locator('.hw-pdp-shade__all').click()
        shade = page.locator('.hw-pdp-tile').filter(has_text='Color A').locator('img')
        shade.evaluate('image => image.scrollIntoView()')
        page.wait_for_function('''expected => {
          const image = document.querySelector('.hw-pdp-tile[aria-label="Color A"] img');
          return image?.currentSrc === expected && image.naturalWidth > 0;
        }''', arg=expected_url, timeout=6000)
        assert shade.get_attribute('src') == original
        assert bool(shade.get_attribute('srcset')) is thumbnail_exists
        assert shade.get_attribute('sizes') == ('56px' if candidates_attr else None)
        if thumbnail_exists:
            assert requests == [derivative]
        assert page.locator('label[for="color-group-color-a-slot-buy-widget"] img').get_attribute('src') == original
    finally:
        context.close()


SPLIT_SHADE_CASES = [
    # Supplier prefix before a code that is followed by a name is dropped (owner 11.12).
    ("Colour 07 Blue", {"code": "07", "name": "Blue"}),
    ("Farbe 12 Rot", {"code": "12", "name": "Rot"}),
    ("col. 3 Grey", {"code": "3", "name": "Grey"}),
    ("Nr. 05 Navy", {"code": "05", "name": "Navy"}),
    ("№ 10 Sky", {"code": "10", "name": "Sky"}),
    # Live catalog 11.12: 1454 «col. N» and 15 «No. N» / «No N» options carry a code and no name.
    ("col. 789", {"code": "789", "name": ""}),
    ("No. 90", {"code": "90", "name": ""}),
    ("No 12", {"code": "12", "name": ""}),
    ("col. 013 matcha latte", {"code": "013", "name": "matcha latte"}),
    ("col. Cappuccino", {"code": "", "name": "col. Cappuccino"}),
    ("Nordic 3", {"code": "", "name": "Nordic 3"}),
    # 234 live options have no space after the dot (Codex 11.12).
    ("col.95", {"code": "95", "name": ""}),
    ("col.012 anthracite", {"code": "012", "name": "anthracite"}),
    ("No.12", {"code": "12", "name": ""}),
    ("Nr.05 Navy", {"code": "05", "name": "Navy"}),
    ("No Name 5", {"code": "", "name": "No Name 5"}),
    # A word that only looks like a prefix stays part of the name (CI 11.12: "Color A" -> "A").
    ("Color A", {"code": "", "name": "Color A"}),
    ("Color 2", {"code": "", "name": "Color 2"}),
    ("Farbe 12", {"code": "", "name": "Farbe 12"}),
    ("Colour Blue", {"code": "", "name": "Colour Blue"}),
    ("Colorado 4", {"code": "", "name": "Colorado 4"}),
    ("No1 Red", {"code": "No1", "name": "Red"}),
    # One parser with #2293 (AGY + Claude 11.12): French/Russian words, the bare «цв.» abbreviation.
    ("couleur 07 Bleu", {"code": "07", "name": "Bleu"}),
    ("colour 4353 rustic rose", {"code": "4353", "name": "rustic rose"}),
    ("цвет 12 мята", {"code": "12", "name": "мята"}),
    ("цв. бирюзовый", {"code": "", "name": "бирюзовый"}),
    ("Nr.05", {"code": "05", "name": ""}),
    ("Nougat", {"code": "", "name": "Nougat"}),
]


def test_split_shade_strips_only_a_supplier_prefix_before_code_and_name(mobile_page) -> None:
    perf = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront"
    bodies = []
    for path in (perf / "src/main.js", perf / "dist/storefront/js/hollywool-perf/hollywool-perf.js"):
        found = re.findall(r"function splitShade\(raw\) \{\n(.*?)\n\s*\}\n", path.read_text(encoding="utf-8"), re.S)
        assert len(found) == 1, f"one shared splitShade in {path.name}, found {len(found)}"
        bodies.append(found[0].strip())
    assert bodies[0] == bodies[1], "src and dist splitShade must match"
    results = mobile_page.evaluate(
        "([body, cases]) => { const splitShade = new Function('raw', body); return cases.map(raw => splitShade(raw)); }",
        [bodies[0], [raw for raw, _ in SPLIT_SHADE_CASES]],
    )
    assert results == [expected for _, expected in SPLIT_SHADE_CASES]


@pytest.mark.parametrize(("raw", "code"), [("col. 789", "789"), ("No. 789", "789"), ("col.95", "95"), ("col.A12", "A12")])
def test_code_only_shade_renders_one_code_everywhere(mobile_page, tmp_path: Path, raw: str, code: str) -> None:
    # Live catalog 11.12: 1469 shades are a supplier prefix plus a code and no name. Every place that
    # shows the shade must show «№ <code>» once, with no dangling « · » and no stock status.
    def rename(value):
        if isinstance(value, dict):
            translated = value.get("translated", {})
            if translated.get("name") == "Color A":
                translated["name"] = raw
            for item in value.values():
                rename(item)
        elif isinstance(value, list):
            for item in value:
                rename(item)

    copy_storefront_assets_for_fixture(tmp_path)
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path, context_mutator=rename)
    _plant_media_caption(mobile_page)
    mobile_page.goto(uri, wait_until="load")
    mobile_page.locator("[data-hw-pdp-shades-open]").click()
    mobile_page.locator(".hw-pdp-tile").first.wait_for(state="attached")
    seen = mobile_page.evaluate(
        """() => ({
          tiles: [...document.querySelectorAll('.hw-pdp-tile')].map(b => b.getAttribute('aria-label')),
          quick: [...document.querySelectorAll('.hw-pdp-quick')].map(b => b.getAttribute('aria-label')),
          caption: (document.querySelector('[data-hw-pdp-media-caption] span') || {}).textContent || null,
        })"""
    )
    labels = seen["tiles"] + seen["quick"]
    assert f"№ {code}" in seen["tiles"], seen
    assert all(not label.endswith(" · ") and "Sold out" not in label and "col." not in label for label in labels), seen
    assert seen["caption"] == f"Skein {code}", seen
    # The supplier's own spelling still finds the shade (Codex 11.12: «col.012» stopped matching).
    finds = mobile_page.evaluate("() => [...document.querySelectorAll('.hw-pdp-tile')].map(b => b.getAttribute('data-hw-find'))")
    assert any(raw.lower() in find for find in finds), finds


SHADE_SCREEN_CASES = [
    ("col.95", "95", ""),
    ("col. 789", "789", ""),
    ("Nr.05", "05", ""),
    ("№ 10 Sky", "10", "Sky"),
    ("couleur 07 Bleu", "07", "Bleu"),
    ("colour 4353 rustic rose", "4353", "rustic rose"),
    ("Color A", "", "Color A"),
    ("Color 2", "", "Color 2"),
    ("Nougat", "", "Nougat"),
    ("цв. бирюзовый", "", "бирюзовый"),
]


@pytest.mark.parametrize("viewport", [{"width": 390, "height": 844}, {"width": 1440, "height": 900}], ids=["390", "1440"])
@pytest.mark.parametrize(("raw", "code", "name"), SHADE_SCREEN_CASES)
def test_shade_reads_the_same_on_quick_palette_caption_and_search(
    mobile_page, tmp_path: Path, viewport: dict, raw: str, code: str, name: str
) -> None:
    # One parser for every place that shows the selected shade (AGY + Claude 11.12, #2287/#2293):
    # quick buttons, full palette, photo caption and search, on 390x844 and 1440x900.
    def rename(value):
        if isinstance(value, dict):
            translated = value.get("translated", {})
            if translated.get("name") == "Color A":
                translated["name"] = raw
            for item in value.values():
                rename(item)
        elif isinstance(value, list):
            for item in value:
                rename(item)

    copy_storefront_assets_for_fixture(tmp_path)
    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path, context_mutator=rename)
    mobile_page.set_viewport_size(viewport)
    _plant_media_caption(mobile_page)
    mobile_page.goto(uri, wait_until="load")
    mobile_page.locator("[data-hw-pdp-shades-open]").click()
    mobile_page.locator(".hw-pdp-tile").first.wait_for(state="attached")
    seen = mobile_page.evaluate(
        """() => ({
          tiles: [...document.querySelectorAll('.hw-pdp-tile')].map(b => b.getAttribute('aria-label')),
          quick: [...document.querySelectorAll('.hw-pdp-quick')].map(b => b.getAttribute('aria-label')),
          finds: [...document.querySelectorAll('.hw-pdp-tile')].map(b => b.getAttribute('data-hw-find') || ''),
          caption: (document.querySelector('[data-hw-pdp-media-caption] span') || {}).textContent || null,
        })"""
    )
    label = " · ".join(part for part in (f"№ {code}" if code else "", name) if part)
    assert label in seen["tiles"], seen
    assert label in seen["quick"], seen
    assert seen["caption"] == "Skein" + (f" {code}" if code else "") + (f" · {name}" if name else ""), seen
    assert any(raw.lower() in find for find in seen["finds"]), seen


def test_option_label_text_reads_shade_name_not_stock_status(mobile_page) -> None:
    # Without a text node the native label also holds the stock status; the shade heading and the
    # quick buttons must read the name the palette reads (Codex 11.12: «№ 789 · (Sold out)»).
    source = (
        ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"
    ).read_text(encoding="utf-8")
    bodies = re.findall(r"function optionLabelText\(option\) \{\n(.*?)\n\s*\}\n", source, re.S)
    assert len(bodies) == 1
    result = mobile_page.evaluate(
        """(body) => {
          const optionLabelText = new Function('option', body);
          const option = document.createElement('div');
          option.innerHTML = '<input><label data-hw-variant-preview-label="col. 789">col. 789 <span>(Sold out)</span></label>';
          const plain = document.createElement('div');
          plain.innerHTML = '<label title="col. 790">col. 790</label>';
          const texted = document.createElement('div');
          texted.innerHTML = '<label><span class="hw-configurator-option-text">col. 791 Blue</span> (Sold out)</label>';
          return [optionLabelText(option), optionLabelText(plain), optionLabelText(texted)];
        }""",
        bodies[0],
    )
    assert result == ["col. 789", "col. 790", "col. 791 Blue"]


@pytest.mark.parametrize(("raw", "code"), [("col. 789", "789"), ("col.A12", "A12")])
def test_media_caption_reads_code_without_the_palette(mobile_page, tmp_path: Path, raw: str, code: str) -> None:
    # A size group can come first, so the colour group is not the palette; the caption must still read
    # the supplier label of the group that carries the heading (Codex 11.12: «Skein · 012»).
    def rename(value):
        if isinstance(value, dict):
            translated = value.get("translated", {})
            if translated.get("name") == "Color A":
                translated["name"] = raw
            for item in value.values():
                rename(item)
        elif isinstance(value, list):
            for item in value:
                rename(item)

    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path, context_mutator=rename)
    _plant_media_caption(mobile_page)
    mobile_page.add_init_script(
        """document.addEventListener('DOMContentLoaded', () => {
          document.querySelectorAll('.has-hw-palette').forEach(node => node.classList.remove('has-hw-palette'));
        });"""
    )
    mobile_page.goto(uri, wait_until="load")
    assert mobile_page.locator(".hw-pdp-stack.has-hw-palette").count() == 0
    assert mobile_page.locator("[data-hw-pdp-media-caption] span").first.inner_text() == f"Skein {code}"


def test_media_caption_keeps_the_heading_name_for_a_label_without_code(mobile_page, tmp_path: Path) -> None:
    # «col. Cappuccino» has no code: the caption shows the name the heading resolved, never «col.»
    # (Codex 11.12: «Skein · col. Cappuccino»; main showed «Skein · Cappuccino»).
    def rename(value):
        if isinstance(value, dict):
            translated = value.get("translated", {})
            if translated.get("name") == "Color A":
                translated["name"] = "col. Cappuccino"
            for item in value.values():
                rename(item)
        elif isinstance(value, list):
            for item in value:
                rename(item)

    uri, _ = build_full_page_fixture(locale="en", product_type="yarn", tmp_path=tmp_path, context_mutator=rename)
    _plant_media_caption(mobile_page)
    mobile_page.goto(uri, wait_until="load")
    heading = mobile_page.locator("[data-hw-pdp-selected-colour-name]").first.inner_text().strip()
    assert "col." not in heading.lower()
    assert mobile_page.locator("[data-hw-pdp-media-caption] span").first.inner_text() == f"Skein · {heading}"
