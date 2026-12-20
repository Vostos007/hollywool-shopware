import json
import subprocess
from pathlib import Path
from xml.etree import ElementTree

ROOT = Path(__file__).resolve().parents[2]
ORG_TEMPLATE = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/layout/structured-data/json-ld-organization.html.twig"
)
CORE_META = ROOT / "tests/shopware/pdp_v2_render/core_views/storefront/layout/meta.html.twig"
PRODUCT_JSONLD = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/layout/structured-data/json-ld-product.html.twig"
)
VARIANT_COLOR = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/StructuredData/VariantColorLabel.php"
)


def _variant_color(option_name: str, variant_name: str) -> str:
    php = f"""require {str(VARIANT_COLOR)!r};
echo \\Hollywool\\Perf\\Storefront\\StructuredData\\VariantColorLabel::resolve({json.dumps(option_name, ensure_ascii=False)}, {json.dumps(variant_name, ensure_ascii=False)});
"""
    result = subprocess.run(["php", "-r", php], check=False, capture_output=True, text=True)
    assert result.returncode == 0, result.stderr
    return result.stdout


def test_core_includes_organization_by_the_path_the_plugin_overrides() -> None:
    relative = ORG_TEMPLATE.relative_to(
        ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views"
    )
    assert f"@Storefront/{relative.as_posix()}" in CORE_META.read_text(encoding="utf-8")


def test_organization_template_declares_legal_entity_not_local_business() -> None:
    source = ORG_TEMPLATE.read_text(encoding="utf-8")
    assert "sw_extends" in source
    assert "'@type': 'Organization'" in source
    assert (
        "legalName: config('HollywoolPerf.config.organizationLegalName') "
        "?? hollywool_config_default('organizationLegalName')"
        in source
    )
    config = ElementTree.parse(ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/config.xml")
    assert config.findtext(".//card/*[name='organizationLegalName']/defaultValue") == "Hollywool SAS"
    assert "LocalBusiness" not in source
    assert "streetAddress: '2 rue Coysevox'" in source
    assert "addressLocality: 'Lyon'" in source
    assert "email: config('core.basicInformation.email') ?: 'info@hollywool.eu'" in source
    assert "hasMerchantReturnPolicy" in source
    assert "ReturnFeesCustomerResponsibility" in source


def test_organization_return_policy_follows_visitor_country() -> None:
    source = ORG_TEMPLATE.read_text(encoding="utf-8")
    assert "applicableCountry: hollywool_delivery_promise(context).countryIso" in source
    assert "applicableCountry: 'FR'" not in source


def test_product_jsonld_uses_variant_color_label() -> None:
    source = PRODUCT_JSONLD.read_text(encoding="utf-8")
    assert source.count("hollywool_variant_color_label(") == 2


def test_variant_color_label_replaces_generic_option_names() -> None:
    assert _variant_color("Option 20", "BC Garn Bio Shetland GOTS - 20 Indigoblau") == "20 Indigoblau"


def test_twig_color_label_accepts_missing_variant_name() -> None:
    extension = (
        ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/JsonLdTwigExtension.php"
    ).read_text(encoding="utf-8")
    assert "variantColorLabel(?string $optionName, ?string $variantProductName)" in extension


def test_variant_color_label_keeps_real_option_names() -> None:
    assert _variant_color("Indigoblau", "BC Garn Bio Shetland GOTS - 20 Indigoblau") == "Indigoblau"
    assert _variant_color("Option 20", "BC Garn Bio Shetland GOTS") == "Option 20"
