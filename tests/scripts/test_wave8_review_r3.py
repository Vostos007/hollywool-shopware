"""Wave 8 round 3: public sellable variant selection contract."""

from __future__ import annotations

from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolProjects"
SRC = PLUGIN / "src"


def test_subscriber_hands_the_variant_over_not_the_parent() -> None:
    sub = (SRC / "Storefront/Subscriber/RestockAnalogsSubscriber.php").read_text("utf-8")
    assert "$variants[$parentId] = $variant" in sub and "sellableVariants(" in sub
    assert "sellableFamilies" not in sub
