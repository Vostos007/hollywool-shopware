from pathlib import Path

from tests.storefront_assets import hollywool_perf_global_assets


ROOT = Path(__file__).resolve().parents[2]
PLUGIN_ROOT = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront"
)

RANGE_FILTER = PLUGIN_ROOT / "component/listing/filter/filter-range.html.twig"
FILTER_PANEL = PLUGIN_ROOT / "component/listing/filter-panel.html.twig"


def test_range_filter_template_adds_slider_controls_without_replacing_native_inputs() -> None:
    source = RANGE_FILTER.read_text(encoding="utf-8")

    assert (
        "{% sw_extends '@Storefront/storefront/component/listing/filter/filter-range.html.twig' %}"
        in source
    )
    assert "{% block component_filter_range_container %}" in source
    assert "{{ parent() }}" in source
    assert 'data-hw-range-slider="true"' in source
    assert 'class="hw-range-slider__input hw-range-slider__input--min"' in source
    assert 'class="hw-range-slider__input hw-range-slider__input--max"' in source
    assert 'type="range"' in source


def test_range_slider_javascript_binds_initial_and_ajax_inserted_filters() -> None:
    source = hollywool_perf_global_assets(ROOT)

    assert "function bindRangeSlider(slider)" in source
    assert "function initRangeSliders(root)" in source
    assert "function syncRangeSliders(root)" in source
    assert "dispatchEvent(new Event('input', { bubbles: true }))" in source
    assert "initRangeSliders(node);" in source
    assert "initRangeSliders(document);" in source


def test_price_and_meterage_still_use_shopware_range_filter_component() -> None:
    source = FILTER_PANEL.read_text(encoding="utf-8")

    assert "name: 'hollywool-yarn-meterage'" in source
    assert "minKey: 'min-yarn-meterage'" in source
    assert "maxKey: 'max-yarn-meterage'" in source
    assert "{{ parent() }}" in source
