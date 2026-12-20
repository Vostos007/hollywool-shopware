"""Promotion bridge catalog preview — behavioral runtime harness runner.

Executes the real HollywoolPerf plugin classes (promotionPreview catalog
bridge, rework 2: native invisible-cart calculation) against the minimal
Shopware 6.7.12.1 boundary stubs and the real vendored Twig engine. Scenario
semantics live in promotion_bridge_runtime.php; this file only drives the
harness and asserts its verdicts.

Gate command:
    python3 -m pytest -q tests/shopware/test_promotion_bridge_runtime.py
"""

from __future__ import annotations

import json
import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).resolve().parent / "promotion_bridge_runtime.php"

SCENARIOS = [
    "no_candidates_no_cart",
    "invisible_cart_shape",
    "native_discount_positions",
    "two_promotions_native_stack",
    "delivery_scope_ignored",
    "product_removed_by_cart",
    "unsupported_shape_skips",
    "disabled_or_expired_via_native_criteria",
    "idempotent_and_read_only",
    "recursion_suppressed",
    "partial_entity_untouched",
    "existing_list_price_fallback",
    "advance_prices_fallback",
    "cart_error_falls_back",
    "gateway_error_falls_back",
    "unsupported_complete_result_falls_back",
    "batch_single_calculation",
    "listing_result_flushes_before_render",
    "stream_index_rebuild_invalidates",
    "cache_write_invalidation",
    "cache_response_tag_and_ttl",
    "cache_crossed_boundary",
    "boundary_uses_future_start",
    "render_card_promo",
    "render_pdp_promo",
    "lazy_failed_falls_back",
    "badge_zero_percent_suppressed",
    "reference_unit_suppresses_preview",
    "absolute_discount_suppresses_batch",
    "display_parent_skips_preview",
]


def _run(scenario: str) -> dict:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail(
                "CI prerequisite missing: native PHP is required for the promotion bridge harness"
            )
        pytest.skip(
            "NOT RUN: native PHP is unavailable; CI must execute the promotion bridge harness"
        )

    result = subprocess.run(
        [php, str(RUNTIME), scenario],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=False,
    )
    assert result.returncode == 0, (
        f"harness '{scenario}' failed rc={result.returncode}\n"
        f"stderr: {result.stderr}\nstdout: {result.stdout}"
    )
    try:
        return json.loads(result.stdout)
    except json.JSONDecodeError as exc:  # pragma: no cover - harness contract
        pytest.fail(f"harness '{scenario}' printed non-JSON output: {exc}: {result.stdout[:500]}")


@pytest.mark.parametrize("scenario", SCENARIOS)
def test_promotion_bridge_scenario(scenario: str) -> None:
    out = _run(scenario)
    assert out["ok"] is True, f"scenario '{scenario}' assertions failed: {out['errors']}"


def test_promotion_preview_reads_native_candidate_criteria() -> None:
    """Candidates must come from the native PermittedAutomaticPromotions
    template (active, sales channel, dates, useCodes=false) — never a
    hand-written subset."""
    out = _run("disabled_or_expired_via_native_criteria")
    assert out["nativeCriteria"]["permittedAutomaticPromotions"] is True


def test_promotion_preview_carries_candidate_associations() -> None:
    """The candidate query must load the promotion tree the shape pre-check
    reads (persona/cart/order restrictions, setgroups, discounts) so the
    cache-safety boundary decides on complete data, not guesses."""
    out = _run("disabled_or_expired_via_native_criteria")
    associations = out["nativeCriteria"]["associations"]
    for required in (
        "personaRules",
        "personaCustomers",
        "cartRules",
        "orderRules",
        "setgroups",
        "discounts",
    ):
        assert required in associations, (
            f"missing required association {required} in {associations}"
        )


def test_promotion_preview_uses_core_cart_calculator() -> None:
    """Owner 09.10: the preview must run Shopware's own cart calculation on an
    invisible one-item cart — the harness boundary records exactly one
    calculation per previewed product (invisible_cart_shape asserts the shape)."""
    out = _run("invisible_cart_shape")
    assert out["ok"] is True
