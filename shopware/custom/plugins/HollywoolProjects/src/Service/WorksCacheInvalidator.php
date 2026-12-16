<?php declare(strict_types=1);

namespace Hollywool\Projects\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The product page carries a "works" block and is served from the HTTP cache. When a work
 * appears, is withdrawn or is hidden, the pages of the pattern and of every material (and of
 * their parents, whose variants share the block) must be rebuilt. Tags are read BEFORE the
 * change, because a withdraw clears the revisions that name the products, and flushed AFTER it.
 */
class WorksCacheInvalidator
{
    public function __construct(private readonly ProjectStore $store, private readonly Connection $db, private readonly CacheInvalidator $invalidator)
    {
    }

    /** @return list<string> */
    public function tagsFor(string $projectId): array
    {
        $project = $this->store->findAny($projectId);
        if ($project === null) {
            return [];
        }
        $ids = [];
        foreach (['published_revision', 'pending_revision'] as $column) {
            if (!empty($project[$column])) {
                $ids = [...$ids, ...self::productIds(json_decode((string) $project[$column], true) ?: [])];
            }
        }

        return $this->tags($ids);
    }

    /**
     * @param array<string,mixed> $snapshot
     *
     * @return list<string>
     */
    public static function productIds(array $snapshot): array
    {
        $ids = [];
        if (!empty($snapshot['patternProductId'])) {
            $ids[] = $snapshot['patternProductId'];
        }
        foreach ($snapshot['materials'] ?? [] as $material) {
            if (!empty($material['productId'])) {
                $ids[] = $material['productId'];
            }
        }

        return array_values(array_unique(array_filter($ids, static fn ($i) => \is_string($i) && preg_match('/^[0-9a-f]{32}$/', $i) === 1)));
    }

    /** @param list<string> $ids @return list<string> */
    private function tags(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $parents = $this->db->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(`parent_id`)) FROM `product` WHERE `id` IN (:ids) AND `parent_id` IS NOT NULL AND `version_id` = :v',
            ['ids' => array_map([Uuid::class, 'fromHexToBytes'], $ids), 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['ids' => ArrayParameterType::BINARY],
        );

        return array_map(static fn (string $id) => 'product-' . $id, array_values(array_unique([...$ids, ...$parents])));
    }

    /** @param list<string> $tags */
    public function flush(array $tags): void
    {
        if ($tags !== []) {
            // force: Shopware delays invalidation by default; a withdrawn or hidden work must
            // leave the cached product pages at once.
            $this->invalidator->invalidate($tags, true);
        }
    }
}
