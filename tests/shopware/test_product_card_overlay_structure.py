from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]


def test_buy_panel_stays_inside_overlay_tray() -> None:
    action = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card/action.html.twig"
    ).read_text()

    assert action.count('class="hw-product-card-options__tray"') == 1
    assert 'class="hw-product-card-options__close"' not in action
    assert "data-hw-card-options-close" not in action
    assert action.count('class="hw-product-card-options__preview"') == 1
    assert action.count("data-hw-card-options-preview-image") == 1
    assert action.count('class="hw-product-card-buy-panel"') == 1
    tray = action.split('class="hw-product-card-options__tray"', 1)[1]
    assert tray.index('class="hw-product-card-options__preview"') < tray.index(
        'class="hw-product-card-options__dismiss"'
    )
    assert tray.index('class="hw-product-card-options__dismiss"') < tray.index(
        'class="hw-product-card-buy-panel"'
    )
