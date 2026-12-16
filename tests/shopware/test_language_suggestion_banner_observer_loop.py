"""09.10: the language-suggestion bannerObserver must not re-fire itself.

classList.remove() on an absent class still rewrites the `class` attribute and
queues a mutation record. The observer watches `class` on the whole body, so an
unguarded remove() while the consent banner is visible is an endless microtask
loop: the PDP never reached `load` in Chromium and WebKit.
"""

from __future__ import annotations

import re
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
STOREFRONT = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront"
BUNDLES = [
    STOREFRONT / "src/main.js",
    STOREFRONT / "dist/storefront/js/hollywool-perf/hollywool-perf.js",
]


def _observer_body(source: str) -> str:
    start = source.index("var bannerObserver = new MutationObserver(function () {")
    return source[start : source.index("bannerObserver.observe(", start)]


@pytest.mark.parametrize("bundle", BUNDLES, ids=["src", "dist"])
def test_banner_observer_mutates_class_only_on_real_change(bundle: Path) -> None:
    body = _observer_body(bundle.read_text(encoding="utf-8"))
    removes = re.findall(r"^(.*)\n\s*panel\.classList\.remove\('is-hw-ls-visible'\)", body, re.M)
    adds = re.findall(r"^(.*)\n\s*panel\.classList\.add\('is-hw-ls-visible'\)", body, re.M)
    assert removes and adds, body
    for guard in removes:
        assert "panel.classList.contains('is-hw-ls-visible')" in guard, guard
        assert "!panel.classList.contains" not in guard, guard
    for guard in adds:
        assert "!panel.classList.contains('is-hw-ls-visible')" in guard, guard


def test_src_and_dist_stay_a_pair() -> None:
    src, dist = (p.read_text(encoding="utf-8") for p in BUNDLES)
    assert _observer_body(src) == _observer_body(dist)


PAGE = """<!doctype html><html lang="de-DE"><head><meta charset="utf-8">
<link rel="alternate" hreflang="en-GB" href="http://hw.test/en/"></head><body>
<div class="cookie-permission-container" style="display:none;height:80px">cookie</div>
<script>window.hwI18n = new Proxy({}, {get: () => new Proxy({}, {get: () => ''})});</script>
<script src="/perf.js"></script></body></html>"""


def test_page_stays_responsive_while_consent_banner_is_visible() -> None:
    """Real bundle in a real browser: show the panel, then the consent banner.
    With the loop the main thread never yields and the timer below never fires."""
    try:
        from playwright.sync_api import TimeoutError as PlaywrightTimeout
        from playwright.sync_api import sync_playwright
    except ImportError as exc:
        pytest.skip(f"playwright missing: {exc}")

    bundle = BUNDLES[1].read_text(encoding="utf-8")
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        try:
            page = browser.new_context(locale="en-GB", viewport={"width": 390, "height": 844}).new_page()
            page.route("http://hw.test/de/", lambda r: r.fulfill(content_type="text/html", body=PAGE))
            page.route("http://hw.test/perf.js", lambda r: r.fulfill(content_type="application/javascript", body=bundle))
            page.route("**/hollywool/locale-suggestion", lambda r: r.fulfill(json={"country": "GB"}))
            page.goto("http://hw.test/de/", wait_until="load")
            page.wait_for_selector(".hw-ls.is-hw-ls-visible", state="attached", timeout=10000)

            # The listener is armed before the page timer starts (no race), and
            # its timeout is client-side: it fires even when the page's main
            # thread never yields again.
            def tick_after(js: str, what: str) -> None:
                try:
                    with page.expect_console_message(lambda m: m.text == "hw-tick", timeout=5000):
                        page.evaluate(js)
                except PlaywrightTimeout:
                    pytest.fail(f"main thread hung after the consent banner {what} (observer loop)")

            tick_after(
                """() => setTimeout(() => {
                  document.querySelector('.cookie-permission-container').style.display = 'block';
                  setTimeout(() => console.log('hw-tick'), 50);
                }, 0)""",
                "appeared",
            )
            panel_visible = "document.querySelector('.hw-ls').classList.contains('is-hw-ls-visible')"
            assert page.evaluate(panel_visible) is False

            tick_after(
                """() => setTimeout(() => {
                  document.querySelector('.cookie-permission-container').style.display = 'none';
                  setTimeout(() => console.log('hw-tick'), 50);
                }, 0)""",
                "closed",
            )
            assert page.evaluate(panel_visible) is True
        finally:
            browser.close()
