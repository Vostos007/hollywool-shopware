import json
import re
import subprocess
from pathlib import Path

import pytest
from bs4 import BeautifulSoup
from tests.storefront_assets import hollywool_perf_global_assets

ROOT = Path(__file__).resolve().parents[2]


@pytest.mark.parametrize(
    ("query", "image", "expected"),
    [
        ("154-0501523-000172", "/thumbnail/ochre_160x160.jpg", True),
        ("154-0501523-000172", "/media/original.jpg", True),
        ("154-0501523-000172", "http://cdn.example.com/media/original.jpg", True),
        ("154-0501523-000172", "javascript:alert(1)", False),
        ("154-0501523-000172", "/assets/original.jpg", False),
        ("154-0501523-000172", "https://hollywool.eu/thumbnail/%2e%2e/assets/original.jpg", False),
        ("154-0501523-000172", "https://user:pass@hollywool.eu/media/original.jpg", False),
        ("154-0501523-000172", "/media/with space.jpg", False),
        ("154-0501523-000172", "/media/with\ttab.jpg", False),
        ("154-0501523-000172", None, False),
        ("cotton", "https://hollywool.eu/thumbnail/cotton_160x160.jpg?ts=123", True),
        ("cotton", "https://hollywool.eu/media/original.jpg", True),
    ],
)
def test_fast_search_renders_only_safe_image_urls(query, image, expected) -> None:
    source = hollywool_perf_global_assets(ROOT)
    render = source[
        source.index("function applyFastSearchSegmentRanking") :
        source.index("function fallbackFastSearchQueries")
    ]
    escape = re.search(r"function escapeHtml\(value\) \{.*?\n        \}", source, re.S)
    assert escape is not None
    result = subprocess.run(
        [
            "node", "-e",
            escape.group() + render + """
            var window = {location: {origin: 'https://hollywool.eu'}};
            var searchLabels = {resultCountTemplate: '__count__'};
            function storefrontUrl(value) { return value; }
            function formatFastSearchPrice() { return ''; }
            function collectFastSearchFacetChips() { return []; }
            function normalizeFastSearchSlug(value) { return value; }
            function prefetchFastSearchQueries() {}
            function sendFastSearchTelemetry() {}
            var panel = {listboxId: 'results', dataset: {}};
            renderFastSearchResults(panel, {items: [JSON.parse(process.argv[2])]}, process.argv[1]);
            process.stdout.write(panel.innerHTML);
            """,
            query, json.dumps({"name": "Result", "url": "/detail/result", "image": image}),
        ],
        capture_output=True,
        text=True,
        timeout=10,
        check=True,
    )
    row = BeautifulSoup(result.stdout, "html.parser")
    assert row.select_one("a.hollywool-fast-search__link")["href"] == "/detail/result"
    thumbnail = row.select_one("img.hollywool-fast-search__image")
    if expected:
        assert thumbnail is not None
        assert thumbnail["src"] == (f"https://hollywool.eu{image}" if image.startswith("/") else image)
    else:
        assert thumbnail is None
        assert row.select_one(".hollywool-fast-search__image--empty") is not None


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('.hollywool-fast-search__name { display: block;', True, id='source-in-000'),
        pytest.param('.hollywool-fast-search__meta { display: block;', True, id='source-in-001'),
    ],
)
def test_fast_search_result_text_stays_inside_the_body_column(needle, expected) -> None:
    source = hollywool_perf_global_assets(ROOT)

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


def test_unknown_fast_search_query_returns_ownership_to_native_search() -> None:
    source = hollywool_perf_global_assets(ROOT)

    assert "function restoreNativeSearchOwnership(panel, input)" in source
    assert "restoreNativeSearchOwnership(panel, input);" in source
    assert (
        "panel.hidden = false;"
        not in source[
            source.index("function renderFastSearchFallback") : source.index(
                "function bindFastSearchCache"
            )
        ]
    )


def test_fast_search_keyboard_state_uses_the_combobox_contract() -> None:
    source = hollywool_perf_global_assets(ROOT)

    assert "panel.listboxId + '-option-' + index" in source
    assert "input.setAttribute('aria-activedescendant', activeOption.id);" in source
    assert "input.removeAttribute('aria-activedescendant');" in source
    assert "input.setAttribute('aria-expanded', 'false');" in source
    assert "var fastSearchAriaObserver = new MutationObserver(function ()" in source
    assert "if (!panel.hidden && input.getAttribute('aria-controls') !== panel.listboxId)" in source
    assert (
        "fastSearchAriaObserver.observe(input, { attributes: true, attributeFilter: ['aria-controls'] });"
        in source
    )
    request_start = source.index("function requestFastResults()")
    request_handler = source[
        request_start : source.index("input.addEventListener('input'", request_start)
    ]
    close_start = source.index("function closePanel(")
    close_handler = source[
        close_start : source.index("function requestFastSearchExactProduct", close_start)
    ]
    assert (
        "input.setAttribute('aria-expanded', 'false');\n              activeFastSearchIndex = -1;"
        in close_handler
    )
    assert "input.removeAttribute('aria-activedescendant');" in source
    keyboard_handler = source[
        source.index("input.addEventListener('keydown'") : source.index(
            "panel.addEventListener('mouseover'"
        )
    ]
    assert "event.stopImmediatePropagation();" in keyboard_handler
    assert keyboard_handler.rstrip().endswith("}, true);")


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('var mobileSearchToggle = document.querySelector(\'.js-search-toggle-btn[aria-expanded="true"]\');', True, id='source-in-000'),
        pytest.param('mobileSearchToggle.click();', True, id='source-in-001'),
        pytest.param('mobileSearchToggle.focus();', True, id='source-in-002'),
    ],
)
def test_escape_closes_the_native_mobile_search_container(needle, expected) -> None:
    source = hollywool_perf_global_assets(ROOT)

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('bind_handler', "var mobileSearchClose = form.querySelector('.js-search-close-btn');", True, id='bind_handler-in-000'),
        pytest.param('bind_handler', "mobileSearchClose.addEventListener('click', function ()", True, id='bind_handler-in-001'),
        pytest.param('close_listener', 'closePanel(true);', True, id='close_listener-in-002'),
    ],
)
def test_mobile_search_close_button_also_closes_the_fast_result_panel(haystack, needle, expected) -> None:
    source = hollywool_perf_global_assets(ROOT)
    bind_start = source.index("function bindFastSearchCache")
    bind_handler = source[
        bind_start : source.index("function isEligibleListingReturnState", bind_start)
    ]

    close_listener = bind_handler[
        bind_handler.index("mobileSearchClose.addEventListener('click'") : bind_handler.index(
            "loadFastSearchKnownSlugs();"
        )
    ]
    _texts = {'bind_handler': bind_handler, 'close_listener': close_listener}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('function readFastSearchMemoryPayload(slug)', True, id='source-in-000'),
        pytest.param('Date.now() - cached.storedAt > fastSearchSessionTtlMs', True, id='source-in-001'),
        pytest.param('fastSearchPayloadCache.delete(slug);', True, id='source-in-002'),
        pytest.param('storedAt: Date.now(),\n                payload: payload', True, id='source-in-003'),
    ],
)
def test_fast_search_memory_payloads_expire_with_the_session_ttl(needle, expected) -> None:
    source = hollywool_perf_global_assets(ROOT)

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('source', 'var fastSearchKnownSlugsTtlMs = fastSearchSessionTtlMs;', True, id='source-in-000'),
        pytest.param('source', 'function isFastSearchKnownSlugsFresh()', True, id='source-in-001'),
        pytest.param('loader', "cache: 'no-store'", True, id='loader-in-002'),
        pytest.param('loader', 'fastSearchKnownSlugs.clear();', True, id='loader-in-003'),
        pytest.param('loader', 'fastSearchKnownSlugsLoadedAt = Date.now();', True, id='loader-in-004'),
        pytest.param('loader', '.finally(function () {\n              fastSearchKnownSlugsPromise = null;', True, id='loader-in-005'),
        pytest.param('request_handler', 'fastSearchKnownSlugsLoaded && isFastSearchKnownSlugsFresh()', True, id='request_handler-in-006'),
    ],
)
def test_same_tab_refreshes_a_stale_slug_map_before_rejecting_a_new_slug(haystack, needle, expected) -> None:
    source = hollywool_perf_global_assets(ROOT)
    loader_start = source.index("function loadFastSearchKnownSlugs")
    loader = source[
        loader_start : source.index("function fetchFastSearchExactProduct", loader_start)
    ]
    request_start = source.index("function requestFastResults()")
    request_handler = source[
        request_start : source.index("input.addEventListener('input'", request_start)
    ]

    _texts = {'loader': loader, 'request_handler': request_handler, 'source': source}
    assert (needle in _texts[haystack]) is expected


def test_fast_search_closes_old_results_before_resolving_the_new_query() -> None:
    source = hollywool_perf_global_assets(ROOT)
    request_start = source.index("function requestFastResults()")
    request_handler = source[
        request_start : source.index("input.addEventListener('input'", request_start)
    ]

    assert request_handler.index("closePanel();") < request_handler.index("if (slug.length < 3)")
    assert request_handler.index("closePanel();") < request_handler.index(
        "window.setTimeout(function ()"
    )


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('fetch_handler', 'function fetchFastSearchPayload(slug)', True, id='fetch_handler-in-000'),
        pytest.param('shared_fetch', 'signal:', False, id='shared_fetch-notin-001'),
        pytest.param('bind_handler', 'requestController', False, id='bind_handler-notin-002'),
    ],
)
def test_shared_fast_search_request_is_not_owned_by_one_form_abort_controller(haystack, needle, expected) -> None:
    source = hollywool_perf_global_assets(ROOT)
    fetch_start = source.index("function fetchFastSearchPayload")
    fetch_handler = source[
        fetch_start : source.index("function renderFastSearchResults", fetch_start)
    ]
    bind_start = source.index("function bindFastSearchCache")
    bind_handler = source[bind_start:]

    shared_fetch = fetch_handler[
        fetch_handler.index("var request = fetch") : fetch_handler.index(
            ".then(function (response)"
        )
    ]
    _texts = {'bind_handler': bind_handler, 'fetch_handler': fetch_handler, 'shared_fetch': shared_fetch}
    assert (needle in _texts[haystack]) is expected


def test_fast_search_slug_treats_german_sharp_s_like_ss() -> None:
    source = hollywool_perf_global_assets(ROOT)
    normalizer = source[
        source.index("function normalizeFastSearchSlug") : source.index(
            "function formatFastSearchPrice"
        )
    ]

    sharp_s_replacement = ".replace(/ß/g, 'ss')"
    assert sharp_s_replacement in normalizer
    assert normalizer.index(sharp_s_replacement) < normalizer.index(".normalize('NFKD')")


def test_known_digit_aliases_use_static_results_before_the_exact_product_resolver() -> None:
    source = hollywool_perf_global_assets(ROOT)
    request_start = source.index("function requestFastResults()")
    request_handler = source[
        request_start : source.index("input.addEventListener('input'", request_start)
    ]

    assert "function isFastSearchExactProductQuery(query)" in source
    assert request_handler.index(
        "var memoryPayload = readFastSearchMemoryPayload(slug);"
    ) < request_handler.index("requestFastSearchExactProduct(query);")
    assert request_handler.index(
        "var sessionPayload = readFastSearchSessionPayload(slug);"
    ) < request_handler.index("requestFastSearchExactProduct(query);")
    assert "if (!fastSearchKnownSlugs.has(slug)) {" in request_handler
    assert "return fetchFastSearchPayload(slug);" in request_handler
    assert "renderFastSearchResults(panel, { items: [payload.item], total: 1 }, query);" in source


def test_unknown_exact_sku_lookup_is_debounced_once() -> None:
    source = hollywool_perf_global_assets(ROOT)
    request_start = source.index("function requestFastResults()")
    request_handler = source[
        request_start : source.index("input.addEventListener('input'", request_start)
    ]
    timer_start = request_handler.index("window.setTimeout(function ()")
    timer_end = request_handler.index("}, requestDelay);", timer_start)

    assert "var requestDelay = fastSearchKnownSlugs.has(slug) ? 0 : 250;" in request_handler
    assert request_handler.count("requestFastSearchExactProduct(query);") == 1
    assert timer_start < request_handler.index("requestFastSearchExactProduct(query);") < timer_end


def test_exact_sku_shape_matches_the_live_catalog_length_boundary() -> None:
    source = hollywool_perf_global_assets(ROOT)
    exact_shape = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]{10,63}")

    assert "/^[A-Za-z0-9][A-Za-z0-9._-]{10,63}$/" in source
    assert exact_shape.fullmatch("4-ply") is None
    assert exact_shape.fullmatch("HW-12345678") is not None
    assert exact_shape.fullmatch("A" + "1" * 63) is not None


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('fetch_handler', "'/hollywool/exact-product?q=' + encodeURIComponent(query)", True, id='fetch_handler-in-000'),
        pytest.param('fetch_handler', 'signal: signal', True, id='fetch_handler-in-001'),
        pytest.param('bind_handler', 'var exactProductController = null;', True, id='bind_handler-in-002'),
        pytest.param('bind_handler', 'if (exactProductController) exactProductController.abort();', True, id='bind_handler-in-003'),
        pytest.param('bind_handler', "if (error && error.name === 'AbortError') return;", True, id='bind_handler-in-004'),
        pytest.param('bind_handler', "renderFastSearchFallback(panel, query, 'exact-product-miss');", True, id='bind_handler-in-005'),
    ],
)
def test_exact_product_request_uses_the_strict_endpoint_and_safe_fallback(haystack, needle, expected) -> None:
    source = hollywool_perf_global_assets(ROOT)
    fetch_start = source.index("function fetchFastSearchExactProduct")
    fetch_handler = source[
        fetch_start : source.index("function fetchFastSearchPayload", fetch_start)
    ]
    bind_start = source.index("function bindFastSearchCache")
    bind_handler = source[bind_start:]

    _texts = {'bind_handler': bind_handler, 'fetch_handler': fetch_handler}
    assert (needle in _texts[haystack]) is expected


def test_exact_sku_input_blocks_native_race_and_replays_native_only_on_miss() -> None:
    source = hollywool_perf_global_assets(ROOT)
    bind_start = source.index("function bindFastSearchCache")
    input_start = source.index("input.addEventListener('input'", bind_start)
    input_handler = source[
        input_start : source.index("input.addEventListener('focus'", input_start)
    ]
    request_start = source.index("function requestFastResults()")
    request_handler = source[request_start:input_start]
    exact_start = source.index("function requestFastSearchExactProduct")
    exact_handler = source[exact_start:request_start]

    assert "if (input.dataset.hollywoolNativeSearchReplay === '1')" in input_handler
    assert "event.stopImmediatePropagation();" in input_handler
    assert "if (isFastSearchExactProductQuery(input.value.trim()))" in input_handler
    assert input_handler.rstrip().endswith("}, true);")
    assert "function replayNativeSearchInput(input)" in source
    assert "input.dispatchEvent(new Event('input', { bubbles: true }));" in source
    assert exact_handler.count("replayNativeSearchInput(input);") == 1


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('source', 'function suppressNativeSearchSuggestions(panel, input)', True, id='source-in-000'),
        pytest.param('exact_handler', 'suppressNativeSearchSuggestions(panel, input);', True, id='exact_handler-in-001'),
        pytest.param('null_branch', 'replayNativeSearchInput(input);', False, id='null_branch-notin-002'),
        pytest.param('source', 'is-hollywool-native-search-suppressed', True, id='source-in-003'),
        pytest.param('restore_handler', "classList.remove('is-hollywool-native-search-suppressed')", True, id='restore_handler-in-004'),
        pytest.param('source', "suppressNativeSearchSuggestions(panel, input);\n              input.setAttribute('aria-controls', panel.listboxId);", True, id='source-in-005'),
        pytest.param('form_keyboard_handler', 'closePanel(true);', True, id='form_keyboard_handler-in-006'),
        pytest.param('form_keyboard_handler', 'input.focus();', True, id='form_keyboard_handler-in-007'),
        pytest.param('keyboard_handler', 'setActiveFastSearchResult(activeFastSearchIndex + 1);', True, id='keyboard_handler-in-008'),
        pytest.param('source', "input.setAttribute('aria-activedescendant', activeOption.id);", True, id='source-in-009'),
    ],
)
def test_confirmed_missing_exact_sku_suppresses_native_fuzzy_results_until_query_changes(haystack, needle, expected) -> None:
    source = hollywool_perf_global_assets(ROOT)
    exact_start = source.index("function requestFastSearchExactProduct")
    request_start = source.index("function requestFastResults()")
    exact_handler = source[exact_start:request_start]
    restore_start = source.index("function restoreNativeSearchOwnership")
    restore_handler = source[
        restore_start : source.index("function renderFastSearchFallback", restore_start)
    ]

    null_branch = exact_handler[
        exact_handler.index("if (!payload || !payload.item)") : exact_handler.index(
            "renderFastSearchResults", exact_handler.index("if (!payload || !payload.item)")
        )
    ]
    form_keyboard_handler = source[
        source.index("form.addEventListener('keydown'") : source.index(
            "input.addEventListener('keydown'"
        )
    ]
    keyboard_handler = source[
        source.index("input.addEventListener('keydown'") : source.index(
            "panel.addEventListener('mouseover'"
        )
    ]
    _texts = {'exact_handler': exact_handler, 'form_keyboard_handler': form_keyboard_handler, 'keyboard_handler': keyboard_handler, 'null_branch': null_branch, 'restore_handler': restore_handler, 'source': source}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('source', 'var requestGeneration = 0;', True, id='source-in-000'),
        pytest.param('close_handler', 'requestGeneration += 1;', True, id='close_handler-in-001'),
        pytest.param('close_handler', 'window.clearTimeout(requestTimer);', True, id='close_handler-in-002'),
        pytest.param('close_handler', 'if (exactProductController) exactProductController.abort();', True, id='close_handler-in-003'),
        pytest.param('request_handler', 'var activeRequestGeneration = requestGeneration;', True, id='request_handler-in-004'),
        pytest.param('request_handler', 'if (activeRequestGeneration !== requestGeneration) return', True, id='request_handler-in-005'),
        pytest.param('exact_handler', 'var activeRequestGeneration = requestGeneration;', True, id='exact_handler-in-006'),
        pytest.param('exact_handler', 'if (activeRequestGeneration !== requestGeneration) return;', True, id='exact_handler-in-007'),
    ],
)
def test_closing_fast_search_invalidates_pending_async_results(haystack, needle, expected) -> None:
    source = hollywool_perf_global_assets(ROOT)
    close_start = source.index("function closePanel(")
    exact_start = source.index("function requestFastSearchExactProduct", close_start)
    close_handler = source[close_start:exact_start]
    request_start = source.index("function requestFastResults()", exact_start)
    request_handler = source[
        request_start : source.index("input.addEventListener('input'", request_start)
    ]
    exact_handler = source[exact_start:request_start]

    _texts = {'close_handler': close_handler, 'exact_handler': exact_handler, 'request_handler': request_handler, 'source': source}
    assert (needle in _texts[haystack]) is expected


def test_escape_from_any_fast_search_descendant_closes_and_restores_focus() -> None:
    source = hollywool_perf_global_assets(ROOT)
    form_handler = source[
        source.index("form.addEventListener('keydown'") : source.index(
            "input.addEventListener('keydown'"
        )
    ]

    assert "if (event.key !== 'Escape' || panel.hidden) return;" in form_handler
    assert "event.stopImmediatePropagation();" in form_handler
    assert "closePanel(true);" in form_handler
    assert "input.focus();" in form_handler
    assert form_handler.rstrip().endswith("}, true);")


def test_native_suppression_state_hides_late_suggest_nodes_after_miss_or_escape() -> None:
    source = hollywool_perf_global_assets(ROOT)
    suppress_start = source.index("function suppressNativeSearchSuggestions")
    suppress_handler = source[
        suppress_start : source.index("function renderFastSearchFallback", suppress_start)
    ]
    restore_start = source.index("function restoreNativeSearchOwnership")
    restore_handler = source[restore_start:suppress_start]
    bind_start = source.index("function bindFastSearchCache")
    input_start = source.index("input.addEventListener('input'", bind_start)
    input_handler = source[
        input_start : source.index("input.addEventListener('focus'", input_start)
    ]

    form_state = "is-hollywool-native-search-locked"
    assert f"panel.formElement.classList.add('{form_state}')" in suppress_handler
    assert f"panel.formElement.classList.remove('{form_state}')" in restore_handler
    assert f"form.classList.remove('{form_state}')" in input_handler
    assert f".header-search-form.{form_state} [id*=" in source
    assert "closePanel(true);" in source
    assert "suppressNativeSearchSuggestions(panel, input);" in source
