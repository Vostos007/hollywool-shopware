from pathlib import Path

from PIL import Image

from src.services.media.contact_sheet import ContactSheetItem, build_contact_sheet


def test_build_contact_sheet_renders_one_tile_per_item(tmp_path: Path) -> None:
    image_path = tmp_path / "465.jpg"
    Image.new("RGB", (120, 120), (240, 240, 240)).save(image_path)
    output_path = tmp_path / "contact-sheet.jpg"

    build_contact_sheet(
        [
            ContactSheetItem(
                shade_code="465",
                shade_name="White",
                source_rank="official_current",
                status="accepted",
                image_path=image_path,
            )
        ],
        output_path,
        tile_size=120,
    )

    with Image.open(output_path) as sheet:
        assert sheet.width == 120
        assert sheet.height > 120
