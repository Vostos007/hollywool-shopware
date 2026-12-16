from __future__ import annotations

import importlib.util
import json
from pathlib import Path


SCRIPT = Path(__file__).parents[2] / "scripts/regen_catalog_independent_verify.py"
SPEC = importlib.util.spec_from_file_location("independent_verify", SCRIPT)
assert SPEC and SPEC.loader
verify = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(verify)


def claim(kind: str = "count", **changes: object) -> dict[str, object]:
    result: dict[str, object] = {
        "kind": kind,
        "assertion": "The kit contains 3 skeins of 50 g yarn.",
        "fact": {"field": "contents", "value": "3"},
        "sku": "SKU-3",
        "source_fragment": "Contents: 3 skeins of 50 g yarn.",
    }
    result.update(changes)
    return result


def card(*claims: dict[str, object]) -> list[dict[str, object]]:
    return [{"sku": "SKU-3", "claims": list(claims)}]


def run(tmp_path: Path, *claims: dict[str, object]) -> int:
    cards = tmp_path / "cards.jsonl"
    cards.write_text("\n".join(json.dumps(row) for row in card(*claims)), encoding="utf-8")
    return verify.main(["--locale", "en-GB", "--cards", str(cards), "--sample-rate", "0"])


def test_high_risk_claim_is_checked_even_with_zero_sample() -> None:
    assert verify.verify_cards(card(claim()), sample_rate=0) == 1


def test_seeded_classifier_error_fails_independently(tmp_path: Path) -> None:
    wrong_kind = claim("publication", fact={"field": "format", "value": "hardcover"})
    assert run(tmp_path, wrong_kind) == 1


def test_untraced_decimal_and_unit_fails(tmp_path: Path) -> None:
    untraced = claim(assertion="The kit contains 3 skeins of 3.5 mm yarn.")
    assert run(tmp_path, untraced) == 1


def test_wrong_count_fails(tmp_path: Path) -> None:
    wrong_count = claim(assertion="The kit contains 4 skeins of 50 g yarn.")
    assert run(tmp_path, wrong_count) == 1


def test_irrelevant_source_fragment_fails(tmp_path: Path) -> None:
    irrelevant = claim(source_fragment="Material: 50 g wool.")
    assert run(tmp_path, irrelevant) == 1


def test_manifest_accepts_cards_list(tmp_path: Path) -> None:
    manifest = tmp_path / "manifest.json"
    manifest.write_text('{"cards": [{"sku": "SKU-3", "claims": []}]}', encoding="utf-8")
    assert verify.main(["--locale", "en-GB", "--manifest", str(manifest)]) == 0
