"""Render Kits form with and without a linked PDF and accessory roles."""

import json
import os
import re
import subprocess
from pathlib import Path
from urllib.parse import parse_qs

import pytest
from bs4 import BeautifulSoup
from playwright.sync_api import expect, sync_playwright
from test_kit_color_picker import (
    BUNDLE,
    LOCALES,
    TEXT_PROBE,
    _kit,
    _multipart,
    _open,
    _page,
    _render,
)

ROOT = Path(__file__).resolve().parents[2]
TWIG = ROOT / (
    "shopware/custom/plugins/HollywoolKnittingKits"
    "/src/Resources/views/storefront/page/kit/index.html.twig"
)
AUTOLOAD = Path(__file__).with_name("pdp_v2_render") / "autoload_twig.php"
RENDER = r"""
require $argv[1];
$read = static fn ($path) => str_replace(
    ['{% sw_extends', '{% sw_include'], ['{% extends', '{% include'], file_get_contents($path)
);
$templates = [
    'kit' => $read($argv[2]),
    '@Storefront/storefront/base.html.twig' => '{% block base_content %}{% endblock %}',
    '@Storefront/storefront/utilities/alert.html.twig' => '<div role="alert">{{ content }}</div>',
];
foreach (glob(dirname($argv[2]) . '/_*.html.twig') as $partial) {
    $name = '@HollywoolKnittingKits/storefront/page/kit/' . basename($partial);
    $templates[$name] = $read($partial);
}
$loader = new Twig\Loader\ArrayLoader($templates);
$twig = new Twig\Environment($loader);
foreach (['trans', 'sw_sanitize', 'currency', 'sw_encode_media_url'] as $name) {
    $twig->addFilter(new Twig\TwigFilter($name, static fn ($value) => $value));
}
foreach (['asset', 'config', 'seoUrl', 'hollywool_shipping_estimate_weight'] as $name) {
    $twig->addFunction(new Twig\TwigFunction($name, static fn () => null));
}
$twig->addFunction(new Twig\TwigFunction('path', static fn ($route, array $params = []) => '/' . $route . '?' . http_build_query($params)));
$roles = [['key' => 'main', 'kind' => 'yarn', 'options' => []]];
if ($argv[3] === 'with-accessories') {
    $roles[] = ['key' => 'needles', 'kind' => 'needle', 'optional' => true, 'options' => []];
}
echo $twig->render('kit', [
    'context' => ['customer' => match ($argv[8] ?? '') {
        'signed-in' => ['guest' => false],
        'guest' => ['guest' => true],
        default => null,
    }],
    'kitPosted' => $argv[4] === 'selected',
    'kitErrorCode' => $argv[7] ?? null,
    'kit' => [
        'patternKey' => 'example-kit',
        'pattern' => $argv[5] === 'linked' ? [
            'id' => str_repeat('a', 32),
            'translated' => ['name' => 'Example PDF'],
            'calculatedPrice' => ['unitPrice' => 6],
        ] : null,
        'patternAvailability' => $argv[5] === 'unavailable' ? 'unavailable' : null,
        'roles' => $roles,
        'selection' => ['main' => 'green'],
        'presentation' => ['guide' => []],
        'recipe' => ['recipeKey' => 'size-s'],
        'total' => 12,
        'includePattern' => $argv[4] === 'selected',
        'buyable' => $argv[6] === 'buyable',
    ],
]);
"""


@pytest.mark.parametrize(
    ("accessories", "selection", "linked", "buyable"),
    [
        ("yarn-only", "unselected", "linked", "buyable"),
        ("yarn-only", "selected", "linked", "buyable"),
        ("with-accessories", "selected", "linked", "buyable"),
        ("yarn-only", "unselected", "unlinked", "buyable"),
        ("with-accessories", "unselected", "linked", "unavailable"),
        ("with-accessories", "selected", "linked", "unavailable"),
    ],
)
def test_pdf_purchase_inputs_in_kit_form(
    accessories: str, selection: str, linked: str, buyable: str,
) -> None:
    result = subprocess.run(
        ["php", "-r", RENDER, str(AUTOLOAD), str(TWIG), accessories, selection, linked, buyable],
        check=True,
        capture_output=True,
        text=True,
        timeout=30,
    )
    form = BeautifulSoup(result.stdout, "html.parser").select_one("form[data-hw-kit-form]")
    assert form is not None
    checkbox = form.select_one('input[type="checkbox"][name="pdf"]')
    hidden = form.select_one('input[type="hidden"][name="pdfid"]')
    add = form.select_one('button[name="intent"][value="add"]')
    assert add.has_attr("disabled") == (buyable == "unavailable")
    pending = linked == "linked" and selection == "unselected"
    assert (add.get("aria-disabled") == "true") == (pending and buyable == "buyable")
    if buyable == "unavailable":
        assert add.get("aria-describedby") == "hwk-unavailable"
    if linked == "linked":
        assert checkbox is not None
        assert checkbox["value"] == "1"
        assert checkbox.has_attr("checked") == (selection == "selected")
        assert hidden is not None and hidden["value"] == "a" * 32
        assert len(form.select('input[name="pdf"]')) == 1
        assert len(form.select('input[name="pdfid"]')) == 1
        step = checkbox.find_parent("section")
        assert step.select_one(".hwk__step-head .hwk__step-num").get_text(strip=True) == "3"
        assert step.select_one(".hwk__step-hint").get_text(strip=True) == "hwKit.pdfHelp"
        assert form.select_one("#hwk-pdf-hint").has_attr("hidden") == (selection == "selected")
    else:
        assert checkbox is None and hidden is None
    assert (form.select_one('input[name="role[needles]"]') is not None) == (
        accessories == "with-accessories"
    )
    assert form.select_one('button[name="intent"][value="recalc"]') is not None


@pytest.mark.parametrize(
    ("pattern", "intent", "error", "adds"),
    [
        ("unselected", "add", "pattern_required", False),
        ("unlinked", "add", None, True),
        ("selected", "add", None, True),
        ("owned", "add", None, True),
        ("in-cart", "add", None, True),
        ("other-size", "add", None, True),
        ("forged", "add", "pattern_required", False),
        ("owned-stale-checkbox", "add", "selection_changed", False),
        ("cart-stale-checkbox", "add", "cart_changed", False),
        ("cart-removed", "add", "cart_changed", False),
        ("unavailable", "add", "pattern_unavailable", False),
        ("repeat", "add", None, True),
        ("unselected", "match", None, False),
        ("unselected", "recalc", None, False),
    ],
)
def test_storefront_post_checks_pdf_before_calling_cart(
    pattern: str, intent: str, error: str | None, adds: bool,
) -> None:
    fixture = Path(__file__).with_name("kit_pdf_add_runtime.php")
    result = subprocess.run(
        ["php", str(fixture), pattern, intent], check=True, capture_output=True,
        text=True, timeout=30,
    )
    response = json.loads(result.stdout)
    roles = {"main": "green", "contrast": "orange"}
    assert response["error"] == error
    pattern_id = "pattern-id" if pattern in ("selected", "repeat") else None
    size = "size-l" if pattern == "other-size" else "size-m"
    assert response["cartCalls"] == ([[size, roles, pattern_id]] if adds else [])
    if adds:
        assert response["redirect"] == "frontend.checkout.cart.page"
    else:
        assert response["size"] == size
        assert response["selection"] == roles
        assert response["cacheControl"] == "private, no-store"


@pytest.mark.parametrize("pattern,availability", [("owned", "purchased"), ("in-cart", "cart")])
def test_pattern_availability_and_cache_headers_match_between_page_and_recalc(pattern, availability):
    fixture = Path(__file__).with_name("kit_pdf_add_runtime.php")
    responses = []
    for action in ("page", "recalc"):
        output = subprocess.check_output(["php", str(fixture), pattern, "recalc", action], text=True, timeout=30)
        responses.append(json.loads(output))
    assert responses[0] == responses[1]
    assert responses[0]["availability"] == availability and responses[0]["total"] == 12
    assert responses[0]["cacheControl"] == "private, no-store"


def test_plain_post_shows_pattern_required_by_the_checkbox() -> None:
    result = subprocess.run(
        [
            "php", "-r", RENDER, str(AUTOLOAD), str(TWIG), "yarn-only", "unselected", "linked",
            "buyable", "pattern_required",
        ],
        check=True, capture_output=True, text=True, timeout=30,
    )
    html = BeautifulSoup(result.stdout, "html.parser")
    message = html.select_one("#hwk-pdf-message")
    assert message.get_text(strip=True) == "hwKit.error.pattern_required"
    assert not message.has_attr("hidden")
    assert "hwk-pdf-message" in html.select_one('input[name="pdf"]')["aria-describedby"].split()


def _render_pdf_post(state, error="", account=""):
    output = subprocess.check_output(
        ["php", "-r", RENDER, str(AUTOLOAD), str(TWIG), "yarn-only", "unselected",
         state, "buyable", error, account],
        text=True, timeout=30,
    )
    return BeautifulSoup(output, "html.parser")


def test_plain_post_links_top_error_to_pdf_step():
    html = _render_pdf_post("linked", "pattern_required")
    link = html.select_one('[data-hw-kit-error-region] a[href="#hwk-pdf-step"]')
    assert link.get_text(strip=True) == "hwKit.error.pattern_required"
    assert html.select_one(link["href"]) is not None


def test_unavailable_linked_pdf_disables_add_and_explains_why():
    html = _render_pdf_post("unavailable")
    assert html.select_one("#hwk-pdf-unavailable").get_text(strip=True) == "hwKit.error.pattern_unavailable"
    assert html.select_one('button[value="add"][disabled]')["aria-describedby"] == "hwk-pdf-unavailable"
    assert html.select_one('input[name="pdf"]') is None


@pytest.mark.parametrize("account", ["anonymous", "guest", "signed-in"])
def test_pdf_sign_in_returns_to_same_kit_and_selection(account):
    html = _render_pdf_post("linked", account=account)
    link = html.select_one("#hwk-pdf-step a[href^='/frontend.account.login.page?']")
    if account == "signed-in":
        assert link is None
        return
    assert link is not None
    params = parse_qs(link["href"].split("?", 1)[1])
    assert params["redirectTo"] == ["frontend.hollywool.kit.page"]
    assert json.loads(params["redirectParameters"][0]) == {
        "patternKey": "example-kit", "size": "size-s", "role": {"main": "green"},
    }


@pytest.mark.parametrize(("account", "action", "method", "destination", "anonymous"), [
    ("guest", "frontend.account.login.page", "GET", "frontend.hollywool.kit.page", True),
    ("guest", "frontend.account.login.page", "POST", "frontend.hollywool.kit.page", True),
    ("guest", "frontend.account.login", "POST", "frontend.hollywool.kit.page", False),
    ("guest", "frontend.account.login.page", "GET", "frontend.account.home.page", False),
    ("registered", "frontend.account.login.page", "GET", "frontend.hollywool.kit.page", False),
])
def test_native_login_page_can_render_for_a_checkout_guest(account, action, method, destination, anonymous):
    script = Path(__file__).with_name("kit_guest_login_runtime.php")
    response = json.loads(subprocess.check_output(
        ["php", str(script), account, action, method, destination], text=True, timeout=30,
    ))
    assert response["rendersAsAnonymous"] == anonymous
    assert response["sessionUnchanged"]
    if anonymous:
        assert response["redirectTo"] == destination
        assert json.loads(response["redirectParameters"]) == {"patternKey": "sample", "size": "kit-m"}


ADD = 'button[name="intent"][value="add"]'
PDF = 'input[name="pdf"]'


def _pdf_kit(selected=False, needles=False, size="M", matched=False, buyable=True) -> dict:
    photo = f"{BUNDLE}kit-fit/tundra-sweater/textile.webp"
    gallery = [{"id": "tundra", "thumbnails": [{"width": 600, "url": photo}]}]
    kit = _kit(
        roles=[("main", 5)], sizes=("M", "L"), current=size, buyable=buyable, gallery=gallery,
    )
    kit.update(
        pattern={
            "id": "a" * 32, "translated": {"name": "Tundra"}, "calculatedPrice": {"unitPrice": 6},
        },
        includePattern=selected,
        total=120 + (6 if selected else 0) + (9 if matched else 0),
        presets=[{"label": "Pini", "roles": {"main": "v03"}}],
    )
    if needles:
        kit["matchExtra"] = 0 if matched else 9
        kit["roles"].append({
            "key": "needles", "kind": "needle", "optional": True,
            "needleMm": 4.5, "needleLength": 60,
            "options": [{"id": "n1", "selected": matched, "selectable": True, "linePrice": 9,
                         "product": {"translated": {"name": "Addi 4.5 mm"}}}],
        })
        if matched:
            kit["selection"]["needles"] = "n1"
    return kit


@pytest.fixture(scope="module")
def pdf_playwright():
    with sync_playwright() as p:
        yield p


@pytest.fixture(scope="module")
def pdf_browser(pdf_playwright):
    browser = pdf_playwright.chromium.launch()
    yield browser
    browser.close()


def _capture(page, locale, width, needles, state):
    folder = os.environ.get("KIT_PDF_SCREENSHOTS")
    if folder:
        if state == "1-before":
            page.locator("#hwk-pdf-step").evaluate(
                "step => window.scrollBy(0, step.getBoundingClientRect().top - 100)",
            )
        format_name = "needles" if needles else "pdf"
        image_path = Path(folder) / f"{locale}-{width}-{format_name}-{state}.png"
        page.screenshot(path=str(image_path))


def _assert_pdf_layout(page):
    layout = page.evaluate(TEXT_PROBE, "#hwk-pdf-step, .hwk__dock")
    assert not layout["hits"] and not layout["over"], layout
    assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth")
    step = page.locator("#hwk-pdf-step")
    frame = step.bounding_box()
    row = step.locator(".hwk__check")
    assert row.bounding_box()["height"] >= 44
    for control in step.locator(".hwk__check, .hwk__match, .hwk__addon-toggle").all():
        bounds = control.bounding_box()
        assert bounds["x"] + bounds["width"] <= frame["x"] + frame["width"], bounds


@pytest.mark.parametrize("locale", LOCALES)
@pytest.mark.parametrize("width", (390, 1440))
@pytest.mark.parametrize("needles", (False, True), ids=("pdf", "needles"))
def test_pdf_click_guides_shopper_and_choice_updates_total(
    pdf_browser, locale: str, width: int, needles: bool,
) -> None:
    before = _render(_pdf_kit(needles=needles), locale)
    after = _render(_pdf_kit(selected=True, needles=needles), locale)
    requests = []
    errors = []

    def recalc(route):
        fields = _multipart(route.request.post_data)
        requests.append(fields)
        route.fulfill(body=after if "pdf" in fields else before, content_type="text/html")

    def add(route):
        requests.append(parse_qs(route.request.post_data))
        route.fulfill(body=_page(before), content_type="text/html")

    page = _open(pdf_browser, _page(before), width, recalc=recalc, errors=errors,
                 routes={"**/frontend.hollywool.kit.page*": add})
    try:
        page.emulate_media(reduced_motion="reduce")
        cart_button = page.locator(ADD)
        checkbox = page.locator(PDF)
        total = page.locator("[data-hw-kit-total] strong")
        hint = page.locator("#hwk-pdf-hint")
        message = page.locator("#hwk-pdf-message")
        assert not checkbox.is_checked()
        expect(total).to_have_text("120,00 €")

        cart_button.scroll_into_view_if_needed()
        _capture(page, locale, width, needles, "1-before")
        cart_button.click(force=True)  # aria-disabled is intentionally focusable and interactive.
        expect(checkbox).to_be_focused()
        expect(checkbox).to_be_in_viewport()
        expect(message).to_be_visible()
        assert requests == []
        assert "is-pdf-prompted" in page.locator("#hwk-pdf-step").get_attribute("class").split()
        _assert_pdf_layout(page)
        _capture(page, locale, width, needles, "2-click")

        page.locator(".hwk__pdf-price").click()
        expect(total).to_have_text("126,00 €")
        expect(checkbox).to_be_checked()
        expect(cart_button).to_be_enabled()
        expect(hint).to_be_hidden()
        expect(message).to_be_hidden()
        assert requests[-1]["pdf"] == ["1"]
        _assert_pdf_layout(page)
        _capture(page, locale, width, needles, "3-selected")

        checkbox.uncheck()
        expect(total).to_have_text("120,00 €")
        expect(cart_button).to_have_attribute("aria-disabled", "true")
        expect(hint).to_be_visible()
        assert "pdf" not in requests[-1]
        assert errors == []
    finally:
        page.close()


@pytest.mark.parametrize("locale", LOCALES)
@pytest.mark.parametrize("width", (390, 1440))
@pytest.mark.parametrize("needles", (False, True), ids=("pdf", "needles"))
@pytest.mark.parametrize("availability,key", [("cart", "pdfInCart"), ("purchased", "pdfPurchased")])
def test_available_pdf_has_status_and_keeps_add_enabled(
    pdf_browser, locale: str, width: int, needles: bool, availability: str, key: str,
) -> None:
    kit = _pdf_kit(needles=needles)
    kit["patternAvailability"] = availability
    before = _render(kit, locale)
    seen = []

    def recalc(route):
        fields = _multipart(route.request.post_data)
        seen.append(fields)
        updated = _pdf_kit(needles=needles, size="L")
        updated["patternAvailability"] = availability
        route.fulfill(body=_render(updated, locale), content_type="text/html")

    page = _open(pdf_browser, _page(before), width, recalc=recalc)
    try:
        step = page.locator("#hwk-pdf-step")
        message = step.locator(".hwk__check")
        snippets = ROOT / "shopware/custom/plugins/HollywoolKnittingKits/src/Resources/snippet" / f"storefront.{locale}.json"
        assert message.inner_text().strip().endswith(json.loads(snippets.read_text())["hwKit"][key])
        expect(message.locator('[aria-hidden="true"]')).to_have_text("✓")
        expect(page.locator(PDF)).to_have_count(0)
        expect(page.locator('input[name="pdfid"]')).to_have_count(0)
        expect(page.locator("#hwk-pdf-hint")).to_have_count(0)
        expect(page.locator(ADD)).to_be_enabled()
        total = page.locator("[data-hw-kit-total] strong")
        expect(total).to_have_text("120,00 €")
        if width == 390:
            expect(total).to_have_css("white-space", "nowrap")
        _assert_pdf_layout(page)
        step.evaluate("step => window.scrollBy(0, step.getBoundingClientRect().top - 100)")
        _capture(page, locale, width, needles, availability)

        page.locator('a.hwk__size[href*="size=l"]').click()
        expect(page.locator('a.hwk__size[aria-current="true"]')).to_have_attribute("href", re.compile(r"size=l"))
        expect(message).to_be_visible()
        expect(page.locator(ADD)).to_be_enabled()
        expect(page.locator("[data-hw-kit-total] strong")).to_have_text("120,00 €")
        assert seen[-1]["size"] == ["l"] and "pdf" not in seen[-1]
    finally:
        page.close()


def test_pdf_selection_survives_size_pair_and_match_recalculations(pdf_browser) -> None:
    before = _render(_pdf_kit(needles=True), "en-GB")
    seen = []

    def recalc(route):
        fields = _multipart(route.request.post_data)
        seen.append(fields)
        matched = fields["intent"] == ["match"] or fields.get("role[needles]") == ["n1"]
        response = _pdf_kit(
            selected="pdf" in fields, needles=True, size=fields["size"][0].upper(),
            matched=matched, buyable=not matched,
        )
        response["selection"]["main"] = fields["role[main]"][0]
        for option in response["roles"][0]["options"]:
            option["selected"] = response["selection"]["main"] == option["id"]
        route.fulfill(body=_render(response, "en-GB"), content_type="text/html")

    page = _open(pdf_browser, _page(before), 390, recalc=recalc)
    try:
        cart_button = page.locator(ADD)
        checkbox = page.locator(PDF)
        total = page.locator("[data-hw-kit-total] strong")

        page.locator('a.hwk__size[href*="size=l"]').click()
        expect(page.locator('a.hwk__size[aria-current="true"]')).to_have_attribute(
            "href", re.compile(r"size=l"),
        )
        expect(page.locator("form[data-hw-kit-form]")).not_to_have_attribute("aria-busy", "true")
        expect(cart_button).to_have_attribute("aria-disabled", "true")
        expect(checkbox).not_to_be_checked()

        checkbox.check()
        expect(total).to_have_text("126,00 €")
        expect(cart_button).to_be_enabled()

        page.locator("a.hwk__pair").click()
        expect(page.locator('input[name="role[main]"][value="v03"]')).to_be_checked()
        expect(cart_button).to_be_enabled()
        assert seen[-1]["role[main]"] == ["v03"]

        page.locator('button[value="match"]').click()
        expect(total).to_have_text("135,00 €")
        expect(checkbox).to_be_checked()
        expect(cart_button).to_have_attribute("disabled", "")
        expect(cart_button).to_have_attribute("aria-describedby", "hwk-unavailable")

        checkbox.uncheck()
        expect(total).to_have_text("129,00 €")
        expect(cart_button).to_have_attribute("disabled", "")
        expect(page.locator("#hwk-pdf-hint")).to_be_visible()
        intents = [fields["intent"][0] for fields in seen]
        assert intents == ["recalc", "recalc", "recalc", "match", "recalc"]
        assert ["pdf" in fields for fields in seen] == [False, True, True, True, False]
        assert all(fields["size"] == ["l"] for fields in seen)
    finally:
        page.close()


def test_pdf_network_fallback_and_back_forward_cache_recover_button(pdf_playwright) -> None:
    before = _render(_pdf_kit(), "en-GB")
    after = _render(_pdf_kit(selected=True), "en-GB")
    recalc_requests = []
    form_requests = []

    def recalc(route):
        fields = _multipart(route.request.post_data)
        recalc_requests.append(fields)
        if len(recalc_requests) <= 2:
            route.abort("internetdisconnected")
        else:
            route.fulfill(body=after if "pdf" in fields else before, content_type="text/html")

    def fallback(route):
        fields = parse_qs(route.request.post_data)
        form_requests.append(fields)
        route.fulfill(body=_page(after if "pdf" in fields else before), content_type="text/html")

    browser = pdf_playwright.chromium.launch(
        channel="chromium", ignore_default_args=["--disable-back-forward-cache"],
    )
    try:
        page = _open(
            browser, _page(before), 1440, recalc=recalc,
            routes={"**/frontend.hollywool.kit.page*": fallback},
        )
        page.evaluate("addEventListener('pageshow', e => { window.pdfRestored = e.persisted; })")
        checkbox = page.locator(PDF)
        cart_button = page.locator(ADD)
        total = page.locator("[data-hw-kit-total] strong")
        manual_recalc = page.locator('button[name="intent"][value="recalc"]')

        with page.expect_navigation(url="**/frontend.hollywool.kit.page*"):
            checkbox.check()
        expect(total).to_have_text("126,00 €")
        expect(cart_button).to_be_enabled()
        assert form_requests[0]["intent"] == ["recalc"]
        assert form_requests[0]["pdf"] == ["1"]

        page.go_back(wait_until="commit")
        page.wait_for_function("window.pdfRestored === true")
        expect(manual_recalc).to_be_visible()
        expect(checkbox).to_be_checked()
        expect(cart_button).to_have_attribute("disabled", "")
        expect(page.locator("#hwk-pdf-hint")).to_be_hidden()

        checkbox.uncheck()
        expect(cart_button).to_have_attribute("aria-disabled", "true")
        expect(manual_recalc).to_be_hidden()
        assert not cart_button.evaluate("(button) => button.disabled")
        assert len(form_requests) == 1
        assert ["pdf" in fields for fields in recalc_requests] == [True, True, False]
    finally:
        browser.close()


def test_slow_add_sends_one_post_and_refreshes_on_back(pdf_playwright) -> None:
    html = _page(_render(_pdf_kit(selected=True) | {"fixtureIdempotencyKey": "first"}, "en-GB"))
    refreshed = _render(_pdf_kit() | {"fixtureIdempotencyKey": "second", "patternAvailability": "cart"}, "en-GB")
    requests = []

    def add(route):
        requests.append(parse_qs(route.request.post_data))
        route.fulfill(body="Cart", content_type="text/html")

    browser = pdf_playwright.chromium.launch(
        channel="chromium", ignore_default_args=["--disable-back-forward-cache"],
    )
    try:
        page = _open(browser, html, 1440, routes={"**/frontend.hollywool.kit.page*": add},
                     recalc=lambda route: route.fulfill(body=refreshed, content_type="text/html"))
        page.evaluate("""() => {
            const schedule = window.setTimeout;
            window.setTimeout = (callback, delay, ...args) => {
                if (delay === 10000) window.expireAddWait = () => callback(...args);
                return schedule(callback, delay, ...args);
            };
            addEventListener('pageshow', event => { window.pdfRestored = event.persisted; });
            document.querySelector('[data-hw-kit-form]').addEventListener('submit', event => {
                if (!event.defaultPrevented) {
                    sessionStorage.setItem('accepted', Number(sessionStorage.getItem('accepted') || 0) + 1);
                }
            });
        }""")
        with page.expect_navigation(url="**/frontend.hollywool.kit.page*"):
            page.locator(ADD).evaluate("(button) => { button.click(); button.click(); window.expireAddWait(); }")
        assert page.evaluate("sessionStorage.getItem('accepted')") == "1"
        assert len(requests) == 1
        assert requests[0]["intent"] == ["add"]
        assert requests[0]["pdf"] == ["1"]
        assert requests[0]["ik"] == ["first"]

        page.go_back(wait_until="commit")
        page.wait_for_function("window.pdfRestored === true")
        expect(page.locator(".hwk__pdf-status")).to_contain_text("already in your cart")
        expect(page.locator(PDF)).to_have_count(0)
        with page.expect_navigation(url="**/frontend.hollywool.kit.page*"):
            page.locator(ADD).click()
        assert len(requests) == 2
        assert requests[1]["ik"] == ["second"]
        assert "pdf" not in requests[1]
        assert page.evaluate("sessionStorage.getItem('accepted')") == "2"
    finally:
        browser.close()


def test_stopped_add_can_be_retried_with_the_same_key(pdf_browser) -> None:
    html = _page(_render(_pdf_kit(selected=True) | {"fixtureIdempotencyKey": "retry"}, "en-GB"))
    requests = []

    def add(route):
        requests.append(parse_qs(route.request.post_data))
        if len(requests) == 1:
            route.abort("aborted")
        else:
            route.fulfill(body="Cart", content_type="text/html")

    page = _open(pdf_browser, html, 1440, routes={"**/frontend.hollywool.kit.page*": add})
    try:
        page.clock.install()
        form = page.locator("form[data-hw-kit-form]")
        button = page.locator(ADD)
        with page.expect_event("requestfailed") as stopped:
            button.evaluate("(button) => { button.click(); button.click(); }")
        assert stopped.value.failure == "net::ERR_ABORTED"
        expect(form).to_have_attribute("aria-busy", "true")
        assert page.url == "http://kit.test/"
        assert [fields["ik"] for fields in requests] == [["retry"]]

        page.clock.fast_forward(10_000)
        expect(form).not_to_have_attribute("aria-busy", "true")
        expect(button).to_be_enabled()
        with page.expect_navigation(url="**/frontend.hollywool.kit.page*"):
            button.click()
        assert len(requests) == 2
        assert requests[0] == requests[1]
    finally:
        page.close()
