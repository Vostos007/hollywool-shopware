from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
CONTROLLER = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Api/ProductStockApiController.php"
)


def test_stock_compare_and_set_is_authenticated_and_row_locked() -> None:
    source = CONTROLLER.read_text(encoding="utf-8")

    assert "ApiRouteScope::ID" in source
    assert "$context->getVersionId() !== Defaults::LIVE_VERSION" in source
    assert "SELECT `stock` FROM `product`" in source
    assert "FOR UPDATE" in source
    assert source.index("FOR UPDATE") < source.index("$this->productRepository->update")
    assert "'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)" in source
