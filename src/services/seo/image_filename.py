"""Deterministic SEO-friendly image filename builder for yarn products."""

from __future__ import annotations

from ._slugify import slugify

_MAX_TOTAL = 60


def build_image_filename(
    brand: str,
    line: str,
    color_name: str | None,
    color_code: str,
    angle: str = "hank",
    extension: str = "jpg",
) -> str:
    """Build a deterministic SEO-friendly filename for a yarn product image.

    Template: {brand-slug}-{line-slug}-{color-slug}-{color-code}-{angle}.{ext}
    Fallback (no color_name): {brand-slug}-{line-slug}-{color-code}-{angle}.{ext}

    Rules:
    - Brand placed first (Google 2025 ranking signal: important keyword first).
    - Lowercase + hyphens only. Umlauts -> ae/oe/ue/ss; accents -> ASCII.
    - Total filename length capped at 60 chars (excluding extension + dot).
      When the limit is exceeded, the line-slug is shortened at a word boundary.
    - color_code is kept verbatim (slugified to strip non-alnum).
    - angle and extension are appended as-is (lowercased, no slug transform).

    Args:
        brand: Product brand name (e.g. "Rowan", "Bergere de France").
        line: Product line / series name (e.g. "Kidsilk Haze").
        color_name: Human-readable color name, or None/empty for numbered colors.
        color_code: Supplier color code (e.g. "844", "01").
        angle: Shot angle suffix. Common values: hank, swatch, label, detail.
        extension: File extension without leading dot (e.g. "jpg", "webp").

    Returns:
        Lowercase hyphen-separated filename string (e.g.
        "rowan-kidsilk-haze-canopy-844-hank.jpg").

    Raises:
        ValueError: If brand, line, or color_code are empty or whitespace-only.

    Examples:
        >>> build_image_filename("Rowan", "Kidsilk Haze", "Canopy", "844")
        'rowan-kidsilk-haze-canopy-844-hank.jpg'

        >>> build_image_filename("Drops", "Merino Extra Fine", None, "01")
        'drops-merino-extra-fine-01-hank.jpg'

        >>> build_image_filename(
        ...     "Bergere de France", "Coton Classique", "Ecru", "100", "swatch"
        ... )
        'bergere-de-france-coton-classique-ecru-100-swatch.jpg'
    """
    if not brand or not brand.strip():
        raise ValueError("brand must not be empty")
    if not line or not line.strip():
        raise ValueError("line must not be empty")
    if not color_code or not color_code.strip():
        raise ValueError("color_code must not be empty")

    brand_slug = slugify(brand)
    code_slug = slugify(color_code)
    angle_slug = angle.lower().strip()
    ext = extension.lower().strip().lstrip(".")

    has_color_name = bool(color_name and color_name.strip())

    if has_color_name:
        color_slug = slugify(color_name)  # type: ignore[arg-type]
        # Fixed parts: brand + code + color + angle (hyphens between them = 4 separators)
        # Pattern: {brand}-{line}-{color}-{code}-{angle}
        fixed = f"-{color_slug}-{code_slug}-{angle_slug}"
    else:
        # Pattern: {brand}-{line}-{code}-{angle}
        fixed = f"-{code_slug}-{angle_slug}"

    # How many chars are left for the brand + line slugs?
    # Format: {brand_slug}-{line_slug}{fixed}
    # brand_slug is always kept whole; we shorten line_slug if needed.
    available_for_line = _MAX_TOTAL - len(brand_slug) - 1 - len(fixed)

    # brand itself is already at or beyond the limit - keep brand, drop line.
    line_slug = "" if available_for_line < 1 else slugify(line, max_length=available_for_line)

    stem = f"{brand_slug}-{line_slug}{fixed}" if line_slug else f"{brand_slug}{fixed}"

    # Final hard cap in case math was off (e.g. max_length edge case).
    if len(stem) > _MAX_TOTAL:
        stem = stem[:_MAX_TOTAL].rstrip("-")

    return f"{stem}.{ext}"
