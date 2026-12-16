from __future__ import annotations

import json
import re
from dataclasses import asdict, dataclass
from pathlib import Path
from typing import Any

from src.core.shopware_admin_client import AdminClient

FARBE_GROUP_ID = "461793d65d2654e98369be7582d06912"

_SHADE_CODE_RE = re.compile(r"(\d+)$")


@dataclass(frozen=True)
class ShopwareVariantInventory:
    id: str
    parent_id: str | None
    product_number: str
    product_name: str | None
    active: bool
    stock: int | None
    available_stock: int | None
    shade_code: str | None
    shade_name: str | None
    color_option_id: str | None
    color_option_media_id: str | None
    cover_media_id: str | None
    cover_url: str | None
    cover_file_name: str | None
    cover_file_size: int | None
    cover_width: int | None
    cover_height: int | None
    custom_fields: dict[str, Any]


def normalize_shade_code(value: str | int | None) -> str | None:
    if value is None:
        return None
    raw = str(value).strip()
    if not raw:
        return None
    match = _SHADE_CODE_RE.search(raw)
    if not match:
        return None
    normalized = match.group(1).lstrip("0")
    return normalized or "0"


def extract_shade_code_from_product_number(product_number: str) -> str | None:
    parts = product_number.strip().split("-")
    if not parts:
        return None
    return normalize_shade_code(parts[-1])


def _shade_code_from_custom_fields(custom_fields: dict[str, Any]) -> str | None:
    supplier_sku = str(custom_fields.get("plus_h_supplier_sku") or "").strip()
    if supplier_sku:
        code = normalize_shade_code(re.sub(r"[A-Za-z]+$", "", supplier_sku))
        if code:
            return code
    plus_h_farbe = str(custom_fields.get("plus_h_farbe") or "").strip()
    return normalize_shade_code(plus_h_farbe)


def _tool_identity_code_from_custom_fields(custom_fields: dict[str, Any]) -> str | None:
    if not (custom_fields.get("plus_h_artikelmass") or custom_fields.get("plus_h_laenge")):
        return None
    return _shade_code_from_custom_fields(custom_fields)


def _color_option(options: list[dict[str, Any]]) -> dict[str, Any] | None:
    configured = next((o for o in options if o.get("groupId") == FARBE_GROUP_ID), None)
    if configured:
        return configured
    if len(options) == 1:
        return options[0]
    return None


def _translated_name(row: dict[str, Any]) -> str | None:
    translated = row.get("translated") if isinstance(row.get("translated"), dict) else {}
    return translated.get("name") or row.get("name")


def inventory_from_shopware_product(row: dict[str, Any]) -> ShopwareVariantInventory:
    color = _color_option(row.get("options") or [])
    color_name = _translated_name(color or {}) if color else None
    cover = row.get("cover") or {}
    media = cover.get("media") if isinstance(cover, dict) else None
    meta = media.get("metaData") if isinstance(media, dict) else {}
    product_number = str(row.get("productNumber") or "")
    custom_fields = row.get("customFields") or {}
    product_number_code = extract_shade_code_from_product_number(product_number)
    shade_code = product_number_code
    tool_identity_code = _tool_identity_code_from_custom_fields(custom_fields)
    if product_number_code == "0" or (product_number_code == "1" and tool_identity_code):
        shade_code = tool_identity_code or _shade_code_from_custom_fields(custom_fields) or normalize_shade_code(color_name) or product_number_code
    return ShopwareVariantInventory(
        id=str(row.get("id") or ""),
        parent_id=row.get("parentId"),
        product_number=product_number,
        product_name=_translated_name(row),
        active=bool(row.get("active")),
        stock=row.get("stock"),
        available_stock=row.get("availableStock"),
        shade_code=shade_code,
        shade_name=color_name,
        color_option_id=color.get("id") if color else None,
        color_option_media_id=color.get("mediaId") if color else None,
        cover_media_id=cover.get("mediaId") if isinstance(cover, dict) else None,
        cover_url=media.get("url") if isinstance(media, dict) else None,
        cover_file_name=media.get("fileName") if isinstance(media, dict) else None,
        cover_file_size=media.get("fileSize") if isinstance(media, dict) else None,
        cover_width=meta.get("width") if isinstance(meta, dict) else None,
        cover_height=meta.get("height") if isinstance(meta, dict) else None,
        custom_fields=custom_fields,
    )


def export_family_inventory(
    client: AdminClient, parent_id: str, output_path: Path
) -> list[ShopwareVariantInventory]:
    rows: list[dict[str, Any]] = []
    page = 1
    while True:
        chunk = client.search(
            "product",
            {
                "filter": [{"type": "equals", "field": "parentId", "value": parent_id}],
                "associations": {"cover": {"associations": {"media": {}}}, "options": {}},
                "limit": 100,
                "page": page,
                "sort": [{"field": "productNumber", "order": "ASC"}],
            },
        )
        rows.extend(chunk)
        if len(chunk) < 100:
            break
        page += 1
    inventory = [inventory_from_shopware_product(row) for row in rows]
    output_path.parent.mkdir(parents=True, exist_ok=True)
    output_path.write_text(
        json.dumps([asdict(item) for item in inventory], indent=2, ensure_ascii=False),
        encoding="utf-8",
    )
    return inventory
