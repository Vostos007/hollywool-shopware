from __future__ import annotations

import json
import re
import shutil
from dataclasses import asdict, dataclass
from pathlib import Path
from typing import Any
from urllib.parse import urlparse

import requests
from PIL import Image, ImageDraw, ImageFont

from src.services.media.shopware_inventory import ShopwareVariantInventory


@dataclass(frozen=True)
class VisualSnapshotItem:
    product_number: str
    shade_code: str
    shade_name: str | None
    image_url: str
    image_path: str
    file_name: str | None


def _safe_name(value: str) -> str:
    return value.replace("/", "_").replace(":", "_")


def _display_shade_name(shade_code: str, shade_name: str | None) -> str:
    if not shade_name:
        return ""
    return re.sub(rf"^(?:{re.escape(shade_code)}\s+)+", "", shade_name).strip()


def _copy_or_fetch(url: str, dest: Path) -> Path:
    dest.parent.mkdir(parents=True, exist_ok=True)
    parsed = urlparse(url)
    if parsed.scheme == "file":
        shutil.copyfile(parsed.path, dest)
        return dest
    response = requests.get(url, timeout=30)
    response.raise_for_status()
    dest.write_bytes(response.content)
    return dest


def snapshot_item_from_inventory(
    item: ShopwareVariantInventory,
    output_dir: Path,
    stage: str,
) -> VisualSnapshotItem:
    if not item.cover_url or not item.shade_code:
        raise ValueError(f"missing cover media for {item.product_number}")
    suffix = Path(urlparse(item.cover_url).path).suffix or ".jpg"
    image_path = output_dir / "visual-snapshots" / stage / "source" / f"{item.product_number}{suffix}"
    _copy_or_fetch(item.cover_url, image_path)
    return VisualSnapshotItem(
        product_number=item.product_number,
        shade_code=item.shade_code,
        shade_name=item.shade_name,
        image_url=item.cover_url,
        image_path=str(image_path),
        file_name=item.cover_file_name,
    )


def capture_visual_snapshot(
    inventory: list[ShopwareVariantInventory],
    output_dir: Path,
    stage: str,
    *,
    preserve_existing: bool = False,
) -> list[VisualSnapshotItem]:
    stage_dir = output_dir / "visual-snapshots" / stage
    manifest_path = stage_dir / "manifest.json"
    if preserve_existing and manifest_path.exists():
        return [
            VisualSnapshotItem(**item)
            for item in json.loads(manifest_path.read_text(encoding="utf-8"))
        ]
    items = [
        snapshot_item_from_inventory(item, output_dir, stage)
        for item in inventory
        if item.active and item.cover_url and item.shade_code
    ]
    stage_dir.mkdir(parents=True, exist_ok=True)
    (stage_dir / "manifest.json").write_text(
        json.dumps([asdict(item) for item in items], indent=2, ensure_ascii=False),
        encoding="utf-8",
    )
    build_visual_board(items, stage_dir / "variant-board.jpg", title=stage)
    return items


def _fonts() -> tuple[Any, Any]:
    try:
        return (
            ImageFont.truetype("/System/Library/Fonts/Supplemental/Arial.ttf", 18),
            ImageFont.truetype("/System/Library/Fonts/Supplemental/Arial.ttf", 13),
        )
    except OSError:
        font = ImageFont.load_default()
        return font, font


def _paste_thumb(sheet: Image.Image, path: str, box: tuple[int, int, int, int]) -> None:
    image = Image.open(path).convert("RGB")
    image.thumbnail((box[2] - box[0], box[3] - box[1]), Image.Resampling.LANCZOS)
    x = box[0] + ((box[2] - box[0]) - image.width) // 2
    y = box[1] + ((box[3] - box[1]) - image.height) // 2
    sheet.paste(image, (x, y))


def build_visual_board(
    items: list[VisualSnapshotItem],
    output_path: Path,
    *,
    title: str,
) -> Path:
    font, small = _fonts()
    ordered = sorted(items, key=lambda item: int(item.shade_code))
    cols = 4
    thumb = 180
    label_h = 54
    title_h = 44
    cell_w = 300
    cell_h = thumb + label_h
    rows = max((len(ordered) + cols - 1) // cols, 1)
    sheet = Image.new("RGB", (cols * cell_w, title_h + rows * cell_h), "white")
    draw = ImageDraw.Draw(sheet)
    draw.text((12, 10), title, fill="black", font=font)
    for idx, item in enumerate(ordered):
        x = (idx % cols) * cell_w + 20
        y = title_h + (idx // cols) * cell_h + 8
        _paste_thumb(sheet, item.image_path, (x, y, x + thumb, y + thumb))
        shade_name = _display_shade_name(item.shade_code, item.shade_name)
        draw.text((x, y + thumb + 6), f"{item.shade_code} {shade_name}", fill="black", font=small)
        draw.text((x, y + thumb + 24), item.product_number, fill="black", font=small)
    output_path.parent.mkdir(parents=True, exist_ok=True)
    sheet.save(output_path, quality=92)
    return output_path


def build_before_after_board(
    before_items: list[VisualSnapshotItem],
    after_items: list[VisualSnapshotItem],
    output_path: Path,
) -> Path:
    font, small = _fonts()
    before_by_number = {item.product_number: item for item in before_items}
    after_by_number = {item.product_number: item for item in after_items}
    product_numbers = sorted(set(before_by_number) | set(after_by_number))
    thumb = 180
    label_h = 70
    title_h = 44
    cell_w = 560
    cell_h = thumb + label_h
    cols = 2
    rows = max((len(product_numbers) + cols - 1) // cols, 1)
    sheet = Image.new("RGB", (cols * cell_w, title_h + rows * cell_h), "white")
    draw = ImageDraw.Draw(sheet)
    draw.text((12, 10), "before | after variant media comparison", fill="black", font=font)
    for idx, product_number in enumerate(product_numbers):
        before = before_by_number.get(product_number)
        after = after_by_number.get(product_number)
        x = (idx % cols) * cell_w + 12
        y = title_h + (idx // cols) * cell_h + 8
        if before:
            _paste_thumb(sheet, before.image_path, (x, y, x + thumb, y + thumb))
        if after:
            _paste_thumb(sheet, after.image_path, (x + thumb + 18, y, x + thumb * 2 + 18, y + thumb))
        label = after or before
        shade_name = _display_shade_name(label.shade_code, label.shade_name)
        draw.text((x, y + thumb + 6), f"{label.shade_code} {shade_name}", fill="black", font=small)
        draw.text((x, y + thumb + 24), product_number, fill="black", font=small)
        draw.text((x, y + thumb + 42), "left before | right after", fill="black", font=small)
    output_path.parent.mkdir(parents=True, exist_ok=True)
    sheet.save(output_path, quality=92)
    return output_path
