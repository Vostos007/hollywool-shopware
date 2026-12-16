import io
import re
import struct
from pathlib import Path

import numpy as np
import pytest
from PIL import Image, ImageCms, JpegImagePlugin

from scripts.swatch_colour_gate import de2000, srgb_to_lab
from src.services.media.image_quality import analyze_image, ensure_srgb_upload, normalize_packshot

REPO_ROOT = Path(__file__).resolve().parents[2]


def test_analyze_image_computes_low_fill_ratio(tmp_path: Path) -> None:
    path = tmp_path / "low-fill.jpg"
    image = Image.new("RGB", (200, 200), "white")
    for x in range(90, 110):
        for y in range(90, 110):
            image.putpixel((x, y), (80, 40, 40))
    image.save(path)

    stats = analyze_image(path)

    assert stats.width == 200
    assert stats.height == 200
    assert stats.fill_ratio < 0.03


def test_normalize_packshot_crops_low_fill_image(tmp_path: Path) -> None:
    source = tmp_path / "source.jpg"
    dest = tmp_path / "normalized.jpg"
    image = Image.new("RGB", (200, 200), "white")
    for x in range(80, 120):
        for y in range(70, 130):
            image.putpixel((x, y), (120, 70, 70))
    image.save(source)

    normalize_packshot(source, dest, output_size=300, margin_ratio=0.15)
    stats = analyze_image(dest)

    assert stats.width == 200
    assert stats.height == 200
    assert stats.fill_ratio == pytest.approx(0.06, abs=0.01)


def test_normalize_packshot_flattens_transparent_background_to_white(tmp_path: Path) -> None:
    source = tmp_path / "source.png"
    dest = tmp_path / "normalized.jpg"
    image = Image.new("RGBA", (200, 160), (0, 0, 0, 0))
    for x in range(70, 130):
        for y in range(50, 110):
            image.putpixel((x, y), (120, 110, 105, 255))
    image.save(source)

    normalize_packshot(source, dest, output_size=300, margin_ratio=0.15)
    normalized = Image.open(dest)

    assert normalized.getpixel((0, 0)) == (255, 255, 255)
    assert normalized.size == (200, 200)
    assert normalized.getpixel((100, 100)) == pytest.approx((120, 110, 105), abs=2)


def _display_p3_profile(srgb: bytes) -> bytes:
    # Display P3 primaries adapted to the ICC D50 white point, with the sRGB TRC.
    profile = bytearray(srgb)
    count, = struct.unpack_from(">I", profile, 128)
    offsets = {tag: offset for tag, offset, _ in struct.iter_unpack(
        ">4sII", profile[132:132 + count * 12]
    )}
    for tag, xyz in zip((b"rXYZ", b"gXYZ", b"bXYZ"), (
        (0.51512, 0.24120, -0.00105),
        (0.29198, 0.69225, 0.04189),
        (0.15710, 0.06657, 0.78407),
    ), strict=True):
        struct.pack_into(">3i", profile, offsets[tag] + 8, *(round(c * 65536) for c in xyz))
    return bytes(profile)


def _cmyk_profile(srgb: bytes) -> bytes:
    # Synthetic CMYK input profile with a 2-point CLUT and identity curves.
    header = bytearray(srgb[:128])
    header[8:24] = b"\x02\x10\x00\x00scnrCMYKLab "
    header[84:100] = bytes(16)
    lut = struct.pack(">4s4x4B9iHH", b"mft2", 4, 3, 2, 0,
                      65536, 0, 0, 0, 65536, 0, 0, 0, 65536, 2, 2)
    lut += struct.pack(">2H", 0, 65535) * 4
    for i in range(16):
        c, m, y, k = ((i >> bit) & 1 for bit in (3, 2, 1, 0))
        lut += struct.pack(">3H", 55000 - 24000 * k, 33000 + 9000 * (m - c),
                           33000 + 9000 * (y - c))
    lut += struct.pack(">2H", 0, 65535) * 3
    table = struct.pack(">I4sII", 1, b"A2B0", 144, len(lut))
    struct.pack_into(">I", header, 0, 144 + len(lut))
    return bytes(header) + table + lut


@pytest.mark.parametrize(
    ("mode", "color", "profile_factory"),
    [
        ("RGB", (190, 100, 80), _display_p3_profile),
        ("CMYK", (165, 20, 60, 25), _cmyk_profile),
    ],
)
def test_normalization_and_upload_convert_embedded_profile(
    tmp_path, mode, color, profile_factory,
):
    source = tmp_path / "source.jpg"
    dest = tmp_path / "normalized.jpg"
    srgb = ImageCms.ImageCmsProfile(ImageCms.createProfile("sRGB"))
    Image.new(mode, (64, 64), color).save(source, icc_profile=profile_factory(srgb.tobytes()))

    with Image.open(source) as raw:
        expected = ImageCms.profileToProfile(
            raw, ImageCms.ImageCmsProfile(io.BytesIO(raw.info["icc_profile"])),
            srgb, outputMode="RGB", renderingIntent=ImageCms.Intent.RELATIVE_COLORIMETRIC,
        ).getpixel((32, 32))
        assert expected != raw.convert("RGB").getpixel((32, 32))

    normalize_packshot(source, dest)
    uploaded = ensure_srgb_upload(source.read_bytes())
    for data in (dest.read_bytes(), uploaded):
        with Image.open(io.BytesIO(data)) as converted:
            assert converted.size == (64, 64)
            assert converted.mode == "RGB"
            assert JpegImagePlugin.get_sampling(converted) == 0
            profile = ImageCms.ImageCmsProfile(io.BytesIO(converted.info["icc_profile"]))
            assert ImageCms.getProfileDescription(profile).strip() == "sRGB built-in"
            actual = converted.getpixel((32, 32))
            assert de2000(
                srgb_to_lab(np.array(expected) / 255), srgb_to_lab(np.array(actual) / 255)
            ) <= 1
        assert ensure_srgb_upload(data) == data


def test_untagged_rgb_is_srgb(tmp_path):
    source = tmp_path / "source.png"
    output = tmp_path / "normalized.jpg"
    Image.new("RGB", (80, 80), (155, 75, 110)).save(source)
    normalize_packshot(source, output)
    with Image.open(output) as image:
        assert image.getpixel((40, 40)) == pytest.approx((155, 75, 110), abs=2)
        assert image.info["icc_profile"]
    assert ensure_srgb_upload(source.read_bytes()) == source.read_bytes()


def test_untagged_cmyk_is_rejected(tmp_path):
    source = tmp_path / "source.jpg"
    output = tmp_path / "normalized.jpg"
    Image.new("CMYK", (32, 32)).save(source)
    with pytest.raises(ValueError, match="CMYK image is missing an ICC profile"):
        normalize_packshot(source, output)
    with pytest.raises(ValueError, match="CMYK image is missing an ICC profile"):
        ensure_srgb_upload(source.read_bytes())
    assert not output.exists()


def test_swatch_css_preserves_photo_colours():
    css = (REPO_ROOT /
           "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/scss/base.scss").read_text()
    rules = [
        body for selector, body in re.findall(r"([^{}]+)\{([^{}]*)\}", css)
        if any(name in selector for name in (
            "hw-product-card-swatch", "hw-colour-configurator", "hw-product-card-options__preview",
        ))
    ]
    assert rules
    assert all(not re.search(r"mix-blend-mode\s*:\s*multiply|#efe5d6", rule, re.I) for rule in rules)


def test_upload_preserves_jpeg_with_equivalent_srgb_profile():
    profile = bytearray(ImageCms.ImageCmsProfile(ImageCms.createProfile("sRGB")).tobytes())
    profile[80:84] = b"test"  # ICC profile creator signature does not affect colour.
    source = io.BytesIO()
    Image.new("RGB", (32, 32), (160, 100, 50)).save(source, "JPEG", icc_profile=bytes(profile))
    assert ensure_srgb_upload(source.getvalue()) == source.getvalue()


# Sharma, Wu and Dalal (2005), supplementary CIEDE2000 test data.
@pytest.mark.parametrize(
    ("lab1", "lab2", "expected"),
    [
        ((50, 2.6772, -79.7751), (50, 0, -82.7485), 2.0425),
        ((50, 0, 0), (50, -1, 2), 2.3669),
        ((50, 2.49, -0.001), (50, -2.49, 0.0009), 7.1792),
        ((50, 2.49, -0.001), (50, -2.49, 0.0011), 7.2195),
        ((50, 2.5, 0), (73, 25, -18), 27.1492),
    ],
)
def test_delta_e_2000_reference_pairs(lab1, lab2, expected):
    assert de2000(np.array(lab1), np.array(lab2)) == pytest.approx(expected, abs=1e-4)


def test_srgb_white_maps_to_lab_reference_white():
    assert srgb_to_lab(np.ones(3)) == pytest.approx((100, 0, 0), abs=1e-4)
