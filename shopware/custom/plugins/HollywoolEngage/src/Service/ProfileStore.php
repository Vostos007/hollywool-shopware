<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/** One participation row per customer; the club page creates it on the first visit. */
class ProfileStore
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * INSERT IGNORE, not a read-then-insert: the primary key owns the "one row per
     * customer" rule, and a repeat visit stays silent instead of racing another request.
     */
    public function ensureProfile(string $customerId, string $salesChannelId): void
    {
        $this->connection->executeStatement(
            'INSERT IGNORE INTO `engage_profile` (`customer_id`, `sales_channel_id`, `joined_at`, `created_at`)
             VALUES (:c, :s, :n, :n)',
            [
                'c' => Uuid::fromHexToBytes($customerId),
                's' => Uuid::fromHexToBytes($salesChannelId),
                'n' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ],
        );
    }
}
