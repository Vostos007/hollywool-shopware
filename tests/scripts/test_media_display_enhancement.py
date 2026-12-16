from pathlib import Path

from PIL import Image

from src.services.media.display_enhancement import (
    analyze_light_packshot,
    enhance_light_packshot_display,
)


def test_enhance_light_packshot_changes_edge_background_but_keeps_inner_object(
    tmp_path: Path,
) -> None:
    source = tmp_path / "source.jpg"
    image = Image.new("RGB", (80, 80), "white")
    for x in range(25, 55):
        for y in range(20, 60):
            image.putpixel((x, y), (248, 245, 236))
    image.save(source)

    output = tmp_path / "display.jpg"
    summary = enhance_light_packshot_display(source, output)
    enhanced = Image.open(output).convert("RGB")

    assert summary.background_ratio > 0.5
    assert enhanced.getpixel((0, 0)) != (255, 255, 255)
    center = enhanced.getpixel((40, 40))
    assert abs(center[0] - 248) <= 3
    assert abs(center[1] - 245) <= 3
    assert abs(center[2] - 236) <= 3


def test_analyze_light_packshot_marks_low_chroma_pale_product_auto(tmp_path: Path) -> None:
    source = tmp_path / "pale.jpg"
    image = Image.new("RGB", (140, 140), "white")
    for x in range(40, 100):
        for y in range(30, 110):
            image.putpixel((x, y), (244, 242, 235))
    image.save(source)

    decision = analyze_light_packshot(
        source,
        product_number="199-9802179-000436",
        shade_code="436",
        shade_name="Ecru",
    )

    assert decision.decision == "AUTO"


def test_analyze_light_packshot_skips_colored_product(tmp_path: Path) -> None:
    source = tmp_path / "blue.jpg"
    image = Image.new("RGB", (140, 140), "white")
    for x in range(40, 100):
        for y in range(30, 110):
            image.putpixel((x, y), (70, 130, 190))
    image.save(source)

    decision = analyze_light_packshot(
        source,
        product_number="199-9802179-000428",
        shade_code="428",
        shade_name="High Tide",
    )

    assert decision.decision == "SKIP"
