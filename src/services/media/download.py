from __future__ import annotations

from collections.abc import Callable
from dataclasses import dataclass
from pathlib import Path
from typing import Any
from urllib.parse import urlparse

import requests

from src.services.media.image_quality import normalize_packshot
from src.services.media.pipeline import InventoryMediaRecord


@dataclass(frozen=True)
class DownloadRecord:
    product_number: str
    shade_code: str
    shade_name: str | None
    source_path: Path
    normalized_path: Path
    image_url: str


def _extension_from_url(url: str) -> str:
    suffix = Path(urlparse(url).path).suffix.lower().lstrip(".")
    if suffix in {"jpg", "jpeg", "png", "webp"}:
        return "jpg" if suffix == "jpeg" else suffix
    return "jpg"


def _default_get(url: str, headers: dict[str, str], timeout: int) -> Any:
    return requests.get(url, headers=headers, timeout=timeout)


def materialize_downloads(
    records: list[InventoryMediaRecord],
    output_dir: Path,
    *,
    http_get: Callable[[str, dict[str, str], int], Any] = _default_get,
) -> list[DownloadRecord]:
    downloads: list[DownloadRecord] = []
    for record in records:
        if record.status != "accepted" or not record.image_url or not record.shade_code:
            continue
        extension = _extension_from_url(record.image_url)
        source_path = output_dir / "source" / record.product_number / f"original.{extension}"
        source_url_path = source_path.parent / "source-url.txt"
        normalized_path = output_dir / "normalized" / record.product_number / "packshot.jpg"
        previous_url = source_url_path.read_text().strip() if source_url_path.exists() else None
        if not source_path.exists() or previous_url != record.image_url:
            response = http_get(
                record.image_url,
                {"User-Agent": "Mozilla/5.0 (Hollywool media sourcing)"},
                30,
            )
            response.raise_for_status()
            source_path.parent.mkdir(parents=True, exist_ok=True)
            source_path.write_bytes(response.content)
            source_url_path.write_text(record.image_url)
        normalize_packshot(source_path, normalized_path)
        downloads.append(
            DownloadRecord(
                product_number=record.product_number,
                shade_code=record.shade_code,
                shade_name=record.shade_name,
                source_path=source_path,
                normalized_path=normalized_path,
                image_url=record.image_url,
            )
        )
    return downloads
