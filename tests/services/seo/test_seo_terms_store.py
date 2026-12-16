"""Cache, cross-provider reuse, TTL and family-term contracts for seo_terms."""

from __future__ import annotations

import time

import pytest
from pathlib import Path

from src.services.seo.seo_terms_store import SeoTermsStore, request_key


def make_store(tmp_path: Path) -> SeoTermsStore:
    return SeoTermsStore(tmp_path / "seo" / "seo_terms.sqlite")


class FetchSpy:
    def __init__(self, payload: dict | None = None, cost: float = 0.05):
        self.calls: list[dict] = []
        self.payload = payload or {"volume": 100}
        self.cost = cost

    def __call__(self, request: dict) -> tuple[dict, float]:
        self.calls.append(request)
        return self.payload, self.cost


REQUEST = {
    "endpoint": "keywords",
    "market": "de",
    "language": "de",
    "keywords": ["wolle kaufen", "merino garn"],
    "provider": "dataforseo",
}


def test_same_request_fetched_once_second_call_free(tmp_path):
    store = make_store(tmp_path)
    spy = FetchSpy()
    first = store.get_or_fetch(REQUEST, spy)
    second = store.get_or_fetch(REQUEST, spy)
    assert len(spy.calls) == 1
    assert first["cost_usd"] == 0.05
    assert second["cost_usd"] == 0.0
    assert second["cached"] is True
    assert second["payload"] == first["payload"]
    store.close()


def test_same_request_across_providers_shares_cache(tmp_path):
    store = make_store(tmp_path)
    spy = FetchSpy()
    store.get_or_fetch(REQUEST, spy)
    via_openseo = dict(REQUEST, provider="openseo")
    second = store.get_or_fetch(via_openseo, spy)
    assert len(spy.calls) == 1
    assert second["cost_usd"] == 0.0
    assert second["cached"] is True
    # key itself is provider-independent
    assert request_key(REQUEST) == request_key(via_openseo)
    store.close()


def test_expired_entry_refetches(tmp_path):
    store = make_store(tmp_path)
    spy = FetchSpy()
    store.get_or_fetch(REQUEST, spy, ttl_days=1, now=1_000.0)
    store.get_or_fetch(REQUEST, spy, ttl_days=1, now=1_000.0 + 86_399.0)
    assert len(spy.calls) == 1
    store.get_or_fetch(REQUEST, spy, ttl_days=1, now=1_000.0 + 86_401.0)
    assert len(spy.calls) == 2
    store.close()


def test_scalar_keywords_rejected(tmp_path):
    with pytest.raises(Exception):
        request_key(dict(REQUEST, keywords="wolle kaufen"))


def test_put_and_read_family_terms(tmp_path):
    store = make_store(tmp_path)
    store.put_family_terms(
        family_id="HW-NOVITA-aura",
        locale="de-DE",
        terms={
            "primary": [{"term": "merinowolle kaufen", "volume": 5400}],
            "secondary": [{"term": "wolle online", "volume": 1200}],
            "question": [{"term": "wie wasche ich merinowolle", "volume": 300}],
        },
        source="dataforseo",
        request_key=request_key(REQUEST),
    )
    terms = store.read_family_terms("HW-NOVITA-aura", "de-DE")
    assert [t["term"] for t in terms["primary"]] == ["merinowolle kaufen"]
    assert [t["term"] for t in terms["secondary"]] == ["wolle online"]
    assert [t["term"] for t in terms["question"]] == ["wie wasche ich merinowolle"]
    assert terms["primary"][0]["request_key"] == request_key(REQUEST)
    # other locale untouched
    assert store.read_family_terms("HW-NOVITA-aura", "en-GB") == {}
    store.close()
