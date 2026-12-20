"""Colour maths of the kit colour try-on: the Python reference of kit-media.js.

Everything here is a pure function on numpy arrays. The browser (WebGL2 shader and its
canvas 2D fallback in HollywoolKnittingKits/src/Resources/public/kit-media.js) runs the same
formulas; test kit tryon colour checks both against the same vectors.

OKLab matrices: Björn Ottosson, https://bottosson.github.io/posts/oklab/
CIEDE2000: Sharma, Wu, Dalal (2005), test data from the same paper.
"""

from __future__ import annotations

import math

import numpy as np

# Recolour constants, the same numbers as TRYON in kit-media.js.
K_TEXTURE = 1.0  # how much of the source lightness deviation is kept (1 = all of it)
CHROMA_EPS = 0.02  # below this zone chroma the chroma ratio is noise, not texture
CHROMA_RATIO_MAX = 2.5
L_KNEE_LO = 0.12  # below this OKLab L the shadows are squeezed toward 0, never clipped
L_KNEE_HI = 0.94  # above this the highlights are squeezed toward 1
L_HIGHLIGHT_CAP = 0.96  # the P95 highlight of a light shade may reach this far into the knee, no further
HIGHLIGHT_SHARE = 0.5  # of the excess over the cap: this share shifts the target down, the rest lowers k
L_LIGHT_FROM = 0.80  # targets below this OKLab L are not light shades: the fit never touches them
LHI_MIN = 0.001  # a P95 below this is measurement noise, not a zone property: such a lHi means no lHi
# Zone fit (rounds 8d-8f): the render's robust mean lands on the target, the folds keep a share
# of the photo's contrast. One synchronous fit per tap. Same numbers as TRYON in kit-media.js.
FIT_SAMPLE = 128  # interior pixels the fit evaluates (luma quantiles, see zone_sample)
FIT_POOL = 8192  # the interior is thinned to this (every n-th pixel) before the luma quantiles
FIT_CORE = (0.99, 0.9, 0.5)  # interior thresholds of the mask, tried in order
FIT_CORE_MIN = 200  # a threshold counts only with at least this many pixels
FIT_T_STEPS = 4  # false-position steps for the target offset
FIT_K_STEPS = 2  # bisection steps for the texture gain when the folds are too flat (near white)
FIT_K_MAX = 3.0  # the texture gain never goes above this: past it the mean still wins
FIT_FOLDS = 0.6  # rendered P95 - P5 of L kept at least this share of the photo's
FIT_AB_ROUNDS = 1  # rounds that move the target's a, b until the rendered mean has the shade's
FIT_EPS = 1e-12  # a false-position denominator below this ends the search
FIT_WARM = 0.05  # after the first solve the offset is searched within this of the last one
FIT_WARM_STEPS = 2  # false-position steps of such a warm search
FIT_SWEEPS = 3  # rounds over zones whose sample sees a neighbour, until their fits stop moving
FIT_SWEEP_TOL = 1e-7  # a fit that moved less than this has stopped
# Lift of light shades over darker zones (owner 17.12, prototype A): when target L - zone L is above
# LIFT_MIN, the deviation above the zone's lHi goes through a soft knee of scale LIFT_KNEE (so the
# sparkles of the source's light fibres stop near white) and the shadows below zero are scaled by
# LIFT_KD. The ramp LIFT_RAMP turns the effect on: 0 at LIFT_MIN, full at LIFT_MIN + LIFT_RAMP. At
# or below LIFT_MIN nothing changes, bit for bit. Same numbers as TRYON in kit-media.js.
LIFT_MIN = 0.25
LIFT_RAMP = 0.25
LIFT_KNEE = 0.04
LIFT_KD = 1.3


def srgb_to_linear(c: np.ndarray) -> np.ndarray:
    c = np.asarray(c, dtype=np.float64)
    return np.where(c <= 0.04045, c / 12.92, ((c + 0.055) / 1.055) ** 2.4)


def linear_to_srgb(c: np.ndarray) -> np.ndarray:
    c = np.clip(np.asarray(c, dtype=np.float64), 0.0, 1.0)
    return np.where(c <= 0.0031308, 12.92 * c, 1.055 * c ** (1 / 2.4) - 0.055)


def linear_to_oklab(rgb: np.ndarray) -> np.ndarray:
    r, g, b = rgb[..., 0], rgb[..., 1], rgb[..., 2]
    l = np.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b)
    m = np.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b)
    s = np.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b)
    return np.stack(
        [
            0.2104542553 * l + 0.7936177850 * m - 0.0040720468 * s,
            1.9779984951 * l - 2.4285922050 * m + 0.4505937099 * s,
            0.0259040371 * l + 0.7827717662 * m - 0.8086757660 * s,
        ],
        axis=-1,
    )


def oklab_to_linear(lab: np.ndarray) -> np.ndarray:
    L, a, b = lab[..., 0], lab[..., 1], lab[..., 2]
    l = (L + 0.3963377774 * a + 0.2158037573 * b) ** 3
    m = (L - 0.1055613458 * a - 0.0638541728 * b) ** 3
    s = (L - 0.0894841775 * a - 1.2914855480 * b) ** 3
    return np.stack(
        [
            4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s,
            -1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s,
            -0.0041960863 * l - 0.7034186147 * m + 1.7076147010 * s,
        ],
        axis=-1,
    )


def srgb8_to_oklab(rgb8: np.ndarray) -> np.ndarray:
    return linear_to_oklab(srgb_to_linear(np.asarray(rgb8, dtype=np.float64) / 255.0))


def gamut_fit(lab: np.ndarray, steps: int = 12) -> np.ndarray:
    """Linear sRGB of an OKLab colour, chroma reduced (L and hue kept) until it fits.

    Bisection on the chroma scale: the colour lands on the gamut boundary instead of having
    its channels clipped, which would shift hue and lightness.
    """
    lab = np.asarray(lab, dtype=np.float64)
    rgb = oklab_to_linear(lab)
    bad = np.any((rgb < 0) | (rgb > 1), axis=-1)
    if not np.any(bad):
        return rgb
    lo = np.zeros(bad.shape)
    hi = np.ones(bad.shape)
    for _ in range(steps):
        mid = (lo + hi) / 2
        trial = oklab_to_linear(np.stack([lab[..., 0], lab[..., 1] * mid, lab[..., 2] * mid], axis=-1))
        ok = np.all((trial >= 0) & (trial <= 1), axis=-1)
        lo = np.where(ok, mid, lo)
        hi = np.where(ok, hi, mid)
    fitted = oklab_to_linear(np.stack([lab[..., 0], lab[..., 1] * lo, lab[..., 2] * lo], axis=-1))
    return np.where(bad[..., None], np.clip(fitted, 0, 1), rgb)


def soft_lightness(target_l, dev, k: float = K_TEXTURE):
    """L' = L_target + k·dev, linear between the knees, bending smoothly so it never leaves (0, 1).

    Measured on the 29 Semilla skein photos, the spread of OKLab L inside a yarn is about the same
    (std ≈ 0.10–0.12) for light and dark shades, so the deviation is added, not scaled. Only near
    black and near white it is squeezed, as a camera does: below L_KNEE_LO and above L_KNEE_HI the
    curve turns into an exponential tail with the same value and slope at the knee (C1).
    """
    x = np.asarray(target_l, dtype=np.float64) + k * np.asarray(dev, dtype=np.float64)
    lo, hi = L_KNEE_LO, L_KNEE_HI
    down = lo * np.exp((np.minimum(x, lo) - lo) / lo)
    up = 1 - (1 - hi) * np.exp(-(np.maximum(x, hi) - hi) / (1 - hi))
    return np.where(x < lo, down, np.where(x > hi, up, x))


def chroma_ratio(c, zone_c):
    """C/C̄ of the zone, faded to 1 when the zone is near grey (ratio there is only noise)."""
    zc = max(float(zone_c), 1e-6)
    raw = np.clip(np.asarray(c, dtype=np.float64) / max(zc, CHROMA_EPS), 0, CHROMA_RATIO_MAX)
    w = np.clip((zc - CHROMA_EPS / 2) / (CHROMA_EPS * 1.5), 0, 1)
    w = w * w * (3 - 2 * w)
    return 1 + w * (raw - 1)


def valid_lhi(x) -> bool:
    """True when x is a usable zone lHi: a real number (bool does not count), finite,
    LHI_MIN <= x <= 1, the same range as validHi in kit-media.js.

    zones.json is hand-editable data: a lHi of Infinity (1e400), NaN, a negative, 2, a string,
    a bool, a 401-digit integer or a float below LHI_MIN (1e-50, 0.0005) is not a P95 and must
    not reach any arithmetic (review, finding 3; the float() keeps a huge int from raising
    OverflowError instead of being rejected).
    """
    if isinstance(x, bool) or not isinstance(x, (int, float)):
        return False
    try:
        v = float(x)
    except (OverflowError, ValueError):
        return False
    return math.isfinite(v) and LHI_MIN <= v <= 1.0


def fit_lightness(target_l, k: float = K_TEXTURE, dev95=None, zL: float = 0.0) -> tuple[float, float]:
    """(T_eff, k_eff) for a zone: the highlight fit that keeps light shades from flattening.

    Only light targets move: T <= L_LIGHT_FROM (mid and dark shades) is returned unchanged,
    whatever the zone's spread (review, finding 1: mid shades used to shift). Above
    t0 = max(L_LIGHT_FROM, cap - k*dev95) the excess is shared: HIGHLIGHT_SHARE shifts the
    target down, the rest lowers k by the excess over devMax = max(1 - zL, dev95). No pixel
    of a zone is brighter than white, so dev <= 1 - zL <= devMax, and for every pixel
    dL'/dt = (1-s)*(1 - dev/devMax) >= 0: a lighter target never darkens a pixel, and T_eff
    strictly grows with T (white stays lighter than creamy; review, finding 2).
    dev95 is the zone's lHi (P95 lightness above the zone mean, from zones.json); when it is
    not a finite LHI_MIN <= x <= 1 (None, a bad hand-edit) the pair comes back unchanged, the
    behaviour before lHi existed.
    """
    t, kk = float(target_l), float(k)
    if not valid_lhi(dev95):
        return t, kk
    t0 = max(L_LIGHT_FROM, L_HIGHLIGHT_CAP - kk * dev95)
    excess = t - t0
    if excess <= 0:
        return t, kk
    dev_max = max(1.0 - float(zL), float(dev95))
    t_eff = t - HIGHLIGHT_SHARE * excess
    k_eff = kk - (1 - HIGHLIGHT_SHARE) * excess / dev_max
    return t_eff, max(0.0, k_eff)


def lift_dev(dev: np.ndarray, lift: float, dev95) -> np.ndarray:
    """Deviation from the zone mean after the light-lift shaping (see LIFT_* above).

    lift = target L - zone L (> LIFT_MIN here). r ramps 0 -> 1. Above lHi (dev95, a valid one only):
    e = dev - lHi, dev = lHi + (1 - r)·e + r·LIFT_KNEE·tanh(e / LIFT_KNEE). Below zero:
    dev = dev·(1 + (LIFT_KD - 1)·r). Without a valid lHi only the shadows change.
    """
    r = min(max((lift - LIFT_MIN) / LIFT_RAMP, 0.0), 1.0)
    if valid_lhi(dev95):
        hi = float(dev95)
        e = np.maximum(dev - hi, 0.0)
        squeezed = hi + (1 - r) * e + r * LIFT_KNEE * np.tanh(e / LIFT_KNEE)
        dev = np.where(dev > hi, squeezed, dev)
    kd = 1 + (LIFT_KD - 1) * r
    return np.where(dev < 0, dev * kd, dev)


def recolour_lab(
    lab: np.ndarray, zone_mean: np.ndarray, target: np.ndarray, k: float = K_TEXTURE, dev95: float | None = None,
    fit: tuple[float, float] | None = None,
) -> np.ndarray:
    """OKLab of the source pixels recoloured to the target OKLab, keeping the zone's texture.

    dev95: the zone's lHi (see fit_lightness); None = the behaviour before lHi existed.
    fit: (T_eff, k_eff[, a_eff, b_eff]) from zone_fit; given, it replaces fit_lightness, and
    a_eff, b_eff (when present) replace the target's a, b for hue and chroma.
    """
    L = lab[..., 0]
    C = np.hypot(lab[..., 1], lab[..., 2])
    zL = float(zone_mean[0])
    zC = float(np.hypot(zone_mean[1], zone_mean[2]))
    tL = float(target[0])
    ta, tb = (float(fit[2]), float(fit[3])) if fit is not None and len(fit) > 3 else (float(target[1]), float(target[2]))
    tC = float(np.hypot(ta, tb))
    h = float(np.arctan2(tb, ta))
    t_eff, k_eff = (fit[0], fit[1]) if fit is not None else fit_lightness(tL, k, dev95, zL)
    dev = L - zL
    if tL - zL > LIFT_MIN:  # light shade over a darker zone: calm the sparkles, deepen the shadows
        dev = lift_dev(dev, tL - zL, dev95)
    L2 = soft_lightness(t_eff, dev, k_eff)
    C2 = tC * chroma_ratio(C, zC)
    return np.stack([L2, C2 * np.cos(h), C2 * np.sin(h)], axis=-1)


def recolour_image(rgb8: np.ndarray, zones: list, k: float = K_TEXTURE) -> np.ndarray:
    """sRGB uint8 image recoloured by soft zone masks.

    zones: (mask 0..1 HxW, zone mean OKLab, target OKLab[, dev95 = the zone's lHi[, fit]]).
    Pixels blend in linear light: out = orig·(1 − Σm) + Σ m·recoloured. The original image is
    not modified. A 3-tuple omits dev95: the behaviour before lHi existed; fit = (T_eff, k_eff)
    from zone_fit.
    """
    lin = srgb_to_linear(rgb8.astype(np.float64) / 255.0)
    lab = linear_to_oklab(lin)
    acc = np.zeros_like(lin)
    total = np.zeros(lin.shape[:2])
    for zone in zones:
        m = np.clip(zone[0], 0, 1)
        if not np.any(m > 0):
            continue
        dev95 = zone[3] if len(zone) > 3 else None
        fit = zone[4] if len(zone) > 4 else None
        acc += m[..., None] * gamut_fit(zone_lab(lab, zone[1], zone[2], k, dev95, fit))
        total += m
    total = np.clip(total, 0, 1)
    out = lin * (1 - total[..., None]) + acc
    return np.round(linear_to_srgb(out) * 255).astype(np.uint8)


def valid_mean(x) -> bool:
    """A zone mean usable by the fit: three finite numbers (zones.json is hand-editable)."""
    try:
        v = list(x)
    except TypeError:
        return False
    return len(v) == 3 and all(isinstance(c, (int, float)) and not isinstance(c, bool) and math.isfinite(c) for c in v)


def zone_sample(rgb8: np.ndarray, mask: np.ndarray, others=()) -> dict:
    """The pixels zone_fit evaluates, as kit-media.js zoneSample takes them: the zone's interior
    - mask >= 0.99, else >= 0.9, else >= 0.5 when fewer than FIT_CORE_MIN pixels qualify, else
    mask > 0 (owner's coordinator 13.12: the colour is matched on the body of the garment) - and
    of it (thinned to FIT_POOL) FIT_SAMPLE pixels at even quantiles of the photo's luma (integer Rec. 709 weights on
    the 8-bit values, ties by position: no randomness, the same pick in both languages). A plain
    every-n-th pick aliases with the knit and misses the full mean by up to 0.9 dE at 512. At each threshold the pixels no
    other zone touches come first: there the composite is the zone alone and its fit does not
    depend on the neighbours (round 8f). mask: 0..1, the zone's weight; others: the other zones'
    masks (0..1), so the fit sees the composite the page shows."""
    m = np.asarray(mask, dtype=np.float64).reshape(-1)
    alone = np.ones(len(m), dtype=bool)
    for o in others:
        alone &= np.asarray(o, dtype=np.float64).reshape(-1) <= 0
    idx = np.flatnonzero(m > 0)
    for core in FIT_CORE:  # the zone's interior: the buyer sees the body, the edge is blended
        inner = m >= core
        pick = next((c for c in (inner & alone, inner) if np.count_nonzero(c) >= FIT_CORE_MIN), None)
        if pick is not None:
            idx = np.flatnonzero(pick)
            break
    if not len(idx):
        return {"lab": np.zeros((0, 3)), "lin": np.zeros((0, 3)), "m": np.zeros(0), "mo": np.zeros((0, len(others))), "idx": idx}
    idx = idx[:: math.ceil(len(idx) / FIT_POOL)] if len(idx) > FIT_POOL else idx  # a pool to sort
    if len(idx) > FIT_SAMPLE:  # quantiles of the photo's lightness: the robust mean and the folds
        px = np.asarray(rgb8).reshape(-1, 3)[idx].astype(np.int64)  # of the full interior survive
        key = (2126 * px[:, 0] + 7152 * px[:, 1] + 722 * px[:, 2]) * len(m) + idx  # integer luma, then position
        order = idx[np.argsort(key)]
        idx = np.sort(order[(np.arange(FIT_SAMPLE) * 2 + 1) * len(order) // (2 * FIT_SAMPLE)])
    lin = srgb_to_linear(np.asarray(rgb8, dtype=np.float64).reshape(-1, 3)[idx] / 255.0)
    mo = np.stack([np.asarray(o, dtype=np.float64).reshape(-1)[idx] for o in others], axis=1) if len(others) else np.zeros((len(idx), 0))
    return {"lab": linear_to_oklab(lin), "lin": lin, "m": m[idx], "mo": mo, "idx": idx}


def _percentile(x: np.ndarray, p: float) -> float:
    """numpy's linear percentile, written out so kit-media.js can do the same steps."""
    s = np.sort(x)
    pos = (len(s) - 1) * p / 100
    lo = int(math.floor(pos))
    hi = min(lo + 1, len(s) - 1)
    return float(s[lo] + (s[hi] - s[lo]) * (pos - lo))


def _others_base(sample: dict, others, k: float = K_TEXTURE) -> tuple[np.ndarray, np.ndarray]:
    """The other zones' part of the composite at the sample pixels, as render2d adds it:
    sum of m_i * recoloured_i (linear light) and sum of m_i. others: (mean, target, dev95, fit)
    per column of sample["mo"]; fit None = fit_lightness (an unshaded zone: target = its mean)."""
    n = len(sample["m"])
    acc, total = np.zeros((n, 3)), np.zeros(n)
    for i, (mean, target, dev95, fit) in enumerate(others):
        mi = sample["mo"][:, i]
        if not np.any(mi > 0):
            continue
        rec = gamut_fit(zone_lab(sample["lab"], np.asarray(mean), np.asarray(target), k, dev95, fit))
        acc += mi[:, None] * rec
        total += mi
    return acc, total


# Variant Q (owner 17.12): a zone's L takes the skein line's L distribution. The shape is a property of the
# yarn line, stored once per kit as zones.json "skeinShape": {"ref", "a": [17], "b": [17]}: offset_k(L) =
# a_k + b_k * (L - ref) for the 17 quantiles P0..P100 (step 6.25) of the skein's L, clipped to [P1, P97],
# minus its mean. Linear in the target L: the residual spread across Loch Lomond shades is <= 0.043 (P0).
Q_POINTS = [100.0 * i / 16 for i in range(17)]
Q_EPS = 1e-7


def _num(v) -> bool:
    """A finite number of exact type int or float (no bool, numpy scalar, str or None); an int too large for
    a float is not a number here."""
    if type(v) not in (int, float):
        return False
    try:
        return math.isfinite(float(v))
    except (OverflowError, ValueError):
        return False


def valid_shape(spec) -> bool:
    """Strict skeinShape: a dict with exactly ref, a, b (and an optional str source); ref a number in [0, 1];
    a and b lists of 17 numbers with |v| <= 1. Total: any other input is False, never an exception."""
    try:
        if type(spec) is not dict or set(spec) - {"ref", "a", "b", "source"} or not {"ref", "a", "b"} <= set(spec):
            return False
        if "source" in spec and type(spec["source"]) is not str:
            return False
        a, b, ref = spec["a"], spec["b"], spec["ref"]
        if type(a) is not list or type(b) is not list or len(a) != 17 or len(b) != 17 or not _num(ref):
            return False
        if not 0.0 <= float(ref) <= 1.0:
            return False
        for i in range(17):
            if not (_num(a[i]) and abs(float(a[i])) <= 1.0 and _num(b[i]) and abs(float(b[i])) <= 1.0):
                return False
        return True
    except Exception:
        return False


def shape_offsets(spec, target_l: float) -> np.ndarray:
    a = np.asarray(spec["a"], dtype=np.float64)
    b = np.asarray(spec["b"], dtype=np.float64)
    return a + b * (float(target_l) - float(spec["ref"]))


def q_lab(lab: np.ndarray, zone_mean, target, qf: dict) -> np.ndarray:
    """Variant Q pixels: L by the zone's quantile -> the target quantile (np.interp, clamped at the ends);
    chroma and hue from the target a, b, with the zone's chroma_ratio (as the page does)."""
    L = lab[..., 0]
    Cc = np.hypot(lab[..., 1], lab[..., 2])
    zC = float(np.hypot(zone_mean[1], zone_mean[2]))
    ta, tb = float(target[1]), float(target[2])
    tC = float(np.hypot(ta, tb))
    h = float(np.arctan2(tb, ta))
    tgt = np.maximum.accumulate(np.asarray(qf["tgt"], dtype=np.float64))  # output curve never decreases
    L2 = np.interp(L, np.asarray(qf["src"], dtype=np.float64), tgt)
    C2 = tC * chroma_ratio(Cc, zC)
    return np.stack([L2, C2 * np.cos(h), C2 * np.sin(h)], axis=-1)


def zone_lab(lab: np.ndarray, zone_mean, target, k: float, dev95, fit) -> np.ndarray:
    """One dispatch for every path (draw, fit, neighbours): a dict fit is variant Q, else recolour_lab."""
    if isinstance(fit, dict):
        return q_lab(lab, zone_mean, target, fit)
    return recolour_lab(lab, zone_mean, target, k, dev95, fit)


def _q_nodes_ok(qf) -> bool:
    """Every knot of src and tgt a number in [0, 1] (explicit index loop); anything else is False."""
    try:
        for key in ("src", "tgt"):
            for i in range(17):
                v = qf[key][i]
                if not (_num(v) and 0.0 <= float(v) <= 1.0):
                    return False
        return True
    except Exception:
        return False


def _q_try(target, zone_mean, sample: dict, shape, k: float, others, dev95):
    """The whole Q path of one zone, or None. Any failure (an invalid shape, an exception, a knot that is not a
    number in [0, 1]) returns None: the zone then takes the old path, bit for bit as without a shape."""
    try:
        if not valid_shape(shape):
            return None
        qf = _q_fit(target, zone_mean, sample, shape, _others_base(sample, others, k), dev95)
        return qf if _q_nodes_ok(qf) else None
    except Exception:
        return None


def _q_fit(target, zone_mean, sample: dict, spec, base, dev95) -> dict:
    """Variant Q fit: source knots = P0..P100 of the zone sample's L (+ tiny ramp to stay increasing); the
    target knots = target L + shape(target L) + delta. delta is the shift that makes the rendered robust mean
    equal the target L: rendered through the same _sample_render as the draw (one path for fit and draw)."""
    t = float(target[0])
    w = sample["m"]
    zone_L = sample["lab"][:, 0]
    src = np.array([_percentile(zone_L, p) for p in Q_POINTS])
    src = np.maximum.accumulate(src) + np.arange(17) * Q_EPS
    offs = shape_offsets(spec, t)
    delta = 0.0
    for _ in range(8):
        qf = {"src": src, "tgt": t + offs + delta}
        out = _sample_render(sample, zone_mean, target, qf, base, dev95)
        err = t - float(_robust(out, w, zone_mean)[0])
        delta += err
        if abs(err) < 1e-10:
            break
    tgt = np.maximum.accumulate(t + offs + delta)
    return {"src": [float(v) for v in src], "tgt": [float(v) for v in tgt], "delta": float(delta)}


def _sample_render(sample: dict, zone_mean, target, fit, base=None, dev95=None) -> np.ndarray:
    """OKLab of the sample pixels as the page shows them: recoloured with fit, gamut fitted,
    blended by the masks in linear light with the other zones' part (render2d)."""
    rec = gamut_fit(zone_lab(sample["lab"], np.asarray(zone_mean), np.asarray(target), K_TEXTURE, dev95, fit))
    m = sample["m"]
    acc, total = base if base is not None else (0.0, np.zeros(len(m)))
    rest = 1 - np.clip(total + m, 0, 1)
    return linear_to_oklab(sample["lin"] * rest[:, None] + acc + m[:, None] * rec)


def _robust(out: np.ndarray, w: np.ndarray, fallback) -> np.ndarray:
    """robust_mean of the rendered sample: P3..P97 of L, C up to its P98, weighted by the mask.
    The trim can drop every pixel (two pixels: both fall outside P3..P97): then the untrimmed
    weighted mean; no weight at all: fallback (the zone mean). Never 0/0."""
    L, C = out[:, 0], np.hypot(out[:, 1], out[:, 2])
    lo, hi, c_hi = _percentile(L, 3), _percentile(L, 97), _percentile(C, 98)
    keep = (L >= lo) & (L <= hi) & (C <= c_hi)
    for sel in (keep, np.ones(len(w), dtype=bool)):
        ws = float(w[sel].sum())
        if ws > 0:
            return (out[sel] * w[sel, None]).sum(0) / ws
    return np.asarray(fallback, dtype=np.float64)


def _solve(miss, t: float, center: float | None = None) -> float:
    """T_eff in [t - 0.5, t + 0.5] where miss(T_eff) = shown L - t crosses 0: Illinois false
    position (the shown L rises with T_eff). Both ends on one side: the target is out of reach,
    the end with the smaller miss. Every step stays inside the bracket. center: a warm search in
    center +- FIT_WARM with FIT_WARM_STEPS steps; no crossing there: the full bracket."""
    if center is not None:
        a, b = max(t - 0.5, center - FIT_WARM), min(t + 0.5, center + FIT_WARM)
        fa, fb = miss(a), miss(b)
        steps = FIT_WARM_STEPS
        if (fa > 0) == (fb > 0):
            return _solve(miss, t)
    else:
        a, b = t - 0.5, t + 0.5
        fa, fb = miss(a), miss(b)
        steps = FIT_T_STEPS
        if (fa > 0) == (fb > 0):
            return a if abs(fa) <= abs(fb) else b
    side = 0
    for _ in range(steps):
        d = fb - fa
        if abs(d) < FIT_EPS:
            break
        c = min(max((a * fb - b * fa) / d, a), b)
        fc = miss(c)
        if fc == 0:
            return c
        if (fc > 0) == (fb > 0):
            b, fb = c, fc
            if side == -1:
                fa /= 2
            side = -1
        else:
            a, fa = c, fc
            if side == 1:
                fb /= 2
            side = 1
    d = fb - fa
    return min(max((a * fb - b * fa) / d, a), b) if abs(d) >= FIT_EPS else (a + b) / 2


def _finite(fit) -> bool:
    return all(math.isfinite(v) for v in fit)


def zone_fit(target, zone_mean, sample: dict, k: float = K_TEXTURE, others=(), dev95: float | None = None, shape=None):
    """(T_eff, k_eff, a_eff, b_eff) so the zone, as the page shows it, has the shade's colour.

    Shades are measured as robust_mean of their skein photo, so the zone is measured the same
    way: the robust mean of the rendered sample (recoloured, gamut fitted, blended by the masks
    with the other zones at their shades - others, see _others_base) equals the target. L: the
    offset T_eff - T by false position (_solve; the zone mean in zones.json is itself a robust
    mean, so the offset is not zero even for mid shades, about 0.005; near white the knee needs
    far more: white 0.939 was shown as 0.871, owner 13.12). Folds: if the rendered P95 - P5 of
    L falls under FIT_FOLDS of the photo's, the texture gain k_eff rises (bisection up to
    FIT_K_MAX, FIT_K_STEPS steps) and the offset is solved again (warm: within FIT_WARM of the
    last); when both cannot hold, the mean wins. a, b:
    FIT_AB_ROUNDS rounds move the target's a, b by the rendered mean's miss (the soft edge
    mixes in the photo's colour, the chroma ratio does not average to 1), each followed by the
    L offset again. None: an invalid zone mean, an empty sample or a non-finite result - the
    page draws the zone with fit_lightness, the behaviour before (and remembers the None).
    dev95: the zone's own lHi. The fit renders through recolour_lab with it, the same as the draw does,
    so a light target over a dark zone fits the mean the page shows (without it: ~0.7 dE00 off at L 0.78).
    """
    if not valid_mean(zone_mean) or not len(sample["m"]):
        return None
    if shape is not None:
        qf = _q_try(target, zone_mean, sample, shape, k, others, dev95)
        if qf is not None:
            return qf
        dev95 = None  # not Q: the old path, exactly as without a shape
    t, ta, tb = (float(v) for v in target)
    w = sample["m"]
    base = _others_base(sample, others, k)
    folds = _percentile(sample["lab"][:, 0], 95) - _percentile(sample["lab"][:, 0], 5)
    ab = [ta, tb]

    def render(te: float, kk: float) -> np.ndarray:
        return _sample_render(sample, zone_mean, target, (te, kk, *ab), base, dev95)

    def solve(kk: float, center: float | None = None) -> float:
        return _solve(lambda x: float(_robust(render(x, kk), w, zone_mean)[0]) - t, t, center)

    def spread(te: float, kk: float) -> float:
        L = render(te, kk)[:, 0]
        return _percentile(L, 95) - _percentile(L, 5)

    kk = float(k)
    te = solve(kk)
    if spread(te, kk) < FIT_FOLDS * folds:
        lo, hi = kk, FIT_K_MAX
        for _ in range(FIT_K_STEPS):
            mid = (lo + hi) / 2
            if spread(solve(mid, te), mid) >= FIT_FOLDS * folds:
                hi = mid
            else:
                lo = mid
        kk = hi
        te = solve(kk, te)
    for _ in range(FIT_AB_ROUNDS):
        got = _robust(render(te, kk), w, zone_mean)
        ab = [ab[0] + ta - float(got[1]), ab[1] + tb - float(got[2])]
        te = solve(kk, te)
    fit = (te, kk, ab[0], ab[1])
    return fit if _finite(fit) else None


def _own_hi(zone: dict):
    """The zone's lHi for its own fit: only a variant Q zone (valid skeinShape) renders the fit with it, as the
    draw does. Without a shape the fit stays as it was (no lHi), bit for bit."""
    return zone.get("hi") if valid_shape(zone.get("shape")) else None


def _fit_move(old, new) -> float:
    """How far a zone's fit moved in one round: 4-tuples by their values, variant Q fits (dicts) by their target
    knots and shift. Fits of different kinds, or a None on one side only, are an infinite move."""
    if (old is None) != (new is None):
        return float("inf")
    if old is None:
        return 0.0
    if isinstance(old, dict) != isinstance(new, dict):
        return float("inf")
    if isinstance(old, dict):
        return max(max(abs(x - y) for x, y in zip(old["tgt"], new["tgt"], strict=True)), abs(old["delta"] - new["delta"]))
    return max(abs(x - y) for x, y in zip(old, new, strict=True))


class _ZoneLeftQ(Exception):
    """A zone's Q path failed in a round: the fit restarts with that zone on the old path."""

    def __init__(self, j: int):
        super().__init__(j)
        self.j = j


def fit_zones(zones: list, k: float = K_TEXTURE) -> tuple[list, list]:
    """Every zone's fit as the page computes it on a tap (kit-media.js fitZones): zones = dicts
    with mean, target (None: no shade), hi (lHi) and sample (zone_sample with the other zones'
    masks in zone order). A zone whose sample no other zone touches is fitted alone; the others
    are fitted against their neighbours at the neighbours' final fits - the same parameters the
    frame is drawn with - in FIT_SWEEPS rounds until no fit moves by FIT_SWEEP_TOL. Returns the
    fits and, per zone, the neighbour fits its own fit was solved against.

    Each zone has one mode for the whole fit: variant Q when its skeinShape is valid. A zone whose Q path fails
    in any round leaves Q at once and the fit restarts without it, so a round never compares a Q fit with an old
    one. Any other failure recomputes every zone on the old path, bit for bit as without a shape.
    """
    mode = [valid_shape(z.get("shape")) for z in zones]
    if not any(mode):
        return _fit_zones_once(zones, k, mode)
    try:
        while any(mode):
            try:
                return _fit_zones_once(zones, k, mode)
            except _ZoneLeftQ as e:
                mode[e.j] = False
        return _fit_zones_once(zones, k, mode)
    except Exception:
        # last line of defence: whatever failed in the Q machinery, every zone is fitted on the old path, bit for bit
        # as a kit without skeinShape
        return _fit_zones_once(zones, k, [False] * len(zones))


def _fit_zones_once(zones: list, k: float, mode: list) -> tuple[list, list]:
    n = len(zones)
    fits: list = [None] * n
    used: list = [None] * n

    def fit_one(j: int, others) -> object:
        on_q = mode[j]
        fit = zone_fit(zones[j]["target"], zones[j]["mean"], zones[j]["sample"], k, others,
                       dev95=_own_hi(zones[j]) if on_q else None, shape=zones[j].get("shape") if on_q else None)
        if on_q and fit is not None and not isinstance(fit, dict):
            raise _ZoneLeftQ(j)
        return fit

    def others_of(j: int) -> list:
        return [(zones[i]["mean"], zones[i]["target"] if zones[i]["target"] is not None else zones[i]["mean"], zones[i].get("hi"), fits[i]) for i in range(n) if i != j]

    def touched(j: int) -> bool:
        return bool(np.any(zones[j]["sample"]["mo"] > 0))

    live = [j for j in range(n) if zones[j]["target"] is not None]
    for j in live:
        if not touched(j):
            fits[j] = fit_one(j, ())
            used[j] = []
    coupled = [j for j in live if touched(j)]
    for _ in range(FIT_SWEEPS):
        moved = 0.0
        for j in coupled:
            others = others_of(j)
            new = fit_one(j, others)
            old = fits[j]
            moved = max(moved, _fit_move(old, new))
            fits[j], used[j] = new, [o[3] for o in others]
        if moved < FIT_SWEEP_TOL:
            break
    return fits, used


def robust_mean(lab: np.ndarray, weight: np.ndarray | None = None, lo: float = 3, hi: float = 97, chroma_hi: float = 98) -> np.ndarray:
    """Mean OKLab of a zone without highlights and deep gaps.

    Drops pixels outside the [lo, hi] lightness percentiles (glints, gaps between plies) and
    above the chroma_hi chroma percentile (stray coloured fibres). Same rule for the yarn photo
    and for the garment zone, so both means are measured alike.
    """
    flat = lab.reshape(-1, 3)
    w = np.ones(len(flat)) if weight is None else np.asarray(weight, dtype=np.float64).reshape(-1)
    sel = w > 0
    L = flat[:, 0]
    C = np.hypot(flat[:, 1], flat[:, 2])
    l_lo, l_hi = np.percentile(L[sel], [lo, hi])
    c_hi = np.percentile(C[sel], chroma_hi)
    keep = sel & (L >= l_lo) & (L <= l_hi) & (C <= c_hi)
    ww = w[keep]
    return (flat[keep] * ww[:, None]).sum(0) / ww.sum()


# ---------------------------------------------------------------- CIELAB and CIEDE2000

_M_XYZ = np.array(
    [[0.4124564, 0.3575761, 0.1804375], [0.2126729, 0.7151522, 0.0721750], [0.0193339, 0.1191920, 0.9503041]]
)
_WHITE = np.array([0.95047, 1.0, 1.08883])


def linear_to_cielab(rgb: np.ndarray) -> np.ndarray:
    xyz = rgb @ _M_XYZ.T / _WHITE
    e = 216 / 24389
    f = np.where(xyz > e, np.cbrt(xyz), (24389 / 27 * xyz + 16) / 116)
    return np.stack([116 * f[..., 1] - 16, 500 * (f[..., 0] - f[..., 1]), 200 * (f[..., 1] - f[..., 2])], axis=-1)


def delta_e2000(lab1: np.ndarray, lab2: np.ndarray) -> np.ndarray:
    L1, a1, b1 = (np.asarray(lab1, dtype=np.float64)[..., i] for i in range(3))
    L2, a2, b2 = (np.asarray(lab2, dtype=np.float64)[..., i] for i in range(3))
    C1 = np.hypot(a1, b1)
    C2 = np.hypot(a2, b2)
    Cm = (C1 + C2) / 2
    G = 0.5 * (1 - np.sqrt(Cm**7 / (Cm**7 + 25.0**7)))
    a1p, a2p = (1 + G) * a1, (1 + G) * a2
    C1p, C2p = np.hypot(a1p, b1), np.hypot(a2p, b2)
    h1p = np.degrees(np.arctan2(b1, a1p)) % 360
    h2p = np.degrees(np.arctan2(b2, a2p)) % 360
    dLp = L2 - L1
    dCp = C2p - C1p
    dh = h2p - h1p
    dh = np.where(dh > 180, dh - 360, np.where(dh < -180, dh + 360, dh))
    dh = np.where(C1p * C2p == 0, 0, dh)
    dHp = 2 * np.sqrt(C1p * C2p) * np.sin(np.radians(dh / 2))
    Lpm = (L1 + L2) / 2
    Cpm = (C1p + C2p) / 2
    hs = h1p + h2p
    hpm = np.where(
        C1p * C2p == 0,
        hs,
        np.where(np.abs(h1p - h2p) <= 180, hs / 2, np.where(hs < 360, (hs + 360) / 2, (hs - 360) / 2)),
    )
    T = (
        1
        - 0.17 * np.cos(np.radians(hpm - 30))
        + 0.24 * np.cos(np.radians(2 * hpm))
        + 0.32 * np.cos(np.radians(3 * hpm + 6))
        - 0.20 * np.cos(np.radians(4 * hpm - 63))
    )
    dtheta = 30 * np.exp(-(((hpm - 275) / 25) ** 2))
    Rc = 2 * np.sqrt(Cpm**7 / (Cpm**7 + 25.0**7))
    Sl = 1 + 0.015 * (Lpm - 50) ** 2 / np.sqrt(20 + (Lpm - 50) ** 2)
    Sc = 1 + 0.045 * Cpm
    Sh = 1 + 0.015 * Cpm * T
    Rt = -np.sin(np.radians(2 * dtheta)) * Rc
    return np.sqrt((dLp / Sl) ** 2 + (dCp / Sc) ** 2 + (dHp / Sh) ** 2 + Rt * (dCp / Sc) * (dHp / Sh))
