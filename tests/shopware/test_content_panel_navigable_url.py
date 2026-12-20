import json
import subprocess
from pathlib import Path

import pytest

CONTRACT = Path(__file__).with_name("content_panel_navigable_url_contract.php")


@pytest.mark.parametrize(
    ("url", "accepted"),
    [
        ("/en/yarn/", "/en/yarn/"),
        ("https://hollywool.eu/", "https://hollywool.eu/"),
        ("mailto:hello@example.test", "mailto:hello@example.test"),
        ("tel:+33123456789", "tel:+33123456789"),
        ("../yarn/", None),
        ("/../yarn/", None),
        ("javascript:alert(1)", None),
        ("data:text/html,hi", None),
        ('"><script>', None),
    ],
)
def test_content_panel_navigable_url(url: str, accepted: str | None) -> None:
    result = subprocess.run(
        ["php", str(CONTRACT), url],
        capture_output=True,
        text=True,
        check=True,
        timeout=30,
    )
    assert json.loads(result.stdout)["accepted"] == accepted


def test_content_panel_template_blocks_javascript_href() -> None:
    template = Path(
        "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/element/cms-element-hollywool-content-panel.html.twig"
    ).read_text(encoding="utf-8")
    assert "hw_navigable_href" in template
    assert "panel.ctaUrl|escape('html_attr')" not in template


def test_content_panel_template_escapes_alt_with_html_attr() -> None:
    template = Path(
        "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/element/cms-element-hollywool-content-panel.html.twig"
    ).read_text(encoding="utf-8")
    assert "striptags|e('html_attr')" in template
    assert "default('Products')|sw_sanitize" not in template