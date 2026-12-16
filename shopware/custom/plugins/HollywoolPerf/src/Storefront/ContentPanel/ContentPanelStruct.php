<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\ContentPanel;

use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Struct\Struct;

final class ContentPanelStruct extends Struct
{
    public function __construct(
        protected bool $visible,
        protected ?string $eyebrow,
        protected ?string $heading,
        protected ?string $body,
        protected ?string $ctaLabel,
        protected ?string $ctaUrl,
        protected ?MediaEntity $desktopMedia,
        protected ?MediaEntity $mobileMedia,
        protected ProductCollection $products,
    ) {
    }

    public function isVisible(): bool { return $this->visible; }
    public function getEyebrow(): ?string { return $this->eyebrow; }
    public function getHeading(): ?string { return $this->heading; }
    public function getBody(): ?string { return $this->body; }
    public function getCtaLabel(): ?string { return $this->ctaLabel; }
    public function getCtaUrl(): ?string { return $this->ctaUrl; }
    public function getDesktopMedia(): ?MediaEntity { return $this->desktopMedia; }
    public function getMobileMedia(): ?MediaEntity { return $this->mobileMedia; }
    public function getProducts(): ProductCollection { return $this->products; }
    public function getApiAlias(): string { return 'hollywool_content_panel'; }
}
