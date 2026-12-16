import json
import os
import time

import pytest

from scripts.tavily_cache import cached_request


def test_cache_normalizes_query_and_separates_options(tmp_path):
    calls = []

    def fetch():
        calls.append(1)
        return {"results": [{"url": "https://example.org"}]}

    first = cached_request(tmp_path, "  Wool   Yarn ", {"depth": "basic"}, fetch)
    assert cached_request(tmp_path, "wool yarn", {"depth": "basic"}, fetch) == first
    assert len(calls) == 1
    cached_request(tmp_path, "wool yarn", {"depth": "advanced"}, fetch)
    assert len(calls) == 2


def test_url_keys_preserve_path_query_and_fragment_case(tmp_path):
    calls = []

    def fetch():
        calls.append(1)
        return {"results": [len(calls)]}

    assert cached_request(tmp_path, "HTTPS://Maker.Example/yarn/a?Key=V#Part", {}, fetch) == {"results": [1]}
    assert cached_request(tmp_path, "https://maker.example/yarn/a?Key=V#Part", {}, fetch) == {"results": [1]}
    for url in ("https://maker.example/Yarn/A?Key=V#Part",
                "https://maker.example/yarn/a?key=V#Part",
                "https://maker.example/yarn/a?Key=V#part"):
        cached_request(tmp_path, url, {}, fetch)
    assert len(calls) == 4


@pytest.mark.parametrize("bad", [
    {"results": [], "failed_results": [{"error": "failed"}]},
    {"results": [1], "failed_results": [{"error": "failed"}]},
    {"results": [1], "error": "failed"},
    {"results": []},
])
def test_unsuccessful_responses_are_never_cached(tmp_path, bad):
    calls = []

    def fetch():
        calls.append(1)
        return bad

    assert cached_request(tmp_path, "yarn", {}, fetch) == bad
    assert cached_request(tmp_path, "yarn", {}, fetch) == bad
    assert len(calls) == 2
    assert not list(tmp_path.iterdir())


@pytest.mark.parametrize("bad", [
    {"results": [], "failed_results": [{"error": "failed"}]},
    {"results": [1], "failed_results": [{"error": "failed"}]},
    {"results": [1], "error": "failed"},
    {"results": []},
])
def test_previously_cached_unsuccessful_responses_are_misses(tmp_path, bad):
    cached_request(tmp_path, "yarn", {}, lambda: {"results": [1]})
    path = next(tmp_path.iterdir())
    path.write_text(json.dumps(bad))
    assert cached_request(tmp_path, "yarn", {}, lambda: {"results": [2]}) == {"results": [2]}


def test_broken_and_expired_cache_are_misses(tmp_path):
    calls = []

    def fetch():
        calls.append(1)
        return {"results": [1]}

    cached_request(tmp_path, "yarn", {}, fetch)
    path = next(tmp_path.iterdir())
    path.write_text("broken")
    cached_request(tmp_path, "yarn", {}, fetch)
    os.utime(path, (time.time() - 31 * 86400,) * 2)
    cached_request(tmp_path, "yarn", {}, fetch)
    assert len(calls) == 3


def test_successful_extract_with_empty_failed_results_is_cached(tmp_path):
    calls = []
    answer = {"results": [1], "failed_results": []}

    def fetch():
        calls.append(1)
        return answer

    assert cached_request(tmp_path, "https://maker.example/a", {}, fetch) == answer
    assert cached_request(tmp_path, "https://maker.example/a", {}, fetch) == answer
    assert len(calls) == 1
