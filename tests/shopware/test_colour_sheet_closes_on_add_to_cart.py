"""Owner 02.10.2026: on a phone the open colour sheet covered the off-canvas cart, so
"Add to shopping cart" looked dead. Submitting the add-to-cart form closes the sheet."""

from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront"
SRC = JS / "src/main.js"
DIST = JS / "dist/storefront/js/hollywool-perf/hollywool-perf.js"


def _handler(source: str) -> str:
    anchor = source.index("Adding to the cart closes the sheet first.")
    start = source.index("document.addEventListener('submit', function (event) {", anchor)
    return source[start : source.index("}, true);", start)]


def test_add_to_cart_submit_collapses_open_colour_sheet() -> None:
    source = SRC.read_text(encoding="utf-8")
    handler = _handler(source)
    assert "form[action*=\"/checkout/line-item/add\"]" in handler
    assert "collapseExpandedColourConfigurator()" in handler
    collapse = source[source.index("function collapseExpandedColourConfigurator()") :]
    collapse = collapse[: collapse.index("\n          }\n")]
    assert "classList.remove('is-hw-colour-expanded')" in collapse
    assert "syncMobileColourPickerMode(group)" in collapse


def test_dist_bundle_is_the_same_bytes() -> None:
    assert SRC.read_bytes() == DIST.read_bytes()
