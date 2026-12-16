<?php declare(strict_types=1);

namespace Hollywool\Perf\Catalog;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\Content\Product\Events\InvalidateProductCache;
use Shopware\Core\Content\Product\Events\ProductIndexerEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/** Repairs changed parent accessors before Shopware's priority-0 ProductUpdater. */
final class ParentPriceAccessorIndexerSubscriber implements EventSubscriberInterface
{
    /** @var \WeakMap<object, list<string>> */
    private \WeakMap $changedParents;

    public function __construct(
        private readonly Connection $connection,
        private readonly EventDispatcherInterface $events,
    ) {
        $this->changedParents = new \WeakMap();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ProductIndexerEvent::class => [
                ['repair', 100],
                ['invalidateChangedParentCache', -100],
            ],
        ];
    }

    public function repair(ProductIndexerEvent $event): void
    {
        $changed = $this->repairAccessors($event);
        if ($changed === []) {
            return;
        }

        $this->changedParents[$event] = $changed;
        $currentIds = array_fill_keys($event->getIds(), true);
        $parentIdsOutsideEvent = array_values(array_filter(
            $changed,
            static fn (string $id): bool => !isset($currentIds[$id]),
        ));
        if ($parentIdsOutsideEvent !== []) {
            $this->events->dispatch(ProductIndexerEvent::create(
                $parentIdsOutsideEvent,
                $event->getContext(),
                $event->getSkip(),
            ));
        }
    }

    public function invalidateChangedParentCache(ProductIndexerEvent $event): void
    {
        $changed = $this->changedParents[$event] ?? [];
        unset($this->changedParents[$event]);
        if ($changed !== []) {
            $this->events->dispatch(new InvalidateProductCache($changed, false));
        }
    }

    /** @return list<string> */
    private function repairAccessors(ProductIndexerEvent $event): array
    {
        $ids = $event->getIds();
        if ($ids === []) {
            return [];
        }

        $versionId = $event->getContext()->getVersionId();
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT DISTINCT
                    LOWER(HEX(parent.id)) AS id,
                    LOWER(HEX(parent.version_id)) AS version_id,
                    parent.cheapest_price,
                    parent.cheapest_price_accessor
                FROM product changed
                INNER JOIN product parent
                    ON parent.id = COALESCE(changed.parent_id, changed.id)
                    AND parent.version_id = changed.version_id
                WHERE changed.id IN (:ids)
                    AND changed.version_id = :version
                    AND parent.parent_id IS NULL
                    AND parent.child_count > 0
                    AND parent.cheapest_price IS NOT NULL
                SQL,
            [
                'ids' => Uuid::fromHexToBytesList($ids),
                'version' => Uuid::fromHexToBytes($versionId),
            ],
            [
                'ids' => ArrayParameterType::BINARY,
                'version' => ParameterType::BINARY,
            ],
        );

        $changed = [];
        foreach ($rows as $row) {
            $source = $row['cheapest_price'] ?? null;
            if (!is_string($source)) {
                continue;
            }
            $payload = ParentPriceAccessor::containerPayload($source);
            if ($payload === null) {
                continue;
            }
            $accessor = ParentPriceAccessor::fromContainer($payload[0], $payload[1]);
            if ($accessor === []) {
                continue;
            }
            $stored = json_decode((string) ($row['cheapest_price_accessor'] ?? ''), true);
            if (is_array($stored) && $stored == $accessor) {
                continue;
            }
            $encoded = json_encode($accessor, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $updated = $this->connection->executeStatement(
                <<<'SQL'
                    UPDATE product
                    SET cheapest_price_accessor = :accessor
                    WHERE id = :id
                        AND version_id = :version
                        AND cheapest_price = :source
                        AND (cheapest_price_accessor IS NULL OR cheapest_price_accessor <> :accessor)
                    SQL,
                [
                    'accessor' => $encoded,
                    'id' => Uuid::fromHexToBytes((string) $row['id']),
                    'version' => Uuid::fromHexToBytes((string) $row['version_id']),
                    'source' => $source,
                ],
                [
                    'id' => ParameterType::BINARY,
                    'version' => ParameterType::BINARY,
                    'source' => ParameterType::BINARY,
                ],
            );
            if ($updated > 0) {
                $changed[(string) $row['id']] = true;
            }
        }

        return array_keys($changed);
    }
}
