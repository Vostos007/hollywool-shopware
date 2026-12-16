"""HollywoolExport plugin: PSR-4 namespace contract is `Hollywool\\Export\\`.

Composer autoload is the contract: the PSR-4 prefix in composer.json IS the
plugin namespace, and the Shopware plugin class (extra.shopware-plugin-class)
is the plugin identity on installs. Commit 847fd52a8 renamed them to
`HollywoolExport\\`, which would register a different plugin on live; the
corrective order (task_3a75ec02be78) pins the canon `Hollywool\\Export\\`
across composer.json, the base plugin, the handler and services.xml.

The prefix is PINNED here (not derived from composer.json): the test must go
red whenever any layer drifts away from the canonical autoload contract.
"""

import json
import os
import re
from pathlib import Path

ROOT = Path(
    os.environ.get("HW_EXPORT_PLUGIN_ROOT")
    or Path(__file__).resolve().parents[2] / "shopware/custom/plugins/HollywoolExport"
)

CANONICAL_PREFIX = "Hollywool\\Export"
CANONICAL_PSR4 = {"Hollywool\\Export\\": "src/"}
CANONICAL_PLUGIN_CLASS = "Hollywool\\Export\\HollywoolExport"


def _psr4():
    data = json.loads((ROOT / "composer.json").read_text())
    (prefix, src), = data["autoload"]["psr-4"].items()
    return prefix.rstrip("\\"), src, data["extra"]["shopware-plugin-class"]


def test_composer_psr4_is_canonical():
    data = json.loads((ROOT / "composer.json").read_text())
    assert data["autoload"]["psr-4"] == CANONICAL_PSR4, data["autoload"]["psr-4"]
    assert data["extra"]["shopware-plugin-class"] == CANONICAL_PLUGIN_CLASS, data["extra"]["shopware-plugin-class"]


def test_namespaces_match_composer_psr4():
    prefix, src, plugin_class = _psr4()
    assert prefix == CANONICAL_PREFIX, f"PSR-4 prefix {prefix!r} != canon {CANONICAL_PREFIX!r}"
    assert plugin_class == f"{prefix}\\HollywoolExport"
    php = sorted((ROOT / src).rglob("*.php"))
    assert php
    for f in php:
        rel = f.parent.relative_to(ROOT / src).parts
        want = "\\".join((prefix, *rel))
        m = re.search(r"^namespace\s+([^;]+);", f.read_text(), re.M)
        assert m and m.group(1) == want, f"{f.name}: {m and m.group(1)} != {want}"


def test_services_xml_classes_are_in_namespace():
    prefix, src, _ = _psr4()
    assert prefix == CANONICAL_PREFIX, f"PSR-4 prefix {prefix!r} != canon {CANONICAL_PREFIX!r}"
    xml = (ROOT / src / "Resources/config/services.xml").read_text()
    ours = set(re.findall(r'"(Hollywool[\w\\]*?)(?:\.inner)?"', xml))
    assert ours
    for cls in ours:
        assert cls.startswith(prefix + "\\"), cls
        path = ROOT / src / (cls[len(prefix) + 1:].replace("\\", "/") + ".php")
        assert path.is_file(), f"{cls} -> {path} missing"
