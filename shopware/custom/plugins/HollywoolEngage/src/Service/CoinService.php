<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Signed coin journal, independent of monetary rewards. Coins cannot be exchanged
 * for points, discounts, promotions or money. Their only use is club energy.
 */
class CoinService
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function earn(string $customerId, int $delta, string $reason, string $reference, \DateTimeImmutable $now): bool
    {
        if ($delta === 0 || \strlen($reason) > 32 || $reason === '' || \strlen($reference) > 64 || $reference === '') {
            throw new \InvalidArgumentException('a coin entry needs a nonzero delta, reason and reference');
        }

        return $this->connection->executeStatement(
            'INSERT IGNORE INTO `engage_coin` (`id`, `customer_id`, `delta`, `reason`, `reference`, `created_at`)
             VALUES (:id, :c, :d, :r, :ref, :n)',
            [
                'id' => random_bytes(16),
                'c' => Uuid::fromHexToBytes($customerId),
                'd' => $delta,
                'r' => $reason,
                'ref' => $reference,
                'n' => $now->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ],
        ) === 1;
    }

    public function balance(string $customerId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COALESCE(SUM(`delta`), 0) FROM `engage_coin` WHERE `customer_id` = :c',
            ['c' => Uuid::fromHexToBytes($customerId)],
        );
    }
}
