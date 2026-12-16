<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\CategorySignal;

use Shopware\Core\Framework\Struct\Struct;

class CategorySignalStruct extends Struct
{
    public function __construct(
        protected string $variant,
        protected string $source,
        protected string $headline,
        protected string $body,
        protected ?string $eyebrow = null,
        protected ?string $code = null,
        protected ?string $ctaLabel = null,
        protected ?string $ctaUrl = null,
        protected ?int $discountPercent = null,
        protected ?string $validUntil = null,
    ) {
    }

    public function getVariant(): string
    {
        return $this->variant;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getHeadline(): string
    {
        return $this->headline;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getEyebrow(): ?string
    {
        return $this->eyebrow;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function getCtaLabel(): ?string
    {
        return $this->ctaLabel;
    }

    public function getCtaUrl(): ?string
    {
        return $this->ctaUrl;
    }

    public function getDiscountPercent(): ?int
    {
        return $this->discountPercent;
    }

    public function getValidUntil(): ?string
    {
        return $this->validUntil;
    }

    public function isVisible(): bool
    {
        return $this->headline !== '' || $this->body !== '';
    }

    public function getApiAlias(): string
    {
        return 'hollywool_category_signal';
    }
}
