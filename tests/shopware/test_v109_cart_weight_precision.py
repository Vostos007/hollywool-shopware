"""Review round 3, finding 5: the header cart widget handed the card's delivery forecast the cart
weight rounded to 3 decimals (kg), before the weight band was chosen. At a band edge the rounding
picks the wrong band: 1.4004 kg in the cart plus 0.6 kg added is 2.0004 kg, past a 2 kg band, but
1.400 + 0.6 is exactly 2 kg and stays in it. The weight goes out unrounded.

The browser side (the forecast choosing the band from this value) is in
test v109 review pdp js::test_card_forecast_at_a_band_edge_uses_the_unrounded_weight.
"""

from __future__ import annotations

import re
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RENDER_PHP = ROOT / "tests/shopware/cart_widget_render.php"


def _weight_mark(weight: str) -> str:
    result = subprocess.run(["php", str(RENDER_PHP), weight], capture_output=True, text=True, timeout=120, check=False)
    assert result.returncode == 0, result.stderr[:1500]
    match = re.search(r'<span class="hw-cart-weight" hidden data-hw-cart-weight="([^"]*)"></span>', result.stdout)
    assert match, result.stdout[-800:]
    return match.group(1)


@pytest.mark.parametrize("weight,expected", [
    ("1.4004", "1.4004"),
    ("1.9999", "1.9999"),
    ("0.00049", "0.00049"),
    ("2", "2"),
    ("null", "0"),
], ids=["band-edge", "just-under-2kg", "under-a-gram", "whole", "no-delivery"])
def test_the_cart_weight_goes_out_without_losing_precision(weight: str, expected: str) -> None:
    assert _weight_mark(weight) == expected
