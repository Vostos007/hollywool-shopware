from pathlib import Path
from xml.etree import ElementTree

REPO_ROOT = Path(__file__).resolve().parents[2]

PRODUCT_JSONLD = (
    Path(__file__).resolve().parents[2]
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/layout/structured-data/json-ld-product.html.twig"
)
BUY_WIDGET = (
    Path(__file__).resolve().parents[2]
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/buy-widget/buy-widget.html.twig"
)
PRODUCT_META = (
    Path(__file__).resolve().parents[2]
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/page/product-detail/meta.html.twig"
)
LAYOUT_META = (
    Path(__file__).resolve().parents[2]
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/layout/meta.html.twig"
)
PRODUCT_GROUP_SUBSCRIBER = (
    Path(__file__).resolve().parents[2]
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber"
    / "ProductGroupJsonLdSubscriber.php"
)


def test_product_json_ld_contains_merchant_offer_fields() -> None:
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")

    assert "application/ld+json" in source
    assert "shippingDetails" in source
    assert "hasMerchantReturnPolicy" in source
    assert "MerchantReturnFiniteReturnWindow" in source
    assert "additionalProperty" in source
    assert "material" in source
    assert "color" in source


def test_return_policy_states_every_field_google_asks_for() -> None:
    """Search Console flagged these three as missing on 2026-08-04.

    Values mirror the published Returns page: a 14-day EU withdrawal window,
    return by post, buyer pays return postage unless the item was faulty.
    """
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")

    assert (
        "merchantReturnDays: config('HollywoolPerf.config.merchantReturnDays') "
        "?? hollywool_config_default('merchantReturnDays')"
        in source
    )
    config = ElementTree.parse(REPO_ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/config.xml")
    assert config.findtext(".//card/*[name='merchantReturnDays']/defaultValue") == "14"
    assert "returnMethod: 'https://schema.org/ReturnByMail'" in source
    # ReturnFeesCustomerResponsibleForShipping is not a schema.org term; Google
    # rejected it as an invalid enum value on 2026-08-06.
    assert "returnFees: 'https://schema.org/ReturnFeesCustomerResponsibility'" in source


def test_shipping_details_carry_handling_and_transit_time() -> None:
    """shippingDetails must not hang off product.deliveryTime.

    It is unset across this catalogue, so the old condition silently dropped
    the whole block from every page. Bounds now come from the rate snapshot,
    the same source as the buy widget's visible estimate.
    """
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")

    assert "hollywool_delivery_promise(context)" in source
    assert "handlingTime" in source
    assert "transitTime" in source
    assert "hwProduct.deliveryTime" not in source


def test_color_uses_translated_shopware_group_ids() -> None:
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")
    subscriber = PRODUCT_GROUP_SUBSCRIBER.read_text(encoding="utf-8")

    assert "hwProduct.options" in source
    assert "colorGroupIds" in source
    assert "option.group.id in hwColorGroupIds" in source
    assert "variant.options" in source
    assert "vColor" in source
    assert "hollywool_variant_color_label" in source
    assert "options.group.translations" in subscriber
    assert "'couleur'" in subscriber
    assert "'цвет'" in subscriber


def test_color_group_accepts_any_recognized_translation() -> None:
    subscriber = PRODUCT_GROUP_SUBSCRIBER.read_text(encoding="utf-8")

    assert "deriveVariesByPropertyNames([$name]) === ['color']" in subscriber
    assert "deriveVariesByPropertyNames($names) === ['color']" not in subscriber


def test_variants_reference_shared_shipping_and_return_nodes_by_id() -> None:
    """P2 (SEO audit 12.11): both blocks publish once, members reference by @id.

    Google validates every hasVariant member as a standalone Product, and
    JSON-LD resolves {"@id": ...} references within the same script, so the
    first member carries the full nodes and every other offer points at them
    (repeating both per variant cost ~440 KB on the 460-member Anchor family).
    """
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")
    variant_loop = source.split("{% for variant in hwGroupVariantElements %}", 1)[1].split(
        "{% set hwProductJsonLd =", 1
    )[0]

    assert (
        "shippingDetails: loop.index0 == 0 ? hwShippingDetails : { '@id': hwShippingDetailsId }"
        in variant_loop
    )
    assert (
        "hasMerchantReturnPolicy: loop.index0 == 0 ? hwReturnPolicy : { '@id': hwReturnPolicyId }"
        in variant_loop
    )
    assert "'@id': hwShippingDetailsId" in source
    assert "'@id': hwReturnPolicyId" in source
    assert "color: vColor" in variant_loop


def test_variant_repeats_image_and_description() -> None:
    """Google validates each hasVariant member as a standalone Product.

    A variant without an image is a critical error that blocks the rich result.
    The description here belongs to the selected product / standalone Product
    block; the compact group members drop it (test below).
    """
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")
    variant_block = source.split("{% set hwVariantProduct = {", 1)[1].split("} %}", 1)[0]

    assert "image: hwImages" in variant_block
    assert "description: hwDescription" in variant_block


def test_group_members_drop_description_group_carries_it_once() -> None:
    """B3: repeating a ~1 KB description 60 times added ~56 KB of JSON-LD.

    schema.org Products inside hasVariant inherit the meaning through the
    ProductGroup; Google does not require a per-variant description. name and
    image stay on every member.
    """
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")
    variant_loop = source.split("{% for variant in hwGroupVariantElements %}", 1)[1].split(
        "{% set hwProductJsonLd =", 1
    )[0]

    assert "description: hwDescription" not in variant_loop
    # exactly three publishers of the description remain: the selected-product
    # block, the standalone merge and the ProductGroup
    assert source.count("description: hwDescription") == 3


def test_variant_image_prefers_cover_map_over_dead_association() -> None:
    """B1: the partial read's cover.media has url=null; coverId => url map wins."""
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")

    assert "coverUrlByCoverId" in source
    assert "hwCoverUrlByCoverId[variant.coverId]" in source


def test_merchant_return_link_uses_public_seo_url() -> None:
    """B4: path('frontend.cms.page') publishes /widgets/cms/... — internal only."""
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")

    assert "seoUrl('frontend.cms.page.full', { id: hwRevocationPageId })" in source
    assert "{% set hwReturnLink = hwRevocationPageId ? seoUrl" in source
    assert "schemeAndHttpHost ~ seoUrl" not in source


def test_group_name_uses_parent_name_include() -> None:
    """B2: the ProductGroup name strips the variant colour like the H1 does."""
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")

    assert "_parent-name.html.twig" in source
    assert "name: hwGroupName" in source


def test_description_falls_back_when_product_text_is_empty() -> None:
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")

    assert "hwProduct.translated.metaDescription" in source
    assert "hwDescription = hwProduct.translated.name" in source
    assert "description: hwProduct.translated.description" not in source


def test_buy_widget_does_not_emit_body_json_ld() -> None:
    source = BUY_WIDGET.read_text(encoding="utf-8")

    assert "component/seo/product-json-ld.html.twig" not in source


def test_product_meta_uses_hollywool_json_ld_override() -> None:
    source = PRODUCT_META.read_text(encoding="utf-8")

    assert (
        "{% include '@HollywoolPerf/storefront/layout/structured-data/json-ld-product.html.twig' %}"
        in source
    )


def test_product_meta_keeps_parent_url_canonical_on_parent_entry() -> None:
    source = PRODUCT_META.read_text(encoding="utf-8")

    assert "{% block layout_head_canonical %}" in source
    assert "hwRouteProductId" in source
    assert "page.product.parentId == hwRouteProductId" in source
    assert "{ productId: canonicalUrl }" in source


def test_layout_meta_does_not_emit_duplicate_product_json_ld() -> None:
    source = LAYOUT_META.read_text(encoding="utf-8")

    assert "{% block layout_head_javascript_tracking %}" in source
    assert (
        "{% include '@HollywoolPerf/storefront/layout/structured-data/json-ld-product.html.twig' %}"
        not in source
    )


def test_description_blocks_keep_a_space_after_tags_are_stripped() -> None:
    """02.10: «…полотно.</p><h3>На какой…» склеивалось в «полотно.На какой» в JSON-LD и мета-описании.

    Выражение берётся из шаблона и исполняется настоящим Twig из pdp_v2_render."""
    import re
    import shutil
    import subprocess

    import pytest

    php = shutil.which("php")
    if not php:
        pytest.skip("php недоступен")
    autoload = Path(__file__).resolve().parent / "pdp_v2_render" / "autoload_twig.php"
    for path, var, ctx in ((PRODUCT_JSONLD, "hwDescription", "hwProduct"), (LAYOUT_META, "cleanMetaDesc", "page")):
        match = re.search(r"set " + var + r" = (\(\w[^\n]*?\|join\(' '\)\))", path.read_text(encoding="utf-8"))
        assert match, f"{path.name}: выражение {var} с разделением блоков не найдено"
        expr = match.group(1).replace("page.product.", "page.").replace("page.header.navigation.active.", "page.")
        script = (
            "require $argv[1];"
            "$env = new Twig\\Environment(new Twig\\Loader\\ArrayLoader(['t' => '{{ ' . $argv[2] . ' }}']));"
            "echo $env->render('t', [$argv[3] => ['translated' => ['description' =>"
            " '<p>Пряжа.</p><h3>На какой сезон?</h3><p>Весна,\nна <a href=\"x\">спицах</a>.</p>'"
            " . '<details><summary>Колется?</summary><p>Нет.</p></details><dl><dt>Уход</dt><dd>Ручная стирка.</dd></dl>']]]);"
        )
        out = subprocess.run([php, "-r", script, str(autoload), expr, ctx],
                             capture_output=True, text=True, check=True).stdout
        assert out == "Пряжа. На какой сезон? Весна, на спицах. Колется? Нет. Уход Ручная стирка.", (path.name, out)


def test_organization_return_link_uses_public_seo_url() -> None:
    source = PRODUCT_JSONLD.with_name("json-ld-organization.html.twig").read_text(encoding="utf-8")

    assert "seoUrl('frontend.cms.page.full', { id: hwRevocationPageId })" in source
    assert "path('frontend.cms.page'" not in source
