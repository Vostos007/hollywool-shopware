from pathlib import Path

from PIL import Image

from src.services.media.shopware_inventory import ShopwareVariantInventory
from src.services.media.visual_snapshot import (
    build_before_after_board,
    build_visual_board,
    capture_visual_snapshot,
    snapshot_item_from_inventory,
)


def _inventory(code: str, image_path: Path) -> ShopwareVariantInventory:
    return ShopwareVariantInventory(
        id=f"product-{code}",
        parent_id="parent",
        product_number=f"199-9802214-000{code}",
        product_name=f"Rowan Alpaca Classic – {code} Test",
        active=True,
        stock=1,
        available_stock=1,
        shade_code=code,
        shade_name=f"{code} Test",
        color_option_id=f"option-{code}",
        color_option_media_id=None,
        cover_media_id=f"media-{code}",
        cover_url=f"file://{image_path}",
        cover_file_name=f"199_9802214_000{code}_main",
        cover_file_size=image_path.stat().st_size,
        cover_width=80,
        cover_height=80,
        custom_fields={},
    )


def _image(path: Path, color: tuple[int, int, int]) -> Path:
    Image.new("RGB", (80, 80), color).save(path)
    return path


def test_snapshot_item_from_inventory_preserves_code_and_cover_url(tmp_path: Path) -> None:
    image_path = _image(tmp_path / "101.jpg", (220, 220, 220))

    item = snapshot_item_from_inventory(_inventory("101", image_path), tmp_path, "before")

    assert item.product_number == "199-9802214-000101"
    assert item.shade_code == "101"
    assert item.image_url == f"file://{image_path}"


def test_visual_boards_are_written_with_stable_dimensions(tmp_path: Path) -> None:
    before = snapshot_item_from_inventory(
        _inventory("101", _image(tmp_path / "before.jpg", (200, 200, 200))),
        tmp_path,
        "before",
    )
    after = snapshot_item_from_inventory(
        _inventory("101", _image(tmp_path / "after.jpg", (180, 180, 180))),
        tmp_path,
        "after",
    )

    before_board = build_visual_board([before], tmp_path / "before-board.jpg", title="before")
    comparison = build_before_after_board([before], [after], tmp_path / "comparison.jpg")

    assert before_board.exists()
    assert comparison.exists()
    assert Image.open(comparison).width >= 900


def test_snapshot_item_refreshes_existing_stage_file(tmp_path: Path) -> None:
    image_path = _image(tmp_path / "101.jpg", (200, 200, 200))
    snapshot_item_from_inventory(_inventory("101", image_path), tmp_path, "after")
    _image(image_path, (20, 20, 20))

    item = snapshot_item_from_inventory(_inventory("101", image_path), tmp_path, "after")

    assert Image.open(item.image_path).getpixel((0, 0)) == (20, 20, 20)


def test_capture_visual_snapshot_can_preserve_existing_before_board(tmp_path: Path) -> None:
    first = _image(tmp_path / "first.jpg", (200, 200, 200))
    second = _image(tmp_path / "second.jpg", (20, 20, 20))
    capture_visual_snapshot([_inventory("101", first)], tmp_path, "before")

    items = capture_visual_snapshot(
        [_inventory("101", second)],
        tmp_path,
        "before",
        preserve_existing=True,
    )

    assert items[0].image_url == f"file://{first}"
