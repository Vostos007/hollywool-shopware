<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Seo\Event\SeoUrlUpdateEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Owner model 2026-09-30: the substitute verdict is computed once per family and
 * may lie dormant for two weeks (CACHE_TTL). It is flushed ONLY by structural
 * product writes - the 15-minute stock sync writes carry nothing but {id, stock}
 * and must never wake the pipeline. Everything a real edit touches (name, price,
 * customFields, active, properties, new colourway children) carries at least one
 * key outside the noise set and flushes the family verdict immediately.
 */
class YarnSubstitutesCacheInvalidator implements EventSubscriberInterface
{
    /** Fields that carry no substitute-relevant signal. Everything else is structural. */
    private const NOISE_FIELDS = [
        'id' => true,
        'versionId' => true,
        'stock' => true,
        'availableStock' => true,
        'expectedStock' => true,
        'restockTime' => true,
        'updatedAt' => true,
        'updatedAtTs' => true,
    ];

    public function __construct(
        private readonly TagAwareAdapterInterface $cache,
        private readonly Connection $connection
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            EntityWrittenContainerEvent::class => 'onWritten',
            SeoUrlUpdateEvent::class => 'onSeoUrlUpdated',
        ];
    }

    public function onSeoUrlUpdated(SeoUrlUpdateEvent $event): void
    {
        $this->cache->invalidateTags([YarnSubstitutesSubscriber::GUIDE_SLUG_TAG]);
    }

    public function onWritten(EntityWrittenContainerEvent $event): void
    {
        $tags = [];
        foreach ($event->getEvents() as $nested) {
            if (!$nested instanceof EntityWrittenEvent) {
                continue;
            }
            if ($nested->getEntityName() === 'seo_url') {
                $tags[YarnSubstitutesSubscriber::GUIDE_SLUG_TAG] = true;
                continue;
            }
            if (\in_array($nested->getEntityName(), ['property_group_option', 'property_group_option_translation', 'property_group', 'property_group_translation'], true)) {
                $tags[YarnSubstitutesSubscriber::ALL_TAG] = true;
                continue;
            }
            if (!\in_array($nested->getEntityName(), ['product', 'product_property', 'product_translation', 'product_category'], true)) {
                continue;
            }
            foreach ($nested->getWriteResults() as $result) {
                $payload = $result->getPayload();
                $deleted = $nested instanceof EntityDeletedEvent;
                if ($nested->getEntityName() === 'product_translation') {
                    if ($deleted || !\is_array($payload) || array_is_list($payload) || $this->hasFactWrite($payload)) {
                        $tags[YarnSubstitutesSubscriber::ALL_TAG] = true;
                    }
                    continue;
                }
                if (!\is_array($payload)) {
                    $tags[YarnSubstitutesSubscriber::ALL_TAG] = true;
                    continue;
                }
                if (\in_array($nested->getEntityName(), ['product_property', 'product_category'], true)) {
                    $key = $result->getPrimaryKey();
                    $productId = $payload['productId'] ?? (\is_array($key) ? ($key['productId'] ?? null) : null);
                    $familyPayload = ['id' => $productId, 'properties' => true];
                    $factsChanged = true;
                } else {
                    if ($deleted && !isset($payload['id'])) {
                        $key = $result->getPrimaryKey();
                        $payload['id'] = \is_array($key) ? ($key['id'] ?? null) : $key;
                    }
                    $familyPayload = $deleted ? array_merge($payload, ['deleted' => true]) : $payload;
                    $factsChanged = $deleted || $this->hasFactWrite($payload);
                }
                foreach ($this->familyTagsFor($familyPayload) as $tag) {
                    $tags[$tag] = true;
                }
                if ($factsChanged) {
                    $tags[YarnSubstitutesSubscriber::ALL_TAG] = true;
                }
            }
        }

        if ($tags !== []) {
            $this->cache->invalidateTags(array_keys($tags));
        }
    }

    private function hasFactWrite(array $payload): bool
    {
        // DAL payloads carry no previous active value; fail closed without a DB read.
        foreach (['active', 'parentId', 'name', 'productNumber', 'properties', 'propertyIds', 'categoryTree', 'categories', 'categoryIds'] as $field) {
            if (array_key_exists($field, $payload)) {
                return true;
            }
        }
        if (array_key_exists('customFields', $payload)
            && (!\is_array($payload['customFields']) || array_is_list($payload['customFields']))) {
            return true;
        }
        foreach (array_keys($payload['customFields'] ?? []) as $key) {
            if (!\is_string($key) || str_starts_with($key, 'hollywool_yarn_specs_')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pure decision core (probe-tested without Shopware runtime): map one product
     * write payload to the family tag(s) it must flush. Stock-only writes map to
     * nothing; structural writes map to the family (parentId from the payload, or
     * resolved from the database for variant writes that do not carry it).
     *
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    public function familyTagsFor(array $payload): array
    {
        if ($payload === []) {
            return [];
        }

        $structural = false;
        foreach (array_keys($payload) as $key) {
            if (!isset(self::NOISE_FIELDS[$key])) {
                $structural = true;
                break;
            }
        }
        if (!$structural) {
            return [];
        }

        $familyId = $payload['parentId'] ?? null;
        if (\is_string($familyId) && $familyId !== '') {
            return [YarnSubstitutesSubscriber::FAMILY_TAG_PREFIX . $familyId];
        }

        $id = $payload['id'] ?? null;
        if (!\is_string($id) || $id === '') {
            return [];
        }

        // Variant edits (Option-N renames, spec fixes on a colourway) arrive
        // without parentId - resolve the family with one indexed lookup.
        $parentId = $this->connection->fetchOne(
            'SELECT LOWER(HEX(parent_id)) FROM product WHERE id = UNHEX(:id) AND parent_id IS NOT NULL',
            ['id' => $id]
        );
        if (\is_string($parentId) && $parentId !== '') {
            return [YarnSubstitutesSubscriber::FAMILY_TAG_PREFIX . $parentId];
        }

        // A parent (or standalone) product edit flushes by its own id.
        return [YarnSubstitutesSubscriber::FAMILY_TAG_PREFIX . $id];
    }
}
