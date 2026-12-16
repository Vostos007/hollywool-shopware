"""Unit tests for the private slugify helper."""

import pytest
from src.services.seo._slugify import slugify


class TestBasicSlugify:
    def test_lowercase(self):
        assert slugify("Hello World") == "hello-world"

    def test_spaces_to_hyphens(self):
        assert slugify("kidsilk haze") == "kidsilk-haze"

    def test_multiple_spaces_collapsed(self):
        assert slugify("Merino  Extra  Fine") == "merino-extra-fine"

    def test_already_clean(self):
        assert slugify("rowan") == "rowan"


class TestUmlauts:
    def test_ae(self):
        assert slugify("ä") == "ae"

    def test_oe(self):
        assert slugify("ö") == "oe"

    def test_ue(self):
        assert slugify("ü") == "ue"

    def test_sharp_s(self):
        assert slugify("ß") == "ss"

    def test_uppercase_umlaut_ae(self):
        assert slugify("Ä") == "ae"

    def test_uppercase_umlaut_oe(self):
        assert slugify("Ö") == "oe"

    def test_uppercase_umlaut_ue(self):
        assert slugify("Ü") == "ue"

    def test_schoppel_wolle(self):
        result = slugify("Schoppel Wolle")
        assert result == "schoppel-wolle"

    def test_strasse(self):
        assert slugify("Straße") == "strasse"

    def test_word_with_umlaut(self):
        # "Wölle" -> "woelle" (ö -> oe, rest lowercase)
        assert slugify("Wölle") == "woelle"


class TestAccents:
    def test_french_e_accent(self):
        assert slugify("é") == "e"

    def test_french_brand(self):
        result = slugify("Bergère de France")
        assert result == "bergere-de-france"

    def test_cedilla(self):
        assert slugify("ç") == "c"

    def test_a_grave(self):
        assert slugify("à") == "a"

    def test_ecru(self):
        assert slugify("Écru") == "ecru"


class TestSpecialChars:
    def test_quotes_stripped(self):
        result = slugify('yarn "special"')
        assert '"' not in result
        assert result == "yarn-special"

    def test_slash_stripped(self):
        result = slugify("50/50 blend")
        assert "/" not in result
        assert result == "50-50-blend"

    def test_emoji_stripped(self):
        result = slugify("yarn \U0001f9f6")
        assert result == "yarn"

    def test_ampersand_stripped(self):
        result = slugify("wool & silk")
        assert result == "wool-silk"

    def test_parentheses_stripped(self):
        result = slugify("Merino (fine)")
        assert result == "merino-fine"


class TestMaxLength:
    def test_no_truncation_when_short(self):
        result = slugify("rowan", max_length=20)
        assert result == "rowan"
        assert len(result) <= 20

    def test_truncation_at_word_boundary(self):
        result = slugify("Merino Extra Fine Wool", max_length=15)
        assert len(result) <= 15
        assert not result.endswith("-")

    def test_truncation_hard_cut_when_no_boundary(self):
        # Single long word - no hyphen boundary, hard cut applied.
        result = slugify("averylongwordwithoutspaces", max_length=10)
        assert len(result) <= 10

    def test_exact_length(self):
        result = slugify("rowan-haze", max_length=10)
        assert len(result) <= 10


class TestEdgeCases:
    def test_empty_string_raises(self):
        with pytest.raises(ValueError):
            slugify("")

    def test_whitespace_only_raises(self):
        with pytest.raises(ValueError):
            slugify("   ")

    def test_only_special_chars_raises(self):
        with pytest.raises(ValueError):
            slugify("!!!---???")

    def test_leading_trailing_hyphens_stripped(self):
        result = slugify("-hello-")
        assert not result.startswith("-")
        assert not result.endswith("-")

    def test_multiple_hyphens_collapsed(self):
        result = slugify("a--b---c")
        assert result == "a-b-c"
