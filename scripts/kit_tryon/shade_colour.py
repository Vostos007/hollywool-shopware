"""Yarn shade colour from a product photo: mean OKLab of the skein without glints.

Run by hand, not on the storefront:

    python3 -m scripts.kit_tryon.shade_colour <photo> [<photo> ...] [--json out.json]

The skein is separated from the near-grey studio background by its chroma (or by being much
darker), eroded so no edge or shadow pixels count, then averaged with
colour.robust_mean (lightness percentiles 3..97, chroma below its 98th percentile).
"""

from __future__ import annotations

import argparse
import json
from pathlib import Path

import numpy as np
from PIL import Image

from scripts.kit_tryon.colour import robust_mean, srgb8_to_oklab
from scripts.kit_tryon.masks import erode, soften

CHROMA_MIN = 0.012  # OKLab chroma distance from the background that counts as yarn
DARK_DROP = 0.3  # or this much darker than the background (black, charcoal)


def skein_mask(lab: np.ndarray, erode_px: int | None = None) -> np.ndarray:
    """Boolean mask of the yarn in a studio photo (the background is near grey and touches the border).

    Yarn = chroma away from the background's (any dyed or natural-cream wool) or much darker than
    the background (black and charcoal shades). Soft studio shadows stay out: they are grey and only
    a little darker. Eroded so edge pixels mixed with the background do not count.
    """
    h, w, _ = lab.shape
    b = max(4, min(h, w) // 40)
    border = np.concatenate([lab[:b].reshape(-1, 3), lab[-b:].reshape(-1, 3), lab[:, :b].reshape(-1, 3), lab[:, -b:].reshape(-1, 3)])
    bg = np.median(border, 0)
    spread = np.median(np.abs(border - bg), 0)
    dc = np.hypot(lab[..., 1] - bg[1], lab[..., 2] - bg[2])
    yarn = (dc > max(CHROMA_MIN, 6 * float(np.hypot(spread[1], spread[2])))) | (lab[..., 0] < bg[0] - DARK_DROP)
    if erode_px == 0:
        return yarn
    r = erode_px if erode_px is not None else max(2, min(h, w) // 80)
    return erode(yarn, r)


def skein_soft_mask(lab: np.ndarray) -> np.ndarray:
    """0..1 mask of the whole skein for recolouring (edges feathered, pin holes closed)."""
    return soften(skein_mask(lab, erode_px=0), lab[..., 0])


def shade_oklab(path: Path) -> dict:
    img = np.array(Image.open(path).convert("RGB"))
    lab = srgb8_to_oklab(img)
    mask = skein_mask(lab)
    mean = robust_mean(lab, mask)
    return {"photo": path.name, "oklab": [round(float(v), 5) for v in mean], "pixels": int(mask.sum())}


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("photos", nargs="+", type=Path)
    ap.add_argument("--json", type=Path)
    args = ap.parse_args(argv)
    rows = [shade_oklab(p) for p in args.photos]
    text = json.dumps(rows, ensure_ascii=False, indent=1)
    if args.json:
        args.json.write_text(text + "\n", encoding="utf-8")
    else:
        print(text)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
