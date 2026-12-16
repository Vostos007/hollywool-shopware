"""Exercise the V109 drawer through Shopware's listing and history boundaries."""

import re
from pathlib import Path

import pytest

THEME_VIEWS = (
    Path(__file__).resolve().parents[2]
    / "theme-project/HollywoolTheme/src/Resources/views"
)
SCRIPT = THEME_VIEWS / "storefront/component/listing/filter/hw-mobile-filter-draft-script.html.twig"

PAGE = """
<button class="hw-listing-filter-open" data-off-canvas-filter="true">Filters</button>
<main data-hw-listing-total="613">613</main>
<div data-outside>Outside the listing</div>
<div data-off-canvas-filter-content="true">
  <button class="js-offcanvas-close">Close</button>
  <input type="checkbox" aria-label="Sandnes Garn">
</div>
<template id="hw-mobile-filter-draft">
  <button data-hw-filter-cancel>Cancel</button>
  <button data-hw-filter-apply data-count-label="Show %count% products">Show products</button>
  <p data-hw-filter-status data-count-label="%count% products" data-loading-label="Counting"
     data-error-label="Try again" data-empty-label="No products"></p>
</template>
<script>
const opener = document.querySelector('button');
const source = document.querySelector('[data-off-canvas-filter-content]');
const listing = {
    el: document.body,
    options: {dataUrl: '/widget', params: {}},
    _registry: [],
    _fetchValuesOfRegisteredFilters() {
        const selector = '[data-off-canvas-filter-content] input, .offcanvas-filter input';
        const selected = [...document.querySelectorAll(selector)].some(input => input.checked);
        return selected ? {manufacturer: 'sandnes', p: 3} : {p: 3};
    },
    _mapFilters(values) { return values; },
    _buildUrl(path, params) { return path + '?' + params; },
    _buildRequest(pushHistory, overrides) {
        const values = this._fetchValuesOfRegisteredFilters();
        const params = new URLSearchParams({...values, ...overrides});
        history.pushState({}, '', '/catalog?' + params);
        window.commits++;
        const render = () => {
            const result = document.querySelector('main');
            result.textContent = params.has('manufacturer') ? '39' : '613';
            result.dataset.hwListingTotal = result.textContent;
            const oldOpener = this.el.querySelector('.hw-listing-filter-open');
            oldOpener.replaceWith(oldOpener.cloneNode(true));
            this.el.dispatchEvent(new CustomEvent('Listing/afterRenderResponse'));
        };
        if (window.deferListing) window.completeListing = render;
        else render();
    }
};
window.commits = 0;
window.PluginManager = {getPluginInstances: () => [listing]};
opener.onclick = () => {
    const drawer = document.createElement('section');
    drawer.className = 'offcanvas-filter';
    drawer.innerHTML = source.innerHTML;
    source.innerHTML = '';
    document.body.append(drawer);
    drawer.onchange = () => listing._buildRequest();
    history.pushState('offcanvas-open', '');
    window.addEventListener('popstate', () => {
        drawer.remove();
        opener.focus();
        const detail = {offCanvasContent: [drawer]};
        document.dispatchEvent(new CustomEvent('onCloseOffcanvas', {detail}));
        source.innerHTML = drawer.innerHTML;
    }, {once: true});
};
</script>
"""


def test_listing_includes_mobile_draft_from_its_theme() -> None:
    listing = (THEME_VIEWS / "storefront/component/product/listing.html.twig").read_text(encoding="utf-8")
    assert f"{{% sw_include '@HollywoolTheme/{SCRIPT.relative_to(THEME_VIEWS).as_posix()}' %}}" in listing
    assert SCRIPT.is_file()


@pytest.mark.parametrize("completion", ("before-close", "after-close", "after-outside-click"))
@pytest.mark.parametrize("previous_history_state", (None, "offcanvas-open"))
def test_mobile_preview_does_not_commit_until_apply(completion: str, previous_history_state: str | None) -> None:
    playwright = pytest.importorskip("playwright.sync_api")
    script = SCRIPT.read_text(encoding="utf-8").split("\n", 1)[1]
    with playwright.sync_playwright() as runtime:
        try:
            browser = runtime.chromium.launch()
        except playwright.Error:
            pytest.skip("Chromium is unavailable")
        with browser:
            page = browser.new_page(viewport={"width": 390, "height": 844})
            page.route(
                "https://store.test/catalog",
                lambda route: route.fulfill(body=PAGE + script, content_type="text/html"),
            )
            page.route(
                re.compile(r"https://store\.test/widget\?.*"),
                lambda route: route.fulfill(
                    body='<span data-hw-listing-total="39"></span>', content_type="text/html"
                ),
            )
            page.goto("https://store.test/catalog")
            if previous_history_state:
                # The native mobile catalog can leave its entry after closing with X.
                page.evaluate("state => history.pushState(state, '')", previous_history_state)
            if completion != "before-close":
                page.evaluate("window.deferListing = true")
            drawer = page.locator(".offcanvas-filter")
            apply = drawer.locator("[data-hw-filter-apply]")
            brand = drawer.get_by_role("checkbox", name="Sandnes Garn")
            for action in (
                ".js-offcanvas-close",
                "[data-hw-filter-cancel]",
                None,
                "[data-hw-filter-apply]",
            ):
                page.get_by_role("button", name="Filters").click()
                playwright.expect(apply).to_have_text("Show 613 products")
                playwright.expect(brand).not_to_be_checked()
                brand.check()
                playwright.expect(apply).to_have_text("Show 39 products")
                assert page.url == "https://store.test/catalog"
                assert page.locator("main").inner_text() == "613"
                assert page.evaluate("window.commits") == 0
                if action:
                    drawer.locator(action).click()
                else:
                    page.go_back()
                playwright.expect(drawer).to_have_count(0)
                if action != "[data-hw-filter-apply]":
                    assert page.evaluate("history.state") == previous_history_state
            if completion == "after-outside-click":
                page.locator("[data-outside]").click()
            if completion != "before-close":
                page.evaluate("window.completeListing()")
            assert page.evaluate("window.commits") == 1
            assert page.url == "https://store.test/catalog?manufacturer=sandnes&p=1"
            assert page.locator("main").inner_text() == "39"
            if completion == "after-outside-click":
                assert page.evaluate("document.activeElement === document.body")
            else:
                playwright.expect(page.get_by_role("button", name="Filters")).to_be_focused()
