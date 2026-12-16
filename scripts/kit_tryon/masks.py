"""Mask helpers of the kit try-on preparation: k-means in OKLab, erosion, guided filter.

numpy only (the project already depends on it); no model download, no GPU.
"""

from __future__ import annotations

import numpy as np


def kmeans(x: np.ndarray, init: np.ndarray, iters: int = 30) -> tuple[np.ndarray, np.ndarray]:
    """Plain Lloyd k-means from given centres (deterministic). Returns (centres, labels)."""
    c = np.asarray(init, dtype=np.float64).copy()
    lab = np.zeros(len(x), dtype=np.int64)
    for _ in range(iters):
        d = ((x[:, None, :] - c[None, :, :]) ** 2).sum(-1)
        lab = d.argmin(1)
        new = np.array([x[lab == j].mean(0) if np.any(lab == j) else c[j] for j in range(len(c))])
        if np.allclose(new, c, atol=1e-7):
            break
        c = new
    return c, lab


def erode(mask: np.ndarray, r: int, pad_value: bool = False) -> np.ndarray:
    """Binary erosion with a (2r+1) square, by shifted minima."""
    m = mask.astype(bool)
    pad = np.pad(m, r, constant_values=pad_value)
    out = np.ones_like(m)
    h, w = m.shape
    for dy in range(-r, r + 1):
        for dx in range(-r, r + 1):
            out &= pad[r + dy : r + dy + h, r + dx : r + dx + w]
    return out


def box(img: np.ndarray, r: int) -> np.ndarray:
    """Mean over a (2r+1) square window, edges normalised (integral image)."""
    h, w = img.shape
    ii = np.pad(np.cumsum(np.cumsum(img, 0), 1), ((1, 0), (1, 0)))
    y0 = np.clip(np.arange(h) - r, 0, h)
    y1 = np.clip(np.arange(h) + r + 1, 0, h)
    x0 = np.clip(np.arange(w) - r, 0, w)
    x1 = np.clip(np.arange(w) + r + 1, 0, w)
    s = ii[y1][:, x1] - ii[y0][:, x1] - ii[y1][:, x0] + ii[y0][:, x0]
    n = (y1 - y0)[:, None] * (x1 - x0)[None, :]
    return s / n


def guided_filter(guide: np.ndarray, src: np.ndarray, r: int = 2, eps: float = 1e-3) -> np.ndarray:
    """He et al. guided filter (grey guide): smooths src but keeps the guide's edges."""
    mi = box(guide, r)
    mp = box(src, r)
    cov = box(guide * src, r) - mi * mp
    var = box(guide * guide, r) - mi * mi
    a = cov / (var + eps)
    b = mp - a * mi
    return box(a, r) * guide + box(b, r)


def dilate(mask: np.ndarray, r: int) -> np.ndarray:
    return ~erode(~mask.astype(bool), r, pad_value=True)


def remove_small_components(mask: np.ndarray, min_area: int, min_span: int = 0) -> np.ndarray:
    """Drop 8-connected True components smaller than min_area unless their bbox span >= min_span."""
    m = mask.astype(bool)
    if min_area <= 1 or not np.any(m):
        return m.copy()
    h, w = m.shape
    visited = np.zeros_like(m)
    out = np.zeros_like(m)
    ys, xs = np.nonzero(m)
    for sy, sx in zip(ys.tolist(), xs.tolist()):
        if visited[sy, sx]:
            continue
        stack = [(sy, sx)]
        visited[sy, sx] = True
        comp: list[tuple[int, int]] = []
        y0 = y1 = sy
        x0 = x1 = sx
        while stack:
            y, x = stack.pop()
            comp.append((y, x))
            if y < y0:
                y0 = y
            elif y > y1:
                y1 = y
            if x < x0:
                x0 = x
            elif x > x1:
                x1 = x
            for ny in range(max(0, y - 1), min(h, y + 2)):
                for nx in range(max(0, x - 1), min(w, x + 2)):
                    if m[ny, nx] and not visited[ny, nx]:
                        visited[ny, nx] = True
                        stack.append((ny, nx))
        if len(comp) >= min_area or (min_span > 0 and max(y1 - y0 + 1, x1 - x0 + 1) >= min_span):
            for y, x in comp:
                out[y, x] = True
    return out


def soften(hard: np.ndarray, guide_l: np.ndarray, close_px: int = 3, r: int = 2, eps: float = 2e-3) -> np.ndarray:
    """Soft 0..1 mask from a hard one: close pin holes, then feather along the photo's own edges."""
    closed = erode(dilate(hard, close_px), close_px)
    return np.clip(guided_filter(guide_l, closed.astype(np.float64), r, eps), 0, 1)
