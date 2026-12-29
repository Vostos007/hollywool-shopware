"""Guide robots and sitemap must use the same real matcher search budget."""

import json
import re
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
STOREFRONT = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront"


@pytest.mark.parametrize("extra_gauge, expected", [(20, True), (24, False)])
def test_sitemap_and_page_agree_after_primary_candidate_is_rejected(extra_gauge, expected):
    calls = []
    for path, method in [
        (STOREFRONT / "Controller/YarnSubstituteController.php", "findSubstituteTiers"),
        (STOREFRONT / "Subscriber/SitemapGuideUrlsSubscriber.php", "hasSubstitutes"),
    ]:
        code = path.read_text()
        call = re.search(rf"\$this->matcher->{method}\(([^)]+)\)", code)
        assert call is not None
        # Execute the actual call arguments, not a duplicated test-side limit.
        calls.append(re.sub(r"\$(source|yarn)\b", "$source", call[1]))
    result = subprocess.run(
        ["php", str(Path(__file__).with_name("yarn_guide_b4_runtime.php")),
         str(extra_gauge), *calls],
        capture_output=True, text=True, check=False, timeout=60,
    )
    assert result.returncode == 0, result.stderr
    actual = json.loads(result.stdout)
    # Strict gauge overlap now rejects 20 vs 22 in scoring as well as classification.
    assert actual["preliminary_pass"] is False
    assert actual["final_rejected"] is True
    assert actual["page"] is expected
    assert actual["sitemap"] == actual["page"]
