"""Shared HTML asset references for the sf-03 snapshot and Wave 0 recovery."""

from html.parser import HTMLParser

_REFERENCE_ATTRIBUTES = {"link": "href", "script": "src"}


class _ThemeReferences(HTMLParser):
    def __init__(self) -> None:
        super().__init__()
        self.urls: list[str] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        attribute = _REFERENCE_ATTRIBUTES.get(tag)
        if attribute is None:
            return
        url = next((value for name, value in attrs if name == attribute), None)
        if url:
            self.urls.append(url)


def theme_references(html: str) -> list[str]:
    """Asset references from link/script tags, excluding comments and script bodies."""
    parser = _ThemeReferences()
    parser.feed(html)
    parser.close()
    return parser.urls
