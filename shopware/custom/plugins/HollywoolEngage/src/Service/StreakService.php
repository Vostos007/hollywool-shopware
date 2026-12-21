<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

final class StreakService
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly Connection $connection,
    ) {
    }

    /** @return array{enabled: bool, current: int, best: int, bonusEvery: int, nextBonusIn: int|null, bonusPoints: int} */
    public function state(string $customerId, string $salesChannelId, \DateTimeImmutable $now): array
    {
        $local = $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $customer = Uuid::fromHexToBytes($customerId);
        $today = $this->streakFor($customer, $local->format('Y-m-d'));
        $current = $today === false ? $this->streakFor($customer, $local->modify('-1 day')->format('Y-m-d')) : $today;
        $current = $current === false ? 0 : (int) $current;
        $best = (int) $this->connection->fetchOne(
            'SELECT COALESCE(MAX(`streak`), 0) FROM `engage_day_streak` WHERE `customer_id` = :c',
            ['c' => $customer],
        );
        $every = $this->config->streakBonusEvery($salesChannelId);
        $points = $this->config->streakBonusPoints($salesChannelId);

        return [
            'enabled' => $this->config->streak($salesChannelId),
            'current' => $current,
            'best' => $best,
            'bonusEvery' => $every,
            'nextBonusIn' => $this->config->awarding($salesChannelId) && $every > 0 && $points > 0 ? $every - $current % $every : null,
            'bonusPoints' => $points,
        ];
    }

    private function streakFor(string $customer, string $day): int|false
    {
        $value = $this->connection->fetchOne(
            'SELECT `streak` FROM `engage_day_streak` WHERE `customer_id` = :c AND `day_date` = :d',
            ['c' => $customer, 'd' => $day],
        );

        return $value === false ? false : (int) $value;
    }
}
