"""Yarn shade colour from a product photo: mean OKLab of the skein, without glints or background.

Run by hand, not on the storefront. This module writes nothing to the shop: a shade is written
only after a human has checked its contact sheet and copied that row (product, photo_sha256,
oklab) from the verified report into --reviewed-allowlist.

    python3 -m scripts.kit_tryon.shade_colour [NUMBER=]<photo> ... \
        [--json out.json] [--reviewed-allowlist approved.json]

Every result carries needs_review, true unless the path is chroma, coverage is at least 0.8 and
confidence is high, and photo_sha256 (sha256 of the file bytes the measurement read, so an
--reviewed-allowlist entry approves only that exact photo and its measured oklab). The tool
does not detect labels, wrappers or marled yarn by pixels.

Two ways to find the yarn, chosen per photo:

* chroma/dark mask (skein_mask, unchanged): the yarn is chroma-distant from the background or much
  darker than it. Exact for coloured and dark yarn, and the path every chromatic shade takes, so
  their numbers do not move.
* texture mask (texture_mask): the yarn is the textured part of the photo. Wool fibres have local
  lightness texture; the studio ground and soft shadows are smooth. Neutral and pale yarn (graphite,
  silver, sand, mud) is lit and low-chroma, so the chroma mask drops most of it and stores a value
  far too dark. Used only when the chroma mask covers less than COVERAGE_MIN of the yarn.

Either mask is eroded so edge pixels mixed with the background do not count; the texture path also
clears the photo border (the chroma path keeps origin/main's behaviour exactly). The mean is
robust_mean (lightness percentiles 3..97, chroma below its 98th percentile). Each result carries
coverage (share of the visible yarn the mask used; below 0.5 the shade is refused, not written)
and stability (largest OKLab distance between the means at three erosion radii; above 0.01 the
shade is flagged medium confidence).
"""

from __future__ import annotations

import argparse
import hashlib
import io
import json
from decimal import Decimal, InvalidOperation
from pathlib import Path
from typing import NoReturn

import numpy as np
from PIL import Image

from scripts.kit_tryon.colour import robust_mean, srgb8_to_oklab
from scripts.kit_tryon.masks import box, erode, soften

CHROMA_MIN = 0.012  # OKLab chroma distance from the background that counts as yarn
DARK_DROP = 0.3  # or this much darker than the background (black, charcoal)
TEXTURE_K = (
    3.0  # local lightness deviation above this multiple of the background's own noise is yarn
)
TEXTURE_FLOOR = 0.002  # lowest texture threshold: a flat ground has no noise to measure
TEXTURE_WINDOW = 3  # radius of the local window (7 x 7 pixels at the photo's full size)
COVERAGE_MIN = 0.5  # share of the visible yarn the mask must cover; below this the shade is refused
STABLE_MAX = 0.01  # OKLab distance between erosion radii above which the mean is not stable
MIN_PIXELS = 500  # fewer yarn pixels than this: no mean is written (robust_mean needs a population)
N_RADII = 3  # erosion radii measured: half, full and double
REVIEW_COVERAGE = (
    0.8  # chroma + coverage at least this + high confidence skips the human review gate
)
ALPHA_OPAQUE = 128  # alpha at or above this is yarn photo, below is transparent
SILHOUETTE_DARK = (
    0.05  # darker than the background by this much counts as visible yarn (coverage only)
)


def _border(lab: np.ndarray) -> tuple[np.ndarray, int]:
    h, w, _ = lab.shape
    b = max(4, min(h, w) // 40)
    strips = [
        lab[:b].reshape(-1, 3),
        lab[-b:].reshape(-1, 3),
        lab[:, :b].reshape(-1, 3),
        lab[:, -b:].reshape(-1, 3),
    ]
    return np.concatenate(strips), b


def _background(lab: np.ndarray) -> np.ndarray:
    return np.median(_border(lab)[0], 0)


def _erode_radius(lab: np.ndarray) -> int:
    return max(2, min(lab.shape[:2]) // 80)


def _strip_border(mask: np.ndarray, b: int) -> np.ndarray:
    out = mask.copy()
    out[:b] = out[-b:] = False
    out[:, :b] = out[:, -b:] = False
    return out


def skein_mask(lab: np.ndarray, erode_px: int | None = None) -> np.ndarray:
    """Boolean mask of the yarn in a studio photo (the background is near grey, touches the border).

    Yarn = chroma away from the background's (any dyed or natural-cream wool) or much darker than
    the background (black and charcoal shades). Soft studio shadows stay out: they are grey and only
    a little darker. Eroded so edge pixels mixed with the background do not count.
    """
    bg = _background(lab)
    border = _border(lab)[0]
    spread = np.median(np.abs(border - bg), 0)
    dc = np.hypot(lab[..., 1] - bg[1], lab[..., 2] - bg[2])
    yarn = (dc > max(CHROMA_MIN, 6 * float(np.hypot(spread[1], spread[2])))) | (
        lab[..., 0] < bg[0] - DARK_DROP
    )
    if erode_px == 0:
        return yarn
    r = erode_px if erode_px is not None else _erode_radius(lab)
    return erode(yarn, r)


def skein_soft_mask(lab: np.ndarray) -> np.ndarray:
    """0..1 mask of the whole skein for recolouring (edges feathered, pin holes closed)."""
    return soften(skein_mask(lab, erode_px=0), lab[..., 0])


def texture_mask(lab: np.ndarray, erode_px: int | None = None) -> np.ndarray:
    """Boolean mask of the textured part of the photo: the yarn, not the smooth ground or shadows.

    The threshold is the background's own local lightness deviation (its noise floor, from the
    border) times TEXTURE_K, so it adapts to the photo. Pixels in the photo border are never yarn.
    """
    _, b = _border(lab)
    lightness = lab[..., 0]
    m = box(lightness, TEXTURE_WINDOW)
    sd = np.sqrt(np.maximum(box(lightness * lightness, TEXTURE_WINDOW) - m * m, 0.0))
    floor = float(np.median(_border(np.dstack([sd, sd, sd]))[0][:, 0]))
    tex = _strip_border(sd > max(TEXTURE_K * floor, TEXTURE_FLOOR), b)
    if erode_px == 0:
        return tex
    r = erode_px if erode_px is not None else _erode_radius(lab)
    return erode(tex, r)


def _visible_yarn(lab: np.ndarray) -> np.ndarray:
    """Pixels that are visibly not background: the denominator of coverage (before erosion)."""
    _, b = _border(lab)
    bg = _background(lab)
    lightness = lab[..., 0]
    dc = np.hypot(lab[..., 1] - bg[1], lab[..., 2] - bg[2])
    sil = (dc > CHROMA_MIN) | (bg[0] - SILHOUETTE_DARK > lightness) | texture_mask(lab, erode_px=0)
    return _strip_border(sil, b)


def _coverage(mask: np.ndarray, silhouette: np.ndarray) -> float:
    n = int(silhouette.sum())
    return float((mask & silhouette).sum()) / n if n else 0.0


def _mask(lab: np.ndarray, path: str, erode_px: int, valid: np.ndarray | None) -> np.ndarray:
    """The mask a measurement uses on the given path. The chroma path is exactly origin/main's
    skein_mask (no extra border strip); the texture path clears the border itself. Transparent
    pixels (valid False) are never yarn."""
    mask = skein_mask(lab, erode_px) if path == "chroma" else texture_mask(lab, erode_px)
    return mask if valid is None else (mask & valid)


def _mean(lab: np.ndarray, mask: np.ndarray) -> np.ndarray | None:
    """robust_mean, or None when too few pixels are left for a meaningful mean."""
    if int(mask.sum()) < MIN_PIXELS:
        return None
    mean = robust_mean(lab, mask)
    return mean if np.all(np.isfinite(mean)) else None


def measure_shade(
    lab: np.ndarray, valid: np.ndarray | None = None, path: str | None = None
) -> dict:
    """Mean OKLab of the yarn with its path, coverage, stability, confidence and reason.

    valid: optional boolean mask of opaque pixels (transparency); path: force "chroma" or "texture".
    """
    r0 = _erode_radius(lab)
    sil = erode(_visible_yarn(lab) if valid is None else (_visible_yarn(lab) & valid), r0)
    chosen = path or (
        "chroma" if _coverage(_mask(lab, "chroma", r0, valid), sil) >= COVERAGE_MIN else "texture"
    )
    radii = sorted({max(1, r0 // 2), r0, 2 * r0})
    means = {}
    for r in radii:
        mean = _mean(lab, _mask(lab, chosen, r, valid))
        if mean is not None:
            means[r] = mean
    mask = _mask(lab, chosen, r0, valid)
    coverage = _coverage(mask, sil)
    reason = ""
    if int(mask.sum()) < MIN_PIXELS or r0 not in means:
        reason = "too_few_pixels"
    elif coverage < COVERAGE_MIN:
        reason = "low_coverage"
    base = {"path": chosen, "coverage": coverage, "mask": mask}  # raw: the review gate compares it
    if reason:
        return base | {"stability": None, "confidence": "refused", "reason": reason, "oklab": None}
    vals = list(means.values())
    stability = (
        max(float(np.linalg.norm(a - b)) for a in vals for b in vals) if len(vals) > 1 else None
    )
    all_three = len(radii) == N_RADII and len(means) == N_RADII
    confidence = (
        "high" if all_three and stability is not None and stability <= STABLE_MAX else "medium"
    )
    return base | {
        "stability": None if stability is None else round(stability, 4),
        "confidence": confidence,
        "reason": "",
        "oklab": means[r0],
    }


def needs_review(row: dict) -> bool:
    """Every result needs a human look unless it is chroma, covers >= 0.8 of the yarn and is high.

    The tool cannot tell a label, a wrapper or a marled yarn from yarn by pixels, so it never
    decides by itself that a value is publishable: only this narrow case skips the review gate.
    row["coverage"] is the measured value, not the rounded report figure (0.7996 is below 0.8).
    """
    return not (
        row.get("path") == "chroma"
        and row.get("coverage") is not None
        and row["coverage"] >= REVIEW_COVERAGE
        and row.get("confidence") == "high"
    )


def _load(data: bytes) -> tuple[np.ndarray, np.ndarray | None]:
    """RGB pixels (transparency composited on white) and the opaque mask, or None without alpha."""
    img = Image.open(io.BytesIO(data))
    if img.mode in ("RGBA", "LA", "PA") or "transparency" in img.info:
        rgba = img.convert("RGBA")  # tRNS applies to RGB, L and P as well as to alpha modes
        alpha = np.array(rgba.getchannel("A"))
        white = Image.new("RGBA", rgba.size, (255, 255, 255, 255))
        rgb = np.array(Image.alpha_composite(white, rgba).convert("RGB"))
        return rgb, alpha >= ALPHA_OPAQUE
    return np.array(img.convert("RGB")), None


def shade_oklab(path: Path) -> dict:
    data = path.read_bytes()  # one read: the hash and the measurement share these bytes
    rgb, valid = _load(data)
    res = measure_shade(srgb8_to_oklab(rgb), valid)
    mask = res.pop("mask")
    mean = res.pop("oklab")
    row = {
        "photo": path.name,
        "photo_sha256": hashlib.sha256(data).hexdigest(),
        "oklab": None if mean is None else [round(float(v), 5) for v in mean],
        "pixels": int(mask.sum()),
    }
    row = row | res
    row["needs_review"] = needs_review(row)  # on the raw coverage: 0.7996 must not pass as 0.8
    row["coverage"] = round(row["coverage"], 3)  # rounding is for the report only
    return row


def _parse_photo(arg: str) -> tuple[str, Path]:
    """'NUMBER=PATH' names the product; a bare PATH uses its file stem as the product number."""
    if "=" in arg and not Path(arg).exists():
        number, _, rest = arg.partition("=")
        return number, Path(rest)
    path = Path(arg)
    return path.stem, path


def _pairs(pairs: list[tuple[str, object]]) -> dict[str, object]:
    """object_pairs_hook: a repeated key inside one JSON object is an error, not last-value-wins."""
    out: dict[str, object] = {}
    for key, value in pairs:
        if key in out:
            raise ValueError(f"repeated key {key!r}")
        out[key] = value
    return out


def _reject_constant(name: str) -> NoReturn:
    """parse_constant: NaN and Infinity are not finite numbers an oklab may be made of."""
    raise ValueError(f"{name} is not a finite number")


def _load_allowlist(path: Path) -> list[dict]:
    """--reviewed-allowlist: JSON list of entries copied from a human-verified report row.

    Each entry is exactly {"product", "photo_sha256", "oklab"} — the row of the first run the
    human checked on the contact sheet. Numbers parse as Decimal, so oklab is compared with
    the report value exactly, with no float rounding in between; a repeated key, NaN/Infinity
    or a number too extreme for Decimal is a clean error, and a merely huge number simply
    never matches. All three must match again for approved, so the old bare-number list
    (which would approve another photo or another measurement under the same number), extra
    or missing keys, wrong types or a repeated product are a hard error with a non-zero exit
    instead of a best-effort match.
    """
    keys = {"product", "photo_sha256", "oklab"}
    try:
        data = json.loads(
            path.read_text(encoding="utf-8"),
            object_pairs_hook=_pairs,
            parse_float=Decimal,
            parse_int=Decimal,
            parse_constant=_reject_constant,
        )
    except (ValueError, InvalidOperation, RecursionError) as exc:
        # ValueError covers json.JSONDecodeError and UnicodeDecodeError
        raise SystemExit(f"--reviewed-allowlist {path}: not valid JSON: {exc}") from exc
    if not isinstance(data, list):
        raise SystemExit(
            f"--reviewed-allowlist {path}: expected a JSON list of entries exactly "
            '{"product", "photo_sha256", "oklab"} copied from a verified report'
        )
    out: list[dict] = []
    for i, entry in enumerate(data):
        where = f"--reviewed-allowlist {path}: entry {i}"
        if not isinstance(entry, dict) or set(entry) != keys:
            raise SystemExit(f"{where}: expected exactly the keys product, photo_sha256, oklab")
        product, digest, oklab = entry["product"], entry["photo_sha256"], entry["oklab"]
        if not isinstance(product, str) or not product:
            raise SystemExit(f"{where}: product must be a non-empty string")
        if (
            not isinstance(digest, str)
            or len(digest) != 64
            or any(c not in "0123456789abcdef" for c in digest)
        ):
            raise SystemExit(f"{where}: photo_sha256 must be 64 lowercase hex characters")
        if (
            not isinstance(oklab, list)
            or len(oklab) != 3
            or not all(isinstance(v, Decimal) and v.is_finite() for v in oklab)
        ):
            raise SystemExit(f"{where}: oklab must be a list of 3 finite numbers")
        if any(e["product"] == product for e in out):
            raise SystemExit(f"{where}: product {product} appears twice")
        out.append({"product": product, "photo_sha256": digest, "oklab": oklab})
    return out


def _same_oklab(entry: list[Decimal], report: list[float]) -> bool:
    """Exact match of an allowlist oklab with the report row, none of it through float.

    The report value enters as printed (repr of its 5-decimal rounding), so an entry with
    digits beyond the report precision — 0.6661700000000000000001 next to 0.66617 — is not
    the same value. 0 and -0.0 compare equal, as they already did through float.
    """
    return len(entry) == len(report) and all(
        a == Decimal(repr(b)) for a, b in zip(entry, report)
    )


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("photos", nargs="+", help="PATH or NUMBER=PATH")
    ap.add_argument("--json", type=Path)
    ap.add_argument(
        "--reviewed-allowlist",
        type=Path,
        help="JSON list of report rows a human verified: entries with exactly product, "
        "photo_sha256 and oklab; approved only when all three match the row again",
    )
    args = ap.parse_args(argv)
    approved = _load_allowlist(args.reviewed_allowlist) if args.reviewed_allowlist else []
    rows = []
    for arg in args.photos:
        number, path = _parse_photo(arg)
        row = {"product": number} | shade_oklab(path)
        row["approved"] = row["oklab"] is not None and any(
            e["product"] == number
            and e["photo_sha256"] == row["photo_sha256"]
            and _same_oklab(e["oklab"], row["oklab"])
            for e in approved
        )
        rows.append(row)
    text = json.dumps(rows, ensure_ascii=False, indent=1)
    if args.json:
        args.json.write_text(text + "\n", encoding="utf-8")
    else:
        print(text)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
