<?php declare(strict_types=1);

namespace Hollywool\Perf\Catalog\PromotionPreview;

// Resolves on the FIRST data read: by then every product of the listing has
// fired its load event, so one invisible cart serves the whole batch.
// A product with no valid preview is stripped from the owner product by the
// builder during the flush; the getters then stay at the neutral defaults.
final class LazyPromotionPreviewStruct extends PromotionPreviewStruct
{
    private ?array $resolved = null;

    /** @param \Closure(string): (array{originalPrice: float, previewPrice: float, positions: list<array{promotionId: string, discountId: string, promotionName: string, amount: float}>, discountAmount: float}|null) $loader */
    public function __construct(
        private readonly string $productId,
        private readonly \Closure $loader,
    ) {
        parent::__construct();
    }

    public function resolve(): void
    {
        $this->getOriginalPrice();
    }

    private function data(): array
    {
        if ($this->resolved === null) {
            $this->resolved = ($this->loader)($this->productId) ?? [
                'originalPrice' => 0.0, 'previewPrice' => 0.0, 'positions' => [], 'discountAmount' => 0.0,
            ];
        }
        return $this->resolved;
    }

    public function getOriginalPrice(): float { return $this->data()['originalPrice']; }

    public function getPositions(): array { return $this->data()['positions']; }

    public function getDiscountAmount(): float { return $this->data()['discountAmount']; }

    public function getPreviewPrice(): float { return $this->data()['previewPrice']; }

    public function getPercentage(): float
    {
        $data = $this->data();
        return $data['originalPrice'] > 0 ? \round(\abs($data['discountAmount']) / $data['originalPrice'] * 100, 2) : 0.0;
    }
}
