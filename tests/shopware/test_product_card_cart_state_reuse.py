"""Q1+Q3 cart-speed: the card add POST redirect already returns the rendered
cart, so the card flow must not spend two extra GETs (`/checkout/offcanvas` +
`/widgets/checkout/info`) re-asking what it just received.

These are string-contract tests over main.js in the established repo style; the
behavioural proof (request counts, happy and cart-error paths) is the Playwright
harness in `.agent/artifacts/cart-speed-20260819/` (`probe_q123_*.cjs`)."""

from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PERF_SRC = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
JAVASCRIPT = PERF_SRC / "Resources/app/storefront/src/main.js"
JAVASCRIPT_DIST = (
    PERF_SRC
    / "Resources/app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js"
)


def read_script() -> str:
    source = JAVASCRIPT.read_text(encoding="utf-8")
    assert JAVASCRIPT_DIST.read_text(encoding="utf-8") == source
    return source


def test_card_add_reuses_the_post_redirect_markup() -> None:
    source = read_script()

    assert "hw-card-reuse-post-html-v1" in source
    assert "return response.text().then(function (markup) {" in source
    # header widget first, from the same markup, widget GET only as fallback
    assert "function updateCheckoutHeaderWidgetFromCartMarkup(markup)" in source
    assert (
        "if (!updateCheckoutHeaderWidgetFromCartMarkup(markup)) refreshCheckoutHeaderWidget();"
        in source
    )
    # "in cart" decided from the same markup, unambiguous quantity match only
    assert "function applyProductCardCartStateFromMarkup(form, markup)" in source
    assert (
        "if (!hasCartErrorInMarkup(markup)"
        " && applyProductCardCartStateFromMarkup(form, markup)) return true;"
        in source
    )


def test_cart_error_flash_blocks_the_in_cart_label_before_reconcile() -> None:
    """Negative contract: HTTP 200 can carry a cart error flash. The markup
    must never draw "in cart" from an error response; reconcile GET decides."""
    source = read_script()

    assert "function hasCartErrorInMarkup(markup)" in source
    assert "cartDocument.querySelector('.alert-danger, .has-error')" in source


def test_header_widget_reads_only_server_rendered_cart_strings() -> None:
    """Q3 hard boundary: no client-side price formatting, no pluralization.
    Badge count = line items; total and aria sentence are copied verbatim from
    the server-rendered cart markup (proved byte-identical to the widget
    endpoint output by probe_q123_badge_semantics.json)."""
    source = read_script()

    assert "cartDocument.querySelectorAll('.line-item').length" in source
    assert (
        "cartDocument.querySelector('.offcanvas-summary .summary-value.summary-total')"
        in source
    )
    assert "cartDocument.querySelector('.cart-live-update-content')" in source
    assert "Intl.NumberFormat" not in source.split(
        "function updateCheckoutHeaderWidgetFromCartMarkup"
    )[1].split("\n        }")[0]


def test_reconcile_get_survives_for_ambiguous_results_and_other_callers() -> None:
    source = read_script()

    # the XHR reconcile GET itself stays byte-identical for the other callers
    assert "fetch(storefrontUrl('/checkout/offcanvas'), {" in source
    assert "headers: { 'X-Requested-With': 'XMLHttpRequest' }" in source
    assert "return refreshProductCardCartState(form);" in source
    # quantity stepping / blur / selection refresh paths untouched
    assert "if (orderable) refreshProductCardCartState(form);" in source


def test_settled_in_cart_button_opens_the_cart_instead_of_re_adding() -> None:
    """Owner 29.09: tapping the settled «In cart» button must lead into the
    cart. The pending guard (hollywoolCardAdding + disabled button) keeps its
    inert semantics; only the settled state changes behaviour."""
    source = read_script()

    # the settled state is recorded where the label is applied
    assert "form.dataset.hwCartEntry = inCart ? '1' : '0';" in source
    # the submit interceptor checks it BEFORE any silent add and opens the cart
    assert "if (form.dataset.hwCartEntry === '1') {" in source
    assert "openCartFromSettledCardButton();\n            return;" in source
    # native offcanvas trigger first, cart page fallback
    assert "document.querySelector('.header-cart-btn, [data-offcanvas-cart-menu-opener]')" in source
    assert "storefrontUrl('/checkout/cart')" in source
    # the pending guard is untouched
    assert "form.dataset.hollywoolCardAdding === '1'" in source
    assert "addButton.disabled = true;" in source
