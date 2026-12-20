"""Regression for full-catalog DAL association amplification, without Shopware or SQL."""
import json
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


def run_loading(fixture):
    result = subprocess.run(
        [
            "php",
            str(Path(__file__).with_name("yarn_substitute_loading_runtime.php")),
            str(ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php"),
            str(fixture),
            "--check",
        ],
        capture_output=True,
        text=True,
        check=False,
    )
    assert result.returncode == 0, result.stderr
    output = json.loads(result.stdout)
    assert not output["errors"]
    return output


def test_yarn_substitute_loading_is_bounded():
    output = run_loading(ROOT / "tests/fixtures/yarn_substitutes/yarn_specs_live_20261109.json")
    assert output["total"] == 630
    assert any(row["combined"] for row in output["results"].values())


def test_yarn_substitute_loading_pages_both_tiers_before_hydration(tmp_path):
    rows = [
        {
            "productNumber": f"Y{index:04}",
            "name": "Yarn",
            "stock": 1,
            "properties": {},
            "specs": {
                "composition": "75% Wool, 25% Nylon" if index % 2 else "80% Wool, 20% Nylon",
                "yardage_meters": 100,
                "ball_weight_grams": 50,
            },
        }
        for index in range(430)
    ]
    fixture = tmp_path / "yarns.json"
    fixture.write_text(json.dumps(rows))
    output = run_loading(fixture)
    first = output["results"]["Y0000"]
    assert len(first["tiers"]["exact"]) == 6
    assert len(first["tiers"]["close"]) == 6
    assert [row[0] for row in first["combined"]] == [f"Y{index:04}" for index in range(2, 14, 2)]
    assert output["media_entities"] == 430 * (12 + 6)
