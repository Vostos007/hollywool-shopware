"""sf-01 seed: the parent's main variant goes through variantListingConfig.

Shopware 6.7.12.1 ProductDefinition has no top-level `mainVariantId`; the value
lives in `variantListingConfig.mainVariantId` (VariantListingUpdater reads it
there). A top-level key is not stored, and the fixture parent then had no main
variant. Static check of the seed source; the stand itself is not started here.
"""
from __future__ import annotations

import re
from pathlib import Path

SEED = (Path(__file__).resolve().parents[2]
        / "shopware/local-fixture/app/src/Command/Sf01SeedFixturesCommand.php")


def parent_block() -> str:
    text = SEED.read_text(encoding="utf-8")
    start = text.index("'id' => self::PARENT_ID,")
    return text[start:text.index("'configuratorSettings'", start)]


def test_main_variant_is_inside_variant_listing_config():
    block = parent_block()
    assert re.search(
        r"'variantListingConfig'\s*=>\s*\[[^\]]*'mainVariantId'\s*=>\s*self::VARIANT_RED", block
    ), block
    assert re.search(r"'displayParent'\s*=>\s*true", block)


def test_no_top_level_main_variant_id():
    code = [line.split("//", 1)[0] for line in parent_block().splitlines()]
    top_level = [line for line in code
                 if line.strip().startswith("'mainVariantId'")]
    assert top_level == []
