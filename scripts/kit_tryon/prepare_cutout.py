"""Try-on mask of a one-yarn item photographed on a plain, colourless background.

Run by hand when a kit gets its try-on photo (not on the storefront):

    python3 -m scripts.kit_tryon.prepare_cutout --photo p7.jpg --source-position 7 \\
        --out-dir .../kit-fit/anatomy-socks --role main

Method. On a white or grey backdrop the yarn is the only coloured thing in the frame, so the
item is the set of pixels whose OKLab chroma is clearly above the backdrop's: threshold half-way
between the backdrop (median chroma of the frame border) and the item (high chroma percentile),
keep the large connected parts, close pin holes and feather along the photo's own lightness.
It refuses photos where that split is not clean (a coloured backdrop, props, a model's skin):
those need a hand-made mask, never a guess painted over the background.

Output in out-dir: textile.webp (the photo itself, WebP q90 to keep the page light, so the page's "original" is the exact picture
the masks belong to), yoke.png (the item mask, for the drawn sketch), zone-<role>.png, and
zones.json with the zone's robust mean OKLab, its lHi and where the photo came from in the gallery.
lHi is measured on the decoded saved textile.webp (the bytes the page serves), not on the source
before compression: the P95 the recolour caps is what the buyer's browser will actually decode.
"""

from __future__ import annotations

import argparse
import json
import os
import shutil
import tempfile
from pathlib import Path

import numpy as np
from PIL import Image

from scripts.kit_tryon.colour import robust_mean, srgb8_to_oklab
from scripts.kit_tryon.masks import kmeans, remove_small_components, soften
from scripts.kit_tryon.prepare_masks import zone_lhi

MIN_GAP = 0.02  # item chroma minus backdrop chroma below this: no clean split, refuse
MAX_BACKDROP = 0.015  # backdrop chroma above this: not a colourless backdrop, refuse
MIN_SHARE, MAX_SHARE = 0.05, 0.85  # item share of the frame outside this: refuse
MAX_HUE_SPLIT = 0.05  # OKLab a,b distance beyond which two hues are not one yarn
MIN_SECOND = 0.03  # a second hue cluster counts from this share of the coloured pixels
CORE = 0.85


def cutout(rgb8: np.ndarray) -> tuple[np.ndarray, dict]:
    """Soft 0..1 mask of the coloured item, with the numbers it was decided on."""
    lab = srgb8_to_oklab(rgb8.reshape(-1, 3)).reshape(rgb8.shape)
    chroma = np.hypot(lab[..., 1], lab[..., 2])
    border = np.concatenate([chroma[:8].ravel(), chroma[-8:].ravel(), chroma[:, :8].ravel(), chroma[:, -8:].ravel()])
    backdrop = float(np.median(border))
    item = float(np.percentile(chroma, 97))
    stats = {"backdrop_chroma": round(backdrop, 4), "item_chroma": round(item, 4)}
    if backdrop > MAX_BACKDROP:
        raise ValueError(f"backdrop is coloured (chroma {backdrop:.3f}): needs a hand-made mask")
    if item - backdrop < MIN_GAP:
        raise ValueError(f"item and backdrop chroma too close ({item:.3f} vs {backdrop:.3f})")
    hard = chroma > (backdrop + item) / 2
    h, w = hard.shape
    min_area = max(64, h * w // 400)
    hard = remove_small_components(hard, min_area=min_area)
    # One yarn, one hue: a second coloured thing in the frame (a prop, a skein, a leaf) would be
    # painted with the yarn. Two checks, each catching what the other misses:
    #  - the coloured pixels split into two hue clusters, both sizeable (two similar-sized things);
    #  - a patch of pixels off the median hue (a small prop, even one touching the item).
    ab = lab[..., 1:]
    item_ab = ab[hard]
    centres, labels = kmeans(item_ab, np.percentile(item_ab, [10, 90], axis=0))
    second = float(min(np.mean(labels == 0), np.mean(labels == 1)))
    stats["hue_split"] = round(float(np.linalg.norm(centres[0] - centres[1])), 4)
    centre = np.median(item_ab, axis=0)
    off = hard & (np.linalg.norm(ab - centre, axis=-1) > MAX_HUE_SPLIT)
    off = remove_small_components(off, min_area=max(16, min_area // 4))
    stats["off_hue_px"] = int(off.sum())
    if (second >= MIN_SECOND and stats["hue_split"] > MAX_HUE_SPLIT) or off.any():
        raise ValueError(
            f"a second colour in the frame (hue split {stats['hue_split']:.3f}, {stats['off_hue_px']} px off the yarn hue): needs a hand-made mask"
        )
    soft = soften(hard, lab[..., 0], close_px=3)
    share = float(soft.mean())
    stats["share"] = round(share, 3)
    if not MIN_SHARE <= share <= MAX_SHARE:
        raise ValueError(f"item covers {share:.0%} of the frame: not a clean cut-out")
    return soft, stats


def _save(img: Image.Image, path: Path) -> None:
    fd, tmp = tempfile.mkstemp(dir=path.parent, suffix=path.suffix)
    os.close(fd)
    if path.suffix == ".webp":
        img.save(tmp, "WEBP", quality=90, method=6)
    else:
        img.save(tmp, "PNG", optimize=True)
    os.replace(tmp, path)


def prepare(photo: Path, out_dir: Path, role: str, prefix: str, source: dict) -> dict:
    left = out_dir.with_name(f".{out_dir.name}.old")
    for d in (out_dir, left):
        if d.is_symlink():
            raise ValueError(f"{d} is a link; the bundle directory must be a real directory")
    if left.exists() and not out_dir.exists():
        os.replace(left, out_dir)  # a swap killed half-way left the previous bundle there: put it back first
    rgb8 = np.asarray(Image.open(photo).convert("RGB"))
    soft, stats = cutout(rgb8)
    h, w = soft.shape
    m8 = np.clip(np.round(soft * 255), 0, 255).astype(np.uint8)
    lab = srgb8_to_oklab(rgb8.reshape(-1, 3)).reshape(rgb8.shape)
    core = soft >= CORE
    mean = robust_mean(lab[core])
    # The bundle is replaced as a whole: photo, masks and zones.json come from one run or not at
    # all, so a failed write never leaves a new photo beside old masks. Only the bundle's own
    # files are ever deleted (never a directory tree): the previous bundle and its .old copy must
    # hold nothing else, and the source photo must not live in either (#2282 review).
    old = out_dir.with_name(f".{out_dir.name}.old")
    for d in (out_dir, old):
        _check_bundle_dir(d, photo)
    out_dir.parent.mkdir(parents=True, exist_ok=True)
    staging = Path(tempfile.mkdtemp(dir=out_dir.parent, prefix=f".{out_dir.name}.new-"))
    staging.chmod(0o755)  # mkdtemp makes 0700; the web server must read the bundle
    try:
        _save(Image.fromarray(rgb8), staging / "textile.webp")
        # lHi comes from the saved webp, the exact photo the page serves: measuring the source
        # before compression would budget a P95 the shipped pixels do not have (review, finding 5).
        shipped = srgb8_to_oklab(np.asarray(Image.open(staging / "textile.webp").convert("RGB")).reshape(-1, 3)).reshape(rgb8.shape)
        data = {
            "version": 1,
            "photo": f"{prefix}textile.webp",
            "w": w,
            "h": h,
            "method": "colourless-backdrop cut-out, OKLab chroma split + guided filter (scripts/kit_tryon/prepare_cutout.py)",
            "source": source | stats,
            "zones": [
                {
                    "role": role,
                    "mask": f"{prefix}zone-{role}.png",
                    "mean": [round(float(v), 5) for v in mean],
                    # lHi uses the stored (rounded) zone mean: the same zL the browser's
                    # recolour subtracts, so the number recomputes from zones.json's own fields.
                    "lHi": round(zone_lhi(shipped[..., 0], m8, round(float(mean[0]), 5)), 5),
                    "pixels": int(core.sum()),
                }
            ],
        }
        _save(Image.fromarray(m8), staging / "yoke.png")
        _save(Image.fromarray(m8), staging / f"zone-{role}.png")
        (staging / "zones.json").write_text(json.dumps(data, indent=1) + "\n", encoding="utf-8")
        for f in staging.iterdir():
            f.chmod(0o644)
        if old.exists():
            _remove_bundle(old)
        if out_dir.exists():
            os.replace(out_dir, old)
        try:
            os.replace(staging, out_dir)
        except BaseException:
            if old.exists():
                os.replace(old, out_dir)  # put the previous bundle back whole
            raise
        if old.exists():
            _remove_bundle(old)
    except BaseException:
        shutil.rmtree(staging, ignore_errors=True)
        raise
    return data


def _bundle_file(name: str) -> bool:
    return name in {"textile.webp", "textile.png", "yoke.png", "zones.json"} or (name.startswith("zone-") and name.endswith(".png"))


def _check_bundle_dir(d: Path, photo: Path) -> None:
    if not d.exists():
        return
    if photo.resolve().is_relative_to(d.resolve()):
        raise ValueError(f"the source photo {photo} lies in {d}, which is replaced")
    foreign = sorted(f.name for f in d.iterdir() if f.is_symlink() or not f.is_file() or not _bundle_file(f.name))
    if foreign:
        raise ValueError(f"{d} holds files that are not a try-on bundle: {', '.join(foreign)}")


def _remove_bundle(d: Path) -> None:
    """Delete the bundle files by name, then the directory; anything else makes rmdir fail."""
    for f in d.iterdir():
        if f.is_file() and not f.is_symlink() and _bundle_file(f.name):
            f.unlink()
    d.rmdir()


def _gallery_position(value: str) -> int:
    n = int(value)
    if n < 1:
        raise argparse.ArgumentTypeError("gallery positions start at 1")
    return n


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=(__doc__ or "").split("\n\n")[0])
    ap.add_argument("--photo", type=Path, required=True)
    ap.add_argument("--out-dir", type=Path, required=True)
    ap.add_argument("--role", default="main")
    ap.add_argument("--source-position", type=_gallery_position, required=True, help="1-based place of the photo in the pattern gallery")
    ap.add_argument("--source-url", default="")
    a = ap.parse_args(argv)
    # zones.json paths are read from the kit-fit root: they name the kit's own directory.
    prefix = f"{a.out_dir.name}/"
    source = {"galleryPosition": a.source_position}
    if a.source_url:
        source["url"] = a.source_url
    data = prepare(a.photo, a.out_dir, a.role, prefix, source)
    print(json.dumps({k: data[k] for k in ("w", "h", "source")}, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
