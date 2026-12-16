from __future__ import annotations

from scripts.search_latency_gate import REQUIRED_QUERIES, validate_report


def report_fixture() -> dict:
    count = len(REQUIRED_QUERIES) * 2
    return {
        "queries": REQUIRED_QUERIES,
        "runs": 2,
        "summary": {
            "public_html": {
                "count": count,
                "ok": count,
                "p95_total_seconds": 0.35,
                "max_total_seconds": 0.4,
            },
            "public_store_api": {
                "count": count,
                "ok": count,
                "p95_total_seconds": 0.3,
                "max_total_seconds": 0.35,
            },
        },
    }


def test_latency_gate_accepts_complete_fast_report() -> None:
    assert (
        validate_report(
            report_fixture(),
            min_runs=2,
            max_p95_seconds=4.0,
            max_total_seconds=5.0,
        )
        == []
    )


def test_latency_gate_rejects_missing_fixture_query() -> None:
    report = report_fixture()
    report["queries"] = REQUIRED_QUERIES[:-1]

    issues = validate_report(
        report,
        min_runs=2,
        max_p95_seconds=4.0,
        max_total_seconds=5.0,
    )

    assert {issue.code for issue in issues} == {"missing_fixture_query"}


def test_latency_gate_rejects_slow_layer() -> None:
    report = report_fixture()
    report["summary"]["public_html"]["p95_total_seconds"] = 6.0

    issues = validate_report(
        report,
        min_runs=2,
        max_p95_seconds=4.0,
        max_total_seconds=5.0,
    )

    assert "p95_too_slow" in {issue.code for issue in issues}
