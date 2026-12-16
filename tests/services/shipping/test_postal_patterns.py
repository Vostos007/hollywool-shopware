from __future__ import annotations

import re

from src.services.shipping.postal_patterns import (
    ACCEPTED_PATTERNS,
    ENFORCED_COUNTRIES,
    POSTAL_PATTERNS,
    normalize_postcode,
    postal_pattern_matches,
)


def test_german_index_fits_germany() -> None:
    assert postal_pattern_matches("DE", "10115") is True
    assert postal_pattern_matches("de", "10115") is True


def test_german_index_does_not_fit_latvia() -> None:
    assert postal_pattern_matches("LV", "10115") is False


def test_latvian_index_without_hyphen_is_normalized_not_rejected() -> None:
    # Owner decision 2026-09-16 (second pass): a plain Latvian index is repaired
    # ("LV2160" -> "LV-2160"), not refused. Only a value the normalization
    # cannot repair (a German 5-digit index under LV) stays a mismatch.
    assert postal_pattern_matches("LV", "LV-1010") is True
    assert postal_pattern_matches("LV", "LV2160") is True
    assert postal_pattern_matches("LV", "lv1069") is True
    assert postal_pattern_matches("LV", "10115") is False


def test_german_index_does_not_fit_the_united_kingdom() -> None:
    assert postal_pattern_matches("GB", "10115") is False
    assert postal_pattern_matches("GB", "SW1A 1AA") is True


def test_unknown_country_and_empty_value_are_not_rejected() -> None:
    assert postal_pattern_matches("XX", "anything") is True
    assert postal_pattern_matches("", "10115") is True
    assert postal_pattern_matches("DE", "") is True


def test_germany_and_france_share_a_five_digit_shape() -> None:
    """The documented limit: a postcode check alone cannot tell DE from FR."""
    assert postal_pattern_matches("DE", "29120") is True
    assert postal_pattern_matches("FR", "29120") is True


def test_every_enforced_country_has_a_pattern() -> None:
    assert set(ENFORCED_COUNTRIES) == set(POSTAL_PATTERNS)
    assert {"DE", "FR", "LV", "GB"}.issubset(POSTAL_PATTERNS)


def test_normalize_postcode_brings_human_notation_to_the_canon() -> None:
    cases = {
        ("LV", "lv1069"): "LV-1069",
        ("LV", "LV-1069"): "LV-1069",
        ("LV", "lv 1069"): "LV-1069",
        ("LV", "LV- 1069"): "LV-1069",
        ("LV", "LV--1069"): "LV-1069",
        ("LT", "lt10101"): "LT-10101",
        ("NL", "1234ab"): "1234 AB",
        ("PL", "12345"): "12-345",
        ("PT", "1234567"): "1234-567",
        ("GB", "sw1a1aa"): "SW1A 1AA",
        ("CZ", "12345"): "123 45",
        ("DE", " 10115 "): "10115",
        ("XX", "abc"): "abc",
    }
    for (country, raw), expected in cases.items():
        assert normalize_postcode(country, raw) == expected, (country, raw)


def test_normalized_value_is_what_the_matcher_compares() -> None:
    assert postal_pattern_matches("LV", "lv 1069") is True
    assert postal_pattern_matches("GB", "10115") is False


def test_accepted_patterns_are_tolerant_versions_of_the_canon() -> None:
    assert set(ACCEPTED_PATTERNS).issubset(POSTAL_PATTERNS)
    assert re.fullmatch(ACCEPTED_PATTERNS["LV"], "lv1069") is not None
    assert re.fullmatch(ACCEPTED_PATTERNS["LV"], "LV-1069") is not None
    assert re.fullmatch(ACCEPTED_PATTERNS["LV"], "10115") is None
    assert re.fullmatch(ACCEPTED_PATTERNS["NL"], "1234ab") is not None
    # GB's official pattern is longer than Shopware's 255-char field, so it is
    # not written as an accepted pattern; the strict GB canon still rejects it.
    assert "GB" not in ACCEPTED_PATTERNS
    assert postal_pattern_matches("GB", "sw1a1aa") is True
    assert postal_pattern_matches("GB", "10115") is False
