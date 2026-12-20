"""EU-UI-03: the parent price-accessor fix must keep price sorting rule-aware.

`order=price-asc` sorts by the parent product's ``cheapest_price_accessor``;
core writes rule-aware accessors only for variants, so sale-rule prices (e.g.
mysocks Uni under Socktober) never reach the listing sort key. The fix ships as
``scripts/server/hollywool_parent_price_accessor.php``; this test proves its
pure accessor computation on two listings (rule-sale-shaped and plain) and the
before/after sort order. Skipped where PHP is unavailable.
"""

from __future__ import annotations

import base64
import json
import os
import re
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "scripts" / "server" / "hollywool_parent_price_accessor.php"
PLUGIN = ROOT / "shopware" / "custom" / "plugins" / "HollywoolPerf" / "src"
EVENT_PROBE = Path(__file__).with_name("parent_price_accessor_event_runtime.php")
ACCESSOR = PLUGIN / "Catalog" / "ParentPriceAccessor.php"
SUBSCRIBER = PLUGIN / "Catalog" / "ParentPriceAccessorIndexerSubscriber.php"

# Resolve once against the REAL environment: phpenv-style shims live outside
# /usr/bin, so the binary must be located before any PATH override narrows it.
PHP = shutil.which("php")


def _run(*args: str, database_url: str = "") -> subprocess.CompletedProcess[str]:
    assert PHP is not None
    return subprocess.run(
        [PHP, str(SCRIPT), *args],
        capture_output=True,
        text=True,
        timeout=60,
        env={**os.environ, "DATABASE_URL": database_url},
    )


def _run_event_probe(
    subscriber: Path = SUBSCRIBER,
) -> subprocess.CompletedProcess[str]:
    assert PHP is not None
    return subprocess.run(
        [PHP, str(EVENT_PROBE), str(ACCESSOR), str(subscriber)],
        capture_output=True,
        text=True,
        timeout=60,
        check=False,
    )


def _json_base64(value: object) -> str:
    return base64.b64encode(json.dumps(value).encode()).decode()


def _parent_accessor(prices: dict, default: dict | None) -> dict | list:
    assert PHP is not None
    program = (
        f"require {json.dumps(str(ACCESSOR))};"
        f"$prices=json_decode(base64_decode('{_json_base64(prices)}'),true,512,JSON_THROW_ON_ERROR);"
        f"$default=json_decode(base64_decode('{_json_base64(default)}'),true,512,JSON_THROW_ON_ERROR);"
        "echo json_encode("
        "\\Hollywool\\Perf\\Catalog\\ParentPriceAccessor"
        "::fromContainer($prices,$default),JSON_THROW_ON_ERROR);"
    )
    result = subprocess.run(
        [PHP, "-r", program], capture_output=True, text=True, timeout=60, check=False
    )
    assert result.returncode == 0, result.stderr
    return json.loads(result.stdout)


def _subscriber_imports() -> list[str]:
    return re.findall(r"^use ([^;]+);$", SUBSCRIBER.read_text(encoding="utf-8"), re.MULTILINE)


def _price(gross: float) -> dict:
    return {
        "price": [{"currencyId": "currency-eur", "gross": gross, "net": gross}],
    }


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_parent_accessor_excludes_parent_default_without_inheritance() -> None:
    accessor = _parent_accessor(
        {"first": {"default": _price(10.0)}, "second": {"default": _price(12.0)}},
        _price(5.0),
    )

    assert accessor == {
        "ruledefault": {"currencycurrency-eur": {"gross": 10.0, "net": 10.0}},
    }


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_parent_accessor_uses_parent_default_only_for_explicit_inheritance() -> None:
    inherited = _parent_accessor({"child": {"default": None}}, _price(5.0))
    missing = _parent_accessor({"child": {}}, _price(5.0))

    assert inherited == {
        "ruledefault": {"currencycurrency-eur": {"gross": 5.0, "net": 5.0}},
    }
    assert missing == []


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_parent_accessor_keeps_missing_advanced_rules_absent() -> None:
    accessor = _parent_accessor(
        {
            "rule-r": {"R": _price(10.0), "default": _price(11.0)},
            "rule-s": {"S": _price(5.0), "default": _price(8.0)},
        },
        _price(20.0),
    )

    assert accessor == {
        "ruleR": {"currencycurrency-eur": {"gross": 10.0, "net": 10.0}},
        "ruleS": {"currencycurrency-eur": {"gross": 5.0, "net": 5.0}},
        "ruledefault": {"currencycurrency-eur": {"gross": 8.0, "net": 8.0}},
    }


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_parent_event_repairs_only_affected_parent_with_bound_dbal_values() -> None:
    result = _run_event_probe()
    assert result.returncode == 0, result.stderr
    payload = json.loads(result.stdout)

    assert "WHERE changed.id IN (:ids)" in payload["query"]["sql"]
    assert payload["query"]["params"] == {"ids": ["child"], "version": "live-version"}
    assert payload["query"]["types"] == {"ids": "binary-array", "version": "binary"}
    assert "SET cheapest_price_accessor = :accessor" in payload["update"]["sql"]
    assert "cheapest_price = :source" in payload["update"]["sql"]
    assert payload["update"]["params"]["id"] == "parent"
    assert payload["update"]["params"]["version"] == "live-version"
    assert set(payload["update"]["params"]) == {"accessor", "id", "version", "source"}
    assert payload["update"]["params"]["accessor"].startswith('{"ruledefault"')
    assert isinstance(payload["update"]["params"]["source"], str)
    assert payload["update"]["types"] == {
        "id": "binary",
        "version": "binary",
        "source": "binary",
    }


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_parent_event_runtime_resolves_all_subscriber_imports() -> None:
    result = _run_event_probe()
    assert result.returncode == 0, result.stderr
    payload = json.loads(result.stdout)

    assert payload["subscriberImports"] == dict.fromkeys(_subscriber_imports(), True)


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_parent_event_runtime_rejects_unresolved_subscriber_import(tmp_path: Path) -> None:
    broken_subscriber = tmp_path / "ParentPriceAccessorIndexerSubscriber.php"
    broken_subscriber.write_text(
        SUBSCRIBER.read_text(encoding="utf-8").replace(
            "use Shopware\\Core\\Framework\\Uuid\\Uuid;",
            "use Shopware\\Core\\Framework\\Uuid\\MissingUuid;",
        ),
        encoding="utf-8",
    )

    result = _run_event_probe(broken_subscriber)

    assert result.returncode == 1
    assert result.stderr == (
        "FAIL: unresolved subscriber imports: "
        "Shopware\\Core\\Framework\\Uuid\\MissingUuid\n"
    )


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_parent_event_ignores_empty_container_without_variant_price() -> None:
    result = _run_event_probe()
    assert result.returncode == 0, result.stderr
    payload = json.loads(result.stdout)

    assert payload["emptyContainer"] == {"updates": 0, "events": 0}


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_parent_event_is_idempotent_after_accessor_is_correct() -> None:
    result = _run_event_probe()
    assert result.returncode == 0, result.stderr
    payload = json.loads(result.stdout)

    assert payload["beforeReplay"] == payload["afterReplay"] == {"updates": 1, "events": 2}


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_parent_event_redispatches_then_invalidates_parent_cache() -> None:
    result = _run_event_probe()
    assert result.returncode == 0, result.stderr
    payload = json.loads(result.stdout)

    assert payload["eventIds"] == [
        {"type": "index", "ids": ["parent"], "skip": ["product.seo-url"]},
        {"type": "cache", "ids": ["parent"], "force": False},
    ]
    assert payload["trace"] == [
        "redispatch:parent",
        "core:parent",
        "core:child",
        "cache:parent",
        "core:child",
    ]
    assert payload["subscriptions"][
        "Shopware\\Core\\Content\\Product\\Events\\ProductIndexerEvent"
    ] == [
        ["repair", 100],
        ["invalidateChangedParentCache", -100],
    ]
    assert payload["directParent"] == {
        "updates": 1,
        "events": [{"type": "cache", "ids": ["parent"]}],
        "trace": ["core:parent", "cache:parent"],
    }


def test_parent_accessor_shares_runner_algorithm_and_service_wiring() -> None:
    script = SCRIPT.read_text(encoding="utf-8")
    accessor = ACCESSOR.read_text(encoding="utf-8")
    subscriber = SUBSCRIBER.read_text(encoding="utf-8")
    services_path = PLUGIN / "Resources" / "config" / "services.xml"
    services = services_path.read_text(encoding="utf-8")

    assert "ParentPriceAccessor::fromContainer" in script
    assert "ParentPriceAccessor::containerPayload" in script
    assert "final class ParentPriceAccessor" in accessor
    for forbidden in (
        "ElasticsearchIndexingMessage",
        "ElasticsearchIndexer",
        "updateIds(",
        "OpenSearch",
        "Reflection",
    ):
        assert forbidden not in subscriber

    service = services.split(
        'id="Hollywool\\Perf\\Catalog\\ParentPriceAccessorIndexerSubscriber"', 1
    )[1].split("</service>", 1)[0]
    assert '<argument type="service" id="Doctrine\\DBAL\\Connection" />' in service
    assert '<argument type="service" id="event_dispatcher" />' in service
    assert '<tag name="kernel.event_subscriber" />' in service


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_parent_price_accessor_self_test_two_listings() -> None:
    result = _run("--self-test")
    assert result.returncode == 0, result.stdout + result.stderr
    payload = json.loads(result.stdout.splitlines()[0])
    listings = {entry["name"]: entry for entry in payload["listings"]}

    # Listing 1 — mysocks-shaped: before the fix the parent sorts at the
    # default (list) 6.99; after, under the sale rule, at 5.94 — matching the
    # displayed "From €5.94".
    sale = listings["mysocks-shaped (rule sale)"]
    assert sale["before"] == pytest.approx(6.99)
    assert sale["after"] == pytest.approx(5.94)
    assert sale["after"] < sale["before"]

    # Listing 2 — plain product without rule prices: the accessor keeps only
    # ruledefault and the sort key does not move.
    plain = listings["plain (no rule prices)"]
    assert plain["before"] == pytest.approx(plain["after"])
    assert plain["before"] == pytest.approx(3.35)


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_apply_reaches_pdo_without_database() -> None:
    # The owner approved the recalculation (08.10). A parseable but unreachable
    # local DSN proves --apply reaches PDO; the removed draft-phase guard must
    # never mask the PDO bootstrap/connection failure. No database can be
    # mutated at :1.
    result = _run(
        "--apply",
        "--only=EU-UI-03-PILOT",
        "--limit=1",
        database_url="mysql://test:test@127.0.0.1:1/test",
    )
    assert result.returncode != 0
    assert "draft phase stops here" not in result.stderr
    assert result.stderr.startswith("Apply failed: ")


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_rollback_fails_fast_on_missing_snapshot(tmp_path: Path) -> None:
    # A rollback must validate the snapshot file BEFORE touching the database:
    # a missing file fails without credentials and without a connection.
    result = _run(f"--rollback={tmp_path / 'nope.json'}")
    assert result.returncode != 0
    assert "snapshot not readable" in result.stderr


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_rollback_fails_fast_on_malformed_snapshot(tmp_path: Path) -> None:
    bad = tmp_path / "bad.json"
    bad.write_text('{"rows": "nope"}', encoding="utf-8")
    result = _run(f"--rollback={bad}")
    assert result.returncode != 0
    assert 'missing "rows" array' in result.stderr


@pytest.mark.skipif(PHP is None, reason="php not installed")
def test_apply_plan_rejects_canary_before_snapshot_or_sql() -> None:
    """A row that the report calls untrusted cannot enter the write path."""
    assert PHP is not None
    program = f"""require {json.dumps(str(SCRIPT))};
try {{
    hw_reject_canary_rows([['product_number' => 'HW-CANARY', 'canary' => true]]);
    fwrite(STDOUT, 'accepted');
}} catch (RuntimeException $error) {{
    fwrite(STDOUT, $error->getMessage());
}}
"""
    result = subprocess.run(
        [PHP, "-r", program], capture_output=True, text=True, timeout=60, check=False
    )
    source = SCRIPT.read_text(encoding="utf-8")
    apply = source.index("function hw_apply(")

    assert result.returncode == 0, result.stderr
    assert result.stdout == "apply refused: untrusted mismatch canaries: HW-CANARY"
    reject = source.index("hw_reject_canary_rows($planRows);", apply)
    assert reject < source.index("$snapshot = hw_build_snapshot", apply)
    assert reject < source.index("$pdo->beginTransaction();", apply)
