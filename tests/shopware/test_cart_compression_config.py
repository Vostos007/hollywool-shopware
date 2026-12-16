"""Source-only config contract. Requires pytest and PyYAML; never accesses customer data."""

from pathlib import Path

import pytest
import yaml

ROOT = Path(__file__).resolve().parents[2]
CONFIG = ROOT / "shopware/root/config/packages/prod/hollywool_cart.yaml"


class UniqueKeyLoader(yaml.SafeLoader):
    """Reject duplicate keys rather than silently testing only the last value."""


def unique_mapping(loader, node, deep=False):
    mapping = {}
    for key_node, value_node in node.value:
        key = loader.construct_object(key_node, deep=deep)
        if key in mapping:
            raise ValueError(f"Duplicate YAML key: {key}")
        mapping[key] = loader.construct_object(value_node, deep=deep)
    return mapping


UniqueKeyLoader.add_constructor(
    yaml.resolver.BaseResolver.DEFAULT_MAPPING_TAG, unique_mapping
)


def test_native_cart_configuration_has_only_reviewed_settings():
    config = yaml.load(CONFIG.read_text(encoding="utf-8"), Loader=UniqueKeyLoader)
    assert config == {
        "shopware": {"cart": {"compress": True, "compression_method": "gzip"}}
    }
    assert config["shopware"]["cart"]["compress"] is True


def test_source_contract_loader_rejects_duplicate_keys():
    with pytest.raises(ValueError, match="Duplicate YAML key"):
        yaml.load(
            "shopware:\n  cart:\n    compress: false\n    compress: true\n",
            Loader=UniqueKeyLoader,
        )


def test_no_service_override_in_compression_configuration():
    # Exact mapping above forbids service definitions, storage changes, and new size guards.
    text = CONFIG.read_text(encoding="utf-8")
    assert "!" not in text, "No YAML tags or custom DI imports are needed"
    assert "%env(" not in text, (
        "Use explicit native bool/method settings, not unverified env wiring"
    )
