import json
from pathlib import Path

from tests.storefront_assets import hollywool_perf_global_assets


ROOT = Path(__file__).resolve().parents[2]
SNIPPET_DIR = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet"


def test_category_intro_javascript_only_restores_scroll_on_close() -> None:
    meta = hollywool_perf_global_assets(ROOT)
    assert "function bindMobileCategoryIntros(root)" in meta
    assert "bindMobileCategoryIntros(document);" in meta
    assert "details.addEventListener('toggle'" in meta
    assert "if (details.open) return;" in meta
    assert "window.scrollY + top - 72" in meta
    assert "function setMobileCategoryIntroExpanded(" not in meta


def test_category_intro_labels_exist_in_all_active_snippet_variants() -> None:
    expected = {
        "storefront.en.json": ("Show more", "Show less"),
        "storefront.en-GB.json": ("Show more", "Show less"),
        "storefront.de.json": ("Mehr anzeigen", "Weniger anzeigen"),
        "storefront.de-DE.json": ("Mehr anzeigen", "Weniger anzeigen"),
        "storefront.fr.json": ("Afficher plus", "Afficher moins"),
        "storefront.fr-FR.json": ("Afficher plus", "Afficher moins"),
        "storefront.ru.json": ("Показать больше", "Показать меньше"),
        "storefront.ru-RU.json": ("Показать больше", "Показать меньше"),
    }

    for filename, labels in expected.items():
        payload = json.loads((SNIPPET_DIR / filename).read_text())
        intro = payload["hollywool"]["categoryIntro"]
        assert (intro["showMore"], intro["showLess"]) == labels
