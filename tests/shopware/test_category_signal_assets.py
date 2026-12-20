import re
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8")


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('Hollywool\\Perf\\Storefront\\CategorySignal\\CategorySignalService', True, id='services-in-000'),
        pytest.param('sales_channel.product.repository', True, id='services-in-001'),
        pytest.param('translator', True, id='services-in-002'),
        pytest.param('Hollywool\\Perf\\Storefront\\CategorySignal\\CategorySignalCmsElementResolver', True, id='services-in-003'),
        pytest.param('name="shopware.cms.data_resolver"', True, id='services-in-004'),
    ],
)
def test_category_signal_resolver_is_registered(needle, expected) -> None:
    services = read(PLUGIN / "Resources/config/services.xml")

    _texts = {'services': services}
    assert (needle in _texts['services']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('getCalculatedPrice()', True, id='service-in-000'),
        pytest.param('getListPrice()', True, id='service-in-001'),
        pytest.param('getRegulationPrice()', True, id='service-in-002'),
        pytest.param('listUnitPrice <= $unitPrice', True, id='service-in-003'),
        pytest.param('saleFilterUrl(', True, id='service-in-004'),
        pytest.param("'hw-sale=1'", True, id='service-in-005'),
        pytest.param("EqualsAnyFilter('categoryTree'", True, id='service-in-006'),
        pytest.param('promotion.repository', False, id='service-notin-007'),
        pytest.param('Promotion', False, id='service-notin-008'),
    ],
)
def test_category_signal_uses_current_category_price_contract(needle, expected) -> None:
    service = read(PLUGIN / "Storefront/CategorySignal/CategorySignalService.php")

    _texts = {'service': service}
    assert (needle in _texts['service']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('hw-category-signal', True, id='template-in-000'),
        pytest.param('data-hw-category-signal-source', True, id='template-in-001'),
        pytest.param('signal.visible', True, id='template-in-002'),
        pytest.param('hollywool.categorySignal.ariaLabel', True, id='template-in-004'),
        pytest.param('hollywool.categorySignal.codePrefix', True, id='template-in-005'),
    ],
)
def test_category_signal_element_template_is_accessible_and_mobile_safe(needle, expected) -> None:
    template = read(
        PLUGIN
        / "Resources/views/storefront/element/cms-element-hollywool-category-signal.html.twig"
    )

    _texts = {'template': template}
    assert (needle in _texts['template']) is expected


def test_category_signal_action_styles_preserve_touch_target_size() -> None:
    styles = PLUGIN / "Resources/app/storefront/src/scss"
    assert "@import 'category-signal';" in read(styles / "base.scss")
    rule = re.search(
        r"\.hw-category-signal__code,\s*\.hw-category-signal__cta\s*\{([^}]*)\}",
        read(styles / "category-signal.scss"),
    )
    assert rule is not None
    assert "min-height: 44px;" in rule[1]


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('registerCmsElement', True, id='registration-in-000'),
        pytest.param('registerCmsBlock', False, id='registration-notin-001'),
        pytest.param('hollywool-category-signal', True, id='registration-in-002'),
        pytest.param('manualVariant', True, id='registration-in-003'),
        pytest.param('autoSignals', True, id='registration-in-004'),
        pytest.param('discounted_products', True, id='registration-in-005'),
    ],
)
def test_category_signal_admin_element_is_registered_not_block(needle, expected) -> None:
    registration = read(
        PLUGIN / "Resources/app/administration/src/module/sw-cms/elements/category-signal/index.js"
    )

    _texts = {'registration': registration}
    assert (needle in _texts['registration']) is expected


def test_category_signal_snippets_are_registered() -> None:
    snippet = read(PLUGIN / "Resources/snippet/storefront.en-GB.json")
    translation_map = read(ROOT / "docs/kb/STOREFRONT_TRANSLATION_MAP.md")

    for key in [
        "ariaLabel",
        "codePrefix",
        "autoDiscount",
        "headline",
        "body",
        "cta",
    ]:
        assert key in snippet

    assert "hollywool.categorySignal.autoDiscount.headline" in translation_map
