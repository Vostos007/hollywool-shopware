import json
import os
import shutil
import subprocess
from pathlib import Path

import pytest


FILTER_PANEL = (
    Path(__file__).resolve().parents[2]
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/listing/filter-panel.html.twig"
)


def test_listing_filter_panel_applies_context_whitelist() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    assert "hwAllowedPropertyFilterNames" in source
    assert "hwPropertyName in hwAllowedPropertyFilterNames" in source
    assert "hwRouteSurface = (app.request.pathInfo|default('') ~ ' '" in source
    assert (
        "hwActiveCategoryName = page.header.navigation.active.translated.name|default('')|lower"
        in source
    )
    assert "hwActiveCategoryPath = page.header.navigation.active.path|default('')|lower" in source
    assert (
        "hwActiveCategoryBreadcrumb = page.header.navigation.active.breadcrumb|default([])|join(' ')|lower"
        in source
    )
    assert "hwNavigationId = app.request.attributes.get('navigationId')" in source
    assert (
        "hwHasYarnMeterageFilter = listing.aggregations.get('hollywool-yarn-meterage') ? true : false"
        in source
    )
    assert (
        "hwHasYarnContext = hwHasYarnMeterageFilter or listing.aggregations.get('hollywool-listing-context-yarn')"
        in source
    )
    assert (
        "hwHasToolsContext = listing.aggregations.get('hollywool-listing-context-tools')" in source
    )
    assert (
        "hwHasBooksContext = listing.aggregations.get('hollywool-listing-context-books')" in source
    )
    assert (
        "hwHasNotionsContext = listing.aggregations.get('hollywool-listing-context-notions')"
        in source
    )
    assert (
        "hwHasCraftsContext = listing.aggregations.get('hollywool-listing-context-crafts')"
        in source
    )
    assert "019db030f3157085bb9f466790c4c4a5" in source
    assert "{% if hwHasYarnContext or '/yarn' in hwRouteSurface" in source
    assert "'yarn' in hwActiveCategoryBreadcrumb" in source


def test_notions_filter_context_does_not_allow_tool_axes() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    assert "{% elseif hwFilterContext == 'notions' %}" in source
    notions = source.split("{% elseif hwFilterContext == 'notions' %}", 1)[1].split(
        "{% elseif hwFilterContext == 'crafts' %}", 1
    )[0]
    assert "{% set hwAllowedPropertyFilterIds = ['d51c4e23e205586d91eb205a24a1507d'] %}" in notions
    assert "b34141c763ed51e895a854c21e7fdffb" not in notions


def test_yarn_meterage_filter_uses_shopware_range_component() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    assert "{% block component_filter_panel_item_price %}" in source
    assert "listing.aggregations.get('hollywool-yarn-meterage')" in source
    assert "minKey: 'min-yarn-meterage'" in source
    assert "maxKey: 'max-yarn-meterage'" in source
    assert "displayName: 'hollywool.filter.lengthPerBall'|trans()|sw_sanitize" in source


def test_yarn_filters_use_customer_friendly_labels_and_order() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    assert "displayName: hwManufacturerDisplayName" in source
    assert "'hollywool.filter.brand'|trans()|sw_sanitize" in source
    assert (
        "{% set hwAllowedPropertyFilterIds = ['e88ee0e8a5a258bcbe908e8f2af24b9f', 'd51c4e23e205586d91eb205a24a1507d', '59888411b85c58e6858ee3f30e0e5b1a', '07eb34c7ba315d29b46738d79ba68f8d', 'b34141c763ed51e895a854c21e7fdffb'] %}"
        in source
    )
    assert "{% set hwOrderedPropertyFilterIds = hwAllowedPropertyFilterIds %}" in source
    assert (
        "'d51c4e23e205586d91eb205a24a1507d': 'hollywool.filter.fiber'|trans()|sw_sanitize" in source
    )
    assert (
        "'b34141c763ed51e895a854c21e7fdffb': 'hollywool.productSpecs.label.needleSize'|trans()|sw_sanitize"
        in source
    )
    assert "{% set hwDisplayedPropertyFilterNames = [] %}" in source
    assert "hwYarnWeightOptionIds" in source
    assert "Unknown supplier values are intentionally hidden from the CYC filter." in source
    assert "hwOption.id == hwYarnWeightOptionId" in source
    assert (
        "property.options|sort((a, b) => a.translated.name|lower <=> b.translated.name|lower)"
        in source
    )


def test_books_hide_low_coverage_language_filter() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    books = source.split("{% elseif hwFilterContext == 'books' %}", 1)[1].split(
        "{% elseif hwFilterContext == 'notions' %}", 1
    )[0]
    assert (
        "{% set hwAllowedPropertyFilterIds = ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'] %}"
        in books
    )
    assert "{% set hwOrderedPropertyFilterIds = hwAllowedPropertyFilterIds %}" in books


def test_tools_filters_are_ordered_without_generic_material() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    expected = (
        "{% set hwAllowedPropertyFilterIds = ['47318cd7b4055d3e8cf3128983ad0e22', "
        "'b34141c763ed51e895a854c21e7fdffb', '5ad06864488c5e498600ef5385622c01', "
        "'3c139618a13259d29435da43ed426085', '7bb0bd832c5c5bc197d2f180255a9137', "
        "'30de3d33df515809ac6fc715dea86b49', 'ee8d3caf3e2853f88542df205cccda18', "
        "'a7db604827925710a2c7d31550165d31'] %}"
    )
    assert expected in source
    tools = source.split("{% elseif hwFilterContext == 'tools' %}", 1)[1].split(
        "{% elseif hwFilterContext == 'books' %}", 1
    )[0]
    assert "{% set hwOrderedPropertyFilterIds = hwAllowedPropertyFilterIds %}" in tools
    assert "d51c4e23e205586d91eb205a24a1507d" not in tools


def test_crafts_root_hides_generic_polluting_filters() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    assert "759151c195bb50c2950fddb12888a061" in source
    assert (
        "{% elseif '/crafts' in hwRouteSurface or '759151c195bb50c2950fddb12888a061' in hwRouteSurface "
        "or '759151c195bb50c2950fddb12888a061' in hwActiveCategoryPath "
        "or hwNavigationId in hwCraftCategoryIds or 'craft' in hwActiveCategoryName "
        "or 'craft' in hwActiveCategoryBreadcrumb %}" not in source
    )
    assert (
        "{% elseif hwHasCraftsContext or '/crafts' in hwRouteSurface or "
        "'759151c195bb50c2950fddb12888a061' in hwRouteSurface "
        "or '759151c195bb50c2950fddb12888a061' in hwActiveCategoryPath "
        "or hwNavigationId in hwCraftCategoryIds or 'craft' in hwActiveCategoryName "
        "or 'craft' in hwActiveCategoryBreadcrumb %}" in source
    )
    assert "hwCraftCategoryIds = [" in source
    assert "'9630ab668fd64f2bb8728c5b08faecee'" in source
    assert "{% set hwFilterContext = 'crafts' %}" in source
    assert "{% elseif hwFilterContext == 'crafts' %}" in source
    assert "{% set hwDisplayedPropertyFilterNames = [] %}" in source
    assert "{% set hwAllowedPropertyFilterIds = ['29255767fc8f5fe6a7ff513b354ad994'] %}" in source
    assert "{% set hwOrderedPropertyFilterIds = hwAllowedPropertyFilterIds %}" in source


def test_category_descendants_use_l1_path_context_detection() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    for root_id in [
        "019db030f3157085bb9f466790c4c4a5",
        "e8c591d2e03950b9959228bbe5f5b611",
        "7ce7bcc67e8841dab9082221108a8e90",
        "e1e0f7694f7954e48c2b6473528eb70d",
        "759151c195bb50c2950fddb12888a061",
    ]:
        assert f"'{root_id}' in hwActiveCategoryPath" in source


def test_category_descendants_use_breadcrumb_context_detection() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    assert "'yarn' in hwActiveCategoryBreadcrumb" in source
    assert "'needles' in hwActiveCategoryBreadcrumb" in source
    assert "'book' in hwActiveCategoryBreadcrumb" in source
    assert "'haberdashery' in hwActiveCategoryBreadcrumb" in source
    assert "'craft' in hwActiveCategoryBreadcrumb" in source


def test_category_descendants_prefer_server_context_markers() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    assert "hwHasYarnContext or '/yarn' in hwRouteSurface" in source
    assert "hwHasToolsContext or '/needles-hooks-tools' in hwRouteSurface" in source
    assert "hwHasBooksContext or '/books-magazines' in hwRouteSurface" in source
    assert "hwHasNotionsContext or '/haberdashery-notions' in hwRouteSurface" in source
    assert "hwHasCraftsContext or '/crafts' in hwRouteSurface" in source


@pytest.mark.parametrize(
    ("fingering_label", "aran_label"),
    [("Fingering", "Aran"), ("Sockenwolle", "Aran"), ("Fingering", "Aran"), ("Пальцы", "Аран")],
    ids=["en-GB", "de-DE", "fr-FR", "ru-RU"],
)
def test_cyc_filter_renders_same_option_ids_in_each_locale(fingering_label: str, aran_label: str) -> None:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI"):
            pytest.fail("Native PHP is required for the Twig render contract in CI")
        pytest.skip("Native PHP is unavailable")
    fingering = "416f6e46ce635158a35075659cfe98a1"
    dk = "5fb15fcaaa51543a9a8cebdefdc4ef05"
    aran = "65fa4a1dd78656ce902beb8c2b67b83d"
    unknown = "11111111111111111111111111111111"
    source = FILTER_PANEL.read_text(encoding="utf-8")
    begin = "{% if hwFilterContext == 'yarn' and hwPropertyKey == 'e88ee0e8a5a258bcbe908e8f2af24b9f' %}"
    end = "{% elseif hwFilterContext == 'yarn' and hwPropertyKey == 'd51c4e23e205586d91eb205a24a1507d' %}"
    block = source.split(begin, 1)[1].split(end, 1)[0]
    block += "{% for item in hwPropertyElements %}{{ item.id }}|{{ item.translated.name }}\\n{% endfor %}"
    harness = Path(__file__).parent / "pdp_v2_render" / "autoload_twig.php"
    php_code = (
        "require " + json.dumps(str(harness)) + ";"
        "$p=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);"
        "$twig=new \\Twig\\Environment(new \\Twig\\Loader\\ArrayLoader(['filter'=>$p['block']]),"
        "['autoescape'=>'html','strict_variables'=>true]);"
        "echo $twig->render('filter',['property'=>['options'=>$p['options']]]);"
    )
    inputs = [(aran, aran_label), (unknown, "DK"), (dk, "DK"), (fingering, fingering_label)]
    result = subprocess.run(
        [php, "-d", "memory_limit=64M", "-r", php_code],
        input=json.dumps({"block": block, "options": [
            {"id": key, "translated": {"name": label}} for key, label in inputs
        ]}),
        capture_output=True,
        text=True,
        timeout=10,
        check=True,
    )
    assert [v.strip() for v in result.stdout.split("\\n") if v.strip()] == [
        f"{fingering}|{fingering_label}", f"{dk}|DK", f"{aran}|{aran_label}",
    ]
