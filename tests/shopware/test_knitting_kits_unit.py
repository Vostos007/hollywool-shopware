"""Ticket 35: PHP self-tests for kit quantity math and recalculation guard."""

from __future__ import annotations

import os
import re
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolKnittingKits"
AGG = PLUGIN / "tests/Unit/Kit/VariantQuantityAggregatorSelfTest.php"
GUARD = PLUGIN / "tests/Unit/Kit/KitRecalculationGuardSelfTest.php"
PREFLIGHT = PLUGIN / "tests/Unit/Import/PatternImportPreflightSelfTest.php"
CONSTRUCTOR = PLUGIN / "tests/Unit/Kit/KitConstructorSelfTest.php"
REVIEW_FIXES = PLUGIN / "tests/Unit/Kit/KitReviewFixesSelfTest.php"
REVIEW_ROUND2 = PLUGIN / "tests/Unit/Kit/KitReviewRound2SelfTest.php"
SHELF_FACTS = PLUGIN / "tests/Unit/Kit/KitShelfFactsSelfTest.php"
PRESENTATION = PLUGIN / "tests/Unit/Kit/KitPresentationSelfTest.php"
SCHEMATICS = PLUGIN / "tests/Unit/Kit/SchematicLibrarySelfTest.php"
CATALOG_BATCH = PLUGIN / "tests/Unit/Kit/KitCatalogReaderBatchSelfTest.php"
HELD_TOGETHER = PLUGIN / "tests/Unit/Kit/KitHeldTogetherSelfTest.php"
LIST_STOCK = PLUGIN / "tests/Unit/Kit/KitListStockSelfTest.php"
SIZE_MEASURES = PLUGIN / "tests/Unit/Kit/KitSizeMeasuresSelfTest.php"
LIST_COMMAND = PLUGIN / "tests/Unit/Kit/ListCommandSelfTest.php"


@pytest.mark.parametrize(
    "script",
    [AGG, GUARD, PREFLIGHT, CONSTRUCTOR, REVIEW_FIXES, REVIEW_ROUND2, SHELF_FACTS, PRESENTATION, SCHEMATICS, CATALOG_BATCH, HELD_TOGETHER, LIST_STOCK, SIZE_MEASURES, LIST_COMMAND],
    ids=["aggregator", "guard", "preflight", "constructor", "review-fixes", "review-round2", "shelf-facts", "presentation", "schematics", "catalog-batch", "held-together", "list-stock", "size-measures", "list-command"],
)
def test_knitting_kits_php_self_tests(script: Path) -> None:
    if shutil.which("php") is None:
        if os.getenv("CI"):
            pytest.fail("PHP is required for HollywoolKnittingKits self-tests")
        pytest.skip("PHP is unavailable")
    assert script.is_file(), f"missing {script}"
    completed = subprocess.run(
        ["php", str(script)],
        cwd=ROOT,
        capture_output=True,
        text=True,
        timeout=60,
        check=False,
    )
    if completed.returncode == 77:
        pytest.skip(completed.stderr.strip() or "Shopware vendor autoload is unavailable")
    assert completed.returncode == 0, completed.stderr or completed.stdout


def test_storefront_visible_defaults_false() -> None:
    # Owner 07.12: kits ship in their own release, not with V109; closed by default.
    config = (PLUGIN / "src/Resources/config/config.xml").read_text(encoding="utf-8")
    visible = re.search(r"<name>storefrontVisible</name>.*?</input-field>", config, re.S)
    assert visible and "<defaultValue>false</defaultValue>" in visible.group(0)
