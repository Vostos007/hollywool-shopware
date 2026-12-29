<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\YarnSubstitute;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Shopware\Core\Defaults;

/**
 * Resolves a guide slug to the product it describes.
 *
 * The guide controller and the guide sitemap both go through here: a slug the
 * controller cannot resolve answers 404, so the sitemap must not publish it.
 * Every OTHER outbound guide link (hub cards, buy-widget, product description)
 * goes through here too - publish only what resolves back (SEO P1, audit 12.11).
 */
final class YarnGuideSourceResolver
{
    private const CACHE_PREFIX = 'hw.yarn-guide-resolve.v2.';
    private const CACHE_TTL = 86400;
    private const CACHE_TAGS = ['hw-yarn-subs-all', 'hw-yarn-guide-slug-all'];

    public function __construct(
        private readonly Connection $connection,
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
    }

    /**
     * Single-address frontend of resolveProductIds().
     */
    public function resolveProductId(string $yarnSlug, string $languageId): ?string
    {
        return $this->resolveProductIds([$yarnSlug], $languageId)[$yarnSlug] ?? null;
    }

    /**
     * Batch form of resolveProductId() for pages that publish many guide links
     * at once (the hub): the same verdict per slug, a fixed number of queries
     * instead of several per yarn. Parity with the origin/main single form is pinned by the oracle
     * in tests/shopware/yarn_guide_slug_roundtrip_runtime.php.
     *
     * 1. A seo_url row (even a stale one) wins for its slug, as the single form
     *    always did with LIMIT 1: the first row wins, later rows cannot override.
     *    The row's foreign key is lifted to its yarn LINE - the LEFT JOIN maps a
     *    variant to its parent, the way load() maps it when the guide renders -
     *    so a SEO address pointing at a variant of the same line still
     *    round-trips instead of hiding the guide (review P1, pass 3). A stale
     *    row whose product is gone keeps its raw key, like the single form.
     *    Every input probes its own raw lowercase form plus the slash form,
     *    exactly the two values the single WHERE compared, and inputs that
     *    differ only by case share one verdict - one address, one answer.
     * 2. Fall back to an exact product number or normalized display-name alias.
     *    The projection carries BOTH keys per row (number + normalized name) and
     *    a row satisfies an input through either of them, exactly like the old
     *    single-slug WHERE did: a product found by its number (its name spells a
     *    different slug) must still resolve, or an address that used to answer
     *    200 goes 404.
     *    Two collisions broke this for indexed sitemap URLs (google-growth-20260818/p01):
     *    a Cyrillic translation ("Rowan брошюра – Alpaca Classic") normalizes to the
     *    same Latin slug as the yarn itself because the regexp drops non-[a-z0-9], and
     *    colourway children repeat the parent name verbatim. So: translations are
     *    limited to the channel + system language, and rows collapse to their
     *    PARENT line before uniqueness is decided. A slug resolving to two different
     *    parents is still ambiguous and still 404s - on purpose.
     *
     * @param list<string> $yarnSlugs
     * @return array<string, string|null> input slug => yarn line id, null when the guide route 404s
     */
    public function resolveProductIds(array $yarnSlugs, string $languageId): array
    {
        $result = [];
        /** @var array<string, list<string>> $pending lowercase slug => inputs still waiting for a verdict */
        $pending = [];
        foreach ($yarnSlugs as $yarnSlug) {
            if ($yarnSlug === '' || isset($result[$yarnSlug])) {
                continue;
            }
            // MySQL LOWER() drops the case of non-ASCII too (Ü→ü); PHP
            // strtolower is ASCII-only, so "MÜLLER" would probe "mÜller" and
            // miss a stored "müller" the single form used to match (pass 4).
            $result[$yarnSlug] = null;
            $pending[mb_strtolower($yarnSlug, 'UTF-8')][] = $yarnSlug;
        }
        if ($pending === []) {
            return $result;
        }

        // Serve cached verdicts first; only query MariaDB for cache misses.
        $missedSlugs = [];
        if ($this->cache !== null) {
            foreach ($pending as $slug => $inputs) {
                $cacheKey = self::CACHE_PREFIX . $languageId . '.' . sha1((string) $slug);
                $item = $this->cache->getItem($cacheKey);
                if ($item->isHit() && \is_array($cached = $item->get()) && \array_key_exists('id', $cached)) {
                    $cachedId = \is_string($cached['id']) && $cached['id'] !== '' ? $cached['id'] : null;
                    foreach ($inputs as $input) {
                        $result[$input] = $cachedId;
                    }
                    unset($pending[$slug]);
                } else {
                    $missedSlugs[$slug] = $inputs;
                }
            }
            if ($pending === []) {
                return $result;
            }
        } else {
            $missedSlugs = $pending;
        }

        // The two probes of the single WHERE: the raw lowercase form and the
        // slash form. A stored "yarn-f/" belongs to every input that probed it
        // - "yarn-f" and "yarn-f/" alike - so the lists merge, they do not
        // overwrite each other.
        $pathInputs = [];
        foreach ($pending as $slug => $inputs) {
            $pathInputs[$slug] = array_merge($pathInputs[$slug] ?? [], $inputs);
            $slash = $slug . '/';
            $pathInputs[$slash] = array_merge($pathInputs[$slash] ?? [], $inputs);
        }
        $seoRows = $this->fetchSeoRows(array_keys($pathInputs));
        foreach ($seoRows as $row) {
            $productId = (string) ($row['product_id'] ?? '');
            foreach ($pathInputs[(string) ($row['path_info'] ?? '')] ?? [] as $input) {
                if ($productId !== '' && $result[$input] === null) {
                    $result[$input] = $productId;
                }
            }
        }
        foreach ($pending as $slug => $inputs) {
            if ($result[$inputs[0]] !== null) {
                unset($pending[$slug]);
            }
        }

        if ($pending !== []) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT LOWER(p.product_number) AS product_number,
                        LOWER(TRIM(BOTH "-" FROM REGEXP_REPLACE(LOWER(pt.name), "[^a-z0-9]+", "-"))) AS slug,
                        LOWER(HEX(COALESCE(p.parent_id, p.id))) AS product_id
                 FROM product p
                 LEFT JOIN product_translation pt
                   ON p.id = pt.product_id AND pt.product_version_id = p.version_id
                  AND pt.language_id IN (UNHEX(:langId), UNHEX(:systemLangId))
                 WHERE (LOWER(p.product_number) IN (:slugs)
                        OR LOWER(TRIM(BOTH "-" FROM REGEXP_REPLACE(LOWER(pt.name), "[^a-z0-9]+", "-"))) IN (:slugs))
                   AND p.active = 1 AND p.version_id = UNHEX(:versionId)',
                [
                    'slugs' => array_keys($pending),
                    'langId' => $languageId,
                    'systemLangId' => Defaults::LANGUAGE_SYSTEM,
                    'versionId' => Defaults::LIVE_VERSION,
                ],
                ['slugs' => ArrayParameterType::STRING],
            );
            $bySlug = [];
            foreach ($rows as $row) {
                $productId = (string) ($row['product_id'] ?? '');
                if ($productId === '') {
                    continue;
                }
                foreach (['product_number', 'slug'] as $key) {
                    // Same reason as the pending keys: the row values come out
                    // of MySQL LOWER(), which lowercases Unicode as well.
                    $match = mb_strtolower((string) ($row[$key] ?? ''), 'UTF-8');
                    if ($match !== '' && isset($pending[$match])) {
                        $bySlug[$match][$productId] = true;
                    }
                }
            }
            foreach ($pending as $slug => $inputs) {
                $productIds = array_keys($bySlug[$slug] ?? []);
                if (\count($productIds) === 1) {
                    foreach ($inputs as $input) {
                        $result[$input] = $productIds[0];
                    }
                }
            }
        }

        if ($this->cache !== null) {
            foreach ($missedSlugs as $slug => $inputs) {
                $verdict = $result[$inputs[0]] ?? null;
                $cacheKey = self::CACHE_PREFIX . $languageId . '.' . sha1((string) $slug);
                $item = $this->cache->getItem($cacheKey);
                $item->set(['id' => $verdict]);
                $item->expiresAfter(self::CACHE_TTL);
                if (\method_exists($item, 'tag')) {
                    $item->tag(self::CACHE_TAGS);
                }
                $this->cache->save($item);
            }
        }

        return $result;
    }

    /**
     * Seeks the existing uniq.seo_url.seo_path_info index (language, channel,
     * path) instead of lowercasing every seo_url row. Every scope that exists is
     * read from the table, so the verdict is not narrowed to the current
     * storefront. The column collation ignores case, so the bare path predicate
     * finds every row LOWER() did; the caller maps rows to slugs exactly. Two
     * queries on purpose: joined into one, MariaDB drops the index (7 s live).
     *
     * @param list<string> $paths
     * @return list<array<string, mixed>>
     */
    private function fetchSeoRows(array $paths): array
    {
        $scopes = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT language_id, sales_channel_id FROM seo_url',
        );
        if ($scopes === []) {
            return [];
        }

        $params = ['paths' => $paths, 'versionId' => Defaults::LIVE_VERSION];
        $conditions = [];
        foreach ($scopes as $i => $scope) {
            $params['language' . $i] = bin2hex($scope['language_id']);
            $channel = 's.sales_channel_id IS NULL';
            if ($scope['sales_channel_id'] !== null) {
                $params['channel' . $i] = bin2hex($scope['sales_channel_id']);
                $channel = 's.sales_channel_id = UNHEX(:channel' . $i . ')';
            }
            $conditions[] = '(s.language_id = UNHEX(:language' . $i . ') AND ' . $channel . ')';
        }

        // ORDER BY: the first row wins, so a batch and a single lookup must see one order.
        return $this->connection->fetchAllAssociative(
            'SELECT LOWER(s.seo_path_info) AS path_info,
                    LOWER(HEX(COALESCE(p.parent_id, p.id, s.foreign_key))) AS product_id
             FROM seo_url s
             LEFT JOIN product p ON p.id = s.foreign_key AND p.version_id = UNHEX(:versionId)
             WHERE s.seo_path_info IN (:paths)
               AND (' . implode(' OR ', $conditions) . ')
               AND s.route_name = "frontend.detail.page" AND s.is_deleted = 0
             ORDER BY s.id',
            $params,
            ['paths' => ArrayParameterType::STRING],
        );
    }
}
