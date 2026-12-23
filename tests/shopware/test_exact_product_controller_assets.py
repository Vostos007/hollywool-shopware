import json
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
CONTROLLER = ROOT / (
    "shopware/custom/plugins/HollywoolPerf/src/Storefront/Controller/ExactProductController.php"
)
SERVICES = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/services.xml"


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('frontend.hollywool.exact_product', True, id='source-in-000'),
        pytest.param("new EqualsFilter('productNumber', $productNumber)", True, id='source-in-001'),
        pytest.param("new EqualsFilter('active', true)", True, id='source-in-002'),
        pytest.param('ProductVisibilityDefinition::VISIBILITY_LINK', True, id='source-in-003'),
        pytest.param("new EqualsFilter('visibilities.salesChannelId', $salesChannelId)", True, id='source-in-004'),
        pytest.param("new EqualsFilter('parentId', null)", True, id='source-in-005'),
        pytest.param("new EqualsFilter('parent.active', true)", True, id='source-in-006'),
        pytest.param("new EqualsFilter('parent.visibilities.salesChannelId', $salesChannelId)", True, id='source-in-007'),
        pytest.param("new EqualsFilter('releaseDate', null)", True, id='source-in-008'),
        pytest.param('RangeFilter::LTE => (new \\DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT)', True, id='source-in-009'),
        pytest.param("new EqualsFilter('parent.releaseDate', null)", True, id='source-in-010'),
        pytest.param("new RangeFilter('parent.releaseDate'", True, id='source-in-011'),
        pytest.param("EqualsFilter('stock'", False, id='source-notin-012'),
        pytest.param("EqualsFilter('available'", False, id='source-notin-013'),
    ],
)
def test_exact_product_route_keeps_public_visibility_without_stock_filter(needle, expected) -> None:
    source = CONTROLLER.read_text(encoding="utf-8")

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('$translated = $product->getTranslated()', True, id='source-in-000'),
        pytest.param("'name' => trim((string) ($translated['name']", True, id='source-in-001'),
        pytest.param("generateUrl('frontend.detail.page', ['productId' => $product->getId()])", True, id='source-in-002'),
        pytest.param("'productNumber' => $product->getProductNumber()", True, id='source-in-003'),
        pytest.param("'stock' =>", False, id='source-notin-004'),
        pytest.param("'available' =>", False, id='source-notin-005'),
        pytest.param("'orderable' =>", False, id='source-notin-006'),
        pytest.param('Response::HTTP_NOT_FOUND', False, id='source-notin-007'),
        pytest.param('return $this->response(null);', True, id='source-in-008'),
        pytest.param('setPrivate()', True, id='source-in-009'),
        pytest.param('setMaxAge(0)', True, id='source-in-010'),
    ],
)
def test_exact_product_route_returns_native_variant_detail_url(needle, expected) -> None:
    source = CONTROLLER.read_text(encoding="utf-8")

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('source', 'private function productNumber(Request $request): ?string', True, id='source-in-000'),
        pytest.param('source', '$query = $request->query->all()', True, id='source-in-001'),
        pytest.param('source', 'if (!\\is_string($productNumber))', True, id='source-in-002'),
        pytest.param('source', '$productNumber = trim($productNumber)', True, id='source-in-003'),
        pytest.param('source', '[A-Za-z0-9._-]{10,63}', True, id='source-in-004'),
        pytest.param('source', "preg_match('/[0-9._-]/', $productNumber)", True, id='source-in-005'),
        pytest.param('source', 'Response::HTTP_BAD_REQUEST', True, id='source-in-006'),
        pytest.param('services', 'Hollywool\\Perf\\Storefront\\Controller\\ExactProductController', True, id='services-in-007'),
    ],
)
def test_exact_product_route_rejects_non_sku_queries_and_is_registered(haystack, needle, expected) -> None:
    source = CONTROLLER.read_text(encoding="utf-8")
    services = SERVICES.read_text(encoding="utf-8")

    _texts = {'services': services, 'source': source}
    assert (needle in _texts[haystack]) is expected


VARIANT_THUMBNAIL = "https://hollywool.eu/thumbnail/variant_160x160.jpg?ts=123"
PARENT_THUMBNAIL = "/thumbnail/parent_160x160.jpg"
VARIANT_ORIGINAL = "/media/variant.jpg"


@pytest.mark.parametrize(
    ("variant", "parent", "expected"),
    [
        pytest.param(
            {"url": VARIANT_ORIGINAL, "thumbnails": [
                (800, 800, "/thumbnail/variant_800x800.jpg"),
                (280, 280, "/thumbnail/variant_280x280.jpg"),
                (160, 100, "/thumbnail/variant_160x100.jpg"),
                (160, 160, VARIANT_THUMBNAIL),
                (400, 60, "/thumbnail/variant_400x60.jpg"),
            ]},
            {"thumbnails": [(160, 160, PARENT_THUMBNAIL)]},
            VARIANT_THUMBNAIL,
            id="exact-variant-smallest-sharp-thumbnail",
        ),
        pytest.param(
            {"url": VARIANT_ORIGINAL, "thumbnails": [
                (401, 200, "/thumbnail/variant_401x200.jpg"),
                (400, 60, "/thumbnail/variant_400x60.jpg"),
                (120, 120, "/thumbnail/variant_120x120.jpg"),
            ]},
            {"thumbnails": [(160, 160, PARENT_THUMBNAIL)]},
            "/thumbnail/variant_400x60.jpg",
            id="largest-eligible-narrow-thumbnail",
        ),
        pytest.param(
            {"url": VARIANT_ORIGINAL},
            {"thumbnails": [(160, 160, PARENT_THUMBNAIL)]},
            VARIANT_ORIGINAL,
            id="variant-original-without-thumbnails",
        ),
        pytest.param(
            {"url": VARIANT_ORIGINAL, "thumbnails": [(800, 800, "/thumbnail/variant_800x800.jpg")]},
            None,
            VARIANT_ORIGINAL,
            id="variant-original-with-oversized-thumbnail",
        ),
        pytest.param(
            None,
            {"thumbnails": [(160, 160, PARENT_THUMBNAIL)]},
            PARENT_THUMBNAIL,
            id="parent-fallback",
        ),
        pytest.param(
            None,
            {"url": "/media/parent.jpg"},
            "/media/parent.jpg",
            id="parent-original",
        ),
        pytest.param(None, {}, None, id="variant-and-parent-without-photo"),
        pytest.param({"thumbnails": [(800, 800, "/thumbnail/variant_800x800.jpg")]}, None, None, id="oversized"),
        pytest.param(None, None, None, id="no-photo"),
    ],
)
def test_exact_product_image(variant, parent, expected) -> None:
    result = subprocess.run(
        [
            "php",
            str(Path(__file__).with_name("exact_product_image_runtime.php")),
            str(CONTROLLER),
            json.dumps([variant, parent]),
        ],
        capture_output=True,
        text=True,
        timeout=10,
        check=True,
    )
    body = json.loads(result.stdout)
    assert body["item"] == {
        "name": "Ochre",
        "productNumber": "154-0501523-000172",
        "url": "/fr/detail/variant-id",
        "image": expected,
    }
    assert body["lookups"] == ([[], ["parent-id"]] if parent is not None and variant is None else [[]])
