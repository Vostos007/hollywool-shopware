"""EU-UI-04: the card €/kg label must never spill onto the neighbour card.

Audit (dot msg_2b769e43e001): at 505px the first card's `.product-price-unit`
(D8 rule, `white-space: nowrap`, `flex: 0 0 auto`) kept its full one-line
width, left its own card and printed over the neighbouring card's price area
(35.22×7.53px over `.product-price` at audit time; live re-measure shows it
covering the neighbour's own unit label across the full line height). Below
the md breakpoint the label must shrink and wrap inside its own card instead.

The desktop md+ "one compact line" look (D8) stays exactly as shipped: a
global wrap grew the 1280px card height by a line, so the escape lives in a
narrow media query. A label that fits never wraps, and md+ keeps `nowrap`.

The €/kg arithmetic lives in the template (#1698) and is deliberately not
touched here; the selector must stay scoped to `.hw-product-card-price`.
"""

from __future__ import annotations

import re
from pathlib import Path

from tests.storefront_assets import hollywool_perf_global_assets

ROOT = Path(__file__).resolve().parents[2]

UNIT_RULE = re.compile(
    r"\.product-box \.hw-product-card-price \.product-price-unit \{[^}]*\}"
)
WRAP_MARKERS = (
    "white-space: normal",
    "overflow-wrap",
    "flex: 0 1 auto",
    "min-width: 0",
    "max-width: 100%",
)


def _rules_with_position() -> list[tuple[int, str]]:
    text = hollywool_perf_global_assets(ROOT)
    rules = [(match.start(), match.group(0)) for match in UNIT_RULE.finditer(text)]
    assert rules, "the .hw-product-card-price .product-price-unit rule vanished from base.scss"
    return rules


def test_unit_rule_stays_scoped_to_card_price_area() -> None:
    for _, rule in _rules_with_position():
        assert rule.startswith(
            ".product-box .hw-product-card-price .product-price-unit {"
        ), f"selector left the .hw-product-card-price scope: {rule}"


def _narrow_wrap_override() -> tuple[str, str]:
    """The wrap escape rule and the media condition it lives under."""
    overrides = [
        (pos, rule) for pos, rule in _rules_with_position() if "white-space: normal" in rule
    ]
    assert len(overrides) == 1, f"expected exactly one narrow wrap override, got {overrides}"
    pos, rule = overrides[0]
    text = hollywool_perf_global_assets(ROOT)
    media_start = text.rfind("@media", 0, pos)
    assert media_start != -1, f"the wrap override must live inside a media query: {rule}"
    media_head = text[media_start:pos]
    assert media_head.count("{") > media_head.count("}"), (
        f"the wrap override is not inside its media block: {rule}"
    )
    condition = media_head.split("{", 1)[0].strip()
    return condition, rule


def test_unit_label_wrap_escape_is_narrow_width_only() -> None:
    condition, rule = _narrow_wrap_override()
    for marker in WRAP_MARKERS:
        assert marker in rule, f"wrap escape is missing {marker!r}: {rule}"
    assert "max-width: 767.98px" in condition, (
        f"wrap escape must be capped below md so md+ keeps the shipped line, got: {condition}"
    )


def test_unit_label_never_nowrap_without_a_narrow_escape() -> None:
    """Every nowrap on this selector must be paired with the wrap override.

    This is the regression tooth: a future edit that re-freezes the label on
    one line while removing (or narrowing past) the media-query escape — the
    exact shape that spilled the label onto the neighbour price — goes red.
    """
    condition, override = _narrow_wrap_override()
    assert "max-width: 767.98px" in condition
    nowrap_rules = [rule for _, rule in _rules_with_position() if "white-space: nowrap" in rule]
    assert nowrap_rules, "unit rules vanished"
    for marker in WRAP_MARKERS:
        assert marker in override, (
            f"nowrap rules exist but the escape lost {marker!r}: {override}"
        )
