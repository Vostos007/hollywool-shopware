import json
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources"


def test_quantity_reduction_is_visible_and_localized() -> None:
    detail = (PLUGIN / "views/storefront/component/buy-widget/buy-widget-form.html.twig").read_text()
    registry = (ROOT / "docs/kb/STOREFRONT_TRANSLATION_MAP.md").read_text()

    assert 'class="alert alert-warning mt-2"' in detail
    assert 'role="alert"' in detail
    assert "availableStock == 1" in detail
    assert "{% block buy_widget_buy_container %}" in detail
    assert 'product.translated.packUnit' in detail
    assert "`hollywool.productCard.quantityReduced`" in registry
    assert "`hollywool.productCard.quantityUnit`" in registry

    messages = {}
    for locale in ("en", "en-GB", "de", "de-DE", "fr", "fr-FR", "ru", "ru-RU"):
        data = json.loads((PLUGIN / f"snippet/storefront.{locale}.json").read_text())
        messages[locale] = data["hollywool"]["productCard"]["quantityReduced"]
        assert "%quantity%" in messages[locale]
        assert "%unit%" in messages[locale]

    assert messages["en"] == messages["en-GB"]
    assert messages["de"] == messages["de-DE"]
    assert messages["fr"] == messages["fr-FR"]
    assert messages["ru"] == messages["ru-RU"]
    assert messages["en"] == "Only %quantity% %unit% is available. The quantity is limited to the available amount."
    assert messages["de"] == "Nur %quantity% %unit% ist verfügbar. Die Menge ist auf den verfügbaren Bestand begrenzt."
    assert messages["fr"] == "Seulement %quantity% %unit% est disponible. La quantité est limitée au stock disponible."
    assert messages["ru"] == "Доступен только %quantity% %unit%. Количество ограничено доступным остатком."
