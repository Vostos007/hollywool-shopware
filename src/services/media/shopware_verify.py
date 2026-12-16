from __future__ import annotations

import json
import re
from dataclasses import asdict, dataclass
from pathlib import Path
from typing import Any

import requests

from src.services.media.shopware_inventory import (
    ShopwareVariantInventory,
    normalize_shade_code,
)
from src.core.shopware_admin_client import AdminClient


@dataclass(frozen=True)
class VariantMediaVerification:
    product_number: str
    shade_code: str
    expected_media_id: str
    cover_media_id: str | None
    color_option_media_id: str | None
    setting_id: str
    setting_media_id: str | None
    cover_file_name: str | None
    cover_url_status: int | None
    status: str
    errors: list[str]


def _safe_file_stem(value: str) -> str:
    return re.sub(r"[^a-zA-Z0-9]+", "_", value).strip("_").lower()


def _url_status(url: str | None) -> int | None:
    if not url:
        return None
    response = requests.get(url, stream=True, timeout=30)
    response.close()
    return response.status_code


def _setting_media_id(client: AdminClient, setting_id: str) -> str | None:
    if not setting_id:
        return None
    rows = client.search(
        "product-configurator-setting",
        {
            "filter": [{"type": "equals", "field": "id", "value": setting_id}],
            "includes": {"product_configurator_setting": ["id", "mediaId"]},
            "limit": 1,
        },
    )
    return str(rows[0].get("mediaId") or "") if rows else None


def _parent_cover_media_id(client: AdminClient, parent_id: str) -> str | None:
    rows = client.search(
        "product",
        {
            "filter": [{"type": "equals", "field": "id", "value": parent_id}],
            "associations": {"cover": {}},
            "includes": {"product": ["id", "cover"]},
            "limit": 1,
        },
    )
    if not rows:
        return None
    cover = rows[0].get("cover") or {}
    return str(cover.get("mediaId") or "") if isinstance(cover, dict) else None


def verify_media_application(
    inventory: list[ShopwareVariantInventory],
    attach_summary: dict[str, Any],
    output_path: Path,
    *,
    media_prefix: str,
    require_parent_cover: bool = True,
    client: AdminClient,
) -> dict[str, Any]:
    inventory_by_number = {item.product_number: item for item in inventory}
    attached = attach_summary.get("attached") or []
    variants: list[VariantMediaVerification] = []

    for row in attached:
        product_number = str(row.get("product_number") or "")
        expected_media_id = str(row.get("media_id") or "")
        setting_id = str(row.get("setting_id") or "")
        item = inventory_by_number.get(product_number)
        errors: list[str] = []
        shade_code = normalize_shade_code(item.shade_code if item else None) or normalize_shade_code(product_number)
        setting_media_id = _setting_media_id(client, setting_id) if setting_id else None
        cover_url_status = _url_status(item.cover_url if item else None)

        if not item:
            errors.append("missing inventory row")
        else:
            if item.cover_media_id != expected_media_id:
                errors.append("child cover media mismatch")
            if item.color_option_media_id != expected_media_id:
                errors.append("color option media mismatch")
            if setting_media_id != expected_media_id:
                errors.append("configurator setting media mismatch")
            if cover_url_status != 200:
                errors.append("cover URL is not 200")
            expected_file_name = str(row.get("file_name") or "")
            if expected_file_name:
                if item.cover_file_name != expected_file_name:
                    errors.append("cover filename mismatch")
            else:
                expected_stem = f"{_safe_file_stem(media_prefix)}_{_safe_file_stem(product_number)}"
                if not item.cover_file_name or not item.cover_file_name.startswith(expected_stem):
                    errors.append("cover filename prefix/product mismatch")
            if shade_code and f"_{shade_code}_packshot" not in (item.cover_file_name or ""):
                errors.append("cover filename shade mismatch")

        variants.append(
            VariantMediaVerification(
                product_number=product_number,
                shade_code=shade_code or "",
                expected_media_id=expected_media_id,
                cover_media_id=item.cover_media_id if item else None,
                color_option_media_id=item.color_option_media_id if item else None,
                setting_id=setting_id,
                setting_media_id=setting_media_id,
                cover_file_name=item.cover_file_name if item else None,
                cover_url_status=cover_url_status,
                status="PASS" if not errors else "FAIL",
                errors=errors,
            )
        )

    parent_cover = attach_summary.get("parent_cover") or {}
    parent_expected_media_id = str(parent_cover.get("media_id") or "")
    parent_id = str(parent_cover.get("parent_id") or "")
    parent_actual_media_id = _parent_cover_media_id(client, parent_id) if parent_id else None
    if not require_parent_cover and not parent_expected_media_id:
        parent_status = "SKIPPED"
    else:
        parent_status = "PASS" if parent_expected_media_id and parent_actual_media_id == parent_expected_media_id else "FAIL"

    summary = {
        "status": "PASS"
        if parent_status in {"PASS", "SKIPPED"} and all(item.status == "PASS" for item in variants)
        else "FAIL",
        "variant_pass_count": sum(1 for item in variants if item.status == "PASS"),
        "variant_fail_count": sum(1 for item in variants if item.status != "PASS"),
        "parent_cover": {
            "status": parent_status,
            "parent_id": parent_id,
            "expected_media_id": parent_expected_media_id,
            "actual_media_id": parent_actual_media_id,
        },
        "variants": [asdict(item) for item in variants],
    }
    output_path.parent.mkdir(parents=True, exist_ok=True)
    output_path.write_text(json.dumps(summary, indent=2, ensure_ascii=False), encoding="utf-8")
    return summary
