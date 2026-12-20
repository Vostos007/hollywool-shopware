<?php
// Behavioural probe for YarnSubstitutesCacheInvalidator::familyTagsFor (pure
// decision core, no Shopware runtime). The stock-only writes of the 15-minute
// sync map to NO tags; structural writes map to the family tag; variant edits
// without parentId resolve the family via the connection stub.
// Usage: php yarn_subs_invalidator_probe.php /path/to/YarnSubstitutesCacheInvalidator.php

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
        /** @return iterable<string, CacheItemInterface> */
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

namespace Doctrine\DBAL {
    class Connection {
        public function __construct(public ?string $parentForId = null) {}
        public function fetchOne(string $sql, array $params = []): mixed { return $this->parentForId; }
    }
}

namespace Symfony\Component\Cache\Adapter {
    interface TagAwareAdapterInterface extends \Psr\Cache\CacheItemPoolInterface {
        public function invalidateTags(array $tags): bool;
    }
}

namespace Shopware\Core\Content\Seo\Event {
    class SeoUrlUpdateEvent {}
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Event {
    class EntityWrittenContainerEvent {
        public function __construct(private array $events) {}
        public function getEvents(): array { return $this->events; }
    }
    class EntityWrittenEvent {
        public function __construct(private string $entity, private mixed $payload, private mixed $primaryKey = null) {}
        public function getEntityName(): string { return $this->entity; }
        public function getWriteResults(): array {
            return [new class($this->payload, $this->primaryKey) {
                public function __construct(private mixed $payload, private mixed $primaryKey) {}
                public function getPayload(): mixed { return $this->payload; }
                public function getPrimaryKey(): mixed { return $this->primaryKey; }
            }];
        }
    }
    class EntityDeletedEvent extends EntityWrittenEvent {}
}

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}

namespace Hollywool\Perf\Storefront\Subscriber {
    // The invalidator references the subscriber constant; the real subscriber file
    // pulls the full Shopware surface, so mirror only what the constant needs.
    class YarnSubstitutesSubscriber {
        public const FAMILY_TAG_PREFIX = 'hw-yarn-subs-';
        public const ALL_TAG = 'hw-yarn-subs-all';
        public const GUIDE_SLUG_TAG = 'hw-yarn-guide-slug-all';
    }
}

namespace {
    require $argv[1];

    use Doctrine\DBAL\Connection;
    use Hollywool\Perf\Storefront\Subscriber\YarnSubstitutesCacheInvalidator;

    function fail(string $message): void {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    function check(array $got, array $expected, string $label): void {
        if ($got !== $expected) {
            fail("{$label}: expected " . json_encode($expected) . ", got " . json_encode($got));
        }
    }

    $freshConnection = new Connection(null);               // fetchOne -> null
    $variantConnection = new Connection(str_repeat('ab', 16)); // fetchOne -> parent hex

    // 1. Stock-only sync write (the 15-minute intraday payload): no tags.
    $invalidator = new YarnSubstitutesCacheInvalidator(
        new class implements \Symfony\Component\Cache\Adapter\TagAwareAdapterInterface {
            public function invalidateTags(array $tags): bool { fail('invalidateTags must not run for stock-only writes, got ' . json_encode($tags)); return true; }
            public function getItem(string $key): \Psr\Cache\CacheItemInterface { throw new \RuntimeException('not needed'); }
            public function getItems(array $keys = []): iterable { throw new \RuntimeException('not needed'); }
            public function hasItem(string $key): bool { throw new \RuntimeException('not needed'); }
            public function clear(): bool { return true; }
            public function deleteItem(string $key): bool { return true; }
            public function deleteItems(array $keys): bool { return true; }
            public function save(\Psr\Cache\CacheItemInterface $item): bool { return true; }
            public function saveDeferred(\Psr\Cache\CacheItemInterface $item): bool { return true; }
            public function commit(): bool { return true; }
        },
        $freshConnection
    );

    check($invalidator->familyTagsFor(['id' => str_repeat('c', 32), 'stock' => 7]), [], 'stock-only write');
    check($invalidator->familyTagsFor(['id' => str_repeat('c', 32), 'stock' => 7, 'expectedStock' => 6]), [], 'stock + CAS guard');
    check($invalidator->familyTagsFor(['id' => str_repeat('c', 32), 'stock' => 7, 'availableStock' => 7, 'updatedAt' => 'now']), [], 'stock + computed bumps');
    check($invalidator->familyTagsFor([]), [], 'empty payload');

    // 2. Parent edit without parentId in payload: tag by own id.
    $familyId = str_repeat('f', 32);
    check(
        $invalidator->familyTagsFor(['id' => $familyId, 'name' => 'BC Garn Shetland', 'price' => [[]]]),
        ['hw-yarn-subs-' . $familyId],
        'parent structural edit'
    );
    // Single-field edits must each be structural on their own.
    check(
        $invalidator->familyTagsFor(['id' => $familyId, 'name' => 'BC Garn Shetland']),
        ['hw-yarn-subs-' . $familyId],
        'name-only edit'
    );
    check(
        $invalidator->familyTagsFor(['id' => $familyId, 'active' => false]),
        ['hw-yarn-subs-' . $familyId],
        'delist edit'
    );
    check(
        $invalidator->familyTagsFor(['id' => $familyId, 'restockTime' => 5, 'deliveryTimeId' => str_repeat('d', 32)]),
        ['hw-yarn-subs-' . $familyId],
        'delivery change edit'
    );

    // 3. Variant edit without parentId: family resolved via connection.
    $invalidatorVariant = new YarnSubstitutesCacheInvalidator(
        new class implements \Symfony\Component\Cache\Adapter\TagAwareAdapterInterface {
            public array $tags = [];
            public array $entries = ['A' => ['hw-yarn-subs-a', 'hw-yarn-subs-all']];
            public function invalidateTags(array $tags): bool {
                $this->tags = $tags;
                foreach ($this->entries as $id => $entryTags) {
                    if (array_intersect($tags, $entryTags)) { unset($this->entries[$id]); }
                }
                return true;
            }
            public function getItem(string $key): \Psr\Cache\CacheItemInterface { throw new \RuntimeException('not needed'); }
            public function getItems(array $keys = []): iterable { throw new \RuntimeException('not needed'); }
            public function hasItem(string $key): bool { throw new \RuntimeException('not needed'); }
            public function clear(): bool { return true; }
            public function deleteItem(string $key): bool { return true; }
            public function deleteItems(array $keys): bool { return true; }
            public function save(\Psr\Cache\CacheItemInterface $item): bool { return true; }
            public function saveDeferred(\Psr\Cache\CacheItemInterface $item): bool { return true; }
            public function commit(): bool { return true; }
        },
        $variantConnection
    );
    $variantId = str_repeat('v', 32);
    check(
        $invalidatorVariant->familyTagsFor(['id' => $variantId, 'customFields' => ['hollywool_yarn_specs_composition' => '100% wool']]),
        ['hw-yarn-subs-' . str_repeat('ab', 16)],
        'variant structural edit resolves family'
    );

    // 4. New colourway child (parentId carried, stock included): must flush.
    check(
        $invalidator->familyTagsFor(['id' => $variantId, 'parentId' => $familyId, 'stock' => 12]),
        ['hw-yarn-subs-' . $familyId],
        'new colourway child flushes family'
    );

    // Exercise the subscribed event, not only the family decision helper.
    $cache = (new \ReflectionClass($invalidatorVariant))->getProperty('cache')->getValue($invalidatorVariant);
    $dispatch = function (string $entity, mixed $payload, bool $deleted = false, mixed $primaryKey = null) use ($invalidatorVariant, $cache): array {
        $cache->tags = [];
        $class = $deleted
            ? \Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent::class
            : \Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent::class;
        $invalidatorVariant->onWritten(new \Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent([
            new $class($entity, $payload, $primaryKey),
        ]));
        return $cache->tags;
    };
    if (isset($argv[2])) {
        $scenario = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
        $tags = $dispatch($scenario['entity'], $scenario['payload'], $scenario['deleted'] ?? false);
        check([in_array('hw-yarn-subs-all', $tags, true)], [$scenario['global']], 'global invalidation scenario');
        echo "OK dependency scenario\n";
        exit(0);
    }
    $familyTag = 'hw-yarn-subs-' . str_repeat('ab', 16);
    check($dispatch('product', ['id' => $variantId, 'price' => [[]]]), [$familyTag], 'price only family');
    if (!isset($cache->entries['A'])) { fail('price B must keep A cached'); }
    check($dispatch('product', ['id' => $variantId, 'stock' => 0]), [], 'stock event silent');
    check($dispatch('product_property', ['productId' => $variantId]), [$familyTag, 'hw-yarn-subs-all'], 'property write');
    if (isset($cache->entries['A'])) { fail('property write must evict A'); }
    check($dispatch('product_property', [], true, ['productId' => $variantId, 'propertyGroupOptionId' => 'option']), [$familyTag, 'hw-yarn-subs-all'], 'property delete primary key');
    check($dispatch('product', ['id' => $variantId, 'customFields' => ['hollywool_yarn_specs_composition' => null]]), [$familyTag, 'hw-yarn-subs-all'], 'spec removal');
    check($dispatch('product', ['id' => $variantId, 'customFields' => ['unrelated' => true]]), [$familyTag], 'unrelated custom field');
    check($dispatch('product', ['id' => $variantId, 'active' => false]), [$familyTag, 'hw-yarn-subs-all'], 'active event');
    check($dispatch('product', ['id' => $variantId, 'parentId' => null]), [$familyTag, 'hw-yarn-subs-all'], 'parent removal');
    check($dispatch('product', [], true, $variantId), [$familyTag, 'hw-yarn-subs-all'], 'product deletion');
    check($dispatch('unrelated', ['id' => $variantId]), [], 'unrelated entity');
    check($dispatch('seo_url', ['id' => 'seo1', 'seoPathInfo' => 'Sandnes-Peer-Gynt']), ['hw-yarn-guide-slug-all'], 'seo_url write invalidates guide slug tag only');
    check($dispatch('seo_url', [], true, 'seo1'), ['hw-yarn-guide-slug-all'], 'seo_url delete invalidates guide slug tag only');

    $cache->tags = [];
    $invalidatorVariant->onSeoUrlUpdated(new \Shopware\Core\Content\Seo\Event\SeoUrlUpdateEvent());
    check($cache->tags, ['hw-yarn-guide-slug-all'], 'SeoUrlUpdateEvent invalidates guide slug tag');

    foreach (['property_group_option', 'property_group_option_translation', 'property_group', 'property_group_translation'] as $entity) {
        foreach ([false, true] as $deleted) {
            check($dispatch($entity, [], $deleted, 'option'), ['hw-yarn-subs-all'], $entity . ' dictionary change');
        }
    }
    echo "OK all invalidator scenarios\n";
}
