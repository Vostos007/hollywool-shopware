import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PERF_SRC = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
TEMPLATE = PERF_SRC / "Resources/views/storefront/component/checkout/offcanvas-cart.html.twig"
STYLES = PERF_SRC / "Resources/app/storefront/src/scss/base.scss"
SKIP_TO_CONTENT = PERF_SRC / "Resources/views/storefront/component/skip-to-content.html.twig"


def test_standalone_cart_has_a_real_continue_shopping_link() -> None:
    source = TEMPLATE.read_text(encoding="utf-8")

    assert "@Storefront/storefront/component/checkout/offcanvas-cart.html.twig" in source
    assert "app.request.xmlHttpRequest" in source
    assert "frontend.home.page" in source
    assert 'data-hw-cart-standalone-close="true"' in source
    assert "js-offcanvas-close" in source


def test_cart_design_is_scoped_responsive_and_accessible() -> None:
    styles = STYLES.read_text(encoding="utf-8")
    # the moved cart block: from its marker comment to the end of the stylesheet
    cart_block = styles.split("Hallmark · macrostructure: compact ledger", 1)[1]

    assert "component: cart" in cart_block
    assert "data-hw-cart-frame" in TEMPLATE.read_text(encoding="utf-8")
    assert "--hw-cart-accent:" in cart_block
    assert "min-height: var(--hw-cart-touch)" in cart_block
    assert "@media (min-width: 40rem)" in cart_block
    assert "@media (hover: hover) and (pointer: fine)" in cart_block
    assert "@media (prefers-reduced-motion: reduce)" in cart_block
    assert ":focus-visible" in cart_block
    assert "width: 100vw" not in cart_block
    assert "#6f00ff" not in cart_block.lower()


def test_cart_icon_controls_reset_theme_svg_offsets() -> None:
    styles = STYLES.read_text(encoding="utf-8")

    assert "Cart icon alignment: keep every glyph on the control centreline." in styles
    assert "position: static !important" in styles
    assert "top: auto !important" in styles
    assert "place-items: center" in styles


def test_cart_quantity_value_fills_the_center_grid_track() -> None:
    styles = STYLES.read_text(encoding="utf-8")

    marker = "Cart quantity value: override Bootstrap's percentage input width."
    assert marker in styles
    rule = styles.split(marker, 1)[1].split("}", 1)[0]
    assert "width: 100%" in rule


def test_standalone_cart_uses_native_forms_for_every_mutating_action() -> None:
    source = TEMPLATE.read_text(encoding="utf-8")

    assert 'data-hw-cart-standalone-actions="true"' in source
    assert ".js-offcanvas-cart-change-quantity-number" in source
    assert ".js-toggle-shipping-selection" in source
    assert "offcanvas-shipping-preference--hidden" in source
    assert ".requestSubmit()" in source


def test_cart_styles_ship_via_theme_stylesheet_not_inside_every_cart_response() -> None:
    """Q2 cart-speed: inline `<style>` left the offcanvas response (-19 KiB per
    cart XHR). The rules live in the HollywoolPerf storefront stylesheet now —
    byte-for-byte, selectors unchanged — and arrive cached with the theme."""
    source = TEMPLATE.read_text(encoding="utf-8")
    styles = STYLES.read_text(encoding="utf-8")

    assert "<style" not in source
    assert 'id="hollywool-cart-v1"' not in source
    assert ".hw-cart-frame {" in styles
    assert ".hw-cart-frame .offcanvas-header" in styles
    assert ".hw-cart-frame .begin-checkout-btn" in styles
    assert ".hw-cart-frame--standalone" in styles
    assert styles.count(".hw-cart-frame") >= 50


def test_header_cart_early_click_waits_for_and_opens_native_offcanvas() -> None:
    source = SKIP_TO_CONTENT.read_text(encoding="utf-8")

    assert 'data-hw-cart-init-guard="1"' in source
    assert "cart.closest('[data-off-canvas-cart]')" in source
    assert "getPluginInstanceFromElement(owner, 'OffCanvasCart')" in source
    assert "offcanvas._initialized === true" in source
    assert "event.preventDefault()" in source
    assert "event.stopImmediatePropagation()" in source
    assert "offcanvas.openOffCanvas(window.router['frontend.cart.offcanvas'], false)" in source
    assert "document.addEventListener('touchstart', handleHeaderCartOpen" in source
    assert "document.addEventListener('click', handleHeaderCartOpen, true)" in source
    assert "cart.click()" not in source

    functions = source.split("function getHeaderCartOffcanvas", 1)[1]
    functions = (
        "function getHeaderCartOffcanvas"
        + functions.split("document.addEventListener('touchstart'", 1)[0]
    )
    harness = r"""
const assert = require('node:assert/strict');
let checks = 0;
let opens = 0;
let navigations = 0;
let preventDefaultCalls = 0;
let stopCalls = 0;
const timers = [];
global.window = {
  PluginManager: {
    getPluginInstanceFromElement: () => (
      ++checks > 1
        ? { _initialized: true, openOffCanvas: () => { opens += 1; } }
        : { _initialized: false }
    ),
  },
  router: { 'frontend.cart.offcanvas': '/checkout/offcanvas' },
  setTimeout: callback => { timers.push(callback); },
  location: { assign: () => { navigations += 1; } },
};
const cart = {
  dataset: {},
  href: '/checkout/cart',
  closest: () => ({}),
};
const link = {
  closest: selector => (selector === 'a[data-cart-widget="true"]' ? cart : null),
};
const event = {
  target: link,
  preventDefault: () => { preventDefaultCalls += 1; },
  stopImmediatePropagation: () => { stopCalls += 1; },
};
eval(process.argv[1]);
handleHeaderCartOpen(event);
handleHeaderCartOpen(event); // duplicate click while the first is still resolving
while (timers.length) { timers.shift()(); }
assert.deepEqual(
  { checks, opens, navigations, preventDefaultCalls, stopCalls },
  { checks: 2, opens: 1, navigations: 0, preventDefaultCalls: 2, stopCalls: 2 },
);
assert.equal(cart.dataset.hwCartOpening, undefined);
"""
    subprocess.run(["node", "-e", harness, functions], check=True, timeout=30)


def test_scrollable_cart_has_a_persistent_scrollbar_affordance() -> None:
    styles = STYLES.read_text(encoding="utf-8")
    cart_block = styles.split("Hallmark · macrostructure: compact ledger", 1)[1]

    assert "scrollbar-color: var(--hw-cart-accent) var(--hw-cart-surface-soft)" in cart_block
    assert "scrollbar-width: thin" in cart_block
    assert "::-webkit-scrollbar-thumb" in cart_block


def test_header_cart_icon_shows_a_pending_state_while_waiting_for_offcanvas() -> None:
    """The click guard can retry for up to 2s before falling back to native
    navigation; without a visible state the cart icon looks unresponsive."""
    styles = STYLES.read_text(encoding="utf-8")

    assert 'a[data-cart-widget="true"][data-hw-cart-opening="1"]' in styles
