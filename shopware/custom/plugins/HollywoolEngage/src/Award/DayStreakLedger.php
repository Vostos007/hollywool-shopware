<?php declare(strict_types=1);

namespace Hollywool\Engage\Award;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Service\EngageConfig;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;

final class DayStreakLedger implements AwardPort
{
    private readonly \Closure $now;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly AwardPort $inner,
        private readonly Connection $connection,
        private readonly EngageConfig $config,
        ?\Closure $now = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
        $this->logger = $logger ?? new NullLogger();
    }

    public function award(string $customerId, string $actionKey, string $referenceId, int $points, string $salesChannelId, Context $context, array $payload = []): bool
    {
        $awarded = $this->inner->award($customerId, $actionKey, $referenceId, $points, $salesChannelId, $context, $payload);
        if (!$awarded || $points <= 0 || !$this->config->streak($salesChannelId)) {
            return $awarded;
        }

        $local = ($this->now)()->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $day = $local->format('Y-m-d');
        $customer = Uuid::fromHexToBytes($customerId);
        if ($this->connection->fetchOne(
            'SELECT `streak` FROM `engage_day_streak` WHERE `customer_id` = :c AND `day_date` = :d',
            ['c' => $customer, 'd' => $day],
        ) !== false) {
            return $awarded;
        }

        $previous = $local->modify('-1 day')->format('Y-m-d');
        $streak = (int) $this->connection->fetchOne(
            'SELECT `streak` FROM `engage_day_streak` WHERE `customer_id` = :c AND `day_date` = :d',
            ['c' => $customer, 'd' => $previous],
        ) + 1;
        $inserted = $this->connection->executeStatement(
            'INSERT IGNORE INTO `engage_day_streak` (`customer_id`, `day_date`, `streak`, `created_at`, `updated_at`)
             VALUES (:c, :d, :s, :n, NULL)',
            ['c' => $customer, 'd' => $day, 's' => $streak, 'n' => $local->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT)],
        );
        if ($inserted !== 1) {
            return $awarded;
        }

        $every = $this->config->streakBonusEvery($salesChannelId);
        $bonus = $this->config->streakBonusPoints($salesChannelId);
        if ($every > 0 && $streak % $every === 0 && $bonus > 0 && $this->config->awarding($salesChannelId)) {
            AwardCall::call(
                fn (): bool => (bool) $this->connection->transactional(
                    fn (): bool => $this->inner->award($customerId, 'streak_bonus', 'streak:' . $day, $bonus, $salesChannelId, $context, []),
                ),
                'streak_bonus',
                $this->logger,
            );
        }

        return $awarded;
    }
}
