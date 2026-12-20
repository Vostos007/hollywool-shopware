"""Measure the mobile CMS introduction before any storefront script is available."""

from pathlib import Path

import pytest

from tests.shopware.test_category_more_twig import render


ROOT = Path(__file__).resolve().parents[2]
STORE = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src"


@pytest.fixture(scope="module")
def browser():
    playwright = pytest.importorskip("playwright.sync_api")
    with playwright.sync_playwright() as pw:
        chromium = pw.chromium.launch()
        yield chromium
        chromium.close()


def intro_css() -> str:
    """Use the authored rules without the unrelated parts of the storefront bundle."""
    scss = (STORE / "scss/base.scss").read_text(encoding="utf-8")
    start = scss.index(".hw-mobile-category-intro > details")
    after = scss.index(".header-search-form.is-hollywool-fast-search-open::before", start)
    return scss[start:after] + "}"


@pytest.mark.parametrize("width", [390, 1440])
def test_category_intro_is_readable_and_operable_without_javascript(browser, tmp_path, width):
    context = browser.new_context(viewport={"width": width, "height": 900}, java_script_enabled=False)
    page = context.new_page()
    content = "<h1>Knitting patterns</h1><p>" + "Patterns for every season. " * 22 + "</p>"
    html = render(content, tmp_path, route="frontend.navigation.page", listing=1)
    page.set_content(f"<style>{intro_css()}</style>{html}<div id='listing'>Products</div>")
    disclosure = page.locator(".hw-mobile-category-intro__toggle")
    intro = page.locator(".hw-mobile-category-intro__content")
    height = intro.bounding_box()["height"]
    if width == 390:
        assert height == 96
        assert disclosure.is_visible()
        assert disclosure.inner_text().strip() == "Show more"
        disclosure.press("Enter")
        assert intro.bounding_box()["height"] > height
        assert disclosure.inner_text().strip() == "Show less"
        disclosure.press("Space")
        assert intro.bounding_box()["height"] == height
    else:
        assert not disclosure.is_visible()
        assert height > 96
    context.close()

def test_delayed_storefront_bundle_does_not_move_mobile_products(browser, tmp_path):
    page = browser.new_page(viewport={"width": 390, "height": 900})
    content = "<h1>Patterns</h1><p>" + "Find your next knitting project. " * 36 + "</p>"
    html = render(content, tmp_path, route="frontend.navigation.page", listing=1)
    page.set_content(f"""
        <style>{intro_css()}</style>
        <body class="is-ctl-navigation">
            <section class="cms-section">
                <div class="cms-block cms-block-image-text">{html}</div>
                <div class="cms-block"><div class="cms-element-product-listing">Products</div></div>
            </section>
        </body>
    """)
    listing = page.locator(".cms-element-product-listing")
    before = listing.bounding_box()["y"]
    page.evaluate("window.hwI18n = new Proxy({}, { get: () => ({}) })")
    page.add_script_tag(path=STORE / "main.js")
    details = page.locator(".hw-mobile-category-intro > details")
    details.locator("summary").wait_for(state="visible")
    page.wait_for_function(
        "document.querySelector('.hw-mobile-category-intro > details').dataset.hwIntroBound === '1'"
    )
    assert listing.bounding_box()["y"] == before
    assert details.get_attribute("open") is None
    page.close()
