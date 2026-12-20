"""Needle-size controller renders UTF-8 headings and correct index policy."""

from __future__ import annotations

import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).resolve().parent / "needle_size_controller_runtime.php"


def test_needle_size_controller_titles_utf8_and_noindexes_empty_listing() -> None:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail(
                "CI prerequisite missing: native PHP is required for the controller harness"
            )
        pytest.skip("NOT RUN: native PHP is unavailable; CI must execute the controller harness")

    result = subprocess.run(
        [php, str(RUNTIME)], cwd=ROOT, capture_output=True, text=True, check=False
    )
    assert result.returncode == 0, result.stderr or result.stdout
    assert result.stdout.strip() == "ok"
