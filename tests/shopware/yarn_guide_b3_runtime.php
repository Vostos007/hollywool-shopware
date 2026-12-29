<?php declare(strict_types=1);

namespace Doctrine\DBAL {
    class ParameterType { const BINARY = 16; const STRING = 2; }
    class ArrayParameterType { const STRING = 102; const BINARY = 116; }
    class Connection {
        public int $queries = 0;
        public int $gauge = 13;
        public string $source = 'variant';
        public ?string $candidateSql = null;
        public bool $propertyOnly = false;
        public function fetchAllAssociative(string $sql, array $params = [], array $types = []): array {
            if (str_contains($sql, 'AS id,')) {
                $this->candidateSql = $sql;
                // Neither parent translation has gauge: old mandatory parent JSON predicates exclude it.
                if ($this->source === 'variant' && str_contains($sql, 'JSON_EXTRACT(')) { return []; }
                return [['id' => 'aa11', 'name' => 'Yarn aa11'], ['id' => 'bb22', 'name' => 'Yarn bb22']];
            }
            ++$this->queries;
            if ($this->source === 'missing') { return []; }
            if (($params['languageId'] ?? null) !== \Shopware\Core\Defaults::LANGUAGE_SYSTEM) {
                throw new \RuntimeException('Fallback must read system language');
            }
            $rows = [];
            foreach ($params['ids'] ?? [$params['id']] as $id) {
                $fields = [
                    'hollywool_yarn_specs_composition' => '100% Wool',
                    'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => $this->gauge - ($id === 'bb22' ? 1 : 0),
                    'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 14,
                    'foreign_marketing' => 'not copied',
                ];
                if ($this->propertyOnly) { unset($fields['hollywool_yarn_specs_gauge_stitches_min_per_10cm']); }
                $rows[] = ['source_id' => $id, 'custom_fields' => json_encode($fields)];
            }
            return $rows;
        }
    }
}
namespace Psr\Log { interface LoggerInterface {} }
namespace Symfony\Component\EventDispatcher { interface EventSubscriberInterface {} }
namespace Symfony\Component\Routing { interface RouterInterface {} }
namespace Shopware\Storefront\Framework\Routing { class Router { const PATH_INFO = 10; } }
namespace Shopware\Core { class Defaults { const LANGUAGE_SYSTEM = 'system'; const LIVE_VERSION = 'live'; } }
namespace Shopware\Core\Framework {
    class Context {
        public static function createDefaultContext(): self { return new self(); }
        public function getLanguageId(): string { return 'fr'; }
    }
}
namespace Shopware\Core\Framework\Uuid {
    class Uuid { public static function fromHexToBytes(string $id): string { return $id; } }
}
namespace Shopware\Core\Content\Product {
    class ProductEntity {
        private array $translated = [];
        public function __construct(private string $id, private array $fields) {}
        public function getId(): string { return $this->id; }
        public function getName(): string { return 'Yarn ' . $this->id; }
        public function getParentId(): ?string { return null; }
        public function getCustomFields(): array { return $this->fields; }
        public function setCustomFields(array $fields): void { $this->fields = $fields; }
        public function getTranslated(): array { return $this->translated; }
        public function setTranslated(array $fields): void { $this->translated = $fields; }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria { public function __construct(public array $ids) {} }
}
namespace Shopware\Core\Framework\DataAbstractionLayer {
    class EntityRepository {
        public array $fields = ['hollywool_yarn_specs_composition' => '100% laine'];
        public function search(object $criteria, object $context): object {
            $products = [];
            foreach ($criteria->ids as $id) {
                $products[$id] = new \Shopware\Core\Content\Product\ProductEntity($id, $this->fields);
            }
            return new class($products) {
                public function __construct(private array $products) {}
                public function first(): object { return reset($this->products); }
                public function getEntities(): object {
                    return new class($this->products) {
                        public function __construct(private array $products) {}
                        public function get(string $id): ?object { return $this->products[$id] ?? null; }
                    };
                }
            };
        }
    }
}
namespace Shopware\Core\System\SalesChannel\Entity {
    class SalesChannelRepository extends \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository {}
}
namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext {
        public function getContext(): object { return new \Shopware\Core\Framework\Context(); }
        public function getLanguageId(): string { return 'fr'; }
        public function getSalesChannelId(): string { return 'channel'; }
        public function getSalesChannel(): object {
            return new class {
                public function getDomains(): array {
                    return [new class {
                        public function getLanguageId(): string { return 'fr'; }
                        public function getUrl(): string { return 'https://hollywool.eu/fr'; }
                    }];
                }
            };
        }
    }
}
namespace Hollywool\Perf\Storefront\YarnSubstitute {
    class YarnGuideSourceResolver {
        public function resolveProductId(string $slug, string $language): string { return substr($slug, -4); }
        public int $batches = 0;
        public function resolveProductIds(array $slugs, string $language): array {
            ++$this->batches;
            return array_combine($slugs, array_map(static fn(string $slug): string => substr($slug, -4), $slugs));
        }
    }
    // Matcher boundary: one available substitute for valid source gauge, none otherwise.
    class YarnSubstituteMatcher {
        public bool $fail = false;
        public array $gauges = [];
        public function loadSpecsFromPropertyGroups(string $id): array {
            return ['hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 17];
        }
        public function withSharedPool(callable $build): mixed { return $build(); }
        public function hasSubstitutes(object $yarn): bool { return $this->findSubstitutes($yarn)->count() > 0; }
        public function findSubstitutes(object $yarn, int $limit = 6): object {
            if ($this->fail) { throw new \RuntimeException('Matcher failure'); }
            $fields = $yarn->getCustomFields();
            $this->gauges[$yarn->getId()] = $fields['hollywool_yarn_specs_gauge_stitches_min_per_10cm'] ?? null;
            $count = ($fields['hollywool_yarn_specs_gauge_stitches_min_per_10cm'] ?? 0) > 0
                && ($fields['hollywool_yarn_specs_gauge_stitches_max_per_10cm'] ?? 0) > 0 ? 1 : 0;
            return new class($count) {
                public function __construct(private int $value) {}
                public function count(): int { return $this->value; }
            };
        }
    }
}
namespace {
    $root = dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/';
    require $root . 'YarnSubstitute/YarnGuideSourceLoader.php';
    require $root . 'YarnSubstitute/YarnGuideSlug.php';
    require $root . 'YarnSubstitute/ExternalYarnAlternativesRegistry.php';
    require $root . 'Needle/NeedleSizeCategoryResolver.php';
    require $root . 'Subscriber/SitemapGuideUrlsSubscriber.php';
    $db = new \Doctrine\DBAL\Connection();
    $sales = new \Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository();
    $admin = new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository();
    $matcher = new \Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher();
    $resolver = new \Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceResolver();
    $loader = new \Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceLoader($db, $sales, $matcher, $admin, $resolver);
    $context = new \Shopware\Core\System\SalesChannel\SalesChannelContext();
    $complete = $sales->fields;
    foreach (['gauge_stitches_min_per_10cm', 'gauge_stitches_max_per_10cm', 'needle_size_min', 'needle_size_max', 'yardage_meters', 'skein_weight_grams'] as $field) {
        $complete['hollywool_yarn_specs_' . $field] = 14;
    }
    $scenario = $argv[1];
    if ($scenario === 'explicit' || $scenario === 'property') {
        $db->propertyOnly = $scenario === 'property';
        $sales->fields['hollywool_yarn_specs_gauge_stitches_min_per_10cm'] = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
        $fields = $loader->load('yarn-aa11', $context)->getCustomFields();
        echo json_encode(['value' => $fields['hollywool_yarn_specs_gauge_stitches_min_per_10cm']], JSON_PRESERVE_ZERO_FRACTION);
        exit;
    }
    if ($scenario === 'complete') {
        $sales->fields = $complete;
        $loader->load('yarn-aa11', $context);
        echo json_encode(['queries' => $db->queries]);
        exit;
    }
    $external = new \Hollywool\Perf\Storefront\YarnSubstitute\ExternalYarnAlternativesRegistry();
    (new \ReflectionProperty($external, 'guides'))->setValue($external, []);
    $router = new class implements \Symfony\Component\Routing\RouterInterface {
        public function generate(string $route, array $params, int $type): string { return '/Guides/Yarn-Substitutes/' . $params['yarnSlug']; }
    };
    $subscriber = new \Hollywool\Perf\Storefront\Subscriber\SitemapGuideUrlsSubscriber(
        $db, new class implements \Psr\Log\LoggerInterface {}, __DIR__, $router, $admin, $matcher,
        $external, $resolver, $loader, new \Hollywool\Perf\Storefront\Needle\NeedleSizeCategoryResolver($db),
    );
    $build = new \ReflectionMethod($subscriber, 'buildGuideUrls');
    if ($scenario === 'failure') {
        $db->source = 'parent';
        $matcher->fail = true;
        $failed = false;
        try { $build->invoke($subscriber, $context); } catch (\RuntimeException $error) { $failed = true; }
        $db->gauge = 19;
        $fresh = $loader->load('yarn-aa11', $context)->getCustomFields();
        echo json_encode(['failed' => $failed, 'fresh_value' => $fresh['hollywool_yarn_specs_gauge_stitches_min_per_10cm']]);
        exit;
    }
    $db->source = $argv[2];
    if ($db->source === 'complete') { $sales->fields = $complete; }
    $pageIndexable = $matcher->findSubstitutes($loader->load('yarn-aa11', $context), 1)->count() > 0;
    $db->queries = 0;
    $resolver->batches = 0;
    $urls = $build->invoke($subscriber, $context);
    echo json_encode(['page_indexable' => $pageIndexable, 'urls' => $urls, 'queries' => $db->queries, 'sql' => $db->candidateSql, 'gauges' => $matcher->gauges, 'address_batches' => $resolver->batches]);
}
