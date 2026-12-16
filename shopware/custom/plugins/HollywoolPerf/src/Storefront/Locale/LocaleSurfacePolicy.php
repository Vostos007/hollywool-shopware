<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Locale;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Manifest-driven per-locale SEO surface policy.
 *
 * Source of truth: i18n languages in the repo, synced into
 * system_config key HollywoolPerf.config.localeSurfacePolicy by
 * i18n sync surface policy. Unknown locales fail closed
 * (noindex, no hreflang, no sitemap), so adding a locale in Shopware Admin
 * never exposes it to search engines before the manifest says so.
 */
class LocaleSurfacePolicy
{
    public const CONFIG_KEY = 'HollywoolPerf.config.localeSurfacePolicy';

    /** @var array<string, array{index: bool, hreflang: bool, sitemap: bool, prefix: string}>|null */
    private ?array $policy = null;

    /** @var array<string, string>|null */
    private ?array $languageLocaleMap = null;

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{index: bool, hreflang: bool, sitemap: bool, prefix: string}
     */
    public function forLocale(string $locale): array
    {
        $locale = strtolower(str_replace('_', '-', trim($locale)));
        $policy = $this->policy();
        if (isset($policy[$locale])) {
            return $policy[$locale];
        }

        $primary = explode('-', $locale)[0];
        foreach ($policy as $key => $entry) {
            if (explode('-', $key)[0] === $primary) {
                return $entry;
            }
        }

        return ['index' => false, 'hreflang' => false, 'sitemap' => false, 'prefix' => $primary];
    }

    /**
     * Null when the language cannot be resolved (never guess on the money
     * surface: callers must leave the page untouched in that case).
     *
     * @return array{index: bool, hreflang: bool, sitemap: bool, prefix: string}|null
     */
    public function forLanguageId(string $languageId): ?array
    {
        $locale = $this->localeForLanguageId($languageId);
        if ($locale === null) {
            return null;
        }

        return $this->forLocale($locale);
    }

    public function localeForLanguageId(string $languageId): ?string
    {
        $map = $this->languageLocaleMap();
        if ($map === null) {
            return null;
        }

        return $map[strtolower($languageId)] ?? null;
    }

    /**
     * Sitemap URLs look like https://host/<prefix>/sitemap.xml (root: no prefix).
     */
    public function sitemapAllowed(string $sitemapUrl): bool
    {
        $path = (string) (parse_url($sitemapUrl, PHP_URL_PATH) ?? '');
        $segments = array_values(array_filter(explode('/', $path)));
        $prefix = (\count($segments) > 1) ? strtolower($segments[0]) : '';

        foreach ($this->policy() as $entry) {
            if ($entry['prefix'] === $prefix) {
                return $entry['sitemap'];
            }
        }

        return false;
    }

    /**
     * @return array<string, array{index: bool, hreflang: bool, sitemap: bool, prefix: string}>
     */
    private function policy(): array
    {
        if ($this->policy !== null) {
            return $this->policy;
        }

        $fallback = ['en-gb' => ['index' => true, 'hreflang' => true, 'sitemap' => true, 'prefix' => '']];
        $raw = $this->systemConfigService->getString(self::CONFIG_KEY);
        if ($raw === '') {
            return $this->policy = $fallback;
        }

        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            $this->logger->error('Invalid locale surface policy JSON; falling back to EN-only.', [
                'exception' => $exception,
            ]);

            return $this->policy = $fallback;
        }

        $locales = \is_array($decoded['locales'] ?? null) ? $decoded['locales'] : [];
        $normalized = [];
        foreach ($locales as $locale => $entry) {
            if (!\is_string($locale) || !\is_array($entry)) {
                continue;
            }
            $normalized[strtolower($locale)] = [
                'index' => (bool) ($entry['index'] ?? false),
                'hreflang' => (bool) ($entry['hreflang'] ?? false),
                'sitemap' => (bool) ($entry['sitemap'] ?? false),
                'prefix' => trim((string) ($entry['prefix'] ?? ''), '/'),
            ];
        }

        return $this->policy = ($normalized === [] ? $fallback : $normalized);
    }

    /**
     * @return array<string, string>|null
     */
    private function languageLocaleMap(): ?array
    {
        if ($this->languageLocaleMap !== null) {
            return $this->languageLocaleMap;
        }

        try {
            $rows = $this->connection->fetchAllKeyValue(
                'SELECT LOWER(HEX(language.id)), LOWER(locale.code)
                 FROM language
                 INNER JOIN locale ON locale.id = language.locale_id'
            );
        } catch (\Throwable $exception) {
            $this->logger->error('Locale surface policy language lookup failed.', [
                'exception' => $exception,
            ]);

            return null;
        }

        return $this->languageLocaleMap = array_map('strval', $rows);
    }
}
