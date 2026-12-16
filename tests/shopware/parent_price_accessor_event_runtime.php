<?php declare(strict_types=1);

/**
 * Behavioral probe for the approved parent-accessor event subscriber.
 *
 * It provides only the Shopware/DBAL surface used by the subscriber, then
 * exercises the real production class without a kernel or database.
 */

namespace Doctrine\DBAL {
    final class ArrayParameterType
    {
        public const BINARY = 'binary-array';
    }

    final class ParameterType
    {
        public const BINARY = 'binary';
    }

    class Connection
    {
        /** @var list<array{sql: string, params: array<string, mixed>, types: array<string, mixed>}> */
        public array $queries = [];

        /** @var list<array{sql: string, params: array<string, mixed>, types: array<string, mixed>}> */
        public array $updates = [];

        /** @param list<array<string, mixed>> $rows */
        public function __construct(private array $rows) {}

        /** @return list<array<string, mixed>> */
        public function fetchAllAssociative(string $sql, array $params = [], array $types = []): array
        {
            $this->queries[] = ['sql' => $sql, 'params' => $params, 'types' => $types];

            return $this->rows;
        }

        public function executeStatement(string $sql, array $params = [], array $types = []): int
        {
            $this->updates[] = ['sql' => $sql, 'params' => $params, 'types' => $types];
            foreach ($this->rows as &$row) {
                if ($row['id'] !== $params['id'] || $row['version_id'] !== $params['version']) {
                    continue;
                }
                if ($row['cheapest_price'] !== $params['source']
                    || $row['cheapest_price_accessor'] === $params['accessor']) {
                    return 0;
                }
                $row['cheapest_price_accessor'] = $params['accessor'];

                return 1;
            }

            return 0;
        }
    }
}

namespace Shopware\Core\Framework {
    final class Context
    {
        public function __construct(private readonly string $versionId) {}
        public function getVersionId(): string { return $this->versionId; }
    }
}

// The real class lives in Shopware\Core\Framework\Uuid (09.10 incident #1652:
// a stub under the wrong namespace kept a broken production import green).
namespace Shopware\Core\Framework\Uuid {
    final class Uuid
    {
        /** @param list<string> $ids */
        public static function fromHexToBytesList(array $ids): array { return $ids; }
        public static function fromHexToBytes(string $id): string { return $id; }
    }
}

namespace Shopware\Core\Content\Product\Events {
    use Shopware\Core\Framework\Context;

    final class ProductIndexerEvent
    {
        /** @param list<string> $ids @param list<string> $skip */
        public function __construct(
            private readonly array $ids,
            private readonly Context $context,
            private readonly array $skip = [],
        ) {}
        /** @param list<string> $ids @param list<string> $skip */
        public static function create(array $ids, Context $context, array $skip): self
        {
            return new self($ids, $context, $skip);
        }
        /** @return list<string> */
        public function getIds(): array { return $this->ids; }
        public function getContext(): Context { return $this->context; }
        /** @return list<string> */
        public function getSkip(): array { return $this->skip; }
    }

    final class InvalidateProductCache
    {
        /** @param list<string> $ids */
        public function __construct(private readonly array $ids, public readonly bool $force) {}
        /** @return list<string> */
        public function getIds(): array { return $this->ids; }
    }
}

namespace Symfony\Contracts\EventDispatcher {
    interface EventDispatcherInterface
    {
        public function dispatch(object $event, ?string $eventName = null): object;
    }
}

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}

namespace HwParentAccessorProbe {
    use Doctrine\DBAL\Connection;
    use Hollywool\Perf\Catalog\ParentPriceAccessorIndexerSubscriber;
    use Shopware\Core\Content\Product\Events\InvalidateProductCache;
    use Shopware\Core\Content\Product\Events\ProductIndexerEvent;
    use Shopware\Core\Framework\Context;
    use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

    preg_match_all('/^use ([^;]+);$/m', (string) file_get_contents($argv[2]), $matches);
    $subscriberImports = array_fill_keys($matches[1], false);
    foreach ($subscriberImports as $import => $_) {
        $subscriberImports[$import] = class_exists($import) || interface_exists($import);
    }
    $unresolvedImports = array_keys(array_filter(
        $subscriberImports,
        static fn (bool $resolved): bool => !$resolved,
    ));
    if ($unresolvedImports !== []) {
        fwrite(STDERR, "FAIL: unresolved subscriber imports: " . implode(', ', $unresolvedImports) . "\n");
        exit(1);
    }

    require $argv[1];
    require $argv[2];

    final class ProbeContainer
    {
        /** @param array<string, mixed> $value @param array<string, mixed>|null $default */
        public function __construct(protected array $value, protected ?array $default) {}
    }

    final class RecordingDispatcher implements EventDispatcherInterface
    {
        /** @var list<object> */
        public array $events = [];
        /** @var list<string> */
        public array $trace = [];

        public function dispatch(object $event, ?string $eventName = null): object
        {
            $this->events[] = $event;
            if ($event instanceof ProductIndexerEvent) {
                $this->trace[] = 'redispatch:' . implode(',', $event->getIds());
            }
            if ($event instanceof InvalidateProductCache) {
                $this->trace[] = 'cache:' . implode(',', $event->getIds());
            }

            return $event;
        }

        public function core(ProductIndexerEvent $event): void
        {
            $this->trace[] = 'core:' . implode(',', $event->getIds());
        }
    }

    $blob = serialize(new ProbeContainer([
        'child' => ['default' => null],
    ], [
        'price' => [[
            'currencyId' => 'currency-eur',
            'gross' => 5.94,
            'net' => 4.99,
        ]],
    ]));
    $staleParent = [
        'id' => 'parent',
        'version_id' => 'live-version',
        'cheapest_price' => $blob,
        'cheapest_price_accessor' => json_encode([
            'ruledefault' => ['currencycurrency-eur' => ['gross' => 6.99, 'net' => 5.87]],
        ], JSON_THROW_ON_ERROR),
    ];
    $connection = new Connection([$staleParent]);
    $events = new RecordingDispatcher();
    $subscriber = new ParentPriceAccessorIndexerSubscriber($connection, $events);
    $child = ProductIndexerEvent::create(['child'], new Context('live-version'), ['product.seo-url']);

    // Model Symfony's priority sequence: repair(100), ProductUpdater(0),
    // cache invalidation(-100). The nested parent event runs to completion
    // before core resumes the original child event.
    $subscriber->repair($child);
    $parentEvent = $events->events[0] ?? null;
    if (!$parentEvent instanceof ProductIndexerEvent) {
        fwrite(STDERR, "FAIL: changed parent was not redispatched\n");
        exit(1);
    }
    $subscriber->repair($parentEvent);
    $events->core($parentEvent);
    $subscriber->invalidateChangedParentCache($parentEvent);
    $events->core($child);
    $subscriber->invalidateChangedParentCache($child);

    $beforeReplay = ['updates' => count($connection->updates), 'events' => count($events->events)];
    $subscriber->repair($child);
    $events->core($child);
    $subscriber->invalidateChangedParentCache($child);

    $directConnection = new Connection([$staleParent]);
    $directEvents = new RecordingDispatcher();
    $directSubscriber = new ParentPriceAccessorIndexerSubscriber($directConnection, $directEvents);
    $directParent = ProductIndexerEvent::create(['parent'], new Context('live-version'), []);
    $directSubscriber->repair($directParent);
    $directEvents->core($directParent);
    $directSubscriber->invalidateChangedParentCache($directParent);

    $emptyBlob = serialize(new ProbeContainer([], [
        'price' => [[
            'currencyId' => 'currency-eur',
            'gross' => 5.94,
            'net' => 4.99,
        ]],
    ]));
    $emptyParent = $staleParent;
    $emptyParent['cheapest_price'] = $emptyBlob;
    $emptyConnection = new Connection([$emptyParent]);
    $emptyEvents = new RecordingDispatcher();
    $emptySubscriber = new ParentPriceAccessorIndexerSubscriber($emptyConnection, $emptyEvents);
    $emptySubscriber->repair(ProductIndexerEvent::create(['child'], new Context('live-version'), []));

    echo json_encode([
        'subscriberImports' => $subscriberImports,
        'query' => $connection->queries[0],
        'update' => $connection->updates[0],
        'eventIds' => array_map(
            static fn (object $event): array => match (true) {
                $event instanceof ProductIndexerEvent => ['type' => 'index', 'ids' => $event->getIds(), 'skip' => $event->getSkip()],
                $event instanceof InvalidateProductCache => ['type' => 'cache', 'ids' => $event->getIds(), 'force' => $event->force],
            },
            $events->events,
        ),
        'trace' => $events->trace,
        'beforeReplay' => $beforeReplay,
        'afterReplay' => ['updates' => count($connection->updates), 'events' => count($events->events)],
        'emptyContainer' => [
            'updates' => count($emptyConnection->updates),
            'events' => count($emptyEvents->events),
        ],
        'directParent' => [
            'updates' => count($directConnection->updates),
            'events' => array_map(
                static fn (object $event): array => match (true) {
                    $event instanceof ProductIndexerEvent => ['type' => 'index', 'ids' => $event->getIds()],
                    $event instanceof InvalidateProductCache => ['type' => 'cache', 'ids' => $event->getIds()],
                },
                $directEvents->events,
            ),
            'trace' => $directEvents->trace,
        ],
        'subscriptions' => ParentPriceAccessorIndexerSubscriber::getSubscribedEvents(),
    ], JSON_THROW_ON_ERROR), "\n";
}
