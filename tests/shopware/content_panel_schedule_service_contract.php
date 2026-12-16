<?php declare(strict_types=1);

namespace Psr\Clock { interface ClockInterface { public function now(): \DateTimeImmutable; } }
namespace Shopware\Core\System\SalesChannel { class SalesChannelContext {
    public function __construct(private readonly string $salesChannelId, private readonly string $languageId, private readonly ?string $locale) {}
    public function getSalesChannelId(): string { return $this->salesChannelId; }
    public function getLanguageId(): string { return $this->languageId; }
    public function getLanguageInfo(): ?object { return $this->locale === null ? null : new class($this->locale) {
        public function __construct(public readonly string $localeCode) {}
    }; }
}}
namespace {
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/ContentPanel/ContentPanelScheduleDecision.php';
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/ContentPanel/ContentPanelScheduleService.php';

    $channel = new \Shopware\Core\System\SalesChannel\SalesChannelContext('channel-a', 'lang-en', 'en-GB');
    $service = new \Hollywool\Perf\Storefront\ContentPanel\ContentPanelScheduleService(new class implements \Psr\Clock\ClockInterface {
        public function now(): \DateTimeImmutable { return new \DateTimeImmutable('2026-06-15 12:00:00', new \DateTimeZone('UTC')); }
    });
    $now = new \DateTimeImmutable('2026-06-15 12:00:00', new \DateTimeZone('UTC'));
    $base = [
        'visible' => true,
        'heading' => 'Summer picks',
        'validFrom' => '2000-01-01',
        'validUntil' => '2100-01-01',
        'scheduleSeason' => 'summer',
        'scheduleLocales' => 'en-GB',
        'scheduleSalesChannelIds' => 'channel-a',
    ];
    $scenario = $argv[1];
    $now = match ($scenario) {
        'paris-before-valid-from' => new \DateTimeImmutable('2026-01-15T09:30:00+00:00', new \DateTimeZone('UTC')),
        'paris-after-valid-from' => new \DateTimeImmutable('2026-01-15T10:00:00+00:00', new \DateTimeZone('UTC')),
        default => $now,
    };

    $config = match ($scenario) {
        'primary' => $base,
        'before' => [...$base, 'validFrom' => '2100-01-01'],
        'after' => [...$base, 'validUntil' => '2000-01-01'],
        'wrong-season' => [...$base, 'scheduleSeason' => 'winter'],
        'wrong-channel' => [...$base, 'scheduleSalesChannelIds' => 'other-channel'],
        'fallback' => [...$base, 'validUntil' => '2000-01-01', 'fallbackEnabled' => true, 'fallbackHeading' => 'Always here'],
        'hidden' => [...$base, 'validUntil' => '2000-01-01', 'fallbackEnabled' => false],
        'invalid-date' => [...$base, 'validFrom' => 'not a date'],
        'editor-hidden' => [...$base, 'visible' => false],
        'fallback-stream-only' => [
            ...$base,
            'validUntil' => '2000-01-01',
            'fallbackEnabled' => true,
            'fallbackProductStream' => 'stream-1',
        ],
        // fields the editor does not have must not move the cache boundary
        'fallback-valid-ignored' => [...$base, 'fallbackValidFrom' => '2026-06-16', 'fallbackValidUntil' => '2026-06-20'],
        'paris-before-valid-from' => [...$base, 'scheduleSeason' => '', 'validFrom' => '2026-01-15 11:00:00'],
        'paris-after-valid-from' => [...$base, 'scheduleSeason' => '', 'validFrom' => '2026-01-15 11:00:00'],
        default => throw new \InvalidArgumentException('Unknown scenario'),
    };

    $decision = $service->resolve($config, $channel, $now);
    $payload = [
        'visible' => $decision->isVisible(),
        'fallback' => $decision->useFallbackContent(),
        'juneSeason' => $service->seasonForParisMonth(6),
    ];
    if (in_array($scenario, ['paris-before-valid-from', 'paris-after-valid-from', 'fallback-valid-ignored'], true)) {
        $payload['cacheBoundary'] = $decision->getCacheBoundaryAfter()?->format(\DateTimeInterface::ATOM);
    }
    echo json_encode($payload, JSON_THROW_ON_ERROR);
}