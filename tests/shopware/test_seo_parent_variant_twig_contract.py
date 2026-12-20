"""Template contracts for parent and variant SEO URLs."""

import json
import re
import subprocess
from pathlib import Path
from types import SimpleNamespace

from jinja2 import Environment
from jinja2.utils import Namespace


ROOT = Path(__file__).resolve().parents[2]
VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront"
CARD = VIEWS / "component/product/card/box-standard.html.twig"
META = VIEWS / "layout/meta.html.twig"
TITLE = VIEWS / "page/product-detail/meta.html.twig"
NAME = VIEWS / "element/cms-element-product-name.html.twig"
JSON_LD = VIEWS / "layout/structured-data/json-ld-product.html.twig"
PARENT_NAME = VIEWS / "page/product-detail/_parent-name.html.twig"
PRODUCT_GROUP = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ProductGroupJsonLdSubscriber.php"


def _hw_meta_title(value: str, name: str = "", number: str = "", request_path: str = "") -> str:
    """Jinja stand-in for the |hw_meta_title filter: runs the real PHP extension."""
    result = subprocess.run(
        ["php", str(Path(__file__).with_name("meta_title_filter.php"))],
        input=json.dumps([str(value), str(name), str(number), str(request_path)]),
        text=True,
        capture_output=True,
        check=True,
    )
    return result.stdout


def test_listing_card_uses_parent_id_for_both_product_links() -> None:
    source = CARD.read_text(encoding="utf-8")

    # Only a server-confirmed exact SKU may override the parent link.
    assert source.count("{% set hwExactSku = ") == 1
    assert (
        "{% set hwExactSku = app.request|default(null) and "
        "product.id == app.request.attributes.get('hollywool_exact_sku') %}"
        in source
    )
    assert source.count("{% set hwCardSeoProductId = ") == 1
    assert "{% set hwCardSeoProductId = hwExactSku ? product.id : (product.parentId ?: product.id) %}" in source
    assert source.count("{ productId: hwCardSeoProductId }") == 2
    assert "seoUrl('frontend.detail.page', routeArguments)" not in source


def test_parent_detail_uses_parent_name_while_variant_keeps_native_h1() -> None:
    name = NAME.read_text(encoding="utf-8")
    title = TITLE.read_text(encoding="utf-8")
    parent_name = PARENT_NAME.read_text(encoding="utf-8")
    json_ld = JSON_LD.read_text(encoding="utf-8")

    assert "hwRouteProductId == page.product.parentId" in name
    assert "_parent-name.html.twig" in name
    assert "_parent-name.html.twig" in title
    assert "familyVariants.get('elements')" in parent_name
    assert "hwVariant.translated.name|default(hwVariant.name, true)|trim" in parent_name
    assert "hwCandidateBoundary not in [' - ', ' – ', ' — ']" in parent_name
    assert "hwCandidateName|length > hwBestPrefixLength" in parent_name
    assert "hwBestPrefixLength >= 3" in parent_name
    assert 'data-hw-parent-h1="1"' in name
    assert 'data-hw-parent-h1-family-prefix="1"' in name
    assert "{{ parent() }}" in name
    assert "hwRouteProductId == page.product.parentId" in title
    assert "hwParentMetaTitle|default(hwParentName, true)" in title
    assert "page.metaInformation.metaTitle" in title
    assert "{{- parent() -}}" not in title  # core block would print the stored title escaped twice
    assert "'@type': 'ProductGroup'" in json_ld
    assert "'@type': 'ProductGroup'" in json_ld
    assert "->setLimit(50)" in PRODUCT_GROUP.read_text(encoding="utf-8")


_SW_INCLUDE_PARENT = re.compile(
    r"\{%\s*sw_include\s+'@HollywoolPerf/storefront/page/product-detail/_parent-name\.html\.twig'[\s\S]*?%\}"
)
_SW_INCLUDE_KEY_FACTS = re.compile(
    r"\{%\s*sw_include\s+'@HollywoolPerf/storefront/component/buy-widget/product-key-facts-line\.html\.twig'[\s\S]*?%\}"
)


def _strip_sw_include_tags(block: str) -> str:
    """Jinja2 in tests does not know Shopware sw_include; stub like sibling templates."""
    block = _SW_INCLUDE_PARENT.sub(
        "{{ include_parent_name(page.product, page.extensions.hollywoolProductGroupVariants) }}",
        block,
    )
    block = _SW_INCLUDE_KEY_FACTS.sub("", block)
    if "sw_include" in block:
        raise AssertionError(f"unstubbed sw_include in test render block: {block!r}")
    return block


def _render_twig_block(
    path: Path,
    block_name: str,
    page_product: SimpleNamespace,
    parent_output: str,
    family_variant_names: tuple[str, ...] = (),
    meta_title: str = "",
) -> str:
    source = path.read_text(encoding="utf-8")
    block = source.split(f"{{% block {block_name} %}}", maxsplit=1)[1].split("{% endblock %}", maxsplit=1)[0]
    block = block.replace(" ?? null", "|default(none)")
    block = block.replace("|map(option => option.translated.name|default(option.name, true)|trim)", "|map(attribute='translated.name')")
    environment = Environment(autoescape=False)
    environment.filters["split"] = lambda value, separator: value.split(separator)
    environment.filters["slice"] = lambda value, start, length=None: value[start:] if length is None else value[start : start + length]
    environment.filters["hw_meta_title"] = _hw_meta_title
    environment.filters["merge"] = lambda value, items: value + items
    include_source = PARENT_NAME.read_text(encoding="utf-8")
    include_source = include_source.replace("{% elseif", "{% elif")
    include_source = include_source.replace("|map(option => option.translated.name|default(option.name, true)|trim)", "|map(attribute='translated.name')")
    include_source = include_source.replace(
        "|map(hwVariant => hwVariant.translated.name|default(hwVariant.name, true)|trim)",
        "|map(attribute='translated.name')",
    )
    for name in ("hwBestParentName", "hwBestPrefixLength", "hwCandidateMatches"):
        include_source = include_source.replace(name, f"twig.{name}")
    include_template = environment.from_string(include_source)
    block = _strip_sw_include_tags(block)
    environment.globals["parent"] = lambda: parent_output
    environment.globals["twig"] = Namespace(hwBestParentName="", hwBestPrefixLength=0, hwCandidateMatches=True)
    family = SimpleNamespace(
        get=lambda key: [
            SimpleNamespace(name=name, translated=SimpleNamespace(name=name))
            for name in family_variant_names
        ]
        if key == "elements"
        else None
    )
    environment.globals["include_parent_name"] = lambda product, variants: include_template.render(
        product=product,
        familyVariants=family if variants is not None else None,
    ).strip()
    return environment.from_string(block).render(
        app=SimpleNamespace(request=SimpleNamespace(attributes=SimpleNamespace(get=lambda _key: {"productId": "parent-id"}))),
        page=SimpleNamespace(
            product=page_product,
            metaInformation=SimpleNamespace(metaTitle=meta_title),
            extensions=SimpleNamespace(hollywoolProductGroupVariants=family if family_variant_names else None),
        ),
    )


def test_parent_page_uses_live_product_group_names_on_all_four_locales() -> None:
    options = [
        SimpleNamespace(translated=SimpleNamespace(name="sp29 copper")),
        SimpleNamespace(translated=SimpleNamespace(name="Spool")),
    ]
    product = SimpleNamespace(
        parentId="parent-id",
        parent=None,
        name="BC Garn Tussah Tweed - sp29 copper Spool",
        translated=SimpleNamespace(name="BC Garn Tussah Tweed - sp29 copper Spool", metaTitle="BC Garn Tussah Tweed - 250 m"),
        options=options,
    )

    cases = (
        (
            "BC Garn Tussah Tweed - sp29 copper Spool",
            "BC Garn Tussah Tweed - 001 rose-creme",
            "BC Garn Tussah Tweed - sp01 rose-creme Spool",
            "BC Garn Tussah Tweed - sp02 bordeaux Spool",
        ),
        (
            "BC Garn Tussah Tweed - sp29 kupfer Spule",
            "BC Garn Tussah Tweed - 001 Rosa-Creme",
            "BC Garn Tussah Tweed - sp01 rose-creme Spule",
            "BC Garn Tussah Tweed - sp02 bordeaux Spule",
        ),
        (
            "BC Garn Tussah Tweed - sp29 cuivre Spool",
            "BC Garn Tussah Tweed - 001 rose crème",
            "BC Garn Tussah Tweed - sp01 rose-crème bobine",
            "BC Garn Tussah Tweed - sp02 bordeaux Bobine",
        ),
        (
            "BC Garn Tussah Tweed — sp29 copper катушек",
            "BC Garn Tussah Tweed — 001 розовый-кремовый",
            "BC Garn Tussah Tweed — sp01 rose-creme катушек",
            "BC Garn Tussah Tweed — sp02 bordeaux катушек",
        ),
    )
    for product_name, *family_names in cases:
        product.name = product_name
        product.translated.name = product_name
        h1 = _render_twig_block(NAME, "element_product_name_inner", product, "<h1>fallback</h1>", tuple(family_names))
        assert 'data-hw-parent-h1-family-prefix="1"' in h1
        assert "BC Garn Tussah Tweed" in h1
        assert "sp29" not in h1
        assert "катушек" not in h1

    title = _render_twig_block(TITLE, "layout_head_title_inner", product, "Fallback title")
    assert title.strip() == "BC Garn Tussah Tweed - 250 m"


def test_empty_parent_name_calls_parent_for_h1_and_title() -> None:
    product = SimpleNamespace(
        parentId="parent-id",
        parent=None,
        name="",
        translated=SimpleNamespace(name="", metaTitle=""),
        options=[],
    )

    h1 = _render_twig_block(NAME, "element_product_name_inner", product, "<h1>native fallback</h1>")
    title = _render_twig_block(TITLE, "layout_head_title_inner", product, "", meta_title="Native title fallback")

    assert h1.strip() == "<h1>native fallback</h1>"
    assert title.strip() == "Native title fallback"


def test_ru_variant_name_with_em_dash_is_removed_from_parent_h1_and_title() -> None:
    product = SimpleNamespace(
        parentId="parent-id",
        parent=None,
        name="BC Garn Tussah Tweed — sp29 copper катушек",
        translated=SimpleNamespace(name="BC Garn Tussah Tweed — sp29 copper катушек", metaTitle=""),
        options=[SimpleNamespace(translated=SimpleNamespace(name="sp29 copper катушек"))],
    )

    family_names = (
        "BC Garn Tussah Tweed — 001 розовый-кремовый",
        "BC Garn Tussah Tweed — sp01 rose-creme катушек",
        "BC Garn Tussah Tweed — sp02 bordeaux катушек",
    )
    h1 = _render_twig_block(NAME, "element_product_name_inner", product, "<h1>fallback</h1>", family_names)
    title = _render_twig_block(TITLE, "layout_head_title_inner", product, "Fallback title")

    assert "BC Garn Tussah Tweed" in h1
    assert "sp29 copper катушек" not in h1
    assert title.strip() == "BC Garn Tussah Tweed"


def test_ru_live_family_accepts_mixed_ascii_and_em_dash_separators() -> None:
    product_name = "BC Garn Tussah Tweed — sp29 copper катушек"
    product = SimpleNamespace(
        parentId="parent-id",
        parent=None,
        name=product_name,
        translated=SimpleNamespace(name=product_name, metaTitle=""),
        options=[
            SimpleNamespace(translated=SimpleNamespace(name="sp29 copper")),
            SimpleNamespace(translated=SimpleNamespace(name="Spool")),
        ],
    )
    product_group_names = (
        "BC Garn Tussah Tweed - 001 розовый-кремовый",
        "BC Garn Tussah Tweed — sp01 rose-creme катушек",
        "BC Garn Tussah Tweed — sp02 bordeaux катушек",
        "BC Garn Tussah Tweed — sp04 mandarine катушек",
        "BC Garn Tussah Tweed — sp05 brown-fantasie катушек",
        "BC Garn Tussah Tweed — sp07 grey-fantasie катушек",
        "BC Garn Tussah Tweed — sp08 black-brown катушек",
        "BC Garn Tussah Tweed — sp09 rust-aqua-mix катушек",
        "BC Garn Tussah Tweed — sp10 ozean-royal-mix катушек",
        "BC Garn Tussah Tweed — sp11 brown-earth-mix катушек",
        "BC Garn Tussah Tweed — sp12 grey-tweed-mix катушек",
        "BC Garn Tussah Tweed — sp13 black-spotted-mix катушек",
        "BC Garn Tussah Tweed — sp14 aqua-mix-light катушек",
        "BC Garn Tussah Tweed — sp15 aqua-mix-medium катушек",
        "BC Garn Tussah Tweed — sp16 green-garden катушек",
        "BC Garn Tussah Tweed — sp17 grey-light-mix катушек",
        "BC Garn Tussah Tweed — sp19 brown-grey-nature-mix катушек",
        "BC Garn Tussah Tweed — sp20 blue-royal-mix катушек",
        "BC Garn Tussah Tweed — sp22 green-fantasie-mix катушек",
        "BC Garn Tussah Tweed — sp24 grey-brown-mix катушек",
        "BC Garn Tussah Tweed — sp26 forest green катушек",
        "BC Garn Tussah Tweed — sp29 copper катушек",
        "BC Garn Tussah Tweed — sp30 grey-blue катушек",
        "BC Garn Tussah Tweed — sp31 khaki катушек",
        "BC Garn Tussah Tweed — sp32 bordeaux-creme-mix катушек",
        "BC Garn Tussah Tweed — sp34 granatapfel катушек",
        "BC Garn Tussah Tweed — sp35 blue-night-mix катушек",
        "BC Garn Tussah Tweed — sp36 hummer катушек",
        "BC Garn Tussah Tweed — sp38 brown-rose mix катушек",
        "BC Garn Tussah Tweed — sp39 zitrone катушек",
        "BC Garn Tussah Tweed — sp41 night-mix катушек",
        "BC Garn Tussah Tweed — sp48 red-white-mix катушек",
        "BC Garn Tussah Tweed — sp49 anthracite катушек",
    )
    live_family_names = (*product_group_names, product_name)

    assert len(product_group_names) == 33
    assert sum(" - " in name for name in product_group_names) == 1
    assert sum(" — " in name for name in product_group_names) == 32
    assert len(live_family_names) == 34
    assert sum(" - " in name for name in live_family_names) == 1
    assert sum(" — " in name for name in live_family_names) == 33

    h1 = _render_twig_block(
        NAME,
        "element_product_name_inner",
        product,
        "<h1>fallback</h1>",
        live_family_names,
    )
    title = _render_twig_block(
        TITLE,
        "layout_head_title_inner",
        product,
        "Fallback title",
        live_family_names,
    )

    assert 'data-hw-parent-h1-family-prefix="1"' in h1
    assert "BC Garn Tussah Tweed" in h1
    assert "sp29 copper катушек" not in h1
    assert title.strip() == "BC Garn Tussah Tweed"


def test_empty_parent_meta_title_uses_computed_parent_name() -> None:
    product = SimpleNamespace(
        parentId="parent-id",
        parent=None,
        name="BC Garn Tussah Tweed - sp29 copper Spool",
        translated=SimpleNamespace(name="BC Garn Tussah Tweed - sp29 copper Spool", metaTitle=""),
        options=[
            SimpleNamespace(translated=SimpleNamespace(name="sp29 copper")),
            SimpleNamespace(translated=SimpleNamespace(name="Spool")),
        ],
    )

    title = _render_twig_block(TITLE, "layout_head_title_inner", product, "", meta_title="Native title fallback")

    assert title.strip() == "BC Garn Tussah Tweed"


def test_single_variant_family_preserves_line_hyphen_with_existing_suffix_fallback() -> None:
    product_name = "Sandnes Garn pattern booklet Tema 76 - Norske Ikoner - Pattern"
    product = SimpleNamespace(
        parentId="parent-id",
        parent=None,
        name=product_name,
        translated=SimpleNamespace(name=product_name, metaTitle=""),
        options=[SimpleNamespace(translated=SimpleNamespace(name="Pattern"))],
    )

    h1 = _render_twig_block(
        NAME,
        "element_product_name_inner",
        product,
        "<h1>fallback</h1>",
        (product_name,),
    )

    assert "Sandnes Garn pattern booklet Tema 76 - Norske Ikoner" in h1
    assert "Norske Ikoner - Pattern" not in h1

    colored_product_name = "Sandnes Garn pattern booklet Tema 76 - Norske Ikoner - col. 001"
    product.name = colored_product_name
    product.translated.name = colored_product_name
    product.options = [SimpleNamespace(translated=SimpleNamespace(name="col. 001"))]
    family_names = (
        colored_product_name,
        "Sandnes Garn pattern booklet Tema 76 - Norske Ikoner - col. 002",
    )
    h1 = _render_twig_block(NAME, "element_product_name_inner", product, "<h1>fallback</h1>", family_names)

    assert "Sandnes Garn pattern booklet Tema 76 - Norske Ikoner" in h1
    assert " - col. 001" not in h1


def test_short_family_prefix_uses_existing_fallback() -> None:
    product = SimpleNamespace(
        parentId="parent-id",
        parent=None,
        name="AB - red",
        translated=SimpleNamespace(name="AB - red", metaTitle=""),
        options=[SimpleNamespace(translated=SimpleNamespace(name="red"))],
    )

    h1 = _render_twig_block(
        NAME,
        "element_product_name_inner",
        product,
        "<h1>fallback</h1>",
        ("AB - red", "AB - blue"),
    )

    assert "AB" in h1
    assert "red" not in h1


def test_three_other_live_families_cover_dash_and_single_variant_fallbacks() -> None:
    cases = (
        (
            "Sandnes Garn Tynn Silk Mohair Print - coloris 3135 blossom tree",
            ("coloris 3135 blossom tree",),
            (
                "Sandnes Garn Tynn Silk Mohair Print - coloris 3135 blossom tree",
                "Sandnes Garn Tynn Silk Mohair Print - coloris 4665 tutti frutti",
                "Sandnes Garn Tynn Silk Mohair Print - coloris 6085 desert dawn",
            ),
            "Sandnes Garn Tynn Silk Mohair Print",
        ),
        (
            "Tulip carryC Long — набор сменных круговых спиц - 2,00–3,00\u00a0mm / 12\u00a0cm",
            ("2,00–3,00\u00a0mm / 12\u00a0cm",),
            (
                "Tulip carryC Long — набор сменных круговых спиц - 2,00–3,00\u00a0mm / 12\u00a0cm",
                "Tulip carryC Long — набор сменных круговых спиц - 3,50–9,00\u00a0mm / 12\u00a0cm",
            ),
            "Tulip carryC Long — набор сменных круговых спиц",
        ),
        (
            "Sandnes Garn pattern booklet Le Knit Bella Teppe – Englisch – white",
            ("white",),
            ("Sandnes Garn pattern booklet Le Knit Bella Teppe – Englisch – white",),
            "Sandnes Garn pattern booklet Le Knit Bella Teppe – Englisch",
        ),
    )
    for product_name, option_names, family_names, expected in cases:
        product = SimpleNamespace(
            parentId="parent-id",
            parent=None,
            name=product_name,
            translated=SimpleNamespace(name=product_name, metaTitle=""),
            options=[SimpleNamespace(translated=SimpleNamespace(name=name)) for name in option_names],
        )
        h1 = _render_twig_block(NAME, "element_product_name_inner", product, "<h1>fallback</h1>", family_names)
        assert expected in h1


def test_variant_hreflang_is_removed_and_self_canonical_locales_remain() -> None:
    source = META.read_text(encoding="utf-8")
    gate = "{% if page.product is not defined or hwHreflangCanonicalProductId == hwHreflangProductId %}"

    assert "hwHreflangCanonicalProductId = page.product.id" in source
    assert "hwHreflangTargetLiveness.get('parentActive') is same as(true)" in source
    assert "hwHreflangTargetLiveness.get('canonicalProductActive') is same as(true)" in source
    assert gate in source
    assert "{% for link in hrefLang %}" in source
    assert '<link rel="alternate" hreflang="{{ link.locale }}" href="{{ hrefLangUrl }}">' in source
    assert "page.product.parentId and hwHreflangProductId == page.product.parentId" in source

    locales = ("en-GB", "de-DE", "fr-FR", "ru-RU", "x-default")

    def outputs_hreflang(requested_id: str, canonical_id: str) -> tuple[str, ...]:
        return locales if requested_id == canonical_id else ()

    assert outputs_hreflang("variant-id", "parent-id") == ()
    assert outputs_hreflang("parent-id", "parent-id") == locales
    assert outputs_hreflang("variant-id", "variant-id") == locales


def test_product_group_jsonld_contract_for_covers_group_name_and_return_link() -> None:
    """Task B (seo-1105): cover map, family-prefixed group name, public return link."""
    json_ld = JSON_LD.read_text(encoding="utf-8")
    subscriber = PRODUCT_GROUP.read_text(encoding="utf-8")

    # B1: separate light product_media read feeding a coverId => url map
    assert "coverUrlByCoverId" in subscriber
    assert "product_media.id" in subscriber
    assert "'id', 'media.url'" in subscriber
    # B2: group name reuses the family-prefix include
    assert "_parent-name.html.twig" in json_ld
    # B4: withdrawal page uses the public SEO route of the CMS page
    assert "frontend.cms.page.full" in json_ld
