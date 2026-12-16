<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\ContentPanel;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Throwable;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

final class ContentPanelScheduleService
{
    private const PARIS = 'Europe/Paris';

  /** @var list<string> */
    private const SEASONS = ['winter', 'spring', 'summer', 'autumn', 'autumn-winter'];

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function resolve(array $config, SalesChannelContext $context, ?DateTimeImmutable $now = null): ContentPanelScheduleDecision
    {
        $now ??= $this->clock->now();
        $editorVisible = $this->booleanValue($config, 'visible', true);

        if (!$editorVisible) {
            return new ContentPanelScheduleDecision(false, false, null);
        }

        $primaryMatches = $this->matchesSchedule($config, $context, $now);
        if ($primaryMatches) {
            return new ContentPanelScheduleDecision(
                true,
                false,
                $this->nearestVisibilityChange($config, $now),
            );
        }

        if ($this->fallbackEnabled($config) && $this->fallbackHasContent($config)) {
            return new ContentPanelScheduleDecision(
                true,
                true,
                $this->nearestVisibilityChange($config, $now),
            );
        }

        return new ContentPanelScheduleDecision(
            false,
            false,
            $this->nearestVisibilityChange($config, $now),
        );
    }

    public function seasonForParisMonth(int $month): string
    {
        if ($month === 12 || $month <= 2) {
            return 'winter';
        }
        if ($month <= 5) {
            return 'spring';
        }
        if ($month <= 8) {
            return 'summer';
        }
        if ($month <= 10) {
            return 'autumn';
        }

        return 'autumn-winter';
    }

    private function matchesSchedule(array $config, SalesChannelContext $context, DateTimeImmutable $now): bool
    {
        $season = $this->stringValue($config, 'scheduleSeason');
        if ($season !== '' && !$this->matchesSeason($season, $now)) {
            return false;
        }

        $locales = $this->csv($this->stringValue($config, 'scheduleLocales'));
        if ($locales !== [] && !$this->matchesLocale($locales, $context)) {
            return false;
        }

        $channels = $this->csv($this->stringValue($config, 'scheduleSalesChannelIds'));
        if ($channels !== [] && !in_array($context->getSalesChannelId(), $channels, true)) {
            return false;
        }

        return $this->isWithinWindow(
            $this->stringValue($config, 'validFrom'),
            $this->stringValue($config, 'validUntil'),
            $now,
        );
    }

    private function matchesSeason(string $season, DateTimeImmutable $now): bool
    {
        if (!in_array($season, self::SEASONS, true)) {
            return false;
        }

        $parisMonth = (int) $now->setTimezone(new DateTimeZone(self::PARIS))->format('n');

        return $this->seasonForParisMonth($parisMonth) === $season;
    }

    /**
     * @param list<string> $locales
     */
    private function matchesLocale(array $locales, SalesChannelContext $context): bool
    {
        $language = $context->getLanguageId();
        $locale = $context->getLanguageInfo()?->localeCode ?? '';

        foreach ($locales as $needle) {
            if ($needle === $language || strcasecmp($needle, $locale) === 0) {
                return true;
            }
        }

        return false;
    }

    private function fallbackEnabled(array $config): bool
    {
        return $this->booleanValue($config, 'fallbackEnabled', false);
    }

    private function fallbackHasContent(array $config): bool
    {
        foreach (
            [
                'fallbackHeading',
                'fallbackBody',
                'fallbackCtaUrl',
                'fallbackDesktopMedia',
                'fallbackMobileMedia',
                'fallbackProductStream',
            ] as $field
        ) {
            if ($this->stringValue($config, $field) !== '') {
                return true;
            }
        }

        return false;
    }

    private function nearestVisibilityChange(array $config, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $candidates = [];

        foreach (['validFrom', 'validUntil'] as $field) {
            $raw = $this->stringValue($config, $field);
            if ($raw === '') {
                continue;
            }

            $boundary = $this->parseScheduleInstant($raw);
            if ($boundary === null) {
                continue;
            }

            if ($boundary > $now) {
                $candidates[] = $boundary;
            }
        }

        $season = $this->stringValue($config, 'scheduleSeason');
        if ($season !== '' && in_array($season, self::SEASONS, true)) {
            foreach ($this->upcomingSeasonBoundaries($season, $now) as $seasonBoundary) {
                if ($seasonBoundary > $now) {
                    $candidates[] = $seasonBoundary;
                }
            }
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static fn (DateTimeImmutable $a, DateTimeImmutable $b): int => $a <=> $b);

        return $candidates[0];
    }

    /**
     * @return list<DateTimeImmutable>
     */
    private function upcomingSeasonBoundaries(string $season, DateTimeImmutable $now): array
    {
        $paris = new DateTimeZone(self::PARIS);
        $local = $now->setTimezone($paris);
        $year = (int) $local->format('Y');

        $starts = match ($season) {
            'winter' => new DateTimeImmutable(sprintf('%d-12-01 00:00:00', $year), $paris),
            'spring' => new DateTimeImmutable(sprintf('%d-03-01 00:00:00', $year), $paris),
            'summer' => new DateTimeImmutable(sprintf('%d-06-01 00:00:00', $year), $paris),
            'autumn' => new DateTimeImmutable(sprintf('%d-09-01 00:00:00', $year), $paris),
            'autumn-winter' => new DateTimeImmutable(sprintf('%d-11-01 00:00:00', $year), $paris),
            default => null,
        };

        $ends = match ($season) {
            'winter' => new DateTimeImmutable(sprintf('%d-03-01 00:00:00', $year), $paris),
            'spring' => new DateTimeImmutable(sprintf('%d-06-01 00:00:00', $year), $paris),
            'summer' => new DateTimeImmutable(sprintf('%d-09-01 00:00:00', $year), $paris),
            'autumn' => new DateTimeImmutable(sprintf('%d-11-01 00:00:00', $year), $paris),
            'autumn-winter' => new DateTimeImmutable(sprintf('%d-12-01 00:00:00', $year), $paris),
            default => null,
        };

        if ($starts === null || $ends === null) {
            return [];
        }

        $candidates = [];
        foreach ([$starts, $ends] as $boundary) {
            $candidate = $boundary;
            if ($candidate <= $local) {
                $candidate = $candidate->modify('+1 year');
            }
            $candidates[] = $candidate->setTimezone(new DateTimeZone('UTC'));
        }

        return $candidates;
    }

    private function isWithinWindow(string $validFrom, string $validUntil, DateTimeImmutable $now): bool
    {
        if ($validFrom !== '') {
            $from = $this->parseScheduleInstant($validFrom);
            if ($from === null || $now < $from) {
                return false;
            }
        }

        if ($validUntil === '') {
            return true;
        }

        $until = $this->parseScheduleInstant($validUntil);

        return $until !== null && $now < $until;
    }

    private function parseScheduleInstant(string $raw): ?DateTimeImmutable
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        try {
            if (preg_match('/(?:[Zz]|[+-]\d{2}:?\d{2})$/', $raw) === 1) {
                return (new DateTimeImmutable($raw))->setTimezone(new DateTimeZone('UTC'));
            }

            return (new DateTimeImmutable($raw, new DateTimeZone(self::PARIS)))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function csv(string $value): array
    {
        if ($value === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function stringValue(array $config, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];
        if (is_array($value)) {
            $value = $value['value'] ?? $value;
        }

        if ($value === null) {
            return $default;
        }

        return is_scalar($value) ? trim((string) $value) : $default;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function booleanValue(array $config, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];
        if (is_array($value)) {
            $value = $value['value'] ?? $value;
        }

        if (is_bool($value)) {
            return $value;
        }

        if ($value === null) {
            return $default;
        }

        $raw = is_scalar($value) ? trim((string) $value) : '';
        if ($raw === '') {
            return $default;
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $default;
    }
}