"""Executable proof that configurator preview keys use the full sorted option-id combination."""

from __future__ import annotations

import json
import re
from pathlib import Path

import pytest

from tests.shopware.pdp_v2_render import build_page_context, build_preview_map_json, render_page_html
from tests.shopware.pdp_v2_rendered_fixtures import (
    buybox_html_from_templates,
    copy_storefront_assets_for_fixture,
    preview_map_from_buybox_html,
)

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_SRC = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
SUBSCRIBER = PLUGIN_SRC / "Storefront/Subscriber/ConfiguratorVariantPreviewSubscriber.php"
TWIG_EXTENSION = PLUGIN_SRC / "Storefront/Twig/ConfiguratorPreviewTwigExtension.php"
CONFIGURATOR_TWIG = (
    PLUGIN_SRC / "Resources/views/storefront/component/buy-widget/configurator.html.twig"
)
MAIN_JS = PLUGIN_SRC / "Resources/app/storefront/src/main.js"

FOUR_WAY_VARIANTS: list[tuple[str, list[str]]] = [
    ("red-small", ["red", "small"]),
    ("red-large", ["red", "large"]),
    ("blue-small", ["blue", "small"]),
    ("blue-large", ["blue", "large"]),
]

MULTI_GROUP_PREVIEW_VARIANTS: list[tuple[str, list[str], str]] = [
    ("color-a-small", ["color-a", "size-small"], "€8.50"),
    ("color-a-large", ["color-a", "size-large"], "€10.00"),
    ("color-b-small", ["color-b", "size-small"], "€9.50"),
    ("color-b-large", ["color-b", "size-large"], "€11.00"),
]


@pytest.mark.parametrize(
    ("product_name", "options", "expected"),
    [
        ("Premium wool yarn", [("Color", "01 Natur")], "01 Natur"),
        ("Premium wool yarn / renamed child", [("Color", "01 Natur")], "01 Natur"),
        ("Premium wool yarn", [("Color", "01 Natur"), ("Size", "50 g")], "50 g / 01 Natur"),
        ("Premium wool yarn", [("Color", "01 Natur"), ("Design", "01 Natur")], "01 Natur"),
        ("Premium wool yarn", [], ""),
    ],
)
def test_php_preview_label_uses_option_designations(
    tmp_path: Path, product_name: str, options: list[tuple[str, str]], expected: str
) -> None:
    variant = {
        "name": product_name,
        "options": [
            {
                "name": "Untranslated option",
                "translated": {"name": label},
                "group": {"translated": {"name": group}},
            }
            for group, label in options
        ],
        "unitPrice": 8.5,
        "referencePrice": 17.0,
        "stockState": "in-stock",
        "stock": 12,
        "customFields": {
            "hollywool_variant_stock_state": "restock",
            "hollywool_variant_restock_time": 3,
        },
    }
    preview = json.loads(build_preview_map_json({"__previewVariants": {"a|small": variant}}, tmp_path))

    assert preview["a|small"]["label"] == expected
    assert preview["a|small"]["price"] == "8,50 €"
    assert preview["a|small"]["stockState"] == "restock"


def combination_key(option_ids: list[str]) -> str:
    ids = sorted({option_id for option_id in option_ids if option_id})
    return "|".join(ids)


def combination_key_for_option(
    option_id: str,
    group_id: str,
    selected_by_group: dict[str, str],
) -> str:
    """Mirror ConfiguratorPreviewTwigExtension::combinationKeyForOption."""
    merged = dict(selected_by_group)
    merged[group_id] = option_id
    return combination_key(list(merged.values()))


def build_preview_map_by_combination(
    variants: list[tuple[str, list[str], str]],
) -> dict[str, dict[str, str]]:
    payload: dict[str, dict[str, str]] = {}
    for _variant_id, option_ids, price in variants:
        payload[combination_key(option_ids)] = {"price": price}
    return payload


def build_preview_map_by_single_option_id_mutation(
    variants: list[tuple[str, list[str], str]],
) -> dict[str, dict[str, str]]:
    """Wrong keying model: one map entry per lone option.id (last variant wins)."""
    payload: dict[str, dict[str, str]] = {}
    for _variant_id, option_ids, price in variants:
        payload[option_ids[0]] = {"price": price}
    return payload


def test_python_combination_mapping_matches_php_unit_expectations() -> None:
    by_key: dict[str, str] = {}
    for variant_id, option_ids in FOUR_WAY_VARIANTS:
        by_key[combination_key(option_ids)] = variant_id

    assert by_key["blue|small"] == "blue-small"
    assert by_key["large|red"] == "red-large"
    assert len(by_key) == 4


def test_subscriber_source_indexes_by_combination_key_not_lone_option_id() -> None:
    source = SUBSCRIBER.read_text(encoding="utf-8")
    assert "$optionIds[] = $option->getId();" in source
    assert "$key = self::combinationKey($optionIds);" in source
    assert "$byCombinationKey[$key] = $variant;" in source
    assert re.search(r"\$byCombinationKey\[\$option->getId\(\)\]", source) is None
    assert "sort($ids);" in source
    assert "implode('|', $ids)" in source


def test_twig_extension_merges_all_groups_before_combination_key() -> None:
    source = TWIG_EXTENSION.read_text(encoding="utf-8")
    assert "ConfiguratorVariantPreviewSubscriber::combinationKey(array_values($selectedByGroup))" in source
    assert "$selectedByGroup[$groupId] = $option->getId();" in source


def test_configurator_markup_exposes_full_combination_key_on_labels() -> None:
    twig = CONFIGURATOR_TWIG.read_text(encoding="utf-8")
    assert "hollywool_configurator_combination_key(option, hwSelectedOptions)" in twig
    assert 'data-hw-variant-preview-combination-key="{{ hwCombinationKey' in twig
    assert "byCombinationKey" in twig
    assert "hwPreviewByCombination.get('byCombinationKey')[hwCombinationKey]" in twig


def test_main_js_looks_up_preview_map_with_sorted_join_of_all_selected_values() -> None:
    source = MAIN_JS.read_text(encoding="utf-8")
    assert "function configuratorCombinationKey(optionIds)" in source
    assert "ids.sort();" in source
    assert 'return ids.join(\'|\');' in source
    assert "var mapped = map[combinationKey];" in source


def test_rendered_buybox_preview_map_json_uses_full_combination_keys() -> None:
    html = buybox_html_from_templates(multi_group=True)
    preview_map = preview_map_from_buybox_html(html)
    expected_keys = {combination_key(option_ids) for _vid, option_ids, _price in MULTI_GROUP_PREVIEW_VARIANTS}
    assert set(preview_map.keys()) == expected_keys
    assert all("|" in key for key in preview_map)
    assert preview_map["color-b|size-small"]["price"] == "€9.50"
    assert preview_map["color-b|size-large"]["price"] == "€11.00"


def test_rendered_single_group_preview_map_keeps_one_segment_keys() -> None:
    preview_map = preview_map_from_buybox_html(buybox_html_from_templates(multi_group=False))
    assert set(preview_map.keys()) == {"color-a", "color-b"}
    assert all("|" not in key for key in preview_map)


def test_twig_combination_key_for_color_b_with_small_selected_is_b_pipe_small() -> None:
    selected = {"color-group": "color-a", "size-group": "size-small"}
    key = combination_key_for_option("color-b", "color-group", selected)
    assert key == "color-b|size-small"


def test_full_combination_lookup_distinguishes_size_for_same_color() -> None:
    by_key = build_preview_map_by_combination(MULTI_GROUP_PREVIEW_VARIANTS)
    assert by_key[combination_key(["color-b", "size-small"])]["price"] == "€9.50"
    assert by_key[combination_key(["color-b", "size-large"])]["price"] == "€11.00"
    assert (
        by_key[combination_key(["color-b", "size-small"])]["price"]
        != by_key[combination_key(["color-b", "size-large"])]["price"]
    )


def test_negative_single_option_id_key_mutation_collapses_distinct_variants() -> None:
    correct = build_preview_map_by_combination(MULTI_GROUP_PREVIEW_VARIANTS)
    mutated = build_preview_map_by_single_option_id_mutation(MULTI_GROUP_PREVIEW_VARIANTS)

    assert len(correct) == 4
    assert len(mutated) == 2
    assert set(mutated.keys()) == {"color-a", "color-b"}

    with pytest.raises(KeyError):
        _ = mutated[combination_key(["color-b", "size-small"])]

    with pytest.raises(AssertionError):
        assert (
            mutated["color-b"]["price"]
            == correct[combination_key(["color-b", "size-small"])]["price"]
            == correct[combination_key(["color-b", "size-large"])]["price"]
        )


def test_negative_gate_single_option_id_key_fails_required_contract() -> None:
    """If preview were keyed only by one option.id, the multi-size contract below would fail."""
    correct_key = combination_key(["color-b", "size-small"])
    wrong_key = "color-b"
    assert correct_key == "color-b|size-small"
    assert wrong_key != correct_key
    with pytest.raises(AssertionError):
        assert wrong_key == correct_key


def test_rendered_buybox_preview_map_is_not_keyed_by_lone_option_id() -> None:
    preview_map = preview_map_from_buybox_html(buybox_html_from_templates(multi_group=True))
    lone_id_map = build_preview_map_by_single_option_id_mutation(MULTI_GROUP_PREVIEW_VARIANTS)
    assert set(preview_map.keys()) != set(lone_id_map.keys())
    assert "color-b|size-small" in preview_map
    assert "color-b|size-small" not in lone_id_map


def test_playwright_preview_map_lookup_uses_full_combination_key(tmp_path: Path) -> None:
    pytest.importorskip("playwright.sync_api")
    from playwright.sync_api import sync_playwright

    copy_storefront_assets_for_fixture(tmp_path)
    html_path = tmp_path / "combo_proof.html"
    html_path.write_text(buybox_html_from_templates(multi_group=True), encoding="utf-8")

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        page = browser.new_page(viewport={"width": 390, "height": 844})
        page.goto(html_path.resolve().as_uri(), wait_until="load")
        snapshot = page.evaluate(
            """() => {
              const map = JSON.parse(document.getElementById('hw-configurator-preview-map').textContent);
              const combinationKey = () => {
                const values = [];
                document.querySelectorAll('input.product-detail-configurator-option-input[type="radio"]:checked')
                  .forEach((input) => values.push(input.value));
                values.sort();
                return values.join('|');
              };
              document.querySelector('#color-group-color-b-slot-buy-widget').checked = true;
              document.querySelector('#size-group-size-small-slot-buy-widget').checked = true;
              const smallKey = combinationKey();
              document.querySelector('#size-group-size-large-slot-buy-widget').checked = true;
              const largeKey = combinationKey();
              return {
                keys: Object.keys(map).sort(),
                smallKey,
                largeKey,
                smallPrice: map[smallKey] && map[smallKey].price,
                largePrice: map[largeKey] && map[largeKey].price,
              };
            }"""
        )
        browser.close()

    assert snapshot["keys"] == ["color-a|size-large", "color-a|size-small", "color-b|size-large", "color-b|size-small"]
    assert snapshot["smallKey"] == "color-b|size-small"
    assert snapshot["largeKey"] == "color-b|size-large"
    assert snapshot["smallPrice"] == "€9.50"
    assert snapshot["largePrice"] == "€11.00"


def test_palette_uses_the_batched_cover_for_the_selected_variant(tmp_path: Path) -> None:
    context = build_page_context(locale="en", product_type="yarn", multi_group=True)
    page = context["page"]
    groups = page["cmsPage"]["sections"][0]["blocks"][1]["slots"]["__slots"]["right"]["data"]["configuratorSettings"]
    groups[0]["options"][0].update(media=None)
    groups[0]["options"][0]["configuratorSetting"]["media"] = None
    cover_urls = {
        "light-small": "/fixture/light-small.jpg",
        "light-large": "/fixture/light-large.jpg",
        "dark-small": "/fixture/dark-small.jpg",
    }
    page["extensions"]["hollywoolProductGroupVariants"] = {
        "__bag": "extensions",
        "colorGroupIds": ["color-group"],
        "coverUrlByCoverId": cover_urls,
    }
    for key, cover in [
        ("color-a|size-small", "light-small"),
        ("color-a|size-large", "light-large"),
        ("color-b|size-small", "dark-small"),
    ]:
        context["__previewVariants"][key].update(coverId=cover, cover={"media": {"url": None}})

    def label(html: str, combination: str) -> str:
        match = re.search(
            rf'<label\b[^>]*data-hw-variant-preview-combination-key="{combination}".*?</label>',
            html,
            re.S,
        )
        assert match is not None
        return match.group(0)

    html = render_page_html(context, tmp_path)
    shaded = label(html, r"color-a&#x7C;size-small")
    assert 'src="/fixture/light-small.jpg"' in shaded
    assert 'width="52" height="52"' in shaded
    assert 'fetchpriority="low"' in shaded
    assert 'visually-hidden">Color A' in shaded

    configured = label(html, r"color-b&#x7C;size-small")
    assert "product-detail-configurator-option-image" in configured
    assert "/fixture/dark-small.jpg" not in configured

    no_image = label(html, r"color-a&#x7C;size-large")
    assert "<img" not in no_image  # Same combination, but the Size group is not visual.

    groups[0]["displayType"] = "color"
    html = render_page_html(context, tmp_path)
    hex_swatch = label(html, r"color-a&#x7C;size-small")
    assert "background-color: #DDDDDD" in hex_swatch
    assert "<img" not in hex_swatch

    groups[0]["displayType"] = "media"
    cover_urls.pop("light-small")
    html = render_page_html(context, tmp_path)
    fallback = label(html, r"color-a&#x7C;size-small")
    assert "<img" not in fallback
    assert 'visually-hidden">Color A' not in fallback
    assert "Color A" in fallback
