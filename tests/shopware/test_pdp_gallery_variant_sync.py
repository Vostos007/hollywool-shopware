import os
import subprocess
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
MAIN_JS = Path(os.environ.get(
    "PDP_GALLERY_MAIN_JS",
    ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js",
))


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


def _node(function: str, harness: str) -> None:
    completed = subprocess.run(
        ["node", "-e", harness, function],
        cwd=ROOT,
        capture_output=True,
        text=True,
        timeout=30,
    )
    assert completed.returncode == 0, completed.stderr or completed.stdout


def test_swatch_preview_does_not_overwrite_the_active_lifestyle_frame() -> None:
    """A swatch is only a preview: it cannot replace the customer-selected slide."""
    preview = _function(MAIN_JS.read_text(encoding="utf-8"), "previewVariantImage")
    harness = r"""
const assert = require('node:assert/strict');
const lifestyle = {
  attrs: {src: '/media/lifestyle-08.webp', 'data-full-image': '/media/lifestyle-08.webp', itemprop: 'image'},
  classList: { add() {}, remove() {} },
  getAttribute(name) { return this.attrs[name] ?? null; },
  setAttribute(name, value) { this.attrs[name] = value; },
  removeAttribute(name) { delete this.attrs[name]; },
  addEventListener() {},
};
const activeSlide = { dataset: { index: '7' }, classList: { contains: name => name === 'tns-slide-active' } };
lifestyle.closest = () => activeSlide;
const previewImage = { getAttribute: name => name === 'src' ? '/media/sp26-green-cone.jpg' : null };
const label = { title: 'sp26 waldgrün', querySelector: selector => selector === '.product-detail-configurator-option-image' ? previewImage : null };
global.document = {
  querySelector(selector) {
    if (selector.includes('tns-slide-active') && !selector.includes('primaryImageOfPage')) return lifestyle;
    return null;
  },
  querySelectorAll(selector) {
    return selector.includes('gallery-slider-item') ? Array.from({length: 10}, () => ({})) : [];
  },
};
eval(process.argv[1]);
previewVariantImage({ labels: [label] });
assert.equal(lifestyle.getAttribute('src'), '/media/lifestyle-08.webp');
assert.equal(lifestyle.getAttribute('data-full-image'), '/media/lifestyle-08.webp');
"""
    _node(preview, harness)


def test_swatch_preview_updates_the_cover_thumbnail_and_zoom_together() -> None:
    """At gallery index zero, a swatch preview has three matching customer-visible copies."""
    preview = _function(MAIN_JS.read_text(encoding="utf-8"), "previewVariantImage")
    harness = r"""
const assert = require('node:assert/strict');
function image(src) { return { attrs:{src, 'data-full-image':src}, classList:{add(){},remove(){}}, getAttribute(n){return this.attrs[n] ?? null}, setAttribute(n,v){this.attrs[n]=v}, removeAttribute(n){delete this.attrs[n]}, addEventListener(){} }; }
const coverImage = image('/cover/old.jpg');
const thumb = image('/thumb/old.jpg');
const zoom = image('/zoom/old.jpg');
const leadingClone = {classList:{contains:() => false}, querySelector: () => { throw new Error('quoted inactive clone'); }};
const previewImage = { getAttribute:n => n === 'src' ? '/cover/sp26.jpg' : n === 'srcset' ? '/cover/sp26 2x' : null };
const label = { title:'sp26 waldgrün', querySelector:() => previewImage };
global.document = { querySelector(selector) {
  if (selector === '.gallery-slider-single-image img.gallery-slider-image') return null;
  if (selector === '.product-detail-media .gallery-slider-item-container') return leadingClone;
  if (selector.includes('tns-slide-active') && selector.includes('primaryImageOfPage')) return coverImage;
  if (selector.includes('gallery-slider-thumbnails')) return thumb;
  if (selector.includes('zoom-modal-wrapper')) return zoom;
  return null;
} };
eval(process.argv[1]); previewVariantImage({labels:[label]});
for (const node of [coverImage, thumb, zoom]) { assert.equal(node.getAttribute('src'), '/cover/sp26.jpg'); assert.equal(node.getAttribute('data-full-image'), '/cover/sp26.jpg'); assert.equal(node.getAttribute('srcset'), '/cover/sp26 2x'); }
"""
    _node(preview, harness)


def test_variant_gallery_replaces_all_media_shapes_and_reinitializes_native_gallery() -> None:
    """A variant response owns slides, thumbnails, and zoom as one DOM subtree."""
    sync = _function(MAIN_JS.read_text(encoding="utf-8"), "syncImageAttributes")
    harness = r"""
const assert = require('node:assert/strict');
function image(src) {
  return { attrs: {src}, classList: { add() {}, remove() {} }, getAttribute(n) { return this.attrs[n] ?? null; }, setAttribute(n, v) { this.attrs[n] = v; }, removeAttribute(n) { delete this.attrs[n]; }, addEventListener() {}, removeEventListener() {} };
}
function media(kind, count) {
  const root = { querySelector: () => null, kind, count, thumbs: Array.from({length: count}, (_, i) => image(`/thumb/${kind}-${i}`)), zoom: `${kind}-zoom`, querySelectorAll: () => [{node: kind}] };
  root.active = image(`/large/${kind}-active`);
  root.cloneNode = () => ({ ...root, cloned: true });
  return root;
}
for (const [oldKind, oldCount, nextKind, nextCount] of [
  ['single', 1, 'multi', 3], ['multi', 4, 'single', 1], ['multi', 2, 'multi', 5],
]) {
  let current = media(oldKind, oldCount);
  const source = media(nextKind, nextCount);
  current.replaceWith = replacement => { current = replacement; };
  global.document = {
    querySelector(selector) {
      if (selector === '.product-detail-media') return current;
      if (selector.includes('.tns-slide-active')) return current.active;
      if (selector.includes('.gallery-slider-single-image')) return oldKind === 'single' ? current.active : null;
      return null;
    },
    querySelectorAll(selector) {
      if (selector.includes('.gallery-slider-thumbnails')) return current.thumbs;
      if (selector.includes('.gallery-slider-item')) return Array.from({length: current.count}, () => current.active);
      return [];
    },
    importNode(node) { return node.cloneNode(true); },
  };
  const sourceDocument = {
    querySelector(selector) {
      if (selector === '.product-detail-media') return source;
      if (selector.includes('.tns-slide-active') || selector.includes('.gallery-slider-item')) return source.active;
      if (selector.includes('.gallery-slider-single-image')) return nextKind === 'single' ? source.active : null;
      return null;
    },
    querySelectorAll(selector) {
      if (selector.includes('.gallery-slider-thumbnails')) return source.thumbs;
      if (selector.includes('.gallery-slider-item')) return Array.from({length: source.count}, () => source.active);
      return [];
    },
  };
  let initialized = null, destroyed = 0, hydrated = 0;
  global.hydrateDeferredGalleryImages = root => { assert.equal(root, document); hydrated += 1; };
  global.window = { PluginManager: { getPluginInstanceFromElement() { return {destroy() { destroyed += 1; }, $emitter: {subscribe() {}}}; }, initializePluginsInParentElement(node) { initialized = node; } } };
  eval(process.argv[1]);
  syncImageAttributes(sourceDocument);
  assert.equal(current.kind, nextKind, `${oldKind}->${nextKind} must replace gallery`);
  assert.equal(current.count, nextCount, `${oldCount}->${nextCount} must replace every slide and thumbnail`);
  assert.equal(current.zoom, `${nextKind}-zoom`, 'zoom must belong to the same replacement subtree');
  assert.equal(initialized, current, 'native gallery initializer must receive the replacement root');
  assert.equal(destroyed, 1, 'old native gallery instance must be destroyed before replacement');
  assert.equal(hydrated, 1, 'replacement deferred images must hydrate before native initialization');
}
"""
    _node(sync, harness)


def test_variant_switch_commits_url_with_buy_form_before_gallery_initialization() -> None:
    """Authoritative child identity and buy form agree while native gallery rebuilds."""
    source = MAIN_JS.read_text(encoding="utf-8")
    run_switch = _function(source, "runAjaxVariantSwitch")
    assert "syncZoomModalWrapper(sourceDocument)" not in run_switch
    assert ".then(function ()" in run_switch or "await" in run_switch
    assert run_switch.index("syncBuyForm(sourceDocument)") < run_switch.index("window.history.replaceState")
    assert run_switch.index("window.history.replaceState") < run_switch.index("syncImageAttributes(sourceDocument, abortController.signal)")


def test_gallery_rebuild_rebinds_zoom_only_while_replacement_is_connected() -> None:
    """A resize rebuild must reinitialize fresh zoom nodes, never detached media."""
    sync = _function(MAIN_JS.read_text(encoding="utf-8"), "syncImageAttributes")
    harness = r"""
const assert = require('node:assert/strict');
let rebuild, zoomInits = 0;
const zoomElement = {};
const galleryElement = { querySelectorAll: selector => selector === '[data-zoom-modal]' ? [zoomElement] : [] };
const replacement = { isConnected: true, querySelectorAll: selector => selector === '[data-gallery-slider]' ? [galleryElement] : [] };
const current = { querySelector: () => null, querySelectorAll: () => [], replaceWith(node) { global.document.current = node; } };
const source = { cloneNode: () => replacement };
global.document = { current, querySelector: selector => selector === '.product-detail-media' ? current : null, importNode: node => node.cloneNode(true) };
const sourceDocument = { querySelector: selector => selector === '.product-detail-media' ? source : null };
global.hydrateDeferredGalleryImages = () => {};
global.window = { PluginManager: {
  initializePluginsInParentElement: () => undefined,
  getPluginInstanceFromElement(element, name) {
    if (name === 'GallerySlider') return {$emitter:{subscribe(event, callback) { assert.equal(event, 'rebuild'); rebuild = callback; }}};
    if (name === 'ZoomModal') return {init() { zoomInits += 1; }};
    return null;
  },
} };
eval(process.argv[1]);
(async () => { await syncImageAttributes(sourceDocument); assert.equal(document.current, replacement); rebuild(); assert.equal(zoomInits, 1); replacement.isConnected = false; rebuild(); assert.equal(zoomInits, 1); })().catch(error => { console.error(error); process.exitCode = 1; });
"""
    _node(sync, harness)


def test_preview_replaces_lazy_zoom_sources_before_native_loader_runs() -> None:
    """An unopened zoom may load later, so both eager and lazy source attributes must agree."""
    preview = _function(MAIN_JS.read_text(encoding="utf-8"), "previewVariantImage")
    harness = r"""
const assert = require('node:assert/strict');
function image(src) { return {attrs:{src, srcset:`${src} 1x`, 'data-src':src, 'data-srcset':`${src} 1x`, 'data-full-image':src}, classList:{add(){},remove(){}}, getAttribute(n){return this.attrs[n] ?? null}, setAttribute(n,v){this.attrs[n]=v}, removeAttribute(n){delete this.attrs[n]}, addEventListener(){}}; }
const cover = image('/old-cover.jpg'), thumb = image('/old-thumb.jpg'), zoom = image('/old-zoom.jpg');
const previewImage = {getAttribute:n => ({src:'/sp26.jpg', srcset:'/sp26.jpg 1x', 'data-src':'/sp26.jpg', 'data-srcset':'/sp26.jpg 1x'})[n] ?? null};
const label = {title:'sp26', querySelector:() => previewImage};
global.document = {querySelector(selector) { if (selector.includes('single-image')) return null; if (selector.includes('tns-slide-active') && selector.includes('primaryImageOfPage')) return cover; if (selector.includes('thumbnails')) return thumb; if (selector.includes('zoom-modal-wrapper')) return zoom; return null; }};
eval(process.argv[1]); previewVariantImage({labels:[label]});
for (const node of [cover, thumb, zoom]) for (const attr of ['src', 'srcset', 'data-src', 'data-srcset', 'data-full-image']) assert.match(node.getAttribute(attr), /sp26/);
// Native lazy load while the variant response is still pending must use the preview source.
zoom.setAttribute('src', zoom.getAttribute('data-src')); zoom.setAttribute('srcset', zoom.getAttribute('data-srcset'));
assert.equal(zoom.getAttribute('src'), '/sp26.jpg');
"""
    _node(preview, harness)


def test_preview_keeps_single_image_zoom_lazy_source_in_sync() -> None:
    """Single-image PDPs have no thumbnail slider but their unopened zoom still needs the new variant."""
    preview = _function(MAIN_JS.read_text(encoding="utf-8"), "previewVariantImage")
    harness = r"""
const assert = require('node:assert/strict');
function image(src) { return {attrs:{src, 'data-src':src, 'data-full-image':src}, classList:{add(){},remove(){}}, getAttribute(n){return this.attrs[n] ?? null}, setAttribute(n,v){this.attrs[n]=v}, removeAttribute(n){delete this.attrs[n]}, addEventListener(){}}; }
const single = image('/single-old.jpg'), zoom = image('/zoom-old.jpg');
zoom.setAttribute('srcset', '/zoom-old.jpg 2x'); zoom.setAttribute('data-srcset', '/zoom-old.jpg 2x');
const previewImage = {getAttribute:n => n === 'src' ? '/single-new.jpg' : n === 'data-src' ? '/single-new.jpg' : null};
global.document = {querySelector(selector) { if (selector.includes('single-image')) return single; if (selector.includes('zoom-modal-wrapper')) return zoom; return null; }};
eval(process.argv[1]); previewVariantImage({labels:[{title:'new', querySelector:() => previewImage}]});
for (const node of [single, zoom]) { assert.equal(node.getAttribute('src'), '/single-new.jpg'); assert.equal(node.getAttribute('data-src'), '/single-new.jpg'); assert.equal(node.getAttribute('data-full-image'), '/single-new.jpg'); assert.equal(node.getAttribute('srcset'), null); assert.equal(node.getAttribute('data-srcset'), null); }
"""
    _node(preview, harness)


def test_rapid_variant_switch_keeps_the_latest_response_as_the_only_authority() -> None:
    """Aborting is insufficient: an already-resolved older response must be ignored."""
    source = MAIN_JS.read_text(encoding="utf-8")
    run_switch = _function(source, "runAjaxVariantSwitch")
    assert "pendingVariantRequests.get(form)" in run_switch
    assert "abortController" in run_switch
    assert run_switch.count("abortController") >= 4


def test_variant_switch_abort_covers_both_fetches_and_supersedes_previous() -> None:
    """WP-SWITCH: rapid clicks must cancel the superseded variant page fetch
    (the ~1MB one), not just the cheap JSON resolve; and an abort must fall
    through silently — old content stays, no navigation, no empty flash."""
    source = MAIN_JS.read_text(encoding="utf-8")
    run_switch = _function(source, "runAjaxVariantSwitch")
    # The expensive fetch (full variant page) carries the abort signal.
    request = _function(source, "createVariantRequest")
    claim = _function(source, "claimVariantRequest")
    native_fetch = _function(source, "fetchNativeVariant")
    assert "signal: request.controller.signal" in request
    assert native_fetch.count("signal: signal") == 2
    assert "fetchNativeVariant(variantRequest, abortController.signal)" in run_switch
    assert "owner.signal.addEventListener('abort', abort" in claim
    assert "request.controller.abort()" in claim
    # A new switch aborts its previous owner before claiming or starting work.
    assert run_switch.index("previousController.abort()") < run_switch.index("claimVariantRequest(form, switchUrl, abortController,")
    # Abort falls through without navigating (no empty state, no reload).
    catch_block = run_switch[run_switch.index(".catch(function (error)"):]
    assert "aborted" in catch_block[:220]


def test_variant_switch_releases_pending_after_buy_form_and_before_gallery() -> None:
    """WP-SWITCH owner pain: the pending spinner on the buy form may only clear
    once the form's action/hidden fields point at the new variant (never submit
    mid-swap to the wrong variant), and it must NOT wait for the gallery rebuild,
    slider init or image decode. The release is guarded so a newer switch's
    pending state is never clobbered by an older pipeline finishing."""
    source = MAIN_JS.read_text(encoding="utf-8")
    run_switch = _function(source, "runAjaxVariantSwitch")
    buy_form_at = run_switch.index("syncBuyForm(sourceDocument)")
    release_at = run_switch.index("setVariantBuyPending(false)")
    gallery_at = run_switch.index("syncImageAttributes(sourceDocument, abortController.signal)")
    assert buy_form_at < release_at < gallery_at
    # Double-submit guard: the release happens only while this controller is
    # still the latest one for the form.
    guard_window = run_switch[max(0, release_at - 200):release_at]
    assert "pendingVariantRequests.get(form) === abortController" in guard_window


def test_gallery_waits_for_native_modal_close_and_rechecks_abort_before_replacing() -> None:
    """An AJAX response must finish Bootstrap's close lifecycle before destroying its slides."""
    sync = _function(MAIN_JS.read_text(encoding="utf-8"), "syncImageAttributes")
    harness = r"""
const assert = require('node:assert/strict');
(async () => {
  for (const aborted of [false, true]) {
    let visible = true, replaced = 0, destroyed = 0, hides = 0;
    const listeners = new Map();
    const modalElement = {
      querySelector: () => null,
      addEventListener(name, fn) { listeners.set(name, fn); },
      removeEventListener(name, fn) { if (listeners.get(name) === fn) listeners.delete(name); },
    };
    const nativeModal = {hide() { hides++; }};
    const current = {
      querySelector: () => visible ? modalElement : null,
      querySelectorAll: () => [{}],
      replaceWith() { assert.equal(visible, false); replaced++; },
    };
    const source = {};
    const replacement = {querySelectorAll: () => []};
    global.document = {querySelector: () => current, importNode: () => replacement};
    const sourceDocument = {querySelector: () => source};
    global.hydrateDeferredGalleryImages = () => {};
    global.window = {
      bootstrap: {Modal: {getInstance: el => {assert.equal(el, modalElement); return nativeModal;}}},
      PluginManager: {getPluginInstanceFromElement: () => ({destroy() { assert.equal(visible, false); destroyed++; }}), initializePluginsInParentElement() {}},
    };
    eval(process.argv[1]);
    const signal = {aborted: false};
    const pending = syncImageAttributes(sourceDocument, signal);
    assert.equal(replaced, 0); assert.equal(destroyed, 0); assert.equal(hides, 1);
    // A native opening animation can ignore the first hide; retry when shown.
    listeners.get('shown.bs.modal')(); assert.equal(hides, 2);
    signal.aborted = aborted;
    visible = false; listeners.get('hidden.bs.modal')();
    await pending;
    assert.equal(replaced, aborted ? 0 : 1);
    assert.equal(destroyed, aborted ? 0 : 1);
    assert.equal(listeners.has('shown.bs.modal'), false);
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
"""
    _node(sync, harness)



def test_all_existing_sliders_are_checked_before_the_first_destruction() -> None:
    sync = _function(MAIN_JS.read_text(encoding="utf-8"), "syncImageAttributes")
    harness = r"""
const assert = require('node:assert/strict');
for (const visible of [false, true]) {
 for (const unready of [{_slider:{getInfo:()=>({isOn:false})}}, {_slider:{getInfo:()=>({isOn:true})},_thumbnailSlider:{getInfo:()=>({isOn:false})}}]) {
  let mutations=0;
  const ready={_slider:{getInfo:()=>({isOn:true})},destroy(){mutations++}};
  unready.destroy=()=>{mutations++};
  const first={},second={};
  const current={querySelector:()=>visible?{}:null,querySelectorAll:()=>[first,second],replaceWith:()=>{mutations++}};
  global.document={querySelector:()=>current};
  const sourceDocument={querySelector:()=>({})};
  global.window={PluginManager:{getPluginInstanceFromElement:e=>e===first?ready:unready},bootstrap:{Modal:{getInstance:()=>{mutations++}}}};
  eval(process.argv[1]);
  assert.throws(()=>syncImageAttributes(sourceDocument,{aborted:false}), /still initializing/);
  assert.equal(mutations,0);
 }
}
"""
    _node(sync, harness)


def test_active_modal_without_a_native_gallery_instance_uses_navigation_fallback() -> None:
    sync = _function(MAIN_JS.read_text(encoding="utf-8"), "syncImageAttributes")
    harness = r"""
const assert = require('node:assert/strict');
let mutated=false;
const modalElement={querySelector:()=>({})};
const current={querySelector:()=>modalElement,querySelectorAll:()=>[],replaceWith:()=>{mutated=true}};
global.document={querySelector:()=>current};
global.window={PluginManager:{getPluginInstanceFromElement:()=>null},bootstrap:{Modal:{getInstance:()=>{mutated=true}}}};
eval(process.argv[1]);
assert.throws(()=>syncImageAttributes({querySelector:()=>({})},{aborted:false}), /still initializing/);
assert.equal(mutated,false);
"""
    _node(sync, harness)


def test_unopened_modal_and_disabled_sliders_do_not_block_media_replacement() -> None:
    sync = _function(MAIN_JS.read_text(encoding="utf-8"), "syncImageAttributes")
    harness = r"""
const assert = require('node:assert/strict');
let replaced=0,destroyed=0;
const disabled={},unopened={};
const current={querySelector:()=>null,querySelectorAll:()=>[disabled,unopened],replaceWith:()=>{replaced++}};
const gallery={_slider:false,_thumbnailSlider:false,destroy:()=>{destroyed++}};
const replacement={querySelectorAll:()=>[]};
global.document={querySelector:()=>current,importNode:()=>replacement};
global.hydrateDeferredGalleryImages=()=>{};
global.window={PluginManager:{getPluginInstanceFromElement:e=>e===disabled?gallery:null,initializePluginsInParentElement:()=>{}}};
eval(process.argv[1]);
(async()=>{await syncImageAttributes({querySelector:()=>({})},{aborted:false});assert.equal(replaced,1);assert.equal(destroyed,1)})().catch(e=>{console.error(e);process.exitCode=1});
"""
    _node(sync, harness)


def test_viewport_rebuild_during_modal_close_is_rechecked_before_destroy() -> None:
    sync = _function(MAIN_JS.read_text(encoding="utf-8"), "syncImageAttributes")
    harness = r"""
const assert = require('node:assert/strict');
let visible=true,ready=true,mutations=0;
const listeners=new Map();
const modal={querySelector:()=>null,addEventListener:(name,fn)=>listeners.set(name,fn),removeEventListener:(name)=>listeners.delete(name)};
const gallery={_slider:{getInfo:()=>({isOn:ready})},destroy:()=>{mutations++}};
const current={querySelector:()=>visible?modal:null,querySelectorAll:()=>[{}],replaceWith:()=>{mutations++}};
global.document={querySelector:()=>current};
global.window={PluginManager:{getPluginInstanceFromElement:()=>gallery},bootstrap:{Modal:{getInstance:()=>({hide(){}})}}};
eval(process.argv[1]);
(async()=>{
 const pending=syncImageAttributes({querySelector:()=>({})},{aborted:false});
 ready=false;visible=false;listeners.get('hidden.bs.modal')();
 await assert.rejects(pending,/still initializing/);
 assert.equal(mutations,0);
})().catch(e=>{console.error(e);process.exitCode=1});
"""
    _node(sync, harness)


def test_page_image_tuning_preserves_native_zoom_loading() -> None:
    """Hidden modal images must load under ZoomModal, without page-image lazy rules."""
    from playwright.sync_api import sync_playwright

    tune = _function(MAIN_JS.read_text(encoding="utf-8"), "tuneProductGalleryImages")
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True)
        page = browser.new_page()
        page.set_content('<div class="product-detail-media"><img id="cover" class="gallery-slider-image"><div class="zoom-modal" hidden><img id="zoom" class="gallery-slider-image js-load-img" data-src="/large-cover.jpg"></div></div>')
        page.evaluate("() => {" + tune + "; tuneProductGalleryImages(document); }")
        assert page.locator('#cover').get_attribute('loading') == 'eager'
        assert page.locator('#zoom').get_attribute('loading') is None
        assert page.locator('#zoom').get_attribute('sizes') is None
        assert page.locator('#zoom').get_attribute('data-src') == '/large-cover.jpg'
        browser.close()


def test_pending_zoom_image_callbacks_prevent_parent_gallery_destruction() -> None:
    sync = _function(MAIN_JS.read_text(encoding="utf-8"), "syncImageAttributes")
    harness = r"""
const assert = require('node:assert/strict');
for (const handler of ['onload', 'onerror']) {
 let mutations=0;
 const image={[handler]:()=>{}};
 const modal={querySelectorAll:()=>[image]};
 const gallery={destroy(){mutations++}};
 const current={querySelector:()=>null,querySelectorAll:selector=>selector==='.zoom-modal'?[modal]:[{}],replaceWith(){mutations++}};
 global.document={querySelector:()=>current,importNode(){mutations++}};
 global.window={bootstrap:{Modal:{getInstance:()=>null}},PluginManager:{getPluginInstanceFromElement:()=>gallery}};
 eval(process.argv[1]);
 assert.throws(()=>syncImageAttributes({querySelector:()=>({})},{aborted:false}),/Zoom image is still initializing/);
 assert.equal(mutations,0);
}
"""
    _node(sync, harness)


def test_native_opening_modal_is_closed_before_parent_gallery_replacement() -> None:
    sync = _function(MAIN_JS.read_text(encoding="utf-8"), "syncImageAttributes")
    harness = r"""
const assert = require('node:assert/strict');
(async()=>{
 let opening=true,mutations=0,hides=0;
 const listeners=new Map();
 const modal={querySelector:()=>null,querySelectorAll:()=>[],addEventListener:(name,fn)=>listeners.set(name,fn),removeEventListener:name=>listeners.delete(name)};
 const native={get _isShown(){return opening},get _isTransitioning(){return opening},hide(){hides++}};
 const gallery={destroy(){assert.equal(opening,false);mutations++}};
 const current={querySelector:()=>null,querySelectorAll:selector=>selector==='.zoom-modal'?[modal]:[{}],replaceWith(){assert.equal(opening,false);mutations++}};
 const replacement={querySelectorAll:()=>[]};
 global.document={querySelector:()=>current,importNode:()=>replacement};
 global.hydrateDeferredGalleryImages=()=>{};
 global.window={bootstrap:{Modal:{getInstance:()=>native}},PluginManager:{getPluginInstanceFromElement:()=>gallery,initializePluginsInParentElement:()=>{}}};
 eval(process.argv[1]);
 const pending=syncImageAttributes({querySelector:()=>({})},{aborted:false});
 assert.equal(mutations,0);assert.equal(hides,1);
 listeners.get('shown.bs.modal')();assert.equal(hides,2);
 opening=false;listeners.get('hidden.bs.modal')();
 await pending;
 assert.equal(mutations,2);assert.equal(listeners.has('shown.bs.modal'),false);
})().catch(e=>{console.error(e);process.exitCode=1});
"""
    _node(sync, harness)
