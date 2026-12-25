"""Ravelry FAQPage JSON-LD: a question ships only when its value is really filled.

Renders the REAL ravelry_faq_schema.html.twig through the vendored Twig engine.
"""

from __future__ import annotations

import json
import re
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
ANALYTICS = (
    ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/analytics"
)
AUTOLOAD = ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"

RENDER_PHP = r"""
require $argv[1];
$env = new Twig\Environment(new Twig\Loader\FilesystemLoader($argv[2]), ['strict_variables' => true]);
echo $env->render('ravelry_faq_schema.html.twig', json_decode(stream_get_contents(STDIN), true));
"""

NAME = "Peer's \"Gynt\" </script> & Co"
GAUGE = "22 sts = 4\""
NEEDLE = "3.5mm - 4.0mm"


def _render(custom_fields: dict | None) -> str:
    context = {"page": {"product": {"name": NAME, "translated": {"name": NAME}, "customFields": custom_fields}}}
    proc = subprocess.run(
        ["php", "-r", RENDER_PHP, "--", str(AUTOLOAD), str(ANALYTICS)],
        input=json.dumps(context),
        capture_output=True,
        text=True,
        check=False,
    )
    assert proc.returncode == 0, proc.stdout + proc.stderr
    return proc.stdout


def _answers(html: str) -> list[str]:
    blocks = re.findall(r'<script type="application/ld\+json">(.*?)</script>', html, re.S)
    assert len(blocks) == 1, html
    faq = json.loads(blocks[0])
    assert faq["@context"] == "https://schema.org"
    assert faq["@type"] == "FAQPage"
    assert all(NAME in question["name"] for question in faq["mainEntity"])
    return [question["acceptedAnswer"]["text"] for question in faq["mainEntity"]]


@pytest.mark.parametrize("empty", [None, "", "   ", "-", " — ", "\u00a0", "\u2009—\u00a0", "n/a", 22, "22", 1e-9, "1e3", "1.5E+3", [], ["22 sts"]])
def test_no_filled_value_no_block(empty: object) -> None:
    fields = {"hollywool_ravelry_gauge": empty, "hollywool_ravelry_needle_size": empty}
    assert _render(fields).strip() == ""


@pytest.mark.parametrize("fields", [None, {}])
def test_no_fields_no_block(fields: dict | None) -> None:
    assert _render(fields).strip() == ""


def test_gauge_only() -> None:
    answers = _answers(_render({"hollywool_ravelry_gauge": GAUGE, "hollywool_ravelry_needle_size": ""}))
    assert answers == [f"The verified gauge for {NAME} is {GAUGE}."]


@pytest.mark.parametrize("gauge", [{}, {"hollywool_ravelry_gauge": "-"}, {"hollywool_ravelry_gauge": ["22"]}])
def test_needle_only(gauge: dict) -> None:
    answers = _answers(_render({**gauge, "hollywool_ravelry_needle_size": NEEDLE}))
    assert answers == [f"The recommended needle size for {NAME} is {NEEDLE}."]


def test_both() -> None:
    answers = _answers(_render({"hollywool_ravelry_gauge": GAUGE, "hollywool_ravelry_needle_size": NEEDLE}))
    assert answers == [
        f"The verified gauge for {NAME} is {GAUGE}.",
        f"The recommended needle size for {NAME} is {NEEDLE}.",
    ]
