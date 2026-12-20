"""The non-DAL kits hub has reciprocal localized discovery, but filtered views do not."""
from pathlib import Path
import os
import shutil
import subprocess
import xml.etree.ElementTree as ET

import pytest

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).with_name("kit_hub_discovery_runtime.php")
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf"


def test_services_register_the_provider_and_storefront_subscriber():
    root = ET.parse(PLUGIN / "src/Resources/config/services.xml")
    service = next(
        item for item in root.iter()
        if item.attrib.get("id") == "Hollywool\\Perf\\Storefront\\Seo\\KitHubDiscovery"
    )
    assert {node.attrib["name"] for node in service if node.tag.endswith("tag")} == {
        "shopware.sitemap_url_provider", "kernel.event_subscriber"
    }


def test_kit_hub_discovery_in_php():
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail("Native PHP is required for the kits discovery harness")
        pytest.skip("PHP is unavailable")
    result = subprocess.run([php, str(RUNTIME)], cwd=ROOT, capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr or result.stdout
    assert result.stdout.strip() == "ok"
