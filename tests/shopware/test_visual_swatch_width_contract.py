from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
BASE_SCSS = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources"
    / "app/storefront/src/scss/base.scss"
)


def test_visual_swatch_labels_have_fixed_desktop_width() -> None:
    source = BASE_SCSS.read_text(encoding="utf-8")

    desktop_rule = (
        "@media (min-width: 576px) { .hw-colour-configurator.is-hw-visual-configurator "
        ".product-detail-configurator-option-label { width: 3.75rem; } }"
    )
    assert desktop_rule in source
