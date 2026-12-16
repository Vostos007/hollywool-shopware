"""Unit tests for build_alt_text."""

import pytest
from src.services.seo.alt_text import build_alt_text

# ---------------------------------------------------------------------------
# Shared fixture values
# ---------------------------------------------------------------------------

_BASE = {
    "brand": "Rowan",
    "line": "Kidsilk Haze",
    "color_name": "Canopy",
    "color_code": "844",
    "material": "70% Kid Mohair 30% Silk",
    "weight_g": 25,
}


class TestHankLocales:
    def test_en_hank(self):
        result = build_alt_text(locale="en", **_BASE)
        assert result == "Rowan Kidsilk Haze yarn - Canopy (844) - 70% Kid Mohair 30% Silk 25g"

    def test_de_hank(self):
        result = build_alt_text(locale="de", **_BASE)
        assert result == "Rowan Kidsilk Haze Wolle - Canopy (844) - 70% Kid Mohair 30% Silk 25g"

    def test_fr_hank(self):
        result = build_alt_text(locale="fr", **_BASE)
        assert (
            result
            == "Rowan Kidsilk Haze fil a tricoter - Canopy (844) - 70% Kid Mohair 30% Silk 25g"
        )

    def test_de_hank_no_color_name(self):
        result = build_alt_text(
            locale="de",
            brand="Drops",
            line="Merino Extra Fine",
            color_name=None,
            color_code="01",
            material="100% Merino Wool",
            weight_g=50,
        )
        assert result == "Drops Merino Extra Fine Wolle - 01 - 100% Merino Wool 50g"


class TestSwatchAngle:
    def test_en_swatch(self):
        result = build_alt_text(locale="en", angle="swatch", **_BASE)
        assert result == "Rowan Kidsilk Haze color swatch - Canopy (844)"

    def test_de_swatch(self):
        result = build_alt_text(locale="de", angle="swatch", **_BASE)
        assert result == "Rowan Kidsilk Haze color swatch - Canopy (844)"

    def test_fr_swatch(self):
        result = build_alt_text(locale="fr", angle="swatch", **_BASE)
        assert result == "Rowan Kidsilk Haze color swatch - Canopy (844)"

    def test_swatch_no_color_name(self):
        result = build_alt_text(
            locale="en",
            angle="swatch",
            brand="Drops",
            line="Lima",
            color_name=None,
            color_code="08",
            material="100% Baby Alpaca",
            weight_g=50,
        )
        assert result == "Drops Lima color swatch - 08"


class TestLabelAngle:
    def test_label_with_needle_mm(self):
        result = build_alt_text(locale="en", angle="label", needle_mm=3.5, **_BASE)
        assert result == "Rowan Kidsilk Haze label - Canopy (844) - needle size 3.5mm"

    def test_label_with_integer_needle(self):
        result = build_alt_text(locale="en", angle="label", needle_mm=4.0, **_BASE)
        assert result == "Rowan Kidsilk Haze label - Canopy (844) - needle size 4mm"

    def test_label_without_needle_mm_raises(self):
        with pytest.raises(ValueError, match="needle_mm"):
            build_alt_text(locale="en", angle="label", **_BASE)

    def test_label_de(self):
        result = build_alt_text(locale="de", angle="label", needle_mm=5.0, **_BASE)
        assert "label" in result
        assert "needle size 5mm" in result


class TestDetailAngle:
    def test_en_detail(self):
        result = build_alt_text(locale="en", angle="detail", **_BASE)
        assert result == "Rowan Kidsilk Haze yarn detail - Canopy (844)"

    def test_fr_detail(self):
        result = build_alt_text(locale="fr", angle="detail", **_BASE)
        assert result == "Rowan Kidsilk Haze yarn detail - Canopy (844)"


class TestColorNameFallback:
    def test_none_color_name(self):
        result = build_alt_text(
            locale="en",
            brand="Brand",
            line="Line",
            color_name=None,
            color_code="99",
            material="Wool",
            weight_g=100,
        )
        assert "(99)" not in result
        assert "99" in result

    def test_empty_color_name(self):
        result = build_alt_text(
            locale="en",
            brand="Brand",
            line="Line",
            color_name="",
            color_code="99",
            material="Wool",
            weight_g=100,
        )
        assert "(" not in result
        assert "99" in result

    def test_whitespace_color_name(self):
        result = build_alt_text(
            locale="en",
            brand="Brand",
            line="Line",
            color_name="   ",
            color_code="99",
            material="Wool",
            weight_g=100,
        )
        assert "(" not in result


class TestMaxLengthEnforcement:
    def test_result_within_125_chars(self):
        result = build_alt_text(
            locale="en",
            brand="A very long brand name that goes on and on",
            line="An equally long line name with many extra words",
            color_name="Very Descriptive Color Name",
            color_code="9999",
            material="100% Extra Fine Merino Superwash Wool",
            weight_g=50,
        )
        assert len(result) <= 125

    def test_normal_result_not_truncated(self):
        result = build_alt_text(locale="en", **_BASE)
        # Normal result should be well under 125 chars and not end with dash/space.
        assert len(result) <= 125
        assert not result.endswith(" ")
        assert not result.endswith("-")


class TestSpecialCharsInColorName:
    def test_ampersand_in_color_name(self):
        result = build_alt_text(
            locale="en",
            brand="Brand",
            line="Line",
            color_name="Red & Blue",
            color_code="01",
            material="Wool",
            weight_g=50,
        )
        # Should not raise; special chars pass through in ALT text (not slugified).
        assert "Red & Blue" in result

    def test_slash_in_color_name(self):
        result = build_alt_text(
            locale="en",
            brand="Brand",
            line="Line",
            color_name="Cream/Ecru",
            color_code="01",
            material="Wool",
            weight_g=50,
        )
        assert "Cream/Ecru" in result


class TestValidation:
    def test_empty_brand_raises(self):
        with pytest.raises(ValueError, match="brand"):
            build_alt_text(
                locale="en",
                brand="",
                line="Line",
                color_name="Color",
                color_code="01",
                material="Wool",
                weight_g=50,
            )

    def test_empty_material_raises(self):
        with pytest.raises(ValueError, match="material"):
            build_alt_text(
                locale="en",
                brand="Brand",
                line="Line",
                color_name="Color",
                color_code="01",
                material="",
                weight_g=50,
            )
