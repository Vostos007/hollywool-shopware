<?php declare(strict_types=1);

/**
 * Runtime harness for the guide-slug round-trip (SEO P1, audit 12.11).
 *
 * Executes the REAL YarnGuideSlug, YarnGuideSourceResolver and
 * YarnGuideSourceLoader against canned tables, so the batch resolver
 * semantics and the "publish only what resolves back" contract are proven
 * on the code that ships, not on a copy of it. The old single-slug algorithm
 * from origin/main runs here as the ORACLE: the new batch and single forms
 * must give every input the verdict the old resolver gave (lifted to the
 * yarn line the guide route would render).
 */

namespace Doctrine\DBAL {
    class ArrayParameterType {
        public const STRING = 102;
        public const BINARY = 116;
    }

    class Connection {
        /** @var list<array{name: string, number: string, parent: ?string, active: bool, id: string}> */
        public array $products = [];
        /** @var array<string, string> lower path (with optional trailing slash) => raw product id */
        public array $seoUrls = [];
        /** @var list<array{id: int, path: string, productId: string, languageId: string, channelId: ?string}> */
        public array $scopedSeoUrls = [];
        public int $seoQueries = 0;
        public int $scopeQueries = 0;
        public int $unindexedSeoQueries = 0;
        public int $fallbackQueries = 0;

        public function fetchAllAssociative(string $sql, array $params = [], array $types = []): array {
            if (\str_contains($sql, 'SELECT DISTINCT language_id, sales_channel_id FROM seo_url')) {
                ++$this->scopeQueries;
                $scopes = [];
                foreach ($this->seoRows() as $row) {
                    $scopes[$row['languageId'] . ':' . $row['channelId']] = [
                        'language_id' => hex2bin($row['languageId']),
                        'sales_channel_id' => $row['channelId'] === null ? null : hex2bin($row['channelId']),
                    ];
                }
                return array_values($scopes);
            }
            if (\str_contains($sql, 'seo_url')) {
                ++$this->seoQueries;
                $wanted = array_map(self::seoCollationKey(...), (array) ($params['paths'] ?? []));
                // Mirror the real SELECT: only the lineage join projection lifts a
                // seo row's foreign key to its parent line; without the join the
                // raw key comes back, exactly as the SQL asks.
                $lift = \str_contains($sql, 'COALESCE(p.parent_id');
                // uniq.seo_url.seo_path_info is only seekable with the bare path
                // column AND both leading keys; anything else reads the whole table.
                $scopes = [];
                for ($i = 0; isset($params['language' . $i]); ++$i) {
                    $channel = $params['channel' . $i] ?? null;
                    $predicate = '(s.language_id = UNHEX(:language' . $i . ') AND '
                        . ($channel === null ? 's.sales_channel_id IS NULL)' : 's.sales_channel_id = UNHEX(:channel' . $i . '))');
                    if (\str_contains($sql, $predicate)) {
                        $scopes[] = $params['language' . $i] . ':' . $channel;
                    }
                }
                $indexed = $scopes !== [] && \str_contains($sql, 'WHERE s.seo_path_info IN (:paths)');
                if (!$indexed) {
                    ++$this->unindexedSeoQueries;
                }
                $found = $this->seoRows();
                // Without ORDER BY the database hands rows out in index order.
                $byId = \str_contains($sql, 'ORDER BY s.id');
                usort($found, static fn (array $x, array $y): int => $byId
                    ? $x['id'] <=> $y['id']
                    : [$x['languageId'], $x['channelId'], $x['path']] <=> [$y['languageId'], $y['channelId'], $y['path']]);
                $rows = [];
                foreach ($found as $row) {
                    if ($indexed && !\in_array($row['languageId'] . ':' . $row['channelId'], $scopes, true)) {
                        continue;
                    }
                    if (\in_array(self::seoCollationKey($row['path']), $wanted, true)) {
                        $rows[] = ['path_info' => self::sqlLower($row['path']), 'product_id' => $lift ? $this->lineOf($row['productId']) : $row['productId']];
                    }
                }
                return $rows;
            }

            ++$this->fallbackQueries;
            $wanted = array_map(self::sqlLower(...), (array) ($params['slugs'] ?? []));
            $rows = [];
            foreach ($this->products as $product) {
                if (!$product['active']) {
                    continue;
                }
                $collapsed = $product['parent'] ?? $product['id'];
                $number = self::sqlLower($product['number']);
                $slug = self::normalize($product['name']);
                // Mirrors the resolver fallback exactly: one row per product that
                // satisfies the WHERE (number OR normalized name in :slugs), with
                // the projection the real SELECT returns - the row is NOT re-keyed
                // to whichever input it matched (that hid the number-match bug).
                if (\in_array($number, $wanted, true) || \in_array($slug, $wanted, true)) {
                    $rows[] = ['product_number' => $number, 'slug' => $slug, 'product_id' => $collapsed];
                }
            }
            return $rows;
        }

        /** Scoped rows plus the flat seoUrls map (one channel-neutral scope). */
        private function seoRows(): array {
            $rows = $this->scopedSeoUrls;
            $id = 1000;
            foreach ($this->seoUrls as $path => $productId) {
                $rows[] = ['id' => $id++, 'path' => (string) $path, 'productId' => (string) $productId,
                    'languageId' => str_repeat('11', 16), 'channelId' => null];
            }
            return $rows;
        }

        /**
         * utf8mb4_unicode_ci returns more rows than the exact mapping accepts
         * (accents, trailing spaces); the resolver has to reject them itself.
         */
        private static function seoCollationKey(string $path): string {
            return strtr(rtrim(self::sqlLower($path), ' '), ['ü' => 'u', 'é' => 'e']);
        }

        /** Old single-slug seo probe: first matching row, raw foreign key, no product join. */
        public function fetchOne(string $sql, array $params = [], array $types = []): mixed {
            if (!\str_contains($sql, 'seo_url')) {
                throw new \RuntimeException('stub fetchOne only implements the seo_url SELECT, got: ' . $sql);
            }
            $slug = self::sqlLower((string) ($params['slug'] ?? ''));
            $slugSlash = self::sqlLower((string) ($params['slugSlash'] ?? '/'));
            foreach ($this->seoUrls as $path => $productId) {
                $lower = self::sqlLower((string) $path);
                if ($lower === $slug || $lower === $slugSlash) {
                    return (string) $productId;
                }
            }
            return false;
        }

        /** Old single-slug fallback probe: DISTINCT parent-collapsed ids, LIMIT 3. */
        public function fetchFirstColumn(string $sql, array $params = [], array $types = []): array {
            $slug = self::sqlLower((string) ($params['slug'] ?? ''));
            $ids = [];
            foreach ($this->products as $product) {
                if (!$product['active']) {
                    continue;
                }
                if (self::sqlLower($product['number']) !== $slug && self::normalize($product['name']) !== $slug) {
                    continue;
                }
                $collapsed = $product['parent'] ?? $product['id'];
                if (!\in_array($collapsed, $ids, true)) {
                    $ids[] = $collapsed;
                }
            }
            return \array_slice($ids, 0, 3);
        }

        /**
         * The live-version product join projection: COALESCE(p.parent_id, p.id,
         * s.foreign_key). A seo row on a VARIANT lifts to its parent line; a
         * stale row whose product is gone stays raw, like the SQL does.
         */
        public function lineOf(string $id): string {
            foreach ($this->products as $product) {
                if ($product['id'] === $id) {
                    return $product['parent'] ?? $product['id'];
                }
            }
            return $id;
        }

        private static function normalize(string $name): string {
            return trim((string) preg_replace('/[^a-z0-9]+/', '-', self::sqlLower($name)), '-');
        }

        /**
         * MySQL LOWER() on utf8mb4 columns is Unicode-aware: Ü→ü, É→é. PHP
         * strtolower only lowers ASCII, so the stub must use mb_strtolower to
         * behave like the database the real SQL runs on (review pass 4).
         */
        private static function sqlLower(string $value): string {
            return mb_strtolower($value, 'UTF-8');
        }
    }
}

namespace Shopware\Core {
    class Defaults {
        public const LANGUAGE_SYSTEM = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
        public const LIVE_VERSION = '0fa91ce3e96a4bc2be4bd9ce752c3425';
    }
}

namespace Shopware\Core\Framework {
    class Context {
        public function __construct(private string $languageId = 'en') {}
        public function getLanguageId(): string { return $this->languageId; }
        public static function createDefaultContext(): self { return new self(); }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer {
    class EntityRepository {
        /** @var array<string, ?object> product id => entity (or null when absent) */
        public array $byId = [];

        public function search(\Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $criteria, \Shopware\Core\Framework\Context $context): EntitySearchResult {
            $first = null;
            foreach ($criteria->ids as $id) {
                $first = $this->byId[$id] ?? null;
                break;
            }
            return new EntitySearchResult($first);
        }
    }

    class EntitySearchResult {
        public function __construct(private ?object $first) {}
        public function first(): ?object { return $this->first; }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {
        /** @var list<string> */
        public array $ids;
        /** @param list<string> $ids */
        public function __construct(array $ids = []) { $this->ids = $ids; }
    }
}

namespace Shopware\Core\Content\Product {
    class ProductEntity {
        /** @param array<string, mixed> $translated */
        public function __construct(
            private string $id,
            private string $name,
            private ?string $parentId = null,
            private array $translated = [],
        ) {}

        public function getId(): string { return $this->id; }
        public function getName(): string { return $this->name; }
        public function getParentId(): ?string { return $this->parentId; }
        /** @return array<string, mixed> */
        public function getTranslated(): array { return $this->translated; }
        /** @param array<string, mixed> $translated */
        public function setTranslated(array $translated): void { $this->translated = $translated; }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel {
    class SalesChannelProductEntity extends \Shopware\Core\Content\Product\ProductEntity {}
}

namespace Shopware\Core\System\SalesChannel\Entity {
    class SalesChannelRepository {}
}

namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext {
        public function __construct(private \Shopware\Core\Framework\Context $context) {}
        public function getContext(): \Shopware\Core\Framework\Context { return $this->context; }
    }
}

namespace Shopware\Storefront\Controller {
    // Minimal stand-in for the Shopware core parent. Enough to LOAD and
    // CONSTRUCT the real controller class offline; rendering stays untested
    // here because it needs the full storefront stack.
    class StorefrontController {}
}

namespace Shopware\Storefront\Page {
    interface GenericPageLoaderInterface {}
}

namespace Psr\Cache {
    interface CacheItemInterface {
        public function getKey(): string;
        public function get(): mixed;
        public function isHit(): bool;
        public function set(mixed $value): static;
        public function expiresAt(?\DateTimeInterface $expiration): static;
        public function expiresAfter(\DateInterval|int|null $time): static;
    }
    interface CacheItemPoolInterface {
        public function getItem(string $key): CacheItemInterface;
        public function getItems(array $keys = []): iterable;
        public function hasItem(string $key): bool;
        public function clear(): bool;
        public function deleteItem(string $key): bool;
        public function deleteItems(array $keys): bool;
        public function save(CacheItemInterface $item): bool;
        public function saveDeferred(CacheItemInterface $item): bool;
        public function commit(): bool;
    }
}

namespace Symfony\Contracts\Translation {
    interface TranslatorInterface {}
}

namespace Hollywool\Perf\Storefront\YarnSubstitute {
    use Doctrine\DBAL\Connection;
    use Shopware\Core\Defaults;

    // tests/shopware -> repo root is two levels up
    require __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnGuideSlug.php';
    require __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php';
    require __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnGuideSourceResolver.php';
    require __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnGuideSourceLoader.php';
    require __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/ExternalYarnAlternativesRegistry.php';

    /**
     * ORACLE: verbatim copy of YarnGuideSourceResolver from origin/main
     * (77e4fd575ad3c09dbc112546ddab5679182c5e29). Only the class name is
     * changed so it can run beside the new resolver against the same canned
     * tables; method body, SQL and control flow are untouched so the parity
     * test compares against the algorithm that actually served traffic.
     */
    final class YarnGuideSourceResolverOracle
    {
        public function __construct(private readonly Connection $connection)
        {
        }

        public function resolveProductId(string $yarnSlug, string $languageId): ?string
        {
            // 1. Try resolving via DBAL from seo_url table
            $productId = $this->connection->fetchOne(
                'SELECT LOWER(HEX(foreign_key)) FROM seo_url WHERE (LOWER(seo_path_info) = LOWER(:slug) OR LOWER(seo_path_info) = LOWER(:slugSlash)) AND route_name = "frontend.detail.page" AND is_deleted = 0 LIMIT 1',
                ['slug' => $yarnSlug, 'slugSlash' => $yarnSlug . '/']
            );

            // 2. Fall back to an exact product number or normalized display-name alias.
            // Two collisions broke this for indexed sitemap URLs (google-growth-20260818/p01):
            // a Cyrillic translation ("Rowan брошюра – Alpaca Classic") normalizes to the
            // same Latin slug as the yarn itself because the regexp drops non-[a-z0-9], and
            // colourway children repeat the parent name verbatim. So: translations are
            // limited to the channel + system language, and rows collapse to their
            // PARENT line before uniqueness is decided. A slug resolving to two different
            // parents is still ambiguous and still 404s - on purpose.
            if (!$productId) {
                $productIds = $this->connection->fetchFirstColumn(
                    'SELECT DISTINCT LOWER(HEX(COALESCE(p.parent_id, p.id))) FROM product p LEFT JOIN product_translation pt ON p.id = pt.product_id AND pt.product_version_id = p.version_id AND pt.language_id IN (UNHEX(:langId), UNHEX(:systemLangId)) WHERE (LOWER(p.product_number) = LOWER(:slug) OR LOWER(TRIM(BOTH "-" FROM REGEXP_REPLACE(LOWER(pt.name), "[^a-z0-9]+", "-"))) = LOWER(:slug)) AND p.active = 1 AND p.version_id = UNHEX("0fa91ce3e96a4bc2be4bd9ce752c3425") LIMIT 3',
                    [
                        'slug' => $yarnSlug,
                        'langId' => $languageId,
                        'systemLangId' => Defaults::LANGUAGE_SYSTEM,
                    ]
                );
                $productIds = array_values(array_unique(array_filter($productIds)));
                $productId = \count($productIds) === 1 ? $productIds[0] : null;
            }

            return \is_string($productId) && $productId !== '' ? $productId : null;
        }
    }
}

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceLoader;
    use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceResolver;
    use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceResolverOracle;
    use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;
    use Hollywool\Perf\Storefront\YarnSubstitute\ExternalYarnAlternativesRegistry;
    use Hollywool\Perf\Storefront\Controller\YarnSubstituteController;
    use Shopware\Core\Content\Product\ProductEntity;
    use Shopware\Core\Framework\Context;
    use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
    use Shopware\Storefront\Controller\StorefrontController;
    use Shopware\Storefront\Page\GenericPageLoaderInterface;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;
    use Symfony\Contracts\Translation\TranslatorInterface;

    function cannedConnection(): Connection {
        $connection = new Connection();
        $connection->products = [
            ['name' => 'Yarn A', 'number' => 'num-a', 'parent' => null, 'active' => true, 'id' => 'aa'],
            ['name' => 'Yarn Var', 'number' => 'v1', 'parent' => 'vv-parent', 'active' => true, 'id' => 'vv1'],
            ['name' => 'Yarn Var', 'number' => 'v2', 'parent' => 'vv-parent', 'active' => true, 'id' => 'vv2'],
            ['name' => 'Yarn C', 'number' => 'c1', 'parent' => null, 'active' => true, 'id' => 'cc1'],
            ['name' => 'Yarn C', 'number' => 'c2', 'parent' => null, 'active' => true, 'id' => 'cc2'],
            ['name' => 'Yarn D', 'number' => 'd1', 'parent' => null, 'active' => false, 'id' => 'dd1'],
            ['name' => 'Yarn E', 'number' => 'e1', 'parent' => null, 'active' => true, 'id' => 'ee-name'],
            ['name' => 'Whatever', 'number' => 'num-x', 'parent' => null, 'active' => true, 'id' => 'xx'],
            // Cross-key collision: the number of nc1 equals the normalized NAME of
            // nc2 (two different parents) - the old single form 404'd this on purpose.
            ['name' => 'Num Coll', 'number' => 'nc', 'parent' => null, 'active' => true, 'id' => 'nc1'],
            ['name' => 'nc', 'number' => 'zz', 'parent' => null, 'active' => true, 'id' => 'nc2'],
        ];
        $connection->seoUrls = [
            'yarn-e' => 'ee-seo',
            'yarn-f/' => 'ff',
        ];
        return $connection;
    }

    function buildLoader(Connection $connection, EntityRepository $adminRepository): YarnGuideSourceLoader {
        return new YarnGuideSourceLoader(
            $connection,
            new \Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository(),
            new YarnSubstituteMatcher(new EntityRepository(), $connection),
            $adminRepository,
            new YarnGuideSourceResolver($connection),
        );
    }

    $scenario = $argv[1] ?? '';

    if ($scenario === 'resolver-matrix') {
        $resolver = new YarnGuideSourceResolver(cannedConnection());
        echo json_encode($resolver->resolveProductIds(
            ['yarn-a', 'yarn-var', 'yarn-c', 'yarn-d', 'yarn-e', 'yarn-f', 'num-x', 'nc', 'unknown'],
            'en'
        ), JSON_THROW_ON_ERROR), "\n";
        exit(0);
    }

    if ($scenario === 'resolver-single-vs-batch') {
        $resolver = new YarnGuideSourceResolver(cannedConnection());
        $slugs = ['yarn-a', 'yarn-var', 'yarn-c', 'yarn-d', 'yarn-e', 'yarn-f', 'num-x', 'nc', 'unknown'];
        $batch = $resolver->resolveProductIds($slugs, 'en');
        $equal = true;
        foreach ($slugs as $slug) {
            if ($resolver->resolveProductId($slug, 'en') !== ($batch[$slug] ?? null)) {
                $equal = false;
            }
        }
        echo json_encode(['equal' => $equal], JSON_THROW_ON_ERROR), "\n";
        exit(0);
    }

    if ($scenario === 'resolver-oracle-parity') {
        $connection = new Connection();
        $connection->products = [
            ['name' => 'Yarn Parent', 'number' => 'pn-a', 'parent' => null, 'active' => true, 'id' => 'pa'],
            ['name' => 'Yarn Parent col. Blue', 'number' => 'pn-a-b', 'parent' => 'pa', 'active' => true, 'id' => 'va1'],
            ['name' => 'Yarn B', 'number' => 'pn-b', 'parent' => null, 'active' => true, 'id' => 'pb'],
            ['name' => 'Yarn B col. Red', 'number' => 'pn-b-r', 'parent' => 'pb', 'active' => true, 'id' => 'vb1'],
            ['name' => 'Yarn Dup', 'number' => 'dup-one', 'parent' => null, 'active' => true, 'id' => 'dup1'],
            ['name' => 'Yarn Dup', 'number' => 'dup-two', 'parent' => null, 'active' => true, 'id' => 'dup2'],
            ['name' => 'Num Coll', 'number' => 'nc', 'parent' => null, 'active' => true, 'id' => 'numcol1'],
            ['name' => 'nc', 'number' => 'zz2', 'parent' => null, 'active' => true, 'id' => 'numcol2'],
            ['name' => 'Whatever', 'number' => 'num-x', 'parent' => null, 'active' => true, 'id' => 'plain'],
            // Review pass 4 (Codex P2): non-ASCII uppercase inputs. MySQL LOWER()
            // drops the case of Ü/É/Ö too, so an all-caps address or article
            // number must resolve exactly as it did on origin/main.
            ['name' => 'Müller Wool', 'number' => 'MÜ-100', 'parent' => null, 'active' => true, 'id' => 'muller'],
            ['name' => 'Été Laine', 'number' => 'ÉTÉ-7', 'parent' => null, 'active' => true, 'id' => 'ete'],
            ['name' => 'Plötulopi', 'number' => 'PLÖ-21', 'parent' => null, 'active' => true, 'id' => 'plot'],
        ];
        $connection->seoUrls = [
            'yarn-parent' => 'pa',        // seo on the parent itself
            'yarn-b' => 'vb1',            // seo on a VARIANT of line pb (review P1)
            'yarn-slash/' => 'pb',        // stored with a trailing slash
            'stale-gone' => 'zz-missing', // stale row, its product no longer exists
            'müller' => 'muller',         // umlaut path, input arrives ALL-CAPS
            'été' => 'ete',               // accented path, input arrives ALL-CAPS
            'plötulopi/' => 'plot',       // umlaut path stored with a trailing slash
        ];

        $oracle = new YarnGuideSourceResolverOracle($connection);
        $new = new YarnGuideSourceResolver($connection);

        // The matrix from the review: seo on parent, seo on variant, slash and
        // no-slash, product number, normalized name, two-parent ambiguity,
        // number==name collision, case duplicates in one batch, empty string.
        $inputs = [
            'yarn-parent', // seo on the parent
            'Yarn-Parent', // same address, different case (case duplicate in the batch)
            'yarn-b',      // seo on a variant of the same line
            'yarn-slash',  // seo stored with a slash, input without one
            'yarn-slash/', // input WITH a trailing slash
            'pn-a',        // exact product number
            'whatever',    // normalized display name
            'yarn-dup',    // two active parents share the name -> 404 on purpose
            'nc',          // number of one parent == name of another -> 404
            'stale-gone',  // stale seo wins with its raw key
            '',            // empty input
            'MÜLLER',      // seo 'müller' - MySQL LOWER matches, PHP keys must too
            'ÉTÉ',         // seo 'été'
            'PLÖTULOPI',   // seo 'plötulopi/' (umlaut AND trailing slash)
            'MÜ-100',      // product number with an uppercase umlaut
            'ÉTÉ-7',       // product number with uppercase accents
            'M-LLER-WOOL', // normalized NAME of Müller Wool, uppercased (ASCII)
            'pl-tulopi',   // normalized name of Plötulopi, ASCII control
        ];

        // The observable contract is the yarn LINE the guide route renders:
        // load() lifts a variant to its parent, so the oracle verdict is lifted
        // the same way before comparison.
        $expected = function (string $slug) use ($oracle, $connection): ?string {
            $oldRaw = $oracle->resolveProductId($slug, 'en');

            return $oldRaw === null ? null : $connection->lineOf($oldRaw);
        };

        $report = ['single' => [], 'batch' => []];
        foreach ($inputs as $slug) {
            $report['single'][$slug] = [$expected($slug), $new->resolveProductId($slug, 'en')];
        }
        $batch = $new->resolveProductIds($inputs, 'en');
        foreach ($inputs as $slug) {
            $report['batch'][$slug] = [$expected($slug), $batch[$slug] ?? null];
        }
        echo json_encode($report, JSON_THROW_ON_ERROR), "\n";
        exit(0);
    }

    if ($scenario === 'resolver-indexed-seo') {
        $connection = cannedConnection();
        $row = static fn (int $id, string $path, string $productId, string $language, ?string $channel): array => [
            'id' => $id, 'path' => $path, 'productId' => $productId,
            'languageId' => str_repeat($language, 16),
            'channelId' => $channel === null ? null : str_repeat($channel, 16),
        ];
        // For "shared" the lowest id is the LAST one in index order, and it sits
        // on the slash form while its rivals sit on the raw form.
        $connection->scopedSeoUrls = [
            $row(2, 'shared', 'second', 'ab', null),
            $row(3, 'shared', 'third', 'ab', '12'),
            $row(1, 'shared/', 'first-stale', 'cd', 'ef'),
            $row(4, 'same-line', 'vv1', 'cd', 'ef'),
            $row(5, 'same-line', 'vv2', 'ab', null),
            $row(6, 'Müller/', 'exact-accented', 'ab', '12'),
            $row(7, 'spaced ', 'trailing-space', 'cd', null),
            $row(8, 'only-global', 'global-only', 'ab', null),
        ];
        $resolver = new YarnGuideSourceResolver($connection);
        $slugs = ['shared', 'Shared', 'shared/', 'same-line', 'MÜLLER', 'muller', 'spaced', 'only-global', 'num-x'];
        $batch = $resolver->resolveProductIds($slugs, 'request-language');
        $batchQueries = [$connection->scopeQueries, $connection->seoQueries, $connection->fallbackQueries];
        $single = [];
        foreach ($slugs as $slug) {
            $single[$slug] = $resolver->resolveProductId($slug, 'request-language');
        }
        echo json_encode([
            'batch' => $batch,
            'single' => $single,
            'batchQueries' => $batchQueries,
            'unindexed' => $connection->unindexedSeoQueries,
        ], JSON_THROW_ON_ERROR), "\n";
        exit(0);
    }

    if ($scenario === 'loader-matrix') {
        $connection = cannedConnection();
        // The -sale shape from the live audit: the parent name carries "Sale Farben",
        // YarnGuideSlug truncates at " Farbe", the resolver hashes the full name.
        $connection->products[] = ['name' => 'Yarn EE Sale Farben', 'number' => 'ee', 'parent' => null, 'active' => true, 'id' => 'ee'];
        $connection->products[] = ['name' => 'Yarn OO', 'number' => 'oo', 'parent' => null, 'active' => true, 'id' => 'oo'];
        $connection->products[] = ['name' => 'Yarn AA', 'number' => 'aa-n', 'parent' => null, 'active' => true, 'id' => 'aa'];
        // The P1 shape from the review: the line's SEO address points at a VARIANT
        // of the same line. load() lifts the variant to the parent and answers 200,
        // so the round-trip must accept it instead of hiding the guide.
        $connection->products[] = ['name' => 'Yarn QQ', 'number' => 'qq-n', 'parent' => null, 'active' => true, 'id' => 'qq'];
        $connection->products[] = ['name' => 'Yarn QQ col. Red', 'number' => 'qq-r', 'parent' => 'qq', 'active' => true, 'id' => 'qq1'];
        $connection->seoUrls['yarn-qq'] = 'qq1';

        $adminRepository = new EntityRepository();
        $adminRepository->byId = [
            'aa' => new ProductEntity('aa', 'Yarn AA', null),
            'bb' => new ProductEntity('bb', 'Yarn OO', null),
            'cc' => new ProductEntity('cc', 'Yarn CC', null),
            // 'dd' deliberately absent: admin lookup finds nothing.
            'ee' => new ProductEntity('ee', 'Yarn EE Sale Farben', null),
            'qq' => new ProductEntity('qq', 'Yarn QQ', null),
        ];

        $loader = buildLoader($connection, $adminRepository);
        $context = new SalesChannelContext(Context::createDefaultContext());

        $cases = [
            'same-line' => new ProductEntity('vv1', 'Yarn Var col. Blue', 'aa'),  // variant, parent line 'aa'
            'variant-seo-same-line' => new ProductEntity('qq2', 'Yarn QQ col. Blue', 'qq'), // seo -> variant of line 'qq'
            'other-product' => new ProductEntity('bb1', 'Yarn OO col. Red', 'bb'), // slug resolves to a different id
            'unresolvable' => new ProductEntity('cc1', 'Yarn CC col. Green', 'cc'),
            'no-admin-product' => new ProductEntity('dd1', 'Yarn DD col. Grey', 'dd'),
            'farben-truncated' => new ProductEntity('ee1', 'Yarn EE Sale Farben col. Rose', 'ee'),
        ];

        $out = [];
        foreach ($cases as $key => $product) {
            $out[$key] = $loader->resolvableGuideSlug($product, $context);
        }
        echo json_encode($out, JSON_THROW_ON_ERROR), "\n";
        exit(0);
    }

    if ($scenario === 'resolver-cache-hit') {
        $connection = cannedConnection();
        $cache = new class implements \Psr\Cache\CacheItemPoolInterface {
            public array $store = [];
            public array $tags = [];
            public function getItem(string $key): \Psr\Cache\CacheItemInterface {
                $hit = \array_key_exists($key, $this->store);
                $val = $this->store[$key] ?? null;
                return new class($key, $val, $hit) implements \Psr\Cache\CacheItemInterface {
                    public array $tags = [];
                    public function __construct(private string $k, private mixed $v, private bool $h) {}
                    public function getKey(): string { return $this->k; }
                    public function get(): mixed { return $this->v; }
                    public function isHit(): bool { return $this->h; }
                    public function set(mixed $value): static { $this->v = $value; $this->h = true; return $this; }
                    public function expiresAt(?\DateTimeInterface $expiration): static { return $this; }
                    public function expiresAfter(\DateInterval|int|null $time): static { return $this; }
                    public function tag(string|array $tags): static { $this->tags = array_merge($this->tags, (array) $tags); return $this; }
                };
            }
            public function getItems(array $keys = []): iterable { foreach ($keys as $k) { yield $k => $this->getItem($k); } }
            public function hasItem(string $key): bool { return \array_key_exists($key, $this->store); }
            public function clear(): bool { $this->store = []; return true; }
            public function deleteItem(string $key): bool { unset($this->store[$key]); return true; }
            public function deleteItems(array $keys): bool { foreach ($keys as $k) { unset($this->store[$k]); } return true; }
            public function save(\Psr\Cache\CacheItemInterface $item): bool { $this->store[$item->getKey()] = $item->get(); $this->tags[$item->getKey()] = $item->tags; return true; }
            public function saveDeferred(\Psr\Cache\CacheItemInterface $item): bool { return $this->save($item); }
            public function commit(): bool { return true; }
        };
        $resolver = new YarnGuideSourceResolver($connection, $cache);
        $first = $resolver->resolveProductIds(['yarn-a', 'yarn-e', 'unknown', '123'], 'en');
        $afterFirst = ['scope' => $connection->scopeQueries, 'seo' => $connection->seoQueries, 'fallback' => $connection->fallbackQueries];
        $second = $resolver->resolveProductIds(['yarn-a', 'YARN-E', 'unknown', '123'], 'en');
        $afterSecond = ['scope' => $connection->scopeQueries, 'seo' => $connection->seoQueries, 'fallback' => $connection->fallbackQueries];
        echo json_encode([
            'first' => $first,
            'second' => $second,
            'after_first' => $afterFirst,
            'after_second' => $afterSecond,
            'cached_tags' => array_values($cache->tags),
        ], JSON_THROW_ON_ERROR), "\n";
        exit(0);
    }

    if ($scenario === 'controller-ctor') {
        // The full DI container build needs the Shopware core, which is not in
        // this checkout; what CAN run offline is loading the REAL controller
        // class against stub core parents and constructing it with the same
        // eight services services.xml wires, in the declared order.
        require __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Controller/YarnSubstituteController.php';

        $connection = cannedConnection();
        $controller = new YarnSubstituteController(
            $connection,
            new YarnSubstituteMatcher(new EntityRepository(), $connection),
            new EntityRepository(),
            new class implements GenericPageLoaderInterface {},
            new class implements TranslatorInterface {},
            new ExternalYarnAlternativesRegistry(),
            buildLoader($connection, new EntityRepository()),
            new YarnGuideSourceResolver($connection),
        );
        echo json_encode(['built' => $controller instanceof StorefrontController], JSON_THROW_ON_ERROR), "\n";
        exit(0);
    }

    fwrite(STDERR, "unknown scenario: {$scenario}\n");
    exit(1);
}
