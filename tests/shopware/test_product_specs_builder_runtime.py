"""ProductSpecsBuilder PHP runtime gate (DIAG-hanabi: fabric salesUnit slot).

The behaviour under test lives in the PHP builder
(tests/shopware/test_product_specs_builder.php, assertSameValue style);
this wrapper runs it in the pytest gate so the src plugin file and the
PHP expectations cannot drift apart.
"""

from __future__ import annotations

import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = ROOT / "tests/shopware/test_product_specs_builder.php"


def test_product_specs_builder_runtime() -> None:
    subprocess.run(["php", str(RUNTIME)], check=True)


def test_fabric_sales_unit_needs_no_ball_weight_label() -> None:
    """Guard the src file itself when php is unavailable in a sandbox: the
    neutral-slot branch must exist and only trigger without yarn buckets."""
    source = (ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Specs/ProductSpecsBuilder.php").read_text()
    assert "salesUnitNeutral" in source
    assert "Ball weight" in source  # yarn label stays
    # the neutral rename must be gated on the yarn buckets being absent
    idx_gate = source.index("$isYarn = isset($buckets['yarnWeight'])")
    idx_use = source.index("$buckets['salesUnit']['slot'] = 'salesUnitNeutral'")
    assert 0 < idx_gate < idx_use
