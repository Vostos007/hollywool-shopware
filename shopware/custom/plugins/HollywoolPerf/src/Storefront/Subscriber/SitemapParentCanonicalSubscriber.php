<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Hollywool\Perf\Storefront\Locale\LocaleSurfacePolicy;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Sitemap\Event\SitemapGeneratedEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class SitemapParentCanonicalSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly string $projectDir,
        private readonly LocaleSurfacePolicy $localeSurfacePolicy,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SitemapGeneratedEvent::class => 'canonicalizeVariantUrls',
        ];
    }

    public function canonicalizeVariantUrls(SitemapGeneratedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        $salesChannelId = $context->getSalesChannelId();
        $languageId = $context->getLanguageId();
        $policy = $this->localeSurfacePolicy->forLanguageId($languageId);
        // The policy carries a dedicated `sitemap` flag next to `index` and
        // `hreflang`. Reading `index` here looked right and was not: a locale can
        // be indexable in principle while its catalogue is not published yet, and
        // that is exactly the distinction this flag exists to carry.
        $excludeProducts = !($policy['sitemap'] ?? false);
        $replacements = $excludeProducts ? [] : $this->loadReplacementPaths($salesChannelId, $languageId);
        if (!$excludeProducts) {
            $replacements = array_merge($this->loadDuplicateSeoReplacements($salesChannelId, $languageId), $replacements);
        }
        $pathsToDrop = $excludeProducts ? [] : $this->loadPathsToDrop($salesChannelId, $languageId);
        $productPaths = $excludeProducts ? $this->loadProductPaths($salesChannelId, $languageId) : [];

        if (!$excludeProducts && $replacements === [] && $pathsToDrop === []) {
            return;
        }

        $directory = \sprintf(
            '%s/public/sitemap/salesChannel-%s-%s',
            \rtrim($this->projectDir, '/'),
            $salesChannelId,
            $languageId
        );
        $files = \glob($directory . '/*.xml.gz') ?: [];

        foreach ($files as $file) {
            $this->rewriteSitemapFile($file, $replacements, $pathsToDrop, $productPaths, $policy['prefix'], $salesChannelId, $languageId);
        }
    }

    private function loadProductPaths(string $salesChannelId, string $languageId): array
    {
        $paths = $this->connection->fetchFirstColumn(
            <<<'SQL'
SELECT seo_path_info FROM seo_url
WHERE route_name = 'frontend.detail.page'
    AND is_canonical = 1
    AND is_deleted = 0
    AND sales_channel_id = :salesChannelId
    AND language_id = :languageId
SQL,
            [
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'languageId' => Uuid::fromHexToBytes($languageId),
            ],
            [
                'salesChannelId' => ParameterType::BINARY,
                'languageId' => ParameterType::BINARY,
            ]
        );

        return array_fill_keys($paths, true);
    }

    /**
     * @return array<string, string>
     */
    private function loadReplacementPaths(string $salesChannelId, string $languageId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT child_url.seo_path_info AS child_path, parent_url.seo_path_info AS parent_path
FROM product child
INNER JOIN product parent
    ON parent.id = child.parent_id
    AND parent.version_id = child.version_id
INNER JOIN seo_url child_url
    ON child_url.foreign_key = child.id
    AND child_url.route_name = 'frontend.detail.page'
    AND child_url.is_canonical = 1
    AND child_url.is_deleted = 0
    AND child_url.sales_channel_id = :salesChannelId
    AND child_url.language_id = :languageId
INNER JOIN seo_url parent_url
    ON parent_url.foreign_key = parent.id
    AND parent_url.route_name = 'frontend.detail.page'
    AND parent_url.is_canonical = 1
    AND parent_url.is_deleted = 0
    AND parent_url.sales_channel_id = :salesChannelId
    AND parent_url.language_id = :languageId
WHERE child.version_id = :versionId
    AND child.parent_id IS NOT NULL
    AND child_url.seo_path_info <> parent_url.seo_path_info
SQL,
            [
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'languageId' => Uuid::fromHexToBytes($languageId),
                'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ],
            [
                'salesChannelId' => ParameterType::BINARY,
                'languageId' => ParameterType::BINARY,
                'versionId' => ParameterType::BINARY,
            ]
        );

        $replacements = [];
        foreach ($rows as $row) {
            $childPath = \trim((string) ($row['child_path'] ?? ''), '/');
            $parentPath = \trim((string) ($row['parent_path'] ?? ''), '/');

            if ($childPath === '' || $parentPath === '') {
                continue;
            }

            $replacements[$childPath] = $parentPath;
        }

        return $replacements;
    }

    /**
     * @return array<string, string>
     */
    private function loadDuplicateSeoReplacements(string $salesChannelId, string $languageId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT alt.seo_path_info AS alt_path, canon.seo_path_info AS canon_path
FROM seo_url alt
INNER JOIN seo_url canon
    ON canon.foreign_key = alt.foreign_key
    AND canon.sales_channel_id = alt.sales_channel_id
    AND canon.language_id = alt.language_id
    AND canon.route_name = alt.route_name
    AND canon.is_canonical = 1
    AND canon.is_deleted = 0
WHERE alt.route_name = 'frontend.detail.page'
    AND alt.is_canonical = 0
    AND alt.is_deleted = 0
    AND alt.sales_channel_id = :salesChannelId
    AND alt.language_id = :languageId
    AND canon.seo_path_info IS NOT NULL
    AND TRIM(canon.seo_path_info) <> ''
    AND canon.seo_path_info NOT LIKE 'detail/%'
    AND alt.seo_path_info <> canon.seo_path_info
SQL,
            [
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'languageId' => Uuid::fromHexToBytes($languageId),
            ],
            [
                'salesChannelId' => ParameterType::BINARY,
                'languageId' => ParameterType::BINARY,
            ]
        );

        $replacements = [];
        foreach ($rows as $row) {
            $altPath = \trim((string) ($row['alt_path'] ?? ''), '/');
            $canonPath = \trim((string) ($row['canon_path'] ?? ''), '/');

            if ($altPath === '' || $canonPath === '') {
                continue;
            }

            $replacements[$altPath] = $canonPath;
        }

        return $replacements;
    }

    /**
     * @return array<string, true>
     */
    private function loadPathsToDrop(string $salesChannelId, string $languageId): array
    {
        $paths = $this->connection->fetchFirstColumn(
            <<<'SQL'
SELECT alt.seo_path_info
FROM seo_url alt
INNER JOIN seo_url canon
    ON canon.foreign_key = alt.foreign_key
    AND canon.sales_channel_id = alt.sales_channel_id
    AND canon.language_id = alt.language_id
    AND canon.route_name = alt.route_name
    AND canon.is_canonical = 1
    AND canon.is_deleted = 0
WHERE alt.route_name = 'frontend.detail.page'
    AND alt.is_canonical = 0
    AND alt.is_deleted = 0
    AND alt.sales_channel_id = :salesChannelId
    AND alt.language_id = :languageId
    AND (
        canon.seo_path_info LIKE 'detail/%'
        OR TRIM(canon.seo_path_info) = ''
        OR canon.seo_path_info IS NULL
    )
SQL,
            [
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'languageId' => Uuid::fromHexToBytes($languageId),
            ],
            [
                'salesChannelId' => ParameterType::BINARY,
                'languageId' => ParameterType::BINARY,
            ]
        );

        $drop = [];
        foreach ($paths as $path) {
            $normalized = \trim((string) $path, '/');
            if ($normalized !== '') {
                $drop[$normalized] = true;
            }
        }

        return $drop;
    }

    /**
     * @param array<string, string> $replacements
     * @param array<string, true>   $pathsToDrop
     */
    private function rewriteSitemapFile(string $file, array $replacements, array $pathsToDrop, array $productPaths, string $prefix, string $salesChannelId, string $languageId): void
    {
        $compressed = \file_get_contents($file);
        if ($compressed === false) {
            $this->logger->warning('Hollywool sitemap canonicalizer could not read sitemap file.', ['file' => $file]);
            return;
        }

        $xml = \gzdecode($compressed);
        if ($xml === false) {
            $this->logger->warning('Hollywool sitemap canonicalizer could not decode sitemap file.', ['file' => $file]);
            return;
        }

        $rewritten = 0;
        $deduped = 0;
        $removed = 0;
        $seen = [];
        $xml = (string) \preg_replace_callback(
            '/\\s*<url>.*?<loc>(.*?)<\\/loc>.*?<\\/url>/s',
            function (array $matches) use ($replacements, $pathsToDrop, $productPaths, $prefix, &$rewritten, &$deduped, &$removed, &$seen): string {
                $originalLoc = \html_entity_decode($matches[1], \ENT_QUOTES | \ENT_XML1);
                if ($this->isProductLocation($originalLoc, $productPaths, $prefix)) {
                    ++$removed;
                    return '';
                }
                $seoPath = $this->locationSeoPath($originalLoc, $prefix);
                if ($seoPath !== null && isset($pathsToDrop[$seoPath])) {
                    ++$removed;
                    return '';
                }
                $newLoc = $this->canonicalizeLocation($originalLoc, $replacements, $prefix);
                if (\str_contains($newLoc, '/detail/')) {
                    ++$removed;
                    return '';
                }

                if (isset($seen[$newLoc])) {
                    ++$deduped;
                    return '';
                }

                $seen[$newLoc] = true;

                if ($newLoc === $originalLoc) {
                    return $matches[0];
                }

                ++$rewritten;

                return \str_replace(
                    '<loc>' . $matches[1] . '</loc>',
                    '<loc>' . \htmlspecialchars($newLoc, \ENT_XML1) . '</loc>',
                    $matches[0]
                );
            },
            $xml
        );

        if ($rewritten === 0 && $deduped === 0 && $removed === 0) {
            return;
        }

        $encoded = \gzencode($xml);
        if ($encoded === false) {
            $this->logger->warning('Hollywool sitemap canonicalizer could not encode sitemap file.', ['file' => $file]);
            return;
        }

        \file_put_contents($file, $encoded);

        $this->logger->info('Hollywool sitemap canonicalizer rewrote sitemap file.', [
            'file' => $file,
            'salesChannelId' => $salesChannelId,
            'languageId' => $languageId,
            'rewritten' => $rewritten,
            'deduped' => $deduped,
            'removed' => $removed,
        ]);
    }

    /**
     * @param array<string, string> $replacements
     */
    private function isProductLocation(string $location, array $productPaths, string $prefix): bool
    {
        $path = $this->locationSeoPath($location, $prefix);

        return $path !== null && isset($productPaths[$path]);
    }

    private function locationSeoPath(string $location, string $prefix): ?string
    {
        $path = parse_url($location, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }
        $path = ltrim($path, '/');
        $prefix = trim($prefix, '/');
        if ($prefix !== '' && str_starts_with($path, $prefix . '/')) {
            $path = substr($path, strlen($prefix) + 1);
        }

        return $path === '' ? null : $path;
    }

    /**
     * @param array<string, string> $replacements
     */
    private function canonicalizeLocation(string $location, array $replacements, string $prefix): string
    {
        $seoPath = $this->locationSeoPath($location, $prefix);
        if ($seoPath === null || !isset($replacements[$seoPath])) {
            return $location;
        }

        $parentPath = $replacements[$seoPath];
        $path = parse_url($location, PHP_URL_PATH);
        if (!is_string($path)) {
            return $location;
        }

        $localizedPrefix = trim($prefix, '/');
        if ($localizedPrefix !== '' && str_starts_with(ltrim($path, '/'), $localizedPrefix . '/')) {
            return \substr($location, 0, -\strlen($seoPath)) . $parentPath;
        }

        return \substr($location, 0, -\strlen($seoPath)) . $parentPath;
    }
}
