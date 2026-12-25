"""Exercise the actual kit picker with SVG references in both cloned views."""

from pathlib import Path

import pytest

KIT_JS = (Path(__file__).resolve().parents[2] /
          "shopware/custom/plugins/HollywoolKnittingKits/src/Resources/public/kit-media.js")

SVG = """
<svg id="ITEM-root" viewBox="0 0 20 20" role="img"
     aria-labelledby="ITEM-title" aria-describedby="ITEM-desc">
  <title id="ITEM-title">Fixture</title>
  <desc id="ITEM-desc">Fixture sketch</desc>
  <defs>
    <path id="ITEM-shape" d="M0 0H10V10H0Z"/>
    <clipPath id="ITEM-cut"><use href="#ITEM-shape"/></clipPath>
    <linearGradient id="ITEM-ink"><stop stop-color="#aabbcc"/></linearGradient>
    <pattern id="ITEM-knit" width="10" height="10" patternUnits="userSpaceOnUse">
      <use xlink:href="#ITEM-shape" fill="url(#ITEM-ink)"/>
    </pattern>
    <mask id="ITEM-mask"><rect width="20" height="20" fill="white"/></mask>
    <filter id="ITEM-glow"><feGaussianBlur stdDeviation="1"/></filter>
    <marker id="ITEM-end" markerWidth="2" markerHeight="2"/>
  </defs>
  <rect data-shade="1" fill="url(#ITEM-knit)" clip-path="url(#ITEM-cut)"
        mask="url(#ITEM-mask)" marker-end="url(#ITEM-end)"
        style="stroke: url( '#ITEM-ink' ); filter: url(#ITEM-glow); --hws-shade-1: #aabbcc"/>
</svg>
"""


def test_modal_svg_refs_resolve_inside_each_clone_on_reopen():
    playwright = pytest.importorskip("playwright.sync_api")
    with (
        playwright.sync_playwright() as runtime,
        runtime.chromium.launch(headless=True) as browser,
    ):
        page = browser.new_page()
        errors = []
        page.on("pageerror", lambda e: errors.append(str(e)))
        page.set_content(f'''
          <main class="hwk">
            <div data-hw-kit-media data-try-on='{{"zones":"fixture"}}'>
              <div id="hwk-view-fit" hidden>
                <div data-hw-kit-fit>{SVG.replace("ITEM", "fit")}</div>
              </div>
              <div id="hwk-view-colors" hidden>
                <figure data-hw-kit-scheme="sketch-fixture">{SVG.replace("ITEM", "sketch")}</figure>
              </div>
            </div>
            <form data-hw-kit-form>
              <div data-hw-kit-picker data-title="Kit colours" data-photo="Colours on the photo"
                   data-sketch="Colours on the sketch" data-close="Close"
                   data-main-tab="Main"></div>
              <div class="colours"><fieldset data-hw-kit-role="main" data-hw-kit-pick="main">
                <input type="radio" name="role[main]" value="test" data-hex="#112233">
              </fieldset></div>
              <button type="button" data-hw-kit-picker-open>Kit colours</button>
            </form>
          </main>
        ''')
        page.add_script_tag(path=KIT_JS)
        for _ in range(2):
            page.get_by_role("button", name="Kit colours").click()
            dialog = page.get_by_role("dialog")
            dialog.get_by_role("button", name="Colours on the sketch").click()
            dialog.evaluate(r'''d => {
              const check = (ok, message) => { if (!ok) throw new Error(message); };
              const clones = d.querySelectorAll('svg');
              check(clones.length === 2, 'expected photo and sketch SVG clones');
              for (const [i, view] of ['fit', 'colors'].entries()) {
                const svg = clones[i];
                const source = document.querySelector('#hwk-view-' + view + ' svg');
                const idsOf = node => [node, ...node.querySelectorAll('[id]')].map(e => e.id);
                const sourceIds = new Set(idsOf(source));
                const ids = idsOf(svg);
                check(ids.length === sourceIds.size && new Set(ids).size === ids.length,
                  'missing or repeated ID');
                check(ids.every(id => !sourceIds.has(id)),
                  `cloned ${view} SVG shares an ID with its source`);
                const refs = [];
                for (const e of [svg, ...svg.querySelectorAll('*')]) {
                  for (const a of e.attributes) {
                    for (const m of a.value.matchAll(/url\(\s*['"]?#([^\s'"()]+)/g)) {
                      refs.push(m[1]);
                    }
                    if (a.localName === 'href' && a.value.startsWith('#')) {
                      refs.push(a.value.slice(1));
                    }
                  }
                }
                check(refs.length === 9, 'references were lost');
                for (const name of ['aria-labelledby', 'aria-describedby']) {
                  const tokens = (svg.getAttribute(name) || '').split(/\s+/).filter(Boolean);
                  check(tokens.length === 1, name + ' lost');
                  check(tokens.every(id => svg.contains(document.getElementById(id))),
                    name + ' leaves its clone');
                }
                check(refs.every(id => svg.contains(document.getElementById(id))),
                  'reference leaves its clone');
                const xlink = 'http://www.w3.org/1999/xlink';
                check(svg.querySelector('pattern use').getAttributeNS(xlink, 'href'),
                  'xlink namespace lost');
                const shaded = svg.querySelector('[data-shade="1"]');
                check(shaded?.style.getPropertyValue('--hws-shade-1').trim() === '#aabbcc',
                  'shade hooks changed');
                check(source.id === (i === 0 ? 'fit-root' : 'sketch-root'), 'source was changed');
              }
            }''')
            dialog.get_by_role("button", name="test", exact=True).click()
            draft = dialog.locator(".hwk__picker-sketch")
            shade = "node => node.style.getPropertyValue('--hws-shade-1')"
            assert draft.evaluate(shade) == "#112233"
            assert page.locator("[data-hw-kit-scheme]").evaluate(shade) == ""
            dialog.get_by_role("button", name="Close").click()
            assert dialog.count() == 0
        assert not errors
