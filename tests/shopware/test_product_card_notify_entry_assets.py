from __future__ import annotations

import re
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
MAIN_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"
SUBSCRIPTION_CONTROLLER = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Controller/ProductSubscriptionController.php"
)

GUARD = re.compile(
    r"function ensureProductCardSubscriptionForm\(card, item, link\) \{"
    r"(?:\s*//[^\n]*)*"
    r"\s*(if \([^\n]*\) return null;)"
)


def test_notify_form_on_a_listing_card_needs_only_the_product_id() -> None:
    """A sold-out listing card has no colour-options endpoint, so it can never supply a
    product number. The subscribe route never reads one either — it resolves number, name
    and URL from the product id in SQL. Requiring it strands every sold-out card."""
    match = GUARD.search(MAIN_JS.read_text(encoding="utf-8"))
    assert match, "ensureProductCardSubscriptionForm guard not found"

    guard = match.group(1)
    assert "item.productId" in guard
    assert "productNumber" not in guard


def test_listing_notify_fallback_still_carries_the_card_product_id() -> None:
    source = MAIN_JS.read_text(encoding="utf-8")

    assert "productId: info.id || ''," in source


def test_subscribe_route_reads_no_product_number() -> None:
    source = SUBSCRIPTION_CONTROLLER.read_text(encoding="utf-8")

    assert "$request->request->get('productId')" in source
    assert "productNumber" not in source
