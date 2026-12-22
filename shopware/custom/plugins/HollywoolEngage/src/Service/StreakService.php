<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

final class StreakService
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly Connection $connection,
    ) {
    }

    /**
     * Records the customer's club day idempotently in the channel's time zone:
     * a second call on the same day is a clean no-op. Returns the new streak when
     * the day row was inserted, and null when the streak flag is off, today was
     * already recorded, or a parallel call won the INSERT IGNORE race. The
     * milestone bonus stays with DayStreakLedger, which knows the award context.
     */
    public function recordDay(string $customerId, string $salesChannelId, \DateTimeImmutable $now): ?int
    {
        if (!$this->config->streak($salesChannelId)) {
            return null;
        }

        $local = $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $day = $local->format('Y-m-d');
        $customer = Uuid::fromHexToBytes($customerId);
        if ($this->connection->fetchOne(
            'SELECT `streak` FROM `engage_day_streak` WHERE `customer_id` = :c AND `day_date` = :d',
            ['c' => $customer, 'd' => $day],
        ) !== false) {
            return null;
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

        return $inserted === 1 ? $streak : null;
    }

    /**
     * The recorded day row as it stands: the streak it holds and whether today's
     * milestone bonus slot was already claimed (updated_at is NULL until the
     * bonus is issued, so a 0-point game that recorded the day never steals the
     * bonus from a later positive award on the same day).
     *
     * @return array{streak: int, bonusAwarded: bool}|null
     */
    public function dayState(string $customerId, string $salesChannelId, \DateTimeImmutable $now): ?array
    {
        $local = $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $row = $this->connection->fetchAssociative(
            'SELECT `streak`, `updated_at` FROM `engage_day_streak` WHERE `customer_id` = :c AND `day_date` = :d FOR UPDATE',
            ['c' => Uuid::fromHexToBytes($customerId), 'd' => $local->format('Y-m-d')],
        );
        if ($row === false) {
            return null;
        }

        return ['streak' => (int) $row['streak'], 'bonusAwarded' => $row['updated_at'] !== null];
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
