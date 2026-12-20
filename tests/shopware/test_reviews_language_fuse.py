"""Reviews show only the page language, counters stay honest (reviews-language-1003).

Owner decision 03.10: one review imported in four languages must not render
four times per page, and the counter must not multiply by four.

Three gates, each on the real artifact:
- fuse runtime: the REAL ReviewLanguageDefaultSubscriber decides which requests
  get the core `language=filter-language` default and which keep an explicit
  buyer choice;
- matrix runtime: the REAL ReviewLanguageMatrixSubscriber rebuilds the aside
  matrix per language only while the fuse is active;
- listing runtime: the REAL ReviewLanguageListingSubscriber rescopes the card
  ratingAverage to the page language with one aggregate query per page;
- render gate: the REAL plugin -> core review.html.twig chain renders the
  four-language fixture so that one language page shows one review and the
  counter says 1, while an explicit "all languages" shows every translation.

What these gates cannot prove without the shop runtime (the DAL query itself,
HTTP caching behaviour) is verified after deploy on the live locales.
"""

from __future__ import annotations

import json
import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PERF_SRC = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
FUSE = PERF_SRC / "Storefront/Subscriber/ReviewLanguageDefaultSubscriber.php"
MATRIX = PERF_SRC / "Storefront/Subscriber/ReviewLanguageMatrixSubscriber.php"
LISTING = PERF_SRC / "Storefront/Subscriber/ReviewLanguageListingSubscriber.php"
SERVICES = PERF_SRC / "Resources/config/services.xml"
REVIEW_TWIG = PERF_SRC / "Resources/views/storefront/component/review/review.html.twig"

REVIEW_TEXTS = {
    "de": "Seidiges Garn, verarbeitet sich wunderbar - deutsche Fassung.",
    "en": "Silky yarn, works up beautifully - English version.",
    "fr": "Fil soyeux, tres agreable a tricoter - version francaise.",
    "ru": "Шёлковистая пряжа, вяжется прекрасно - русская версия.",
}


def _php(script: str) -> str:
    result = subprocess.run(["php", str(ROOT / "tests/shopware" / script)], check=True, capture_output=True, text=True)
    return result.stdout


def _render() -> dict[str, str]:
    return json.loads(_php("reviews_language_render.php"))


# ---------------------------------------------------------------------------
# Wiring contracts


def test_fuse_subscriber_targets_both_review_surfaces() -> None:
    source = FUSE.read_text(encoding="utf-8")

    assert "private const REVIEW_ROUTES = ['frontend.detail.page', 'frontend.product.reviews'];" in source
    assert "$request->attributes->get('_route')" in source
    # An explicit buyer choice always wins; only an absent parameter is defaulted.
    assert "$request->query->get(self::LANGUAGE_PARAMETER)" in source
    assert "$request->request->get(self::LANGUAGE_PARAMETER)" in source
    assert "$request->query->set(self::LANGUAGE_PARAMETER, self::FILTER_LANGUAGE);" in source
    assert "'filter-language'" in source
    # Review-save forwards (sub-requests) stay scoped: no isMainRequest bail-out.
    assert "if (!$event->isMainRequest())" not in source


def test_matrix_subscriber_is_gated_by_the_fuse_parameter() -> None:
    source = MATRIX.read_text(encoding="utf-8")

    assert "ProductReviewsLoadedEvent::class => 'rebuildMatrix'" in source
    # Production 6.7.12.1 dispatches the SalesChannel review event with public
    # $reviews/$request (returned PR thread: the Content\Product\Events class
    # never fires because it does not exist in this core).
    assert "use Shopware\\Core\\Content\\Product\\SalesChannel\\Review\\Event\\ProductReviewsLoadedEvent;" in source
    assert "Content\\Product\\Events\\ProductReviewsLoadedEvent" not in source
    assert "$request = $event->request;" in source
    assert "$result = $event->reviews;" in source
    assert "if ($language !== self::FILTER_LANGUAGE)" in source
    # Same row scoping as ProductReviewRoute, narrowed to the context language.
    assert "new EqualsFilter('product.id', $productId)" in source
    assert "new EqualsFilter('product.parentId', $productId)" in source
    assert "new EqualsFilter('status', true)" in source
    assert "new EqualsFilter('languageId', $context->getLanguageId())" in source
    assert "new TermsAggregation('ratingMatrix', 'points')" in source
    assert "$result->setMatrix(new RatingMatrix($aggregation->getBuckets()))" in source
    # Login semantics of the core route: approved rows of everyone OR the
    # buyer's own pending ones — never a private own-reviews matrix.
    assert "new EqualsFilter('customerId', $context->getCustomer()->getId())" in source
    assert "$filters[] = new MultiFilter(MultiFilter::CONNECTION_OR, [\n                new EqualsFilter('status', true),\n                new EqualsFilter('customerId', $context->getCustomer()->getId()),\n            ])" in source
    # Regression guard (attempt-1 return): no bare AND customerId filter.
    assert "$filters[] = new EqualsFilter('customerId'" not in source


def test_subscribers_are_registered_in_the_container() -> None:
    services = SERVICES.read_text(encoding="utf-8")

    assert 'Hollywool\\Perf\\Storefront\\Subscriber\\ReviewLanguageDefaultSubscriber' in services
    assert 'Hollywool\\Perf\\Storefront\\Subscriber\\ReviewLanguageMatrixSubscriber' in services
    # The matrix rebuild must use the product_review repository, not a new client.
    matrix_service = services.split("ReviewLanguageMatrixSubscriber")[1][:400]
    assert 'id="product_review.repository"' in matrix_service


# ---------------------------------------------------------------------------
# Runtime behaviour


def test_fuse_defaults_to_page_language_and_keeps_explicit_choice() -> None:
    subprocess.run(["php", str(ROOT / "tests/shopware/reviews_language_fuse_runtime.php")], check=True)


def test_matrix_rebuild_runs_only_while_fuse_is_active() -> None:
    subprocess.run(["php", str(ROOT / "tests/shopware/reviews_language_matrix_runtime.php")], check=True)


def test_listing_subscriber_is_wired_and_scopes_per_language() -> None:
    source = LISTING.read_text(encoding="utf-8")

    # Listing and search cards read the persisted all-language ratingAverage;
    # the subscriber rescopes it to the context language.
    assert "ProductListingResultEvent::class => 'scopeRatings'" in source
    # Symfony dispatches by exact class name: the search child event needs its
    # own registration (returned PR thread).
    assert "ProductSearchResultEvent::class => 'scopeRatings'" in source
    assert "new EqualsFilter('languageId', $context->getLanguageId())" in source
    assert "new EqualsAnyFilter('product.id', $families)" in source
    assert "new EqualsAnyFilter('product.parentId', $families)" in source
    assert "new AvgAggregation('avg', 'points')" in source
    # One filtered AVG per family: SQL AVG skips unrated rows, so the
    # unrated/rated mix can never bias a family average (returned PR thread).
    assert "new FilterAggregation(\n                self::AGGREGATION_PREFIX . $family," in source
    assert "mergeFamilyAverages" not in source
    assert "TermsAggregation" not in source
    assert "$product->setRatingAverage($averages[$family] ?? null)" in source
    # A family without current-language rows loses its stars: honest state.

    services = SERVICES.read_text(encoding="utf-8")
    assert 'Hollywool\\Perf\\Storefront\\Subscriber\\ReviewLanguageListingSubscriber' in services
    listing_service = services.split("ReviewLanguageListingSubscriber")[1][:400]
    assert 'id="product_review.repository"' in listing_service


def test_listing_scoping_runtime_holds() -> None:
    subprocess.run(["php", str(ROOT / "tests/shopware/reviews_language_listing_runtime.php")], check=True)


# ---------------------------------------------------------------------------
# Render gate on the four-language fixture


def _counter(html: str) -> str:
    match = re.search(r'product-detail-review-counter[^>]*>(.*?)</p>', html, re.S)
    assert match, "review counter missing"
    return match.group(0)


def _language_form(html: str) -> str:
    """The explicit-choice form: hidden fields, the language toggle, nothing else."""
    start = html.find("product-detail-review-language-form")
    assert start >= 0, "language switch form missing"
    end = html.find("</form>", start)
    assert end > start, "language switch form never closes"
    return html[start:end]


def test_gate_one_language_page_renders_one_review_and_counter_one() -> None:
    html = _render()["de_fused"]

    # The page shows exactly one review item: no translations alongside.
    assert html.count("product-detail-review-list-content") == 1
    assert REVIEW_TEXTS["de"] in html
    for code in ("en", "fr", "ru"):
        assert REVIEW_TEXTS[code] not in html

    # The counter counts the page language only: 1.
    assert "<strong>1</strong>" in _counter(html)

    # The toggle reflects the default (checked) and the explicit opt-out stays
    # expressible: the hidden all-languages field sits inside the language
    # switch form and precedes the checkbox, so a checked toggle still submits
    # filter-language last (PHP last-wins).
    form = _language_form(html)
    checkbox = re.search(r'<input[^>]*id="showForeignReviews"[^>]*>', form).group(0)
    assert 'checked="checked"' in checkbox
    hidden = form.find('name="language" value="all"')
    assert 0 < hidden < form.find('id="showForeignReviews"')


def test_gate_russian_locale_renders_the_russian_original_only() -> None:
    html = _render()["ru_fused"]

    assert html.count("product-detail-review-list-content") == 1
    assert REVIEW_TEXTS["ru"] in html
    for code in ("de", "en", "fr"):
        assert REVIEW_TEXTS[code] not in html
    assert "<strong>1</strong>" in _counter(html)


def test_explicit_all_languages_choice_still_renders_every_translation() -> None:
    html = _render()["all_explicit"]

    assert html.count("product-detail-review-list-content") == 4
    for text in REVIEW_TEXTS.values():
        assert text in html

    assert "<strong>4</strong>" in _counter(html)
    form = _language_form(html)
    checkbox = re.search(r'<input[^>]*id="showForeignReviews"[^>]*>', form).group(0)
    assert 'checked="checked"' not in checkbox
    assert 'name="language" value="all"' in form


def test_aside_stays_honest_per_language_in_the_rendered_chain() -> None:
    rendered = _render()

    # Fused: aside headline and histogram read the per-language matrix.
    assert "1 von 1 Bewertungen" in rendered["de_fused"]
    match = re.search(r'for="reviewRating5">.*?<small>(.*?)</small>', rendered["de_fused"], re.S)
    assert match and "(1)" in match.group(1)

    # Explicit all: the headline follows the all-language list, not a mix.
    assert "4 von 4 Bewertungen" in rendered["all_explicit"]


def test_unrated_reviews_headline_the_plain_count_not_a_zero_matrix() -> None:
    """The live import carries no rating points, so the matrix total is 0 and
    the core headline would read "8 von 0 Bewertungen". The widget override
    headlines the plain count instead; no stars, average or total are invented."""
    html = _render()["de_unrated"]

    assert html.count("product-detail-review-list-content") == 8
    title = re.search(r'product-detail-review-title[^>]*>(.*?)</p>', html, re.S)
    assert title, "aside title missing"
    assert "von" not in title.group(1)
    assert "8" in title.group(1)
    assert "product-detail-review-counter" in html
