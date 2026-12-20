"""The L072 mobile bottom-sheet exemption must stay scoped, never blanket.

The sheet may anchor from the bottom and use the released viewport height only
when it is inside its breakpoint, is actually `position: fixed`, and declares its
marker. Each test below mutates the template and asserts the gate still goes red,
so the exemption cannot quietly widen into a hole for every tray owner.
"""

import importlib.util
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]

_spec = importlib.util.spec_from_file_location(
    "verify_storefront_product_card_contract",
    ROOT / "scripts/verify_storefront_product_card_contract.py",
)
gate = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(gate)

META = gate.SOURCE_FILES["meta"]
BASE = (ROOT / META).read_text(encoding="utf-8")

# The rule that establishes the sheet, and a desktop-scope anchor to inject into.
SHEET_RULE = (
    "          --hw-card-options-mobile-palette-rows: 5;\n          position: fixed !important;"
)
DESKTOP_ANCHOR = (
    "      /* hw-product-card-tray-downward-only-v1: trays never cover their owning card. */"
)


class _MetaReader(gate.SourceReader):
    """Reads the real tree, but serves a mutated meta template."""

    def __init__(self, meta_source: str) -> None:
        super().__init__(ROOT, index=False)
        self._meta = meta_source

    def read(self, relative_path: str) -> str:
        if relative_path == META:
            return self._meta
        return super().read(relative_path)


def _verify(meta_source: str) -> list[str]:
    return gate.verify(_MetaReader(meta_source))


def _inject_desktop(rule: str) -> str:
    return BASE.replace(DESKTOP_ANCHOR, rule + DESKTOP_ANCHOR, 1)


def test_live_mobile_sheet_passes_the_gate() -> None:
    """Control: the shipped sheet is green, so the red cases below mean something."""
    assert _verify(BASE) == []


def test_desktop_tray_cannot_take_the_sheet_cap() -> None:
    mutated = _inject_desktop(
        "      .product-box .hw-product-card-options--action.is-hw-expanded "
        ".hw-product-card-options__tray { max-height: calc(100dvh - 1.5rem); }\n"
    )
    assert any("max-height declarations" in error for error in _verify(mutated))


def test_desktop_tray_cannot_anchor_from_the_bottom() -> None:
    mutated = _inject_desktop(
        "      .product-box .hw-product-card-options--action .hw-product-card-options__tray "
        "{ bottom: 1rem; }\n"
    )
    assert "meta: action tray has forbidden upward bottom placement" in _verify(mutated)


def test_sheet_must_declare_its_marker_to_claim_the_exemption() -> None:
    mutated = BASE.replace(gate.MOBILE_SHEET_TOKEN, "hw-mobile-sheet-undeclared")
    assert any(gate.MOBILE_SHEET_TOKEN in error for error in _verify(mutated))


def test_unrelated_tray_in_the_breakpoint_gets_no_exemption() -> None:
    """Sitting inside the breakpoint is not enough; the selector set must be the sheet's."""
    mutated = BASE.replace(
        SHEET_RULE,
        "        .product-box .hw-product-card-options--image.is-hw-expanded "
        ".hw-product-card-options__tray { max-height: calc(100dvh - 1.5rem); }\n" + SHEET_RULE,
        1,
    )
    assert any("max-height declarations" in error for error in _verify(mutated))


def test_sheet_without_position_fixed_is_an_anchored_dropdown_again() -> None:
    mutated = BASE.replace("          position: fixed !important;\n", "", 1)
    assert any("upward" in error for error in _verify(mutated))


def test_sheet_cannot_take_an_unapproved_cap() -> None:
    mutated = BASE.replace(
        "max-height: calc(100dvh - 1.5rem) !important;", "max-height: 200vh !important;"
    )
    assert any("mobile bottom-sheet max-height" in error for error in _verify(mutated))


def test_sheet_rule_outside_the_breakpoint_gets_no_exemption() -> None:
    start = BASE.index(SHEET_RULE)
    head = BASE.rindex(
        "        .product-box .hw-product-card-options--action.is-hw-expanded", 0, start
    )
    end = BASE.index("\n        }\n", start) + len("\n        }\n")
    rule = BASE[head:end]
    mutated = BASE[:head] + BASE[end:].replace(DESKTOP_ANCHOR, rule + DESKTOP_ANCHOR, 1)
    assert any("max-height declarations" in error for error in _verify(mutated))


@pytest.mark.parametrize(
    "frontmatter_key, expected",
    [("tray_direction", "downward_only"), ("tray_boundary_scroll", "chain_to_page")],
)
def test_anchored_dropdown_frontmatter_still_governs(frontmatter_key: str, expected: str) -> None:
    """The exemption covers the sheet only; anchored owners keep their frontmatter contract."""
    lesson = (ROOT / gate.HUMAN_CONTRACT).read_text(encoding="utf-8")
    assert gate._flat_frontmatter(lesson)[frontmatter_key] == [expected]
