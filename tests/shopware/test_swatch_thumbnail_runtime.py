import re
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]


def test_swatch_thumbnail_selection_preserves_preview_and_fallback():
    php = shutil.which("php")
    if not php:
        pytest.skip("PHP CLI unavailable")
    result = subprocess.run(
        [php, str(ROOT / "tests/shopware/swatch_thumbnail_runtime.php")],
        text=True,
        capture_output=True,
        check=False,
    )
    assert result.returncode == 0, result.stdout + result.stderr
    assert "Slider and suggest criteria passed" in result.stdout
    assert "10 cases passed" in result.stdout


def test_swatch_thumbnail_does_not_reduce_optimistic_gallery_quality():
    node = shutil.which("node")
    if not node:
        pytest.skip("Node CLI unavailable")
    result = subprocess.run(
        [node, "--test", "tests/shopware/swatch_preview_runtime.cjs"],
        cwd=ROOT,
        text=True,
        capture_output=True,
        check=False,
    )
    assert result.returncode == 0, result.stdout + result.stderr


def test_card_swatch_twig_only_emits_srcset_and_sizes_when_thumbnails_exist():
    template = (
        ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views"
        / "storefront/component/product/card/action.html.twig"
    ).read_text(encoding="utf-8")
    assert re.search(
        r'<img src="{{ swatch.image }}"{% if swatch.swatchSrcset\|default %}'
        r' srcset="{{ swatch.swatchSrcset }}" sizes="44px"{% endif %}',
        template,
    )
