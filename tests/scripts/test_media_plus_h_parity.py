from pathlib import Path

from PIL import Image

from src.services.media.plus_h_parity import (
    _plus_h_media,
    classify_delta,
    dominant_yarn_rgb,
)


def _image(path: Path, color: tuple[int, int, int]) -> Path:
    image = Image.new("RGB", (80, 80), "white")
    for x in range(20, 60):
        for y in range(10, 70):
            image.putpixel((x, y), color)
    image.save(path)
    return path


def test_classify_delta_keeps_high_difference_in_review() -> None:
    assert classify_delta(7.0) == "PASS"
    assert classify_delta(28.0) == "REVIEW"


def test_dominant_yarn_rgb_ignores_white_background(tmp_path: Path) -> None:
    path = _image(tmp_path / "orange.jpg", (230, 105, 40))

    rgb = dominant_yarn_rgb(path)

    assert rgb[0] > 190
    assert rgb[1] < 140
    assert rgb[2] < 80


def test_plus_h_media_excludes_current_sourcing_prefix() -> None:
    class Client:
        def search(self, entity: str, payload: dict) -> list[dict]:
            assert entity == "media"
            return [
                {"fileName": "199_9802245_000004_main", "url": "https://old.example/4.jpg"},
                {
                    "fileName": "rowan_fine_tweed_haze_199_9802245_000004_4_packshot",
                    "url": "https://new.example/4.jpg",
                },
            ]

    rows = _plus_h_media(
        Client(),
        "199-9802245-000004",
        exclude_prefixes=("rowan_fine_tweed_haze",),
    )

    assert [row["fileName"] for row in rows] == ["199_9802245_000004_main"]
