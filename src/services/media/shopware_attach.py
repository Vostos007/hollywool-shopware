from __future__ import annotations

import re
import hashlib
import mimetypes
import uuid
from dataclasses import dataclass
from pathlib import Path
from typing import Any

from src.services.media.shopware_inventory import (
    extract_shade_code_from_product_number,
    normalize_shade_code,
)
from src.core.shopware_admin_client import AdminClient

UUID_NS = uuid.UUID("6ba7b810-9dad-11d1-80b4-00c04fd430c8")


@dataclass(frozen=True)
class AttachCandidate:
    product_id: str
    product_number: str
    color_option_id: str
    media_path: Path
    shade_code: str
    shade_name: str | None
    source_url: str
    image_url: str
    parent_id: str | None = None
    media_prefix: str = "rowan_summerlite_dk"


@dataclass(frozen=True)
class AttachPlanItem:
    product_id: str
    product_number: str
    parent_id: str | None
    color_option_id: str
    media_path: Path
    shade_code: str
    file_name: str


def _safe_file_stem(value: str) -> str:
    return re.sub(r"[^a-zA-Z0-9]+", "_", value).strip("_").lower()


def _stable_uuid(seed: str) -> str:
    return uuid.uuid5(UUID_NS, seed).hex


def _sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def _variant_identity_code(candidate: AttachCandidate) -> str | None:
    product_code = extract_shade_code_from_product_number(candidate.product_number)
    if product_code in {"0", "1"}:
        return normalize_shade_code(candidate.shade_code) or normalize_shade_code(candidate.shade_name) or product_code
    return product_code


def build_attach_plan(candidates: list[AttachCandidate]) -> list[AttachPlanItem]:
    plan: list[AttachPlanItem] = []
    for candidate in candidates:
        product_code = _variant_identity_code(candidate)
        media_code = normalize_shade_code(candidate.shade_code)
        if not product_code or not media_code or product_code != media_code:
            raise ValueError(
                "shade code mismatch: "
                f"product={candidate.product_number} product_code={product_code} "
                f"media_code={media_code} image={candidate.image_url}"
            )
        file_name = (
            f"{_safe_file_stem(candidate.media_prefix)}_"
            f"{_safe_file_stem(candidate.product_number)}_{media_code}_packshot"
        )
        plan.append(
            AttachPlanItem(
                product_id=candidate.product_id,
                product_number=candidate.product_number,
                parent_id=candidate.parent_id,
                color_option_id=candidate.color_option_id,
                media_path=candidate.media_path,
                shade_code=media_code,
                file_name=file_name,
            )
        )
    return plan


def _get_product_media_folder(client: AdminClient) -> str:
    rows = client.search(
        "media-default-folder",
        {
            "filter": [{"type": "equals", "field": "entity", "value": "product"}],
            "associations": {"folder": {}},
            "limit": 1,
        },
    )
    if rows and rows[0].get("folder"):
        return str(rows[0]["folder"]["id"])
    raise RuntimeError("product media folder not found")


def _find_existing_media(client: AdminClient, file_name: str, file_size: int) -> str | None:
    rows = client.search(
        "media",
        {
            "filter": [{"type": "equals", "field": "fileName", "value": file_name}],
            "includes": {"media": ["id", "fileName", "fileSize"]},
            "limit": 20,
        },
    )
    fallback_id = None
    for row in rows:
        fallback_id = fallback_id or str(row["id"])
        if int(row.get("fileSize") or 0) == file_size:
            return str(row["id"])
    return fallback_id


def _upload_media(client: AdminClient, item: AttachPlanItem) -> str:
    file_size = item.media_path.stat().st_size
    existing = _find_existing_media(client, item.file_name, file_size)
    if existing:
        return existing

    media_id = _stable_uuid(f"media-source:{item.file_name}:{file_size}:{_sha256(item.media_path)}")
    folder_id = _get_product_media_folder(client)
    client.post(
        "/api/_action/sync",
        json=[
            {
                "action": "upsert",
                "entity": "media",
                "payload": [
                    {
                        "id": media_id,
                        "mediaFolderId": folder_id,
                        "translations": {
                            "en-GB": {
                                "title": item.file_name,
                                "alt": item.file_name.replace("_", " "),
                            }
                        },
                    }
                ],
            }
        ],
    ).raise_for_status()
    extension = item.media_path.suffix.lower().lstrip(".") or "jpg"
    mime = mimetypes.types_map.get(f".{extension}", "image/jpeg")
    client.post(
        f"/api/_action/media/{media_id}/upload",
        data=item.media_path.read_bytes(),
        headers={"Content-Type": mime},
        params={"extension": extension, "fileName": item.file_name},
    ).raise_for_status()
    return media_id


def _attach_child_media(client: AdminClient, item: AttachPlanItem, media_id: str) -> str:
    product_media_id = _stable_uuid(f"product-media:{item.product_id}:{media_id}")
    client.post(
        "/api/_action/sync",
        json=[
            {
                "action": "upsert",
                "entity": "product_media",
                "payload": [
                    {
                        "id": product_media_id,
                        "productId": item.product_id,
                        "mediaId": media_id,
                        "position": 0,
                    }
                ],
            }
        ],
    ).raise_for_status()
    client.patch(f"/api/product/{item.product_id}", json={"coverId": product_media_id}).raise_for_status()
    return product_media_id


def _attach_parent_cover(client: AdminClient, parent_id: str, item: AttachPlanItem, media_id: str) -> str:
    product_media_id = _stable_uuid(f"parent-product-media:{parent_id}:{media_id}")
    client.post(
        "/api/_action/sync",
        json=[
            {
                "action": "upsert",
                "entity": "product_media",
                "payload": [
                    {
                        "id": product_media_id,
                        "productId": parent_id,
                        "mediaId": media_id,
                        "position": 0,
                    }
                ],
            }
        ],
    ).raise_for_status()
    client.patch(f"/api/product/{parent_id}", json={"coverId": product_media_id}).raise_for_status()
    return product_media_id


def _fetch_configurator_setting_id(
    client: AdminClient,
    parent_id: str,
    option_id: str,
) -> str | None:
    rows = client.search(
        "product-configurator-setting",
        {
            "filter": [
                {"type": "equals", "field": "productId", "value": parent_id},
                {"type": "equals", "field": "optionId", "value": option_id},
            ],
            "includes": {"product_configurator_setting": ["id", "productId", "optionId"]},
            "limit": 1,
        },
    )
    return str(rows[0]["id"]) if rows else None


def apply_attach_plan(plan: list[AttachPlanItem], client: AdminClient) -> dict[str, Any]:
    attached: list[dict[str, str]] = []
    for item in plan:
        media_id = _upload_media(client, item)
        product_media_id = _attach_child_media(client, item, media_id)
        client.patch(f"/api/property-group-option/{item.color_option_id}", json={"mediaId": media_id}).raise_for_status()
        setting_id = None
        if item.parent_id:
            setting_id = _fetch_configurator_setting_id(client, item.parent_id, item.color_option_id)
            if setting_id:
                client.patch(
                    f"/api/product-configurator-setting/{setting_id}",
                    json={"mediaId": media_id},
                ).raise_for_status()
        attached.append(
            {
                "product_id": item.product_id,
                "product_number": item.product_number,
                "media_id": media_id,
                "product_media_id": product_media_id,
                "setting_id": setting_id or "",
                "file_name": item.file_name,
            }
        )
    return {"attached_count": len(attached), "attached": attached}


def _product_media_rows(client: AdminClient, product_id: str) -> list[dict[str, Any]]:
    return client.search(
        "product-media",
        {
            "filter": [{"type": "equals", "field": "productId", "value": product_id}],
            "includes": {"product_media": ["id", "productId", "mediaId", "position"]},
            "limit": 100,
        },
    )


def prune_product_media_gallery(
    attach_summary: dict[str, Any],
    *,
    client: AdminClient,
) -> dict[str, Any]:
    products: list[dict[str, Any]] = []
    unlinked_count = 0

    rows_to_keep: dict[str, set[str]] = {}
    for row in attach_summary.get("attached") or []:
        product_id = str(row.get("product_id") or "")
        product_media_id = str(row.get("product_media_id") or "")
        if product_id and product_media_id:
            rows_to_keep.setdefault(product_id, set()).add(product_media_id)

    parent_cover = attach_summary.get("parent_cover") or {}
    parent_id = str(parent_cover.get("parent_id") or "")
    parent_product_media_id = str(parent_cover.get("product_media_id") or "")
    if parent_id and parent_product_media_id:
        rows_to_keep.setdefault(parent_id, set()).add(parent_product_media_id)

    for product_id, keep_ids in rows_to_keep.items():
        before_rows = _product_media_rows(client, product_id)
        removed: list[dict[str, str]] = []
        for row in before_rows:
            row_id = str(row.get("id") or "")
            if not row_id or row_id in keep_ids:
                continue
            removed.append(
                {
                    "product_media_id": row_id,
                    "media_id": str(row.get("mediaId") or ""),
                }
            )
            client.delete(f"/api/product-media/{row_id}").raise_for_status()
        unlinked_count += len(removed)
        products.append(
            {
                "product_id": product_id,
                "kept_product_media_ids": sorted(keep_ids),
                "unlinked": removed,
            }
        )

    return {"unlinked_count": unlinked_count, "products": products}


def apply_parent_cover(
    plan: list[AttachPlanItem],
    *,
    preferred_shade_code: str | None = None,
    client: AdminClient,
) -> dict[str, str] | None:
    parent_items = [item for item in plan if item.parent_id]
    if not parent_items:
        return None
    preferred_code = normalize_shade_code(preferred_shade_code)
    selected = None
    if preferred_code:
        selected = next((item for item in parent_items if item.shade_code == preferred_code), None)
    selected = selected or sorted(parent_items, key=lambda item: item.shade_code)[0]
    media_id = _upload_media(client, selected)
    product_media_id = _attach_parent_cover(client, selected.parent_id or "", selected, media_id)
    return {
        "parent_id": selected.parent_id or "",
        "product_number": selected.product_number,
        "shade_code": selected.shade_code,
        "media_id": media_id,
        "product_media_id": product_media_id,
    }
