"""Locale-aware ALT text builder for yarn product images."""

from __future__ import annotations

from typing import Literal

Locale = Literal["en", "de", "fr"]
Angle = Literal["hank", "swatch", "label", "detail"]

_MAX_ALT = 125

# Hank templates per locale.
_HANK_TEMPLATES: dict[Locale, str] = {
    "en": "{brand} {line} yarn - {color_part} - {material} {weight_g}g",
    "de": "{brand} {line} Wolle - {color_part} - {material} {weight_g}g",
    "fr": "{brand} {line} fil a tricoter - {color_part} - {material} {weight_g}g",
}

# Swatch templates - same structure across locales.
_SWATCH_TEMPLATE = "{brand} {line} color swatch - {color_part}"

# Label templates - same structure, needle_mm required.
_LABEL_TEMPLATE = "{brand} {line} label - {color_part} - needle size {needle_mm}mm"

# Detail templates - same structure across locales.
_DETAIL_TEMPLATE = "{brand} {line} yarn detail - {color_part}"


def _color_part(color_name: str | None, color_code: str) -> str:
    """Format the color segment of the ALT text.

    Returns "{ColorName} ({ColorCode})" when name is present,
    or just "{ColorCode}" when name is absent.
    """
    if color_name and color_name.strip():
        return f"{color_name.strip()} ({color_code.strip()})"
    return color_code.strip()


def build_alt_text(
    *,
    locale: Locale,
    brand: str,
    line: str,
    color_name: str | None,
    color_code: str,
    material: str,
    weight_g: int,
    needle_mm: float | None = None,
    angle: Angle = "hank",
) -> str:
    """Generate locale-aware ALT text for a yarn product image.

    Templates (max 125 chars, WCAG recommendation):

    Hank:
      EN: "{Brand} {Line} yarn - {ColorName} ({ColorCode}) - {Material} {WeightG}g"
      DE: "{Brand} {Line} Wolle - {ColorName} ({ColorCode}) - {Material} {WeightG}g"
      FR: "{Brand} {Line} fil a tricoter - {ColorName} ({ColorCode}) - {Material} {WeightG}g"

    Swatch (all locales):
      "{Brand} {Line} color swatch - {ColorName} ({ColorCode})"

    Label (all locales, needle_mm required):
      "{Brand} {Line} label - {ColorName} ({ColorCode}) - needle size {NeedleMm}mm"

    Detail (all locales):
      "{Brand} {Line} yarn detail - {ColorName} ({ColorCode})"

    When color_name is None or empty, the parenthesized part is dropped and
    only the color code is used.

    Args:
        locale: Output language - "en", "de", or "fr".
        brand: Product brand name (e.g. "Rowan").
        line: Product line name (e.g. "Kidsilk Haze").
        color_name: Human-readable color name, or None for unnamed colors.
        color_code: Supplier color code string (e.g. "844").
        material: Fibre composition string (e.g. "100% Merino Wool").
        weight_g: Skein/ball weight in grams.
        needle_mm: Recommended needle size in mm. Required for angle="label".
        angle: Shot type - hank, swatch, label, or detail.

    Returns:
        ALT text string trimmed to 125 characters.

    Raises:
        ValueError: If brand, line, color_code, or material are empty.
        ValueError: If angle is "label" and needle_mm is not provided.

    Examples:
        >>> build_alt_text(
        ...     locale="en", brand="Rowan", line="Kidsilk Haze",
        ...     color_name="Canopy", color_code="844",
        ...     material="70% Kid Mohair 30% Silk", weight_g=25,
        ... )
        'Rowan Kidsilk Haze yarn - Canopy (844) - 70% Kid Mohair 30% Silk 25g'

        >>> build_alt_text(
        ...     locale="de", brand="Drops", line="Merino Extra Fine",
        ...     color_name=None, color_code="01",
        ...     material="100% Merino Wool", weight_g=50,
        ... )
        'Drops Merino Extra Fine Wolle - 01 - 100% Merino Wool 50g'
    """
    if not brand or not brand.strip():
        raise ValueError("brand must not be empty")
    if not line or not line.strip():
        raise ValueError("line must not be empty")
    if not color_code or not color_code.strip():
        raise ValueError("color_code must not be empty")
    if not material or not material.strip():
        raise ValueError("material must not be empty")
    if angle == "label" and needle_mm is None:
        raise ValueError("needle_mm is required when angle is 'label'")

    cp = _color_part(color_name, color_code)
    b = brand.strip()
    ln = line.strip()

    if angle == "hank":
        template = _HANK_TEMPLATES[locale]
        text = template.format(
            brand=b,
            line=ln,
            color_part=cp,
            material=material.strip(),
            weight_g=weight_g,
        )
    elif angle == "swatch":
        text = _SWATCH_TEMPLATE.format(brand=b, line=ln, color_part=cp)
    elif angle == "label":
        # needle_mm validated above - safe to use directly.
        needle_str = (
            str(int(needle_mm)) if needle_mm == int(needle_mm) else str(needle_mm)  # type: ignore[arg-type]
        )
        text = _LABEL_TEMPLATE.format(brand=b, line=ln, color_part=cp, needle_mm=needle_str)
    elif angle == "detail":
        text = _DETAIL_TEMPLATE.format(brand=b, line=ln, color_part=cp)
    else:
        raise ValueError(f"Unknown angle: {angle!r}")

    # Enforce WCAG 125-char limit with a hard cut at last word boundary.
    if len(text) > _MAX_ALT:
        truncated = text[:_MAX_ALT]
        boundary = truncated.rfind(" ")
        if boundary > 0:
            truncated = truncated[:boundary]
        text = truncated.rstrip(" -")

    return text
