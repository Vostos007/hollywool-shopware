<?php declare(strict_types=1);

namespace Hollywool\Engage\Award;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Service\EngageConfig;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Decorator around the concrete AwardPort: records accepted positive awards into
 * the daily points ledger in the sales channel's configured time zone. Refusals
 * (false) and infrastructure exceptions from the inner port are passed through
 * untouched without writing to the ledger.
 */
final class PointsLedger implements TimedAwardPort
{
    private readonly \Closure $now;

    public function __construct(
        private readonly AwardPort $inner,
        private readonly Connection $connection,
        private readonly EngageConfig $config,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
    {
        return $this->awardAt($customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, ($this->now)(), $payload);
    }

    public function awardAt(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, \DateTimeImmutable $moment, array $payload = []): bool
    {
        $awarded = $this->inner instanceof TimedAwardPort
            ? $this->inner->awardAt($customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, $moment, $payload)
            : $this->inner->award($customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, $payload);
        if (!$awarded || $points <= 0) {
            return $awarded;
        }

        $day = $moment->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)))->format('Y-m-d');
        $stamp = $moment->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $this->connection->executeStatement(
            'INSERT INTO `engage_points_day` (`customer_id`, `sales_channel_id`, `day_date`, `points`, `created_at`, `updated_at`)
             VALUES (:c, :s, :d, :p, :n, :n)
             ON DUPLICATE KEY UPDATE `points` = `points` + VALUES(`points`), `updated_at` = VALUES(`updated_at`)',
            [
                'c' => Uuid::fromHexToBytes($customerId),
                's' => Uuid::fromHexToBytes($salesChannelId),
                'd' => $day,
                'p' => $points,
                'n' => $stamp,
            ],
        );

        return true;
    }
}
