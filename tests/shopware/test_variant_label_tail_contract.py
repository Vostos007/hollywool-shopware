from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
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
        # The switch preview label attribute is prepared before rendering:
        # the supplier placeholder resolves to the real variant tail with the
        # same semantics as StructuredData\VariantColorLabel::resolve
        # (placeholder regex on a TRIMMED copy, « - » tail split, no
        # fabrication on missing or ambiguous data), expressed with builtin
        # twig filters. The resolved label is used in title, visible fallback
        # and visually-hidden text.
        pytest.param(
            CONFIGURATOR,
            "{% set hwPreviewVariantName = hwPreviewVariant ? hwPreviewVariant.translated.name|default(hwPreviewVariant.name|default('')) : '' %}",
            True,
            id="configurator-variant-name-000",
        ),
        # PR1474 review finding 2: supplier options can carry surrounding
        # whitespace (« Option 20 »); the anchored placeholder regex must run
        # against a trimmed copy, while genuine labels stay unchanged.
        pytest.param(
            CONFIGURATOR,
            "{% set hwPreviewOptionLabelTrimmed = hwPreviewOptionLabel|trim %}",
            True,
            id="configurator-trimmed-copy-001",
        ),
        pytest.param(
            CONFIGURATOR,
            r"hwPreviewOptionLabelTrimmed matches '/^Option\\s+\\d+$/i'",
            True,
            id="configurator-placeholder-guard-trimmed-002",
        ),
        pytest.param(
            CONFIGURATOR,
            "{% set hwPreviewVariantTail = hwPreviewVariantName|split(' - ')|last|trim %}",
            True,
            id="configurator-tail-split-003",
        ),
        # Parentheses are load-bearing: twig's `not` (precedence 50) binds
        # tighter than `matches` (20), so the unparenthesized spelling parses
        # as «(not tail) matches …» and the no-fabrication guard never lets a
        # real tail through (positive regression caught this in PR1474).
        pytest.param(
            CONFIGURATOR,
            r"{% if hwPreviewVariantTail and not (hwPreviewVariantTail matches '/^Option\\s+\\d+$/i') %}",
            True,
            id="configurator-no-fabrication-guard-004",
        ),
        pytest.param(
            CONFIGURATOR,
            r"{% if hwPreviewVariantTail and not hwPreviewVariantTail matches '/^Option\\s+\\d+$/i' %}",
            False,
            id="configurator-no-unparenthesized-guard-005",
        ),
        pytest.param(
            CONFIGURATOR,
            'data-hw-variant-preview-label="{{ hwPreviewOptionLabel|e(\'html_attr\') }}"',
            True,
            id="configurator-resolved-label-006",
        ),
        pytest.param(
            CONFIGURATOR,
            "{% set hwAccessibleOptionLabel = hwIsVisualGroup "
            "? hwPreviewOptionLabel : option.translated.name %}",
            True,
            id="configurator-color-label-contract-007",
        ),
        pytest.param(
            CONFIGURATOR,
            'title="{{ hwAccessibleOptionLabel }}"',
            True,
            id="configurator-resolved-title-010",
        ),
        pytest.param(
            CONFIGURATOR,
            '<span class="visually-hidden">{{ hwAccessibleOptionLabel }}</span>',
            True,
            id="configurator-resolved-accessible-text-012",
        ),
        pytest.param(
            CONFIGURATOR,
            "{{ hwAccessibleOptionLabel }}",
            True,
            id="configurator-resolved-visible-fallback-013",
        ),
        # The instant preview map label stays the presenter's raw variant
        # label: nothing in the UI renders it, and the harness must be able
        # to load the extension standalone (no cross-class import).
        pytest.param(
            EXTENSION,
            "$label = (new ProductCardVariantPresenter())->variantLabel($variant);",
            True,
            id="extension-map-label-unchanged-008",
        ),
        pytest.param(
            EXTENSION,
            "use Hollywool\\Perf\\Storefront\\StructuredData\\VariantColorLabel;",
            False,
            id="extension-no-cross-class-import-009",
        ),
    ],
)
def test_variant_label_tail_contract(
    path: Path, needle: str, expected: bool
) -> None:
    """Превью переключения готовит правильный label заранее: placeholder
    «Option N» (в том числе с пробелами по краям) → хвост имени варианта;
    missing/ambiguous — сырой label."""
    source = path.read_text(encoding="utf-8")
    assert (needle in source) is expected


def test_variant_label_tail_probe_passes_offline() -> None:
    """Full offline PHP regression: placeholder, hyphenated family, real
    colour tail, missing/ambiguous and whitespace cases (resolve parity)."""
    import subprocess

    result = subprocess.run(
        ["php", str(PROBE.relative_to(ROOT))],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=False,
    )
    assert result.returncode == 0, result.stdout + result.stderr
    assert "ПРОВАЛ" not in result.stderr
    assert result.stdout.count("ok ") == 9


def test_configurator_label_whitespace_regressions() -> None:
    """PR1474 review finding 2, behavioural: the real vendored Twig chain
    resolves a whitespace placeholder to the variant tail, keeps the raw name
    in title, keeps raw on missing preview data and keeps html_attr
    escaping."""
    import subprocess

    result = subprocess.run(
        ["php", str(PROBE.relative_to(ROOT)), "--twig"],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=False,
    )
    assert result.returncode == 0, result.stdout + result.stderr
    assert "ПРОВАЛ" not in result.stderr
    assert result.stdout.count("ok ") == 6
