"""Check plugin autoload before direct-require PHP harnesses can mask mistakes."""

from __future__ import annotations

import json
import re
import unittest
from pathlib import Path
from xml.etree import ElementTree

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolExport"


class ExportPluginAutoloadContractTest(unittest.TestCase):
    def test_declared_classes_and_di_service_resolve_through_plugin_psr4(self) -> None:
        composer = json.loads((PLUGIN / "composer.json").read_text(encoding="utf-8"))
        mappings = composer["autoload"]["psr-4"]
        declared_classes: set[str] = set()

        for path in sorted((PLUGIN / "src").rglob("*.php")):
            source = path.read_text(encoding="utf-8")
            namespace = re.search(r"^namespace\s+([^;]+);", source, re.MULTILINE)
            declaration = re.search(r"^(?:final\s+|abstract\s+)?class\s+(\w+)", source, re.MULTILINE)
            self.assertIsNotNone(namespace, str(path))
            self.assertIsNotNone(declaration, str(path))
            assert namespace is not None and declaration is not None
            fqcn = namespace.group(1) + "\\" + declaration.group(1)
            declared_classes.add(fqcn)
            candidates = []
            for prefix, roots in mappings.items():
                if fqcn.startswith(prefix):
                    relative = fqcn[len(prefix) :].replace("\\", "/") + ".php"
                    for root in [roots] if isinstance(roots, str) else roots:
                        candidates.append((PLUGIN / root / relative).resolve())
            self.assertIn(path.resolve(), candidates, f"{fqcn}: no matching PSR-4 path")

        self.assertIn(composer["extra"]["shopware-plugin-class"], declared_classes)
        xml = ElementTree.parse(PLUGIN / "src/Resources/config/services.xml")
        decorators = [service for service in xml.iter() if service.get("decorates")]
        self.assertEqual(len(decorators), 1)
        service = decorators[0]
        service_id = service.attrib["id"]
        self.assertIn(service.get("class", service_id), declared_classes)
        arguments = [arg for arg in service if arg.tag.rsplit("}", 1)[-1] == "argument"]
        self.assertEqual(arguments[0].get("id"), service_id + ".inner")


if __name__ == "__main__":
    unittest.main()
