"""Shared storefront locale prefixes and canonical SEO path equality."""

from urllib.parse import unquote, urlsplit

LOCALE_PATH_PREFIXES = {"en-GB": "", "de-DE": "/de", "fr-FR": "/fr", "ru-RU": "/ru"}
LOCALE_PREFIXES = frozenset(prefix.strip("/") for prefix in LOCALE_PATH_PREFIXES.values() if prefix)


def normalized_path(url: str) -> tuple[str, str]:
    """Return locale and path; the unprefixed en-GB path has locale ''."""
    path = urlsplit(url).path
    first, separator, rest = path.removeprefix("/").partition("/")
    locale = unquote(first).casefold()
    if locale in LOCALE_PREFIXES:
        return locale, "/" + rest if separator else "/"
    return "", path


def canonical_path(url: str) -> str:
    """Use the same equality for snapshot, page and canonical; retain the locale."""
    return unquote(urlsplit(url).path).casefold().rstrip("/") or "/"
