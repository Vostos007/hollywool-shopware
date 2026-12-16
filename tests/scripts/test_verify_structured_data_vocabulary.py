"""The vocabulary gate has to reject what shipped, not agree with it.

The bug it guards against survived a unit test that asserted the same invented
string the template emitted. So these tests feed the gate a bad template and
require a failure - agreement with our own code proves nothing here.
"""

from __future__ import annotations

import importlib.util
import io
import json
import urllib.error
from pathlib import Path

import pytest

SCRIPT = Path(__file__).resolve().parents[2] / "scripts" / "verify_structured_data_vocabulary.py"
_spec = importlib.util.spec_from_file_location("verify_structured_data_vocabulary", SCRIPT)
assert _spec and _spec.loader
vocab = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(vocab)


def _template(tmp_path: Path, body: str) -> Path:
    root = tmp_path / "plugins" / "HollywoolPerf"
    root.mkdir(parents=True)
    (root / "json-ld-product.html.twig").write_text(body, encoding="utf-8")
    return tmp_path / "plugins"


def test_rejects_the_term_that_shipped(tmp_path: Path) -> None:
    root = _template(
        tmp_path,
        "returnFees: 'https://schema.org/ReturnFeesCustomerResponsibleForShipping',",
    )
    failures, _ = vocab.check(root, online=False)
    assert any("ReturnFeesCustomerResponsibleForShipping" in failure for failure in failures)


def test_accepts_the_real_term(tmp_path: Path) -> None:
    root = _template(tmp_path, "returnFees: 'https://schema.org/ReturnFeesCustomerResponsibility',")
    failures, warnings = vocab.check(root, online=False)
    assert failures == []
    assert warnings == []


def test_flags_terms_google_will_not_use(tmp_path: Path) -> None:
    root = _template(
        tmp_path,
        "returnPolicyCategory: 'https://schema.org/MerchantReturnUnspecified',",
    )
    failures, warnings = vocab.check(root, online=False)
    assert failures == []
    assert any("MerchantReturnUnspecified" in warning for warning in warnings)


def test_empty_scan_fails_rather_than_passing_silently(tmp_path: Path) -> None:
    """A moved template directory must break the gate, not quietly satisfy it."""
    (tmp_path / "plugins").mkdir()
    failures, _ = vocab.check(tmp_path / "plugins", online=False)
    assert any("no schema.org terms found" in failure for failure in failures)


def test_self_check_passes_on_the_shipped_allowlist() -> None:
    assert vocab.self_check() == []


def _mock_export(monkeypatch, ids, namespace="https://schema.org/"):
    def open_export(url, *, timeout):
        assert url == "https://schema.org/version/latest/schemaorg-current-https.jsonld"
        assert timeout == 15.0
        payload = {"@context": {"schema": namespace}, "@graph": [{"@id": term} for term in ids]}
        response = io.BytesIO(json.dumps(payload).encode())
        response.status = 200
        return response

    monkeypatch.setattr(vocab.urllib.request, "urlopen", open_export)


def test_online_checks_every_pinned_term_against_the_current_export(monkeypatch, tmp_path):
    root = _template(tmp_path, "availability: 'https://schema.org/InStock',")
    ids = {f"schema:{term}" for term in vocab.known_terms()}
    ids.remove("schema:InStock")
    ids.add("https://schema.org/InStock")
    _mock_export(monkeypatch, ids)
    assert vocab.check(root, online=True) == ([], [])

    # This pinned term is not emitted by the test template. It must still be verified.
    ids.remove("schema:LimitedAvailability")
    ids.add("https://example.test/LimitedAvailability")
    failures, _ = vocab.check(root, online=True)
    assert len(failures) == 1 and "pinned term 'LimitedAvailability'" in failures[0]


@pytest.mark.parametrize(("ids", "namespace"), [([], "https://schema.org/"), (["schema:InStock"], "https://example.test/")])
def test_online_refuses_empty_or_unexpected_exports(monkeypatch, ids, namespace):
    _mock_export(monkeypatch, ids, namespace)
    with pytest.raises(ValueError, match="unexpected namespace or an empty graph"):
        vocab.online_term_ids()


def test_online_does_not_replace_an_unavailable_export_with_local_terms(monkeypatch):
    def unavailable(url, *, timeout):
        raise urllib.error.HTTPError(url, 503, "Unavailable", None, None)

    monkeypatch.setattr(vocab.urllib.request, "urlopen", unavailable)
    with pytest.raises(urllib.error.HTTPError, match="503"):
        vocab.online_term_ids()
