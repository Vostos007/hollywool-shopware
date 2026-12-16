from __future__ import annotations

import hashlib
import io
from dataclasses import dataclass
from itertools import product
from pathlib import Path

from PIL import Image, ImageChops, ImageCms


_SRGB = ImageCms.ImageCmsProfile(ImageCms.createProfile("sRGB"))
_SRGB_ICC = _SRGB.tobytes()
_JPEG_OPTIONS = {"quality": 92, "subsampling": 0}


@dataclass(frozen=True)
class ImageStats:
    width: int
    height: int
    file_size: int
    md5: str
    sha256: str
    fill_ratio: float


def _hashes(path: Path) -> tuple[str, str]:
    data = path.read_bytes()
    return hashlib.md5(data).hexdigest(), hashlib.sha256(data).hexdigest()


def _to_srgb(image: Image.Image) -> Image.Image:
    icc = image.info.get("icc_profile")
    if image.mode == "CMYK" and not icc:
        raise ValueError("CMYK image is missing an ICC profile")

    alpha = None
    if image.mode in {"RGBA", "LA", "PA"} or "transparency" in image.info:
        alpha = image.convert("RGBA").getchannel("A")
    if image.mode == "LA":
        image = image.getchannel("L")
    elif image.mode not in {"RGB", "CMYK", "L", "LAB"}:
        image = image.convert("RGB")

    if icc:
        source_profile = ImageCms.ImageCmsProfile(io.BytesIO(icc))
        image = ImageCms.profileToProfile(
            image, source_profile, _SRGB, outputMode="RGB",
            renderingIntent=ImageCms.Intent.RELATIVE_COLORIMETRIC,
        )
    else:
        image = image.convert("RGB")
    if alpha is not None:
        image.putalpha(alpha)
        image.info.pop("transparency", None)
    return image


def ensure_srgb_upload(data: bytes) -> bytes:
    """Convert embedded profiles before upload while retaining format and geometry."""
    with Image.open(io.BytesIO(data)) as raw:
        icc = raw.info.get("icc_profile")
        if raw.mode != "CMYK" and not icc:
            return data
        if raw.mode in {"RGB", "RGBA", "P"} and icc:
            # Check colourimetry, since the profile name and bytes vary by vendor.
            levels = (*range(0, 256, 16), 255)
            probe = Image.new("RGB", (len(levels) ** 3, 1))
            probe.putdata(list(product(levels, repeat=3)))
            probe.info["icc_profile"] = icc
            difference = ImageChops.difference(probe, _to_srgb(probe))
            if all(high <= 1 for _, high in difference.getextrema()):
                return data
        image = _to_srgb(raw)
        output = io.BytesIO()
        options = _JPEG_OPTIONS if raw.format == "JPEG" else {}
        image.save(
            output, format=raw.format, icc_profile=_SRGB_ICC,
            exif=raw.info.get("exif", b""), **options,
        )
        return output.getvalue()


def _flatten_transparency(image: Image.Image) -> Image.Image:
    if image.mode in {"RGBA", "LA", "PA"} or "transparency" in image.info:
        rgba = image.convert("RGBA")
        canvas = Image.new("RGBA", rgba.size, "white")
        canvas.alpha_composite(rgba)
        return canvas.convert("RGB")
    return image.convert("RGB")


def _content_bbox(image: Image.Image) -> tuple[int, int, int, int] | None:
    rgb = _flatten_transparency(image)
    pixels = rgb.load()
    width, height = rgb.size
    xs: list[int] = []
    ys: list[int] = []
    step = max(min(width, height) // 300, 1)
    for y in range(0, height, step):
        for x in range(0, width, step):
            r, g, b = pixels[x, y]
            if not (r > 242 and g > 242 and b > 242):
                xs.append(x)
                ys.append(y)
    if not xs:
        return None
    return min(xs), min(ys), min(max(xs) + step, width), min(max(ys) + step, height)


def analyze_image(path: Path) -> ImageStats:
    with Image.open(path) as image:
        width, height = image.size
        bbox = _content_bbox(image)
    if bbox:
        box_width = bbox[2] - bbox[0]
        box_height = bbox[3] - bbox[1]
        fill_ratio = (box_width * box_height) / max(width * height, 1)
    else:
        fill_ratio = 0.0
    md5, sha256 = _hashes(path)
    return ImageStats(
        width=width,
        height=height,
        file_size=path.stat().st_size,
        md5=md5,
        sha256=sha256,
        fill_ratio=round(fill_ratio, 4),
    )


def normalize_packshot(
    source: Path,
    dest: Path,
    *,
    output_size: int = 1320,
    margin_ratio: float = 0.12,
) -> None:
    with Image.open(source) as raw:
        image = _flatten_transparency(_to_srgb(raw))
        output_size = min(output_size, max(image.size))
        bbox = _content_bbox(image) or (0, 0, image.width, image.height)
        left, top, right, bottom = bbox
        box_width = right - left
        box_height = bottom - top
        margin = int(max(box_width, box_height) * margin_ratio)
        left = max(left - margin, 0)
        top = max(top - margin, 0)
        right = min(right + margin, image.width)
        bottom = min(bottom + margin, image.height)
        cropped = image.crop((left, top, right, bottom))
        scale = min(1.0, output_size / cropped.width, output_size / cropped.height)
        resized = cropped.resize(
            (max(int(cropped.width * scale), 1), max(int(cropped.height * scale), 1)),
            Image.Resampling.LANCZOS,
        )
        canvas = Image.new("RGB", (output_size, output_size), "white")
        x = (output_size - resized.width) // 2
        y = (output_size - resized.height) // 2
        canvas.paste(resized, (x, y))
        dest.parent.mkdir(parents=True, exist_ok=True)
        canvas.save(dest, icc_profile=_SRGB_ICC, **_JPEG_OPTIONS)
