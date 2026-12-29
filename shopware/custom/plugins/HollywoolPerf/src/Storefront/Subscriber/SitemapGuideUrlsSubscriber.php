<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Hollywool\Perf\Storefront\Needle\NeedleSizeCategoryResolver;
use Hollywool\Perf\Storefront\YarnSubstitute\ExternalYarnAlternativesRegistry;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceLoader;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceResolver;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSlug;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Sitemap\Event\SitemapGeneratedEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Routing\Router;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Dynamic pSEO guide sitemap injector (ADR-0012 §4).
 *
 * After Shopware generates a sitemap for a sales-channel/language pair, this
 * subscriber appends guide-page URLs for every parent yarn that has the gauge
 * invariants set AND in-stock substitutes. URLs are omitted for yarns with no
 * in-stock match (the zero-stock policy applied at the sitemap layer).
 *
 * Locales: EN, DE, RU, FR. The FR gate is implicit — URL's are only appended to
 * a sitemap that Shopware actually generated, so FR guide URLs appear only when
 * a FR sales-channel/language pair generates a sitemap (confirming the FR
 * domain is active). FR copy presence is covered by the hollywool.guide.*
 * snippet keys, now shipped for all four locales.
 */
class SitemapGuideUrlsSubscriber implements EventSubscriberInterface
{
    private const YARN_CATEGORY_ID = '019db030f3157085bb9f466790c4c4a5';
    private const GUIDE_ROUTE = 'frontend.guide.yarn_substitutes';
    private const NEEDLE_SIZE_ROUTE = 'frontend.hw.needle.size';
    private const NEEDLE_KIND_SLUGS = [
        'круговые' => 'krugovye',
        'чулочные' => 'chulochnye',
        'прямые' => 'pryamye',
        'съёмные' => 'semnye',
    ];

    private const RUSSIAN_LOCALE = 'ru-RU';

    /** @var array<string, bool> */
    private array $verifiedYarns = [];

    private readonly string $needleTableFile;

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly string $projectDir,
        private readonly RouterInterface $router,
        private readonly EntityRepository $productRepository,
        private readonly YarnSubstituteMatcher $matcher,
        private readonly ExternalYarnAlternativesRegistry $externalAlternatives,
        private readonly YarnGuideSourceResolver $sourceResolver,
        private readonly YarnGuideSourceLoader $sourceLoader,
        private readonly NeedleSizeCategoryResolver $needleCategoryResolver,
        ?string $needleTableFile = null,
    ) {
        // Plugin-local copy of the project's needle link table: the plugin cannot read project config.
        $this->needleTableFile = $needleTableFile ?? \dirname(__DIR__, 2) . '/Resources/config/needle_links.json';
    }

    public static function getSubscribedEvents(): array
    {
        // Run AFTER canonical rewriting so we append to the final sitemap state.
        return [
            SitemapGeneratedEvent::class => ['appendGuideUrls', -10],
        ];
    }

    public function appendGuideUrls(SitemapGeneratedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        $salesChannelId = $context->getSalesChannelId();
        $languageId = $context->getLanguageId();

        $guideUrls = $this->buildGuideUrls($context);
        $needleUrls = $this->buildNeedleSizeUrls($context);
        $urls = array_merge($guideUrls, $needleUrls);
        $directory = sprintf(
            '%s/public/sitemap/salesChannel-%s-%s',
            rtrim($this->projectDir, '/'),
            $salesChannelId,
            $languageId
        );
        $files = glob($directory . '/*.xml.gz') ?: [];

        // Spread the guide URLs across the existing sitemap files. A sitemap file
        // holds up to 50,000 <url> entries; the yarn catalog is far smaller, so
        // appending to the first file per locale is sufficient. If no files exist
        // (edge case), skip rather than fabricate a file structure Shopware owns.
        if (!isset($files[0])) {
            $this->logger->debug('hollywool.sitemap.guides.no_sitemap_file', [
                'directory' => $directory,
            ]);
            return;
        }

        $appended = $this->appendUrlsToFile($files[0], $urls);

        $this->logger->info('hollywool.sitemap.guides.appended', [
            'salesChannelId' => $salesChannelId,
            'languageId' => $languageId,
            'guide_url_count' => count($guideUrls),
            'needle_url_count' => count($needleUrls),
            'appended' => $appended,
        ]);
    }

    /**
     * Build absolute guide-page URLs only for yarns with a verified substitute.
     *
     * @return list<string>
     */
    private function buildGuideUrls(SalesChannelContext $context): array
    {
        // Router::PATH_INFO: every other reference type adds the base URL of the current request,
        // and the domain URL below already carries the language prefix (/ru/ru/... otherwise).
        $domainUrl = $this->salesChannelDomainUrl($context);
        if ($domainUrl === null) {
            return [];
        }

        $urls = [];
        $languageId = $context->getLanguageId();
        $yarns = $this->findSourceYarnsWithGauge($context->getSalesChannelId(), $languageId);
        if ($yarns !== []) {
            $criteria = new Criteria(array_column($yarns, 'id'));
            // The slug comes from the system-language product, exactly as
            // YarnSubstituteController::canonicalSlug() builds it, otherwise a translated name would
            // publish an address that 301s to the canonical one. The verdict comes from the loader the
            // page uses: the page is noindex,follow for a language where it finds nothing.
            $systemProducts = $this->productRepository->search($criteria, Context::createDefaultContext())->getEntities();
            $slugs = [];
            foreach ($yarns as $row) {
                $yarn = $systemProducts->get((string) $row['id']);
                $slugs[(string) $row['id']] = $yarn === null ? '' : YarnGuideSlug::fromProduct($yarn);
            }
            // One query for all addresses: a single lookup scans every product name and took 6 s
            // on live data, twice per yarn. The verdicts also land in the resolver cache that
            // sourceLoader->load() reads below.
            $lineBySlug = $this->sourceResolver->resolveProductIds(array_values(array_filter($slugs)), $languageId);
            $urls = $this->matcher->withSharedPool(fn (): array => $this->sourceLoader->withFallbackBatch(array_column($yarns, 'id'), function () use ($yarns, $slugs, $lineBySlug, $context, $languageId, $domainUrl): array {
                $urls = [];
                foreach ($yarns as $row) {
                    $slug = $slugs[(string) $row['id']] ?? '';
                    if ($slug === '') {
                        continue;
                    }
                    if (($lineBySlug[$slug] ?? null) !== (string) $row['id']) {
                        continue;
                    }

                    $verificationKey = $context->getSalesChannelId() . ':' . $languageId . ':' . $row['id'];
                    $verified = $this->verifiedYarns[$verificationKey] ?? null;
                    if ($verified === null) {
                        $yarn = $this->sourceLoader->load($slug, $context);
                        // Same gates as the guide page, over a pool read once per pass.
                        $verified = $yarn !== null && $this->matcher->hasSubstitutes($yarn);
                        $this->verifiedYarns[$verificationKey] = $verified;
                    }
                    if (!$verified) {
                        continue;
                    }

                    $path = $this->router->generate(
                        self::GUIDE_ROUTE,
                        ['yarnSlug' => $slug],
                        Router::PATH_INFO
                    );
                    $url = $domainUrl . '/' . ltrim($path, '/');
                    $urls[$url] = $url;
                }

                return $urls;
            }));
        }

        foreach ($this->externalAlternatives->slugs() as $slug) {
            if ($slug === '') {
                continue;
            }
            $external = $this->externalAlternatives->findBySlug($slug);
            if ($external === null || !ExternalYarnAlternativesRegistry::localizedContent(
                $external,
                $context->getLanguageInfo()->localeCode
            )['indexable']) {
                continue;
            }
            $path = $this->router->generate(
                self::GUIDE_ROUTE,
                ['yarnSlug' => $slug],
                Router::PATH_INFO
            );
            $url = $domainUrl . '/' . ltrim($path, '/');
            $urls[$url] = $url;
        }

        return array_values($urls);
    }

    /**
     * Add the single-size pages used by product-text links. The same table
     * drives the controller and link factory, so stale options cannot invent a
     * sitemap URL. Ranges remain crawlable from their exact internal links but
     * are deliberately not multiplied into a combinatorial sitemap.
     *
     * @return list<string>
     */
    private function buildNeedleSizeUrls(SalesChannelContext $context): array
    {
        // The needle pages are Russian only (noindex elsewhere), so only the ru-RU sitemap lists them.
        if ($context->getLanguageInfo()->localeCode !== self::RUSSIAN_LOCALE) {
            return [];
        }

        $domainUrl = $this->salesChannelDomainUrl($context);
        if ($domainUrl === null) {
            return [];
        }

        // The table is a build artifact that may legitimately be absent; check
        // with is_file/is_readable (both warning-free) instead of letting
        // file_get_contents raise an E_WARNING on a missing file, which the
        // error handler promotes to an ErrorException during sitemap
        // generation (EU-R) and kills the whole guide-URL append.
        $tableFile = $this->needleTableFile;
        if (!\is_file($tableFile) || !\is_readable($tableFile)) {
            $this->logger->warning('hollywool.sitemap.needles.table_missing');

            return [];
        }

        $raw = \file_get_contents($tableFile);
        if ($raw === false) {
            $this->logger->warning('hollywool.sitemap.needles.table_unreadable');

            return [];
        }

        try {
            $table = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->logger->warning('hollywool.sitemap.needles.invalid_table');

            return [];
        }
        $sizes = $table['size_mm'] ?? null;
        $kindBases = $table['kind_base'] ?? null;
        if (!is_array($sizes) || !is_array($kindBases)) {
            return [];
        }

        $urls = [];
        foreach (self::NEEDLE_KIND_SLUGS as $kind => $kindSlug) {
            $categoryId = $this->needleCategoryResolver->resolve((string) ($kindBases[$kind] ?? ''), $context);
            if ($categoryId === null) {
                continue;
            }
            foreach ($sizes as $sizeMm => $sizeIds) {
                if (!is_numeric((string) $sizeMm) || !is_array($sizeIds)) {
                    continue;
                }
                if (!$this->hasNeedleSizeProducts($categoryId, $sizeIds, $context)) {
                    continue;
                }
                $path = $this->router->generate(
                    self::NEEDLE_SIZE_ROUTE,
                    ['kindSlug' => $kindSlug, 'sizeMm' => (string) $sizeMm],
                    Router::PATH_INFO,
                );
                $url = $domainUrl . '/' . ltrim($path, '/');
                $urls[$url] = $url;
            }
        }

        return array_values($urls);
    }

    /**
     * @param list<mixed> $sizeIds
     */
    private function hasNeedleSizeProducts(string $categoryId, array $sizeIds, SalesChannelContext $context): bool
    {
        $params = [
            'categoryId' => $categoryId,
            'salesChannelId' => $context->getSalesChannelId(),
            'versionId' => Defaults::LIVE_VERSION,
        ];
        $types = [
            'categoryId' => ParameterType::STRING,
            'salesChannelId' => ParameterType::STRING,
            'versionId' => ParameterType::STRING,
        ];
        $optionPlaceholders = [];
        $optionIndex = 0;
        foreach ($sizeIds as $sizeId) {
            if (!is_string($sizeId) || preg_match('/^[a-f0-9]{32}$/i', $sizeId) !== 1) {
                continue;
            }
            $name = 'size' . $optionIndex++;
            $optionPlaceholders[] = 'UNHEX(:' . $name . ')';
            $params[$name] = $sizeId;
            $types[$name] = ParameterType::STRING;
        }
        if ($optionPlaceholders === []) {
            return false;
        }

        $found = $this->connection->fetchOne(
            'SELECT 1
               FROM product p
               INNER JOIN product_property pp
                  ON pp.product_id = p.id
                 AND pp.product_version_id = p.version_id
               INNER JOIN product_visibility pv
                  ON pv.product_id = p.id
                 AND pv.product_version_id = p.version_id
                 AND pv.sales_channel_id = UNHEX(:salesChannelId)
              WHERE p.version_id = UNHEX(:versionId)
                AND p.active = 1
                AND pv.visibility >= 30
                AND pp.property_group_option_id IN (' . implode(', ', $optionPlaceholders) . ')
                AND EXISTS (
                    SELECT 1
                      FROM product_category_tree pct
                     WHERE pct.product_id = p.id
                       AND pct.product_version_id = p.version_id
                       AND pct.category_id = UNHEX(:categoryId)
                )
              LIMIT 1',
            $params,
            $types,
        );

        return $found !== false && $found !== null;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function findSourceYarnsWithGauge(string $salesChannelId, string $languageId): array
    {
        // A source may be unavailable; the matcher later requires an in-stock substitute.
        // Only structural constraints here: gauge can come from system parent, variants or
        // property groups. The shared page loader and matcher make the final decision.
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
SELECT
    LOWER(HEX(p.id)) AS id,
    pmd.name AS name
FROM product p
LEFT JOIN product_translation pt
    ON pt.product_id = p.id
    AND pt.product_version_id = p.version_id
    AND pt.language_id = :languageId
LEFT JOIN product_translation pmd
    ON pmd.product_id = p.id
    AND pmd.product_version_id = p.version_id
    AND pmd.language_id = :fallbackLanguageId
WHERE p.version_id = :versionId
  AND p.active = 1
  AND p.parent_id IS NULL
  AND EXISTS (
      SELECT 1 FROM product_category_tree pct
      WHERE pct.product_id = p.id
        AND pct.product_version_id = p.version_id
        AND pct.category_id = UNHEX(:yarnCategoryId)
  )
ORDER BY name ASC
SQL,
            [
                'languageId' => Uuid::fromHexToBytes($languageId),
                'fallbackLanguageId' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
                'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'yarnCategoryId' => self::YARN_CATEGORY_ID,
            ],
            [
                'languageId' => ParameterType::BINARY,
                'fallbackLanguageId' => ParameterType::BINARY,
                'versionId' => ParameterType::BINARY,
                'yarnCategoryId' => ParameterType::STRING,
            ]
        );

        $yarns = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $id = trim((string) ($row['id'] ?? ''));
            if ($id !== '' && $name !== '') {
                $yarns[] = ['id' => $id, 'name' => $name];
            }
        }

        return $yarns;
    }

    /**
     * @param list<string> $urls
     */
    private function appendUrlsToFile(string $file, array $urls): int
    {
        $compressed = file_get_contents($file);
        if ($compressed === false) {
            $this->logger->warning('hollywool.sitemap.guides.read_failed', ['file' => $file]);

            return 0;
        }

        $xml = gzdecode($compressed);
        if ($xml === false) {
            $this->logger->warning('hollywool.sitemap.guides.decode_failed', ['file' => $file]);

            return 0;
        }
        $xml = $this->removeGuideEntries((string) $xml);

        $entries = [];
        foreach ($urls as $url) {
            $loc = htmlspecialchars($url, ENT_XML1);
            $entries[] = "  <url><loc>{$loc}</loc><changefreq>weekly</changefreq><priority>0.6</priority></url>";
        }

        // Insert before the closing </urlset>.
        $block = implode("\n", $entries) . "\n";
        $inserted = preg_replace('/<\/urlset>\s*$/', $block . '</urlset>', (string) $xml, 1, $count);
        if ($count === 0 || $inserted === null) {
            $this->logger->warning('hollywool.sitemap.guides.no_urlset_close', ['file' => $file]);

            return 0;
        }

        $encoded = gzencode($inserted);
        if ($encoded === false) {
            $this->logger->warning('hollywool.sitemap.guides.encode_failed', ['file' => $file]);

            return 0;
        }

        file_put_contents($file, $encoded);

        return count($urls);
    }

    private function removeGuideEntries(string $xml): string
    {
        return preg_replace(
            '#\s*<url>\s*<loc>[^<]*/(?:Guides/Yarn-Substitutes/|needle-size/)[^<]*</loc>.*?</url>#si',
            '',
            $xml
        ) ?? $xml;
    }

    private function salesChannelDomainUrl(SalesChannelContext $context): ?string
    {
        $fallback = null;
        foreach ($context->getSalesChannel()->getDomains() as $domain) {
            if ($domain->getLanguageId() !== $context->getLanguageId()) {
                continue;
            }

            $url = rtrim($domain->getUrl(), '/');
            if (str_starts_with($url, 'https://')) {
                return $url;
            }
            $fallback ??= $url;
        }

        return $fallback;
    }

}
