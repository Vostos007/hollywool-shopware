from pathlib import Path

import subprocess

import pytest

ROOT = Path(__file__).resolve().parents[2]
BUY_WIDGET = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/buy-widget/buy-widget.html.twig"
)
CONFIGURATOR = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/buy-widget/configurator.html.twig"
)
EXTENSION = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ConfiguratorPreviewTwigExtension.php"
)
PROBE = ROOT / "tests/shopware/variant_label_tail_probe.php"


@pytest.mark.parametrize(
    ("path", "needle", "expected"),
    [
        # PDP reference price line: short «kg» form keeps the true basis —
        # 1 kg → «€44.70 / kg», 0.1 kg → «€4.47 / 0.1 kg» (owner F2; the
        # referenceUnit is never dropped for non-one bases). Metre and any
        # other unit keep the long upstream form (owner decision).
        pytest.param(
            BUY_WIDGET,
            "product.unit is not null and product.unit.shortCode == 'kg'",
            True,
            id="buy-widget-kg-branch-000",
        ),
        pytest.param(
            BUY_WIDGET,
            "{{ price.referencePrice.price|currency }} / {{ price.referencePrice.referenceUnit == 1 ? '' : price.referencePrice.referenceUnit ~ ' ' }}kg",
            True,
            id="buy-widget-short-form-keeps-basis-001",
        ),
        pytest.param(
            BUY_WIDGET,
            "{{ price.referencePrice.price|currency }} / {{ price.referencePrice.referenceUnit }} {{ price.referencePrice.unitName }}",
            True,
            id="buy-widget-long-fallback-002",
        ),
        # Instant switch preview (label data attribute payload): same unit
        # contract so the immediate preview can never diverge from the
        # server-rendered reference price line that replaces it after AJAX.
        pytest.param(
            CONFIGURATOR,
            "{% if hwVariantUnitShortCode == 'kg' %}",
            True,
            id="configurator-preview-kg-branch-003",
        ),
        pytest.param(
            CONFIGURATOR,
            "hwVariantPrice.referencePrice.price|currency ~ ' / ' ~ (hwVariantPrice.referencePrice.referenceUnit == 1 ? '' : hwVariantPrice.referencePrice.referenceUnit ~ ' ') ~ 'kg'",
            True,
            id="configurator-preview-short-form-keeps-basis-004",
        ),
        pytest.param(
            CONFIGURATOR,
            "hwVariantPrice.referencePrice.price|currency ~ ' / ' ~ hwVariantPrice.referencePrice.referenceUnit ~ ' ' ~ hwVariantPrice.referencePrice.unitName",
            True,
            id="configurator-preview-long-fallback-005",
        ),
        # Instant preview JSON map producer: unit short code comes from the
        # hydrated page product unit (preview variants carry no unit
        # association), and the PHP payload uses the identical branch so the
        # map payload and the data attributes render the same string.
        pytest.param(
            EXTENSION,
            "$productProperty->getValue($page)?->getUnit()?->getShortCode()",
            True,
            id="extension-unit-short-source-006",
        ),
        pytest.param(
            EXTENSION,
            "\\is_string($unitShortCode) && $unitShortCode === 'kg'",
            True,
            id="extension-kg-branch-007",
        ),
        pytest.param(
            EXTENSION,
            "(string) $reference->getReferenceUnit()) . ' ' . (string) $reference->getUnitName()",
            True,
            id="extension-long-fallback-008",
        ),
        # PR1474 review finding 1: method_exists() alone is not a value
        # check — a bare real ProductPage has the accessor while the typed
        # product property is still uninitialized and getProduct() fatals.
        # The native availability check guards the value, it does not hide
        # the exception.
        pytest.param(
            EXTENSION,
            "\\property_exists($page, 'product')",
            True,
            id="extension-native-availability-009",
        ),
        pytest.param(
            EXTENSION,
            "$productProperty->isInitialized($page)",
            True,
            id="extension-initialized-guard-010",
        ),
        pytest.param(
            EXTENSION,
            "method_exists($page, 'getProduct')",
            False,
            id="extension-no-method-exists-guard-011",
        ),
        pytest.param(
            EXTENSION,
            "try {",
            False,
            id="extension-no-hidden-exception-012",
        ),
    ],
)
def test_reference_price_short_form_contract(
    path: Path, needle: str, expected: bool
) -> None:
    """Owner F2: «€44.70 / kg» — короткая форма только для kg; база 0.1 kg
    сохраняется («/ 0.1 kg»), остальные юниты — длинный фолбэк."""
    source = path.read_text(encoding="utf-8")
    assert (needle in source) is expected


def test_reference_price_block_stays_single_line_semantics() -> None:
    source = BUY_WIDGET.read_text(encoding="utf-8")
    block = source.split("{% block buy_widget_price_unit_reference_content %}", 1)[1].split("{% endblock %}", 1)[0]
    # Обе ветки внутри одного <p data-hw-product-reference-price> — селектор
    # переключения вариантов (main.js sync) продолжает находить строку.
    assert block.count("<p") == 1 and block.count("</p>") == 1
    assert "data-hw-product-reference-price" in block


def test_preview_map_safe_for_bare_real_product_page() -> None:
    """PR1474 review finding 1, behavioural: previewMapJson on a bare REAL-
    shape ProductPage (typed product property uninitialized) must not fatal
    and must degrade to the long unit form; page products with a kg unit keep
    the short form with the true basis; metre stays long."""
    result = subprocess.run(
        ["php", str(PROBE.relative_to(ROOT)), "--preview-map"],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=False,
    )
    assert result.returncode == 0, result.stdout + result.stderr
    assert "ПРОВАЛ" not in result.stderr
    assert result.stdout.count("ok ") == 4
