"""Source contract for the shipping-estimate parity fix.

The PDP estimate used to read a pre-baked rate snapshot file while the cart
charged the live shipping_method_price matrix; the two drifted (card 5.88 EUR
vs cart 7.47 EUR for Latvia, 2026-08-21). The fix makes the card read the
same live matrix rows the cart calculator consumes. These tests pin the
wiring so a future refactor cannot quietly reintroduce a copied price table.

Behavioural proof lives in two siblings:
- tests/shopware/shipping_estimate_parity_contract.php — the matcher against
  the live matrix dump and the pinned live cart quotes (LV/DE/FR);
- scripts/verify_shipping_estimate_parity.py — the end-to-end live check.
"""

from __future__ import annotations

import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SERVICE = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Service/ShippingEstimateService.php"
MATRIX = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Service/ShippingQuoteMatrix.php"
SERVICES_XML = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/services.xml"
LIVE_SCRIPT = ROOT / "scripts/verify_shipping_estimate_parity.py"


def _method_body(source: str, name: str) -> str:
    match = re.search(rf"function {name}\(.*?\n    \}}", source, re.DOTALL)
    assert match, f"{name}() not found"
    return match.group(0)


def test_estimate_prices_come_from_the_live_matrix() -> None:
    source = SERVICE.read_text(encoding="utf-8")
    body = _method_body(source, "estimate")

    assert "liveMatrixRows" in body, "estimate() must read the live shipping matrix"
    assert "ShippingQuoteMatrix::matchRow" in body, "estimate() must use the shared matcher"
    assert "ShippingQuoteMatrix::countryTiers" in body, "estimate() must build tiers from live rows"
    assert "loadSnapshot" not in body, "estimate() must not price from the snapshot file"


def test_snapshot_only_feeds_transit_ranges() -> None:
    source = SERVICE.read_text(encoding="utf-8")

    # The snapshot file may still be read — but only for human-readable
    # delivery ranges, never for prices.
    callers = re.findall(r"function (\w+)\([^)]*\)[^{]*\{(?:[^{}]|\{[^{}]*\})*?loadSnapshot", source)
    assert sorted(callers) == ["deliveryPromise", "deliveryRangeFor"], (
        f"snapshot readers changed: {callers}"
    )
    assert "transit ranges only" in source or "transit range" in source.lower()


def test_matcher_is_single_sourced() -> None:
    matrix = MATRIX.read_text(encoding="utf-8")
    service = SERVICE.read_text(encoding="utf-8")

    for symbol in ("matchRow", "countryTiers", "bandContains"):
        assert f"function {symbol}" in matrix, f"ShippingQuoteMatrix::{symbol} missing"
    # The service must not keep its own copies — two matchers would drift again.
    assert "private function bandContains" not in service
    assert "private function countryTiers" not in service


def test_live_matrix_query_pins_the_cart_weight_calculation() -> None:
    source = SERVICE.read_text(encoding="utf-8")

    assert "CALCULATION_BY_WEIGHT = 3" in source, "calculation=3 (cart weight) filter missing"
    assert "EqualsFilter('calculation', self::CALCULATION_BY_WEIGHT)" in source
    assert "EqualsFilter('shippingMethodId'" in source, "estimate must scope to the context shipping method"
    assert "EqualsAnyFilter('ruleId', $context->getRuleIds())" in source, (
        "estimate must ignore price rules that are inactive in the current context"
    )
    assert "$ruleOrder = array_flip($context->getRuleIds())" in source, (
        "estimate must preserve the cart calculator's active-rule precedence"
    )
    assert "getCurrencyPrice(" in source, "estimate must read the row price for the context currency"


def test_services_xml_wires_the_live_repositories() -> None:
    xml = SERVICES_XML.read_text(encoding="utf-8")

    blocks = re.findall(
        r'<service id="Hollywool\\Perf\\Service\\ShippingEstimateService">(.*?)</service>',
        xml,
        re.DOTALL,
    )
    assert blocks, "ShippingEstimateService registration missing"
    for block in blocks:
        assert 'id="shipping_method_price.repository"' in block
        assert 'id="country.repository"' in block


def test_live_parity_script_covers_the_three_control_cases() -> None:
    source = LIVE_SCRIPT.read_text(encoding="utf-8")

    for case in ("LV лёгкий", "DE средний", "FR тяжёлый"):
        assert case in source, f"control case {case!r} missing from the live parity script"
    assert "never starts checkout" in source


def test_live_parity_script_covers_all_live_locales_without_overclaiming_country_renders() -> None:
    source = LIVE_SCRIPT.read_text(encoding="utf-8")

    for locale in ("en-GB", "de-DE", "fr-FR", "ru-RU"):
        assert locale in source, f"live locale {locale!r} missing from the live parity script"
    assert '"check": "B-cart-contract"' in source
    assert "All checks in parity" not in source
