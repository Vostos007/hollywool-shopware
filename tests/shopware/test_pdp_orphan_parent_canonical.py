"""The PDP canonical falls back to self when the variant's parent is dead.

Backlog a3ea2ce7: 39 live variant pages printed
<link rel="canonical" href="/detail/<parent-uuid>"> because the PDP meta
template canonicalizes every variant onto page.product.parentId while the
parent row was retired (active = 0) and had no seo_url — the printed target
was a raw 404 and the pages dropped out of the index. The audit's
canonicalProductId hypothesis was disproven: the field is NULL on every
sampled case; the real lever is the parent row liveness.
"""

from __future__ import annotations

import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).resolve().parent / "pdp_orphan_canonical_runtime.php"


def test_parent_liveness_subscriber_uses_live_version_and_binary_ids() -> None:
    source = (
        ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ParentLivenessSubscriber.php"
    ).read_text(encoding="utf-8")
    assert "Shopware\\Storefront\\Page\\Product\\ProductPageLoadedEvent" in source
    assert "Defaults::LIVE_VERSION" in source
    assert "ParameterType::BINARY" in source
    assert "ArrayEntity" in source
    assert "setParent(" not in source

    layout = (
        ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/layout/meta.html.twig"
    ).read_text(encoding="utf-8")
    assert "hwHreflangTargetLiveness" in layout
    assert "hwHreflangCanonicalProductId = page.product.id" in layout


def test_pdp_canonical_avoids_dead_parent_but_keeps_live_families() -> None:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail("CI prerequisite missing: native PHP is required for the canonical harness")
        pytest.skip("NOT RUN: native PHP is unavailable; CI must execute the canonical harness")

    result = subprocess.run([php, str(RUNTIME)], cwd=ROOT, capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr or result.stdout
    assert result.stdout.strip() == "ok"
