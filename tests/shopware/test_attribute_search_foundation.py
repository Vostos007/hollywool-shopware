import json
import subprocess
from pathlib import Path
from xml.etree import ElementTree

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf"


def test_dictionary_skeleton_is_one_file_per_attribute_type() -> None:
    directory = PLUGIN / "src/Resources/search-synonyms"
    files = sorted(path.name for path in directory.glob("*.json"))

    assert files == [
        "brand.json",
        "category.json",
        "color.json",
        "material.json",
        "model.json",
        "purpose.json",
        "season.json",
        "weight.json",
    ]
    expected_fields = {
        "brand.json": "manufacturer.name",
        "category.json": "categories.name",
        "color.json": "options.name",
        "material.json": "properties.name",
        "model.json": "name",
        "purpose.json": "categories.name",
        "season.json": "properties.name",
        "weight.json": "properties.name",
    }
    for name in files:
        dictionary = json.loads((directory / name).read_text())
        assert dictionary["schema"] == 1
        assert dictionary["field"] == expected_fields[name]
        assert isinstance(dictionary["synonyms"], dict)
        if name in ("material.json", "model.json", "color.json", "brand.json", "category.json"):
            # S1 filled the material dictionary, SEC-C3 the color dictionary,
            # C2 the brand dictionary, C1 the category section dictionary;
            # structural depth lives in the lane tests. Here: non-empty
            # per-locale groups.
            assert dictionary["synonyms"], f"{name} dictionary must not be empty"
            for locale, groups in dictionary["synonyms"].items():
                assert groups, f"{name} dictionary has no groups for {locale}"
        else:
            assert dictionary["synonyms"] == {}


def test_attribute_search_services_are_loaded_separately() -> None:
    services = (PLUGIN / "src/Resources/config/services.xml").read_text()
    assert '<import resource="attribute_search.xml" />' in services

    root = ElementTree.parse(PLUGIN / "src/Resources/config/attribute_search.xml").getroot()
    namespace = {"s": "http://symfony.com/schema/dic/services"}
    service_ids = {service.attrib["id"] for service in root.findall(".//s:service", namespace)}

    assert service_ids == {
        "Hollywool\\Perf\\Search\\AttributeSearchDictionaryLoader",
        "Hollywool\\Perf\\Search\\ProductPropertySynonymSubscriber",
    }


def test_property_search_migration_is_narrow_and_ranked_below_existing_fields() -> None:
    migration = (
        PLUGIN
        / "src/Migration/Migration1787415420EnablePropertyNameSearch.php"
    ).read_text()

    assert "WHERE" in migration and "IN (:properties, :categories)" in migration
    assert "'properties' => 'properties.name'" in migration
    assert "'categories' => 'categories.name'" in migration
    assert "searchable" in migration and "tokenize" in migration and "ranking" in migration
    assert "THEN 300" in migration
    assert "THEN 200" in migration
    assert "INSERT" not in migration


def test_variant_color_search_migration_only_enables_option_names() -> None:
    migration = (
        PLUGIN
        / "src/Migration/Migration1787474629EnableVariantColorSearch.php"
    ).read_text()

    assert "WHERE `field` = :options" in migration
    assert "['options' => 'options.name']" in migration
    assert "searchable" in migration and "tokenize" in migration and "ranking" in migration
    assert "ranking` = 250" in migration
    assert "INSERT" not in migration


def test_precision_migration_keeps_attribute_recall_below_product_identity() -> None:
    migration = (
        PLUGIN
        / "src/Migration/Migration1787488901RestoreSearchPrecision.php"
    ).read_text()

    assert "WHERE `field` IN (:properties, :options, :categories)" in migration
    assert "'properties' => 'properties.name'" in migration
    assert "'options' => 'options.name'" in migration
    assert "'categories' => 'categories.name'" in migration
    assert "THEN 30" in migration
    assert "THEN 25" in migration
    assert "THEN 20" in migration
    assert "searchable" not in migration
    assert "tokenize" not in migration
    assert "INSERT" not in migration


def test_p0_rollback_disables_broad_attribute_search_fields() -> None:
    migration = (
        PLUGIN
        / "src/Migration/Migration1787491000DisableBroadAttributeSearch.php"
    ).read_text()

    assert "SET `searchable` = 0" in migration
    assert "WHERE `field` IN (:properties, :options, :categories)" in migration
    assert "'properties' => 'properties.name'" in migration
    assert "'options' => 'options.name'" in migration
    assert "'categories' => 'categories.name'" in migration
    assert "DELETE" not in migration


def test_p0_bounded_search_enables_only_properties_and_specific_model_terms() -> None:
    migration = (
        PLUGIN
        / "src/Migration/Migration1787491500EnableBoundedPropertySearch.php"
    ).read_text()
    dictionary = json.loads(
        (PLUGIN / "src/Resources/search-synonyms/model.json").read_text()
    )
    subscriber = (
        PLUGIN / "src/Search/ProductPropertySynonymSubscriber.php"
    ).read_text()
    loader = (PLUGIN / "src/Search/AttributeSearchDictionaryLoader.php").read_text()

    assert "WHEN :properties THEN 1" in migration
    assert "ELSE 0" in migration
    assert "WHEN :properties THEN 300" in migration
    assert dictionary["field"] == "name"
    assert set(dictionary["synonyms"]) == {"de-DE", "en-GB", "fr-FR", "ru-RU"}
    assert ["swing", "свинг"] in dictionary["synonyms"]["ru-RU"]
    assert ["peer gynt", "per gynt", "пер гюнт"] in dictionary["synonyms"]["ru-RU"]
    assert "'model.json'" in loader
    assert "'name'" in loader
    assert "'name' => 'name'" in subscriber


def test_attribute_search_runtime_contract_is_collected_by_unit_tests() -> None:
    subprocess.run(
        ["php", str(ROOT / "tests/shopware/attribute_search_foundation_runtime.php")],
        check=True,
    )
