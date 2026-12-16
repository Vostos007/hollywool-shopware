from pathlib import Path

import pytest

from src.services.media.shopware_attach import (
    AttachCandidate,
    _find_existing_media,
    apply_parent_cover,
    build_attach_plan,
    prune_product_media_gallery,
)


def test_attach_plan_rejects_media_when_shade_code_differs_from_variant() -> None:
    with pytest.raises(ValueError, match="shade code mismatch"):
        build_attach_plan(
            [
                AttachCandidate(
                    product_id="product-465",
                    product_number="199-9802191-000465",
                    color_option_id="option-465",
                    media_path=Path("normalized/465.jpg"),
                    shade_code="464",
                    shade_name="Black",
                    source_url="https://example.test/464",
                    image_url="https://example.test/464.jpg",
                )
            ]
        )


def test_attach_plan_allows_exact_shade_code_match() -> None:
    plan = build_attach_plan(
        [
            AttachCandidate(
                product_id="product-465",
                product_number="199-9802191-000465",
                color_option_id="option-465",
                media_path=Path("normalized/465.jpg"),
                shade_code="00465",
                shade_name="White",
                source_url="https://example.test/465",
                image_url="https://example.test/465.jpg",
            )
        ]
    )

    assert plan[0].file_name == "rowan_summerlite_dk_199_9802191_000465_465_packshot"


def test_attach_plan_uses_shade_name_when_product_number_code_is_zero() -> None:
    plan = build_attach_plan(
        [
            AttachCandidate(
                product_id="product-7",
                product_number="205-5133426-000000",
                color_option_id="option-7",
                media_path=Path("normalized/7.jpg"),
                shade_code="7",
                shade_name="07",
                source_url="https://example.test/7",
                image_url="https://example.test/7.jpg",
                media_prefix="louisa_harding_enorme",
            )
        ]
    )

    assert plan[0].file_name == "louisa_harding_enorme_205_5133426_000000_7_packshot"


def test_attach_plan_uses_tool_identity_when_product_number_tail_is_one() -> None:
    plan = build_attach_plan(
        [
            AttachCandidate(
                product_id="product-36148",
                product_number="118-0036148-000001",
                color_option_id="option-36148",
                media_path=Path("normalized/36148.jpg"),
                shade_code="36148",
                shade_name="10,00 mm / 120 cm",
                source_url="https://example.test/36148",
                image_url="https://example.test/36148.jpg",
                media_prefix="knitpro_mindful_fixed_circular",
            )
        ]
    )

    assert plan[0].file_name == "knitpro_mindful_fixed_circular_118_0036148_000001_36148_packshot"


def test_attach_plan_rejects_zero_product_number_without_identity_evidence() -> None:
    with pytest.raises(ValueError, match="shade code mismatch"):
        build_attach_plan(
            [
                AttachCandidate(
                    product_id="product-7",
                    product_number="205-5133426-000000",
                    color_option_id="option-7",
                    media_path=Path("normalized/7.jpg"),
                    shade_code="",
                    shade_name="",
                    source_url="https://example.test/7",
                    image_url="https://example.test/7.jpg",
                )
            ]
        )


def test_attach_plan_uses_product_media_prefix() -> None:
    plan = build_attach_plan(
        [
            AttachCandidate(
                product_id="product-101",
                product_number="199-9802214-000101",
                color_option_id="option-101",
                media_path=Path("normalized/101.jpg"),
                shade_code="101",
                shade_name="Feather Grey Melange",
                source_url="https://example.test/101",
                image_url="https://example.test/101.jpg",
                media_prefix="rowan_alpaca_classic",
            )
        ]
    )

    assert plan[0].file_name == "rowan_alpaca_classic_199_9802214_000101_101_packshot"


def test_find_existing_media_reuses_stable_filename_when_size_changed() -> None:
    class Client:
        def search(self, entity: str, payload: dict[str, object]) -> list[dict[str, object]]:
            assert entity == "media"
            return [{"id": "media-existing", "fileName": "stable-packshot", "fileSize": 10}]

    assert _find_existing_media(Client(), "stable-packshot", 12) == "media-existing"


class _Response:
    def raise_for_status(self) -> None:
        return None


class _Client:
    def __init__(self) -> None:
        self.patches: list[tuple[str, dict[str, str]]] = []
        self.sync_payloads: list[dict[str, object]] = []

    def search(self, entity: str, payload: dict[str, object]) -> list[dict[str, object]]:
        if entity == "media":
            return [{"id": "media-493", "fileName": "x", "fileSize": 3}]
        raise AssertionError(entity)

    def post(self, url: str, json: object | None = None, **_: object) -> _Response:
        if url == "/api/_action/sync":
            self.sync_payloads.append({"json": json})
        return _Response()

    def patch(self, url: str, json: dict[str, str]) -> _Response:
        self.patches.append((url, json))
        return _Response()


def test_apply_parent_cover_uses_preferred_shade_when_available(tmp_path: Path) -> None:
    media_path = tmp_path / "packshot.jpg"
    media_path.write_bytes(b"jpg")
    plan = build_attach_plan(
        [
            AttachCandidate(
                product_id="product-487",
                parent_id="parent-summerlite",
                product_number="199-9802191-000487",
                color_option_id="option-487",
                media_path=media_path,
                shade_code="487",
                shade_name="Lavender Mist",
                source_url="https://example.test/487",
                image_url="https://example.test/487.jpg",
            ),
            AttachCandidate(
                product_id="product-493",
                parent_id="parent-summerlite",
                product_number="199-9802191-000493",
                color_option_id="option-493",
                media_path=media_path,
                shade_code="493",
                shade_name="Almond",
                source_url="https://example.test/493",
                image_url="https://example.test/493.jpg",
            ),
        ]
    )
    client = _Client()

    summary = apply_parent_cover(plan, preferred_shade_code="493", client=client)

    assert summary is not None
    assert summary["shade_code"] == "493"
    assert client.patches == [
        ("/api/product/parent-summerlite", {"coverId": summary["product_media_id"]})
    ]


class _GalleryClient:
    def __init__(self) -> None:
        self.deleted: list[str] = []

    def search(self, entity: str, payload: dict[str, object]) -> list[dict[str, object]]:
        assert entity == "product-media"
        product_id = str(payload["filter"][0]["value"])  # type: ignore[index]
        if product_id == "product-4":
            return [
                {"id": "keep-child", "productId": product_id, "mediaId": "new-media"},
                {"id": "old-child", "productId": product_id, "mediaId": "old-media"},
            ]
        if product_id == "parent":
            return [
                {"id": "keep-parent", "productId": product_id, "mediaId": "new-media"},
                {"id": "old-parent", "productId": product_id, "mediaId": "old-parent-media"},
            ]
        raise AssertionError(product_id)

    def delete(self, url: str) -> _Response:
        self.deleted.append(url)
        return _Response()


def test_prune_product_media_gallery_unlinks_old_rows_but_keeps_new_cover() -> None:
    client = _GalleryClient()

    summary = prune_product_media_gallery(
        {
            "attached": [
                {
                    "product_id": "product-4",
                    "product_media_id": "keep-child",
                    "media_id": "new-media",
                }
            ],
            "parent_cover": {
                "parent_id": "parent",
                "product_media_id": "keep-parent",
                "media_id": "new-media",
            },
        },
        client=client,
    )

    assert summary["unlinked_count"] == 2
    assert client.deleted == ["/api/product-media/old-child", "/api/product-media/old-parent"]
