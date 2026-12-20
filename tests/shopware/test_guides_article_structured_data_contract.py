from pathlib import Path
from xml.etree import ElementTree


ROOT = Path(__file__).resolve().parents[2]
TEMPLATE = ROOT / (
    "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/"
    "layout/structured-data/json-ld-webpage.html.twig"
)


def test_guides_children_are_articles_and_other_pages_keep_core_markup() -> None:
    source = TEMPLATE.read_text(encoding="utf-8")

    assert (
        "hwGuidesHubId = (config('HollywoolPerf.config.guidesCategory') "
        "?? hollywool_config_default('guidesCategory'))"
        in source
    )
    config = ElementTree.parse(ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/config.xml")
    assert config.findtext(".//card/*[name='guidesCategory']/defaultValue") == "d8b700b513d5405acdde0701e11d787c"
    assert "hwActiveCategory = page.category ?? null" in source
    assert "hwActiveCategory.parentId == hwGuidesHubId" in source
    assert "app.request.attributes.get('_route') == 'frontend.navigation.page'" in source
    assert "'@type': 'Article'" in source
    assert "headline: hwActiveCategory.translated.name" in source
    assert "inLanguage: context.languageInfo.localeCode" in source
    assert "datePublished: hwActiveCategory.createdAt|date('c')" in source
    assert "dateModified: (hwActiveCategory.updatedAt ?: hwActiveCategory.createdAt)|date('c')" in source
    assert "'@id': app.request.schemeAndHttpHost ~ '/#organization'" in source
    assert "'@id': hwCanonical" in source
    assert "{{ parent() }}" in source
