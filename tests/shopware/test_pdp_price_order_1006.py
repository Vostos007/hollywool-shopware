"""D32/D33 draft contract: palette order after every stock update; one card price fact.

D32 (owner 2026-10-06): one availability model — in-stock, genuinely orderable
backorder (restock), unavailable, unknown — and a stable palette sort after SSR
initialisation, every stock response and every variant switch, without the 24
threshold, without moving the selected option or focus, with the hydrated flag
set only after completion.

D33 (owner 2026-10-06) is REMOVED by native-badge-1009 (owner 2026-10-09): the
card discount and price blocks are native Storefront — badges keeps only the
«−N%» badge text, price-unit keeps only the VAT wording. The card tests below
assert that native contract: no shop rule on top of Shopware in discounts and
price tags, availability never gates a discount.
"""

from __future__ import annotations

import json
import subprocess
import tempfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
MAIN_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"
DIST_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js"
VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card"
RENDER_PHP = Path(__file__).resolve().parent / "d33_price_order_render.php"

D32_FUNCTIONS = [
    "getLargeColourOptionLabel",
    "getVariantOptionAvailabilityRank",
    "hwPaletteFocusState",
    "hwRestorePaletteFocus",
    "isUnavailableVariantOption",
    "normaliseVariantOptionLabel",
    "collapseRepeatedVariantLabelPart",
    "getLargeColourOptionSortValue",
    "compareLargeColourOptions",
    "compareVariantOptionsByStockAndValue",
    "sortConfiguratorGroupOptions",
    "sortRegularVariantConfigurators",
    "normaliseConfiguratorGroupName",
    "getRegularConfiguratorGroupStockSummary",
    "relabelSplitRegularVariantConfiguratorGroups",
    "getLargeConfiguratorGroupName",
    "setLargeConfiguratorNativeTitleHidden",
    "isLargeColourConfiguratorGroup",
    "isLargeVisualConfiguratorGroup",
    "prepareLargeTextOption",
    "createLargeColourConfiguratorSection",
    "rebuildLargeColourConfiguratorSections",
    "getVisualConfiguratorItemStockState",
    "applyLargeVisualConfiguratorStockState",
    "normaliseVisualConfiguratorItemLabel",
    "visualConfiguratorItemHasStockSignal",
    "pickLargeVisualConfiguratorItem",
    "findLargeVisualConfiguratorItem",
    "hydrateLargeVisualConfiguratorMedia",
]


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
                return source[start:index + 1]
    raise AssertionError(f"unterminated function {name}")


def _run_node(harness: str) -> None:
    completed = subprocess.run(
        ["node", "-"],
        cwd=ROOT,
        input=harness,
        capture_output=True,
        text=True,
        timeout=60,
    )
    assert completed.returncode == 0, completed.stderr or completed.stdout


def _extracted_functions() -> str:
    source = MAIN_JS.read_text(encoding="utf-8")
    return "\n\n".join(_function(source, name) for name in D32_FUNCTIONS)


MOCK_DOM = r"""
function makeClassList(el) {
  const set = el._cls || new Set(el.classes || []);
  el._cls = set;
  return {
    contains(name) { return set.has(name); },
    add(...names) { names.forEach((n) => set.add(n)); },
    remove(...names) { names.forEach((n) => set.delete(n)); },
    toggle(name, force) {
      const target = force === undefined ? !set.has(name) : !!force;
      if (target) set.add(name); else set.delete(name);
      return target;
    },
  };
}

function makeEl(cls, attrs) {
  const el = {
    classes: cls ? String(cls).split(' ').filter(Boolean) : [],
    attrs: Object.assign({}, attrs || {}),
    dataset: {},
    children: [],
    childNodes: [],
    parent: null,
    parentNode: null,
    hidden: false,
    textContent: '',
  };
  el.classList = makeClassList(el);
  el.appendChild = function (child) {
    if (child.parentNode) {
      const old = child.parentNode;
      mockBlurIfInside(child);
      let i = old.children.indexOf(child);
      if (i !== -1) old.children.splice(i, 1);
      i = old.childNodes.indexOf(child);
      if (i !== -1) old.childNodes.splice(i, 1);
    } else {
      mockBlurIfInside(child);
    }
    child.parentNode = el;
    el.children.push(child);
    el.childNodes.push(child);
    return child;
  };
  el.insertBefore = function (child, ref) {
    if (child.parentNode) child.parentNode.removeChild(child);
    child.parentNode = el;
    const i = ref ? el.children.indexOf(ref) : -1;
    if (i === -1) { el.children.push(child); el.childNodes.push(child); }
    else { el.children.splice(i, 0, child); el.childNodes.splice(i, 0, child); }
    return child;
  };
  el.removeChild = function (child) {
    mockBlurIfInside(child);
    let i = el.children.indexOf(child);
    if (i !== -1) el.children.splice(i, 1);
    i = el.childNodes.indexOf(child);
    if (i !== -1) el.childNodes.splice(i, 1);
    child.parentNode = null;
  };
  el.remove = function () { if (el.parentNode) el.parentNode.removeChild(el); };
  el.getAttribute = (name) => (name in el.attrs ? String(el.attrs[name]) : null);
  el.setAttribute = (name, value) => { el.attrs[name] = String(value); };
  el.removeAttribute = (name) => { delete el.attrs[name]; };
  el.hasAttribute = (name) => name in el.attrs;
  el.closest = () => null;
  el.matches = () => false;
  el.querySelector = () => null;
  el.querySelectorAll = () => [];
  el.getBoundingClientRect = () => ({ top: 0, height: 0 });
  el.contains = function (node) {
    let cursor = node;
    while (cursor) {
      if (cursor === el) return true;
      cursor = cursor.parentNode;
    }
    return false;
  };
  el.focus = function () {
    if (el.disabled) return;
    if (document && typeof document === 'object') document.activeElement = el;
  };
  return el;
}

/* Browser truth the first mock missed (review return 06.10): detaching a node
   that holds the keyboard focus blurs it — activeElement falls to <body> and
   is NOT restored on re-insertion. The mock reproduces that on every move. */
function mockBlurIfInside(subtreeRoot) {
  if (!document || !document.activeElement || document.activeElement === document.body) return;
  let cursor = document.activeElement;
  while (cursor) {
    if (cursor === subtreeRoot) {
      document.activeElement = document.body;
      return;
    }
    cursor = cursor.parentNode;
  }
}

function attachLookup(el, table) {
  el.querySelector = (selector) => {
    for (const [needle, value] of Object.entries(table)) {
      if (selector.indexOf(needle) !== -1) return value === undefined ? null : value;
    }
    return null;
  };
  return el;
}

function _option(value, state, extraLabelClasses, inputDisabled, checked) {
  const label = makeEl(
    ('product-detail-configurator-option-label ' + (extraLabelClasses || '')).trim(),
    { title: value },
  );
  if (state) label.attrs['data-hollywool-variant-stock-state'] = state;
  const input = makeEl('product-detail-configurator-option-input is-combinable btn-check');
  input.disabled = !!inputDisabled;
  input.checked = !!checked;
  input.value = value;
  input.closest = (selector) => (selector.indexOf('configurator-option') !== -1 && selector.indexOf('option-input') === -1 ? option : null);
  label.closest = (selector) => (selector.indexOf('configurator-option') !== -1 && selector.indexOf('option-label') === -1 ? option : null);
  const option = makeEl('product-detail-configurator-option');
  attachLookup(option, {
    'configurator-option-input': input,
    'variant-stock-state': label,
    'configurator-option-label': label,
  });
  option.label = label;
  option.input = input;
  return option;
}

function _group(options) {
  const container = makeEl('product-detail-configurator-options d-flex flex-wrap gap-2');
  options.forEach((option) => container.appendChild(option));
  const group = makeEl('product-detail-configurator-group');
  group.querySelector = (selector) => {
    if (selector.indexOf('configurator-options') !== -1) return container;
    if (selector.indexOf('hw-colour-configurator') !== -1) return group._wrapper || null;
    if (
      selector.indexOf('configurator-group-title') !== -1
      || selector === 'legend'
      || selector.indexOf('form-label') !== -1
    ) return group._title || null;
    return null;
  };
  group.querySelectorAll = (selector) => {
    if (selector.indexOf('configurator-option') !== -1) return container.children.slice();
    return [];
  };
  group.container = container;
  return group;
}

function _root(groups) {
  const scope = makeEl('');
  scope.querySelectorAll = (selector) => (selector.indexOf('configurator-group') !== -1 ? groups.slice() : []);
  groups.forEach((group) => { group.parentNode = scope; });
  return scope;
}
"""

JS_STUBS = r"""
const largeColourConfiguratorLabels = {
  available: 'Available colours',
  notify: 'Notify me',
  availableOptions: 'Available options',
  showAll: 'Show all',
  showFewer: 'Show fewer',
  showAllOptions: 'Show all options',
  showFewerOptions: 'Show fewer options',
};
const window = { console, requestAnimationFrame: (fn) => fn() };
const __mockBody = makeEl('body');
const document = {
  createElement: (tag) => { const el = makeEl(''); el._tag = tag; return el; },
  querySelector: () => null,
  querySelectorAll: () => [],
  body: __mockBody,
  activeElement: __mockBody,
};
const getDetailParentProductId = () => '0f7ec2c9mayflower';
const storefrontUrl = (value) => 'https://hollywool.eu' + value;
const refreshLargeColourConfiguratorVisibility = () => {};
const updateMobileColourPickerSummary = () => {};
const flushMicrotasks = () => new Promise((resolve) => setImmediate(resolve));
"""


def _harness(body: str) -> str:
    return (
        "const assert = require('node:assert/strict');\n"
        + MOCK_DOM
        + "\n"
        + _extracted_functions()
        + "\n"
        + JS_STUBS
        + "\nasync function main() {\n"
        + body
        + "\n}\nmain().then(() => process.exit(0), (err) => { console.error(err); process.exit(1); });\n"
    )


# ---------------------------------------------------------------- D32: rank model

def test_d32_availability_rank_model() -> None:
    body = r"""
    const inStock = _option('003', 'in-stock');
    assert.equal(getVariantOptionAvailabilityRank(inStock), 0, 'in-stock combinable is rank 0');

    const backorder = _option('010', 'restock');
    assert.equal(getVariantOptionAvailabilityRank(backorder), 1, 'genuinely orderable backorder is rank 1, not in-stock');

    const blockedBackorder = _option('014', 'restock', 'not-combinable disabled');
    assert.equal(getVariantOptionAvailabilityRank(blockedBackorder), 2, 'restock blocked by combinability is unavailable');

    const soldOut = _option('017', 'sold-out');
    assert.equal(getVariantOptionAvailabilityRank(soldOut), 2, 'sold-out is unavailable');

    const inStockDisabled = _option('018', 'in-stock', '', true);
    assert.equal(getVariantOptionAvailabilityRank(inStockDisabled), 2, 'in-stock with disabled input is unavailable for this combination');

    const unknown = _option('019', '');
    assert.equal(getVariantOptionAvailabilityRank(unknown), 3, 'no proven signal stays unknown');

    const unknownBlocked = _option('020', '', 'not-combinable');
    assert.equal(getVariantOptionAvailabilityRank(unknownBlocked), 2, 'class-only combinability fallback keeps unavailable');
    assert.equal(isUnavailableVariantOption(backorder), false, 'backorder is not in the unavailable block');
    assert.equal(isUnavailableVariantOption(soldOut), true, 'sold-out is in the unavailable block');
    assert.equal(isUnavailableVariantOption(unknown), false, 'unknown keeps the available block (owner contract 29.09)');
    """
    _run_node(_harness(body))


# ---------------------------------------------------------------- D32: sort after hydration, ≤24 palette

def test_d32_sort_runs_after_hydration_below_threshold_and_keeps_selection() -> None:
    body = r"""
    // Mayflower 1 Class Cashmere shape (live SSR read 06.10): 6 in-stock,
    // 13 restock, 1 restock+not-combinable, SSR order interleaved by value.
    const values = [
      ['001', 'restock', ''], ['002', 'restock', ''], ['003', 'in-stock', ''],
      ['004', 'restock', ''], ['005', 'restock', ''], ['006', 'in-stock', ''],
      ['007', 'restock', ''], ['008', 'restock', ''], ['009', 'restock', ''],
      ['010', 'restock', ''], ['011', 'restock', ''], ['012', 'in-stock', ''],
      ['013', 'restock', ''], ['014', 'restock', 'not-combinable disabled'],
      ['015', 'restock', ''], ['016', 'in-stock', ''], ['017', 'in-stock', ''],
      ['018', 'restock', ''], ['019', 'restock', ''], ['020', 'in-stock', ''],
    ];
    const options = values.map(([value, state, extra]) => _option(value, state, extra, false, value === '012'));
    const selected = options[11];
    const group = _group(options);
    const scope = _root([group]);

    // Delayed stock response (3s in the browser): resolve manually.
    let resolveFetch;
    global.fetch = () => new Promise((resolve) => { resolveFetch = resolve; });
    hydrateLargeVisualConfiguratorMedia(group);
    assert.equal(group.dataset.hollywoolVisualMediaLoading, '1', 'in-flight marker set before the response');
    assert.equal(group.dataset.hollywoolVisualMediaHydrated, undefined, 'hydrated flag is NOT set before completion');

    resolveFetch({
      ok: true,
      json: async () => ({
        items: values.map(([value, state]) => ({
          label: value,
          productId: 'v-' + value,
          orderable: state === 'in-stock',
          availableStock: state === 'in-stock' ? 5 : 0,
          stock: 0,
        })),
      }),
    });
    await flushMicrotasks();
    await flushMicrotasks();

    assert.equal(group.dataset.hollywoolVisualMediaHydrated, '1', 'hydrated flag set only after the response is applied');
    assert.equal(group.dataset.hollywoolVisualMediaLoading, undefined, 'in-flight marker cleared');

    const after = group.container.children.map((option) => option.label.attrs.title);
    const rankOf = (value) => getVariantOptionAvailabilityRank(options[Number(value) - 1]);
    const ranks = after.map(rankOf);
    const sortedCopy = ranks.slice().sort((a, b) => a - b);
    assert.deepEqual(ranks, sortedCopy, 'palette order follows the availability rank after the response');
    const inStock = after.filter((value) => rankOf(value) === 0);
    assert.equal(inStock.length, 6, 'six in-stock colours');
    assert.deepEqual(after.slice(0, 6), inStock, 'the six in-stock colours lead the palette');
    assert.equal(after[after.length - 1], '014', 'the not-combinable restock colour is last');
    assert.equal(group.container.children.includes(selected), true, 'selected option node survived');
    assert.equal(selected.input.checked, true, 'selected option stays checked');
    """
    _run_node(_harness(body))


def test_d32_sort_after_hydration_covers_24_option_palette() -> None:
    body = r"""
    // 24 options: under the old threshold rebuild was a no-op and the palette
    // stayed interleaved after the stock response; D32 removes the threshold.
    const options = [];
    for (let i = 1; i <= 24; i += 1) {
      const state = i % 2 === 0 ? 'restock' : 'in-stock';
      options.push(_option(String(100 - i), state));
    }
    const group = _group(options);
    const scope = _root([group]);
    global.fetch = () => Promise.resolve({
      ok: true,
      json: async () => ({
        items: options.map((option) => ({
          label: option.label.attrs.title,
          productId: 'v',
          orderable: option.label.attrs['data-hollywool-variant-stock-state'] === 'in-stock',
          availableStock: 0,
          stock: 0,
        })),
      }),
    });
    hydrateLargeVisualConfiguratorMedia(group);
    await flushMicrotasks();
    await flushMicrotasks();

    const ranks = group.container.children.map((option) => getVariantOptionAvailabilityRank(option));
    assert.deepEqual(ranks, ranks.slice().sort((a, b) => a - b), '24-option palette is re-ordered after the stock response');
    assert.equal(ranks[0], 0, 'in-stock colours come first');
    assert.equal(ranks[ranks.length - 1], 1, 'restock colours follow');
    """
    _run_node(_harness(body))


def test_d32_sort_preserves_keyboard_focus_after_deferred_response() -> None:
    """Review return 06.10 (P1): re-appending palette nodes must not drop the
    keyboard focus of the selected option or the palette scroll."""
    body = r"""
    // Mayflower shape, deferred stock response, focused checked option.
    const values = [
      ['001', 'restock', ''], ['002', 'restock', ''], ['003', 'in-stock', ''],
      ['004', 'restock', ''], ['005', 'restock', ''], ['006', 'in-stock', ''],
    ];
    const options = values.map(([value, state, extra]) => _option(value, state, extra, false, value === '003'));
    const group = _group(options);
    const scope = _root([group]);
    group.container.scrollLeft = 120;
    group.container.scrollTop = 24;

    let resolveFetch;
    global.fetch = () => new Promise((resolve) => { resolveFetch = resolve; });
    hydrateLargeVisualConfiguratorMedia(group);
    const focused = options[2].input;
    focused.focus();
    assert.equal(document.activeElement, focused, 'option is focused before the response');

    resolveFetch({
      ok: true,
      json: async () => ({
        items: values.map(([value, state]) => ({
          label: value,
          productId: 'v-' + value,
          orderable: state === 'in-stock',
          availableStock: state === 'in-stock' ? 5 : 0,
          stock: 0,
        })),
      }),
    });
    await flushMicrotasks();
    await flushMicrotasks();

    assert.equal(document.activeElement, focused, 'keyboard focus survives the re-append');
    assert.equal(focused.checked, true, 'selection survives');
    const states = group.container.children.map((option) => option.label.attrs['data-hollywool-variant-stock-state']);
    assert.deepEqual(states.slice(0, 2), ['in-stock', 'in-stock'], 'in-stock lead the palette');
    assert.equal(group.container.scrollLeft, 120, 'palette scroll left restored');
    assert.equal(group.container.scrollTop, 24, 'palette scroll top restored');
    """
    _run_node(_harness(body))


def test_d32_rebuild_preserves_keyboard_focus_and_scroll() -> None:
    body = r"""
    // >24 wrapper palette: the viewport teardown rebuilds the sections; focus
    // and scroll must come back to the same option.
    const options = [];
    for (let i = 1; i <= 26; i += 1) {
      options.push(_option(String(100 - i), i % 3 === 0 ? 'in-stock' : 'restock'));
    }
    const viewport = makeEl('hw-colour-configurator__viewport');
    let viewportOptions = options.slice();
    viewport.querySelectorAll = () => viewportOptions.slice();
    Object.defineProperty(viewport, 'textContent', {
      set() {
        if (viewportOptions.some((option) => option.input === document.activeElement || option.label === document.activeElement)) {
          document.activeElement = document.body;
        }
        viewportOptions = [];
        viewport.children = [];
        viewport.childNodes = [];
      },
      get() { return ''; },
    });
    viewport.scrollLeft = 64;
    viewport.scrollTop = 8;
    const wrapper = makeEl('hw-colour-configurator is-hw-visual-configurator');
    attachLookup(wrapper, { 'hw-colour-configurator__viewport': viewport });
    const group = _group(options);
    group._wrapper = wrapper;
    group.classList.add('is-hw-large-colour-configurator');
    group.classList.add('is-hw-visual-configurator');

    const focused = options[4].input;
    focused.focus();
    assert.equal(document.activeElement, focused, 'option is focused before the rebuild');
    rebuildLargeColourConfiguratorSections(group);

    assert.equal(document.activeElement, focused, 'keyboard focus survives the section rebuild');
    assert.equal(viewport.scrollLeft, 64, 'viewport scroll left restored');
    assert.equal(viewport.scrollTop, 8, 'viewport scroll top restored');
    const grids = viewport.children.map((section) => section.children.find((child) => String(child.className).indexOf('hw-colour-configurator__grid') !== -1));
    const available = grids[0].children.map((option) => getVariantOptionAvailabilityRank(option));
    assert.equal(available.every((rank) => rank === 0 || rank === 1), true, 'available section holds only buyable ranks');
    assert.equal(available[0], 0, 'available section starts with in-stock');
    """
    _run_node(_harness(body))


def test_d32_failed_hydration_stays_retryable_and_does_not_flag() -> None:
    body = r"""
    const group = _group([_option('001', 'in-stock'), _option('002', 'restock')]);
    let calls = 0;
    global.fetch = () => {
      calls += 1;
      return Promise.reject(new Error('network down'));
    };
    hydrateLargeVisualConfiguratorMedia(group);
    await flushMicrotasks();
    assert.equal(group.dataset.hollywoolVisualMediaHydrated, undefined, 'failure does not set the hydrated flag');
    assert.equal(group.dataset.hollywoolVisualMediaLoading, undefined, 'failure clears the in-flight marker');
    hydrateLargeVisualConfiguratorMedia(group);
    assert.equal(calls, 2, 'a failed response can be retried');
    """
    _run_node(_harness(body))


def test_d32_restock_state_is_not_erased_by_endpoint_cannot_ship() -> None:
    body = r"""
    const option = _option('004', 'restock');
    // Endpoint: cannot ship now (availableStock 0) — not a counter-proof
    // against the data-marked backorder.
    applyLargeVisualConfiguratorStockState(option, option.label, { orderable: false, availableStock: 0, stock: 0 });
    assert.equal(option.label.attrs['data-hollywool-variant-stock-state'], 'restock', 'restock survives orderable:false');

    applyLargeVisualConfiguratorStockState(option, option.label, { orderable: true, availableStock: 7, stock: 7 });
    assert.equal(option.label.attrs['data-hollywool-variant-stock-state'], 'in-stock', 'proven in-stock may replace restock');

    const plain = _option('005', '');
    applyLargeVisualConfiguratorStockState(plain, plain.label, { orderable: false, availableStock: 0, stock: 0 });
    assert.equal(plain.label.attrs['data-hollywool-variant-stock-state'], 'sold-out', 'no prior state: endpoint decides');

    const noSignal = _option('006', '');
    applyLargeVisualConfiguratorStockState(noSignal, noSignal.label, {});
    assert.equal(noSignal.label.attrs['data-hollywool-variant-stock-state'], undefined, 'ambiguous item keeps the palette unknown');
    """
    _run_node(_harness(body))


def test_d32_large_palette_sections_follow_rank_model() -> None:
    body = r"""
    // >24 palette with the wrapper: rebuild splits by the SAME rank model.
    const states = ['restock', 'sold-out', 'in-stock', 'restock', 'sold-out'];
    const options = [];
    for (let i = 1; i <= 25; i += 1) {
      options.push(_option(String(i), states[i % states.length]));
    }
    const unknownOption = _option('900', '');
    options.push(unknownOption);

    const viewport = makeEl('hw-colour-configurator__viewport');
    let viewportOptions = options.slice();
    viewport.querySelectorAll = () => viewportOptions.slice();
    const appended = [];
    let cleared = 0;
    Object.defineProperty(viewport, 'textContent', {
      set() { cleared += 1; viewportOptions = []; viewport.children = []; viewport.childNodes = []; },
      get() { return ''; },
    });
    viewport.appendChild = (node) => { appended.push(node); viewport.children.push(node); };

    const wrapper = makeEl('hw-colour-configurator is-hw-visual-configurator');
    attachLookup(wrapper, { 'hw-colour-configurator__viewport': viewport });

    const group = _group(options);
    group._wrapper = wrapper;
    group.classList.add('is-hw-large-colour-configurator');
    group.classList.add('is-hw-visual-configurator');

    rebuildLargeColourConfiguratorSections(group);

    assert.equal(cleared, 1, 'viewport cleared once');
    assert.equal(appended.length, 2, 'two sections: available and notify');
    const availableGrid = appended[0].children.find((child) => String(child.className).indexOf('hw-colour-configurator__grid') !== -1);
    const notifyGrid = appended[1].children.find((child) => String(child.className).indexOf('hw-colour-configurator__grid') !== -1);
    assert.ok(availableGrid, 'available section grid exists');
    assert.ok(notifyGrid, 'notify section grid exists');

    const availableRanks = availableGrid.children.map((option) => getVariantOptionAvailabilityRank(option));
    assert.equal(availableRanks.every((r) => r <= 1 || r === 3), true, 'available section holds in-stock, orderable backorder and retained unknown');
    const availableTitles = availableGrid.children.map((option) => option.label.attrs.title);
    const availableValues = availableTitles.map(Number);
    const inStockValues = availableTitles.filter((t) => getVariantOptionAvailabilityRank(availableGrid.children[availableTitles.indexOf(t)]) === 0).map(Number);
    assert.equal(availableValues[0] === 3 || inStockValues.indexOf(availableValues[0]) !== -1, true, 'available section starts with in-stock or sorted value');
    const restockTitles = availableTitles.filter((t) => states[Number(t) % states.length] === 'restock');
    assert.equal(
      availableTitles.indexOf(restockTitles[restockTitles.length - 1]) > availableTitles.indexOf(inStockValues.sort((a, b) => a - b)[inStockValues.length - 1].toString()),
      true,
      'backorder colours follow the in-stock ones within the available section',
    );

    const notifyRanks = notifyGrid.children.map((option) => getVariantOptionAvailabilityRank(option));
    assert.equal(notifyRanks.every((r) => r === 2), true, 'notify section holds only proven-unavailable colours');
    const titlesAfter = availableGrid.children.map((option) => option.label.attrs.title);
    assert.equal(titlesAfter[titlesAfter.length - 1], '900', 'unknown is retained explicitly at the end of the available block');
    """
    _run_node(_harness(body))


def test_d32_dist_bundle_matches_source() -> None:
    assert MAIN_JS.read_text(encoding="utf-8") == DIST_JS.read_text(encoding="utf-8")


# ---------------------------------------------------------------- D32: browser focus gate

_BROWSER_PALETTE_HTML = """
<!doctype html><html><body>
<form data-variant-switch="true" data-variant-switch-options='{"url":"https://hw-test.local/detail/0f7ec2c90102030405060708090a0b0c/switch","pageType":"product_detail"}'></form>
<div id="regular" class="product-detail-configurator-group">
  <div class="product-detail-configurator-options">{regular_options}</div>
</div>
<div id="large" class="product-detail-configurator-group is-hw-large-colour-configurator is-hw-visual-configurator">
  <div class="hw-colour-configurator"><div class="hw-colour-configurator__viewport" id="large-viewport" style="max-height:220px;overflow:auto;">{large_options}</div></div>
</div>
</body></html>
"""

_BROWSER_OPTION_HTML = (
    '<div class="product-detail-configurator-option">'
    '<input class="product-detail-configurator-option-input" type="radio" name="g{group}" id="{input_id}" value="{value}"{checked}>'
    '<label class="product-detail-configurator-option-label is-display-color" title="{value}" '
    'data-hollywool-variant-stock-state="{state}" for="{input_id}">{value}</label></div>'
)


def _browser_injection() -> str:
    return """
const largeColourConfiguratorLabels = {
  available: 'Available colours',
  notify: 'Notify me',
  availableOptions: 'Available options',
  showAll: 'Show all',
  showFewer: 'Show fewer',
  showAllOptions: 'Show all options',
  showFewerOptions: 'Show fewer options',
};
function refreshLargeColourConfiguratorVisibility() {}
function updateMobileColourPickerSummary() {}
function storefrontUrl(value) { return 'https://hw-test.local' + value; }
function getDetailParentProductId() { return '0f7ec2c90102030405060708090a0b0c'; }
""" + _extracted_functions() + """
window.__hw = {
  hydrate: hydrateLargeVisualConfiguratorMedia,
  groups: {
    regular: document.querySelector('#regular'),
    large: document.querySelector('#large'),
  },
};
"""


@pytest.fixture(scope="module")
def chromium_browser():
    pytest.importorskip("playwright")
    from playwright.sync_api import sync_playwright

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True)
        yield browser
        browser.close()


@pytest.mark.parametrize(("width", "height"), [(1440, 900), (390, 844)])
def test_d32_focus_survives_deferred_response_in_browser(
    chromium_browser, tmp_path, width, height
) -> None:
    """Real-browser gate for the review return 06.10 (P1): after the deferred
    stock response the palette re-order must keep the keyboard focus on the
    selected option, the checked state and the palette scroll — on the regular
    (sort) palette and on the >24 (rebuild) palette, desktop and mobile."""
    regular_values = [
        ("001", "restock"), ("002", "restock"), ("003", "in-stock"),
        ("004", "restock"), ("005", "restock"), ("006", "in-stock"),
        ("007", "restock"), ("008", "restock"), ("009", "restock"),
        ("010", "restock"), ("011", "restock"), ("012", "restock"),
        ("013", "restock"), ("014", "restock"), ("015", "restock"),
        ("016", "in-stock"), ("017", "in-stock"), ("018", "restock"),
        ("019", "restock"), ("020", "in-stock"),
    ]
    regular_options = "".join(
        _BROWSER_OPTION_HTML.format(group=1, input_id=f"opt-{value}", value=value, state=state, checked=" checked" if value == "012" else "")
        for value, state in regular_values
    )
    large_values = [(str(100 - i), "in-stock" if i % 3 == 0 else "restock") for i in range(1, 27)]
    large_options = "".join(
        _BROWSER_OPTION_HTML.format(group=2, input_id=f"opt-l-{value}", value=value, state=state, checked="")
        for value, state in large_values
    )
    html = (
        _BROWSER_PALETTE_HTML
        .replace("{regular_options}", regular_options)
        .replace("{large_options}", large_options)
    )

    held = []

    def handle(route):
        if "/hollywool/product-card-options/" in route.request.url:
            held.append(route)
            return
        route.fulfill(status=200, content_type="text/html", body=html)

    def release(items: list[dict]) -> None:
        route = held.pop(0)
        route.fulfill(status=200, content_type="application/json", body=json.dumps({"items": items}))

    context = chromium_browser.new_context(viewport={"width": width, "height": height})
    page = context.new_page()

    def states_of(group_id: str) -> list[str]:
        return page.evaluate(
            "(gid) => Array.from(document.querySelectorAll('#' + gid + ' .product-detail-configurator-option label'))"
            ".map((label) => label.getAttribute('data-hollywool-variant-stock-state'))",
            group_id,
        )

    page.route("**/*", handle)
    page.goto("https://hw-test.local/palette.html", wait_until="load")
    page.add_script_tag(content=_browser_injection())

    # Regular palette: hold the stock response, focus the selected option.
    page.evaluate("window.__hw.hydrate(window.__hw.groups.regular)")
    page.wait_for_timeout(300)
    assert len(held) == 1, "stock response is deferred by the route"
    page.focus("#opt-012")
    before = states_of("regular")
    assert before.count("in-stock") == 5, "SSR order is interleaved before the response"
    assert before[0] != "in-stock" or before[1] != "in-stock", "palette not yet sorted"

    release([
        {"label": value, "productId": "v-" + value, "orderable": state == "in-stock", "availableStock": 5 if state == "in-stock" else 0, "stock": 0}
        for value, state in regular_values
    ])
    page.wait_for_function(
        "() => document.querySelectorAll('#regular .product-detail-configurator-option label')[0]"
        "?.getAttribute('data-hollywool-variant-stock-state') === 'in-stock'",
        timeout=10_000,
    )
    after = states_of("regular")
    assert after[:5] == ["in-stock"] * 5, "five in-stock colours lead the palette after the response"
    assert page.evaluate("document.activeElement && document.activeElement.id") == "opt-012", (
        "keyboard focus stays on the selected option (review P1)"
    )
    assert page.evaluate("document.querySelector('#opt-012').checked") is True, "selection survives"

    # Large palette (>24, wrapper rebuild): scroll the viewport, focus an option
    # near the bottom — focusing scrolls it into view, so the captured value is
    # the real pre-reorder scroll position the restore must return to.
    page.evaluate("document.querySelector('#large-viewport').scrollTop = 64")
    page.focus("#opt-l-74")
    captured_scroll = page.evaluate("document.querySelector('#large-viewport').scrollTop")
    assert captured_scroll > 0, "focusing the bottom option scrolled the viewport"
    page.evaluate("window.__hw.hydrate(window.__hw.groups.large)")
    page.wait_for_timeout(300)
    assert len(held) == 1, "large-palette stock response is deferred by the route"
    release([
        {"label": value, "productId": "v-" + value, "orderable": state == "in-stock", "availableStock": 5 if state == "in-stock" else 0, "stock": 0}
        for value, state in large_values
    ])
    page.wait_for_function(
        "() => document.querySelectorAll('#large-viewport .hw-colour-configurator__section').length >= 1",
        timeout=10_000,
    )
    assert page.evaluate("document.activeElement && document.activeElement.id") == "opt-l-74", (
        "keyboard focus survives the >24 section rebuild (review P1)"
    )
    assert page.evaluate("document.querySelector('#large-viewport').scrollTop") == captured_scroll, (
        "viewport scroll restored to the pre-reorder position"
    )
    context.close()


# ---------------------------------------------------------------- D33: one card price fact

D33_CASES = {
    # Terra-like: displayParent, cheapest offer 13.46 / list 15.83 (−15.03%),
    # cheapest variant Lime Sorbet is loaded and buyable.
    "terra_buyable": {
        "product": {
            "id": "terra-parent",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 17.99, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "lime", "hasRange": True},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 13.46, "listPrice": {"price": 15.83, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None},
            "children": [
                {"id": "lime", "active": True, "availableStock": 6, "stock": 6, "minPurchase": 1},
                {"id": "jade", "active": True, "availableStock": 0, "stock": 0, "minPurchase": 1},
            ],
        },
    },
    # Same family, but the variant carrying the cheapest price cannot be bought.
    "terra_cheapest_unbuyable": {
        "product": {
            "id": "terra-parent",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 17.99, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "lime", "hasRange": True},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 13.46, "listPrice": {"price": 15.83, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None},
            "children": [
                {"id": "lime", "active": True, "availableStock": 0, "stock": 0, "minPurchase": 1},
                {"id": "jade", "active": True, "availableStock": 9, "stock": 9, "minPurchase": 1},
            ],
        },
    },
    # Two-price range: no single prior-price basis, badge and strikethrough hide.
    # The JSON fixture emulates the CalculatedPriceCollection API surface: the
    # templates call .count and .last on it.
    "range": {
        "product": {
            "id": "range-product",
            "parentId": "parent",
            "calculatedPrice": {"unitPrice": 5.0, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": {"count": 2, "0": {"unitPrice": 5.0, "listPrice": None}, "1": {"unitPrice": 6.0, "listPrice": None}, "last": {"unitPrice": 6.0, "listPrice": None}},
            "variantListingConfig": {"displayParent": False},
            "cheapestPrice": {"variantId": "self", "hasRange": False},
            "active": True,
            "availableStock": 2,
            "stock": 2,
            "minPurchase": 1,
        },
    },
    # Socktober (owner 2026-10-07): a range whose MINIMUM (displayed From)
    # price carries the list price keeps the strikethrough and the badge.
    "range_with_listprice": {
        "product": {
            "id": "range-sale",
            "parentId": "parent",
            "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": {"count": 2, "0": {"unitPrice": 7.25, "listPrice": None}, "1": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}}, "last": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}}},
            "variantListingConfig": {"displayParent": False},
            "cheapestPrice": {"variantId": "self", "hasRange": False},
            "active": True,
            "availableStock": 2,
            "stock": 2,
            "minPurchase": 1,
        },
    },
    # Displayed parent: the family-cheapest variant is loaded and sold out;
    # the displayed From price carries its own list basis, so the mark pair
    # shows — loaded children and their stock are irrelevant to the price fact.
    "cheapest_unbuyable_rescued_by_same_offer": {
        "product": {
            "id": "rescued-parent",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "lime", "hasRange": True},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None},
            "children": [
                {"id": "lime", "active": True, "availableStock": 0, "stock": 0, "minPurchase": 1},
                {"id": "black", "active": True, "availableStock": 6, "stock": 6, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None}},
            ],
        },
    },
    # Same displayed basis, no loaded child at the advertised price: the mark
    # pair still shows — the displayed From price documents its own former
    # price (owner 2026-10-09).
    "cheapest_unbuyable_no_same_offer": {
        "product": {
            "id": "unrescued-parent",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "lime", "hasRange": True},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None},
            "children": [
                {"id": "lime", "active": True, "availableStock": 0, "stock": 0, "minPurchase": 1},
                {"id": "mint", "active": True, "availableStock": 6, "stock": 6, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 6.99, "listPrice": {"price": 7.25, "percentage": 3.59}, "regulationPrice": None, "referencePrice": None}},
            ],
        },
    },
    # The displayed family cheapest carries its own basis: the mark pair shows
    # even when no loaded child reproduces the offer at that price.
    "cheapest_unbuyable_displayed_basis": {
        "product": {
            "id": "no-basis-rescue",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "lime", "hasRange": True},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None},
            "children": [
                {"id": "lime", "active": True, "availableStock": 0, "stock": 0, "minPurchase": 1},
                {"id": "black", "active": True, "availableStock": 6, "stock": 6, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 6.16, "listPrice": None, "regulationPrice": None, "referencePrice": None}},
            ],
        },
    },
    # Заказуемый сиблинг с тем же unit price, но другой list-базой больше ни на
    # что не влияет: базис читается с показанной цены семьи (7.25 / −15%),
    # детский оффер игнорируется (владелец 09.10.2026).
    "rescue_rejects_different_list_basis": {
        "product": {
            "id": "wrong-basis-parent",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "lime", "hasRange": True},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None},
            "children": [
                {"id": "lime", "active": True, "availableStock": 0, "stock": 0, "minPurchase": 1},
                {"id": "black", "active": True, "availableStock": 6, "stock": 6, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 6.16, "listPrice": {"price": 8.0, "percentage": 23.0}, "regulationPrice": None, "referencePrice": None}},
            ],
        },
    },
    # Показанная цена семьи несёт свой list-базис; advanced-тир ребёнка роли
    # не играет — пара «бейдж + зачёркивание» печатается из показанной цены
    # (владелец 09.10.2026).
    "rescue_reads_advanced_tier_of_child": {
        "product": {
            "id": "advanced-tier-parent",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "lime", "hasRange": True},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None},
            "children": [
                {"id": "lime", "active": True, "availableStock": 0, "stock": 0, "minPurchase": 1},
                {"id": "black", "active": True, "availableStock": 6, "stock": 6, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 6.16, "listPrice": None, "regulationPrice": None, "referencePrice": None},
                 "calculatedPrices": {"count": 1, "last": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}}}},
            ],
        },
    },
    # Диапазон с listPrice И regulationPrice на цене «От»: бейдж и зачёркивание
    # из list-базиса показанной цены плюс независимая штатная строка
    # «previously …» (владелец 09.10.2026).
    "range_with_list_and_regulation": {
        "product": {
            "id": "range-regulation",
            "parentId": "parent",
            "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": {"count": 2,
                                 "0": {"unitPrice": 7.25, "listPrice": None},
                                 "1": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": {"price": 7.25}},
                                 "last": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": {"price": 7.25}}},
            "variantListingConfig": {"displayParent": False},
            "cheapestPrice": {"variantId": "self", "hasRange": False},
            "active": True,
            "availableStock": 2,
            "stock": 2,
            "minPurchase": 1,
        },
    },
    # PR #1664 review round 2 (P3-2): покрытие ветки «ребёнок даёт базис из
    # advanced-тира» — у семейной минимальной НЕТ своего listPrice, базис читается
    # из calculatedPrices.last загруженного ребёнка (владелец 09.10.2026).
    "advanced_tier_basis": {
        "product": {
            "id": "advanced-tier-basis-parent",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "lime", "hasRange": True},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 6.16, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "children": [
                {"id": "lime", "active": True, "availableStock": 0, "stock": 0, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 6.16, "listPrice": None, "regulationPrice": None, "referencePrice": None}},
                {"id": "black", "active": True, "availableStock": 6, "stock": 6, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 6.16, "listPrice": None, "regulationPrice": None, "referencePrice": None},
                 "calculatedPrices": {"count": 1, "last": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}}}},
            ],
        },
    },
    # Диапазонный displayParent, самый дешёвый вариант НЕ среди загруженных
    # детей: показанная цена «От» сама несёт свой list-базис — пара
    # «бейдж + зачёркивание» показывается и без загруженного носителя
    # (владелец 09.10.2026).
    "range_unproven_cheapest_displayed_basis": {
        "product": {
            "id": "range-ghost-parent",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": {"count": 2,
                                 "0": {"unitPrice": 7.25, "listPrice": None},
                                 "1": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}},
                                 "last": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}}},
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "ghost", "hasRange": True},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None},
            "children": [
                {"id": "full-price-a", "active": True, "availableStock": 9, "stock": 9, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None}},
                {"id": "full-price-b", "active": True, "availableStock": 9, "stock": 9, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None}},
            ],
        },
    },
    # Тот же диапазонный родитель: показанная цена «От» несёт свой list-базис —
    # скидка показывается независимо от загруженных детей (владелец 09.10.2026).
    "range_unproven_rescued_by_proof": {
        "product": {
            "id": "range-proof-parent",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": {"count": 2,
                                 "0": {"unitPrice": 7.25, "listPrice": None},
                                 "1": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}},
                                 "last": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}}},
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "ghost", "hasRange": True},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None},
            "children": [
                {"id": "full-price-a", "active": True, "availableStock": 9, "stock": 9, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 7.25, "listPrice": None, "regulationPrice": None, "referencePrice": None}},
                {"id": "same-offer-b", "active": True, "availableStock": 9, "stock": 9, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 6.16, "listPrice": {"price": 7.25, "percentage": 15.03}, "regulationPrice": None, "referencePrice": None}},
            ],
        },
    },
    # Single product that is itself the cheapest variant.
    "single_buyable": {
        "product": {
            "id": "single",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 8.99, "listPrice": {"price": 11.99, "percentage": 25.02}, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": False},
            "cheapestPrice": {"variantId": "single", "hasRange": False},
            "availableStock": 3,
            "stock": 3,
            "minPurchase": 1,
            "active": True,
        },
    },
    "single_unbuyable": {
        "product": {
            "id": "single",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 8.99, "listPrice": {"price": 11.99, "percentage": 25.02}, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": False},
            "cheapestPrice": {"variantId": "single", "hasRange": False},
            "availableStock": 0,
            "stock": 0,
            "minPurchase": 1,
            "active": True,
        },
    },
    # A child card displays its own calculatedPrice even when the family
    # cheapest variant is a different, unloaded sibling.  Availability must
    # follow that same displayed-offer branch, not the family cheapest id.
    "child_self_buyable_cheapest_sibling": {
        "product": {
            "id": "expensive-child",
            "parentId": "parent",
            "calculatedPrice": {"unitPrice": 8.99, "listPrice": {"price": 11.99, "percentage": 25.02}, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": False},
            "cheapestPrice": {"variantId": "cheap-sibling", "hasRange": False},
            "active": True,
            "availableStock": 2,
            "stock": 2,
            "minPurchase": 1,
            "children": [],
        },
    },
    "child_self_unbuyable_cheapest_sibling": {
        "product": {
            "id": "expensive-child",
            "parentId": "parent",
            "calculatedPrice": {"unitPrice": 8.99, "listPrice": {"price": 11.99, "percentage": 25.02}, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": False},
            "cheapestPrice": {"variantId": "cheap-sibling", "hasRange": False},
            "active": True,
            "availableStock": 0,
            "stock": 0,
            "minPurchase": 1,
            "children": [],
        },
    },
    # Missing stock is unknown, not out-of-stock: legacy card fixtures and
    # unloaded availability must keep the native sale claim. Explicit 0 and
    # positive stock remain proven self-offer states.
    "child_self_unknown_cheapest_sibling": {
        "product": {
            "id": "expensive-child",
            "parentId": "parent",
            "calculatedPrice": {"unitPrice": 8.99, "listPrice": {"price": 11.99, "percentage": 25.02}, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": False},
            "cheapestPrice": {"variantId": "cheap-sibling", "hasRange": False},
            "active": True,
            "children": [],
        },
    },
    "child_self_known_positive_cheapest_sibling": {
        "product": {
            "id": "expensive-child",
            "parentId": "parent",
            "calculatedPrice": {"unitPrice": 8.99, "listPrice": {"price": 11.99, "percentage": 25.02}, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": False},
            "cheapestPrice": {"variantId": "cheap-sibling", "hasRange": False},
            "active": True,
            "availableStock": 2,
            "stock": 2,
            "minPurchase": 1,
            "children": [],
        },
    },
    # No comparison basis at all.
    "no_basis": {
        "product": {
            "id": "plain",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 12.5, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": False},
            "cheapestPrice": {"variantId": "plain", "hasRange": False},
            "active": True,
            "availableStock": 2,
            "stock": 2,
            "minPurchase": 1,
        },
    },
}


def _render_d33(cases: dict) -> dict:
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as fh:
        json.dump({"cases": cases}, fh)
    proc = subprocess.run(
        ["php", str(RENDER_PHP), fh.name],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=False,
    )
    Path(fh.name).unlink(missing_ok=True)
    assert proc.returncode == 0, proc.stderr or proc.stdout
    return json.loads(proc.stdout)


@pytest.mark.parametrize(
    ("case", "surface", "needle", "present"),
    [
        # Owner 2026-10-09 (live gate 10:24: the rollout went 30 badges → 0):
        # the basis of the DISPLAYED offer shows as the badge + struck former
        # price pair — its own list price, or the list price of a loaded
        # variant at exactly the displayed unit price. «From …» families show
        # the pair too (Directive 98/6/EC art. 6a); availability is never
        # consulted. Ranges without any basis stay quiet.
        ("terra_buyable", "badge", "badge-discount", True),
        ("terra_buyable", "price", "From", True),
        ("terra_buyable", "price", "13.46", True),
        ("terra_buyable", "price", "list-price-price", True),
        # Availability is never consulted: a sold-out cheapest changes nothing.
        ("terra_cheapest_unbuyable", "badge", "badge-discount", True),
        ("terra_cheapest_unbuyable", "price", "list-price-price", True),
        ("terra_cheapest_unbuyable", "price", "13.46", True),
        ("terra_cheapest_unbuyable", "price", "hw-card-unavailable-min-hint", False),
        # Range: no single basis, nothing claimed.
        ("range", "badge", "badge-discount", False),
        ("range", "price", "list-price-price", False),
        ("range", "price", "From", True),
        # A range whose From price carries the list price: the displayed From
        # price documents its own former price — badge + strike.
        ("range_with_listprice", "badge", "badge-discount", True),
        ("range_with_listprice", "price", "From", True),
        ("range_with_listprice", "price", "6.16", True),
        ("range_with_listprice", "price", "list-price-price", True),
        ("range_with_listprice", "price", "previously", False),
        # D33-era "sibling rescue" is gone: every mark below comes from the
        # DISPLAYED family cheapest price, which carries its own list basis in
        # these fixtures (owner 2026-10-09); what the loaded children sell is
        # irrelevant to the price fact.
        ("cheapest_unbuyable_rescued_by_same_offer", "badge", "badge-discount", True),
        ("cheapest_unbuyable_rescued_by_same_offer", "price", "6.16", True),
        ("cheapest_unbuyable_rescued_by_same_offer", "price", "From", True),
        ("cheapest_unbuyable_rescued_by_same_offer", "price", "list-price-price", True),
        ("cheapest_unbuyable_no_same_offer", "badge", "badge-discount", True),
        ("cheapest_unbuyable_no_same_offer", "price", "list-price-price", True),
        ("cheapest_unbuyable_no_same_offer", "price", "6.16", True),
        ("cheapest_unbuyable_displayed_basis", "badge", "badge-discount", True),
        ("cheapest_unbuyable_displayed_basis", "price", "list-price-price", True),
        ("rescue_rejects_different_list_basis", "badge", "badge-discount", True),
        ("rescue_rejects_different_list_basis", "price", "6.16", True),
        ("rescue_reads_advanced_tier_of_child", "badge", "badge-discount", True),
        ("rescue_reads_advanced_tier_of_child", "price", "From", True),
        # Advanced-tier basis (P3-2): the cheapest has no list of its own; the
        # loaded child's advanced tier lends the basis — badge + strike.
        ("advanced_tier_basis", "badge", "badge-discount", True),
        ("advanced_tier_basis", "price", "From", True),
        ("advanced_tier_basis", "price", "list-price-price", True),
        ("advanced_tier_basis", "price", "6.16", True),
        # Range with list+regulation on the From price: badge + strike from the
        # list basis of the displayed price, plus the independent native
        # «previously» row.
        ("range_with_list_and_regulation", "badge", "badge-discount", True),
        ("range_with_list_and_regulation", "price", "previously", True),
        ("range_with_list_and_regulation", "price", "regulation-price", True),
        ("range_with_list_and_regulation", "price", "From", True),
        ("range_with_list_and_regulation", "price", "list-price-price", True),
        ("range_unproven_cheapest_displayed_basis", "badge", "badge-discount", True),
        ("range_unproven_cheapest_displayed_basis", "price", "list-price-price", True),
        ("range_unproven_cheapest_displayed_basis", "price", "6.16", True),
        ("range_unproven_rescued_by_proof", "badge", "badge-discount", True),
        ("range_unproven_rescued_by_proof", "price", "From", True),
        ("range_unproven_rescued_by_proof", "price", "list-price-price", True),
        # Single offers: native shows the badge and the struck price whenever
        # the displayed price carries a list price — stock is irrelevant. The
        # sold-out variant is the наряд gate: red under D33, green natively.
        ("single_buyable", "badge", "badge-discount", True),
        ("single_buyable", "price", "list-price-price", True),
        ("single_buyable", "price", "11.99", True),
        ("single_buyable", "price", "previously", False),
        ("single_unbuyable", "badge", "badge-discount", True),
        ("single_unbuyable", "price", "list-price-price", True),
        ("single_unbuyable", "price", "8.99", True),
        ("single_unbuyable", "price", "hw-card-unavailable-min-hint", False),
        # A child card shows its own calculated offer, buyable or not.
        ("child_self_buyable_cheapest_sibling", "badge", "badge-discount", True),
        ("child_self_buyable_cheapest_sibling", "price", "8.99", True),
        ("child_self_unbuyable_cheapest_sibling", "badge", "badge-discount", True),
        ("child_self_unbuyable_cheapest_sibling", "price", "list-price-price", True),
        ("child_self_unknown_cheapest_sibling", "badge", "badge-discount", True),
        ("child_self_unknown_cheapest_sibling", "price", "previously", False),
        ("child_self_known_positive_cheapest_sibling", "price", "8.99", True),
        # No basis: no sale claim.
        ("no_basis", "badge", "badge-discount", False),
        ("no_basis", "price", "list-price-price", False),
    ],
)
def test_native_card_price_fact(case: str, surface: str, needle: str, present: bool) -> None:
    out = _render_d33({case: D33_CASES[case]})
    html = out[case][surface]
    if present:
        assert needle in html, f"{case}/{surface}: expected {needle!r} in {html!r}"
    else:
        assert needle not in html, f"{case}/{surface}: expected {needle!r} absent in {html!r}"


def test_rejects_a_child_basis_that_is_not_the_shown_one() -> None:
    """PR #1664 review round 2 (P3-1): the badge and the former price are
    printed from the basis of the SHOWN family price (€7.25, −15%); the loaded
    sibling's different list basis (€8.00, −23%) does not leak into the card."""
    out = _render_d33({"rescue_rejects_different_list_basis": D33_CASES["rescue_rejects_different_list_basis"]})
    html = out["rescue_rejects_different_list_basis"]
    assert "badge-discount" in html["badge"] and "\u221215%" in html["badge"], html["badge"]
    assert "\u20ac7.25" in html["price"], html["price"]
    assert "\u20ac8.00" not in html["price"], html["price"]
    assert "\u221223%" not in html["badge"], html["badge"]


def test_unavailable_discounted_still_shows_native_badge_and_struck_price() -> None:
    """Native contract: a sold-out offer keeps its badge and struck price —
    availability never gates a discount; no hint comments on stock."""
    product = {
        "id": "sold-out-regulation",
        "parentId": None,
        "calculatedPrice": {
            "unitPrice": 13.46,
            "listPrice": {"price": 15.83, "percentage": 15.03},
            "regulationPrice": {"price": 15.83},
            "referencePrice": None,
        },
        "calculatedPrices": [],
        "variantListingConfig": {"displayParent": False},
        "cheapestPrice": {"variantId": "sold-out-regulation", "hasRange": False},
        "active": True,
        "availableStock": 0,
        "stock": 0,
        "minPurchase": 1,
    }

    out = _render_d33({"case": {"product": product}})["case"]
    assert "badge-discount" in out["badge"], out["badge"]
    assert "−15%" in out["badge"], out["badge"]
    assert "€13.46" in out["price"], out["price"]
    assert "list-price-price" in out["price"], out["price"]
    assert "€15.83" in out["price"], out["price"]
    assert "previously €15.83" in out["price"], out["price"]
    assert "hw-card-unavailable-min-hint" not in out["price"], out["price"]


def test_badge_reads_the_parent_row_and_panel_reads_the_cheapest_offer() -> None:
    """With the parent row carrying the basis and the family cheapest arriving
    without one, the ONE overlay (docs/kb/STOREFRONT_PRICE_OVERLAYS.md) adopts
    the basis from the loaded variant at exactly the displayed €8.29: badge AND
    struck former price render together — availability of the sold-out variant
    does not matter."""
    parent_row_basis = {
        "product": {
            "id": "divergence-parent",
            "parentId": None,
            "calculatedPrice": {"unitPrice": 8.29, "listPrice": {"price": 9.75, "percentage": 14.97}, "regulationPrice": None, "referencePrice": None},
            "calculatedPrices": [],
            "variantListingConfig": {"displayParent": True},
            "active": True,
            "cheapestPrice": {"variantId": "chee", "hasRange": False},
            "cheapestPriceContainer": {"value": {"a": {"default": 1}}},
            "calculatedCheapestPrice": {"unitPrice": 8.29, "listPrice": None, "regulationPrice": None, "referencePrice": None},
            "availableStock": 50,
            "stock": 50,
            "minPurchase": 1,
            "children": [
                {"id": "chee", "active": True, "availableStock": 0, "stock": 0, "minPurchase": 1},
                {"id": "black", "active": True, "availableStock": 9, "stock": 9, "minPurchase": 1,
                 "calculatedPrice": {"unitPrice": 8.29, "listPrice": {"price": 9.75, "percentage": 14.97}, "regulationPrice": None, "referencePrice": None}},
            ],
        }
    }
    rendered = _render_d33({"divergence": parent_row_basis})["divergence"]

    assert "badge-discount" in rendered["badge"] and "−15%" in rendered["badge"], rendered["badge"]
    assert "€8.29" in rendered["price"], rendered["price"]
    assert "list-price-price" in rendered["price"], "the overlay strikes the adopted former price"
    assert "€9.75" in rendered["price"], rendered["price"]
    assert "Sale price:" in rendered["price"], rendered["price"]


def test_native_regulation_price_branch() -> None:
    """regulationPrice is native: the struck list price AND the independent
    «previously» row render together; the card has no second -N% badge and no
    sale-meta include (that is the PDP surface)."""
    case = "regulation"
    product = {
        "id": "reg",
        "parentId": None,
        "calculatedPrice": {
            "unitPrice": 13.46,
            "listPrice": {"price": 15.83, "percentage": 15.03},
            "regulationPrice": {"price": 15.83},
            "referencePrice": None,
        },
        "calculatedPrices": [],
        "variantListingConfig": {"displayParent": False},
        "cheapestPrice": {"variantId": "reg", "hasRange": False},
        "active": True,
        "availableStock": 4,
        "stock": 4,
        "minPurchase": 1,
    }
    out = _render_d33({case: {"product": product}})
    assert "badge-discount" in out[case]["badge"] and "−15%" in out[case]["badge"], out[case]["badge"]
    assert "list-price-price" in out[case]["price"], "native strikethrough renders"
    assert "previously €15.83" in out[case]["price"], "independent regulation row renders"
    assert "hw-product-card-sale-badge" not in out[case]["price"], "no badge beside the price"
    assert "hw-product-card-sale-meta" not in out[case]["price"], "sale-meta include is gone from the card"
