from pathlib import Path


PROPERTIES_TWIG = (
    Path(__file__).resolve().parents[2]
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/properties.html.twig"
)


def test_product_properties_tab_hides_raw_supplier_taxonomy_groups() -> None:
    source = PROPERTIES_TWIG.read_text(encoding="utf-8")

    # Supplier taxonomy hides by group id list + kategorienr prefix (the
    # current mechanism; the old name-key list hwHiddenPropertyGroupKeys was
    # never defined — plan C fixes the hiding checks to the real mechanism).
    assert "hwHiddenPropertyGroupIds" in source
    assert "hwHiddenPropertyOptionIds" in source
    assert "not (groupKey starts with 'kategorienr')" in source
    assert "not (hwGroupKey starts with 'kategorienr')" in source


def test_product_properties_tab_keeps_composition_out_of_duplicate_table() -> None:
    source = PROPERTIES_TWIG.read_text(encoding="utf-8")

    # Composition/material duplicates collapse by group id in the shared
    # registry (ProductSpecsBuilder::GROUP_ID_SLOTS); the tab keys rows by
    # groupId so same-named translated groups never merge.
    assert "hwPropertyGroups[groupId]" in source
    assert "hwGroupOrderById" in source


def test_product_properties_tab_hides_duplicate_yarn_fields_and_shipping_weight() -> None:
    source = PROPERTIES_TWIG.read_text(encoding="utf-8")

    assert "product.measurements.type('weight')" not in source
    assert "component.product.feature.label.weight" not in source
    # duplicate yarn fields fold into registry slots by id, not by name
    assert "hwPropertyOrderIndexes" not in source


def test_product_properties_tab_orders_groups_by_id_not_by_name() -> None:
    source = PROPERTIES_TWIG.read_text(encoding="utf-8")

    # Plan C / dead end #9: order comes from the id table shared with the
    # buy-widget strip; the translated-name table must be gone.
    assert "hollywool_property_group_order()" in source
    # Unranked groups sit AFTER the known slots (max 230) and BEFORE the
    # Color/Shade tail (300/310, owner decision #2) — 1000+ pushed them
    # behind the tail and broke "Color and Shade last" (Codex #870, kPq).
    assert "hwGroupOrderById[groupId] ?? (240 + loop.index)" in source
    assert "1000 + loop.index" not in source
    assert "hwPropertyOrder" not in source.replace("hwGroupOrderById", "")


def test_product_properties_tab_keeps_group_id_in_collection() -> None:
    source = PROPERTIES_TWIG.read_text(encoding="utf-8")

    # The collection must carry {name, values} per groupId so two groups with
    # one translated name never merge (GROUP_NAME_DUP stays visible to lint).
    assert "{name: groupName, values:" in source
    assert "{name: groupData.name, values: hwKeptValues}" in source
