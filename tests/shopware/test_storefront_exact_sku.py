import subprocess
from pathlib import Path
from xml.etree import ElementTree


ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"


def test_exact_sku_wraps_native_sql_and_opensearch_search_builders() -> None:
    config = ElementTree.parse(PLUGIN / "Resources/config/services.xml")
    namespace = {"s": "http://symfony.com/schema/dic/services"}
    service = config.find(
        ".//s:service[@id='Hollywool\\Perf\\Search\\StorefrontExactSkuSearchBuilder']",
        namespace,
    )
    assert service is not None
    assert service.attrib["decorates"].endswith("\\ProductSearchBuilderInterface")
    assert int(service.attrib["decoration-priority"]) < -50_000
    assert service.find("s:tag[@name='kernel.event_subscriber']", namespace) is not None


def test_confirmed_sku_bypasses_fuzzy_and_keeps_its_native_variant() -> None:
    result = subprocess.run(
        ["php", str(Path(__file__).with_name("storefront_exact_sku_runtime.php"))],
        capture_output=True,
        text=True,
        timeout=10,
        cwd=ROOT,
        check=False,
    )
    assert result.returncode == 0, result.stderr or result.stdout
    assert result.stdout.strip() == "OK"


def test_exact_search_title_and_primary_action_link_to_the_pinned_variant() -> None:
    directory = PLUGIN / "Resources/views/storefront/component/product/card"
    box = (directory / "box-standard.html.twig").read_text()
    action = (directory / "action.html.twig").read_text()
    for template in (box, action):
        assert "product.id == app.request.attributes.get('hollywool_exact_sku')" in template
        assert "hwExactSku ? product.id : (product.parentId ?: product.id)" in template
    assert "{% if hwExactSku or hwIsDigital %}" in action
