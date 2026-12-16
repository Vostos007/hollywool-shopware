<?php declare(strict_types=1);

// Executable contract for ContentPanelCmsElementResolver: real collect() + enrich() on minimal
// Shopware stubs (no vendor tree needed). Prints what was collected and what the slot renders.

namespace Psr\Log { interface LoggerInterface { public function warning(string $message, array $context = []): void; } }
namespace Psr\Clock { interface ClockInterface { public function now(): \DateTimeImmutable; } }
namespace Shopware\Core\Framework\Struct { abstract class Struct {} }
namespace Shopware\Core\Content\Media {
    class MediaDefinition {}
    class MediaEntity { public function __construct(public readonly string $id) {} }
}
namespace Shopware\Core\Content\Product {
    class ProductDefinition {}
    class ProductCollection {
        public function __construct(private readonly array $items = []) {}
        public function count(): int { return \count($this->items); }
    }
}
namespace Shopware\Core\Content\ProductStream\Service {
    interface ProductStreamBuilderInterface { public function buildFilters(string $id, object $context): array; }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {
        public const STATE_ELASTICSEARCH_AWARE = 'elasticsearch-aware';
        public function __construct(public readonly ?array $ids = null) {}
        public function addState(string ...$s): void {}
        public function addFilter(object ...$f): void {}
        public function setLimit(int $l): void {}
        public function addSorting(object ...$s): void {}
        public function addAssociation(string $a): void {}
    }
    class EntitySearchResult {
        public function __construct(private readonly mixed $entities, private readonly mixed $first = null) {}
        public function getEntities(): mixed { return $this->entities; }
        public function first(): mixed { return $this->first; }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting {
    class FieldSorting { public const ASCENDING = 'ASC'; public function __construct(string $f, string $d) {} }
}
namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext {
        public function getContext(): object { return new \stdClass(); }
        public function getSalesChannelId(): string { return 'channel-a'; }
        public function getLanguageId(): string { return 'lang-en'; }
        public function getLanguageInfo(): ?object { return null; }
    }
}
namespace Shopware\Core\Content\Cms\DataResolver {
    class CriteriaCollection {
        public array $entries = [];
        public function add(string $key, string $definition, object $criteria): void { $this->entries[$key] = [$definition, $criteria]; }
        public function all(): array { return $this->entries; }
    }
    class FieldConfig { public function __construct(private readonly mixed $value) {} public function getValue(): mixed { return $this->value; } }
    class FieldConfigCollection {
        public function __construct(private readonly array $elements) {}
        public function getElements(): array { return $this->elements; }
    }
}
namespace Shopware\Core\Content\Cms\DataResolver\Element {
    abstract class AbstractCmsElementResolver {}
    class ElementDataCollection {
        public function __construct(private readonly array $data) {}
        public function get(string $key): mixed { return $this->data[$key] ?? null; }
    }
}
namespace Shopware\Core\Content\Cms\DataResolver\ResolverContext {
    class ResolverContext {
        public function __construct(private readonly object $salesChannelContext, private readonly object $request) {}
        public function getSalesChannelContext(): object { return $this->salesChannelContext; }
        public function getRequest(): object { return $this->request; }
    }
}
namespace Shopware\Core\Content\Cms\Aggregate\CmsSlot {
    class CmsSlotEntity {
        public mixed $data = null;
        public function __construct(private readonly ?object $config, private readonly string $id = 'slot-1') {}
        public function getFieldConfig(): ?object { return $this->config; }
        public function getUniqueIdentifier(): string { return $this->id; }
        public function setData(mixed $data): void { $this->data = $data; }
    }
}

namespace {
    $src = __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/ContentPanel';
    foreach (['ContentPanelScheduleDecision', 'ContentPanelScheduleService', 'ContentPanelCacheBoundaryRegistry',
        'ContentPanelNavigableUrl', 'ContentPanelRenderable', 'ContentPanelStruct'] as $class) {
        require $src . '/' . $class . '.php';
    }
    require getenv('HW_CONTENT_PANEL_RESOLVER') ?: $src . '/ContentPanelCmsElementResolver.php';

    use Hollywool\Perf\Storefront\ContentPanel\ContentPanelCacheBoundaryRegistry;
    use Hollywool\Perf\Storefront\ContentPanel\ContentPanelCmsElementResolver;
    use Hollywool\Perf\Storefront\ContentPanel\ContentPanelScheduleService;
    use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
    use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
    use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
    use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
    use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
    use Shopware\Core\Content\Media\MediaDefinition;
    use Shopware\Core\Content\Media\MediaEntity;
    use Shopware\Core\Content\Product\ProductCollection;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;

    $utc = new \DateTimeZone('UTC');
    $scenario = $argv[1] ?? '';
    // Clock answers from a queue; the last value repeats. Counts calls.
    $times = match ($scenario) {
        // validFrom 2030-01-01: first read is after the start, a second read would be before it
        'boundary-race' => ['2030-01-01 00:00:01', '2029-12-31 23:59:59'],
        default => ['2026-12-28 12:00:00'],
    };
    $clock = new class(array_map(static fn (string $t) => new \DateTimeImmutable($t, $utc), $times)) implements \Psr\Clock\ClockInterface {
        public int $calls = 0;
        public function __construct(private array $queue) {}
        public function now(): \DateTimeImmutable
        {
            ++$this->calls;

            return \count($this->queue) > 1 ? array_shift($this->queue) : $this->queue[0];
        }
    };

    $christmas = [
        'visible' => true,
        'eyebrow' => 'Noël',
        'heading' => 'Christmas knits',
        'body' => 'Festive yarns',
        'desktopMedia' => 'xmas-desktop',
        'mobileMedia' => 'xmas-mobile',
        'productStream' => 'xmas-stream',
        'validUntil' => '2026-01-07T00:00:00+01:00',
        'fallbackEnabled' => true,
        'fallbackHeading' => 'Winter yarns',
        'fallbackBody' => '',
        'fallbackDesktopMedia' => null,
        'fallbackMobileMedia' => null,
        'fallbackProductStream' => null,
    ];
    $config = match ($scenario) {
        'christmas-after-window' => $christmas,
        'christmas-in-window' => [...$christmas, 'validUntil' => '2100-01-01T00:00:00+01:00'],
        'fallback-own-media' => [...$christmas, 'fallbackDesktopMedia' => 'winter-desktop', 'fallbackProductStream' => 'winter-stream'],
        'boundary-race' => [...$christmas, 'validUntil' => '', 'validFrom' => '2030-01-01T00:00:00+00:00', 'fallbackEnabled' => false],
        default => throw new \InvalidArgumentException('Unknown scenario ' . $scenario),
    };

    $elements = [];
    foreach ($config as $key => $value) {
        $elements[$key] = new FieldConfig($value);
    }
    $slot = new CmsSlotEntity(new FieldConfigCollection($elements));
    $streamBuilder = new class implements \Shopware\Core\Content\ProductStream\Service\ProductStreamBuilderInterface {
        public array $streams = [];
        public function buildFilters(string $id, object $context): array { $this->streams[] = $id; return []; }
    };
    $logger = new class implements \Psr\Log\LoggerInterface { public function warning(string $message, array $context = []): void {} };
    $request = new class { public object $attributes; public function __construct() { $this->attributes = new class {
        private array $a = [];
        public function get(string $k): mixed { return $this->a[$k] ?? null; }
        public function set(string $k, mixed $v): void { $this->a[$k] = $v; }
    }; } };
    $resolverContext = new ResolverContext(new \Shopware\Core\System\SalesChannel\SalesChannelContext(), $request);

    $resolver = new ContentPanelCmsElementResolver(
        $streamBuilder,
        $logger,
        new ContentPanelScheduleService($clock),
        new ContentPanelCacheBoundaryRegistry(),
    );

    $criteria = $resolver->collect($slot, $resolverContext);
    $collectedMedia = [];
    $data = [];
    foreach ($criteria?->all() ?? [] as $key => [$definition, $c]) {
        if ($definition === MediaDefinition::class) {
            $collectedMedia[] = $c->ids[0];
            $data[$key] = new EntitySearchResult(null, new MediaEntity($c->ids[0]));
        } else {
            $data[$key] = new EntitySearchResult(new ProductCollection(['p1', 'p2']));
        }
    }
    $resolver->enrich($slot, $resolverContext, new ElementDataCollection($data));
    $panel = $slot->data;

    echo json_encode([
        'collectedMedia' => $collectedMedia,
        'collectedStreams' => $streamBuilder->streams,
        'visible' => $panel?->isVisible(),
        'eyebrow' => $panel?->getEyebrow(),
        'heading' => $panel?->getHeading(),
        'body' => $panel?->getBody(),
        'desktopMedia' => $panel?->getDesktopMedia()?->id,
        'mobileMedia' => $panel?->getMobileMedia()?->id,
        'products' => $panel?->getProducts()->count(),
        'clockCalls' => $clock->calls,
    ], JSON_THROW_ON_ERROR);
}
