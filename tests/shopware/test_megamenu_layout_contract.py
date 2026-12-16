import json
import re
from pathlib import Path
from xml.etree import ElementTree

from bs4 import BeautifulSoup


PROJECT_ROOT = Path(__file__).resolve().parents[2]
RESOURCES = PROJECT_ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources"
STOREFRONT_STYLES = RESOURCES / "app/storefront/src/scss/base.scss"
VIEWS = RESOURCES / "views/storefront/layout"
SNIPPETS = RESOURCES / "snippet"
CONFIG = RESOURCES / "config/config.xml"
THEME_LAYOUT = PROJECT_ROOT / "theme-project/HollywoolTheme/src/Resources/views/storefront/layout"
GUIDES_HUB_LINK = (
    "seoUrl('frontend.navigation.page', { navigationId: "
    "(config('HollywoolPerf.config.guidesCategory') ?? hollywool_config_default('guidesCategory')) })"
)
GUIDES_HUB_ID = "d8b700b513d5405acdde0701e11d787c"
FOOTER_GUIDES_ID = "d3f27da3ca745e1b47f040176b55ab2c"


def test_megamenu_links_wrap_inside_their_columns() -> None:
    template = STOREFRONT_STYLES.read_text(encoding="utf-8")
    match = re.search(r"\.navigation-flyout-link\s*\{(?P<rule>[^}]*)\}", template)

    assert match is not None
    rule = match.group("rule")
    assert "overflow-wrap: anywhere;" in rule
    assert "text-wrap: wrap;" in rule
    assert "white-space: normal;" in rule
    assert "white-space: nowrap;" not in rule


def test_guides_are_top_level_and_not_inside_yarn_navigation() -> None:
    navbar = (VIEWS / "navbar/navbar.html.twig").read_text(encoding="utf-8")
    offcanvas = THEME_LAYOUT / "navigation/offcanvas/navigation.html.twig"
    source = offcanvas.read_text(encoding="utf-8")
    mobile = BeautifulSoup(source, "html.parser")
    desktop = BeautifulSoup(
        (THEME_LAYOUT / "header/hw-desktop-catalog.html.twig").read_text(encoding="utf-8"),
        "html.parser",
    )

    assert "{{ parent() }}" in navbar
    assert navbar.index("{{ parent() }}") < navbar.index("data-hw-guides-nav")
    assert GUIDES_HUB_LINK in navbar

    # The native AJAX category fragment must not duplicate the root shortcut.
    for fragment in ("categories.html.twig", "item-link.html.twig"):
        fragment_source = (VIEWS / "navigation/offcanvas" / fragment).read_text(encoding="utf-8")
        assert "data-hw-guides-nav" not in fragment_source
    guides = mobile.select("a[data-hw-guides-nav]")
    assert len(guides) == 1
    link = guides[0]
    directory = mobile.select_one("nav.hw-mobile-catalog-directory")
    assert link.parent is directory
    assert directory.find_all("a", recursive=False)[-1] is link
    assert source.index("layout_navigation_offcanvas_navigation_placeholder") < source.index(
        "hw-mobile-catalog-directory"
    )
    assert (
        "set guidesId = config('HollywoolPerf.config.guidesCategory') "
        "?? hollywool_config_default('guidesCategory')" in source
    )
    assert link["href"] == "{{ seoUrl('frontend.navigation.page', { navigationId: guidesId }) }}"
    assert link.get_text(strip=True) == "{{ 'hollywool.navigation.guides'|trans|sw_sanitize }}"
    guard = re.search(r"{% if guidesId %}(.*?){% endif %}", source, re.DOTALL)
    assert guard and "data-hw-guides-nav" in guard.group(1)
    # Audit D11: the visible label is enough; a stray title rendered a tooltip.
    assert not link.has_attr("title")

    desktop_guides = desktop.select("a[data-hw-guides-nav]")
    assert len(desktop_guides) == 1
    assert desktop_guides[0].find_parent(attrs={"role": "tabpanel"}) is None
    config = ElementTree.parse(CONFIG)
    assert config.findtext(".//card/*[name='guidesCategory']/defaultValue") == GUIDES_HUB_ID


def test_guides_top_level_label_exists_in_every_live_locale() -> None:
    navbar = (VIEWS / "navbar/navbar.html.twig").read_text(encoding="utf-8")
    footer = (VIEWS / "footer/footer.html.twig").read_text(encoding="utf-8")
    assert "hollywool.navigation.guides" in navbar
    assert "hollywool.navigation.guides" in footer
    assert (
        "category.id == (config('HollywoolPerf.config.guidesFooterParentCategory') "
        "?? hollywool_config_default('guidesFooterParentCategory'))"
        in footer
    )
    assert GUIDES_HUB_LINK in footer
    config = ElementTree.parse(CONFIG)
    assert config.findtext(".//card/*[name='guidesFooterParentCategory']/defaultValue") == FOOTER_GUIDES_ID
    assert "frontend.guide.yarn_substitutes_hub" not in footer

    expected = {
        "en-GB": "Guides",
        "de-DE": "Ratgeber",
        "fr-FR": "Guides",
        "ru-RU": "Гайды",
    }

    for locale, label in expected.items():
        snippet = json.loads((SNIPPETS / f"navigation.{locale}.json").read_text(encoding="utf-8"))
        assert snippet["hollywool"]["navigation"]["guides"] == label
