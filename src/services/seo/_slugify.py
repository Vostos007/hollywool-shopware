"""Shopware-compatible slugify helper. Pure stdlib, no external deps."""

from __future__ import annotations

import re
import unicodedata

# German umlaut and sharp-s replacements - must run before NFKD stripping.
_UMLAUT_MAP: list[tuple[str, str]] = [
    ("ä", "ae"),
    ("ö", "oe"),
    ("ü", "ue"),
    ("Ä", "ae"),
    ("Ö", "oe"),
    ("Ü", "ue"),
    ("ß", "ss"),
]


def slugify(text: str, max_length: int | None = None) -> str:
    """Convert text to a Shopware-compatible URL slug.

    Rules applied in order:
    - ä/ö/ü/ß -> ae/oe/ue/ss (and uppercase variants)
    - Other accented chars (e, a, c ...) -> ASCII via NFKD decomposition
    - Spaces and any non-alphanumeric chars -> hyphen
    - Collapse multiple consecutive hyphens -> single hyphen
    - Strip leading/trailing hyphens
    - Lowercase

    Optional max_length trims at the last hyphen boundary to avoid
    cutting mid-word. If no boundary fits, a hard cut is applied.
    """
    if not text or not text.strip():
        raise ValueError("slugify: input must be a non-empty string")

    result = text

    # Step 1: umlaut replacements (before NFKD which would drop the dots).
    for char, replacement in _UMLAUT_MAP:
        result = result.replace(char, replacement)

    # Step 2: NFKD decomposition - separates base letters from combining marks.
    result = unicodedata.normalize("NFKD", result)

    # Step 3: drop non-ASCII bytes (combining marks, exotic chars).
    result = result.encode("ascii", errors="ignore").decode("ascii")

    # Step 4: replace anything that is not alphanumeric with a hyphen.
    result = re.sub(r"[^a-zA-Z0-9]+", "-", result)

    # Step 5: lowercase.
    result = result.lower()

    # Step 6: collapse multiple hyphens and strip leading/trailing.
    result = re.sub(r"-{2,}", "-", result)
    result = result.strip("-")

    if not result:
        raise ValueError(f"slugify: '{text}' produced an empty slug after normalization")

    # Step 7: optional length limit - cut at last hyphen boundary.
    if max_length is not None and len(result) > max_length:
        truncated = result[:max_length]
        # Prefer cutting at a word boundary (last hyphen within the window).
        boundary = truncated.rfind("-")
        if boundary > 0:
            truncated = truncated[:boundary]
        result = truncated.strip("-")

    return result
