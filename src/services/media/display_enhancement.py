from __future__ import annotations

from collections import deque
import json
from dataclasses import asdict, dataclass
from pathlib import Path

import numpy as np
from PIL import Image, ImageChops, ImageDraw, ImageFilter, ImageFont


@dataclass(frozen=True)
class DisplayEnhancementSummary:
    source_path: str
    output_path: str
    background_ratio: float
    treatment: str


@dataclass(frozen=True)
class LightPackshotDecision:
    product_number: str
    shade_code: str
    shade_name: str | None
    source_path: str
    decision: str
    background_ratio: float
    object_luma_median: float
    object_luma_p75: float
    object_chroma_median: float
    reason: str


def _edge_connected_near_white_mask(image: Image.Image, threshold: int = 252) -> Image.Image:
    rgb = image.convert("RGB")
    arr = np.asarray(rgb)
    height, width = arr.shape[:2]
    near_white = (
        (arr[:, :, 0] >= threshold)
        & (arr[:, :, 1] >= threshold)
        & (arr[:, :, 2] >= threshold)
    )
    seen = np.zeros((height, width), dtype=bool)
    queue: deque[tuple[int, int]] = deque()

    for x in range(width):
        if near_white[0, x]:
            queue.append((0, x))
            seen[0, x] = True
        if near_white[height - 1, x]:
            queue.append((height - 1, x))
            seen[height - 1, x] = True
    for y in range(height):
        if near_white[y, 0] and not seen[y, 0]:
            queue.append((y, 0))
            seen[y, 0] = True
        if near_white[y, width - 1] and not seen[y, width - 1]:
            queue.append((y, width - 1))
            seen[y, width - 1] = True

    while queue:
        y, x = queue.popleft()
        for next_y, next_x in ((y - 1, x), (y + 1, x), (y, x - 1), (y, x + 1)):
            if (
                0 <= next_y < height
                and 0 <= next_x < width
                and near_white[next_y, next_x]
                and not seen[next_y, next_x]
            ):
                seen[next_y, next_x] = True
                queue.append((next_y, next_x))

    return Image.fromarray((seen * 255).astype("uint8"), "L")


def enhance_light_packshot_display(
    source_path: Path,
    output_path: Path,
    *,
    background_rgb: tuple[int, int, int] = (246, 246, 242),
    threshold: int = 252,
) -> DisplayEnhancementSummary:
    image = Image.open(source_path).convert("RGB")
    background_mask = _edge_connected_near_white_mask(image, threshold=threshold)
    object_mask = ImageChops.invert(background_mask).filter(ImageFilter.GaussianBlur(1.2))
    background_ratio = float(np.asarray(background_mask).mean() / 255)

    base = Image.new("RGB", image.size, background_rgb).convert("RGBA")
    shadow = Image.new("RGBA", image.size, (0, 0, 0, 0))
    shadow_alpha = object_mask.filter(ImageFilter.GaussianBlur(18)).point(lambda value: int(value * 0.14))
    shadow.putalpha(shadow_alpha)
    shadow = ImageChops.offset(shadow, 9, 14)
    base.alpha_composite(shadow)

    enhanced = Image.composite(base.convert("RGB"), image, background_mask).convert("RGB")

    output_path.parent.mkdir(parents=True, exist_ok=True)
    enhanced.save(output_path, quality=92)
    return DisplayEnhancementSummary(
        source_path=str(source_path),
        output_path=str(output_path),
        background_ratio=round(background_ratio, 4),
        treatment="edge-connected-white-background-to-neutral-with-subtle-shadow",
    )


def analyze_light_packshot(
    source_path: Path,
    *,
    product_number: str,
    shade_code: str,
    shade_name: str | None = None,
    analysis_size: int = 360,
) -> LightPackshotDecision:
    image = Image.open(source_path).convert("RGB")
    image.thumbnail((analysis_size, analysis_size), Image.Resampling.LANCZOS)
    background_mask = _edge_connected_near_white_mask(image)
    bg = np.asarray(background_mask) > 0
    arr = np.asarray(image).astype(float)
    obj = ~bg
    if obj.sum() == 0:
        return LightPackshotDecision(
            product_number=product_number,
            shade_code=shade_code,
            shade_name=shade_name,
            source_path=str(source_path),
            decision="SKIP",
            background_ratio=round(float(bg.mean()), 4),
            object_luma_median=0.0,
            object_luma_p75=0.0,
            object_chroma_median=0.0,
            reason="no object pixels detected",
        )

    luma = 0.2126 * arr[:, :, 0] + 0.7152 * arr[:, :, 1] + 0.0722 * arr[:, :, 2]
    chroma = arr.max(axis=2) - arr.min(axis=2)
    background_ratio = float(bg.mean())
    luma_median = float(np.median(luma[obj]))
    luma_p75 = float(np.percentile(luma[obj], 75))
    chroma_median = float(np.median(chroma[obj]))

    if background_ratio >= 0.55 and luma_median >= 228 and chroma_median <= 16:
        decision = "AUTO"
        reason = "pale low-chroma object loses edge definition on white background"
    elif background_ratio >= 0.55 and luma_median >= 218 and luma_p75 >= 230:
        decision = "REVIEW"
        reason = "light object may benefit, but color/chroma needs human check"
    else:
        decision = "SKIP"
        reason = "object has enough luminance/chroma separation"

    return LightPackshotDecision(
        product_number=product_number,
        shade_code=shade_code,
        shade_name=shade_name,
        source_path=str(source_path),
        decision=decision,
        background_ratio=round(background_ratio, 4),
        object_luma_median=round(luma_median, 1),
        object_luma_p75=round(luma_p75, 1),
        object_chroma_median=round(chroma_median, 1),
        reason=reason,
    )


def write_light_packshot_decisions(
    decisions: list[LightPackshotDecision],
    output_path: Path,
) -> None:
    output_path.parent.mkdir(parents=True, exist_ok=True)
    output_path.write_text(
        json.dumps([asdict(decision) for decision in decisions], indent=2, ensure_ascii=False),
        encoding="utf-8",
    )


def _fonts() -> tuple[ImageFont.ImageFont, ImageFont.ImageFont]:
    try:
        return (
            ImageFont.truetype("/System/Library/Fonts/Supplemental/Arial.ttf", 18),
            ImageFont.truetype("/System/Library/Fonts/Supplemental/Arial.ttf", 13),
        )
    except OSError:
        font = ImageFont.load_default()
        return font, font


def build_display_enhancement_test_sheet(
    decisions: list[LightPackshotDecision],
    output_path: Path,
) -> None:
    font, small = _fonts()
    selected = [decision for decision in decisions if decision.decision in {"AUTO", "REVIEW"}]
    thumb = 180
    gap = 18
    label_h = 92
    cell_w = thumb * 2 + gap + 32
    cell_h = thumb + label_h + 20
    cols = 2
    rows = max((len(selected) + cols - 1) // cols, 1)
    sheet = Image.new("RGB", (cols * cell_w, rows * cell_h), "white")
    draw = ImageDraw.Draw(sheet)
    for idx, decision in enumerate(selected):
        x = (idx % cols) * cell_w + 12
        y = (idx // cols) * cell_h + 10
        source = Path(decision.source_path)
        proof = source.with_name("packshot-display-test.jpg")
        if not proof.exists():
            enhance_light_packshot_display(source, proof)
        original = Image.open(source).convert("RGB")
        original.thumbnail((thumb, thumb), Image.Resampling.LANCZOS)
        enhanced = Image.open(proof).convert("RGB")
        enhanced.thumbnail((thumb, thumb), Image.Resampling.LANCZOS)
        sheet.paste(original, (x + (thumb - original.width) // 2, y + (thumb - original.height) // 2))
        sheet.paste(
            enhanced,
            (x + thumb + gap + (thumb - enhanced.width) // 2, y + (thumb - enhanced.height) // 2),
        )
        color = "#137a3a" if decision.decision == "AUTO" else "#b7791f"
        label = f"{decision.shade_code} {decision.shade_name or ''} {decision.decision}"
        draw.text((x, y + thumb + 8), label, fill=color, font=font)
        draw.text(
            (x, y + thumb + 34),
            f"bg={decision.background_ratio} y50={decision.object_luma_median}",
            fill="black",
            font=small,
        )
        draw.text(
            (x, y + thumb + 54),
            "left original | right display test",
            fill="black",
            font=small,
        )
    output_path.parent.mkdir(parents=True, exist_ok=True)
    sheet.save(output_path, quality=92)
