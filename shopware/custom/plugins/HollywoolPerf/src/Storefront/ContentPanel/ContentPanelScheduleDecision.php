<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\ContentPanel;

use DateTimeImmutable;

final class ContentPanelScheduleDecision
{
    public function __construct(
        private readonly bool $visible,
        private readonly bool $useFallbackContent,
        private readonly ?DateTimeImmutable $cacheBoundaryAfter,
    ) {
    }

    public function isVisible(): bool
    {
        return $this->visible;
    }

    public function useFallbackContent(): bool
    {
        return $this->useFallbackContent;
    }

    public function getCacheBoundaryAfter(): ?DateTimeImmutable
    {
        return $this->cacheBoundaryAfter;
    }
}