"""EU-UI-11: the card option-count line follows the axis (D6), not the legacy
yarn shortcut.

Expected wording (audit): tools read "N options"; the word "colours" is earned
only by a colour axis. The REAL box-standard.html.twig count block is rendered
through the vendored Twig engine (card_option_count_render.php) with
buildCardData-shaped payloads:

- tool with a named non-colour group -> "N options" (Driftwood case);
- yarn with a colour group -> "N colours" (unchanged);
- yarn whose named axis is NOT colour -> "N options" (the axis fix; the legacy
  isColourOptions flag alone would print colours);
- groupless cover-fallback on a yarn -> "N colours" (legacy path preserved).

The tray/link behaviour flag isColourOptions is deliberately untouched.
"""

from __future__ import annotations

import json
import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
RENDER_PHP = ROOT / "tests/shopware/card_option_count_render.php"

CASES = [
    {
        "id": "tool-named-non-colour-group",
        "optionCount": 132,
        "colourCount": 132,
        "optionGroupName": "Needle size",
        "isColourGroup": False,
        "isColourOptions": False,
        "optionLabels": ["2.00 mm", "2.50 mm"],
        "directVariant": [],
    },
    {
        "id": "yarn-colour-group",
        "optionCount": 12,
        "colourCount": 12,
        "optionGroupName": "Colour",
        "isColourGroup": True,
        "isColourOptions": True,
        "optionLabels": ["Cappuccino"],
        "directVariant": [],
    },
    {
        "id": "yarn-named-non-colour-group",
        "optionCount": 5,
        "colourCount": 5,
        "optionGroupName": "Weight",
        "isColourGroup": False,
        "isColourOptions": True,
        "optionLabels": ["Lace", "DK"],
        "directVariant": [],
    },
    {
        "id": "yarn-groupless-cover-fallback",
        "optionCount": 8,
        "colourCount": 8,
        "optionGroupName": "",
        "isColourGroup": True,
        "isColourOptions": True,
        "optionLabels": [],
        "directVariant": [],
    },
]

EXPECTED = {
    "tool-named-non-colour-group": {"count": "132 options", "aria": "Options"},
    "yarn-colour-group": {"count": "12 colours", "aria": "Colour options"},
    "yarn-named-non-colour-group": {"count": "5 options", "aria": "Options"},
    "yarn-groupless-cover-fallback": {"count": "8 colours", "aria": "Colour options"},
}


def _render() -> list[str]:
    result = subprocess.run(
        ["php", str(RENDER_PHP), "-"],
        input=json.dumps({"cards": CASES}),
        check=True,
        capture_output=True,
        text=True,
        timeout=60,
    )
    return json.loads(result.stdout)


def test_card_count_line_wording_follows_axis() -> None:
    html_rows = _render()
    assert len(html_rows) == len(CASES)
    for case, html in zip(CASES, html_rows, strict=True):
        expected = EXPECTED[case["id"]]
        count_text = re.search(
            r'class="hw-product-card-colour-count"[^>]*>(.*?)</span>', html, re.S
        )
        assert count_text, f"{case['id']}: count span missing in {html!r}"
        assert " ".join(count_text.group(1).split()) == expected["count"], (
            f"{case['id']}: {html!r}"
        )
        aria = re.search(r'aria-label="([^"]+)"', html)
        assert aria and aria.group(1) == expected["aria"], f"{case['id']}: {html!r}"


def test_card_data_preserves_named_axis_for_wording() -> None:
    """#1606 review (P2): a yarn whose named axis is NOT colour must not fall
    back to the yarn heuristic's 'colours'. The REAL buildCardData runs over
    stub products via card_axis_wording_render.php (reflection, no kernel)."""
    proc = subprocess.run(
        ["php", str(ROOT / "tests/shopware/card_axis_wording_render.php")],
        cwd=ROOT,
        capture_output=True,
        text=True,
        timeout=60,
    )
    assert proc.returncode == 0, proc.stderr or proc.stdout
    cases = json.loads(proc.stdout)

    weight = cases["weight_axis"]
    # The named non-visual axis is preserved for the wording rule...
    assert weight["optionGroupName"] == "Weight", weight
    assert weight["isColourGroup"] is False, weight
    # ...while the legacy behaviour flag keeps the yarn shortcut untouched.
    assert weight["isColourOptions"] is True, weight

    colour = cases["colour_axis"]
    assert colour["optionGroupName"] == "Colour", colour
    assert colour["isColourGroup"] is True, colour

    ambiguous = cases["two_groups"]
    assert ambiguous["optionGroupName"] == "", ambiguous
    assert ambiguous["isColourGroup"] is False, ambiguous


def test_cheapest_variant_helper_resolves_only_missing_ids() -> None:
    """#1612 review (P1): availability of the exact cheapest variant must be
    resolvable outside the truncated eight-row children collection."""
    proc = subprocess.run(
        ["php", str(ROOT / "tests/shopware/card_cheapest_variant_probe.php")],
        cwd=ROOT,
        capture_output=True,
        text=True,
        timeout=60,
    )
    assert proc.returncode == 0, proc.stderr or proc.stdout
    result = json.loads(proc.stdout)
    # Only the genuinely missing cheapest id is requested; the self-contained
    # and self-cheapest cards are skipped.
    assert result["missing"] == ["v-missing"], result
    assert result["injected"] == 2, result
    assert result["selfContainedUntouched"] is True, result
    assert "v-missing" in result["childrenAfter"]["p2"], result
    assert "v-missing" in result["childrenAfter"]["p3"], result
