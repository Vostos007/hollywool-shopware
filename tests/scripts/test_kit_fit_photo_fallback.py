"""Try-on photo failed to load -> gallery photo stands in (kit-media.js fitFallback).

While the gallery photo is loading, every failed frame used to add its own load listener that
kept the frame alive. Now one listener serves the frames still in the page; a broken gallery photo
is never requested again.
"""
from __future__ import annotations

import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
KIT_JS = ROOT / "shopware/custom/plugins/HollywoolKnittingKits/src/Resources/public/kit-media.js"

HARNESS = r"""
const listeners = [];
const fireLoad = () => {
  const now = listeners.slice();
  for (let k = listeners.length - 1; k >= 0; k--) if (listeners[k].once) listeners.splice(k, 1);
  now.forEach((l) => l.fn());
};
const mk = () => ({ dataset: {}, src: 'fit.webp' });
const scenario = (complete, naturalWidth, fire) => {
  listeners.length = 0;
  const stage = { complete, naturalWidth, src: 'gallery.webp', currentSrc: 'gallery.webp', dataset: {},
    addEventListener: (ev, fn, opt) => listeners.push({ fn, once: !!(opt && opt.once) }) };
  let frames = [];
  const media = { querySelector: () => stage };
  const root = { querySelectorAll: () => frames.filter((i) => i.dataset.hwKitFallback === 'wait') };
  // FITFALLBACK
  const imgs = [];
  for (let n = 0; n < 6; n++) { const i = mk(); frames = [i]; imgs.push(i); fitFallback(i); }
  if (fire) { stage.complete = true; stage.naturalWidth = fire; fireLoad(); }
  // The gallery reuses the same <img>: another thumbnail starts loading, a new frame fails meanwhile.
  stage.complete = false; stage.naturalWidth = 0;
  const late = mk(); frames = [late]; fitFallback(late);
  if (fire) { stage.complete = true; stage.naturalWidth = fire; fireLoad(); }
  return { listeners: listeners.length, srcs: imgs.map((i) => i.src), last: imgs[5].src, late: late.src };
};
process.stdout.write(JSON.stringify({
  loaded: scenario(true, 800, 0),
  loadingThenLoaded: scenario(false, 0, 800),
  broken: scenario(true, 0, 0),
}));
"""


@pytest.mark.skipif(shutil.which("node") is None, reason="node is not installed")
def test_fit_fallback_uses_one_listener_and_only_a_loaded_gallery_photo() -> None:
    src = KIT_JS.read_text(encoding="utf-8")
    m = re.search(r"\n (const fitFallback = .*?\n };)\n", src, re.S)
    assert m, "fitFallback in kit-media.js"
    harness = HARNESS.replace("// FITFALLBACK", m.group(1))
    out = json.loads(subprocess.run(["node", "-e", harness], check=True, capture_output=True, text=True).stdout)
    # Loaded gallery photo: every failed frame shows it; one listener for later loads.
    assert out["loaded"]["listeners"] == 1
    assert set(out["loaded"]["srcs"]) == {"gallery.webp"}
    # Still loading while six frames fail: one listener, and the frame still in the page is served.
    assert out["loadingThenLoaded"]["listeners"] == 1
    assert out["loadingThenLoaded"]["last"] == "gallery.webp"
    # A frame failing during the gallery's next load is served too.
    assert out["loadingThenLoaded"]["late"] == "gallery.webp"
    # Broken gallery photo: no second request, frames keep their own src.
    assert out["broken"]["listeners"] == 1
    assert set(out["broken"]["srcs"]) == {"fit.webp"}
