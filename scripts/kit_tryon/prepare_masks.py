"""Zone masks of a kit try-on photo: which pixels are knitted in which yarn role.

Run by hand when a kit gets its try-on close-up (not on the storefront):

    python3 -m scripts.kit_tryon.prepare_masks \\
        --photo .../kit-fit/semiprecious/textile.png --out-dir .../kit-fit/semiprecious \\
        --roles main,contrast --yoke-path "M380 630H692..." --design 392,643,283,321

Method. The close-up is all knitted fabric; its zones differ only by the colour of the yarn, not
by object shape, so a shape segmenter (SAM 2 / SAM-HQ) has nothing to separate here. Instead:
  1. the colourwork region (yoke) comes from the hand-drawn path already kept in the kit data
     (design-space path, scaled into the photo), feathered;
  2. inside it, k-means in OKLab (k = number of roles) splits the yarns; the first role is the
     cluster nearest the fabric outside the yoke (the background yarn);
  3. membership is made soft (logistic of the distance difference to the cluster centres) and
     feathered with a guided filter on the photo's own lightness, so stitch edges stay sharp;
  4. outside the yoke every pixel belongs to the first role.
Output: <role>.png per role (8-bit grey, 255 = fully that yarn; the roles sum to 255 at most)
and zones.json with each zone's robust mean OKLab (colour.robust_mean over its core pixels)
and lHi (the zone's P95 lightness above that mean, weighted by the shipped mask).
"""

from __future__ import annotations

import argparse
import json
import os
import re
import tempfile
from pathlib import Path

import numpy as np
from PIL import Image, ImageDraw

from scripts.kit_tryon.colour import robust_mean, srgb8_to_oklab
from scripts.kit_tryon.masks import box, dilate, erode, guided_filter, kmeans, remove_small_components

CORE = 0.85  # a pixel counts for the zone mean when its membership is at least this
# Feature weights: a and b weigh far more than L. The yarns differ by hue; a shadowed stitch of
# the pale yarn is only darker, and with L weighted fully it was taken for the dark yarn (speckle
# noise inside pale cells, checked visually on the Semiprecious close-up).
L_WEIGHT = 0.25
CHROMA_WEIGHT = 5.0
MAIN_PROTOTYPES = 3  # lit / mid / shadow prototypes of the main yarn learned from outside the yoke
MIN_COMPONENT_PX = 20  # drop tiny isolated contrast speckles
MIN_HOLE_PX = 12  # fill tiny pinholes inside contrast stitches
MIN_CORE_PX = 5  # minimum core pixels (>= CORE) required per role


def path_polygon(d: str) -> list[tuple[float, float]]:
    """Points of an SVG path made of M/L/H/V/Z commands with absolute coordinates."""
    pts: list[tuple[float, float]] = []
    x = y = 0.0
    for cmd, args in re.findall(r"([MLHVZ])([^MLHVZ]*)", d):
        nums = [float(v) for v in re.findall(r"-?\d+(?:\.\d+)?", args)]
        if cmd in "ML":
            for i in range(0, len(nums) - 1, 2):
                x, y = nums[i], nums[i + 1]
                pts.append((x, y))
        elif cmd == "H":
            for v in nums:
                x = v
                pts.append((x, y))
        elif cmd == "V":
            for v in nums:
                y = v
                pts.append((x, y))
    return pts


def region_mask(shape: tuple[int, int], path: str, design: tuple[int, int, int, int], feather: int = 0) -> np.ndarray:
    """The path rasterised in photo pixels (design rect → whole photo), hard by default."""
    h, w = shape
    dx, dy, dw, dh = design
    pts = [((px - dx) * w / dw, (py - dy) * h / dh) for px, py in path_polygon(path)]
    img = Image.new("L", (w * 4, h * 4), 0)
    ImageDraw.Draw(img).polygon([(px * 4, py * 4) for px, py in pts], fill=255)
    hard = np.asarray(img.resize((w, h), Image.BOX), dtype=np.float64) / 255
    return np.clip(box(hard, feather), 0, 1) if feather else hard


def _main_prototypes(
    outside: np.ndarray, inside: np.ndarray, outside_lab: np.ndarray, inside_lab: np.ndarray
) -> np.ndarray:
    """Lit / mid / shadow prototypes of the main yarn from pixels outside the colourwork."""
    if len(outside) == 0:
        return np.percentile(inside, 75, axis=0)[None, :]
    # Exclude outside pixels that are closer in full OKLab to the contrast centre than to the dominant outside yarn.
    if len(inside_lab):
        dom_lab = np.median(outside_lab, axis=0)
        d_in = np.linalg.norm(inside_lab - dom_lab, axis=1)
        con_lab = inside_lab[np.argsort(d_in)[int(0.995 * (len(d_in) - 1))]]
        keep = np.linalg.norm(outside_lab - dom_lab, axis=1) <= np.linalg.norm(outside_lab - con_lab, axis=1)
        clean = outside[keep] if np.any(keep) else outside
    else:
        clean = outside
    if len(clean) < MAIN_PROTOTYPES:
        return np.median(clean, axis=0)[None, :]
    qs = np.percentile(clean[:, 0], np.linspace(15, 85, MAIN_PROTOTYPES))
    init = np.array(
        [
            np.median(clean[np.abs(clean[:, 0] - q) <= 0.03], 0)
            if np.any(np.abs(clean[:, 0] - q) <= 0.03)
            else np.median(clean, 0)
            for q in qs
        ]
    )
    centres, _ = kmeans(clean, init)
    return centres


def zone_masks(rgb8: np.ndarray, region: np.ndarray, roles: int) -> tuple[np.ndarray, np.ndarray]:
    """Soft membership (roles × H × W, sums to 1) and the OKLab cluster centres."""
    h, w, _ = rgb8.shape
    lab = srgb8_to_oklab(rgb8)
    scale = np.array([L_WEIGHT, CHROMA_WEIGHT, CHROMA_WEIGHT])
    if roles == 1:
        return np.ones((1, h, w), dtype=np.float64), np.median(lab.reshape(-1, 3), 0)[None, :]
    yoke = region > 0.5
    feat = lab * scale
    inside = feat[yoke]
    outside = feat[~yoke]
    main_c = _main_prototypes(outside, inside, lab[~yoke], lab[yoke])
    d_in_main = np.sqrt(((inside[:, None, :] - main_c[None, :, :]) ** 2).sum(-1)).min(1)
    # Farthest-point seeding: each contrast role starts at the inside pixel farthest from all prior centres.
    d_min = d_in_main.copy()
    seeds = []
    for _ in range(roles - 1):
        order = np.argsort(d_min)
        seed = inside[order[int(0.995 * (len(order) - 1))]]
        seeds.append(seed)
        d_min = np.minimum(d_min, np.linalg.norm(inside - seed, axis=1))
    con_c = np.array(seeds)
    # refine contrast centres on inside pixels closer to a contrast centre than to any main prototype
    for _ in range(30):
        d_c = np.sqrt(((inside[:, None, :] - con_c[None, :, :]) ** 2).sum(-1))
        best_c = d_c.argmin(1)
        is_con = d_c[np.arange(len(inside)), best_c] < d_in_main
        new_c = np.array(
            [inside[is_con & (best_c == j)].mean(0) if np.any(is_con & (best_c == j)) else con_c[j] for j in range(roles - 1)]
        )
        if np.allclose(new_c, con_c, atol=1e-7):
            break
        con_c = new_c

    d_main = np.sqrt(((feat[..., None, :] - main_c) ** 2).sum(-1)).min(-1)
    d_con = np.sqrt(((feat[..., None, :] - con_c) ** 2).sum(-1))
    d_all = np.concatenate([d_main[..., None], d_con], axis=-1)
    hard_lbl = np.where(yoke, d_all.argmin(-1), 0)

    guide = lab[..., 0]
    min_area = max(5, min(MIN_COMPONENT_PX, int(round(h * w * 0.00015))))
    min_hole = max(4, min(MIN_HOLE_PX, int(round(h * w * 0.00009))))
    min_span = max(6, int(round(min(h, w) * 0.02)))
    soft = np.zeros((roles, h, w), dtype=np.float64)
    for j in range(1, roles):
        m = hard_lbl == j
        m = remove_small_components(m, min_area, min_span=min_span)
        m = ~remove_small_components(~m, min_hole) & yoke
        # keep interior pixels crisp (0/1); soften only the 1 px stitch boundary along photo lightness
        edge = dilate(m, 1) & ~erode(m, 1, pad_value=True)
        gf = np.clip(guided_filter(guide, m.astype(np.float64), 1, 1e-3), 0, 1)
        soft[j] = np.where(yoke, np.where(edge, gf, m.astype(np.float64)), 0.0)
    con_sum = soft[1:].sum(0)
    over = con_sum > 1.0
    if np.any(over):
        soft[1:, over] /= con_sum[over]
        con_sum = np.minimum(con_sum, 1.0)
    soft[0] = 1.0 - con_sum
    centres = np.vstack([np.median(outside, 0) if len(outside) else main_c[0], con_c]) / scale
    return soft, centres


def to8(m: np.ndarray) -> np.ndarray:
    return np.round(np.clip(m, 0, 1) * 255).astype(np.uint8)


def zone_lhi(lightness: np.ndarray, mask8: np.ndarray, mean_l: float) -> float:
    """lHi of a zone: its 95th-percentile lightness above the zone mean, by the shipped mask.

    The highlight budget the recolour needs (colour.fit_lightness). Weighted by the same
    quantised 8-bit mask the browser reads, so the number repeats when masks are redone.
    `lightness` must come from the shipped photo - the exact file the page serves (the input
    photo itself in prepare_masks; the decoded saved webp in prepare_cutout, never the source
    before compression).
    """
    w = mask8.astype(np.float64) / 255.0
    sel = w > 0
    if not np.any(sel):
        return 0.0
    ls, ws = lightness[sel], w[sel]
    order = np.argsort(ls, kind="stable")
    ls, ws = ls[order], ws[order]
    cum = np.cumsum(ws)
    p95 = ls[min(int(np.searchsorted(cum, 0.95 * cum[-1])), len(ls) - 1)]
    return float(min(max(p95 - mean_l, 0.0), 1.0))


def quantise_masks(soft: np.ndarray) -> list[np.ndarray]:
    """Quantise soft masks to uint8 so they sum to exactly 255 at every pixel (zero rest)."""
    others = [to8(soft[j]) for j in range(1, len(soft))]
    if not others:
        return [np.full(soft.shape[1:], 255, dtype=np.uint8)]
    s = np.sum(others, axis=0, dtype=np.int32)
    if np.any(s > 255):
        # clamp overflow on the largest contrast channel
        scale = np.where(s > 255, 255.0 / np.maximum(s, 1), 1.0)
        others = [np.floor(o * scale).astype(np.uint8) for o in others]
        s = np.sum(others, axis=0, dtype=np.int32)
    main = (255 - s).astype(np.uint8)
    return [main, *others]


def prepare(photo: Path, out_dir: Path, roles: list[str], path: str, design: tuple[int, int, int, int], prefix: str) -> dict:
    rgb8 = np.array(Image.open(photo).convert("RGB"))
    h, w, _ = rgb8.shape
    region = region_mask((h, w), path, design)
    soft, centres = zone_masks(rgb8, region, len(roles))
    m8_list = quantise_masks(soft)
    lab = srgb8_to_oklab(rgb8)

    # Validate all invariants before writing any files.
    total = np.sum(m8_list, axis=0, dtype=np.int32)
    if not np.all(total == 255):
        raise ValueError(f"Masks do not sum to 255 everywhere (min={int(total.min())}, max={int(total.max())})")
    yoke = region > 0.5
    for j in range(1, len(roles)):
        if np.any(m8_list[j][~yoke] != 0):
            raise ValueError(f"Contrast zone '{roles[j]}' leaks outside the yoke (max={int(m8_list[j][~yoke].max())})")

    zones = []
    for j, role in enumerate(roles):
        name = f"zone-{role}.png"
        core = soft[j] >= CORE
        core_px = int(core.sum())
        if core_px < MIN_CORE_PX:
            raise ValueError(
                f"Zone '{role}' is empty or too small ({core_px} core pixels >= {CORE}, need at least {MIN_CORE_PX}); "
                "use a larger photo or a different frame."
            )
        mean = robust_mean(lab, core)
        # lHi uses the stored (rounded) zone mean: the same zL the browser's recolour
        # subtracts, so the number recomputes from zones.json's own fields.
        zones.append(
            {
                "role": role,
                "mask": f"{prefix}{name}",
                "mean": [round(float(v), 5) for v in mean],
                "lHi": round(zone_lhi(lab[..., 0], m8_list[j], round(float(mean[0]), 5)), 5),
                "pixels": core_px,
            }
        )
    data = {
        "version": 1,
        "photo": f"{prefix}{photo.name}",
        "w": w,
        "h": h,
        "method": "yoke path + k-means OKLab + guided filter (scripts/kit_tryon/prepare_masks.py)",
        "zones": zones,
    }

    # Atomic write: write all PNGs and zones.json to temp files in out_dir, then rename together.
    out_dir.mkdir(parents=True, exist_ok=True)
    staged: list[tuple[Path, Path]] = []
    try:
        for j, role in enumerate(roles):
            final = out_dir / f"zone-{role}.png"
            with tempfile.NamedTemporaryFile(dir=out_dir, prefix=f".{final.name}.", suffix=".tmp", delete=False) as tf:
                tmp_path = Path(tf.name)
            staged.append((tmp_path, final))
            Image.fromarray(m8_list[j], "L").save(tmp_path, format="PNG", optimize=True)

        final_json = out_dir / "zones.json"
        with tempfile.NamedTemporaryFile(
            mode="w", encoding="utf-8", dir=out_dir, prefix=".zones.json.", suffix=".tmp", delete=False
        ) as tf:
            tmp_json = Path(tf.name)
            staged.append((tmp_json, final_json))
            tf.write(json.dumps(data, ensure_ascii=False, indent=1) + "\n")

        for tmp_path, final in staged:
            os.replace(tmp_path, final)
    except BaseException:
        for tmp_path, _ in staged:
            tmp_path.unlink(missing_ok=True)
        raise
    return data


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--photo", type=Path, required=True)
    ap.add_argument("--out-dir", type=Path, required=True)
    ap.add_argument("--roles", required=True, help="role keys of the kit, background yarn first: main,contrast")
    ap.add_argument("--yoke-path", required=True)
    ap.add_argument("--design", required=True, help="x,y,w,h of the path's design space")
    ap.add_argument("--prefix", default="", help="path prefix written into zones.json, e.g. semiprecious/")
    args = ap.parse_args(argv)
    design = tuple(int(v) for v in args.design.split(","))
    data = prepare(args.photo, args.out_dir, args.roles.split(","), args.yoke_path, design, args.prefix)  # type: ignore[arg-type]
    print(json.dumps(data, ensure_ascii=False, indent=1))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
