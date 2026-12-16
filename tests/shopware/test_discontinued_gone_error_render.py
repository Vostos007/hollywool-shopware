"""The retired-product 410 never reaches the error-render duplicate (72e1e9bc).

NotFoundSubscriber::renderErrorPage duplicates the failing request with the
'exception' attribute and handles it as MAIN_REQUEST; whatever that copy
answers is cached as the whole domain+language not-found bucket. When the
gone subscriber converted the duplicate to 410, ONE retired-product crawl
made every unknown path of the locale answer 410 until the pool TTL expired —
the /de/Impressum 410 of backlog 72e1e9bc was this bucket, not the page.
"""

from __future__ import annotations

import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).resolve().parent / "discontinued_gone_error_render_runtime.php"


def test_gone_subscriber_skips_error_render_but_keeps_per_path_conversion() -> None:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail("CI prerequisite missing: native PHP is required for the gone-subscriber harness")
        pytest.skip("NOT RUN: native PHP is unavailable; CI must execute the gone-subscriber harness")

    result = subprocess.run([php, str(RUNTIME)], cwd=ROOT, capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr or result.stdout
    assert result.stdout.strip() == "ok"
