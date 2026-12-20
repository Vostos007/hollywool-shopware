"""Render the public /kits/ list template with cards and empty state."""

import json
import re
import subprocess
from pathlib import Path

from bs4 import BeautifulSoup

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolKnittingKits"
TWIG = PLUGIN / "src/Resources/views/storefront/page/kit/list.html.twig"
INDEX_TWIG = PLUGIN / "src/Resources/views/storefront/page/kit/index.html.twig"
CONTROLLER = PLUGIN / "src/Storefront/Controller/KitPageController.php"
SNIPPETS_DIR = PLUGIN / "src/Resources/snippet"
AUTOLOAD = Path(__file__).with_name("pdp_v2_render") / "autoload_twig.php"
CORE_THUMBNAIL = Path(__file__).with_name("pdp_v2_render") / "core_views/storefront/utilities/thumbnail.html.twig"
RENDER = r"""
require $argv[1];
$template = str_replace(['{% sw_extends', '{% sw_include'], ['{% extends', '{% include'], file_get_contents($argv[2]));
// Shopware compiles {% sw_thumbnails 'name' with {...} %} into an include of the core thumbnail utility.
$template = preg_replace("/\\{%\\s*sw_thumbnails\\s+'[^']*'\\s+with/", "{% include '@Storefront/storefront/utilities/thumbnail.html.twig' with", $template);
$templates = [
    'kit_list' => $template,
    '@Storefront/storefront/base.html.twig' => '{% block base_head %}{% endblock %}{% block base_content %}{% endblock %}',
    '@Storefront/storefront/utilities/thumbnail.html.twig' => file_get_contents($argv[5]),
];
foreach (glob(dirname($argv[2]) . '/_*.html.twig') as $partial) {
    $templates['@HollywoolKnittingKits/storefront/page/kit/' . basename($partial)] = str_replace(
        ['{% sw_extends', '{% sw_include'], ['{% extends', '{% include'], file_get_contents($partial)
    );
}
$loader = new Twig\Loader\ArrayLoader($templates);
$twig = new Twig\Environment($loader);
$twig->addFilter(new Twig\TwigFilter('trans', static function ($value, $params = []) {
    if ($params) {
        return $value . '(' . implode(',', array_map(static fn ($k, $v) => "$k=$v", array_keys($params), $params)) . ')';
    }
    return $value;
}));
$twig->addFilter(new Twig\TwigFilter('sw_sanitize', static fn ($value) => $value));
// Shopware 6.7 UrlEncodingTwigFilter::encodeMediaUrl(?Entity $media): a URL string is a TypeError
// in production (500 on /kits/ 10.12), so the stub refuses scalars the same way.
$twig->addFilter(new Twig\TwigFilter('sw_encode_media_url', static function ($media) {
    if ($media !== null && !is_array($media) && !is_object($media)) {
        throw new TypeError('sw_encode_media_url expects a media entity, got ' . get_debug_type($media));
    }
    return is_array($media) ? ($media['url'] ?? null) : ($media->url ?? null);
}));
$twig->addFilter(new Twig\TwigFilter('sw_encode_url', static fn ($url) => $url));
$twig->addFunction(new Twig\TwigFunction('feature', static fn ($flag) => false));
$breakpoints = ['xs' => 0, 'sm' => 576, 'md' => 768, 'lg' => 992, 'xl' => 1200, 'xxl' => 1400];
$twig->addFunction(new Twig\TwigFunction('theme_config', static fn ($key) => $breakpoints[substr((string) $key, strlen('breakpoint.'))] ?? null));
$twig->addFunction(new Twig\TwigFunction('asset', static fn ($p) => '/' . ltrim((string) $p, '/')));
$twig->addFunction(new Twig\TwigFunction('path', static function ($route, $params = []) {
    if ($route === 'frontend.hollywool.kit.page') {
        $query = array_diff_key($params, ['patternKey' => true]);
        return '/kit/' . ($params['patternKey'] ?? '') . '/' . ($query ? '?' . http_build_query($query) : '');
    }
    if ($route === 'frontend.home.page') {
        return '/';
    }
    if ($route === 'frontend.hollywool.kit.index') {
        return '/kits/' . ($params ? '?' . http_build_query($params) : '');
    }
    return '/' . $route;
}));
$kits = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
$extra = isset($argv[4]) ? json_decode($argv[4], true, 512, JSON_THROW_ON_ERROR) : [];
echo $twig->render('kit_list', ['kits' => $kits] + $extra);
"""


def _render(kits: list[dict], extra: dict | None = None) -> BeautifulSoup:
    result = subprocess.run(
        ["php", "-r", RENDER, str(AUTOLOAD), str(TWIG), json.dumps(kits), json.dumps(extra or {}), str(CORE_THUMBNAIL)],
        check=True,
        capture_output=True,
        text=True,
        timeout=30,
    )
    return BeautifulSoup(result.stdout, "html.parser")


def test_kit_list_renders_cards_with_links_cover_and_counts() -> None:
    soup = _render(
        [
            {
                "patternKey": "alpha-hat",
                "name": "Alpha Hat",
                "sizeCount": 3,
                "colourCount": 2,
                "pattern": {"cover": {"media": {"url": "https://cdn.example/alpha.jpg"}}},
            },
            {
                "patternKey": "beta-socks",
                "name": "Beta Socks",
                "sizeCount": 1,
                "colourCount": 0,
                "pattern": {"cover": None},
            },
        ]
    )
    assert soup.select_one("h1.hwkl__title") is not None
    assert soup.select_one("p.hwkl__lead") is not None
    assert soup.select_one('link[rel="stylesheet"][href="/bundles/hollywoolknittingkits/kit-page.css"]') is not None

    cards = soup.select("a.hwkl__card")
    assert len(cards) == 2
    assert cards[0]["href"] == "/kit/alpha-hat/"
    assert cards[0].select_one("h2.hwkl__name").get_text(strip=True) == "Alpha Hat"
    img = cards[0].select_one("img.hwkl__img")
    assert img is not None and img["src"] == "https://cdn.example/alpha.jpg"
    meta0 = cards[0].select_one("p.hwkl__meta").get_text(" ", strip=True)
    assert "hwKit.list.sizes(%count%=3)" in meta0
    assert "hwKit.list.colours(%count%=2)" in meta0

    assert cards[1]["href"] == "/kit/beta-socks/"
    assert cards[1].select_one("img.hwkl__img") is None
    assert cards[1].select_one(".hwkl__placeholder") is not None
    meta1 = cards[1].select_one("p.hwkl__meta").get_text(" ", strip=True)
    assert "hwKit.list.sizes(%count%=1)" in meta1
    assert "hwKit.list.colours" not in meta1


def test_kit_list_cover_uses_thumbnail_srcset_sized_to_the_card() -> None:
    """A 171 px phone card must not pull the 1200 px original: srcset by width, sizes by grid column."""
    thumbs = [
        {"width": 107, "height": 160, "url": "https://cdn.example/t/boom_107x160.jpg"},
        {"width": 373, "height": 560, "url": "https://cdn.example/t/boom_373x560.jpg"},
        {"width": 1067, "height": 1600, "url": "https://cdn.example/t/boom_1067x1600.jpg"},
    ]
    soup = _render(
        [
            {
                "patternKey": "boomerang-socks",
                "name": "Boomerang Socks",
                "sizeCount": 2,
                "colourCount": 3,
                "pattern": {"cover": {"media": {"url": "https://cdn.example/boom.jpg", "thumbnails": thumbs}}},
            }
        ]
    )
    img = soup.select_one("a.hwkl__card img.hwkl__img")
    assert img is not None
    assert img["loading"] == "lazy"
    assert img["alt"] == "Boomerang Socks"
    srcset = img["srcset"]
    for t in thumbs:
        assert f"{t['url']} {t['width']}w" in srcset
    assert "https://cdn.example/boom.jpg" not in srcset, "the original must not be a srcset candidate"
    assert img["sizes"] == (
        "(min-width: 1320px) 290px, (min-width: 1024px) calc((100vw - 160px) / 4 * 1), "
        "(min-width: 768px) calc((100vw - 86px) / 3 * 1), calc((100vw - 62px) / 2 * 1)"
    )


def test_kit_list_landscape_cover_asks_for_width_that_fills_the_square_by_height() -> None:
    """object-fit: cover fills a square card by height for a 3:2 cover, so the needed width is 1.5x the card."""
    media = {
        "url": "https://cdn.example/wide.jpg",
        "metaData": {"width": 1600, "height": 1067},
        "thumbnails": [{"width": 560, "height": 373, "url": "https://cdn.example/t/wide_560x373.jpg"}],
    }
    soup = _render(
        [{"patternKey": "wide", "name": "Wide", "sizeCount": 1, "colourCount": 0, "pattern": {"cover": {"media": media}}}]
    )
    sizes = soup.select_one("img.hwkl__img")["sizes"]
    assert sizes.startswith("(min-width: 1320px) 435px, ")
    assert sizes.endswith("calc((100vw - 62px) / 2 * 1.5)")


def test_kit_list_renders_empty_state() -> None:
    soup = _render([])
    assert soup.select("a.hwkl__card") == []
    empty = soup.select_one("p.hwkl__empty")
    assert empty is not None and "hwKit.list.empty" in empty.get_text(strip=True)


def test_kit_list_breadcrumbs_and_kit_page_kits_crumb_link() -> None:
    soup = _render([])
    crumbs = soup.select("nav.hwkl__crumbs li.breadcrumb-item")
    assert len(crumbs) == 3
    home_link = crumbs[0].select_one("a")
    assert home_link is not None and home_link["href"] == "/"
    assert crumbs[1].select_one("a") is None
    assert "active" in crumbs[2].get("class", [])
    assert crumbs[2].get("aria-current") == "page"
    assert crumbs[2].select_one("a") is None

    index_src = INDEX_TWIG.read_text(encoding="utf-8")
    assert (
        "<li class=\"breadcrumb-item\"><a href=\"{{ path('frontend.hollywool.kit.index') }}\">"
        "{{ 'hwKit.crumb.kits'|trans|sw_sanitize }}</a></li>"
    ) in index_src


def test_kit_index_routes_not_http_cached_and_redirect_strips_query() -> None:
    src = CONTROLLER.read_text(encoding="utf-8")
    for route_name in ("frontend.hollywool.kit.index_noslash", "frontend.hollywool.kit.index"):
        pattern = rf"#\[Route\([^)]*name:\s*'{re.escape(route_name)}'[^)]*defaults:\s*\['_httpCache'\s*=>\s*false\]"
        assert re.search(pattern, src, re.DOTALL), f"{route_name} must disable _httpCache"

    index_body = src.split("public function index(", 1)[1].split("public function page(", 1)[0]
    # Only the whitelisted type survives the slash redirect; no other query is passed through.
    assert "redirectToRoute('frontend.hollywool.kit.index', $type !== null ? ['type' => $type] : [], Response::HTTP_MOVED_PERMANENTLY)" in index_body
    assert "$type = KitTypes::slug($request->query->get('type'));" in index_body
    assert "catch (BadRequestException)" in index_body
    assert "$request->query->all()" not in index_body
    assert "$response->headers->set('Cache-Control', 'private, no-store');" in index_body


def _symfony_plural(locale: str, template: str, count: int) -> str:
    parts = template.split("|")
    assert all(not p.startswith(("{", "[", "]")) for p in parts), f"interval syntax breaks 21+: {template}"
    if locale.startswith("ru"):
        if count % 10 == 1 and count % 100 != 11:
            idx = 0
        elif 2 <= count % 10 <= 4 and not (12 <= count % 100 <= 14):
            idx = 1
        else:
            idx = 2
    elif locale.startswith("fr"):
        idx = 0 if count in (0, 1) else 1
    else:
        idx = 0 if count == 1 else 1
    return parts[idx].replace("%count%", str(count))


def test_kit_list_pluralization_all_locales() -> None:
    expected = {
        "ru-RU": {
            "sizes": {1: "1 размер", 2: "2 размера", 5: "5 размеров", 21: "21 размер"},
            "colours": {1: "1 цвет", 2: "2 цвета", 5: "5 цветов", 21: "21 цвет"},
        },
        "de-DE": {
            "sizes": {1: "1 Größe", 2: "2 Größen", 5: "5 Größen", 21: "21 Größen"},
            "colours": {1: "1 Farbe", 2: "2 Farben", 5: "5 Farben", 21: "21 Farben"},
        },
        "en-GB": {
            "sizes": {1: "1 size", 2: "2 sizes", 5: "5 sizes", 21: "21 sizes"},
            "colours": {1: "1 colour", 2: "2 colours", 5: "5 colours", 21: "21 colours"},
        },
        "fr-FR": {
            "sizes": {1: "1 taille", 2: "2 tailles", 5: "5 tailles", 21: "21 tailles"},
            "colours": {1: "1 couleur", 2: "2 couleurs", 5: "5 couleurs", 21: "21 couleurs"},
        },
    }
    for locale, keys in expected.items():
        data = json.loads((SNIPPETS_DIR / f"storefront.{locale}.json").read_text(encoding="utf-8"))
        for key, cases in keys.items():
            tpl = data["hwKit"]["list"][key]
            for count, want in cases.items():
                assert _symfony_plural(locale, tpl, count) == want, f"{locale} {key} {count}"


def test_kit_list_card_opens_size_with_visible_pdf() -> None:
    """The card links to the size the builder chose (first size with a visible PDF), via ?size=."""
    soup = _render(
        [
            {"patternKey": "epsilon-partial-pdf", "sizeKey": "eps-m", "name": "Epsilon", "sizeCount": 2, "colourCount": 2, "pattern": {}},
            {"patternKey": "plain", "sizeKey": "", "name": "Plain", "sizeCount": 1, "colourCount": 1, "pattern": {}},
        ]
    )
    hrefs = [a["href"] for a in soup.select("a.hwkl__card")]
    assert hrefs == ["/kit/epsilon-partial-pdf/?size=eps-m", "/kit/plain/"]


def test_kit_list_type_chips_and_filtered_heading() -> None:
    """Patterns-like sections: chips for types that have kits, the chosen one is current."""
    counts = {"socks": 9, "hats": 11}
    soup = _render([], {"kitType": "socks", "kitTypeCounts": counts, "kitTotal": 42})
    chips = soup.select(".hwkl__types .hwkl__type")
    assert [a["href"] for a in chips] == ["/kits/", "/kits/?type=socks", "/kits/?type=hats"]
    assert [a.get_text(" ", strip=True) for a in chips] == ["hwKit.list.allTypes 42", "hwKit.type.socks 9", "hwKit.type.hats 11"]
    current = soup.select('.hwkl__type[aria-current="page"]')
    assert [a["href"] for a in current] == ["/kits/?type=socks"]
    assert "hwKit.type.socks" in soup.select_one(".hwkl__title").get_text()
    crumbs = [li.get_text(strip=True) for li in soup.select(".hwkl__crumbs li")]
    assert crumbs[-2:] == ["hwKit.crumb.kits", "hwKit.type.socks"]

    unfiltered = _render([], {"kitType": None, "kitTypeCounts": counts, "kitTotal": 42})
    assert [a["href"] for a in unfiltered.select('.hwkl__type[aria-current="page"]')] == ["/kits/"]
    assert unfiltered.select_one(".hwkl__title").get_text(strip=True) == "hwKit.list.title"
    assert _render([]).select_one(".hwkl__types") is None


def test_kit_type_snippets_exist_in_all_locales() -> None:
    import json as _json
    snippets = SNIPPETS_DIR
    for loc in ("ru-RU", "en-GB", "de-DE", "fr-FR"):
        data = _json.loads((snippets / f"storefront.{loc}.json").read_text(encoding="utf-8"))["hwKit"]
        assert set(data["type"]) == {"socks", "hats", "sweaters", "cardigans-tops", "shawls-scarves", "gloves-mittens"}, loc
        assert all(v.strip() for v in data["type"].values()), loc
        assert data["list"]["allTypes"].strip() and data["list"]["typesLabel"].strip(), loc


ZOOM_RENDER = r"""
require $argv[1];
$loader = new Twig\Loader\ArrayLoader(['zoom' => $argv[2] . '{{ chosenZoomUrl }}']);
$twig = new Twig\Environment($loader);
$twig->addFilter(new Twig\TwigFilter('sw_encode_media_url', static fn ($media) => is_array($media) ? ($media['url'] ?? null) : null));
echo $twig->render('zoom', ['hwkChosen' => json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR)]);
"""


def _chosen_zoom_url(chosen: dict) -> str:
    """Render the template's own chosenZoomUrl lines for one chosen shade."""
    src = INDEX_TWIG.read_text(encoding="utf-8")
    start = src.index("{% set chosenZoomUrl")
    end = src.index("{% if chosenThumbUrl and chosenZoomUrl %}", start)
    result = subprocess.run(
        ["php", "-r", ZOOM_RENDER, str(AUTOLOAD), src[start:end], json.dumps(chosen)],
        check=True, capture_output=True, text=True, timeout=30,
    )
    return result.stdout.strip()


def test_chosen_shade_zoom_opens_its_own_cover_not_the_line_promo_photo() -> None:
    # Kremke Sole Mate 26 Navy Blue: cover is the shade, the second photo is the shared green promo
    # of the whole line. "Large photo" must open the chosen shade (owner complaint 11.12).
    cover = {"url": "/media/navy-26.png"}
    chosen = {"product": {
        "cover": {"mediaId": "c1", "media": cover},
        "media": [{"mediaId": "c1", "media": cover}, {"mediaId": "p2", "media": {"url": "/media/sole-mate-promo.png"}}],
    }}
    assert _chosen_zoom_url(chosen) == "/media/navy-26.png"
    assert _chosen_zoom_url({"product": {"cover": None, "media": []}}) == ""


def test_kit_list_sizes_formula_matches_measured_live_grid() -> None:
    """Card widths measured on hollywool.eu/kits/ 12.12: 390->164, 1024->216, 1280->280, 1440->290 px."""
    def width(vw: int) -> float:
        if vw >= 1320:
            return 290
        if vw >= 1024:
            return (vw - 160) / 4
        if vw >= 768:
            return (vw - 86) / 3
        return (vw - 62) / 2
    for vw, measured in {390: 164, 1024: 216, 1280: 280, 1440: 290}.items():
        assert abs(width(vw) - measured) <= 1, (vw, width(vw), measured)
    twig = TWIG.read_text()
    for part in ("(min-width: 1320px) ' ~ (290 *", "calc((100vw - 160px) / 4 *", "calc((100vw - 86px) / 3 *", "calc((100vw - 62px) / 2 *"):
        assert part in twig, part
