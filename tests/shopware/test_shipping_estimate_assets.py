from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
STOREFRONT_STYLES = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/scss/base.scss"
)


def test_shipping_estimate_icon_has_bounded_geometry() -> None:
    meta = STOREFRONT_STYLES.read_text(encoding="utf-8")
    selector = ".hollywool-shipping-estimate__line > svg"

    assert selector in meta
    icon_rule = meta.split(selector, 1)[1].split("}", 1)[0]
    assert "width: 1.125rem" in icon_rule
    assert "height: 1.125rem" in icon_rule
    assert "flex: 0 0 1.125rem" in icon_rule
