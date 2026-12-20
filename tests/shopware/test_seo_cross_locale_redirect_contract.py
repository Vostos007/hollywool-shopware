"""Source contract for SeoCrossLocaleRedirectSubscriber.

Live diagnosis 29.09 (visual-audit F1 follow-up): nested category paths are
slash-canonical in seo_url (categories/CMS; products and guides are not), and
the cross-locale lookup never tried `pathClean . '/'` — so /de/<nested EN
category>/ stayed 404 while single-segment paths redirected fine. Same audit
found the legacy article maps matching their slug at ANY depth, turning the
real brand category /de/Yarn/By-Brand/Regia/ into a redirect onto itself.
These needles pin both fixes and the redirects that must not regress.
"""

from __future__ import annotations

from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
SUBSCRIBER = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/SeoCrossLocaleRedirectSubscriber.php"
)

SOURCE = SUBSCRIBER.read_text(encoding="utf-8")


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        # Nested slash-canonical paths must resolve: the lookup tries the full
        # cleaned path WITH its trailing slash, not only the bare slug forms.
        ("seo_path_info IN (:paths)", True),
        # A function on the column kills the (language_id, sales_channel_id, seo_path_info) index.
        ("LOWER(seo_path_info)", False),
        ("language_id IN (SELECT", False),
        ("language_id IN (:languageIds)", True),
        ("$pathClean . '/'", True),
        ("'languageIds' => ArrayParameterType::BINARY", True),
        ("'paths' => ArrayParameterType::STRING", True),
        # Full-path match wins over an incidental bare-slug match.
        ("ORDER BY LENGTH(seo_path_info) DESC", True),
        # Legacy maps describe retired single-segment article URLs; their slug
        # must not be matched at depth (the Regia self-redirect loop).
        ("$isSingleSegment = \\count($segments) === 1", True),
        ("$isSingleSegment && \\in_array(strtolower($slug), self::LEGACY_GONE_SLUGS, true)", True),
        ("$isSingleSegment ? (self::LEGACY_ARTICLE_REDIRECTS[strtolower($slug)] ?? null) : null", True),
        # Single-segment behaviour must not regress.
        ("seo_path_info IN (:paths)", True),
        ("$slug . '/'", True),
        # Target normalisation keeps the trailing slash on category targets.
        ("if (!str_ends_with($targetPath, '/'))", True),
    ],
)
def test_cross_locale_redirect_contract(needle: str, expected: bool) -> None:
    assert (needle in SOURCE) is expected, f"needle {needle!r} expected {expected}"
