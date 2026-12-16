"""WP2 (2026-09-29): compact PLP card popover + sold-out notify wiring.

Pins the store-side contract of the owner decisions D4/D7/D26/D27/D28:

- D7: the desktop tray carries NO big preview row — swatches are the first row.
- D26: the mobile bottom sheet opens on photo + palette simultaneously: the photo
  row is compact (5.5rem) and the palette gets substantially more height, while
  the async auto-select transition (ensureDefaultProductCardSelection driven
  from open) is replaced by a synchronous presentation of the current selection.
- D27: the "IN STOCK" strip inside the popover is gone; the freed row belongs
  to the palette.
- D4: direct-buy and swatch trays share one chrome; direct-buy keeps no palette.
- D28: picking a sold-out swatch surfaces the EXISTING inline subscription form
  (ensureProductCardSubscriptionForm) inside the tray plus the restock window
  read from the swatch's own data-restock-window-* attributes. No new endpoint,
  no second subscription system.
"""

from __future__ import annotations

from pathlib import Path

import pytest
from tests.storefront_assets import hollywool_perf_global_assets

ROOT = Path(__file__).resolve().parents[2]
ACTION = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card/action.html.twig"
)
MAIN_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        # D7: desktop tray hides the preview row entirely.
        pytest.param('meta', 'hw-card-tray-unified-chrome-v1', True, id='d7-marker'),
        pytest.param('meta', '.hw-product-card-options-portal-root .hw-product-card-options__preview { display: none; }', True, id='d7-preview-hidden'),
        pytest.param('meta', 'height: 8rem', False, id='d7-old-preview-height-gone'),
        # D26: compact photo row + substantially visible palette in the sheet.
        pytest.param('meta', 'grid-template-rows: 5.5rem 2.75rem minmax(0, 1fr)', True, id='d26-sheet-rows'),
        pytest.param('meta', '.hw-product-card-options__preview { height: 5.5rem; display: block; }', True, id='d26-photo-row'),
        pytest.param('meta', 'max-height: clamp(8.25rem, calc(100dvh - 16rem), 16rem) !important', True, id='d26-palette-height'),
        pytest.param('meta', '.hw-product-card-options-portal-root .hw-product-card-options.is-hw-expanded .hw-product-card-options__preview { display: block; }', True, id='d26-mobile-reshow'),
        # D26: opening presents the current selection synchronously, no fetch-driven
        # auto-select transition screen.
        pytest.param('meta', 'function presentProductCardSelectionWithoutTransition(container)', True, id='d26-presenter-fn'),
        pytest.param('meta', 'presentProductCardSelectionWithoutTransition(container);', True, id='d26-presenter-call'),
        # D27: no stock strip inside the popover.
        pytest.param('action', 'data-hw-card-selected-stock', False, id='d27-no-stock-cell'),
        pytest.param('meta', '.hw-product-card-selected__stock', False, id='d27-no-stock-css'),
        # D4: one chrome for both branches; direct-buy keeps no palette.
        pytest.param('action', 'hw-product-card-options--action{% if hwDirectBuy %} hw-product-card-options--direct{% endif %}"', True, id='d4-shared-tray-classes'),
        pytest.param('meta', '.hw-product-card-options--direct .hw-product-card-options__palette { display: none; }', True, id='d4-direct-no-palette'),
    ],
)
def test_card_popover_compact_tray_contract(haystack, needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)
    action = ACTION.read_text(encoding="utf-8")

    _texts = {'meta': meta, 'action': action}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('function openProductCardNotifyFromSwatch(card, container, button)', True, id='d28-notify-fn'),
        pytest.param('function mountProductCardSubscriptionFormInTray(form, container)', True, id='d28-mount-fn'),
        pytest.param('function getProductCardRestockWindowText(card, button)', True, id='d28-restock-window-fn'),
        pytest.param('restockDayRange(button.dataset.restockWindowStart, button.dataset.restockWindowEnd)', True, id='d28-uses-swatch-window'),
        pytest.param('ensureProductCardSubscriptionForm(card, item, null);', True, id='d28-reuses-existing-form'),
        pytest.param("'[data-hw-product-card-subscription-restock]'", True, id='d28-restock-line'),
        pytest.param("if (button.dataset.orderable === '0' && button.dataset.productId) {", True, id='d28-sold-out-guard'),
        pytest.param('openProductCardNotifyFromSwatch(card, container, button);', True, id='d28-wiring'),
        pytest.param('hideProductCardNotifyFromSwatch(card);', True, id='d28-hide-when-orderable'),
    ],
)
def test_sold_out_swatch_wires_existing_notify_system(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


def test_popover_notify_introduces_no_new_endpoint_or_fetch() -> None:
    source = MAIN_JS.read_text(encoding="utf-8")

    start = source.index("function openProductCardNotifyFromSwatch")
    end = source.index("function hideProductCardNotifyFromSwatch", start)
    notify_slice = source[start:end]

    # The wiring only mounts the EXISTING subscription form (PR1431) and reads
    # attributes already on the swatch: no request leaves the popover.
    assert "fetch(" not in notify_slice
    assert "XMLHttpRequest" not in notify_slice
    assert "subscribe" not in notify_slice.replace("Subscription", "")
