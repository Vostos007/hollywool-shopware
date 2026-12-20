"""Global cache dependencies exercised through the subscribed DAL event."""
import json
import re
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
INVALIDATOR = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/YarnSubstitutesCacheInvalidator.php"


@pytest.mark.parametrize("entity,payload,deleted,expected", [
    ("product", {"id": "b", "name": "Boucle"}, False, True),
    ("product_translation", {"productId": "b", "name": "Boucle"}, False, True),
    ("product_translation", {"customFields": {"hollywool_yarn_specs_yarn_weight": 3}}, False, True),
    ("product_translation", None, False, True),
    ("product_translation", "invalid", False, True),
    ("product_translation", {"customFields": None}, False, True),
    ("product_translation", {"customFields": []}, False, True),
    ("product_translation", {}, False, True),
    ("product_translation", {"description": "text"}, True, True),
    ("product_translation", {"description": "text"}, False, False),
    ("product", {"id": "b", "stock": 10}, False, False),
    # DAL write results do not give the previous active value: fail closed even
    # for a caller's unchanged-active stock write, without adding a DB lookup.
    ("product", {"id": "b", "active": True, "stock": 10}, False, True),
    ("product", {"id": "b", "active": False, "stock": 10}, False, True),
])
def test_cache_dependency_event(entity, payload, deleted, expected):
    result = subprocess.run(["php", str(ROOT / "tests/shopware/yarn_subs_invalidator_probe.php"),
                             str(INVALIDATOR), json.dumps({"entity": entity, "payload": payload,
                                                              "deleted": deleted, "global": expected})],
                            capture_output=True, text=True)
    assert result.returncode == 0, result.stdout + result.stderr


def test_cache_matcher_read_dependencies():
    plugin = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront"
    matcher = (plugin / "YarnSubstitute/YarnSubstituteMatcher.php").read_text()
    subscriber = (plugin / "Subscriber/YarnSubstitutesSubscriber.php").read_text()
    getters = set(re.findall(r"\$(?:source|candidate|product|entity)->get([A-Z]\w*)\(", matcher + subscriber))
    # Identity and translated wrappers are not mutable facts. Their contents are.
    getters -= {"Id", "Translated", "CustomFields"}
    fields = {g[0].lower() + g[1:] for g in getters}
    fields |= {"name", "active", "categoryTree", "properties"}
    for field in sorted(fields):
        test_cache_dependency_event("product", {"id": "b", field: "changed"}, False, True)
    keys = set(re.findall(r"hollywool_yarn_specs_[a-z_]+", matcher + subscriber))
    assert keys
    for key in sorted(keys):
        for entity in ("product", "product_translation"):
            test_cache_dependency_event(entity, {"id": "b", "customFields": {key: None}}, False, True)
