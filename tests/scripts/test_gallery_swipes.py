"""Exercise the actual touch handler without requiring a network or browser."""

import subprocess
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]


def test_gallery_gestures() -> None:
    source = (REPO_ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js").read_text()
    helper = source[source.index("function hwGallerySwipe"):source.index("document.addEventListener('touchstart', hwGallerySwipe")]
    scenario = r"""
const assert = require('node:assert/strict');
const document = new EventTarget();
const window = { visualViewport: {scale: 1} };
const calls = [];
function drag(x, y, {modal=false, zoom=1, disabled=false, interrupt=null, count=3}={}) {
    const gallery = {
        querySelector: selector => ({disabled, click: () => calls.push(selector)}),
        querySelectorAll: selector => {
            assert.equal(selector, '[data-hw-kit-pic]');
            return Array.from({length:count}, (_,i) => ({click: () => calls.push(i)}));
        }
    };
    const surface = Object.assign(new EventTarget(), {
        closest: selector => selector === '.zoom-modal' && !modal ? null : gallery,
        matches: () => false,
        querySelector: () => ({offsetWidth: 100, getBoundingClientRect: () => ({width: 100 * zoom})})
    });
    const target = { closest: s => s === 'button' ? null : surface };
    const point = (clientX, clientY) => ({clientX, clientY});
    hwGallerySwipe({target, touches: [point(0,0)]});
    if (interrupt === 'pinch') document.dispatchEvent(new Event('touchstart'));
    if (interrupt === 'cancel') surface.dispatchEvent(new Event('touchcancel'));
    const move = Object.assign(new Event('touchmove', {cancelable:true}), {touches:[point(x,y)]});
    surface.dispatchEvent(move);
    const end = Object.assign(new Event('touchend', {cancelable:true}), {changedTouches:[point(x,y)]});
    surface.dispatchEvent(end);
    surface.dispatchEvent(end);
    return end.defaultPrevented;
}
assert.ok(drag(-70,4));
assert.ok(drag(60,-5));
assert.ok(drag(-80,10,{modal:true}));
assert.ok(drag(80,10,{modal:true}));
assert.ok(drag(70,0,{disabled:true}));
assert.ok(drag(-70,0,{disabled:true}));
assert.ok(drag(-70,0,{disabled:true,count:1}));
assert.ok(drag(-70,0,{disabled:true,modal:true}));
assert.equal(drag(70,0,{modal:true,zoom:2}),false);
assert.equal(drag(70,0,{interrupt:'pinch'}),false);
assert.equal(drag(70,0,{interrupt:'cancel'}),false);
assert.equal(drag(42,95),false);
assert.equal(drag(7,3),false);
window.visualViewport.scale = 2;
assert.equal(drag(-80,0),false);
assert.deepEqual(calls, ['[data-hw-kit-step="1"]','[data-hw-kit-step="-1"]',
                         '.gallery-slider-controls-next','.gallery-slider-controls-prev',2,0]);
"""
    subprocess.run(["node", "-e", helper + scenario], check=True)
