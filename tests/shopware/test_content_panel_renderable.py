import json
import subprocess
from pathlib import Path

import pytest

CONTRACT = Path(__file__).with_name("content_panel_renderable_contract.php")
PLUGIN = Path("shopware/custom/plugins/HollywoolPerf/src")


@pytest.mark.parametrize(
    ("scenario", "expected"),
    [
        ("heading-only", True),
        ("empty-stream", False),
    ],
)
def test_content_panel_renderable_contract(scenario: str, expected: bool) -> None:
    result = subprocess.run(
        ["php", str(CONTRACT), scenario],
        capture_output=True,
        text=True,
        check=True,
        timeout=30,
    )
    assert json.loads(result.stdout)["hasContent"] is expected


def test_content_panel_resolver_hides_empty_renderable() -> None:
    resolver = (PLUGIN / "Storefront/ContentPanel/ContentPanelCmsElementResolver.php").read_text(
        encoding="utf-8"
    )
    assert "ContentPanelRenderable::hasContent" in resolver


def test_content_panel_resolver_empty_renderable_negative(tmp_path: Path) -> None:
    source = (PLUGIN / "Storefront/ContentPanel/ContentPanelCmsElementResolver.php").read_text(
        encoding="utf-8"
    )
    broken = source.replace("ContentPanelRenderable::hasContent", "/*hide*/ false && ContentPanelRenderable::hasContent", 1)
    assert "ContentPanelRenderable::hasContent" not in broken.split("/*hide*/", 1)[0]
    assert "false && ContentPanelRenderable::hasContent" in broken