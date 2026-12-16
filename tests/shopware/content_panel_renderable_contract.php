<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product {
    class ProductCollection
    {
        public function __construct(private readonly int $size = 0) {}

        public function count(): int
        {
            return $this->size;
        }
    }
}

namespace {
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/ContentPanel/ContentPanelNavigableUrl.php';
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/ContentPanel/ContentPanelRenderable.php';

    use Hollywool\Perf\Storefront\ContentPanel\ContentPanelRenderable;
    use Shopware\Core\Content\Product\ProductCollection;

    $scenario = $argv[1] ?? '';
    $products = new ProductCollection($scenario === 'with-products' ? 1 : 0);
    $has = match ($scenario) {
        'heading-only' => ContentPanelRenderable::hasContent(null, 'X', null, null, null, null, null, $products),
        'empty-stream' => ContentPanelRenderable::hasContent(null, null, null, null, null, null, null, $products),
        default => false,
    };

    echo json_encode(['hasContent' => $has], JSON_THROW_ON_ERROR);
}