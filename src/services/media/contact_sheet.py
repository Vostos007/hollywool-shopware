from __future__ import annotations

from dataclasses import dataclass
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont


@dataclass(frozen=True)
class ContactSheetItem:
    shade_code: str
    shade_name: str | None
    source_rank: str
    status: str
    image_path: Path


def _font(size: int) -> ImageFont.ImageFont:
    try:
        return ImageFont.truetype("/System/Library/Fonts/Helvetica.ttc", size)
    except Exception:
        return ImageFont.load_default()


def build_contact_sheet(
    items: list[ContactSheetItem],
    output_path: Path,
    *,
    tile_size: int = 180,
    columns: int = 8,
) -> None:
    ordered = sorted(items, key=lambda item: int(item.shade_code))
    label_height = 58
    effective_columns = max(min(columns, len(ordered) or 1), 1)
    rows = max((len(ordered) + effective_columns - 1) // effective_columns, 1)
    sheet = Image.new(
        "RGB",
        (effective_columns * tile_size, rows * (tile_size + label_height)),
        "white",
    )
    draw = ImageDraw.Draw(sheet)
    font = _font(12)

    for index, item in enumerate(ordered):
        row = index // effective_columns
        col = index % effective_columns
        x = col * tile_size
        y = row * (tile_size + label_height)
        with Image.open(item.image_path) as raw:
            image = raw.convert("RGB")
            image.thumbnail((tile_size, tile_size), Image.Resampling.LANCZOS)
        image_x = x + (tile_size - image.width) // 2
        image_y = y + (tile_size - image.height) // 2
        sheet.paste(image, (image_x, image_y))
        label = [
            f"{item.shade_code} {item.shade_name or ''}".strip(),
            item.source_rank,
            item.status,
        ]
        draw.text((x + 6, y + tile_size + 4), "\n".join(label), fill=(30, 30, 30), font=font)

    output_path.parent.mkdir(parents=True, exist_ok=True)
    sheet.save(output_path, quality=90)
