<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Hollywool\Perf\Storefront\Locale\LocaleSurfacePolicy;
use Psr\Log\LoggerInterface;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class SeoRobotsSubscriber implements EventSubscriberInterface
{
    private const EN_LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
    private const RU_LANGUAGE_ID = '019f8b012a7e7272acec58f9dad0af71';

    private const NOINDEX_QUERY_KEYS = [
        'p',
        'order',
        'manufacturer',
        'properties',
        'min-price',
        'max-price',
        'rating',
        'search',
    ];

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly LocaleSurfacePolicy $localeSurfacePolicy,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['adjustSeoHtmlContract', -1000],
        ];
    }

    public function adjustSeoHtmlContract(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        if (!$response->isSuccessful() || !str_contains((string) $response->headers->get('content-type'), 'text/html')) {
            return;
        }

        $content = $response->getContent();
        if (!\is_string($content) || $content === '') {
            return;
        }

        $request = $event->getRequest();
        $salesChannelContext = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        $languageId = $this->languageId($salesChannelContext);
        // null = language unresolved (fail open: leave page untouched rather
        // than risking noindex on the money surface)
        $policy = $languageId !== '' ? $this->localeSurfacePolicy->forLanguageId($languageId) : null;
        $darkLaunch = $policy !== null && !$policy['index'];
        $updated = $content;
        if ($this->hasNoindexQuery($request->query->all()) || $darkLaunch) {
            $updated = $this->withNoindex($updated);
        } elseif ($policy !== null && $policy['index']) {
            $updated = $this->withNormalizedEmptyRobots($updated);
        }
        if ($darkLaunch) {
            $updated = $this->withoutHreflang($updated);
        } else {
            $updated = $this->withoutBlockedHreflang($updated);
        }
        if ($languageId === self::RU_LANGUAGE_ID && $salesChannelContext instanceof SalesChannelContext) {
            $updated = $this->withRussianNavigationTargets($updated, $salesChannelContext);
        }

        if ($languageId !== '') {
            $updated = $this->withLanguageMarker($updated, $languageId);
        }

        if ($updated === $content) {
            return;
        }

        $response->setContent($updated);
        $response->headers->remove('Content-Length');
    }

    private function withNoindex(string $content): string
    {
        $replacement = '<meta name="robots" content="noindex,follow">';
        $updated = preg_replace('/<meta\\b(?=[^>]*\\bname=["\']robots["\'])[^>]*>/is', $replacement, $content, 1);
        if (!\is_string($updated) || $updated === $content) {
            return str_replace('</head>', $replacement . "\n</head>", $content);
        }

        return $updated;
    }

    private function withoutHreflang(string $content): string
    {
        $updated = preg_replace(
            '/<link\b(?=[^>]*\brel=["\']alternate["\'])(?=[^>]*\bhreflang=["\'])[^>]*>\s*/is',
            '',
            $content,
        );

        return \is_string($updated) ? $updated : $content;
    }

    private function withoutBlockedHreflang(string $content): string
    {
        $updated = preg_replace_callback(
            '/<link\b(?=[^>]*\brel=["\']alternate["\'])(?=[^>]*\bhreflang=["\']([^"\']+)["\'])[^>]*>\s*/is',
            function (array $match): string {
                $locale = strtolower((string) $match[1]);
                if ($locale === 'x-default') {
                    return $match[0];
                }

                return $this->localeSurfacePolicy->forLocale($locale)['hreflang'] ? $match[0] : '';
            },
            $content,
        );

        return \is_string($updated) ? $updated : $content;
    }

    private function withNormalizedEmptyRobots(string $content): string
    {
        $updated = preg_replace(
            '/<meta\b(?=[^>]*\bname=["\']robots["\'])(?=[^>]*\bcontent=["\']\s*["\'])[^>]*>/is',
            '<meta name="robots" content="index,follow">',
            $content,
            1,
        );

        return \is_string($updated) ? $updated : $content;
    }

    private function withRussianNavigationTargets(string $content, SalesChannelContext $context): string
    {
        $segments = preg_split(
            '/(<(?:script|style)\b[^>]*>.*?<\/(?:script|style)>)/is',
            $content,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        );
        if (!\is_array($segments)) {
            return $content;
        }

        $paths = [];
        foreach ($segments as $segment) {
            if (preg_match('/^<(?:script|style)\b/i', $segment) === 1) {
                continue;
            }
            preg_match_all(
                '/<(?:a|form)\b[^>]*\b(?:href|action)\s*=\s*(["\'])(.*?)\1[^>]*>/is',
                $segment,
                $matches,
            );
            foreach ($matches[2] ?? [] as $target) {
                $path = $this->localizablePath((string) $target);
                if ($path !== null && $path !== '/') {
                    $paths[] = ltrim($path, '/');
                }
            }
        }
        $seoLookup = $this->russianSeoPathMap(array_values(array_unique($paths)), $context);
        if (!$seoLookup['available']) {
            return $content;
        }

        foreach ($segments as $index => $segment) {
            if (preg_match('/^<(?:script|style)\b/i', $segment) === 1) {
                continue;
            }
            $updated = preg_replace_callback(
                '/<(?:a|form)\b[^>]*>/is',
                function (array $tag) use ($seoLookup): string {
                    $localized = preg_replace_callback(
                        '/\b(?:href|action)\s*=\s*(["\'])(.*?)\1/is',
                        function (array $attribute) use ($seoLookup): string {
                            $target = $this->russianTarget(
                                (string) $attribute[2],
                                $seoLookup['map'],
                                $seoLookup['owned'],
                            );
                            if ($target === $attribute[2]) {
                                return $attribute[0];
                            }

                            $escaped = htmlspecialchars($target, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                            return str_replace((string) $attribute[2], $escaped, (string) $attribute[0]);
                        },
                        (string) $tag[0],
                    );

                    return \is_string($localized) ? $localized : (string) $tag[0];
                },
                $segment,
            );
            if (\is_string($updated)) {
                $segments[$index] = $updated;
            }
        }

        return implode('', $segments);
    }

    /**
     * @param list<string> $paths
     *
     * @return array{available: bool, map: array<string, string>, owned: array<string, true>}
     */
    private function russianSeoPathMap(array $paths, SalesChannelContext $context): array
    {
        if ($paths === []) {
            return ['available' => true, 'map' => [], 'owned' => []];
        }

        try {
            $rows = $this->connection->fetchAllAssociative(
                <<<'SQL'
                    SELECT source.seo_path_info AS source_path, target.seo_path_info AS target_path
                    FROM seo_url source
                    LEFT JOIN seo_url target
                        ON target.route_name = source.route_name
                        AND target.foreign_key = source.foreign_key
                        AND target.sales_channel_id = source.sales_channel_id
                        AND target.language_id = UNHEX(:targetLanguageId)
                        AND target.is_canonical = 1
                        AND target.is_deleted = 0
                    WHERE source.sales_channel_id = UNHEX(:salesChannelId)
                        AND source.language_id = UNHEX(:sourceLanguageId)
                        AND source.is_canonical = 1
                        AND source.is_deleted = 0
                        AND source.seo_path_info IN (:sourcePaths)
                    SQL,
                [
                    'salesChannelId' => $context->getSalesChannelId(),
                    'sourceLanguageId' => self::EN_LANGUAGE_ID,
                    'targetLanguageId' => self::RU_LANGUAGE_ID,
                    'sourcePaths' => $paths,
                ],
                ['sourcePaths' => ArrayParameterType::STRING],
            );
        } catch (\Throwable $exception) {
            $this->logger->warning('Russian storefront URL localization lookup failed.', [
                'exception' => $exception,
                'salesChannelId' => $context->getSalesChannelId(),
            ]);

            return ['available' => false, 'map' => [], 'owned' => []];
        }

        $map = [];
        $owned = [];
        foreach ($rows as $row) {
            $sourcePath = (string) ($row['source_path'] ?? '');
            $targetPath = (string) ($row['target_path'] ?? '');
            if ($sourcePath !== '') {
                $owned[$sourcePath] = true;
            }
            if ($sourcePath !== '' && $targetPath !== '') {
                $map[$sourcePath] = $targetPath;
            }
        }

        return ['available' => true, 'map' => $map, 'owned' => $owned];
    }

    /**
     * @param array<string, string> $seoPathMap
     * @param array<string, true>   $seoOwnedPaths
     */
    private function russianTarget(string $target, array $seoPathMap, array $seoOwnedPaths): string
    {
        $path = $this->localizablePath($target);
        if ($path === null) {
            return $target;
        }

        $sourcePath = ltrim($path, '/');
        if (isset($seoOwnedPaths[$sourcePath]) && !isset($seoPathMap[$sourcePath])) {
            return $target;
        }

        $mappedPath = $seoPathMap[$sourcePath] ?? $sourcePath;
        $localizedPath = '/ru/' . $mappedPath;
        if ($path === '/') {
            $localizedPath = '/ru/';
        }

        $parts = parse_url(html_entity_decode($target, ENT_QUOTES | ENT_HTML5));
        if (!\is_array($parts)) {
            return $target;
        }

        $suffix = isset($parts['query']) ? '?' . $parts['query'] : '';
        $suffix .= isset($parts['fragment']) ? '#' . $parts['fragment'] : '';
        if (!isset($parts['host'])) {
            return $localizedPath . $suffix;
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '//';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return $scheme . $parts['host'] . $port . $localizedPath . $suffix;
    }

    private function localizablePath(string $target): ?string
    {
        if ($target === '' || str_starts_with($target, '#')) {
            return null;
        }

        $parts = parse_url(html_entity_decode($target, ENT_QUOTES | ENT_HTML5));
        if (!\is_array($parts)) {
            return null;
        }
        if (isset($parts['scheme']) && !\in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            return null;
        }
        if (isset($parts['host']) && strtolower((string) $parts['host']) !== 'hollywool.eu') {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');
        if ($path === '' || !str_starts_with($path, '/')) {
            return null;
        }
        if (preg_match('#^/(?:ru|de|fr|da|dk|no|nb|nn|sv|fi)(?:/|$)#i', $path) === 1) {
            return null;
        }
        if (preg_match('#^/(?:bundles|theme|media|thumbnail|api|store-api|widgets|_profiler|_wdt|\.well-known)(?:/|$)#i', $path) === 1) {
            return null;
        }

        return $path;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function hasNoindexQuery(array $query): bool
    {
        foreach (self::NOINDEX_QUERY_KEYS as $key) {
            if (array_key_exists($key, $query)) {
                return true;
            }
        }

        return false;
    }

    private function languageId(mixed $context): string
    {
        if (!$context instanceof SalesChannelContext) {
            return '';
        }

        return $context->getContext()->getLanguageId();
    }

    private function withLanguageMarker(string $content, string $languageId): string
    {
        if (str_contains($content, 'data-sw-language-id=')) {
            return $content;
        }

        $marker = sprintf('<meta name="hollywool-language-context" data-sw-language-id="%s">', htmlspecialchars($languageId, ENT_QUOTES));
        return str_replace('</head>', $marker . "\n</head>", $content);
    }
}
