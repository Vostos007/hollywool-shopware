from pathlib import Path

from PIL import Image


IMAGES = Path(__file__).resolve().parents[2] / (
    "theme-project/HollywoolTheme/src/Resources/public/homepage-projects"
)


def test_homepage_project_images_fit_the_rendered_card_budget() -> None:
    files = sorted(IMAGES.glob("*.jpg"))

    assert len(files) == 5
    for file in files:
        with Image.open(file) as image:
            assert image.width <= 512
            assert image.height <= 768
        assert file.stat().st_size < 100_000
