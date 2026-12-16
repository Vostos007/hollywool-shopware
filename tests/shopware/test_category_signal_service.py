import json
import subprocess
from pathlib import Path

import pytest

CONTRACT = Path(__file__).with_name("category_signal_service_contract.php")


@pytest.mark.parametrize(
    ("scenario", "visible", "source", "headline", "body"),
    [
        ("within", True, "manual", "Special offer", ""),
        ("before", False, "manual", "", ""),
        ("after", False, "manual", "", ""),
        ("empty", False, "manual", "", ""),
        ("invalid-date", False, "manual", "", ""),
        ("seo", True, "seo_fallback", "Yarn", "Soft yarn"),
        ("auto", True, "seo_fallback", "Yarn", "Soft yarn"),
    ],
)
def test_category_signal_behavior(scenario, visible, source, headline, body):
    result = subprocess.run(
        ["php", str(CONTRACT), scenario], capture_output=True, text=True, check=True, timeout=30
    )
    assert json.loads(result.stdout) == {
        "visible": visible,
        "source": source,
        "headline": headline,
        "body": body,
    }
