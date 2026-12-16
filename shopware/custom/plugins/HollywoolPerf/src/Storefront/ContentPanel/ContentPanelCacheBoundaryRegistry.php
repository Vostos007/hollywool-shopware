<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\ContentPanel;

use DateTimeImmutable;

final class ContentPanelCacheBoundaryRegistry
{
    private ?DateTimeImmutable $nearest = null;

    /** @var array<string, ContentPanelScheduleDecision> one schedule decision per slot per request */
    private array $decisions = [];

    public function rememberDecision(string $slotId, ContentPanelScheduleDecision $decision): void
    {
        $this->decisions[$slotId] = $decision;
    }

    public function takeDecision(string $slotId): ?ContentPanelScheduleDecision
    {
        $decision = $this->decisions[$slotId] ?? null;
        unset($this->decisions[$slotId]);

        return $decision;
    }

    public function note(?DateTimeImmutable $boundary): void
    {
        if ($boundary === null) {
            return;
        }

        if ($this->nearest === null || $boundary < $this->nearest) {
            $this->nearest = $boundary;
        }
    }

    public function nearest(): ?DateTimeImmutable
    {
        return $this->nearest;
    }

    public function reset(): void
    {
        $this->nearest = null;
        $this->decisions = [];
    }
}