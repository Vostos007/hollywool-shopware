"""EU-PERF-01: the EN home page must not slide back to the 17.7 s median LCP.

The 03.10 audit measured a 17.7 s median mobile LCP on the home page; the 07.10
single cold run was 2.476 s. This is acceptance, not a fixed number: the guard
rejects a return to the pathological value while the comparable live repeats run
on demand in a stable environment.

Offline this file proves the decision (median + budget) and the hero functional
contract. The live repeated cold runs run only when ``HW_LIVE_HOME_PERF=1``.
"""

from __future__ import annotations

import os
import statistics
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
HOME_URL = "https://hollywool.eu/"

# The regression value (17.7 s) must fail; accepted runs are ~1.2–2.5 s under
# throttling, so a 5 s budget still catches a real slide-back without pinning a
# number that depends on the machine.
LCP_BUDGET_MS = 5000
LIVE_RUNS_PER_VIEWPORT = 3
MOBILE_VIEWPORT = {"width": 390, "height": 844}
DESKTOP_VIEWPORT = {"width": 1440, "height": 900}
MOBILE_UA = (
    "Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 "
    "(KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1"
)


def median_ms(values: list[float]) -> float:
    return float(statistics.median(values))


def home_lcp_within_budget(values: list[float], budget_ms: float = LCP_BUDGET_MS) -> bool:
    """The home median LCP must stay under the budget — a 17.7 s run never passes.

    A run with no LCP measurement (observer unavailable, thrown, or no buffered
    entry) is not a fast run: a ``0`` would silently satisfy the budget, so a
    missing measurement invalidates the whole set instead of passing it.
    """
    if not values or any(value <= 0 for value in values):
        return False
    return median_ms(values) <= budget_ms


def test_home_lcp_guard_rejects_the_17_7s_regression() -> None:
    # Negative: the 03.10 pathology does not slide through.
    assert home_lcp_within_budget([19000, 17700, 17200]) is False
    assert home_lcp_within_budget([8010, 12050, 9000]) is False
    # A missing measurement is not a fast run.
    assert home_lcp_within_budget([0, 0, 0]) is False
    assert home_lcp_within_budget([2056, 0, 1548]) is False
    assert home_lcp_within_budget([]) is False
    # Positive: the measured 07.10-class runs pass.
    assert home_lcp_within_budget([2056, 1556, 1548]) is True
    assert home_lcp_within_budget([660, 1524, 1140]) is True
    # The decision is the median, not the best or the worst run.
    assert median_ms([19000, 17700, 1200]) == 17700


def test_home_lcp_budget_is_the_agreed_threshold() -> None:
    assert LCP_BUDGET_MS == 5000
    assert LIVE_RUNS_PER_VIEWPORT >= 3


def _lcp_js() -> str:
    return """() => new Promise(resolve => {
      let lcp = 0;
      let entries = 0;
      try {
        new PerformanceObserver(list => {
          for (const e of list.getEntries()) { lcp = e.startTime; entries += 1; }
        }).observe({type: 'largest-contentful-paint', buffered: true});
      } catch (e) {}
      const done = () => resolve({lcp, entries, hero: !!document.querySelector('.hw-home-v04-hero-slider')});
      if (document.readyState === 'complete') setTimeout(done, 2500);
      else window.addEventListener('load', () => setTimeout(done, 2500));
    })"""


def _live_run(browser, viewport: dict, throttled: bool) -> dict:
    context = browser.new_context(viewport=viewport, user_agent=MOBILE_UA if throttled else None)
    page = context.new_page()
    try:
        if throttled:
            session = context.new_cdp_session(page)
            session.send("Network.enable")
            session.send(
                "Network.emulateNetworkConditions",
                {
                    "offline": False,
                    "latency": 150,
                    "downloadThroughput": int(1.6 * 1024 * 1024 / 8),
                    "uploadThroughput": int(750 * 1024 / 8),
                },
            )
            session.send("Emulation.setCPUThrottlingRate", {"rate": 4})
        page.goto(HOME_URL, wait_until="load", timeout=60000)
        return page.evaluate(_lcp_js())
    finally:
        context.close()


@pytest.mark.skipif(
    os.getenv("HW_LIVE_HOME_PERF") != "1",
    reason="live home perf repeats run on demand (HW_LIVE_HOME_PERF=1) in a stable environment",
)
def test_home_live_lcp_median_within_budget() -> None:
    sync_playwright = pytest.importorskip("playwright.sync_api").sync_playwright

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server", "--disable-cache"])
        try:
            for label, viewport, throttled in (
                ("mobile", MOBILE_VIEWPORT, True),
                ("desktop", DESKTOP_VIEWPORT, False),
            ):
                runs = [_live_run(browser, viewport, throttled) for _ in range(LIVE_RUNS_PER_VIEWPORT)]
                assert all(run["hero"] for run in runs), f"{label}: hero slider missing"
                # A run without a delivered LCP entry is invalid, never a pass.
                assert all(int(run.get("entries", 0)) > 0 for run in runs), f"{label} runs {runs}"
                lcps = [run["lcp"] for run in runs]
                assert home_lcp_within_budget(lcps), f"{label} LCP runs {lcps}"
        finally:
            browser.close()
