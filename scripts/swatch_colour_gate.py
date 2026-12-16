#!/usr/bin/env python3
"""Compare a visible yarn swatch to the same Shopware thumbnail on white."""

from __future__ import annotations

import argparse
import io
from urllib.parse import urljoin

import numpy as np
from PIL import Image
from playwright.sync_api import Error, sync_playwright


DEFAULT_SELECTOR = (
    '[data-hw-swatch]:not(.hw-product-card-options__section--sold-out *) img, '
    '.hw-colour-configurator.is-hw-visual-configurator '
    '.product-detail-configurator-option-label:not(.is-hw-stock-sold-out) img'
)
MAX_DELTA_E = 1.0


def srgb_to_lab(rgb):
    c = np.where(rgb <= 0.04045, rgb / 12.92, ((rgb + 0.055) / 1.055) ** 2.4)
    m = np.array([[0.4124564, 0.3575761, 0.1804375],
                  [0.2126729, 0.7151522, 0.0721750],
                  [0.0193339, 0.1191920, 0.9503041]])
    xyz = c @ m.T
    xyz = xyz / np.array([0.95047, 1.0, 1.08883])
    f = np.where(xyz > (6 / 29) ** 3, np.cbrt(xyz), xyz / (3 * (6 / 29) ** 2) + 4 / 29)
    L = 116 * f[..., 1] - 16
    a = 500 * (f[..., 0] - f[..., 1])
    b = 200 * (f[..., 1] - f[..., 2])
    return np.stack([L, a, b], axis=-1)


def de2000(lab1, lab2):
    L1, a1, b1 = lab1[..., 0], lab1[..., 1], lab1[..., 2]
    L2, a2, b2 = lab2[..., 0], lab2[..., 1], lab2[..., 2]
    C1 = np.hypot(a1, b1)
    C2 = np.hypot(a2, b2)
    Cb = (C1 + C2) / 2
    G = 0.5 * (1 - np.sqrt(Cb ** 7 / (Cb ** 7 + 25 ** 7)))
    a1p = (1 + G) * a1
    a2p = (1 + G) * a2
    C1p = np.hypot(a1p, b1)
    C2p = np.hypot(a2p, b2)
    h1p = np.degrees(np.arctan2(b1, a1p)) % 360
    h2p = np.degrees(np.arctan2(b2, a2p)) % 360
    dLp = L2 - L1
    dCp = C2p - C1p
    dhp = h2p - h1p
    dhp = np.where(dhp > 180, dhp - 360, dhp)
    dhp = np.where(dhp < -180, dhp + 360, dhp)
    dhp = np.where(C1p * C2p == 0, 0, dhp)
    dHp = 2 * np.sqrt(C1p * C2p) * np.sin(np.radians(dhp / 2))
    Lbp = (L1 + L2) / 2
    Cbp = (C1p + C2p) / 2
    hsum = h1p + h2p
    wrapped_mean = np.where(hsum < 360, (hsum + 360) / 2, (hsum - 360) / 2)
    hbp = np.where(np.abs(h1p - h2p) > 180, wrapped_mean, hsum / 2)
    hbp = np.where(C1p * C2p == 0, hsum, hbp)
    T = (1 - 0.17 * np.cos(np.radians(hbp - 30)) + 0.24 * np.cos(np.radians(2 * hbp))
         + 0.32 * np.cos(np.radians(3 * hbp + 6)) - 0.20 * np.cos(np.radians(4 * hbp - 63)))
    dtheta = 30 * np.exp(-(((hbp - 275) / 25) ** 2))
    Rc = 2 * np.sqrt(Cbp ** 7 / (Cbp ** 7 + 25 ** 7))
    Sl = 1 + 0.015 * (Lbp - 50) ** 2 / np.sqrt(20 + (Lbp - 50) ** 2)
    Sc = 1 + 0.045 * Cbp
    Sh = 1 + 0.015 * Cbp * T
    Rt = -np.sin(np.radians(2 * dtheta)) * Rc
    return np.sqrt((dLp / Sl) ** 2 + (dCp / Sc) ** 2 + (dHp / Sh) ** 2 + Rt * (dCp / Sc) * (dHp / Sh))


def mean_lab(screenshot: bytes) -> np.ndarray:
    with Image.open(io.BytesIO(screenshot)) as image:
        rgb = np.asarray(image.convert("RGB"), dtype=float) / 255
    # Stay inside rounded corners and avoid antialiasing at the screenshot edge.
    y, x = (max(1, round(length * 0.15)) for length in rgb.shape[:2])
    return srgb_to_lab(rgb[y:-y, x:-x]).mean(axis=(0, 1))


def measure(url: str, selector: str, thumbnail: str | None, opener: str | None) -> float:
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(chromium_sandbox=True, args=["--force-color-profile=srgb"])
        page = browser.new_page(viewport={"width": 1440, "height": 1000})
        response = page.goto(url, wait_until="domcontentloaded")
        if response is not None and not response.ok:
            raise ValueError(f"Unable to load swatch page: {url}")

        if opener:
            page.locator(opener).click()

        swatch = page.locator(selector).and_(page.locator("img:visible")).first
        swatch.scroll_into_view_if_needed()
        info = swatch.evaluate("""async img => {
            await img.decode();
            const style = getComputedStyle(img);
            return {
                fit: style.objectFit,
                position: style.objectPosition,
                current: img.currentSrc,
                srcset: img.srcset || img.dataset.srcset || ''
            };
        }""")
        actual = swatch.screenshot(animations="disabled")
        with Image.open(io.BytesIO(actual)) as screenshot:
            width, height = screenshot.size
        if min(width, height) < 8:
            raise ValueError("Swatch screenshot is too small to measure")

        if thumbnail is None:
            candidates = [
                urljoin(page.url, candidate.strip().split()[0])
                for candidate in info["srcset"].split(",") if candidate.strip()
            ]
            if not candidates:
                raise ValueError("Swatch has no srcset. Supply its Shopware thumbnail with --thumbnail.")
            thumbnail = info["current"] if info["current"] in candidates else candidates[0]

        reference = browser.new_page()
        reference.set_viewport_size({"width": width, "height": height})
        reference.set_content('<body style="margin:0;background:white"><img alt=""></body>')
        reference.locator("img").evaluate(
            """async (img, ref) => {
                Object.assign(img.style, {
                    display: 'block', width: '100vw', height: '100vh',
                    objectFit: ref.fit, objectPosition: ref.position
                });
                img.src = ref.url;
                await img.decode();
            }""",
            {"url": urljoin(page.url, thumbnail), "fit": info["fit"], "position": info["position"]},
        )
        expected = reference.screenshot()
    return float(de2000(mean_lab(actual), mean_lab(expected)))


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--url", required=True, help="Listing or product page with a visible swatch")
    parser.add_argument("--selector", default=DEFAULT_SELECTOR, help="CSS selector for the swatch img")
    parser.add_argument("--open-swatch-tray", help="CSS selector for the button that opens the swatch tray")
    parser.add_argument("--thumbnail", help="Reference thumbnail URL for a swatch without srcset")
    args = parser.parse_args()
    try:
        delta = measure(args.url, args.selector, args.thumbnail, args.open_swatch_tray)
    except (Error, ValueError) as exc:
        print(f"ERROR: {exc}")
        return 2
    passed = delta <= MAX_DELTA_E
    print(f"{'PASS' if passed else 'FAIL'}: ΔE2000={delta:.3f} (limit {MAX_DELTA_E:.1f})")
    return 0 if passed else 1


if __name__ == "__main__":
    raise SystemExit(main())
