"""Tests for V109 kit AJAX recalc, stockless digital PDF add, S3 gallery sizes, and S4 PDF file languages."""

from __future__ import annotations

import json
import re
import subprocess
from pathlib import Path

import pytest

from tests.shopware.pdp_v2_render import build_page_context, render_page_html

ROOT = Path(__file__).resolve().parents[2]
KITS = ROOT / "shopware/custom/plugins/HollywoolKnittingKits"
PERF = ROOT / "shopware/custom/plugins/HollywoolPerf"
RENDER_SLIDER = ROOT / "tests/shopware/cms_slider_render/render_slider.php"
GALLERY_TEMPLATE = "@HwChain/storefront/element/cms-element-image-gallery.html.twig"


def test_php_pattern_file_languages_and_digital_kit_selftests() -> None:
    for rel in (
        "tests/Unit/Kit/PatternFileLanguagesSelfTest.php",
        "tests/Unit/Kit/KitDigitalPdfAndBatchSelfTest.php",
    ):
        proc = subprocess.run(
            ["php", str(KITS / rel)],
            check=True,
            capture_output=True,
            text=True,
            timeout=30,
        )
        assert "OK" in proc.stdout


def test_kit_media_js_syntax_and_race_guards() -> None:
    js_path = KITS / "src/Resources/public/kit-media.js"
    subprocess.run(["node", "--check", str(js_path)], check=True, capture_output=True, text=True, timeout=30)
    src = js_path.read_text(encoding="utf-8")
    assert "new AbortController()" in src
    assert "if (mySeq !== seq || ctrl.signal.aborted) return;" in src
    assert "queuedAdd" not in src
    assert "data-hw-kit-recalc-url" in (KITS / "src/Resources/views/storefront/page/kit/index.html.twig").read_text(encoding="utf-8")
    loader_src = (KITS / "src/Storefront/KitPageLoader.php").read_text(encoding="utf-8")
    assert "addAssociation('cover.media.thumbnails')" in loader_src
    assert "addAssociation('media.media.thumbnails')" in loader_src


def test_kit_media_js_gallery_falls_back_when_the_next_photo_404s() -> None:
    """Codex #2336 (round 24, simplified): a frame is one photo with its own address chain; the stage
    knows which frame it loads, and its one load listener updates the text, link and markers from that
    frame. One error listener walks the frame's chain; a dry chain gives the stage back once to the last
    good frame (or the first); a click takes the stage only after an offscreen probe loads."""
    src = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    gallery = src[src.index("const gallery = root.querySelector"):src.index("// Tabs: original photos")]
    show = gallery[gallery.index("const show = (i, dir) =>"):]
    init = gallery[: gallery.index("const show = (i, dir) =>")]
    chain_of = init.split("const chainOf = (p) => {", 1)[1].split("};", 1)[0]
    assert chain_of.index("if (srcset) c.push([src, srcset]);") < chain_of.index("c.push([src, '']);") < chain_of.index("if (p.dataset.src !== src) c.push([p.dataset.src, '']);")
    apply = init.split("const apply = (frame) => {", 1)[1].split("const broken", 1)[0]
    assert apply.index("at = frame.idx;") < apply.index("markSteps();") < apply.index("stage.href = p.dataset.src;") < apply.index("caption.textContent")
    assert "x.setAttribute('aria-current', 'true')" in apply and "img.alt = p.dataset.alt || '';" in apply
    assert "good = { frame, src: img.currentSrc || img.src };" in apply
    # The text is written only from the stage's load listener (and the already-shown shortcut).
    assert gallery.count("apply(") == 2 and "apply(onStage);\n   });" in init
    put = init.split("const put = (frame, src, srcset) => {", 1)[1].split("};", 1)[0]
    assert put.index("putSeq += 1;") < put.index("onStage = frame;") < put.index("img.src = src;")
    probe = show.split("const probe = (src, srcset) => new Promise((resolve) => {", 1)[1].split("const step = (k) => {", 1)[0]
    assert "const cand = new Image();" in probe and "cand.sizes = img.sizes;" in probe
    assert "cand.decode().then(loaded, () => resolve(null))" in probe and "const loaded = () => resolve(cand.currentSrc || cand.src);" in probe
    assert "setTimeout(() => resolve(null), PROBE_MS);" in probe
    # One stage listener per event; no per-click handlers and no landing flags to race.
    assert "img.onload" not in gallery and "img.onerror" not in gallery
    assert "let landing" not in gallery and "let touched" not in gallery
    assert init.count("addEventListener('error'") == 1 and init.count("addEventListener('load'") == 1
    step = show.split("const step = (k) => {", 1)[1]
    # Round 17: the stage gets the probed file itself (no srcset); a stage load that never answers
    # fails like an error after PROBE_MS.
    assert "const mine = { retry: () => step(k + 1) };" in step
    assert step.index("pending = mine;") < step.index("put({ idx, chain: candidates, at: k }, file, '');")
    assert "setTimeout(() => { if (pending === mine) { pending = null; restore(); mine.retry(); } }, PROBE_MS);" in step
    assert "if (dir && idx + dir >= 0 && idx + dir < pics.length) show(idx + dir, dir);" in step
    assert show.count("myPicSeq !== picSeq") == 2
    restore = init.split("const restore = () => {", 1)[1].split("heal = (hung) => {", 1)[0]
    assert restore.index("if (good && img.src !== good.src) {") < restore.index("} else if (!good && onStage.chain !== first.chain && first.chain.length) {") < restore.rindex("img.classList.remove('is-swapping');")
    assert "put({ idx: good.frame.idx, chain: good.frame.chain, at: -1 }, good.src, '');" in restore and restore.count("watch();") == 2
    assert "const PROBE_MS = Number(gallery.dataset.probeMs) || 8000;" in gallery
    heal = init.split("heal = (hung) => {", 1)[1].split("if (img) {", 1)[0]
    # Round 22: a good frame that fails on its way back is good no longer (one pass, no loop).
    assert heal.index("if (good && img.src === good.src) good = null;") < heal.index("if (pending) { const { retry } = pending; pending = null; restore(); retry(); return; }") < heal.index("while (++f.at < f.chain.length)") < heal.index("restore();\n  };")
    assert "put(f, src, srcset); watch(); return;" in heal
    # Rounds 18-20: a hung put is given up after PROBE_MS; one watchdog counts, and it stands down on load.
    assert "setTimeout(() => { if (armed === arm && putSeq === mine && !(img.complete && img.naturalWidth > 0)) heal(true); }, PROBE_MS);" in init
    assert "armed = 0;\n    pending = null;" in init
    assert "img.addEventListener('error', () => heal());" in init
    assert "img.decode().catch(" in init and "addEventListener('resize'" in init
    assert "show(at + Number(b.dataset.hwKitStep), Number(b.dataset.hwKitStep))" in gallery
    assert "show(0)" not in gallery and "fixFirst" not in gallery

def test_kit_media_js_behavior_in_real_chromium() -> None:
    """Exercise real kit-media.js in headless Chromium for all review edge cases:
    1. Clicking Add during recalc never auto-submits a new unconfirmed price (25 -> 40).
    2. Rapid size L -> shade change preserves size=L in the newer request.
    3. Fetch failure on size click falls back via form.submit() keeping size=L and pdf=1.
    4. Colours-on-photo tab follows the try-on masks (B1), not the shade count: a kit without
       try-on data keeps it hidden even after AJAX returns 2 shades.
    """
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    html = """<!doctype html><html><body>
    <div class="hwk">
      <div data-hw-kit-error-region></div>
      <div class="hwk__media" data-hw-kit-media data-shades='[{"role":"main","hex":"#111111"}]'>
        <div class="hwk__views" hidden data-hw-kit-views>
          <button type="button" data-hw-kit-view="photos" aria-pressed="true" aria-controls="hwk-view-photos">Photos</button>
          <button type="button" data-hw-kit-view="fit" aria-pressed="false" aria-controls="hwk-view-fit" hidden>Fit</button>
          <button type="button" data-hw-kit-view="colors" aria-pressed="false" aria-controls="hwk-view-colors" hidden>Colors</button>
        </div>
        <div id="hwk-view-photos"></div>
        <div id="hwk-view-fit" hidden></div>
        <div id="hwk-view-colors" hidden><div data-hw-kit-sketch-wrap hidden><div data-hw-kit-sketch></div></div></div>
      </div>
      <form class="hwk__form" method="post" action="/kit/test/" data-hw-kit-form data-hw-kit-recalc-url="/kit/test/recalc">
        <input type="hidden" name="size" value="m">
        <input type="hidden" name="rev" value="1">
        <input type="hidden" name="seen" value="fp25">
        <input type="hidden" name="shown" value="25.00">
        <a class="hwk__size is-current" href="/kit/test/?size=m" aria-current="true">M</a>
        <a class="hwk__size" href="/kit/test/?size=l">L</a>
        <a class="hwk__pair" href="/kit/test/?size=m" data-hw-kit-pair='{"main":"s2","contrast":"c2"}'>Pair 2</a>
        <fieldset data-hw-kit-role="main">
          <div class="hwk__chosen-name"><strong>Shade 1</strong></div>
          <label><input type="radio" name="role[main]" value="s1" checked><span class="hwk__variant">Shade 1</span></label>
          <label><input type="radio" name="role[main]" value="s2"><span class="hwk__variant">Shade 2</span></label>
        </fieldset>
        <fieldset data-hw-kit-role="contrast">
          <label><input type="radio" name="role[contrast]" value="c1" checked><span class="hwk__variant">Contrast 1</span></label>
          <label><input type="radio" name="role[contrast]" value="c2"><span class="hwk__variant">Contrast 2</span></label>
        </fieldset>
        <input type="checkbox" name="pdf" value="1" checked>
        <button type="button" data-hw-kit-fit-open hidden>Open Fit</button>
        <button type="submit" name="intent" value="add">Add</button>
      </form>
    </div>
    </body></html>"""

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page()
        page.route("http://kit.test/**", lambda route: route.fulfill(status=200, content_type="text/html", body=html))
        page.goto("http://kit.test/kit/test/", wait_until="domcontentloaded")
        page.add_script_tag(content=r"""
            window.__fetches = [];
            window.__submits = [];
            window.__failNextFetch = false;
            const formEl = document.querySelector('[data-hw-kit-form]');
            formEl.submit = function() {
                const fd = new FormData(formEl);
                const obj = {};
                for (const [k, v] of fd.entries()) obj[k] = v;
                window.__submits.push({ kind: 'fallback', data: obj });
            };
            formEl.requestSubmit = function(btn) {
                const fd = new FormData(formEl);
                const obj = {};
                for (const [k, v] of fd.entries()) obj[k] = v;
                window.__submits.push({ kind: 'requestSubmit', btn: btn && btn.value, data: obj });
            };
            window.fetch = function(url, opts) {
                const obj = {};
                for (const [k, v] of opts.body.entries()) obj[k] = v;
                const entry = { url, data: obj, aborted: false };
                window.__fetches.push(entry);
                if (opts.signal) opts.signal.addEventListener('abort', () => { entry.aborted = true; });
                return new Promise((resolve, reject) => {
                    entry._resolve = () => resolve({
                        ok: true,
                        text: () => Promise.resolve(
                            '<div data-hw-kit-error-region></div>' +
                            '<div hidden data-hw-kit-shades-sync data-shades=\'[{"role":"main","hex":"#111111"},{"role":"contrast","hex":"#222222"}]\' data-caption="Shade 2 + Contrast 2" data-shade-vars="--hws-shade-1:#111111;--hws-shade-2:#222222;"></div>' +
                            '<form data-hw-kit-form>' +
                            '<input type="hidden" name="size" value="' + (obj.size || 'm') + '">' +
                            '<input type="hidden" name="rev" value="2">' +
                            '<input type="hidden" name="seen" value="fp40">' +
                            '<input type="hidden" name="shown" value="40.00">' +
                            '<a class="hwk__size" href="/kit/test/?size=m">M</a>' +
                            '<a class="hwk__size is-current" href="/kit/test/?size=l" aria-current="true">L</a>' +
                            '<a class="hwk__pair" href="/kit/test/?size=l" data-hw-kit-pair=\'{"main":"s2","contrast":"c2"}\'>Pair 2</a>' +
                            '<input type="radio" name="role[main]" value="s1">' +
                            '<input type="radio" name="role[main]" value="s2" checked>' +
                            '<input type="radio" name="role[contrast]" value="c1" checked>' +
                            '<input type="radio" name="role[contrast]" value="c2">' +
                            '<input type="checkbox" name="pdf" value="1" checked>' +
                            '<button type="button" data-hw-kit-fit-open hidden>Open Fit</button>' +
                            '<button type="submit" name="intent" value="add">Add</button>' +
                            '</form>'
                        ),
                    });
                    entry._reject = () => reject(new Error('network down'));
                    if (window.__failNextFetch) {
                        window.__failNextFetch = false;
                        setTimeout(() => entry._reject(), 0);
                    }
                });
            };
        """)
        page.add_script_tag(content=js_source)
        page.add_script_tag(content="""
            document.querySelector('[data-hw-kit-form]').addEventListener('submit', (e) => {
                if (!e.defaultPrevented) {
                    e.preventDefault();
                    const fd = new FormData(e.currentTarget);
                    const obj = {};
                    for (const [k, v] of fd.entries()) obj[k] = v;
                    window.__submits.push({ kind: 'submitEvent', data: obj });
                }
            });
        """)

        # Case 1 + 2: Click Size L, immediately change shade to s2, try submitting Add while in flight.
        result = page.evaluate("""async () => {
            const fitBefore = document.querySelector('[data-hw-kit-view="fit"]').hidden;
            document.querySelector('a.hwk__size[href*="size=l"]').click();
            const r2 = document.querySelector('input[name="role[main]"][value="s2"]');
            r2.checked = true;
            r2.dispatchEvent(new Event('change', { bubbles: true }));

            const addDisabledInFlight = document.querySelector('button[name="intent"][value="add"]').disabled;
            const form = document.querySelector('[data-hw-kit-form]');
            form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

            // Resolve the second (latest) fetch which updates price 25 -> 40 and provides 2 shades.
            window.__fetches[1]._resolve();
            await new Promise((r) => setTimeout(r, 30));

            const fitAfter = document.querySelector('[data-hw-kit-view="fit"]').hidden;
            const openFitAfter = document.querySelector('[data-hw-kit-fit-open]').hidden;
            const shownAfter = document.querySelector('input[name="shown"]').value;
            const submitsAfterPriceChange = window.__submits.length;

            // Case 3: Rapid pair click -> PDF toggle sends pair shades + unticked PDF
            const pairLink = document.querySelector('a.hwk__pair');
            if (pairLink) {
                pairLink.click();
            }
            const pdfBox = document.querySelector('input[name="pdf"]');
            pdfBox.checked = false;
            pdfBox.dispatchEvent(new Event('change', { bubbles: true }));
            const pairPdfFetch = window.__fetches[window.__fetches.length - 1];
            pairPdfFetch._resolve();
            await new Promise((r) => setTimeout(r, 30));

            // Case 4: Trigger size click to M when fetch fails -> fallback form.submit() keeps size=m & pdf=1
            window.__failNextFetch = true;
            document.querySelector('a.hwk__size[href*="size=m"]').click();
            await new Promise((r) => setTimeout(r, 30));

            return {
                fitBefore,
                fitAfter,
                openFitAfter,
                addDisabledInFlight,
                shownAfter,
                submitsAfterPriceChange,
                pairPdfData: pairPdfFetch.data,
                fetches: window.__fetches.map((f) => ({ data: f.data, aborted: f.aborted })),
                submits: window.__submits,
            };
        }""")
        browser.close()

    # 1. Price change 25 -> 40 NEVER auto-submits Add
    assert result["addDisabledInFlight"] is True
    assert result["shownAfter"] == "40.00"
    assert result["submitsAfterPriceChange"] == 0
    # 2. Rapid size L -> shade s2 aborted first request and carried size=l + role[main]=s2 in second
    assert result["fetches"][0]["aborted"] is True
    assert result["fetches"][0]["data"]["size"] == "l"
    assert result["fetches"][1]["data"]["size"] == "l"
    assert result["fetches"][1]["data"]["role[main]"] == "s2"
    assert "rev" not in result["fetches"][1]["data"]
    # 3. Rapid pair click -> PDF toggle preserved pair shades and unticked PDF
    assert result["pairPdfData"]["role[main]"] == "s2"
    assert result["pairPdfData"]["role[contrast]"] == "c2"
    assert "pdf" not in result["pairPdfData"]
    # 4. Fetch failure on size switch fell back to form POST preserving size=m, role[main]=s2, pdf=1
    assert len(result["submits"]) == 1
    assert result["submits"][0]["kind"] == "fallback"
    assert result["submits"][0]["data"]["size"] == "m"
    assert result["submits"][0]["data"]["pdf"] == "1"
    assert result["submits"][0]["data"]["role[main]"] == "s2"
    assert "rev" not in result["submits"][0]["data"]
    # 5. No try-on masks in the fixture: the photo try-on tab and its opener stay hidden after 2 shades arrive
    assert result["fitBefore"] is True
    assert result["fitAfter"] is True
    assert result["openFitAfter"] is True


def test_kit_media_js_shows_photo_tryon_tab_when_masks_exist() -> None:
    """Positive side of case 5: a kit WITH try-on zone masks shows the colours-on-photo tab,
    its opener and the tab strip, even with fewer than 2 shades (B1: tab follows the masks)."""
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    html = """<!doctype html><html><body><div class="hwk">
      <div class="hwk__media" data-hw-kit-media data-shades='[{"role":"main","hex":"#111111"}]'
           data-try-on='{"zones":"semiprecious/zones.json","textile":"/none.png"}'>
        <div class="hwk__views" hidden data-hw-kit-views>
          <button type="button" data-hw-kit-view="photos" aria-pressed="true" aria-controls="v-photos">Photos</button>
          <button type="button" data-hw-kit-view="fit" aria-pressed="false" aria-controls="v-fit" hidden>Fit</button>
          <button type="button" data-hw-kit-view="colors" aria-pressed="false" aria-controls="v-colors" hidden>Colors</button>
        </div>
        <div id="v-photos"></div><div id="v-fit" hidden></div>
        <div id="v-colors" hidden><div data-hw-kit-sketch-wrap hidden><div data-hw-kit-sketch></div></div></div>
      </div>
      <form data-hw-kit-form><button type="button" data-hw-kit-fit-open hidden>Open Fit</button></form>
    </div></body></html>"""

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page()
        page.route("http://kit.test/**", lambda route: route.fulfill(status=200, content_type="text/html", body=html))
        page.goto("http://kit.test/kit/test/", wait_until="domcontentloaded")
        page.add_script_tag(content=js_source)
        page.wait_for_timeout(100)
        result = page.evaluate("""() => ({
            fit: document.querySelector('[data-hw-kit-view="fit"]').hidden,
            colors: document.querySelector('[data-hw-kit-view="colors"]').hidden,
            views: document.querySelector('[data-hw-kit-views]').hidden,
            opener: document.querySelector('[data-hw-kit-fit-open]').hidden,
        })""")
        browser.close()

    # The colours tab needs the item's own sketch or schematic; a try-on alone gets no generic
    # pullover (owner 11.12, Anina hat showed a sweater).
    assert result == {"fit": False, "colors": True, "views": False, "opener": False}


def test_kit_media_js_round2_interaction_fixes_in_real_chromium() -> None:
    """Prove all 4 Round-2 interaction fixes in real headless Chromium:
    1. Checked+disabled shade on larger size is preserved in AJAX recalc & fallback when moving to smaller size.
    2. Rapid PDF toggle after Match needles keeps intent=match in the replacement request.
    3. Keyboard focus inside the form is restored after AJAX form.innerHTML swap.
    4. Changing to a size with a different data-media-key triggers full-page fallback POST.
    """
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    html = """<!doctype html><html><body>
    <div class="hwk">
      <div data-hw-kit-error-region></div>
      <div class="hwk__layout" data-hw-kit-media-key="pdfA|g1|z1|sch1">
        <div class="hwk__media" data-hw-kit-media data-shades='[{"role":"main","hex":"#111111"}]'></div>
        <form class="hwk__form" method="post" action="/kit/test/" data-hw-kit-form data-hw-kit-recalc-url="/kit/test/recalc">
          <input type="hidden" name="size" value="xl">
          <input type="hidden" name="rev" value="1">
          <a class="hwk__size is-current" href="/kit/test/?size=xl" aria-current="true">XL</a>
          <a class="hwk__size" href="/kit/test/?size=s">S</a>
          <a class="hwk__size" href="/kit/test/?size=alt">ALT</a>
          <fieldset data-hw-kit-role="main">
            <label><input type="radio" name="role[main]" value="s1" checked disabled><span>Shade 1</span></label>
            <label><input type="radio" name="role[main]" value="s2"><span>Shade 2</span></label>
          </fieldset>
          <input type="checkbox" name="pdf" value="1" checked>
          <button type="submit" name="intent" value="match">Match needles</button>
          <button type="submit" name="intent" value="add">Add</button>
        </form>
      </div>
    </div>
    </body></html>"""

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page()
        page.route("http://kit.test/**", lambda route: route.fulfill(status=200, content_type="text/html", body=html))
        page.goto("http://kit.test/kit/test/", wait_until="domcontentloaded")
        page.add_script_tag(content=r"""
            window.__fetches = [];
            window.__submits = [];
            const formEl = document.querySelector('[data-hw-kit-form]');
            formEl.submit = function() {
                const fd = new FormData(formEl);
                const obj = {};
                for (const [k, v] of fd.entries()) obj[k] = v;
                window.__submits.push(obj);
            };
            window.fetch = function(url, opts) {
                const obj = {};
                for (const [k, v] of opts.body.entries()) obj[k] = v;
                const entry = { url, data: obj, aborted: false };
                window.__fetches.push(entry);
                if (opts.signal) opts.signal.addEventListener('abort', () => { entry.aborted = true; });
                return new Promise((resolve) => {
                    entry._resolve = (mediaKey) => resolve({
                        ok: true,
                        text: () => Promise.resolve(
                            '<div data-hw-kit-error-region></div>' +
                            '<div hidden data-hw-kit-shades-sync data-media-key="' + mediaKey + '" data-shades=\'[{"role":"main","hex":"#111111"}]\' data-caption="Shade 1" data-shade-vars=""></div>' +
                            '<form data-hw-kit-form>' +
                            '<input type="hidden" name="size" value="' + (obj.size || 's') + '">' +
                            '<input type="hidden" name="rev" value="2">' +
                            '<a class="hwk__size" href="/kit/test/?size=xl">XL</a>' +
                            '<a class="hwk__size is-current" href="/kit/test/?size=s" aria-current="true">S</a>' +
                            '<a class="hwk__size" href="/kit/test/?size=alt">ALT</a>' +
                            '<label><input type="radio" name="role[main]" value="s1" checked></label>' +
                            '<input type="checkbox" name="pdf" value="1"' + (obj.pdf ? ' checked' : '') + '>' +
                            '<button type="submit" name="intent" value="match">Match needles</button>' +
                            '<button type="submit" name="intent" value="add">Add</button>' +
                            '</form>'
                        ),
                    });
                });
            };
        """)
        page.add_script_tag(content=js_source)

        result = page.evaluate("""async () => {
            // 1. Click Size S while role[main]=s1 is checked+disabled; keep focus on Size S link.
            const sizeS = document.querySelector('a.hwk__size[href*="size=s"]');
            sizeS.focus();
            sizeS.click();
            window.__fetches[0]._resolve('pdfA|g1|z1|sch1');
            await new Promise((r) => setTimeout(r, 30));
            const focusAfterSize = document.activeElement && document.activeElement.getAttribute('href');

            // 2. Click Match needles, then immediately toggle PDF while Match is in flight.
            document.querySelector('button[name="intent"][value="match"]').click();
            const pdf = document.querySelector('input[name="pdf"]');
            pdf.focus();
            pdf.checked = false;
            pdf.dispatchEvent(new Event('change', { bubbles: true }));
            window.__fetches[2]._resolve('pdfA|g1|z1|sch1');
            await new Promise((r) => setTimeout(r, 30));
            const focusAfterPdf = document.activeElement && document.activeElement.getAttribute('name');

            // 3. Click Size ALT which returns a different mediaKey -> triggers full-page fallback POST.
            document.querySelector('a.hwk__size[href*="size=alt"]').click();
            window.__fetches[3]._resolve('pdfB|g2|z2|sch2');
            await new Promise((r) => setTimeout(r, 30));

            return {
                fetches: window.__fetches.map((f) => ({ data: f.data, aborted: f.aborted })),
                submits: window.__submits,
                focusAfterSize,
                focusAfterPdf,
            };
        }""")
        browser.close()

    # 1. Checked+disabled shade s1 preserved when moving XL -> S
    assert result["fetches"][0]["data"]["size"] == "s"
    assert result["fetches"][0]["data"]["role[main]"] == "s1"
    # 2. Focus restored to Size S link after AJAX swap
    assert result["focusAfterSize"] == "/kit/test/?size=s"
    # 3. Rapid PDF toggle after Match needles aborted match request and kept intent=match
    assert result["fetches"][1]["aborted"] is True
    assert result["fetches"][1]["data"]["intent"] == "match"
    assert result["fetches"][2]["data"]["intent"] == "match"
    assert "pdf" not in result["fetches"][2]["data"]
    # 4. Focus restored to PDF checkbox after AJAX swap
    assert result["focusAfterPdf"] == "pdf"
    # 5. Different mediaKey triggered full-page fallback POST with size=alt and role[main]=s1
    assert len(result["submits"]) == 1
    assert result["submits"][0]["size"] == "alt"
    assert result["submits"][0]["role[main]"] == "s1"
    assert result["submits"][0]["intent"] == "recalc"


def test_kit_media_js_round3_match_none_and_focus_fallback_in_chromium() -> None:
    """Prove Round-3/4 P2 fixes in real Chromium using the real index.html.twig classes:
    1. Clicking an already-checked 'None' (value='') while Match needles is in flight cancels pendingMatch.
    2. When Match needles completes and removes the Match button (even with Add disabled), focus moves to
       the matched needle radio inside .hwk__addon-browse instead of dropping to document.body.
    """
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    html = """<!doctype html><html><body>
    <div class="hwk">
      <div data-hw-kit-error-region></div>
      <div class="hwk__layout" data-hw-kit-media-key="pdfA|g1|z1|sch1">
        <div class="hwk__media" data-hw-kit-media data-shades='[]'></div>
        <form class="hwk__form" method="post" action="/kit/test/" data-hw-kit-form data-hw-kit-recalc-url="/kit/test/recalc">
          <input type="hidden" name="size" value="m">
          <section class="hwk__step addons">
            <div class="hwk__addon-actions">
              <button type="submit" name="intent" value="match">Match needles</button>
              <details class="hwk__addon-browse" open>
                <summary class="btn hwk__addon-toggle">Choose add-ons</summary>
                <fieldset class="hwk__role" data-hw-kit-role="needle">
                  <label><input type="radio" name="role[needle]" value="" checked>None</label>
                  <label><input type="radio" name="role[needle]" value="n1">3.5mm</label>
                </fieldset>
              </details>
            </div>
          </section>
          <button type="submit" name="intent" value="add" disabled>Add</button>
        </form>
      </div>
    </div>
    </body></html>"""

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page()
        page.route("http://kit.test/**", lambda route: route.fulfill(status=200, content_type="text/html", body=html))
        page.goto("http://kit.test/kit/test/", wait_until="domcontentloaded")
        page.add_script_tag(content=r"""
            window.__fetches = [];
            window.fetch = function(url, opts) {
                const obj = {};
                for (const [k, v] of opts.body.entries()) obj[k] = v;
                const entry = { url, data: obj, aborted: false };
                window.__fetches.push(entry);
                if (opts.signal) opts.signal.addEventListener('abort', () => { entry.aborted = true; });
                return new Promise((resolve) => {
                    entry._resolve = (omitMatchBtn, detailsOpen = true) => resolve({
                        ok: true,
                        text: () => Promise.resolve(
                            '<div data-hw-kit-error-region></div>' +
                            '<div hidden data-hw-kit-shades-sync data-media-key="pdfA|g1|z1|sch1" data-shades="[]" data-caption="" data-shade-vars=""></div>' +
                            '<form data-hw-kit-form>' +
                            '<input type="hidden" name="size" value="m">' +
                            '<section class="hwk__step addons"><div class="hwk__addon-actions">' +
                            (omitMatchBtn ? '' : '<button type="submit" name="intent" value="match">Match needles</button>') +
                            '<details class="hwk__addon-browse"' + (detailsOpen ? ' open' : '') + '><summary class="btn hwk__addon-toggle">Choose add-ons</summary>' +
                            '<fieldset class="hwk__role" data-hw-kit-role="needle">' +
                            '<label><input type="radio" name="role[needle]" value="">None</label>' +
                            '<label><input type="radio" name="role[needle]" value="n1" checked>3.5mm</label>' +
                            '</fieldset></details></div></section>' +
                            '<button type="submit" name="intent" value="add" disabled>Add</button>' +
                            '</form>'
                        ),
                    });
                });
            };
        """)
        page.add_script_tag(content=js_source)

        # 1. Real user clicks: Match needles -> already-checked None (emits click, no change)
        page.locator('button[name="intent"][value="match"]').click()
        page.locator('input[name="role[needle]"][value=""]').click()
        page.evaluate("window.__fetches[1]._resolve(false, true)")
        page.wait_for_timeout(30)

        # 2. Now n1 is checked; real user clicks: Match needles -> UNCHECKED None -> exactly ONE recalc!
        count_before = page.evaluate("window.__fetches.length")
        page.locator('button[name="intent"][value="match"]').click()
        page.locator('input[name="role[needle]"][value=""]').click()
        count_after = page.evaluate("window.__fetches.length")
        page.evaluate("window.__fetches[window.__fetches.length - 1]._resolve(false, false)")
        page.wait_for_timeout(30)

        # 3. Close details, activate Match needles; response removes Match button while Add is disabled
        page.evaluate("document.querySelector('.hwk__addon-browse').open = false")
        page.locator('button[name="intent"][value="match"]').click()
        page.evaluate("window.__fetches[window.__fetches.length - 1]._resolve(true, false)")
        page.wait_for_timeout(30)

        result = page.evaluate("""() => ({
            fetches: window.__fetches.map((f) => ({ data: f.data, aborted: f.aborted })),
            activeTag: document.activeElement && document.activeElement.tagName,
            activeClass: document.activeElement && document.activeElement.className,
        })""")
        result["uncheckedNoneDelta"] = count_after - count_before
        browser.close()

    assert result["fetches"][0]["aborted"] is True
    assert result["fetches"][0]["data"]["intent"] == "match"
    # Clicking already-checked None cancelled pendingMatch and sent intent=recalc
    assert result["fetches"][1]["data"]["intent"] == "recalc"
    assert result["fetches"][1]["data"]["role[needle]"] == ""
    # Clicking previously unchecked None during Match sent 1 match + 1 recalc (delta == 2, never 3)
    assert result["uncheckedNoneDelta"] == 2
    assert result["fetches"][3]["data"]["intent"] == "recalc"
    # Focus fell back to .hwk__addon-browse summary when details is closed and Add is disabled
    assert result["activeTag"] == "SUMMARY"
    assert "hwk__addon-toggle" in result["activeClass"]


def test_kit_media_js_auto_open_shades_stay_open_after_first_pick_in_chromium() -> None:
    """Owner 11.12: a shade list the server opened by itself (nothing chosen yet) stays open after the
    first pick, though the server no longer marks it open; a list the buyer closed stays closed even
    when the server sends it open again because it still has no shade."""
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")

    def role(key: str, chosen: str) -> str:
        attrs = "" if chosen else " open data-hw-kit-auto-open"
        radios = "".join(
            f'<label><input type="radio" name="role[{key}]" value="{v}"{" checked" if v == chosen else ""}>{v}</label>'
            for v in (f"{key}1", f"{key}2")
        )
        return (
            f'<fieldset class="hwk__role" data-hw-kit-role="{key}"><details class="hwk__browse"{attrs}>'
            f'<summary class="hwk__browse-toggle">Choose {key}</summary>{radios}</details></fieldset>'
        )

    form_open = (
        '<form class="hwk__form" method="post" action="/kit/test/" data-hw-kit-form'
        ' data-hw-kit-recalc-url="/kit/test/recalc">'
    )
    html = (
        '<!doctype html><html><body><div class="hwk"><div data-hw-kit-error-region></div>'
        '<div class="hwk__layout" data-hw-kit-media-key="k"><div class="hwk__media" data-hw-kit-media data-shades="[]"></div>'
        + form_open + '<input type="hidden" name="size" value="m"><i data-gen="0" hidden></i>'
        + role("main", "") + role("contrast", "") + "</form></div></div></body></html>"
    )

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page()
        page.route("http://kit.test/**", lambda route: route.fulfill(status=200, content_type="text/html", body=html))
        page.goto("http://kit.test/kit/test/", wait_until="domcontentloaded")
        page.expose_function(
            "__render",
            lambda gen, main, contrast: (
                '<div data-hw-kit-error-region></div><div hidden data-hw-kit-shades-sync data-media-key="k"'
                ' data-shades="[]" data-caption="" data-shade-vars=""></div>' + form_open
                + f'<input type="hidden" name="size" value="m"><i data-gen="{gen}" hidden></i>'
                + role("main", main) + role("contrast", contrast) + "</form>"
            ),
        )
        page.add_script_tag(content="""
            window.__gen = 0;
            window.fetch = async (url, opts) => {
                window.__gen += 1;
                const body = await window.__render(window.__gen, opts.body.get('role[main]') || '',
                    opts.body.get('role[contrast]') || '');
                return { ok: true, text: () => Promise.resolve(body) };
            };""")
        page.add_script_tag(content=js_source)
        is_open = "(k) => document.querySelector('[data-hw-kit-role=\"' + k + '\"] details').open"

        def wait_gen(n: int) -> None:
            page.wait_for_function(f"document.querySelector('[data-gen]').dataset.gen === '{n}'", timeout=5000)

        # 1. First pick in the self-opened main list: the reply renders it closed, it stays open.
        page.locator('input[name="role[main]"][value="main1"]').click()
        wait_gen(1)
        assert page.evaluate(is_open, "main") is True
        assert page.evaluate("document.querySelector('input[name=\"role[main]\"]:checked').value") == "main1"

        # 2. Buyer closes the still-empty contrast list, then picks another main shade: the reply
        #    sends contrast open again (no shade yet), it stays closed; main stays open.
        page.locator('[data-hw-kit-role="contrast"] summary').click()
        page.locator('input[name="role[main]"][value="main2"]').click()
        wait_gen(2)
        assert page.evaluate(is_open, "contrast") is False
        assert page.evaluate(is_open, "main") is True

        # 3. Buyer closes main (chosen) and reopens contrast to pick in it: main stays closed.
        page.locator('[data-hw-kit-role="main"] summary').click()
        page.locator('[data-hw-kit-role="contrast"] summary').click()
        page.locator('input[name="role[contrast]"][value="contrast1"]').click()
        wait_gen(3)
        assert page.evaluate(is_open, "main") is False
        assert page.evaluate(is_open, "contrast") is True
        browser.close()


def test_kit_recalc_controller_is_gated_and_skips_generic_page_loader() -> None:
    code = (KITS / "src/Storefront/Controller/KitPageController.php").read_text(encoding="utf-8")
    recalc_body = code[code.index("public function recalc(") : code.index("public function previewIndex(")]
    assert "storefrontVisible(" in recalc_body
    assert recalc_body.index("storefrontVisible(") < recalc_body.index("$this->loader->load(")
    assert "genericPageLoader" not in recalc_body
    assert "private, no-store" in recalc_body
    assert "renderBlock('base_content'" in recalc_body
    assert "'XmlHttpRequest' => true" in code[code.index("path: '/kit/{patternKey}/recalc'") : code.index("public function recalc(")]


def test_kit_smooth_ui_thumbs_grid_aspect_ratio_and_img_reuse_in_chromium() -> None:
    """Verify kit-page.css + kit-media.js smoothness fixes in real Chromium:
    1. Thumbnails render as a grid below the main photo with no internal scroll.
    2. Switching tabs (Original / Fit / Colors) keeps form top position invariant at 390px and 1440px (with 20 thumbs & captions).
    3. AJAX recalc applies updated total/shade while reusing loaded form img and syncing its attributes.
    4. Gallery A->B->A race with delayed B decode keeps A displayed.
    5. Photo swap triggers transitionrun and smooth scroll in normal mode, and neither (instant scroll) in prefers-reduced-motion: reduce.
    """
    from playwright.sync_api import sync_playwright

    css_source = (KITS / "src/Resources/public/kit-page.css").read_text(encoding="utf-8")
    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    svg_a = "data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%2210%22 height=%2210%22%3E%3Crect width=%2210%22 height=%2210%22 fill=%22%23889977%22/%3E%3C/svg%3E"
    svg_b = "data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%2210%22 height=%2210%22%3E%3Crect width=%2210%22 height=%2210%22 fill=%22%23aa5544%22/%3E%3C/svg%3E"
    svg_c = "data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%2210%22 height=%2210%22%3E%3Crect width=%2210%22 height=%2210%22 fill=%22%234466aa%22/%3E%3C/svg%3E"
    thumbs_html = "\n".join(
        f'<a class="hwk__thumb-button" href="{svg_b if i == 1 else (svg_c if i == 2 else svg_a)}" data-hw-kit-pic="{i}" data-src="{svg_b if i == 1 else (svg_c if i == 2 else svg_a)}" data-alt="Photo {i}"{" aria-current=\"true\"" if i == 0 else ""}><img src="{svg_b if i == 1 else (svg_c if i == 2 else svg_a)}" alt=""></a>'
        for i in range(20)
    )
    html = f"""<!doctype html><html><head><style>
    .hwk [hidden] {{ display: none !important; }}
    .hwk__layout {{ display: grid; grid-template-columns: minmax(0, 501px) minmax(0, 1fr); gap: 16px; }}
    @media (max-width: 700px) {{ .hwk__layout {{ grid-template-columns: minmax(0, 1fr); }} }}
    .hwk__gallery {{ display: grid; }}
    .hwk__stage, .hwk__fit {{ margin: 0; }}
    .hwk__fit-frame > canvas {{ visibility: visible; }}
    .hwk__scheme {{ height: 620px; }}
    {css_source}
    </style></head><body>
    <div class="hwk">
      <div data-hw-kit-error-region></div>
      <div class="hwk__layout" data-hw-kit-media-key="pdfA|g1|z1|sch1">
        <div class="hwk__media" data-hw-kit-media
             data-try-on='{{"textile":"{svg_a}","yoke":"{svg_a}","zones":"http://kit.test/zones.json","frame":{{"w":10,"h":10}}}}'
             data-shades='[{{"role":"main","hex":"#111111"}},{{"role":"contrast","hex":"#222222"}}]'>
          <div class="hwk__views" hidden data-hw-kit-views>
            <button type="button" data-hw-kit-view="photos" aria-pressed="true" aria-controls="hwk-view-photos">Photos</button>
            <button type="button" data-hw-kit-view="fit" aria-pressed="false" aria-controls="hwk-view-fit">Fit</button>
            <button type="button" data-hw-kit-view="colors" aria-pressed="false" aria-controls="hwk-view-colors">Colors</button>
          </div>
          <div id="hwk-view-photos" class="hwk__view">
            <div class="hwk__gallery has-thumbs" data-hw-kit-gallery>
              <div class="hwk__thumbs">{thumbs_html}</div>
              <figure class="hwk__stage">
                <a class="hwk__photo-link" href="{svg_a}" data-hw-kit-stage>
                  <img class="hwk__photo" src="{svg_a}" alt="Photo 0">
                </a>
              </figure>
            </div>
          </div>
          <div id="hwk-view-fit" class="hwk__view" hidden>
            <figure class="hwk__fit">
              <div class="hwk__fit-frame" data-hw-kit-fit data-mode="original"><img src="{svg_a}" alt=""><canvas width="10" height="10" role="img" aria-label="Try-on canvas"></canvas></div>
              <figcaption><span>01 Cream + 02 Olive</span></figcaption>
            </figure>
            <p class="hwk__disclaimer">Approximate colour preview across multiple lines of explanatory text.</p>
          </div>
          <div id="hwk-view-colors" class="hwk__view" hidden>
            <div data-hw-kit-sketch-wrap>
              <div class="hwk__sketch" data-hw-kit-sketch></div>
              <p class="hwk__disclaimer">Short note.</p>
            </div>
            <figure class="hwk__scheme" data-hw-kit-scheme="test"><svg viewBox="0 0 100 100"></svg></figure>
          </div>
        </div>
        <form class="hwk__form" method="post" action="/kit/test/" data-hw-kit-form data-hw-kit-recalc-url="/kit/test/recalc">
          <input type="hidden" name="size" value="m">
          <span class="hwk__total">120,00 €</span>
          <span class="hwk__chosen-name">01 Cream</span>
          <img class="hwk__form-swatch" src="{svg_a}" alt="Old Swatch" width="40" height="40" data-old="1">
          <button type="button" data-hw-kit-fit-open>Open fit</button>
          <input type="checkbox" name="pdf" value="1" checked>
          <button type="submit" name="intent" value="add">Add</button>
        </form>
      </div>
    </div>
    </body></html>"""

    def _run_scenario(browser, *, width: int, reduced_motion: str) -> dict:
        ctx = browser.new_context(viewport={"width": width, "height": 900}, reduced_motion=reduced_motion)
        page = ctx.new_page()
        page.route("http://kit.test/**", lambda route: route.fulfill(status=200, content_type="text/html", body=html))
        page.goto("http://kit.test/kit/test/", wait_until="load")
        page.add_script_tag(content=f"""
            window.fetch = function(url) {{
                if (String(url).includes('zones.json')) {{
                    return Promise.resolve({{ ok: false, status: 404 }});
                }}
                return Promise.resolve({{
                    ok: true,
                    text: () => Promise.resolve(
                        '<div data-hw-kit-error-region></div>' +
                        '<div hidden data-hw-kit-shades-sync data-media-key="pdfA|g1|z1|sch1" data-shades=\\'[{{"role":"main","hex":"#111111"}},{{"role":"contrast","hex":"#334455"}}]\\' data-caption="01 Cream + 02 Olive" data-shade-vars=""></div>' +
                        '<form data-hw-kit-form>' +
                        '<input type="hidden" name="size" value="m">' +
                        '<span class="hwk__total">109,00 €</span>' +
                        '<span class="hwk__chosen-name">02 Olive</span>' +
                        '<img class="hwk__form-swatch is-updated" src="{svg_a}" alt="New Swatch" width="64" height="64" data-new="1">' +
                        '<button type="button" data-hw-kit-fit-open>Open fit</button>' +
                        '<input type="checkbox" name="pdf" value="1">' +
                        '<button type="submit" name="intent" value="add">Add</button></form>'
                    ),
                }});
            }};
        """)
        page.add_script_tag(content=js_source)

        result = page.evaluate(f"""async () => {{
            const stage = document.querySelector('.hwk__stage');
            const thumbs = document.querySelector('.hwk__thumbs');
            const form = document.querySelector('.hwk__form');
            const stageRect = stage.getBoundingClientRect();
            const thumbsRect = thumbs.getBoundingClientRect();
            const thumbsStyle = getComputedStyle(thumbs);

            const mediaEl = document.querySelector('.hwk__media');
            const measureTab = () => ({{
                formTop: Math.round(form.getBoundingClientRect().top),
                formGap: Math.round(form.getBoundingClientRect().top - thumbs.getBoundingClientRect().bottom),
                mediaGap: Math.round(mediaEl.getBoundingClientRect().bottom - thumbs.getBoundingClientRect().bottom),
            }});

            const tabPhotos = measureTab();
            const hiddenCanvasVis = getComputedStyle(document.querySelector('#hwk-view-fit canvas')).visibility;
            const hiddenFitInert = document.querySelector('#hwk-view-fit').inert;

            document.querySelector('[data-hw-kit-view="fit"]').click();
            const tabFit = measureTab();
            document.querySelector('[data-hw-kit-view="colors"]').click();
            const tabColors = measureTab();
            document.querySelector('[data-hw-kit-view="photos"]').click();
            const tabPhotosBack = measureTab();

            const formTopPhotos = tabPhotos.formTop;
            const formTopFit = tabFit.formTop;
            const formTopColors = tabColors.formTop;
            const formTopPhotosBack = tabPhotosBack.formTop;

            // Scroll behavior on fit-open click
            let scrollBehavior = null;
            const media = document.querySelector('[data-hw-kit-media]');
            const origScroll = media.scrollIntoView.bind(media);
            media.scrollIntoView = (opts) => {{ scrollBehavior = opts && opts.behavior; }};
            document.querySelector('[data-hw-kit-fit-open]').click();
            media.scrollIntoView = origScroll;
            document.querySelector('[data-hw-kit-view="photos"]').click();

            // Photo transitionrun check on A -> B
            const photo = document.querySelector('.hwk__photo');
            let transitionRuns = 0;
            photo.addEventListener('transitionrun', () => {{ transitionRuns += 1; }});
            document.querySelector('[data-hw-kit-pic="1"]').click();
            await new Promise((r) => setTimeout(r, 80));
            document.querySelector('[data-hw-kit-pic="0"]').click();
            await new Promise((r) => setTimeout(r, 80));

            // A -> B -> A race with delayed B decode
            let releaseB;
            const origDecode = Image.prototype.decode;
            Image.prototype.decode = function() {{
                if (this.src === "{svg_b}") {{
                    return new Promise((res) => {{ releaseB = res; }});
                }}
                return Promise.resolve();
            }};
            document.querySelector('[data-hw-kit-pic="1"]').click();
            document.querySelector('[data-hw-kit-pic="0"]').click();
            if (releaseB) releaseB();
            await new Promise((r) => setTimeout(r, 60));
            Image.prototype.decode = origDecode;
            const raceSrc = photo.getAttribute('src');
            const raceHref = document.querySelector('[data-hw-kit-stage]').getAttribute('href');

            // A -> B -> C with delayed C decode: B must not stay dimmed while C is pending
            let releaseC;
            Image.prototype.decode = function() {{
                if (this.src === "{svg_c}") {{
                    return new Promise((res) => {{ releaseC = res; }});
                }}
                return Promise.resolve();
            }};
            document.querySelector('[data-hw-kit-pic="1"]').click();
            await Promise.resolve();
            await Promise.resolve();
            document.querySelector('[data-hw-kit-pic="2"]').click();
            // bounded wait instead of a fixed 40 ms: on a loaded CI runner B can still be
            // fading at 40 ms (PR #2357 job 154721502958, PR #2362 job 154744104400). C stays
            // pending the whole time, so a page that keeps B dimmed fails after the bound.
            for (let t = 0; t < 150; t++) {{
                if (!photo.classList.contains('is-swapping')) break;
                await new Promise((r) => setTimeout(r, 10));
            }}
            const abcDimmedWhilePending = photo.classList.contains('is-swapping');
            // the wait must end with B on stage and C still blocked in decode, not by a fall back to A
            const abcSrcWhilePending = photo.getAttribute('src');
            const abcCStillPending = typeof releaseC === 'function';
            // B really landed (its load handler marks the B thumb current), not just src=B before load
            const abcBLanded = document.querySelector('[data-hw-kit-pic="1"]').getAttribute('aria-current') === 'true';
            if (releaseC) releaseC();
            // wait (bounded) for frame C to land instead of a fixed delay: on a loaded CI
            // runner the load event of C can come after 60 ms (PR #2343, job 153494117654)
            for (let t = 0; t < 300; t++) {{
                if (photo.getAttribute('src') === "{svg_c}" && !photo.classList.contains('is-swapping')) break;
                await new Promise((r) => setTimeout(r, 10));
            }}
            Image.prototype.decode = origDecode;
            const abcFinalSrc = photo.getAttribute('src');
            const abcDimmedAfterC = photo.classList.contains('is-swapping');
            document.querySelector('[data-hw-kit-pic="0"]').click();
            await new Promise((r) => setTimeout(r, 60));

            // AJAX recalc: verify response applied AND img reused with updated attributes
            const mediaImgBefore = document.querySelector('.hwk__photo');
            const formImgBefore = document.querySelector('.hwk__form-swatch');
            const pdf = document.querySelector('input[name="pdf"]');
            pdf.checked = false;
            pdf.dispatchEvent(new Event('change', {{ bubbles: true }}));
            await new Promise((r) => setTimeout(r, 60));
            const formImgAfter = document.querySelector('.hwk__form-swatch');

            return {{
                thumbsBelowStage: thumbsRect.top >= stageRect.bottom - 1,
                thumbsDisplay: thumbsStyle.display,
                thumbsOverflowY: thumbsStyle.overflowY,
                formTopPhotos: Math.round(formTopPhotos),
                formTopFit: Math.round(formTopFit),
                formTopColors: Math.round(formTopColors),
                formTopPhotosBack: Math.round(formTopPhotosBack),
                formGaps: [tabPhotos.formGap, tabFit.formGap, tabColors.formGap, tabPhotosBack.formGap],
                mediaGaps: [tabPhotos.mediaGap, tabFit.mediaGap, tabColors.mediaGap, tabPhotosBack.mediaGap],
                hiddenCanvasVis,
                hiddenFitInert,
                scrollBehavior,
                transitionRuns,
                raceKeptA: raceSrc === "{svg_a}" && raceHref === "{svg_a}",
                abcDimmedWhilePending,
                abcSrcWhilePending,
                abcCStillPending,
                abcBLanded,
                abcFinalIsC: abcFinalSrc === "{svg_c}",
                abcDimmedAfterC,
                totalText: document.querySelector('.hwk__total').textContent.trim(),
                chosenText: document.querySelector('.hwk__chosen-name').textContent.trim(),
                sameMediaImg: document.querySelector('.hwk__photo') === mediaImgBefore,
                sameFormImg: formImgAfter === formImgBefore,
                imgWidth: formImgAfter.getAttribute('width'),
                imgHeight: formImgAfter.getAttribute('height'),
                imgAlt: formImgAfter.getAttribute('alt'),
                imgDataNew: formImgAfter.getAttribute('data-new'),
                imgHasDataOld: formImgAfter.hasAttribute('data-old'),
                imgHasUpdatedClass: formImgAfter.classList.contains('is-updated'),
            }};
        }}""")
        ctx.close()
        return result

    with sync_playwright() as p:
        browser = p.chromium.launch()
        res_1440 = _run_scenario(browser, width=1440, reduced_motion="no-preference")
        res_390 = _run_scenario(browser, width=390, reduced_motion="reduce")
        browser.close()

    for res in (res_1440, res_390):
        assert res["thumbsBelowStage"] is True
        assert res["thumbsDisplay"] == "grid"
        assert res["thumbsOverflowY"] == "visible"
        assert abs(res["formTopPhotos"] - res["formTopFit"]) <= 1
        assert abs(res["formTopPhotos"] - res["formTopColors"]) <= 1
        assert abs(res["formTopPhotos"] - res["formTopPhotosBack"]) <= 1
        assert all(g <= 32 for g in res["mediaGaps"]), res["mediaGaps"]
        assert res["hiddenCanvasVis"] == "hidden"
        assert res["hiddenFitInert"] is True
        assert res["raceKeptA"] is True
        assert res["abcDimmedWhilePending"] is False
        assert res["abcSrcWhilePending"] == svg_b, res["abcSrcWhilePending"]
        assert res["abcCStillPending"] is True
        assert res["abcBLanded"] is True
        assert res["abcFinalIsC"] is True
        assert res["abcDimmedAfterC"] is False
        assert res["totalText"] == "109,00 €"
        assert res["chosenText"] == "02 Olive"
        assert res["sameMediaImg"] is True
        assert res["sameFormImg"] is True
        assert res["imgWidth"] == "64"
        assert res["imgHeight"] == "64"
        assert res["imgAlt"] == "New Swatch"
        assert res["imgDataNew"] == "1"
        assert res["imgHasDataOld"] is False
        assert res["imgHasUpdatedClass"] is True

    assert all(0 <= g <= 32 for g in res_390["formGaps"]), res_390["formGaps"]
    assert res_1440["transitionRuns"] >= 1
    assert res_1440["scrollBehavior"] == "smooth"
    assert res_390["transitionRuns"] == 0
    assert res_390["scrollBehavior"] == "auto"


def test_kit_media_tabs_fit_without_overflow_all_locales_in_chromium() -> None:
    """At 390px the media tab strip fits inside its container without horizontal overflow on all 4 locales."""
    import json
    from playwright.sync_api import sync_playwright

    css_source = (KITS / "src/Resources/public/kit-page.css").read_text(encoding="utf-8")
    snippet_dir = KITS / "src/Resources/snippet"
    locale_tabs = []
    for path in sorted(snippet_dir.glob("storefront.*.json")):
        data = json.loads(path.read_text(encoding="utf-8"))
        media = data["hwKit"]["media"]
        locale_tabs.append((path.stem, [media["original"], media["fit"], media["colors"]]))
    assert len(locale_tabs) == 4

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page(viewport={"width": 390, "height": 800})
        for locale, labels in locale_tabs:
            buttons = "".join(
                f'<button type="button" data-hw-kit-view="v{i}" aria-pressed="{"true" if i == 0 else "false"}">{label}</button>'
                for i, label in enumerate(labels)
            )
            html = f"""<!doctype html><html><head><style>
            * {{ box-sizing: border-box; }}
            body {{ margin: 0; padding: 0 29px; font-family: system-ui, sans-serif; }}
            {css_source}
            </style></head><body>
            <div class="hwk"><div class="hwk__media"><div class="hwk__views" data-hw-kit-views>{buttons}</div></div></div>
            </body></html>"""
            page.set_content(html)
            metrics = page.evaluate("""() => {
                const views = document.querySelector('.hwk__views');
                const btns = [...views.querySelectorAll('button')];
                const heights = btns.map((b) => Math.round(b.getBoundingClientRect().height));
                return {
                    scrollWidth: Math.ceil(views.scrollWidth),
                    clientWidth: Math.floor(views.clientWidth),
                    overflowX: getComputedStyle(views).overflowX,
                    heights,
                };
            }""")
            assert metrics["scrollWidth"] <= metrics["clientWidth"], f"{locale}: {metrics}"
            assert metrics["overflowX"] != "auto", f"{locale}: {metrics}"
            assert max(metrics["heights"]) - min(metrics["heights"]) <= 1, f"{locale}: {metrics}"
        browser.close()


def test_kit_card_text_does_not_promise_needles_until_they_can_be_bought() -> None:
    """PR #2261 acceptance: the kit form offers yarn and the PDF only; the PDF card must not
    promise needles in any locale until a needle option really exists in the kit form."""
    import json

    words = ("спиц", "needle", "nadel", "aiguille")
    for path in sorted((KITS / "src/Resources/snippet").glob("storefront.*.json")):
        text = json.loads(path.read_text(encoding="utf-8"))["hwKit"]["card"]["text"]
        assert not any(w in text.lower() for w in words), f"{path.name}: {text}"
        assert "PDF" in text, f"{path.name}: {text}"


def test_kit_media_keeps_theme_sticky_and_two_tabs_fill_strip_in_chromium() -> None:
    """Review round 3: the plugin CSS must not cancel the theme's sticky media block at >=992px,
    and with two tabs at 390px the strip must not keep the theme's third empty column."""
    from playwright.sync_api import sync_playwright

    css_source = (KITS / "src/Resources/public/kit-page.css").read_text(encoding="utf-8")
    theme_like = """
    .hwk__views { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); }
    @media (min-width: 992px) { .hwk__media { position: sticky; top: 16px; } }
    """
    html = f"""<!doctype html><html><head><style>
    * {{ box-sizing: border-box; }}
    body {{ margin: 0; padding: 0 21px; font-family: system-ui, sans-serif; }}
    {theme_like}
    {css_source}
    </style></head><body>
    <div class="hwk"><div class="hwk__media"><div class="hwk__views" data-hw-kit-views>
    <button type="button" aria-pressed="true">Original</button><button type="button">Scheme</button>
    </div></div></div></body></html>"""
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page(viewport={"width": 1440, "height": 900})
        page.set_content(html)
        assert page.evaluate("getComputedStyle(document.querySelector('.hwk__media')).position") == "sticky"
        page.set_viewport_size({"width": 390, "height": 800})
        assert page.evaluate("getComputedStyle(document.querySelector('.hwk__media')).position") == "relative"
        gap = page.evaluate("""() => {
            const v = document.querySelector('.hwk__views').getBoundingClientRect();
            const b = [...document.querySelectorAll('.hwk__views button')].pop().getBoundingClientRect();
            return Math.round(v.right - b.right);
        }""")
        assert gap <= 1, f"empty space right of the last tab: {gap}px"
        browser.close()


CLOSE_UP_FIT = {"semiprecious"}  # close-up of fabric only: the knit fills the whole frame


def test_kit_photo_tryon_supports_single_color_kits_and_validates_all_kit_fit_assets() -> None:
    """Single-color kits enable photo try-on with >= 1 shade. Every bundled kit-fit/<key>/ carries
    a photo, yoke.png, zones.json and zone masks of the photo's size; a gallery cut-out names its
    source photo and its mask stays on the item (PR #2282 shipped 40 masks painting the background)."""
    import json

    import numpy as np
    from PIL import Image

    tpl = (KITS / "src/Resources/views/storefront/page/kit/index.html.twig").read_text(encoding="utf-8")
    pairs_tpl = (KITS / "src/Resources/views/storefront/page/kit/_tryon_pairs.html.twig").read_text(encoding="utf-8")
    views_tpl = (KITS / "src/Resources/views/storefront/page/kit/_tryon_views.html.twig").read_text(encoding="utf-8")
    tabs_tpl = (KITS / "src/Resources/views/storefront/page/kit/_tryon_tabs.html.twig").read_text(encoding="utf-8")
    js = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    assert "hwkShades|length >= 1" in tpl
    assert "hwkShades|length < 1" in pairs_tpl
    assert "m.mediaId != hwkChosen.product.cover.mediaId" not in tpl
    assert "shades.length < 2" not in js
    assert "shades.length >= 2" not in js
    # The original layer is the bundle's own photo for every kit (the frame the masks were drawn
    # on); a cut-out kit still never gets the drawn pullover.
    assert "hwkGallery|first" not in views_tpl and "kit.gallery|first" not in pairs_tpl
    assert "{% if hwkSchematic or hwkSketch %}" in tabs_tpl and "data-hw-kit-sketch-wrap" not in views_tpl

    fit_root = KITS / "src/Resources/public/kit-fit"
    dirs = sorted(p for p in fit_root.iterdir() if p.is_dir())
    # Only masks checked by overlay on the photo ship (41 on 11.12); a kit without a good mask
    # has no bundle and so no photo try-on tab.
    assert len(dirs) >= 41, f"expected >=41 kit-fit bundles, found {len(dirs)}"
    assert (fit_root / "four-seasons-cardigan" / "zones.json").is_file()
    assert {"semiprecious", "anatomy-socks"} <= {d.name for d in dirs}
    for kdir in dirs:
        meta = json.loads((kdir / "zones.json").read_text(encoding="utf-8"))
        photo = kdir / Path(meta["photo"]).name
        assert photo.is_file(), f"missing photo in {kdir.name}"
        assert (kdir / "yoke.png").is_file(), f"missing yoke.png in {kdir.name}"
        w, h = meta["w"], meta["h"]
        assert w > 0 and h > 0 and meta["zones"], f"invalid zones.json in {kdir.name}"
        with Image.open(photo) as im:
            assert im.size == (w, h), f"photo size mismatch in {kdir.name}"
        cover = np.zeros((h, w))
        for z in meta["zones"]:
            mfile = kdir / Path(z["mask"]).name
            assert mfile.is_file(), f"missing zone mask {mfile}"
            with Image.open(mfile) as mim:
                assert mim.size == (w, h), f"mask size mismatch in {mfile}"
                m = np.asarray(mim.convert("L"), dtype=float) / 255
                # kit-media.js adds the zone weights, so overlapping masks paint their sum.
                cover = np.minimum(cover + m, 1.0)
        if kdir.name in CLOSE_UP_FIT:
            continue  # a knitted close-up: the whole frame is fabric by design
        if "source" not in meta:
            # A worn-garment photo: the garment never fills the frame edges. All zones together
            # (two zones on two different edges are still the wall): a cover that weighs on the
            # top/left/right edge paints the wall, not the knit (#2282: four-seasons-cardigan
            # painted the wall at 72-92%).
            b = max(3, int(0.04 * min(w, h)))
            edges = {"top": cover[:b].mean(), "left": cover[:, :b].mean(), "right": cover[:, -b:].mean()}
            # One edge may be the garment cropped by the frame (anina-hat: the hat runs off
            # the left edge); the wall touches two or three.
            painted = [e for e, v in edges.items() if v > 0.10]
            assert len(painted) <= 1, f"{kdir.name} mask paints the background: {edges}"
            assert cover.mean() <= 0.60, f"{kdir.name} masks cover {cover.mean():.0%} of the photo"
            continue
        source = meta.get("source") or {}
        pos = source.get("galleryPosition")
        assert type(pos) is int and pos >= 1, f"{kdir.name}: no source photo recorded (1-based galleryPosition)"
        # The frame border is backdrop, not the item: it must stay unpainted.
        border = np.concatenate([cover[:6].ravel(), cover[-6:].ravel(), cover[:, :6].ravel(), cover[:, -6:].ravel()])
        assert border.mean() < 0.05, f"{kdir.name}: mask paints the frame border ({border.mean():.2f})"
        assert 0.05 <= cover.mean() <= 0.85, f"{kdir.name}: mask covers {cover.mean():.0%} of the frame"


_RENDER_TRYON_PHP = r"""<?php
require $argv[1];
$views = $argv[2];
$tryOn = json_decode($argv[3], true);
$twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader($views), ['strict_variables' => false]);
foreach (['trans', 'sw_sanitize', 'sw_encode_media_url'] as $f) {
    $twig->addFilter(new \Twig\TwigFilter($f, static fn ($v) => (string) $v, ['is_safe' => ['html']]));
}
$twig->addFunction(new \Twig\TwigFunction('asset', static fn (string $p): string => '/' . $p));
$twig->addFunction(new \Twig\TwigFunction('path', static fn (string $r, array $q = []): string => '/' . $r));
$ctx = ['hwkViews' => true, 'hwkTryOn' => $tryOn, 'hwkTryOnReady' => $tryOn, 'hwkSchematic' => null,
    'hwkSketch' => null, 'hwkGallery' => [['thumbnails' => [], 'translated' => ['alt' => 'cover']]],
    'kit' => ['gallery' => [['thumbnails' => []]], 'presets' => []], 'hwkShades' => [['role' => 'main']],
    'hwkCaption' => 'Lavender', 'patternName' => 'Anatomy socks', 'hwkShadeVars' => '', 'hwkSchemeHtml' => ''];
foreach (['_tryon_tabs', '_tryon_views', '_tryon_pairs'] as $t) {
    echo $twig->render($t . '.html.twig', $ctx);
}
"""


_RENDER_KIT_PAGE_PHP = r"""<?php
require $argv[1];
$views = $argv[2];
$read = static fn (string $p): string => str_replace(['sw_extends', 'sw_include'], ['extends', 'include'], file_get_contents($p));
$templates = ['@Storefront/storefront/base.html.twig' => '{% block base_content %}{% endblock %}'];
foreach (glob($views . '/storefront/page/kit/*.html.twig') as $f) {
    $templates['@HollywoolKnittingKits/storefront/page/kit/' . basename($f)] = $read($f);
}
$twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader($templates), ['strict_variables' => false]);
foreach (['trans', 'sw_sanitize', 'sw_encode_media_url', 'currency'] as $f) {
    $twig->addFilter(new \Twig\TwigFilter($f, static fn ($v) => is_scalar($v) ? (string) $v : '', ['is_safe' => ['html']]));
}
foreach (['asset' => static fn (string $p): string => '/' . $p, 'path' => static fn (string $r, array $q = []): string => '/' . $r,
    'seoUrl' => static fn ($r, $q = []) => '/' . $r, 'config' => static fn ($n) => null, 'theme_config' => static fn ($n) => null,
    'hollywool_shipping_estimate_weight' => static fn ($v = null) => null] as $n => $fn) {
    $twig->addFunction(new \Twig\TwigFunction($n, $fn));
}
echo $twig->render('@HollywoolKnittingKits/storefront/page/kit/index.html.twig', ['kit' => json_decode($argv[3], true), 'patternName' => 'Crystal']);
"""

def test_cut_out_kit_renders_two_tabs_and_recolours_only_the_item_in_chromium(tmp_path) -> None:
    """anatomy-socks (a gallery cut-out): the real partials render with Twig, kit-media.js shows
    Original + Colours on the photo (no pullover tab), the original is the cut-out photo itself,
    and choosing a shade changes the sock while the white backdrop stays as it was."""
    import shutil

    from playwright.sync_api import sync_playwright

    if not shutil.which("php"):
        pytest.skip("php is not installed")
    sys_path = KITS / "src/Kit/KitPresentation.php"
    fit = KITS / "src/Resources/public/kit-fit"
    php_try_on = subprocess.run(
        ["php", "-r", f"require '{sys_path}'; echo json_encode(\\Hollywool\\KnittingKits\\Kit\\KitPresentation::tryOnFromDisk('anatomy-socks', '{fit}'));"],
        check=True, capture_output=True, text=True,
    ).stdout
    try_on = json.loads(php_try_on)
    assert try_on["ownPhoto"] is True and try_on["textile"] == "anatomy-socks/textile.webp"
    script = tmp_path / "render.php"
    script.write_text(_RENDER_TRYON_PHP, encoding="utf-8")
    views = KITS / "src/Resources/views/storefront/page/kit"
    partials = subprocess.run(
        ["php", str(script), str(ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"), str(views), php_try_on],
        check=True, capture_output=True, text=True,
    ).stdout
    own = 'src="/bundles/hollywoolknittingkits/kit-fit/anatomy-socks/textile.webp"'
    frames = re.findall(r"<div class=\"hwk__fit-frame\".*?<img ([^>]*)>", partials, re.S)
    assert len(frames) == 2 and all(own in f for f in frames), frames  # tab and phone sample alike
    assert 'data-hw-kit-view="colors"' not in partials and "hwk-view-colors" not in partials

    bundle = "/bundles/hollywoolknittingkits/kit-fit/"
    data_try_on = json.dumps({
        "textile": bundle + try_on["textile"], "yoke": bundle + try_on["yoke"], "zones": bundle + try_on["zones"],
        "frame": try_on["frame"], "design": try_on["design"], "yokePath": try_on["yokePath"],
    })
    shades = json.dumps([{"role": "main", "hex": "#7a1f2b", "name": "Wine"}])
    from html import escape

    html = (
        '<!doctype html><html><body><div class="hwk"><div class="hwk__media" data-hw-kit-media '
        f'data-try-on="{escape(data_try_on)}" data-shades="{escape(shades)}">{partials}</div></div></body></html>'
    )
    js = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    errors: list[str] = []
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page(viewport={"width": 390, "height": 900})
        page.on("pageerror", lambda e: errors.append(str(e)))

        def serve(route):
            name = route.request.url.split(bundle, 1)[1]
            route.fulfill(path=str(fit / name))

        page.route(f"**{bundle}**", serve)
        page.route("http://kit.test/", lambda r: r.fulfill(body=html, content_type="text/html"))
        page.goto("http://kit.test/")
        page.add_script_tag(content=js)
        labels = page.evaluate("[...document.querySelectorAll('[data-hw-kit-view]')].filter(b => !b.hidden).map(b => b.dataset.hwKitView)")
        assert labels == ["photos", "fit"], labels
        page.click('[data-hw-kit-view="fit"]')
        page.wait_for_function("document.querySelector('#hwk-view-fit [data-hw-kit-fit]').dataset.mode === 'selected'", timeout=15000)
        w, h = try_on["frame"]["w"], try_on["frame"]["h"]
        sock, backdrop = page.evaluate(f"""async () => {{
            const c = document.querySelector('#hwk-view-fit canvas');
            const img = new Image(); img.src = '{bundle}{try_on["textile"]}'; await img.decode();
            const o = document.createElement('canvas'); o.width = {w}; o.height = {h};
            const ox = o.getContext('2d'); ox.drawImage(img, 0, 0);
            const nx = c.getContext('2d');
            const at = (ctx, x, y) => [...ctx.getImageData(x, y, 1, 1).data].slice(0, 3);
            const diff = (x, y) => Math.max(...at(ox, x, y).map((v, i) => Math.abs(v - at(nx, x, y)[i])));
            const edge = [[8, 8], [{w} - 9, 8], [8, {h} - 9], [{w} - 9, {h} - 9], [{w} / 2, 8], [8, {h} / 2]];
            return [diff({w // 2 - 20}, {h // 2}), Math.max(...edge.map(([x, y]) => diff(x, y)))];
        }}""")
        # "Original" shows the photo; pressed again, the recolour comes back.
        page.click('#hwk-view-fit [data-hw-kit-compare]')
        assert page.evaluate("document.querySelector('#hwk-view-fit [data-hw-kit-fit]').dataset.mode") == "original"
        page.click('#hwk-view-fit [data-hw-kit-compare]')
        page.wait_for_function("document.querySelector('#hwk-view-fit [data-hw-kit-fit]').dataset.mode === 'selected'", timeout=15000)

        # Race: "Original" pressed while the masks still load must stay on the photo,
        # on the phone and on the desktop width (#2282 review, 11.12).
        for width in (390, 1440):
            slow = browser.new_page(viewport={"width": width, "height": 900})
            slow.on("pageerror", lambda e: errors.append(str(e)))
            held: list = []
            slow.route(f"**{bundle}**", lambda r: held.append(r) if r.request.url.endswith("zones.json") else serve(r))
            slow.route("http://kit.test/", lambda r: r.fulfill(body=html, content_type="text/html"))
            slow.goto("http://kit.test/")
            slow.add_script_tag(content=js)
            slow.click('[data-hw-kit-view="fit"]')
            slow.wait_for_function("document.querySelector('#hwk-view-fit [data-hw-kit-fit]').dataset.mode === 'pending'", timeout=15000)
            slow.click('#hwk-view-fit [data-hw-kit-compare]')
            assert held, "zones.json was not requested"
            for r in held:
                serve(r)
            slow.wait_for_timeout(1500)
            modes = slow.evaluate("[...document.querySelectorAll('[data-hw-kit-fit]')].map(b => b.dataset.mode)")
            assert set(modes) == {"original"}, modes

        # Same, but the masks fail to load: the buyer still sees the photo, not an error.
        broken = browser.new_page(viewport={"width": 390, "height": 900})
        stuck: list = []
        broken.route(f"**{bundle}**", lambda r: stuck.append(r) if r.request.url.endswith("zones.json") else serve(r))
        broken.route("http://kit.test/", lambda r: r.fulfill(body=html, content_type="text/html"))
        broken.goto("http://kit.test/")
        broken.add_script_tag(content=js)
        broken.click('[data-hw-kit-view="fit"]')
        broken.wait_for_function("document.querySelector('#hwk-view-fit [data-hw-kit-fit]').dataset.mode === 'pending'", timeout=15000)
        broken.click('#hwk-view-fit [data-hw-kit-compare]')
        assert stuck, "zones.json was not requested"
        for r in stuck:
            r.abort()
        broken.wait_for_timeout(1500)
        modes = broken.evaluate("[...document.querySelectorAll('[data-hw-kit-fit]')].map(b => b.dataset.mode)")
        assert set(modes) == {"original"}, modes
        browser.close()
    assert not errors, errors
    assert sock > 40, f"the sock did not change colour (max channel diff {sock})"
    assert backdrop <= 3, f"the white backdrop was repainted (max channel diff {backdrop})"


def test_five_zone_kit_recolours_its_fifth_zone_through_the_page_in_chromium(tmp_path) -> None:
    """Crystal (five yarn zones) through the real page path: ready() fetches zones.json and the mask
    PNGs and packs them into two RGBA layers, the WebGL2 shader recolours, and a pixel owned only by
    the fifth zone (contrast_4) changes at 390 and 1440 while the background stays. Nine zones are
    refused, not half painted (#2282 review, 11.12)."""
    import shutil

    import numpy as np
    from PIL import Image
    from playwright.sync_api import sync_playwright

    if not shutil.which("php"):
        pytest.skip("php is not installed")
    fit = KITS / "src/Resources/public/kit-fit"
    php_try_on = subprocess.run(
        ["php", "-r", f"require '{KITS / 'src/Kit/KitPresentation.php'}'; echo json_encode(\\Hollywool\\KnittingKits\\Kit\\KitPresentation::tryOnFromDisk('crystal', '{fit}'));"],
        check=True, capture_output=True, text=True,
    ).stdout
    try_on = json.loads(php_try_on)
    meta = json.loads((fit / "crystal/zones.json").read_text(encoding="utf-8"))
    roles = [z["role"] for z in meta["zones"]]
    assert roles == ["main", "contrast_1", "contrast_2", "contrast_3", "contrast_4"], roles
    masks = {z["role"]: np.asarray(Image.open(fit / "crystal" / Path(z["mask"]).name), dtype=np.int64) for z in meta["zones"]}
    others = sum(masks[r] for r in roles[:4])
    ys, xs = np.nonzero((masks["contrast_4"] == 255) & (others == 0))
    assert len(ys) > 100, "crystal has pixels owned only by its fifth zone"
    picks = [(int(xs[i]), int(ys[i])) for i in np.linspace(0, len(ys) - 1, 24).astype(int)]
    bys, bxs = np.nonzero(sum(masks.values()) == 0)
    background = [(int(bxs[i]), int(bys[i])) for i in np.linspace(0, len(bys) - 1, 24).astype(int)]

    # The whole kit page (index.html.twig on a stub base layout), not hand-made markup: the
    # template itself decides whether the try-on tab and data-try-on appear (it needs a gallery
    # photo and tryOn.zones from the loader) and builds data-shades from the chosen variants.
    def kit_page(gallery: list) -> str:
        # The first four roles keep their own colour; only the fifth gets a far shade (bright blue).
        labs = [z["mean"] for z in meta["zones"][:4]] + [[0.55, -0.05, -0.15]]
        roles_ = [
            {"key": role, "kind": "yarn", "options": [{"selected": True, "hex": "#888888", "product": {
                "options": [{"translated": {"name": f"10{i} {role}"}}],
                "translated": {"name": role, "customFields": {"hollywool_shade_oklab": lab}}}}]}
            for i, (role, lab) in enumerate(zip(roles, labs))
        ]
        kit = {"presentation": {"tryOn": try_on}, "gallery": gallery, "roles": roles_}
        script = tmp_path / "kit_page.php"
        script.write_text(_RENDER_KIT_PAGE_PHP, encoding="utf-8")
        return subprocess.run(
            ["php", str(script), str(ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"), str(KITS / "src/Resources/views"), json.dumps(kit)],
            check=True, capture_output=True, text=True,
        ).stdout

    # Without a gallery photo the page offers no try-on at all (the clean stand's Crystal before
    # the seeder borrowed a photo): the test below would otherwise prove a tab nobody sees.
    bare = kit_page([])
    assert "data-try-on" not in bare and 'data-hw-kit-view="fit"' not in bare
    html = "<!doctype html><html><body>" + kit_page([{"thumbnails": [], "translated": {"alt": "cover"}}]) + "</body></html>"
    assert "data-try-on" in html and 'data-hw-kit-view="fit"' in html
    bundle = "/bundles/hollywoolknittingkits/kit-fit/"
    js = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    nine = json.dumps({**meta, "zones": meta["zones"] + meta["zones"][:4]})
    errors: list[str] = []
    w, h = try_on["frame"]["w"], try_on["frame"]["h"]
    probe = f"""async (pts) => {{
        const c = document.querySelector('#hwk-view-fit canvas');
        const img = new Image(); img.src = '{bundle}{try_on["textile"]}'; await img.decode();
        const o = document.createElement('canvas'); o.width = {w}; o.height = {h};
        const ox = o.getContext('2d'); ox.drawImage(img, 0, 0);
        const nx = c.getContext('2d');
        const at = (ctx, x, y) => [...ctx.getImageData(x, y, 1, 1).data].slice(0, 3);
        return pts.map(([x, y]) => Math.max(...at(ox, x, y).map((v, i) => Math.abs(v - at(nx, x, y)[i]))));
    }}"""
    with sync_playwright() as p:
        browser = p.chromium.launch()

        def page_for(width: int, zones_body: str | None = None):
            page = browser.new_page(viewport={"width": width, "height": 900})
            page.on("pageerror", lambda e: errors.append(str(e)))

            def serve(route):
                name = route.request.url.split(bundle, 1)[1]
                if zones_body is not None and name.endswith("zones.json"):
                    route.fulfill(body=zones_body, content_type="application/json")
                else:
                    route.fulfill(path=str(fit / name))

            page.route(f"**{bundle}**", serve)
            page.route("http://kit.test/", lambda r: r.fulfill(body=html, content_type="text/html"))
            page.goto("http://kit.test/")
            page.add_script_tag(content=js)
            page.click('[data-hw-kit-view="fit"]')
            return page

        for width in (390, 1440):
            page = page_for(width)
            page.wait_for_function("document.querySelector('#hwk-view-fit [data-hw-kit-fit]').dataset.mode === 'selected'", timeout=20000)
            assert page.evaluate("document.querySelector('[data-hw-kit-media]').dataset.tryOnPath") == "webgl2"
            fifth = page.evaluate(probe, picks)
            still = page.evaluate(probe, background)
            assert min(fifth) > 40, f"{width}px: fifth-zone pixels did not change colour {fifth}"
            assert max(still) <= 3, f"{width}px: background was repainted {still}"
            page.close()

        refused = page_for(390, nine)
        refused.wait_for_function("document.querySelector('#hwk-view-fit [data-hw-kit-fit]').dataset.mode === 'error'", timeout=20000)
        browser.close()
    assert not errors, errors


def test_colours_tab_shows_the_garment_instead_of_the_schematic_only_without_a_try_on(tmp_path) -> None:
    """Owner (#2281, 11.12): the colours tab shows the garment itself, like the Semiprecious
    sketch, without lengths or the size table. The schematic stays only for kits with no sketch."""
    import shutil

    if not shutil.which("php"):
        pytest.skip("php is not installed")
    script = tmp_path / "kit_page.php"
    script.write_text(_RENDER_KIT_PAGE_PHP, encoding="utf-8")

    def colours_tab(kit: dict) -> str:
        page = subprocess.run(
            ["php", str(script), str(ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"), str(KITS / "src/Resources/views"), json.dumps(kit)],
            check=True, capture_output=True, text=True,
        ).stdout
        return page[page.index('id="hwk-view-colors"'):]  # the tab is the last place hwkSchemeHtml goes

    base = {"gallery": [{"thumbnails": [], "translated": {"alt": "cover"}}], "roles": [], "presentation": {},
            "schematic": {"key": "aki", "svg": '<svg id="measured-schematic"></svg>'}}
    with_sketch = colours_tab({**base, "sketch": {"key": "aki", "svg": '<svg id="garment-sketch"></svg>'}})
    assert "garment-sketch" in with_sketch and "measured-schematic" not in with_sketch
    without = colours_tab(base)
    assert "measured-schematic" in without and "garment-sketch" not in without
    # A kit with a photo try-on (Crystal, Four Seasons) keeps its schematic: nowhere else on the
    # page shows its lengths and size table.
    fit = KITS / "src/Resources/public/kit-fit"
    try_on = json.loads(subprocess.run(
        ["php", "-r", f"require '{KITS / 'src/Kit/KitPresentation.php'}'; echo json_encode(\\Hollywool\\KnittingKits\\Kit\\KitPresentation::tryOnFromDisk('crystal', '{fit}'));"],
        check=True, capture_output=True, text=True,
    ).stdout)
    tried = colours_tab({**base, "presentation": {"tryOn": try_on}, "sketch": {"key": "crystal", "svg": '<svg id="garment-sketch"></svg>'}})
    assert "garment-sketch" in tried and "measured-schematic" in tried
    # Aki, the traced-sketch pilot, has its own try-on bundle too: its size table stays.
    aki = subprocess.run(
        ["php", "-r", f"require '{KITS / 'src/Kit/KitPresentation.php'}'; echo json_encode(\\Hollywool\\KnittingKits\\Kit\\KitPresentation::tryOnFromDisk('aki', '{fit}'));"],
        check=True, capture_output=True, text=True,
    ).stdout
    aki_page = colours_tab({**base, "presentation": {"tryOn": json.loads(aki)}, "sketch": {"key": "aki", "svg": '<svg id="garment-sketch"></svg>'}})
    assert "garment-sketch" in aki_page and "measured-schematic" in aki_page


def test_compare_with_original_shows_the_frame_that_was_recoloured(tmp_path) -> None:
    """Owner 11.12: on Crystal "Compare with the original" showed the first gallery photo (another
    shot) while the recolour used the bundle photo. Every kit with a try-on bundle, cut-out or
    not, shows the bundle's own photo in both try-on frames (media tab and phone sample)."""
    import re
    import shutil

    if not shutil.which("php"):
        pytest.skip("php is not installed")
    script = tmp_path / "kit_page.php"
    script.write_text(_RENDER_KIT_PAGE_PHP, encoding="utf-8")
    fit = KITS / "src/Resources/public/kit-fit"
    gallery = [{"thumbnails": [{"width": 800, "url": "/media/gallery-first-800.jpg"}], "translated": {"alt": "cover"}}]
    keys = sorted(p.name for p in fit.iterdir() if (p / "zones.json").is_file())
    assert {"crystal", "anatomy-socks", "aki"} <= set(keys)
    for key in keys:
        try_on = json.loads(subprocess.run(
            ["php", "-r", f"require '{KITS / 'src/Kit/KitPresentation.php'}'; echo json_encode(\\Hollywool\\KnittingKits\\Kit\\KitPresentation::tryOnFromDisk('{key}', '{fit}'));"],
            check=True, capture_output=True, text=True,
        ).stdout)
        roles = [{"key": "main", "kind": "yarn", "options": [{"selected": True, "hex": "#888888", "product": {
            "options": [{"translated": {"name": "10 Shade"}}], "translated": {"name": "Shade", "customFields": {}}}}]}]
        kit = {"presentation": {"tryOn": try_on}, "gallery": gallery, "roles": roles}
        page = subprocess.run(
            ["php", str(script), str(ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"), str(KITS / "src/Resources/views"), json.dumps(kit)],
            check=True, capture_output=True, text=True,
        ).stdout
        frames = re.findall(r'data-hw-kit-fit data-mode="original">\s*(?:\{#.*?#\}\s*)?<img src="([^"]+)"', page, re.S)
        assert len(frames) == 2, f"{key}: expected the media and phone try-on frames, got {frames}"
        want = "/bundles/hollywoolknittingkits/kit-fit/" + try_on["textile"]
        assert frames == [want, want], f"{key}: original layer is not the recoloured frame: {frames}"


def test_colours_tab_appears_only_with_the_items_own_drawing(tmp_path) -> None:
    """Owner 11.12: the Anina hat page showed a generic sweater on "Colours on the sketch". A kit
    with a photo try-on but no sketch or schematic of its own gets no colours tab at all; a kit
    with its own sketch (Crystal) keeps it."""
    import shutil

    if not shutil.which("php"):
        pytest.skip("php is not installed")
    script = tmp_path / "kit_page.php"
    script.write_text(_RENDER_KIT_PAGE_PHP, encoding="utf-8")
    fit = KITS / "src/Resources/public/kit-fit"

    def page(key: str, sketch: dict | None) -> str:
        try_on = json.loads(subprocess.run(
            ["php", "-r", f"require '{KITS / 'src/Kit/KitPresentation.php'}'; echo json_encode(\\Hollywool\\KnittingKits\\Kit\\KitPresentation::tryOnFromDisk('{key}', '{fit}'));"],
            check=True, capture_output=True, text=True,
        ).stdout)
        kit = {"presentation": {"tryOn": try_on}, "gallery": [{"thumbnails": [], "translated": {"alt": "cover"}}], "roles": [], "sketch": sketch}
        return subprocess.run(
            ["php", str(script), str(ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"), str(KITS / "src/Resources/views"), json.dumps(kit)],
            check=True, capture_output=True, text=True,
        ).stdout

    anina = page("anina-hat", None)
    assert 'data-hw-kit-view="fit"' in anina
    assert 'data-hw-kit-view="colors"' not in anina and 'id="hwk-view-colors"' not in anina
    crystal = page("crystal", {"key": "crystal", "svg": '<svg id="crystal-sketch"></svg>'})
    assert 'data-hw-kit-view="colors"' in crystal and "crystal-sketch" in crystal


SEMIPRECIOUS_SKETCH_SHA256 = "510f87c4611966620c1ec05b3469abee6300a3d941fc53b50bad1978c35e56df"
SEMIPRECIOUS_YOKE_SHA256 = "4c1ffa2a38a309ee9c776a0775eb1e0a4a75cc02f10adff89dde8a6d4cecdbe1"


def test_semiprecious_reference_keeps_its_recolourable_sketch() -> None:
    """#2289 dropped the generic pullover drawing and with it the sketch tab of Semiprecious, the
    owner's reference kit. Its drawing is its own file, pinned by hash together with the yoke mask:
    an edit to the reference is deliberate and checked by eye next to the photo and the chart.
    Owner 18.12: the Figma sweater (size II) with the yoke drawn tier by tier from the chart, 28 motifs
    in every tier, replaced the earlier frozen drawing."""
    import hashlib

    resources = KITS / "src/Resources"
    svg = resources / "kit-sketches/semiprecious.en.svg"
    assert hashlib.sha256(svg.read_bytes()).hexdigest() == SEMIPRECIOUS_SKETCH_SHA256
    yoke = resources / "public/kit-fit/semiprecious/yoke.png"
    assert hashlib.sha256(yoke.read_bytes()).hexdigest() == SEMIPRECIOUS_YOKE_SHA256
    import shutil

    if shutil.which("php"):
        found = subprocess.run(
            ["php", "-r", f"require '{KITS / 'src/Kit/SchematicLibrary.php'}'; require '{KITS / 'src/Kit/KitSketchLibrary.php'}'; $s = (new \\Hollywool\\KnittingKits\\Kit\\KitSketchLibrary())->find('semiprecious'); echo $s === null ? 'none' : hash('sha256', $s['svg']);"],
            check=True, capture_output=True, text=True,
        ).stdout
        assert found == SEMIPRECIOUS_SKETCH_SHA256, "the page loads exactly this file as the kit's own sketch"


def test_kit_gallery_dead_frames_in_real_chromium() -> None:
    """Codex #2336 rounds 2-6, in a real browser: a frame whose every address 404s never repaints the
    caption or markers; an arrow walks past it to the next live frame; a dead srcset falls back to
    the plain 600w photo."""
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    png = bytes.fromhex(
        "89504e470d0a1a0a0000000d49484452000000010000000108060000001f"
        "15c4890000000d49444154789c63606060f80f00010401005fe5c34b0000000049454e44ae426082"
    )  # a valid 1x1 PNG (CRCs checked)
    pic = ('<a href="{o}" data-hw-kit-pic="{i}" data-src="{o}" data-stage-src="{s}" '
           'data-stage-srcset="{ss}" data-alt="Alt {n}" data-label="Pic {n}">{n}</a>')
    html = ("""<!doctype html><html><body><div class="hwk"><div data-hw-kit-gallery>"""
            + pic.format(i=0, n=1, o="/img/ok-1.png", s="/img/ok-1s.png", ss="")
            + pic.format(i=1, n=2, o="/img/bad-2.png", s="/img/bad-2s.png", ss="/img/bad-2w.png 1200w")
            + pic.format(i=2, n=3, o="/img/ok-3.png", s="/img/ok-3s.png", ss="/img/bad-3w.png 1200w")
            + """<a data-hw-kit-stage href="/img/ok-1.png"><img src="/img/ok-1s.png" alt="Alt 1" sizes="100px"></a>
            <button type="button" data-hw-kit-step="-1" disabled>prev</button>
            <span data-hw-kit-caption data-template="%label% %n%/%count%">Pic 1 1/3</span>
            <button type="button" data-hw-kit-step="1">next</button>
            </div></div></body></html>""")

    def serve(route) -> None:
        url = route.request.url
        if "/img/" in url:
            if "/img/ok-" in url:
                route.fulfill(status=200, content_type="image/png", body=png)
            else:
                route.fulfill(status=404, content_type="text/plain", body="gone")
        else:
            route.fulfill(status=200, content_type="text/html", body=html)

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page()
        page.route("http://kit.test/**", serve)
        page.goto("http://kit.test/kit/test/", wait_until="load")
        page.add_script_tag(content=js_source)
        caption = page.locator("[data-hw-kit-caption]")
        stage_img = page.locator("[data-hw-kit-stage] img")
        # A direct click on the dead frame: nothing around the photo changes, the photo stays.
        page.locator("[data-hw-kit-pic='1']").click()
        page.wait_for_timeout(800)
        assert caption.text_content() == "Pic 1 1/3"
        assert stage_img.get_attribute("src").endswith("/img/ok-1s.png")
        assert page.locator("[data-hw-kit-pic='1']").get_attribute("aria-current") is None
        # The arrow walks past the dead frame to frame 3; its dead srcset falls back to 600w.
        page.locator("[data-hw-kit-step='1']").click()
        page.wait_for_function("document.querySelector('[data-hw-kit-caption]').textContent === 'Pic 3 3/3'", timeout=5000)
        assert stage_img.get_attribute("src").endswith("/img/ok-3s.png")
        assert stage_img.get_attribute("srcset") is None
        assert page.locator("[data-hw-kit-pic='2']").get_attribute("aria-current") == "true"
        assert page.locator("[data-hw-kit-stage]").get_attribute("href") == "/img/ok-3.png"
        assert page.locator("[data-hw-kit-step='1']").is_disabled()
        # Back: the arrow skips the dead frame 2 again and lands on frame 1.
        page.locator("[data-hw-kit-step='-1']").click()
        page.wait_for_function("document.querySelector('[data-hw-kit-caption]').textContent === 'Pic 1 1/3'", timeout=5000)
        assert stage_img.get_attribute("src").endswith("/img/ok-1s.png")
        browser.close()


def test_kit_gallery_broken_first_frame_recovers_during_an_early_click_in_real_chromium() -> None:
    """Codex #2336 round 7: the server-rendered first frame has a dead srcset; the buyer clicks a dead
    frame at once. The first frame still falls back to its live 600w photo and stays captioned."""
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    png = bytes.fromhex(
        "89504e470d0a1a0a0000000d49484452000000010000000108060000001f"
        "15c4890000000d49444154789c63606060f80f00010401005fe5c34b0000000049454e44ae426082"
    )  # a valid 1x1 PNG (CRCs checked)
    pic = ('<a href="{o}" data-hw-kit-pic="{i}" data-src="{o}" data-stage-src="{s}" '
           'data-stage-srcset="{ss}" data-alt="Alt {n}" data-label="Pic {n}">{n}</a>')
    html = ("""<!doctype html><html><body><div class="hwk"><div data-hw-kit-gallery>"""
            + pic.format(i=0, n=1, o="/img/ok-1.png", s="/img/ok-1s.png", ss="/img/bad-1w.png 1200w")
            + pic.format(i=1, n=2, o="/img/bad-2.png", s="/img/bad-2s.png", ss="")
            + """<a data-hw-kit-stage href="/img/ok-1.png"><img src="/img/ok-1s.png" srcset="/img/bad-1w.png 1200w" alt="Alt 1" sizes="100px"></a>
            <button type="button" data-hw-kit-step="-1" disabled>prev</button>
            <span data-hw-kit-caption data-template="%label% %n%/%count%">Pic 1 1/2</span>
            <button type="button" data-hw-kit-step="1">next</button>
            </div></div></body></html>""")

    def serve(route) -> None:
        url = route.request.url
        if "/img/ok-" in url:
            route.fulfill(status=200, content_type="image/png", body=png)
        elif "/img/" in url:
            route.fulfill(status=404, content_type="text/plain", body="gone")
        else:
            route.fulfill(status=200, content_type="text/html", body=html)

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page()
        page.route("http://kit.test/**", serve)
        page.goto("http://kit.test/kit/test/", wait_until="load")
        page.add_script_tag(content=js_source)
        page.locator("[data-hw-kit-pic='1']").click()
        page.wait_for_function(
            "(() => { const i = document.querySelector('[data-hw-kit-stage] img'); return i.complete && i.naturalWidth > 0; })()",
            timeout=5000,
        )
        stage_img = page.locator("[data-hw-kit-stage] img")
        assert stage_img.get_attribute("src").endswith("/img/ok-1s.png")
        assert page.locator("[data-hw-kit-caption]").text_content() == "Pic 1 1/2"
        assert page.locator("[data-hw-kit-pic='1']").get_attribute("aria-current") is None
        browser.close()


def _gallery_page_html(pics: list[tuple[str, str, str]], first_srcset: str = "") -> str:
    """A minimal kit gallery: pics are (original, stage src, stage srcset); the stage shows the first."""
    pic = ('<a href="{o}" data-hw-kit-pic="{i}" data-src="{o}" data-stage-src="{s}" '
           'data-stage-srcset="{ss}" data-alt="Alt {n}" data-label="Pic {n}">{n}</a>')
    thumbs = "".join(pic.format(i=i, n=i + 1, o=o, s=s, ss=ss) for i, (o, s, ss) in enumerate(pics)) if len(pics) > 1 else ""
    o, s, _ = pics[0]
    srcset = f' srcset="{first_srcset}"' if first_srcset else ""
    return ("""<!doctype html><html><body><div class="hwk"><div data-hw-kit-gallery>""" + thumbs
            + f"""<a data-hw-kit-stage href="{o}"><img src="{s}"{srcset} alt="Alt 1" sizes="100px"></a>
            <button type="button" data-hw-kit-step="-1" disabled>prev</button>
            <span data-hw-kit-caption data-template="%label% %n%/%count%">Pic 1 1/{len(pics)}</span>
            <button type="button" data-hw-kit-step="1">next</button>
            </div></div></body></html>""")


def _valid_png(width: int = 1) -> bytes:
    import struct
    import zlib

    def chunk(t: bytes, d: bytes) -> bytes:
        return struct.pack(">I", len(d)) + t + d + struct.pack(">I", zlib.crc32(t + d))

    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", width, 1, 8, 6, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress(b"\x00" + b"\x00\x00\x00\xff" * width)) + chunk(b"IEND", b""))


_STAGE_LOADED = "(() => { const i = document.querySelector('[data-hw-kit-stage] img'); return i.complete && i.naturalWidth > 0; })()"


def _run_gallery(html: str, act, held: list | None = None):
    """Serve /img/ok-* as PNG, /img/hang-* never (or into `held`), the rest 404; run `act(page)`."""
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    png = _valid_png()

    def serve(route) -> None:
        url = route.request.url
        if "/img/ok-" in url:
            route.fulfill(status=200, content_type="image/png", body=png)
        elif "/img/hang-" in url or ("/img/held-" in url and held is not None):
            if held is not None and "/img/held-" in url:
                held.append(route)
            return  # never answered (a hung request) or answered later by the test
        elif "/img/" in url:
            route.fulfill(status=404, content_type="text/plain", body="gone")
        else:
            route.fulfill(status=200, content_type="text/html", body=html)

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page()
        page.route("http://kit.test/**", serve)
        page.goto("http://kit.test/kit/test/", wait_until="domcontentloaded")
        page.add_script_tag(content=js_source)
        try:
            act(page)
        finally:
            browser.close()


def test_kit_gallery_single_photo_with_dead_srcset_recovers_in_real_chromium() -> None:
    """Codex #2336 round 8: a kit with one photo has no thumbnails; its dead srcset still falls back
    to the live plain photo."""
    html = _gallery_page_html([("/img/ok-1.png", "/img/ok-1s.png", "")], first_srcset="/img/bad-1w.png 1200w")

    def act(page) -> None:
        page.wait_for_function(_STAGE_LOADED, timeout=5000)
        assert page.locator("[data-hw-kit-stage] img").get_attribute("src").endswith("/img/ok-1s.png")

    _run_gallery(html, act)


def test_kit_gallery_caption_follows_the_visible_photo_when_a_newer_click_hangs_in_real_chromium() -> None:
    """Codex #2336 round 8: B goes on stage, the buyer clicks C (hung) before B's load event. When B
    shows, its caption, link and marker show with it, not A's."""
    html = _gallery_page_html([
        ("/img/ok-1.png", "/img/ok-1s.png", ""),
        ("/img/ok-2.png", "/img/ok-2s.png", ""),
        ("/img/hang-3.png", "/img/hang-3s.png", ""),
    ])

    def act(page) -> None:
        page.wait_for_function(_STAGE_LOADED, timeout=5000)
        page.evaluate("""() => new Promise((done) => {
            const img = document.querySelector('[data-hw-kit-stage] img');
            const mo = new MutationObserver(() => {
                if ((img.getAttribute('src') || '').endsWith('/img/ok-2s.png')) {
                    mo.disconnect();
                    document.querySelector("[data-hw-kit-pic='2']").click(); // before B's load event
                    done();
                }
            });
            mo.observe(img, { attributes: true, attributeFilter: ['src'] });
            document.querySelector("[data-hw-kit-pic='1']").click();
        })""")
        page.wait_for_function("document.querySelector('[data-hw-kit-caption]').textContent === 'Pic 2 2/3'", timeout=5000)
        assert "ok-2s.png" in page.evaluate("document.querySelector('[data-hw-kit-stage] img').currentSrc")
        assert page.locator("[data-hw-kit-stage]").get_attribute("href") == "/img/ok-2.png"
        assert page.locator("[data-hw-kit-pic='1']").get_attribute("aria-current") == "true"

    _run_gallery(html, act)


def test_kit_gallery_first_frame_repairs_while_another_click_hangs_in_real_chromium() -> None:
    """Codex #2336 round 8: the buyer clicks a hung frame; then the first frame's srcset 404s. The
    first frame falls back to its plain photo at once, without waiting for the hung request."""
    held: list = []
    html = _gallery_page_html([
        ("/img/ok-1.png", "/img/ok-1s.png", "/img/held-1w.png 1200w"),
        ("/img/hang-2.png", "/img/hang-2s.png", ""),
    ], first_srcset="/img/held-1w.png 1200w")

    def act(page) -> None:
        page.locator("[data-hw-kit-pic='1']").click()
        page.wait_for_timeout(300)
        assert held, "the first frame's srcset request should be held"
        for r in held:
            r.fulfill(status=404, content_type="text/plain", body="gone")
        page.wait_for_function(_STAGE_LOADED, timeout=5000)
        assert page.locator("[data-hw-kit-stage] img").get_attribute("src").endswith("/img/ok-1s.png")
        assert page.locator("[data-hw-kit-caption]").text_content() == "Pic 1 1/2"

    _run_gallery(html, act, held)


def test_kit_gallery_rotation_to_a_dead_bigger_srcset_file_recovers_in_real_chromium() -> None:
    """Codex #2336 round 9: on a narrow screen the stage shows a live small srcset file; the screen
    turns wide, Chromium picks a bigger file that 404s (no error event). The plain photo comes back."""
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    png = _valid_png(800)  # w-descriptors scale naturalWidth: a 1px file would read as 0
    html = ("""<!doctype html><html><body><div class="hwk"><div data-hw-kit-gallery>
            <a data-hw-kit-stage href="/img/ok-1.png"><img src="/img/ok-1s.png"
               srcset="/img/ok-1a.png 400w, /img/bad-1w.png 1600w" sizes="100vw" alt="Alt 1"></a>
            <span data-hw-kit-caption data-template="%label% %n%/%count%">Pic 1 1/1</span>
            </div></div></body></html>""")

    def serve(route) -> None:
        url = route.request.url
        if "/img/ok-" in url:
            route.fulfill(status=200, content_type="image/png", body=png)
        elif "/img/" in url:
            route.fulfill(status=404, content_type="text/plain", body="gone")
        else:
            route.fulfill(status=200, content_type="text/html", body=html)

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page(viewport={"width": 390, "height": 800}, device_scale_factor=1)
        page.route("http://kit.test/**", serve)
        page.goto("http://kit.test/kit/test/", wait_until="load")
        page.add_script_tag(content=js_source)
        page.wait_for_function(_STAGE_LOADED, timeout=5000)
        assert "ok-1a.png" in page.evaluate("document.querySelector('[data-hw-kit-stage] img').currentSrc")
        page.set_viewport_size({"width": 1400, "height": 800})
        # Without the fix the stage stays on the dead 1600w file (complete, naturalWidth 0).
        page.wait_for_function(_STAGE_LOADED + " && document.querySelector('[data-hw-kit-stage] img').currentSrc.includes('ok-1s.png')", timeout=6000)
        browser.close()


def test_kit_gallery_rotation_walks_to_the_original_and_a_dead_click_keeps_it_in_real_chromium() -> None:
    """Codex #2336 round 10: after a turn to wide, the bigger srcset file AND the plain photo 404; the
    stage walks on to the original. A click on a frame whose addresses are all dead then keeps that
    visible photo instead of restoring the old srcset."""
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    png = _valid_png(800)
    pic = ('<a href="{o}" data-hw-kit-pic="{i}" data-src="{o}" data-stage-src="{s}" '
           'data-stage-srcset="{ss}" data-alt="Alt {n}" data-label="Pic {n}">{n}</a>')
    html = ("""<!doctype html><html><body><div class="hwk"><div data-hw-kit-gallery>"""
            + pic.format(i=0, n=1, o="/img/ok-1.png", s="/img/bad-1s.png", ss="/img/ok-1a.png 400w, /img/bad-1w.png 1600w")
            + pic.format(i=1, n=2, o="/img/bad-2.png", s="/img/bad-2s.png", ss="")
            + """<a data-hw-kit-stage href="/img/ok-1.png"><img src="/img/bad-1s.png"
               srcset="/img/ok-1a.png 400w, /img/bad-1w.png 1600w" sizes="100vw" alt="Alt 1"></a>
            <button type="button" data-hw-kit-step="-1" disabled>prev</button>
            <span data-hw-kit-caption data-template="%label% %n%/%count%">Pic 1 1/2</span>
            <button type="button" data-hw-kit-step="1">next</button>
            </div></div></body></html>""")

    def serve(route) -> None:
        url = route.request.url
        if "/img/ok-" in url:
            route.fulfill(status=200, content_type="image/png", body=png)
        elif "/img/" in url:
            route.fulfill(status=404, content_type="text/plain", body="gone")
        else:
            route.fulfill(status=200, content_type="text/html", body=html)

    current = "document.querySelector('[data-hw-kit-stage] img').currentSrc"
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page(viewport={"width": 390, "height": 800}, device_scale_factor=1)
        page.route("http://kit.test/**", serve)
        page.goto("http://kit.test/kit/test/", wait_until="load")
        page.add_script_tag(content=js_source)
        page.wait_for_function(_STAGE_LOADED + f" && {current}.includes('ok-1a.png')", timeout=5000)
        page.set_viewport_size({"width": 1400, "height": 800})
        page.wait_for_function(_STAGE_LOADED + f" && {current}.includes('/img/ok-1.png')", timeout=6000)
        page.locator("[data-hw-kit-pic='1']").click()
        page.wait_for_timeout(800)
        assert page.evaluate(_STAGE_LOADED), "the visible original must stay after a dead click"
        assert "/img/ok-1.png" in page.evaluate(current)
        assert page.locator("[data-hw-kit-caption]").text_content() == "Pic 1 1/2"
        browser.close()


def test_kit_gallery_dead_click_does_not_break_a_heal_in_progress_in_real_chromium() -> None:
    """Codex #2336 round 11: after a turn to wide the bigger srcset file 404s and the stage asks for
    the plain photo; the buyer clicks a dead frame while it loads. The plain photo still lands."""
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    png = _valid_png(800)
    held: list = []
    pic = ('<a href="{o}" data-hw-kit-pic="{i}" data-src="{o}" data-stage-src="{s}" '
           'data-stage-srcset="{ss}" data-alt="Alt {n}" data-label="Pic {n}">{n}</a>')
    html = ("""<!doctype html><html><body><div class="hwk"><div data-hw-kit-gallery>"""
            + pic.format(i=0, n=1, o="/img/bad-1.png", s="/img/held-1s.png", ss="/img/ok-1a.png 400w, /img/bad-1w.png 1600w")
            + pic.format(i=1, n=2, o="/img/bad-2.png", s="/img/bad-2s.png", ss="")
            + """<a data-hw-kit-stage href="/img/bad-1.png"><img src="/img/held-1s.png"
               srcset="/img/ok-1a.png 400w, /img/bad-1w.png 1600w" sizes="100vw" alt="Alt 1"></a>
            <button type="button" data-hw-kit-step="-1" disabled>prev</button>
            <span data-hw-kit-caption data-template="%label% %n%/%count%">Pic 1 1/2</span>
            <button type="button" data-hw-kit-step="1">next</button>
            </div></div></body></html>""")

    def serve(route) -> None:
        url = route.request.url
        if "/img/ok-" in url:
            route.fulfill(status=200, content_type="image/png", body=png)
        elif "/img/held-" in url:
            held.append(route)
        elif "/img/" in url:
            route.fulfill(status=404, content_type="text/plain", body="gone")
        else:
            route.fulfill(status=200, content_type="text/html", body=html)

    current = "document.querySelector('[data-hw-kit-stage] img').currentSrc"
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page(viewport={"width": 390, "height": 800}, device_scale_factor=1)
        page.route("http://kit.test/**", serve)
        page.goto("http://kit.test/kit/test/", wait_until="load")
        page.add_script_tag(content=js_source)
        page.wait_for_function(_STAGE_LOADED + f" && {current}.includes('ok-1a.png')", timeout=5000)
        page.set_viewport_size({"width": 1400, "height": 800})
        for _ in range(60):  # the heal asks for the plain photo
            if held:
                break
            page.wait_for_timeout(100)
        assert held, "the stage should ask for the plain photo after the bigger file 404s"
        page.locator("[data-hw-kit-pic='1']").click()
        page.wait_for_timeout(600)
        for r in list(held):
            r.fulfill(status=200, content_type="image/png", body=png)
        page.wait_for_function(_STAGE_LOADED, timeout=5000)
        assert "held-1s.png" in page.evaluate(current)
        assert page.locator("[data-hw-kit-caption]").text_content() == "Pic 1 1/2"
        browser.close()


def test_kit_gallery_dead_click_keeps_the_loading_frames_caption_in_real_chromium() -> None:
    """Codex #2336 round 12: B is on stage but its load is slow; the buyer clicks C, whose addresses
    404. When B loads, its caption comes with it, not A's."""
    _stage_race({"b-s.png?stage": ["gate"], "c-s.png": ["dead"], "c.png": ["dead"]},
                [_A, _B, ("/img/c.png", "/img/c-s.png", "")],
                [("click", "[data-hw-kit-pic='1']"), ("wait_req", "b-s.png?stage", 1), ("click", "[data-hw-kit-pic='2']"),
                 ("wait_req", "c.png", 1), ("release", "b-s.png?stage", "ok")], "Pic 2 2/3", expect_src_end="/img/b-s.png?stage")

def _stage_race(plan: dict, pics: list, actions: list, expect: str, first: tuple = ("/img/a-s.png", ""),
                expect_src_end: str | None = None, split_stage: bool = True, shown: str | None = None,
                seen_max: dict | None = None, stage_suffix: bool = False) -> None:
    """Codex #2336 rounds 13-17: a gallery whose files answer by plan, one response per request:
    "ok", "dead" (404), "hold" (never answers) or "gate" (waits for a ("release", name, kind) action).
    Chromium serves the stage from its in-document image cache after a probe, so a stage request never
    reaches the network; with split_stage the probe reports its file as "<file>?stage", and the stage's
    own request for that address follows the plan under that name."""
    from playwright.sync_api import sync_playwright

    js_source = (KITS / "src/Resources/public/kit-media.js").read_text(encoding="utf-8")
    png = _valid_png(800)
    pic = ('<a href="{o}" data-hw-kit-pic="{i}" data-src="{o}" data-stage-src="{s}" '
           'data-stage-srcset="{ss}" data-alt="Alt {n}" data-label="Pic {n}">{n}</a>')
    html = ("""<!doctype html><html><body><div class="hwk"><div data-hw-kit-gallery data-probe-ms="1500">"""
            + "".join(pic.format(i=i, n=i + 1, o=o, s=st, ss=ss) for i, (o, st, ss) in enumerate(pics))
            + f"""<a data-hw-kit-stage href="{pics[0][0]}"><img src="{first[0]}" srcset="{first[1]}" sizes="100vw" alt="Alt 1"></a>
            <button type="button" data-hw-kit-step="-1" disabled>prev</button>
            <span data-hw-kit-caption data-template="%label% %n%/%count%">Pic 1 1/{len(pics)}</span>
            <button type="button" data-hw-kit-step="1">next</button>
            </div></div></body></html>""")
    seen: dict = {}
    gates: dict = {}

    def reply(route, kind: str) -> None:
        if kind == "ok":
            route.fulfill(status=200, content_type="image/png", body=png, headers={"Cache-Control": "no-store"})
        else:
            route.fulfill(status=404, content_type="text/plain", body="gone", headers={"Cache-Control": "no-store"})

    def serve(route) -> None:
        url = route.request.url
        if "/img/" not in url:
            route.fulfill(status=200, content_type="text/html", body=html)
            return
        name = url.rsplit("/", 1)[-1]
        n = seen.get(name, 0)
        seen[name] = n + 1
        steps = plan.get(name, ["ok"])
        kind = steps[min(n, len(steps) - 1)]
        if kind == "gate":
            gates[name] = route
        elif kind != "hold":
            reply(route, kind)

    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page(viewport={"width": 390, "height": 800}, device_scale_factor=1)
        page.route("http://kit.test/**", serve)
        page.goto("http://kit.test/kit/test/", wait_until="commit")
        page.wait_for_selector("[data-hw-kit-stage] img", state="attached")
        if split_stage:
            page.evaluate("""() => {
                const Orig = window.Image;
                const get = Object.getOwnPropertyDescriptor(HTMLImageElement.prototype, 'currentSrc').get;
                window.Image = function () {
                    const im = new Orig();
                    Object.defineProperty(im, 'currentSrc', { get() { const u = get.call(im); return u ? u + '?stage' : u; } });
                    return im;
                };
            }""")
        if stage_suffix:
            # Every loaded file reports itself as "<file>?stage", so a frame the gallery saves and puts back
            # goes to the network again instead of Chromium's in-document image cache.
            page.evaluate("""() => {
                const get = Object.getOwnPropertyDescriptor(HTMLImageElement.prototype, 'currentSrc').get;
                Object.defineProperty(HTMLImageElement.prototype, 'currentSrc', { configurable: true,
                    get() { const u = get.call(this); return u && !u.endsWith('?stage') ? u + '?stage' : u; } });
            }""")
        # A released response is not a shown frame: route.fulfill() returns before the browser
        # decodes the file, and a resize that lands in that gap makes Chromium drop the load event
        # for the old srcset candidate entirely. "wait_loaded" below parks the scenario on the
        # stage's real load event, so the frame is on record (kit-media.js `good`) before the next step.
        page.evaluate("""() => {
            window.__hwkStageLoad = false;
            document.querySelector('[data-hw-kit-stage] img').addEventListener('load', () => { window.__hwkStageLoad = true; });
        }""")
        page.add_script_tag(content=js_source)
        for act in actions:
            if act[0] == "click":
                page.click(act[1])
            elif act[0] == "wait_req":
                for _ in range(100):
                    if seen.get(act[1], 0) >= act[2]:
                        break
                    page.wait_for_timeout(50)
                assert seen.get(act[1], 0) >= act[2], f"{act[1]} should be asked {act[2]} times, got {seen.get(act[1], 0)}"
            elif act[0] == "resize":
                page.set_viewport_size({"width": act[1], "height": 800})
            elif act[0] == "sleep":
                page.wait_for_timeout(act[1])
            elif act[0] == "release":
                for _ in range(100):
                    if act[1] in gates:
                        break
                    page.wait_for_timeout(50)
                reply(gates.pop(act[1]), act[2])
            elif act[0] == "wait_loaded":
                page.wait_for_function("window.__hwkStageLoad === true", timeout=5000)
        page.wait_for_function((shown or _STAGE_LOADED) + " && document.querySelector('[data-hw-kit-caption]').textContent === " + repr(expect), timeout=12000)
        page.wait_for_function("!document.querySelector('[data-hw-kit-stage] img').classList.contains('is-swapping')", timeout=1000)
        if expect_src_end:
            assert page.evaluate("document.querySelector('[data-hw-kit-stage] img').getAttribute('src')").endswith(expect_src_end)
        for name, most in (seen_max or {}).items():
            assert seen.get(name, 0) <= most, f"{name} asked {seen.get(name, 0)} times (a loop), at most {most} expected"
        browser.close()


_A = ("/img/a.png", "/img/a-s.png", "")
_B = ("/img/b.png", "/img/b-s.png", "")
_C_SLOW = ("/img/c.png", "/img/c-s.png", "")


def test_kit_gallery_frame_dying_on_stage_after_a_newer_click_gives_the_stage_back_in_real_chromium() -> None:
    """Rounds 13/14: B passed its probe, its stage request then 404s after the buyer clicked slow C.
    The stage shows A again, captioned A, not dimmed."""
    _stage_race({"b-s.png?stage": ["gate"], "b.png": ["dead"], "c-s.png": ["hold"], "c.png": ["hold"]},
                [_A, _B, _C_SLOW],
                [("click", "[data-hw-kit-pic='1']"), ("wait_req", "b-s.png?stage", 1), ("click", "[data-hw-kit-pic='2']"),
                 ("release", "b-s.png?stage", "dead")], "Pic 1 1/3", expect_src_end="/img/a-s.png")


def test_kit_gallery_frame_dying_on_stage_before_a_newer_click_gives_the_stage_back_in_real_chromium() -> None:
    """Round 14 (1, 3): the same 404 arrives before the click on slow C."""
    _stage_race({"b-s.png?stage": ["gate"], "b.png": ["dead"], "c-s.png": ["hold"], "c.png": ["hold"]},
                [_A, _B, _C_SLOW],
                [("click", "[data-hw-kit-pic='1']"), ("wait_req", "b-s.png?stage", 1), ("release", "b-s.png?stage", "dead"),
                 ("click", "[data-hw-kit-pic='2']")], "Pic 1 1/3", expect_src_end="/img/a-s.png")


def test_kit_gallery_dead_frame_before_first_load_returns_first_frame_in_real_chromium() -> None:
    """Round 14 (2): the first frame has not loaded yet; B dies on stage after a click on slow C.
    The stage goes back to the first frame's own chain and shows it, captioned 1."""
    _stage_race({"a-s.png": ["gate", "ok"], "b-s.png?stage": ["gate"], "b.png": ["dead"], "c-s.png": ["hold"], "c.png": ["hold"]},
                [_A, _B, _C_SLOW],
                [("click", "[data-hw-kit-pic='1']"), ("wait_req", "b-s.png?stage", 1), ("click", "[data-hw-kit-pic='2']"),
                 ("release", "b-s.png?stage", "dead")], "Pic 1 1/3", expect_src_end="/img/a-s.png")


def test_kit_gallery_arrow_moves_past_a_frame_that_dies_on_stage_in_real_chromium() -> None:
    """Round 15 (1): the arrow picks B, B passes its probe and then dies on stage, its original is gone.
    The arrow moves on to C."""
    _stage_race({"b-s.png?stage": ["dead"], "b.png": ["dead"]}, [_A, _B, ("/img/c.png", "/img/c-s.png", "")],
                [("click", "[data-hw-kit-step='1']")], "Pic 3 3/3")


def test_kit_gallery_stage_load_that_hangs_lets_the_arrow_move_on_in_real_chromium() -> None:
    """Round 17: B passes its probe, its stage request never answers. After the timeout the stage shows
    A again and the arrow moves on to C (B's original is gone)."""
    _stage_race({"b-s.png?stage": ["hold"], "b.png": ["dead"]}, [_A, _B, ("/img/c.png", "/img/c-s.png", "")],
                [("click", "[data-hw-kit-step='1']")], "Pic 3 3/3")


def test_kit_gallery_hanging_probe_lets_the_arrow_move_on_in_real_chromium() -> None:
    """Round 16 (2): B's probe never answers; after the timeout the arrow moves on to C."""
    _stage_race({"b-s.png": ["hold"], "b.png": ["dead"]}, [_A, _B, ("/img/c.png", "/img/c-s.png", "")],
                [("click", "[data-hw-kit-step='1']")], "Pic 3 3/3")


def test_kit_gallery_stage_gets_the_probed_file_without_srcset_in_real_chromium() -> None:
    """Rounds 16-17: the stage gets the exact file its probe loaded (srcset resolved for this screen),
    so it never picks a bigger file that may hang; coming back to A uses A's loaded file."""
    pics = [("/img/a.png", "/img/a-s.png", "/img/a-n.png 400w, /img/a-w.png 1600w"),
            ("/img/b.png", "/img/b-s.png", "/img/b-n.png 400w, /img/b-w.png 1600w"), _C_SLOW]
    _stage_race({"a-w.png": ["hold"], "b-w.png": ["hold"]}, pics,
                [("click", "[data-hw-kit-pic='1']")], "Pic 2 2/3", first=("/img/a-s.png", "/img/a-n.png 400w, /img/a-w.png 1600w"),
                expect_src_end="/img/b-n.png", split_stage=False)


def test_kit_gallery_single_photo_hung_plain_file_moves_on_to_the_original_in_real_chromium() -> None:
    """Codex #2336 round 18: one photo; its srcset file 404s, the plain file hangs. After the
    watchdog the stage moves on to the live original."""
    pics = [("/img/a.png", "/img/a-s.png", "/img/a-n.png 400w")]
    _stage_race({"a-n.png": ["dead"], "a-s.png": ["hold"]}, pics, [], "Pic 1 1/1",
                first=("/img/a-s.png", "/img/a-n.png 400w"), expect_src_end="/img/a.png", split_stage=False)


def test_kit_gallery_hung_first_frame_comes_back_through_its_chain_in_real_chromium() -> None:
    """Codex #2336 round 18: the first frame's srcset file hangs (nothing has shown yet); B's stage
    load hangs too. The stage goes back to the first frame and walks on to its live plain file."""
    pics = [("/img/a.png", "/img/a-s.png", "/img/a-n.png 400w"), _B, _C_SLOW]
    _stage_race({"a-n.png": ["hold"], "b-s.png?stage": ["hold"], "b.png": ["dead"]}, pics,
                [("click", "[data-hw-kit-pic='1']")], "Pic 1 1/3",
                first=("/img/a-s.png", "/img/a-n.png 400w"), expect_src_end="/img/a-s.png")



_ROT_FIRST = ("/img/a-s.png", "/img/a-n.png 400w, /img/a-w.png 1600w")


def test_kit_gallery_slow_file_after_a_rotation_is_not_cut_off_by_an_old_watchdog_in_real_chromium() -> None:
    """Round 20: the first frame loads while its watchdog runs; the buyer taps its own thumbnail and turns
    the phone, so srcset starts a bigger file that answers late (after the old watchdog's time, before a
    fresh one's). The old watchdog must not take that load for a hang and walk to the missing originals:
    the stage ends on the bigger file, still with its srcset."""
    pics = [("/img/a.png", "/img/a-s.png", _ROT_FIRST[1]), _B, _C_SLOW]
    _stage_race({"a-n.png": ["gate", "ok"], "a-w.png": ["gate", "ok"], "a.png": ["dead"], "a-s.png": ["dead"]}, pics,
                [("release", "a-n.png", "ok"), ("sleep", 900), ("click", "[data-hw-kit-pic='0']"), ("resize", 1400),
                 ("wait_req", "a-w.png", 1), ("sleep", 800), ("release", "a-w.png", "ok")],
                "Pic 1 1/3", first=_ROT_FIRST, expect_src_end="/img/a-s.png", split_stage=False,
                shown="document.querySelector('[data-hw-kit-stage] img').currentSrc.endsWith('/img/a-w.png')"
                      " && document.querySelector('[data-hw-kit-stage] img').naturalWidth > 0")


def test_kit_gallery_file_that_hangs_after_a_rotation_heals_to_the_plain_stage_file_in_real_chromium() -> None:
    """Round 20: the bigger file picked after a rotation never answers; after its own full timeout the
    stage falls back to the plain stage file instead of staying blank."""
    pics = [("/img/a.png", "/img/a-s.png", _ROT_FIRST[1]), _B, _C_SLOW]
    _stage_race({"a-n.png": ["gate", "ok"], "a-w.png": ["hold"], "a.png": ["dead"]}, pics,
                [("release", "a-n.png", "ok"), ("click", "[data-hw-kit-pic='0']"), ("resize", 1400),
                 ("wait_req", "a-w.png", 1)],
                "Pic 1 1/3", first=_ROT_FIRST, expect_src_end="/img/a-s.png", split_stage=False)


def test_kit_gallery_rotation_with_every_fallback_gone_keeps_the_loaded_frame_in_real_chromium() -> None:
    """Round 21: after a rotation the bigger file hangs, the plain stage file and the original are gone.
    The stage comes back to the narrow file it had loaded, not to a broken original."""
    pics = [("/img/a.png", "/img/a-s.png", _ROT_FIRST[1]), _B, _C_SLOW]
    _stage_race({"a-n.png": ["gate", "ok"], "a-w.png": ["hold"], "a.png": ["dead"], "a-s.png": ["dead"]}, pics,
                [("release", "a-n.png", "ok"), ("click", "[data-hw-kit-pic='0']"), ("resize", 1400),
                 ("wait_req", "a-w.png", 1), ("wait_req", "a.png", 1)],
                "Pic 1 1/3", first=_ROT_FIRST, expect_src_end="/img/a-n.png", split_stage=False)


def test_kit_gallery_rotation_with_every_address_gone_does_not_loop_in_real_chromium() -> None:
    """Round 22: as above, but the narrow file the stage had loaded is gone too when it comes back.
    The gallery gives up after one pass instead of walking the same addresses forever."""
    pics = [("/img/a.png", "/img/a-s.png", _ROT_FIRST[1]), _B, _C_SLOW]
    _stage_race({"a-n.png": ["gate", "ok"], "a-n.png?stage": ["dead"], "a-w.png": ["hold"], "a.png": ["dead"], "a-s.png": ["dead"]}, pics,
                [("release", "a-n.png", "ok"), ("click", "[data-hw-kit-pic='0']"), ("resize", 1400),
                 ("wait_req", "a-w.png", 1), ("wait_req", "a-n.png?stage", 1), ("sleep", 9000)],
                "Pic 1 1/3", first=_ROT_FIRST, split_stage=False, shown="true", stage_suffix=True,
                seen_max={"a-n.png?stage": 1, "a.png": 3, "a-s.png": 4})


def test_kit_gallery_caption_follows_the_frame_that_comes_back_in_real_chromium() -> None:
    """Rounds 23-24: B shows; C passes its probe and dies on stage; on the way back B's saved stage file
    fails too. B comes back with a fresh walk of its own addresses (its plain file is still in the
    browser's image cache) and the caption, link and marker are B's, from the load that showed it."""
    _stage_race({"b-s.png": ["ok", "dead"], "b-s.png?stage": ["ok", "dead"], "b.png": ["dead"],
                 "c-s.png?stage": ["dead"], "c.png": ["dead"]},
                [_A, _B, ("/img/c.png", "/img/c-s.png", "")],
                [("click", "[data-hw-kit-pic='1']"), ("wait_req", "b-s.png?stage", 1), ("sleep", 300),
                 ("click", "[data-hw-kit-pic='2']"), ("wait_req", "b-s.png?stage", 2)],
                "Pic 2 2/3", expect_src_end="/img/b-s.png", stage_suffix=True, split_stage=False)
    # The text matches the photo: the link and the marked thumbnail are B's too (checked in the harness
    # through the caption; the link and marker come from the same apply() call).

def test_kit_gallery_frame_that_comes_back_retries_its_other_addresses_in_real_chromium() -> None:
    """Round 24: after a rotation A came back on its narrow file (A's other files were down for a moment).
    Then B passes its probe and dies on stage; on the way back A's narrow file fails too, but A's plain
    file answers again: the stage shows it instead of staying broken."""
    pics = [("/img/a.png", "/img/a-s.png", _ROT_FIRST[1]), _B, _C_SLOW]
    _stage_race({"a-n.png": ["gate", "ok"], "a-n.png?stage": ["ok", "dead"], "a-w.png": ["hold"],
                 "a-s.png": ["dead", "ok"], "a.png": ["dead", "ok"], "b-s.png?stage": ["dead"], "b.png": ["dead"]}, pics,
                [("release", "a-n.png", "ok"), ("wait_loaded",), ("resize", 1400),
                 ("wait_req", "a-w.png", 1), ("wait_req", "a-n.png?stage", 1), ("sleep", 500),
                 ("click", "[data-hw-kit-pic='1']"), ("wait_req", "a-n.png?stage", 2)],
                "Pic 1 1/3", first=_ROT_FIRST, expect_src_end="/img/a-s.png", split_stage=False, stage_suffix=True)
