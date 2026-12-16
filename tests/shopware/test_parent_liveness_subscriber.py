"""Parent liveness is metadata, never a synthetic partial parent entity."""

from __future__ import annotations

import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).resolve().parent / "parent_liveness_subscriber_runtime.php"


def test_parent_liveness_keeps_native_parent_and_exposes_extension() -> None:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail(
                "CI prerequisite missing: native PHP is required for the liveness harness"
            )
        pytest.skip("NOT RUN: native PHP is unavailable; CI must execute the liveness harness")

    result = subprocess.run(
        [php, str(RUNTIME)], cwd=ROOT, capture_output=True, text=True, check=False
    )
    assert result.returncode == 0, result.stderr or result.stdout
    assert result.stdout.strip() == "ok"
