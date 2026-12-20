"""Render the real text element override with the vendored Twig engine."""

import json
import subprocess
from pathlib import Path

import pytest
from bs4 import BeautifulSoup
from tests.shopware.pdp_v2_render import CORE_VIEWS, PLUGIN_VIEWS, RENDER_DIR, SNIPPET_DIR


def render(
    content: str, tmp_path: Path, *, route: str = "", locale: str = "en-GB",
    position: int = 0, listing: int | None = None, section_type: str = "default",
    section_position: str = "main", listing_section: str = "main",
) -> str:
    context = {
        "element": {"id": "intro-slot", "type": "text", "data": {"content": content}, "fieldConfig": {"elements": {}}},
        "block": {"type": "image-text", "position": position, "sectionPosition": section_position},
        "route": route,
    }
    if listing is not None:
        context["section"] = {"type": section_type, "blocks": [
            {"type": "product-listing", "position": listing, "sectionPosition": listing_section}
        ]}
    php = r'''
require $argv[1];
$loader = new HwPdpRender\HwLoader($argv[2], $argv[3]);
$twig = new Twig\Environment($loader, ['autoescape' => 'html']);
$twig->addExtension(new HwPdpRender\HwExtensions(new HwPdpRender\HwTranslations([$argv[4]]), []));
$context = json_decode(stream_get_contents(STDIN), true);
$context['app'] = ['request' => new HwPdpRender\HwRequest(new HwPdpRender\HwRequestAttributes([
    '_route' => $context['route'],
]))];
echo $twig->render('@HwChain/storefront/element/cms-element-text.html.twig', $context);
'''
    result = subprocess.run(
        ["php", "-r", php, str(RENDER_DIR / "hw_twig.php"), str(PLUGIN_VIEWS), str(CORE_VIEWS),
         str(SNIPPET_DIR / f"storefront.{locale}.json")],
        input=json.dumps(context), text=True, capture_output=True, check=True,
    )
    return result.stdout


@pytest.mark.parametrize(("locale", "more", "less"), [
    ("en-GB", "Show more", "Show less"), ("de-DE", "Mehr anzeigen", "Weniger anzeigen"),
    ("fr-FR", "Afficher plus", "Afficher moins"), ("ru-RU", "Показать больше", "Показать меньше"),
])
def test_long_category_intro_has_a_native_disclosure_in_initial_html(tmp_path, locale, more, less):
    content = "<h1>Patterns</h1><p>" + "Long category introduction. " * 16 + "</p>"
    soup = BeautifulSoup(render(content, tmp_path, route="frontend.navigation.page", locale=locale, listing=1), "html.parser")
    intro = soup.select_one(".hw-mobile-category-intro")
    assert not intro.details.has_attr("open")
    summary = intro.details.summary
    region = intro.select_one("#" + summary["aria-controls"])
    assert [label.get_text() for label in summary.select("span")] == [more, less]
    assert region.h1.get_text() == "Patterns"
    assert region.p.get_text() == "Long category introduction. " * 16


@pytest.mark.parametrize(("route", "content", "position", "listing", "section_type", "listing_section"), [
    ("frontend.home.page", "Long text. " * 60, 0, 1, "default", "main"),
    ("frontend.navigation.page", "Short text.", 0, 1, "default", "main"),
    ("frontend.navigation.page", "Long text. " * 60, 2, 1, "default", "main"),
    ("frontend.navigation.page", "Long text. " * 60, 0, 1, "sidebar", "sidebar"),
    ("frontend.navigation.page", "Long text. " * 60, 0, None, "default", "main"),
])
def test_unrelated_category_text_stays_visible(tmp_path, route, content, position, listing, section_type, listing_section):
    html = render(f"<p>{content}</p>", tmp_path, route=route, position=position, listing=listing,
                  section_type=section_type, listing_section=listing_section)
    assert 'class="hw-mobile-category-intro"' not in html
    assert f"<p>{content}</p>" in html


def test_unmarked_content_keeps_existing_output(tmp_path: Path) -> None:
    html = render('<p>Intro</p><img src="/media/a_main.jpg">', tmp_path)
    assert (
        '<p>Intro</p><img loading="lazy" decoding="async" src="/thumbnail/a_main_400x400.jpg">'
        in html
    )
    assert '<details' not in html


def test_category_more_wraps_body_in_details(tmp_path: Path) -> None:
    html = render(
        '<p>Intro</p><div class="hw-category-more"><p>More text</p><div>Nested</div></div>',
        tmp_path,
    )
    soup = BeautifulSoup(html, "html.parser")
    details = soup.select_one("details.hw-category-more")
    assert details is not None
    assert details.summary.get_text() == "Read more"
    assert details.select_one("p").get_text() == "More text"
    assert details.select_one("div").get_text() == "Nested"
    assert soup.select_one(".cms-element-text > p").get_text() == "Intro"


def test_empty_more_does_not_render_details(tmp_path: Path) -> None:
    html = render('<p>Intro</p><div class="hw-category-more">  </div>', tmp_path)
    assert '<p>Intro</p>' in html
    assert '<details' not in html


@pytest.mark.parametrize("content", [
    '<div class="hw-category-more">More</div><div>Always visible</div>',
    '<div class="hw-category-more">One</div><div class="hw-category-more">Two</div>',
    '<div>Intro<div class="hw-category-more">More</div></div>',
])
def test_unsafe_more_marker_preserves_content(content: str, tmp_path: Path) -> None:
    html = render(content, tmp_path)
    assert content in html
    assert '<details' not in html


@pytest.mark.parametrize(("locale", "label"), [
    ("en-GB", "Read more"), ("en", "Read more"),
    ("de-DE", "Mehr lesen"), ("de", "Mehr lesen"),
    ("fr-FR", "Lire la suite"), ("fr", "Lire la suite"),
    ("ru-RU", "Читать дальше"), ("ru", "Читать дальше"),
])
def test_snippet(locale: str, label: str) -> None:
    data = json.loads((SNIPPET_DIR / f"storefront.{locale}.json").read_text(encoding="utf-8"))
    assert data["hollywool"]["category"]["readMore"] == label
