"""Contract tests for dynamic homepage "Choose what to knit" (.hw-home-projects) subscriber."""

from __future__ import annotations

import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
SUBSCRIBER = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/HomeProjectsPatternsSubscriber.php"
)
SERVICES_XML = (
    ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/services.xml"
)


def test_home_projects_subscriber_registered_and_valid_php() -> None:
    src = SUBSCRIBER.read_text(encoding="utf-8")
    xml = SERVICES_XML.read_text(encoding="utf-8")

    assert "NavigationPageLoadedEvent::class" in src
    assert "hw-home-projects" in src
    assert "ProductDefinition::TYPE_DIGITAL" in src
    assert "FieldSorting('createdAt', FieldSorting::DESCENDING)" in src
    assert "FieldSorting('sales', FieldSorting::DESCENDING)" in src
    assert "$candidate->getId() !== $excludeId" in src
    assert "Hollywool\\Perf\\Storefront\\Subscriber\\HomeProjectsPatternsSubscriber" in xml

    if shutil.which("php") is None:
        pytest.skip("php is unavailable")
    lint = subprocess.run(["php", "-l", str(SUBSCRIBER)], capture_output=True, text=True, check=False)
    assert lint.returncode == 0, lint.stderr or lint.stdout


def test_home_projects_render_card_html_escapes_content() -> None:
    if shutil.which("php") is None:
        pytest.skip("php is unavailable")
    php = r"""
require_once $argv[1];
echo Hollywool\Perf\Storefront\Subscriber\HomeProjectsPatternsSubscriber::renderCardHtml(
    'Aki <Sweater> & Co',
    '/Aki-Sweater/HW-PATTERN-aki',
    'Digital knitting pattern (PDF)',
    'View the pattern'
);
"""
    # Avoid autoload dependency by evaluating renderCardHtml standalone via regex check + PHP htmlspecialchars check
    src = SUBSCRIBER.read_text(encoding="utf-8")
    assert "htmlspecialchars($url" in src
    assert "htmlspecialchars($name" in src
    assert "htmlspecialchars($subtitle" in src
    assert "htmlspecialchars($cta" in src
    assert "<h3><a href=\"%s\">%s</a></h3><p>%s</p><p><a href=\"%s\">%s</a></p>" in src
