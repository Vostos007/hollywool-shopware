from __future__ import annotations

import json
from dataclasses import asdict, dataclass, field
from pathlib import Path
from typing import Any

import numpy as np
import requests
from PIL import Image, ImageDraw, ImageFont

from src.services.media.download import DownloadRecord
from src.core.shopware_admin_client import AdminClient


@dataclass(frozen=True)
class PlusHMatch:
    file_name: str
    url: str
    delta_e76: float
    candidate_rgb: list[float]
    plus_h_rgb: list[float]
    local_path: str


@dataclass(frozen=True)
class PlusHParityResult:
    product_number: str
    shade_code: str
    shade_name: str | None
    status: str
    candidate_path: str
    best_match: PlusHMatch | None
    matches: list[PlusHMatch] = field(default_factory=list)


def classify_delta(delta_e76: float) -> str:
    return "PASS" if delta_e76 <= 18 else "REVIEW"


def _rgb_to_lab(rgb: np.ndarray) -> np.ndarray:
    values = rgb.astype(np.float64) / 255.0
    values = np.where(values > 0.04045, ((values + 0.055) / 1.055) ** 2.4, values / 12.92)
    xyz = values @ np.array(
        [
            [0.4124564, 0.3575761, 0.1804375],
            [0.2126729, 0.7151522, 0.0721750],
            [0.0193339, 0.1191920, 0.9503041],
        ]
    ).T
    xyz = xyz / np.array([0.95047, 1.0, 1.08883])
    eps = 216 / 24389
    kappa = 24389 / 27
    f = np.where(xyz > eps, np.cbrt(xyz), (kappa * xyz + 16) / 116)
    return np.stack(
        [
            116 * f[..., 1] - 16,
            500 * (f[..., 0] - f[..., 1]),
            200 * (f[..., 1] - f[..., 2]),
        ],
        axis=-1,
    )


def dominant_yarn_rgb(path: Path) -> np.ndarray:
    image = Image.open(path).convert("RGB")
    image.thumbnail((500, 500), Image.Resampling.LANCZOS)
    pixels = np.asarray(image).astype(np.uint8)
    mx = pixels.max(axis=2)
    mn = pixels.min(axis=2)
    spread = mx - mn
    sat = np.zeros(mx.shape, dtype=float)
    nonzero = mx > 0
    sat[nonzero] = (mx[nonzero] - mn[nonzero]) / mx[nonzero]
    not_background = ~((mn > 238) & (spread < 24))
    masks = [
        not_background & (sat > 0.20) & (mx > 70),
        not_background & (sat > 0.12) & (mx > 90),
        not_background & ~((mx < 95) & (sat < 0.18)) & ~((mx > 175) & (sat < 0.10)),
        not_background,
    ]
    selected = pixels[not_background]
    for mask in masks:
        candidate = pixels[mask]
        if len(candidate) > max(80, pixels.shape[0] * pixels.shape[1] * 0.015):
            selected = candidate
            break
    if len(selected) > 8000:
        selected = selected[np.linspace(0, len(selected) - 1, 8000).astype(int)]
    return np.median(selected, axis=0)


def _delta_e76(left: np.ndarray, right: np.ndarray) -> float:
    left_lab = _rgb_to_lab(left.reshape(1, 3))[0]
    right_lab = _rgb_to_lab(right.reshape(1, 3))[0]
    return float(np.linalg.norm(left_lab - right_lab))


def _fetch(url: str, path: Path) -> Path:
    if path.exists():
        return path
    response = requests.get(url, timeout=30)
    response.raise_for_status()
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_bytes(response.content)
    return path


def _plus_h_media(
    client: AdminClient,
    product_number: str,
    *,
    exclude_prefixes: tuple[str, ...] = (),
) -> list[dict[str, Any]]:
    stem = product_number.replace("-", "_")
    rows = client.search(
        "media",
        {
            "filter": [{"type": "contains", "field": "fileName", "value": stem}],
            "includes": {"media": ["id", "fileName", "url", "fileSize"]},
            "limit": 20,
        },
    )
    return [
        row
        for row in rows
        if str(row.get("fileName") or "").startswith(stem)
        and not any(
            str(row.get("fileName") or "").startswith(prefix)
            for prefix in exclude_prefixes
        )
    ]


def build_plus_h_parity(
    downloads: list[DownloadRecord],
    output_dir: Path,
    *,
    client: AdminClient,
    exclude_prefixes: tuple[str, ...] = (),
) -> list[PlusHParityResult]:
    compare_dir = output_dir / "plus-h-comparison"
    results: list[PlusHParityResult] = []
    for download in downloads:
        candidate_rgb = dominant_yarn_rgb(download.normalized_path)
        matches: list[PlusHMatch] = []
        for media in _plus_h_media(
            client,
            download.product_number,
            exclude_prefixes=exclude_prefixes,
        ):
            file_name = str(media["fileName"])
            url = str(media["url"])
            local = _fetch(
                url,
                compare_dir / f"{download.product_number}-plush-{file_name}.jpg",
            )
            plus_rgb = dominant_yarn_rgb(local)
            matches.append(
                PlusHMatch(
                    file_name=file_name,
                    url=url,
                    delta_e76=round(_delta_e76(candidate_rgb, plus_rgb), 2),
                    candidate_rgb=[round(float(value), 1) for value in candidate_rgb],
                    plus_h_rgb=[round(float(value), 1) for value in plus_rgb],
                    local_path=str(local),
                )
            )
        best = min(matches, key=lambda item: item.delta_e76) if matches else None
        status = "NO_PLUS_H_MEDIA" if best is None else classify_delta(best.delta_e76)
        results.append(
            PlusHParityResult(
                product_number=download.product_number,
                shade_code=download.shade_code,
                shade_name=download.shade_name,
                status=status,
                candidate_path=str(download.normalized_path),
                best_match=best,
                matches=matches,
            )
        )
    (output_dir / "plus-h-color-comparison.json").write_text(
        json.dumps([asdict(result) for result in results], indent=2, ensure_ascii=False),
        encoding="utf-8",
    )
    if results:
        build_plus_h_parity_sheet(results, output_dir / "plus-h-color-comparison-sheet.jpg")
    return results


def build_plus_h_parity_sheet(results: list[PlusHParityResult], output_path: Path) -> None:
    try:
        font = ImageFont.truetype("/System/Library/Fonts/Supplemental/Arial.ttf", 18)
        small = ImageFont.truetype("/System/Library/Fonts/Supplemental/Arial.ttf", 14)
    except OSError:
        font = ImageFont.load_default()
        small = font
    thumb = 180
    label_h = 78
    gap = 18
    cols = 2
    cell_w = thumb * 2 + gap + 20
    cell_h = thumb + label_h + 18
    rows = (len(results) + cols - 1) // cols
    sheet = Image.new("RGB", (cols * cell_w, rows * cell_h), "white")
    draw = ImageDraw.Draw(sheet)
    for idx, result in enumerate(results):
        x = (idx % cols) * cell_w + 10
        y = (idx // cols) * cell_h + 10
        candidate = Image.open(result.candidate_path).convert("RGB")
        candidate.thumbnail((thumb, thumb), Image.Resampling.LANCZOS)
        sheet.paste(candidate, (x + (thumb - candidate.width) // 2, y + (thumb - candidate.height) // 2))
        best = result.best_match
        if best:
            plus_h = Image.open(best.local_path).convert("RGB")
            plus_h.thumbnail((thumb, thumb), Image.Resampling.LANCZOS)
            sheet.paste(
                plus_h,
                (x + thumb + gap + (thumb - plus_h.width) // 2, y + (thumb - plus_h.height) // 2),
            )
        color = "#137a3a" if result.status == "PASS" else "#b42318"
        draw.text(
            (x, y + thumb + 6),
            f"{result.shade_code} {result.shade_name or ''} {result.status}",
            fill=color,
            font=font,
        )
        draw.text(
            (x, y + thumb + 30),
            f"candidate | PlusH: {(best.file_name if best else 'missing')}",
            fill="black",
            font=small,
        )
        draw.text(
            (x, y + thumb + 50),
            f"delta: {(best.delta_e76 if best else 'n/a')}",
            fill="black",
            font=small,
        )
    output_path.parent.mkdir(parents=True, exist_ok=True)
    sheet.save(output_path, quality=92)
