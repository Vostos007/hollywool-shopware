"""Needle sitemap URLs exist only for listings with visible products."""

from __future__ import annotations

import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).resolve().parent / "needle_size_sitemap_runtime.php"


def test_sitemap_skips_empty_needle_listing_and_keeps_nonempty_listing() -> None:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail(
                "CI prerequisite missing: native PHP is required for the sitemap harness"
            )
        pytest.skip("NOT RUN: native PHP is unavailable; CI must execute the sitemap harness")

    result = subprocess.run(
        [php, str(RUNTIME)], cwd=ROOT, capture_output=True, text=True, check=False
    )
    assert result.returncode == 0, result.stderr or result.stdout
    assert result.stdout.strip() == "ok"
