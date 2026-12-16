import pytest
from scripts.autonomy_wave_scope import wave_scope


def test_legacy_and_normalization():
    scope, skipped = wave_scope(
        {
            "variants": [
                {"product_id": " ABC ", "translation_snapshot": {"x": 1}},
                {"product_id": "DEF"},
            ]
        }
    )
    assert scope == {"abc": {"x": 1}, "def": {}}
    assert skipped == []


@pytest.mark.parametrize("value", [False, None, 0, "True"])
def test_only_exact_true(value):
    scope, _ = wave_scope(
        {
            "variants": [
                {"product_id": "a", "wave_created": value},
                {"product_id": "b", "wave_created": True},
            ]
        }
    )
    assert set(scope) == {"b"}


def test_skipped_primary_and_conflicting_variant():
    card = {
        "variant_product_id": " A ",
        "variant_wave_created": False,
        "variants": [
            {"product_id": "a", "wave_created": True},
            {"product_id": "b", "wave_created": True},
            {"product_id": "B", "wave_created": False},
        ],
    }
    scope, skipped = wave_scope(card)
    assert scope == {}
    assert skipped == [("primary", "a"), ("variant", "b")]
    scope, skipped = wave_scope(
        {"variant_product_id": "A", "variants": [{"product_id": "b", "wave_created": True}]}
    )
    assert scope == {"b": {}}
    assert skipped == [("primary", "a")]
