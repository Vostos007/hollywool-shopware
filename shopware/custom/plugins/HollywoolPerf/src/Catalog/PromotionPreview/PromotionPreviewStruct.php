<?php declare(strict_types=1);

namespace Hollywool\Perf\Catalog\PromotionPreview;

use Shopware\Core\Framework\Struct\Struct;

// Presentation only: product monetary fields are never changed.
// Extendable so the batch flush can attach a lazy resolver; every instance
// stays an immutable scalar snapshot.
class PromotionPreviewStruct extends Struct
{
    /** @param list<array{promotionId: string, discountId: string, promotionName: string, amount: float}> $positions */
    public function __construct(
        protected readonly float $originalPrice = 0.0,
        protected readonly float $previewPrice = 0.0,
        protected readonly array $positions = [],
        protected readonly float $discountAmount = 0.0,
    ) {
    }

    // Immutable scalar/array snapshot: Struct's recursive clone would reassign readonly fields.
    public function __clone() {}

    public function getApiAlias(): string { return 'promotion_preview'; }

    public function getOriginalPrice(): float { return $this->originalPrice; }

    public function getPositions(): array { return $this->positions; }

    public function getDiscountAmount(): float { return $this->discountAmount; }

    public function getPreviewPrice(): float { return $this->previewPrice; }

    public function getPercentage(): float
    {
        return $this->originalPrice > 0 ? \round(\abs($this->getDiscountAmount()) / $this->originalPrice * 100, 2) : 0.0;
    }
}
