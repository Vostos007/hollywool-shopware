"""meta.html.twig contract (audit SEO-01/SEO-02): CMS pages get real titles,
canonical and hreflang.

The system contact page is entity-locked (its metaTitle cannot be written
through the Admin API), so the title comes from translatable storefront
snippets selected by the configured CMS page id. The canonical fallback takes the address from
the core HreflangLoader entry of the REQUEST locale — never by string-prefixing
— and yields to the core block whenever a canonical is already set.
"""

from __future__ import annotations

from pathlib import Path
from xml.etree import ElementTree

ROOT = Path(__file__).resolve().parents[2]
TEMPLATE = (
    ROOT / "shopware/custom/plugins/HollywoolPerf/src"
    / "Resources/views/storefront/layout/meta.html.twig"
)


def _twig() -> str:
    return TEMPLATE.read_text(encoding="utf-8")


def test_contact_title_is_scoped_to_the_configured_cms_page() -> None:
    twig = _twig()
    title_macro = twig.split('{% endmacro', 1)[0]
    assert (
        "hwContactCmsPage = config('HollywoolPerf.config.contactCmsPage') "
        "?? hollywool_config_default('contactCmsPage')"
        in title_macro
    )
    assert "and page.cmsPage.id == hwContactCmsPage" in title_macro
    assert "hwKey = 'hollywool.seo.contactTitle'" in title_macro
    config = ElementTree.parse(ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/config.xml")
    assert config.findtext(".//card/*[name='contactCmsPage']/defaultValue") == "019d8c8dbec37090819dd1100d5bf7b8"
    # the fallback must stay in place for every other page
    assert "page.cmsPage.translated.metaTitle" in twig


def test_contact_description_is_scoped_to_the_same_cms_page() -> None:
    twig = _twig()
    description = twig.split("{% endmacro", 1)[1]
    assert (
        "hwContactCmsPage = config('HollywoolPerf.config.contactCmsPage') "
        "?? hollywool_config_default('contactCmsPage')"
        in description
    )
    assert "and page.cmsPage.id == hwContactCmsPage" in description
    assert "hwSnippetDescKey = 'hollywool.seo.contactDescription'" in description
    # page-level meta description must still win over the fallback
    assert "page.metaInformation.metaDescription" in twig


def test_canonical_stays_out_of_the_meta_template() -> None:
    """Разведение canonical и hreflang (review 04.10): self-canonical и политика
    индексации живут там, где жили до этого; шаблон не добавляет canonical.
    Зеркало tests/shopware/test_seo_hreflang_generic_labels.py."""
    twig = _twig()
    assert 'rel="canonical"' not in twig
    assert "noindex" not in twig
    # hreflang остаётся зоной ядра: шаблон не перечисляет локали сам
    assert "x-default" not in twig
