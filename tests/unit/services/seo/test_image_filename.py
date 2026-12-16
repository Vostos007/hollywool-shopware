"""Unit tests for build_image_filename."""

import pytest
from src.services.seo.image_filename import build_image_filename


class TestNormalCases:
    def test_rowan_kidsilk_haze(self):
        result = build_image_filename("Rowan", "Kidsilk Haze", "Canopy", "844")
        assert result == "rowan-kidsilk-haze-canopy-844-hank.jpg"

    def test_custom_angle(self):
        result = build_image_filename("Rowan", "Kidsilk Haze", "Canopy", "844", angle="swatch")
        assert result == "rowan-kidsilk-haze-canopy-844-swatch.jpg"

    def test_custom_extension(self):
        result = build_image_filename("Rowan", "Kidsilk Haze", "Canopy", "844", extension="webp")
        assert result == "rowan-kidsilk-haze-canopy-844-hank.webp"

    def test_extension_without_dot(self):
        result = build_image_filename("Rowan", "Kidsilk Haze", "Canopy", "844", extension="jpg")
        assert result.endswith(".jpg")

    def test_lowercase_output(self):
        result = build_image_filename("ROWAN", "KIDSILK HAZE", "CANOPY", "844")
        assert result == result.lower()


class TestUmlautAndAccent:
    def test_schoppel_wolle(self):
        result = build_image_filename("Schoppel Wolle", "Zauberball", "Nacht", "1501")
        assert result.startswith("schoppel-wolle-")
        assert "zauberball" in result

    def test_french_brand_accent(self):
        result = build_image_filename(
            "Bergère de France", "Coton Classique", "Écru", "100", "swatch"
        )
        assert result.startswith("bergere-de-france-")
        assert "ecru" in result

    def test_umlaut_in_line(self):
        result = build_image_filename("Brand", "Wüste", "Sand", "42")
        assert "wueste" in result

    def test_sharp_s(self):
        result = build_image_filename("Brand", "Straße", "Grau", "10")
        assert "strasse" in result


class TestFallbackWithoutColorName:
    def test_none_color_name(self):
        result = build_image_filename("Drops", "Merino Extra Fine", None, "01")
        assert result == "drops-merino-extra-fine-01-hank.jpg"

    def test_empty_string_color_name(self):
        result = build_image_filename("Drops", "Merino Extra Fine", "", "01")
        assert result == "drops-merino-extra-fine-01-hank.jpg"

    def test_whitespace_color_name(self):
        result = build_image_filename("Drops", "Merino Extra Fine", "   ", "01")
        assert result == "drops-merino-extra-fine-01-hank.jpg"


class TestMaxLengthEnforcement:
    def test_output_within_60_chars(self):
        result = build_image_filename(
            "Schoppel Wolle",
            "Zauberball Crazy Jubilee Edition Extra Long Name",
            "Midnight Blue",
            "9999",
        )
        stem = result.rsplit(".", 1)[0]
        assert len(stem) <= 60

    def test_very_long_brand_and_line(self):
        result = build_image_filename(
            "A" * 30,
            "B" * 30,
            "C" * 20,
            "999",
        )
        stem = result.rsplit(".", 1)[0]
        assert len(stem) <= 60

    def test_short_names_not_truncated(self):
        result = build_image_filename("Drops", "Lima", "Navy", "08")
        stem = result.rsplit(".", 1)[0]
        assert stem == "drops-lima-navy-08-hank"


class TestInvalidChars:
    def test_quotes_in_brand(self):
        result = build_image_filename('Brand "Special"', "Line", "Color", "01")
        assert '"' not in result

    def test_slash_in_color(self):
        result = build_image_filename("Brand", "Line", "Red/Blue", "01")
        assert "/" not in result

    def test_emoji_stripped(self):
        result = build_image_filename("Brand \U0001f9f6", "Line", "Color", "01")
        assert "\U0001f9f6" not in result


class TestValidation:
    def test_empty_brand_raises(self):
        with pytest.raises(ValueError, match="brand"):
            build_image_filename("", "Line", "Color", "01")

    def test_whitespace_brand_raises(self):
        with pytest.raises(ValueError, match="brand"):
            build_image_filename("   ", "Line", "Color", "01")

    def test_empty_line_raises(self):
        with pytest.raises(ValueError, match="line"):
            build_image_filename("Brand", "", "Color", "01")

    def test_empty_color_code_raises(self):
        with pytest.raises(ValueError, match="color_code"):
            build_image_filename("Brand", "Line", "Color", "")
