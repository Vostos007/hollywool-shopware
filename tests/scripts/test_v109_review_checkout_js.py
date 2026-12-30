"""V109 guest checkout, review findings M1-M3 (07.12) and round 2 (queue after a failure, the
order button during a post, the aside keeps the promo code): the background post of carrier, payment and
country (HollywoolPerf checkout storefront JS) run in Chromium against a stub of the configure route.

The page is the shape the Perf templates render on /checkout/register: the methods form
(hw-checkout-methods.html.twig), the order aside and the registration fields the buyer types into.
window.fetch is replaced by a stub the test answers by hand, so a second choice can be made while
the first request is still in flight, exactly as a buyer clicking twice does.
"""

from __future__ import annotations

from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
MAIN_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"
BASE = "http://shop.test"

CARRIERS = ("ship-dhl", "ship-gls")
PAYMENTS = ("pay-card", "pay-paypal")
COUNTRIES = ("c-de", "c-fr", "c-at")


def methods_form(shipping: str, payment: str) -> str:
    def radios(name: str, values: tuple[str, ...], chosen: str) -> str:
        return "".join(
            f'<label><input type="radio" name="{name}" value="{v}"{" checked" if v == chosen else ""}>{v}</label>'
            for v in values
        )

    return (
        '<form class="hw-co-methods" id="hw-co-methods" method="post" action="/checkout/configure" data-hw-co-methods>'
        '<input type="hidden" name="redirectTo" value="frontend.checkout.register.page">'
        f'<fieldset class="hw-delivery__choices">{radios("shippingMethodId", CARRIERS, shipping)}</fieldset>'
        f'<section id="hw-co-payment"><fieldset>{radios("paymentMethodId", PAYMENTS, payment)}</fieldset></section>'
        '<button type="submit" class="hw-co-methods__apply">apply</button>'
        "</form>"
    )


def page_html(shipping: str = "ship-dhl", payment: str = "pay-card", total: str = "10,00 €", country: str = "c-de") -> str:
    options = "".join(f'<option value="{c}"{" selected" if c == country else ""}>{c}</option>' for c in COUNTRIES)
    return f"""<!doctype html><html lang="ru"><head><meta charset="utf-8"></head>
<body class="is-ctl-register is-act-checkoutregisterpage">
<div class="checkout"><div class="checkout-container">
<div class="checkout-main">
  <details class="hw-co-review" id="hw-co-review">
    <summary class="hw-co-review__head">Заказ <strong class="hw-co-review__amount">{total}</strong></summary>
    <div class="hw-co-review__body">
      <div class="hw-co-review__items">Items</div>
      <div class="checkout-aside-summary-list-container"><span class="hw-total">{total}</span></div>
      <details class="hw-points-promo" id="hw-co-points-promo"><summary>Баллы и промокод</summary>
        <div class="hw-points-promo__body"><form action="/checkout/promotion/add" class="cart-add-promotion" method="post">
          <input type="text" name="code" class="form-control" id="addPromotionInput" required="required">
          <button class="btn checkout-aside-add-promotion-button" type="submit" id="addPromotion">ok</button>
        </form></div>
      </details>
    </div>
  </details>
  <form id="hwRegisterForm" action="/account/register" method="post">
    <input id="personalMail" name="email" value="">
    <select id="billingAddressAddressCountry" name="billingAddress[countryId]">{options}</select>
    <input type="checkbox" id="differentShippingAddress" name="differentShippingAddress">
    <select id="shippingAddressAddressCountry" name="shippingAddress[countryId]"><option value=""></option>{options.replace(" selected", "")}</select>
  </form>
  {methods_form(shipping, payment)}
</div>
<div class="checkout-aside"><div class="checkout-aside-container">
  <div class="checkout-aside-action d-grid">
    <button type="submit" form="hwRegisterForm" class="btn btn-primary btn-lg hw-co-submit">К подтверждению</button>
  </div>
</div></div>
</div></div>
<script src="/main.js"></script>
</body></html>"""


STUB = """
window.hwI18n = { accessibilityLabels: {}, categoryIntroLabels: {}, checkoutCartUpdateSuccess: '', largeColourConfiguratorLabels: {}, listingLabels: {}, productCardLabels: {}, searchLabels: {}, seasonal: {}, stockLabels: {} };
window.__calls = [];
window.__submitted = 0;
HTMLFormElement.prototype.submit = function () { window.__submitted += 1; };
window.fetch = function (url, options) {
  var body = {};
  if (options && options.body && options.body.forEach) {
    options.body.forEach(function (value, key) { body[key] = value; });
  }
  return new Promise(function (resolve, reject) {
    window.__calls.push({ url: String(url), body: body, resolve: resolve, reject: reject });
  });
};
"""


@pytest.fixture(scope="module")
def browser():
    try:
        from playwright.sync_api import sync_playwright
    except ImportError:  # pragma: no cover
        pytest.skip("playwright is not installed")
    with sync_playwright() as playwright:
        chromium = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        yield chromium
        chromium.close()


@pytest.fixture
def page(browser):
    context = browser.new_context(viewport={"width": 390, "height": 844})
    page = context.new_page()
    page.add_init_script(STUB)
    script = MAIN_JS.read_text(encoding="utf-8")
    page.route(f"{BASE}/main.js", lambda route: route.fulfill(status=200, content_type="application/javascript", body=script))
    page.route(f"{BASE}/checkout/register", lambda route: route.fulfill(status=200, content_type="text/html", body=page_html()))
    page.goto(f"{BASE}/checkout/register")
    page.wait_for_function("document.querySelector('form[data-hw-co-methods]').classList.contains('is-enhanced')")
    yield page
    context.close()


def track_delivery_status(page):
    status = page.locator('[data-hw-delivery-status]')
    assert status.inner_text() == ''
    status.evaluate("""el => {
        window.deliveryMessages = [];
        new MutationObserver(() => window.deliveryMessages.push(el.textContent))
            .observe(el, {childList: true});
    }""")
    return status.element_handle()


@pytest.mark.parametrize("open_terms", [True, False])
@pytest.mark.parametrize("open_methods", [True, False])
def test_cart_disclosures_keep_state_after_quantity_and_country(browser, open_terms, open_methods):
    cart_url = f"{BASE}/checkout/cart"
    quantity_url = f"{BASE}/checkout/line-item/change-quantity/a"

    hint = 'Noch 8,08 €, dann kostet der Versand 4,90 €.'

    def cart_html(price):
        lowered = price == '4.90'
        carrier = 'DHL 5,70 €' if lowered else 'Kostenloser Versand 0,00 €'
        count = 1 if lowered else 7
        return f"""<!doctype html><body class="is-ctl-checkout is-act-cartpage">
        <main id="content-main">
            <form class="line-item-quantity-container" method="post" action="{quantity_url}">
                <input type="number" value="{count}" name="quantity">
                <button>Update</button>
            </form>
            <form method="post" action="{cart_url}">
                <select name="countryId">
                    <option value="DE">Germany</option><option value="FR">France</option>
                </select>
                <button>Apply</button>
            </form>
            <div data-hw-delivery-current>{carrier}</div>
            <details id="hw-shipping-methods" class="hw-delivery__methods">
                <summary>Change delivery method</summary><p>UPS</p>
            </details>
            <p data-hw-shipping-step-hint="cart">{hint if lowered else ''}</p>
            <details id="hw-shipping-terms">
                <summary>All delivery terms</summary><p>{price}</p>
            </details>
        </main><div role="status" data-hw-delivery-status></div>
        <script src="/main.js"></script></body>"""

    context = browser.new_context()
    try:
        page = context.new_page()
        page.add_init_script(STUB.split("window.fetch = ", 1)[0])
        page.route(f"{BASE}/**", lambda route: route.abort())
        page.route(f"{BASE}/main.js", lambda route: route.fulfill(
            content_type="application/javascript", body=MAIN_JS.read_text(encoding="utf-8")))

        def cart(route):
            # Playwright routes only the first URL in a redirect. Serve the
            # recalculated cart on POST here to exercise a full navigation.
            price = "3.70"
            if route.request.method == "POST":
                assert route.request.post_data == "countryId=FR"
                price = "9.90"
            route.fulfill(content_type="text/html", body=cart_html(price))

        page.route(cart_url, cart)
        page.route(quantity_url, lambda route: route.fulfill(
            content_type="text/html", body=cart_html("4.90")))
        page.goto(cart_url, wait_until="domcontentloaded")
        page.wait_for_function("document.documentElement.dataset.hollywoolCheckoutQuantityAjaxBound")
        disclosures = {
            "#hw-shipping-terms": open_terms,
            "#hw-shipping-methods": open_methods,
        }
        for selector, opened in disclosures.items():
            if opened:
                page.click(f"{selector} > summary")
        original_status = track_delivery_status(page)
        quantity = page.locator("input[name=quantity]")
        quantity.fill("1")
        quantity.press("Tab")
        price_matches = (
            "price => document.querySelector('#hw-shipping-terms p')?.textContent === price"
        )
        page.wait_for_function(price_matches, arg="4.90")
        assert {s: page.eval_on_selector(s, "el => el.open") for s in disclosures} == disclosures
        assert page.locator('[data-hw-delivery-current]').inner_text() == 'DHL 5,70 €'
        assert page.locator('[data-hw-shipping-step-hint]').inner_text() == hint
        assert (original_status.evaluate('el => el.isConnected')
                and page.get_by_role('status').count() == 1)
        assert page.evaluate('window.deliveryMessages') == [f'DHL 5,70 €. {hint}']

        with page.expect_response(quantity_url):
            quantity.fill('3')
            quantity.press('Tab')
        page.wait_for_function('document.querySelector("input[name=quantity]").value === "1"')
        assert page.evaluate('window.deliveryMessages') == [f'DHL 5,70 €. {hint}']

        page.locator("select[name=countryId]").select_option("FR")
        page.get_by_role("button", name="Apply").click()
        page.wait_for_function(price_matches, arg="9.90")
        # The new price is in the HTML before main.js restores the open blocks.
        page.wait_for_function("document.documentElement.dataset.hollywoolCheckoutQuantityAjaxBound")
        assert page.url == cart_url
        assert {s: page.eval_on_selector(s, "el => el.open") for s in disclosures} == disclosures
    finally:
        context.close()


def configure_calls(page) -> list[dict]:
    return page.evaluate(
        "() => window.__calls.map(function (c, i) { return { i: i, url: c.url, body: c.body }; })"
        ".filter(function (c) { return c.url.indexOf('/checkout/configure') >= 0; })"
    )


def answer(page, index: int, html: str, status: int = 200) -> None:
    page.evaluate(
        "([i, html, status]) => window.__calls[i].resolve(new Response(html, { status: status, headers: { 'Content-Type': 'text/html' } }))",
        [index, html, status],
    )
    page.wait_for_timeout(50)


def checked(page, name: str) -> str | None:
    return page.evaluate(f"() => {{ var r = document.querySelector('form[data-hw-co-methods] input[name={name}]:checked'); return r ? r.value : null; }}")


def test_second_choice_during_a_post_is_kept_and_sent(page) -> None:
    """M1: carrier, then payment while the carrier post is still in flight. The payment is not
    dropped, the carrier answer does not put the old payment back, and the payment is posted."""
    page.check("input[name=shippingMethodId][value=ship-gls]")
    calls = configure_calls(page)
    assert len(calls) == 1 and calls[0]["body"]["shippingMethodId"] == "ship-gls"

    page.check("input[name=paymentMethodId][value=pay-paypal]")
    # the server only knows the carrier yet: its page still has the old payment
    answer(page, calls[0]["i"], page_html("ship-gls", "pay-card", "12,00 €"))
    assert checked(page, "paymentMethodId") == "pay-paypal", "the buyer's last payment choice was lost"
    assert checked(page, "shippingMethodId") == "ship-gls"

    calls = configure_calls(page)
    assert len(calls) == 2, "the payment chosen during the first post was never sent"
    assert calls[1]["body"].get("paymentMethodId") == "pay-paypal"
    answer(page, calls[1]["i"], page_html("ship-gls", "pay-paypal", "12,00 €"))
    assert checked(page, "paymentMethodId") == "pay-paypal"
    assert page.inner_text("#hw-co-review .hw-co-review__amount") == "12,00 €"
    page.click("#hw-co-review > summary")
    assert page.inner_text(".hw-total") == "12,00 €"
    assert len(configure_calls(page)) == 2, "no extra post once the server matches the buyer"


def test_several_quick_choices_end_on_the_last_one(page) -> None:
    """M1: three changes during one post end in one more post carrying the latest state."""
    page.check("input[name=shippingMethodId][value=ship-gls]")
    first = configure_calls(page)[0]
    page.check("input[name=paymentMethodId][value=pay-paypal]")
    page.check("input[name=shippingMethodId][value=ship-dhl]")
    answer(page, first["i"], page_html("ship-gls", "pay-card"))
    calls = configure_calls(page)
    assert len(calls) == 2
    assert calls[1]["body"].get("shippingMethodId") == "ship-dhl"
    assert calls[1]["body"].get("paymentMethodId") == "pay-paypal"
    answer(page, calls[1]["i"], page_html("ship-dhl", "pay-paypal"))
    assert (checked(page, "shippingMethodId"), checked(page, "paymentMethodId")) == ("ship-dhl", "pay-paypal")


def test_separate_shipping_country_posts_its_country(page) -> None:
    """M2: with a separate delivery address, its country prices the delivery: changing it posts."""
    page.check("#differentShippingAddress")
    page.select_option("#shippingAddressAddressCountry", "c-fr")
    calls = configure_calls(page)
    assert calls and calls[-1]["body"].get("countryId") == "c-fr", "delivery country change not posted"
    answer(page, calls[-1]["i"], page_html(country="c-de"))
    # the billing country does not override a filled separate delivery country
    page.select_option("#billingAddressAddressCountry", "c-at")
    later = configure_calls(page)
    assert all(c["body"].get("countryId") != "c-at" for c in later)


def test_turning_off_the_separate_address_posts_the_billing_country(page) -> None:
    """M2: unticking the separate address makes the billing country the delivery country again."""
    page.check("#differentShippingAddress")
    page.select_option("#shippingAddressAddressCountry", "c-fr")
    answer(page, configure_calls(page)[-1]["i"], page_html())
    page.select_option("#billingAddressAddressCountry", "c-at")
    page.uncheck("#differentShippingAddress")
    calls = configure_calls(page)
    assert calls[-1]["body"].get("countryId") == "c-at"


def test_failed_post_keeps_the_page_and_says_so(page) -> None:
    """M3: a failed background post does not reload the page (the old fallback submitted the
    methods form and dropped the registration fields); the buyer sees an error and keeps input."""
    page.fill("#personalMail", "buyer@example.test")
    page.select_option("#billingAddressAddressCountry", "c-fr")
    calls = configure_calls(page)
    assert calls[-1]["body"].get("countryId") == "c-fr"
    answer(page, calls[-1]["i"], "boom", status=500)
    assert page.evaluate("window.__submitted") == 0, "the fallback reloaded the page"
    assert page.input_value("#personalMail") == "buyer@example.test"
    assert page.input_value("#billingAddressAddressCountry") == "c-fr"
    alert = page.locator("form[data-hw-co-methods] [role=alert]")
    assert alert.count() == 1 and alert.inner_text().strip()


def test_failed_carrier_post_shows_the_server_choice_again(page) -> None:
    """M3: the radios go back to what the server holds, so the page does not show a carrier
    that was never applied; the next choice clears the error and posts again."""
    page.check("input[name=shippingMethodId][value=ship-gls]")
    answer(page, configure_calls(page)[0]["i"], "", status=502)
    assert checked(page, "shippingMethodId") == "ship-dhl"
    assert page.evaluate("window.__submitted") == 0
    page.check("input[name=shippingMethodId][value=ship-gls]")
    calls = configure_calls(page)
    assert len(calls) == 2 and calls[1]["body"].get("shippingMethodId") == "ship-gls"
    answer(page, calls[1]["i"], page_html("ship-gls"))
    assert page.locator("form[data-hw-co-methods] [role=alert]").count() == 0


def test_review_outside_the_aside_follows_the_total_and_stays_open(page) -> None:
    """m1 moved "items and total" before the forms; the background post still refreshes it."""
    page.evaluate("document.getElementById('hw-co-review').open = true")
    page.check("input[name=shippingMethodId][value=ship-gls]")
    answer(page, configure_calls(page)[0]["i"], page_html("ship-gls", total="14,00 €"))
    assert page.inner_text("#hw-co-review .hw-co-review__amount") == "14,00 €"
    assert page.evaluate("document.getElementById('hw-co-review').open") is True


# --- review round 2 (07.12) ---------------------------------------------------------------------

def record_register_submits(page) -> None:
    """A listener after every other one: the submits of the registration form that got through
    (not held back), with the carrier and payment the page shows at that moment."""
    page.evaluate(
        """() => { window.__registered = [];
        window.addEventListener('submit', function (e) {
          if (!e.target || e.target.id !== 'hwRegisterForm') return;
          if (!e.defaultPrevented) {
            var s = document.querySelector('form[data-hw-co-methods] input[name=shippingMethodId]:checked');
            var p = document.querySelector('form[data-hw-co-methods] input[name=paymentMethodId]:checked');
            window.__registered.push({ shipping: s && s.value, payment: p && p.value });
          }
          e.preventDefault();
        }); }"""
    )


def registered(page) -> list[dict]:
    return page.evaluate("window.__registered")


def test_a_failed_post_does_not_drop_the_choice_made_during_it(page) -> None:
    """Round 2, finding 1: carrier, then payment before the answer; the carrier post fails (502).
    The payment chosen meanwhile is not thrown away: the buyer's latest choice (carrier and
    payment) is posted again, and the page shows it while that post runs."""
    page.check("input[name=shippingMethodId][value=ship-gls]")
    page.check("input[name=paymentMethodId][value=pay-paypal]")
    first = configure_calls(page)
    assert len(first) == 1
    answer(page, first[0]["i"], "", status=502)
    calls = configure_calls(page)
    assert len(calls) == 2, "the payment chosen during the failed post was never sent"
    assert calls[1]["body"].get("paymentMethodId") == "pay-paypal"
    assert calls[1]["body"].get("shippingMethodId") == "ship-gls", "the buyer's latest state is the whole choice"
    assert checked(page, "paymentMethodId") == "pay-paypal"
    answer(page, calls[1]["i"], page_html("ship-gls", "pay-paypal", "12,00 €"))
    assert (checked(page, "shippingMethodId"), checked(page, "paymentMethodId")) == ("ship-gls", "pay-paypal")
    assert page.locator("form[data-hw-co-methods] [role=alert]").count() == 0
    assert page.inner_text("#hw-co-review .hw-co-review__amount") == "12,00 €"
    page.click("#hw-co-review > summary")
    assert page.inner_text(".hw-total") == "12,00 €"
    assert len(configure_calls(page)) == 2


def test_when_the_resent_choice_fails_too_the_page_shows_the_server_state(page) -> None:
    """Round 2, finding 1: the resend is bounded. Failing again with nothing newer, the radios go
    back to what the server holds and the error shows; no third post on its own."""
    page.check("input[name=shippingMethodId][value=ship-gls]")
    page.check("input[name=paymentMethodId][value=pay-paypal]")
    answer(page, configure_calls(page)[0]["i"], "", status=502)
    answer(page, configure_calls(page)[1]["i"], "", status=502)
    assert len(configure_calls(page)) == 2
    assert (checked(page, "shippingMethodId"), checked(page, "paymentMethodId")) == ("ship-dhl", "pay-card")
    assert page.locator("form[data-hw-co-methods] [role=alert]").count() == 1


def test_the_order_button_waits_for_the_queued_choice(page) -> None:
    """Round 2, finding 1: «К подтверждению» pressed while a choice is still on its way does not
    send the registration form with a carrier the server does not hold yet. The button says it
    is waiting; the form goes once the queue is done, with what the buyer typed."""
    record_register_submits(page)
    page.fill("#personalMail", "buyer@example.test")
    page.check("input[name=shippingMethodId][value=ship-gls]")
    page.check("input[name=paymentMethodId][value=pay-paypal]")
    page.click(".hw-co-submit")
    assert registered(page) == [], "the registration form left while a choice was in flight"
    assert page.get_attribute(".hw-co-submit", "aria-busy") == "true"
    calls = configure_calls(page)
    answer(page, calls[0]["i"], page_html("ship-gls", "pay-card"))
    assert registered(page) == [], "the registration form left while a choice was still queued"
    calls = configure_calls(page)
    assert len(calls) == 2
    answer(page, calls[1]["i"], page_html("ship-gls", "pay-paypal"))
    page.wait_for_timeout(50)
    assert registered(page) == [{"shipping": "ship-gls", "payment": "pay-paypal"}]
    assert page.input_value("#personalMail") == "buyer@example.test"
    assert page.get_attribute(".hw-co-submit", "aria-busy") is None


def test_the_order_button_does_not_send_after_a_failed_queue(page) -> None:
    """Round 2, finding 1: queue and failure together. When the choice could not be saved the
    form stays (the buyer would leave with a delivery they did not pick): the error shows, the
    button is free again, the typed fields stay."""
    record_register_submits(page)
    page.fill("#personalMail", "buyer@example.test")
    page.check("input[name=shippingMethodId][value=ship-gls]")
    page.click(".hw-co-submit")
    answer(page, configure_calls(page)[0]["i"], "", status=502)
    page.wait_for_timeout(50)
    assert registered(page) == []
    assert page.locator("form[data-hw-co-methods] [role=alert]").count() == 1
    assert page.get_attribute(".hw-co-submit", "aria-busy") is None
    assert page.input_value("#personalMail") == "buyer@example.test"
    # pressed again with nothing in flight, it goes as usual
    page.click(".hw-co-submit")
    assert len(registered(page)) == 1


def test_enter_in_a_field_waits_too(page) -> None:
    """Round 2, finding 1: Enter in a registration field submits the same form; it waits as well."""
    record_register_submits(page)
    page.check("input[name=shippingMethodId][value=ship-gls]")
    page.press("#personalMail", "Enter")
    assert registered(page) == []
    answer(page, configure_calls(page)[0]["i"], page_html("ship-gls"))
    page.wait_for_timeout(50)
    assert registered(page) == [{"shipping": "ship-gls", "payment": "pay-card"}]


def test_the_order_button_goes_at_once_with_nothing_in_flight(page) -> None:
    record_register_submits(page)
    page.click(".hw-co-submit")
    assert len(registered(page)) == 1


def test_a_post_keeps_the_typed_promo_code_and_the_open_promo_section(page) -> None:
    """Round 2, finding 2: the answer refreshes the totals, not the whole aside: the promo code
    the buyer is typing and the open «points and promo code» section stay."""
    page.click("#hw-co-review > summary")
    page.click("#hw-co-points-promo summary")
    page.fill("#addPromotionInput", "WOOL10")
    page.check("input[name=shippingMethodId][value=ship-gls]")
    page.focus("#addPromotionInput")
    answer(page, configure_calls(page)[0]["i"], page_html("ship-gls", total="14,00 €"))
    assert page.inner_text(".hw-total") == "14,00 €"
    assert page.evaluate("document.activeElement.id") == "addPromotionInput"
    assert page.input_value("#addPromotionInput") == "WOOL10"
    assert page.evaluate("document.getElementById('hw-co-points-promo').open") is True


@pytest.mark.parametrize(("width", "opens_on_load"), [(390, False), (1440, True)])
def test_single_order_disclosure_and_discount_form_at_each_width(page, width, opens_on_load) -> None:
    page.set_viewport_size({"width": width, "height": 900})
    page.reload()
    review = page.locator("#hw-co-review")
    assert review.count() == 1
    assert review.evaluate("(details) => details.open") == opens_on_load
    assert review.locator(".checkout-aside-summary-list-container").count() == 1
    assert review.locator("#addPromotionInput").count() == 1
    assert page.locator(".checkout-aside #addPromotionInput").count() == 0
    assert page.locator('button[form="hwRegisterForm"]').count() == 1
