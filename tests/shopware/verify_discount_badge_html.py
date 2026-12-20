"""Verification script for discount badge and rounded percentage in storefront HTML.
Uses only Python standard library (ponytail: stdlib over dependencies).
"""

from __future__ import annotations

import re
import sys
import urllib.request

# Locale contract: en «−15%», de/fr/ru «−15 %» (Unicode minus U+2212).
BADGE_PATTERNS = {
    "en": re.compile(r"^\u2212\d+%$"),
    "de": re.compile(r"^\u2212\d+ %$"),
    "fr": re.compile(r"^\u2212\d+ %$"),
    "ru": re.compile(r"^\u2212\d+ %$"),
}

_BADGE_RE = re.compile(
    r'<span class="badge bg-danger badge-discount">\s*'
    r'<span class="visually-hidden">.*?</span>\s*'
    r'<span aria-hidden="true">(.*?)</span>\s*</span>',
    re.DOTALL,
)
_ANY_BADGE_RE = re.compile(r'<span class="badge bg-danger badge-discount">(.*?)</span>\s*</span>', re.DOTALL)
_HTML_LANG_RE = re.compile(r"<html[^>]*\blang=[\"']([A-Za-z-]+)[\"']")


def verify_html(html: str, locale: str = "en") -> tuple[bool, list[str]]:
    errors: list[str] = []
    locale = locale.lower()
    if locale not in BADGE_PATTERNS:
        return False, [f"Unsupported locale '{locale}' (expected one of {sorted(BADGE_PATTERNS)})"]

    # 0. Response locale must match the requested one (no silent redirect to EN).
    lang_m = _HTML_LANG_RE.search(html)
    if not lang_m:
        errors.append("No <html lang> attribute found; cannot confirm response locale")
    elif lang_m.group(1).lower().split("-")[0] != locale:
        errors.append(f"Response locale is '{lang_m.group(1)}', expected '{locale}'")

    # 1. Decimal percentage next to price
    decimal_matches = re.findall(r"\(\d+\.\d+%\s*[^)]*\)", html)
    if decimal_matches:
        errors.append(f"Found {len(decimal_matches)} decimal percentage occurrences in price: {decimal_matches[:3]}")

    # 2. Every badge must carry a number in the locale-specific format.
    badges = [" ".join(b.split()) for b in _BADGE_RE.findall(html)]
    total_badges = len(re.findall(r'class="badge bg-danger badge-discount"', html))
    if total_badges == 0:
        errors.append("No discount badges (.badge-discount) found in HTML")
    else:
        # Badges that did not match the structured regex are malformed too.
        if len(badges) != total_badges:
            errors.append(f"{total_badges - len(badges)} of {total_badges} badges have unexpected markup")
        pattern = BADGE_PATTERNS[locale]
        bad = [b for b in badges if not pattern.match(b)]
        if bad:
            errors.append(
                f"{len(bad)} of {total_badges} badges do not match the '{locale}' format "
                f"(e.g. '−15%' en, '−15 %' de/fr/ru): {bad[:3]}"
            )

    return len(errors) == 0, errors


def verify_url(url: str, locale: str = "en") -> tuple[bool, list[str]]:
    req = urllib.request.Request(
        url,
        headers={"User-Agent": "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36"}
    )
    with urllib.request.urlopen(req, timeout=15) as resp:
        html = resp.read().decode("utf-8")
    return verify_html(html, locale)


if __name__ == "__main__":
    url = sys.argv[1] if len(sys.argv) > 1 else "https://hollywool.eu/Yarn/Popular/Sock-Yarn/"
    locale = sys.argv[2] if len(sys.argv) > 2 else "en"
    print(f"Checking HTML from: {url} (locale={locale})")
    ok, errors = verify_url(url, locale)
    if not ok:
        print("VERIFICATION FAILED:")
        for err in errors:
            print(f"  - {err}")
        sys.exit(1)
    else:
        print("VERIFICATION PASSED: All discount badges match the locale format, no decimals in price percentages.")
        sys.exit(0)
