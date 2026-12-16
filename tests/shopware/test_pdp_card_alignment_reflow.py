"""EU-PERF-02: card-row alignment must not force a reflow per card.

The catalog's ``alignProductCardReadableRows`` used to read (``scrollHeight`` /
``getBoundingClientRect``) and write (``min-height`` / CSS vars) inside one card
at a time, so every write invalidated layout for the next card's read — a forced
reflow per card and per fact row. The rewrite reads all rows of a thing, then
writes all rows, so layout is recalculated a handful of times instead of once per
card.

Proof: run the real function extracted from the shipped bundle against a
synthetic listing and read the browser's own ``LayoutCount`` (CDP Performance
metrics). The negative run (the old interleaved body) recalculates layout far
more often.
"""

from __future__ import annotations

from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
DIST_JS = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/dist"
    / "storefront/js/hollywool-perf/hollywool-perf.js"
)

LISTING_HTML = """
<!doctype html><html><head><style>
  .cms-element-product-listing { display: grid; grid-template-columns: repeat(3, 220px); gap: 10px; }
  .product-box { border: 1px solid #ccc; padding: 4px; }
  .product-info { display: flex; flex-direction: column; gap: 2px; }
  /* The row variables are real min-heights (like base.scss), so writing one
     row invalidates layout for the next row's measurement. */
  .hw-product-card-brand { font-size: 12px; min-height: var(--hw-card-brand-row, 0); }
  .hw-product-card-title { font-size: 14px; line-height: 1.2; min-height: var(--hw-card-title-text-row, 0); }
  .hw-product-card-facts { display: grid; min-height: var(--hw-card-facts-row-readable, 0); }
  .hw-product-card-fact { min-height: 0; }
</style></head><body>
<div class="cms-element-product-listing" id="hw-grid"></div>
<script>
  const grid = document.getElementById('hw-grid');
  for (let r = 0; r < 4; r++) {
    for (let c = 0; c < 3; c++) {
      const col = document.createElement('div'); col.className = 'cms-listing-col';
      const box = document.createElement('div'); box.className = 'product-box';
      const info = document.createElement('div'); info.className = 'product-info';
      const brand = document.createElement('div'); brand.className = 'hw-product-card-brand'; brand.textContent = 'LYKKE';
      const title = document.createElement('div'); title.className = 'hw-product-card-title';
      title.textContent = 'LYKKE interchangeable needle ' + r + '-' + c;
      const facts = document.createElement('div'); facts.className = 'hw-product-card-facts';
      for (let f = 0; f < 3 + (c % 2); f++) {
        const fact = document.createElement('div'); fact.className = 'hw-product-card-fact';
        // Different wrapping inside one row, so the per-row maximum matters.
        fact.textContent = 'fact ' + f + ' ' + new Array(c + 2).join('wordwrap ');
        facts.appendChild(fact);
      }
      info.appendChild(brand); info.appendChild(title); info.appendChild(facts);
      box.appendChild(info); col.appendChild(box); grid.appendChild(col);
    }
  }
</script>
</body></html>
"""


def _function(source: str, name: str) -> str:
    start = source.index(f"function {name}(")
    opening = source.index("{", start)
    depth = 0
    for index in range(opening, len(source)):
        if source[index] == "{":
            depth += 1
        elif source[index] == "}":
            depth -= 1
            if depth == 0:
                return source[start : index + 1]
    raise AssertionError(f"unterminated function {name}")


@pytest.fixture(scope="module")
def chromium_browser():
    try:
        from playwright.sync_api import sync_playwright
    except ImportError as exc:  # pragma: no cover - environment without playwright
        pytest.skip(f"playwright missing: {exc}")

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        yield browser
        browser.close()


def _layout_count(session) -> int:
    metrics = {metric["name"]: metric["value"] for metric in session.send("Performance.getMetrics")["metrics"]}
    return int(metrics["LayoutCount"])


def _aligned_fact_heights(chromium_browser, align_source: str) -> list[list[str]]:
    context = chromium_browser.new_context(viewport={"width": 1280, "height": 900})
    page = context.new_page()
    try:
        page.set_content(LISTING_HTML)
        page.evaluate(
            "(src) => { window.__alignCardRows = (0, eval)('(' + src + ')'); }", align_source
        )
        page.evaluate("() => window.__alignCardRows()")
        return page.evaluate(
            """() => {
              const cols = Array.from(
                document.querySelectorAll('.cms-element-product-listing .cms-listing-col')
              );
              const rows = new Map();
              cols.forEach(c => {
                const top = Math.round(c.getBoundingClientRect().top);
                if (!rows.has(top)) rows.set(top, []);
                rows.get(top).push(c);
              });
              const out = [];
              rows.forEach(columns => {
                const perFact = {};
                columns.forEach(c => {
                  c.querySelectorAll('.hw-product-card-fact').forEach((f, i) => {
                    if (!f.style.minHeight) return;
                    (perFact[i] = perFact[i] || []).push(f.style.minHeight);
                  });
                });
                Object.keys(perFact).forEach(i => out.push(perFact[i]));
              });
              return out;
            }"""
        )
    finally:
        context.close()


def _count_layouts(chromium_browser, align_source: str, viewport: dict) -> int:
    context = chromium_browser.new_context(viewport=viewport)
    page = context.new_page()
    session = context.new_cdp_session(page)
    session.send("Performance.enable")
    try:
        page.set_content(LISTING_HTML)
        page.evaluate(
            "(src) => { window.__alignCardRows = (0, eval)('(' + src + ')'); }", align_source
        )
        before = _layout_count(session)
        page.evaluate("() => window.__alignCardRows()")
        return _layout_count(session) - before
    finally:
        context.close()


@pytest.mark.parametrize(
    "viewport",
    [{"width": 390, "height": 844}, {"width": 1440, "height": 900}],
    ids=["mobile", "desktop"],
)
def test_card_alignment_batches_layout_reads(chromium_browser, viewport: dict) -> None:
    source = DIST_JS.read_text(encoding="utf-8")
    align_source = _function(source, "alignProductCardReadableRows")

    layouts = _count_layouts(chromium_browser, align_source, viewport)

    # 4 rows x 3 columns: the batched body recalculates layout for row grouping,
    # once per fact index and once per row property — a small constant. The old
    # interleaved body forced one per card/fact (measured ~20 vs ~8).
    assert layouts >= 1, layouts
    assert layouts <= 12, f"layout recalculations: {layouts}"


def test_fact_heights_use_the_per_row_maximum(chromium_browser) -> None:
    source = DIST_JS.read_text(encoding="utf-8")
    align_source = _function(source, "alignProductCardReadableRows")

    rows = _aligned_fact_heights(chromium_browser, align_source)

    # Every card in a visual row gets the row maximum for a given fact index, so
    # the next fact starts at the same vertical position across the row.
    assert rows, "no aligned fact rows measured"
    for heights in rows:
        assert len(set(heights)) == 1, heights


def test_card_alignment_source_batches_reads_and_writes() -> None:
    source = DIST_JS.read_text(encoding="utf-8")
    align_source = _function(source, "alignProductCardReadableRows")

    # The batch helper reads the whole row set before writing it.
    assert "function syncRows(measure, apply)" in align_source
    assert "var measurements = plan.map(measure);" in align_source
    # The old per-row read-then-write helper must be gone.
    assert "function syncRowHeight(columns, selector, property, minimum)" not in align_source
    # The facts count var is written before any height is measured.
    assert align_source.index("--hw-card-mobile-facts-count") < align_source.index(
        "rowFactHeights = plan.map"
    )
    # Fact heights keep the per-row maximum, not each card's own height.
    assert "Math.max.apply(null, entry.columns.map(function (column)" in align_source


@pytest.mark.parametrize(
    "viewport",
    [{"width": 390, "height": 844}, {"width": 1440, "height": 900}],
    ids=["mobile", "desktop"],
)
def test_card_alignment_reads_in_few_passes(chromium_browser, viewport: dict) -> None:
    """seo-1105 C5: row grouping, one pass for facts + brand + title text, one pass
    for title slot + facts block. The earlier body needed a read per fact index and
    per row property (PSI: 934 ms of forced reflow)."""
    source = DIST_JS.read_text(encoding="utf-8")
    align_source = _function(source, "alignProductCardReadableRows")

    layouts = _count_layouts(chromium_browser, align_source, viewport)

    assert 1 <= layouts <= 5, f"layout recalculations: {layouts}"


def test_repeat_pass_is_skipped_when_width_and_cards_are_unchanged() -> None:
    """The load event and the 350 ms timer re-ran the pass the first paint had done."""
    source = DIST_JS.read_text(encoding="utf-8")
    guard = _function(source, "alignMobileProductCardFacts")
    assert "window.innerWidth" in guard
    assert ".cms-element-product-listing .cms-listing-col" in guard
    assert "signature === mobileProductCardAlignmentSignature" in guard
    assert "alignProductCardReadableRows();" in guard
    # One frame per burst, and DOM updates opt into a forced pass.
    scheduler = _function(source, "scheduleMobileProductCardAlignment")
    assert "window.requestAnimationFrame" in scheduler
    assert "arguments[0] === true" in scheduler
    assert source.count("scheduleMobileProductCardAlignment(true);") == 3


def test_repeat_guard_runs_once_then_forced_runs_again(chromium_browser) -> None:
    source = DIST_JS.read_text(encoding="utf-8")
    context = chromium_browser.new_context(viewport={"width": 390, "height": 844})
    page = context.new_page()
    try:
        page.set_content(LISTING_HTML)
        result = page.evaluate(
            """(src) => {
              let runs = 0;
              const alignProductCardReadableRows = () => { runs += 1; };
              const code = src.align + '\\n' + src.sched + '\\nreturn {sched: scheduleMobileProductCardAlignment};';
              const api = new Function('alignProductCardReadableRows', 'document', 'window', 'var mobileProductCardAlignmentFrame = 0; var mobileProductCardAlignmentSignature = ""; var mobileProductCardAlignmentForce = false;' + code)(alignProductCardReadableRows, document, window);
              const frame = () => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)));
              return (async () => {
                api.sched(); await frame();
                const first = runs;
                api.sched(new Event('load')); await frame();
                api.sched(); await frame();
                const afterRepeats = runs;
                api.sched(true); await frame();
                return { first, afterRepeats, forced: runs };
              })();
            }""",
            {
                "align": _function(source, "alignMobileProductCardFacts"),
                "sched": _function(source, "scheduleMobileProductCardAlignment"),
            },
        )
        assert result == {"first": 1, "afterRepeats": 1, "forced": 2}, result
    finally:
        context.close()


def test_font_swap_forces_a_pass_past_the_repeat_guard(chromium_browser) -> None:
    """Montserrat swaps in with the same width and card count, yet titles re-wrap."""
    source = DIST_JS.read_text(encoding="utf-8")
    context = chromium_browser.new_context(viewport={"width": 390, "height": 844})
    page = context.new_page()
    try:
        page.set_content(LISTING_HTML)
        calls = page.evaluate(
            """(bind) => {
              const calls = [];
              const scheduleMobileProductCardAlignment = (arg) => { calls.push(arg === true ? 'forced' : 'plain'); };
              new Function('scheduleMobileProductCardAlignment', bind + '\\nbindMobileProductCardAlignment();')(scheduleMobileProductCardAlignment);
              document.fonts.dispatchEvent(new Event('loadingdone'));
              return calls;
            }""",
            _function(source, "bindMobileProductCardAlignment"),
        )
        assert calls == ["forced"], calls
    finally:
        context.close()
