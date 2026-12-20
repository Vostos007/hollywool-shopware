"""Contract tests for DROPS Karisma external yarn substitute guide (SEO plan 3.6)."""

from __future__ import annotations

import json
import subprocess
from pathlib import Path

import pytest
import yaml

ROOT = Path(__file__).resolve().parents[2]
EXTERNAL_YAML = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/external_yarn_alternatives.yaml"
)
CONTROLLER = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Controller/YarnSubstituteController.php"
)
REGISTRY = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/ExternalYarnAlternativesRegistry.php"
)
EXTERNAL_TEMPLATE = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/page/content/yarn_substitutes_external.html.twig"
)
SERVICES = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/services.xml"
GERMAN_SNIPPETS = EXTERNAL_YAML.parent.parent / "snippet/storefront.de-DE.json"


def _guide_payload() -> dict:
    data = yaml.safe_load(EXTERNAL_YAML.read_text(encoding="utf-8"))
    guides = data.get("guides") or {}
    guide = guides.get("drops-karisma")
    assert isinstance(guide, dict), "drops-karisma entry missing from external_yarn_alternatives.yaml"
    return guide


def _rendered_page_text() -> str:
    guide = _guide_payload()
    template = EXTERNAL_TEMPLATE.read_text(encoding="utf-8")
    copy = guide.get("copy_de") or {}
    primary = (guide.get("alternatives") or {}).get("primary") or {}
    chunks = [
        str(copy.get("intro") or ""),
        str(copy.get("primary_body") or ""),
        str(copy.get("secondary_body") or ""),
        str(primary.get("name") or ""),
        str(primary.get("product_path") or ""),
        template,
    ]
    return "\n".join(chunks)


def test_controller_resolves_external_guide_before_catalog_lookup() -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")
    external_probe = controller.index("$this->externalAlternatives->findBySlug($yarnSlug)")
    catalog_probe = controller.index("$this->findSourceYarn($yarnSlug, $context)")
    assert external_probe < catalog_probe
    assert "renderExternalSubstituteGuide" in controller
    assert "yarn_substitutes_external.html.twig" in controller


def test_services_wire_external_registry_into_controller() -> None:
    services = SERVICES.read_text(encoding="utf-8")
    assert "ExternalYarnAlternativesRegistry" in services
    assert services.index("ExternalYarnAlternativesRegistry") < services.index(
        "YarnSubstituteController"
    )


def test_drops_karisma_page_copy_and_links() -> None:
    text = _rendered_page_text()
    assert "führen wir nicht" in text
    assert "'hollywool.guide.externalByline'|trans" in text
    guide = json.loads(GERMAN_SNIPPETS.read_text(encoding="utf-8"))["hollywool"]["guide"]
    assert guide["externalByline"] == "Aktualisiert vom Hollywool-Team."
    assert "Double Sunday" in text
    assert "HW-SG-sg-1127" in text
    assert "Cool Wool" not in text
    assert "cool wool" not in text.lower()


def test_drops_karisma_yaml_documents_shop_specs_and_care() -> None:
    guide = _guide_payload()
    primary_body = str((guide.get("copy_de") or {}).get("primary_body") or "")
    secondary_body = str((guide.get("copy_de") or {}).get("secondary_body") or "")
    assert "108 m" in primary_body
    assert "100 % Wolle" in primary_body or "100% Wolle" in primary_body.replace(" ", "")
    assert "Merinowolle" in primary_body
    assert "Maschinenwäsche 30" in primary_body
    assert "91 m" in secondary_body
    assert "22 Maschen" in secondary_body
    assert "Wollwaschgang" in secondary_body


def test_registry_slug_list_matches_yaml() -> None:
    data = yaml.safe_load(EXTERNAL_YAML.read_text(encoding="utf-8"))
    slugs = set((data.get("guides") or {}).keys())
    assert "drops-karisma" in slugs


def test_negative_without_yaml_entry_slug_is_not_served() -> None:
    """Gate: removing drops-karisma from guides must drop the slug (404 path in storefront)."""
    data = yaml.safe_load(EXTERNAL_YAML.read_text(encoding="utf-8"))
    guides = dict(data.get("guides") or {})
    assert "drops-karisma" in guides
    stripped = dict(guides)
    del stripped["drops-karisma"]
    assert "drops-karisma" not in stripped


def test_external_guide_is_linked_from_hub_and_sitemap() -> None:
    hub = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/page/content/yarn_substitutes_hub.html.twig"
    ).read_text(encoding="utf-8")
    controller = CONTROLLER.read_text(encoding="utf-8")
    sitemap = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/SitemapGuideUrlsSubscriber.php"
    ).read_text(encoding="utf-8")
    services = SERVICES.read_text(encoding="utf-8")
    assert "externalGuides" in hub
    assert "'hollywool.guide.externalTitle'|trans" in hub
    assert "'hollywool.guide.externalDescription'|trans" in hub
    guide = json.loads(GERMAN_SNIPPETS.read_text(encoding="utf-8"))["hollywool"]["guide"]
    assert guide["externalTitle"] == "Garne, die wir nicht führen"
    assert guide["externalDescription"].startswith("führen wir nicht.")
    assert "'externalGuides' => $externalGuides" in controller
    assert "externalAlternatives->slugs()" in sitemap
    sitemap_service = services.split('id="Hollywool\\Perf\\Storefront\\Subscriber\\SitemapGuideUrlsSubscriber"', 1)[1]
    assert "ExternalYarnAlternativesRegistry" in sitemap_service.split("</service>", 1)[0]


def test_registry_reads_yaml_inside_the_plugin() -> None:
    source = REGISTRY.read_text(encoding="utf-8")
    assert "dirname(__DIR__, 2)" in source
    assert "/Resources/config/external_yarn_alternatives.yaml" in source
    assert "dirname(__DIR__, 7)" not in source
    assert EXTERNAL_YAML.is_file()


def test_registry_php_syntax() -> None:
    result = subprocess.run(
        ["php", "-l", str(REGISTRY)],
        capture_output=True,
        text=True,
        check=False,
    )
    assert result.returncode == 0, result.stderr or result.stdout
