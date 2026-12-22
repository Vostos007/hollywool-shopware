<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Atomic club point budget caps, read inside the awarding transaction. Three caps
 * per sales channel: a total allowance before the customer's first paid order, a
 * monthly allowance per customer and a monthly stop-cock for the whole channel;
 * 0 switches a cap off, and a channel without any cap answers unlimited (null)
 * without touching the database.
 *
 * remainingForAward() locks in a strict order — first the customer's engage_profile
 * row FOR UPDATE, then the channel's engage_budget_month row FOR UPDATE — so every
 * caller takes the locks in the same order and no pair of parallel awards
 * deadlocks. Every read is a locking current read (FOR UPDATE), never a snapshot
 * read: under REPEATABLE READ a plain SELECT sees the transaction's stale snapshot
 * and misses awards another caller committed in the meantime. Both locked rows are
 * taken check-first — the locking SELECT runs before any INSERT IGNORE — because an
 * unconditional INSERT IGNORE on an existing row takes a shared lock and then
 * upgrades it to exclusive, and two such upgrades on the same row deadlock
 * (InnoDB 1213). The tightest remaining allowance over all active caps is computed
 * from the daily points ledger (engage_points_day), the single source of truth,
 * and never goes below 0.
 */
class BudgetCapService
{
    private readonly \Closure $now;

    public function __construct(
        private readonly EngageConfig $config,
        private readonly ProfileStore $profiles,
        private readonly Connection $connection,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /** True when at least one of the three caps is configured for the channel. */
    public function hasAnyCap(string $salesChannelId): bool
    {
        return $this->config->capPreFirstOrderPoints($salesChannelId) > 0
            || $this->config->capMonthlyCustomerPoints($salesChannelId) > 0
            || $this->config->capMonthlyClubPoints($salesChannelId) > 0;
    }

    /** @return array{used: int, limit: int}|null */
    public function monthlyCustomerUsage(string $customerId, string $salesChannelId): ?array
    {
        $limit = $this->config->capMonthlyCustomerPoints($salesChannelId);
        if ($limit <= 0) {
            return null;
        }
        $local = ($this->now)()->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $used = $this->readCustomerMonth(Uuid::fromHexToBytes($customerId), [
            's' => Uuid::fromHexToBytes($salesChannelId),
            'start' => $local->format('Y-m-01'),
            'end' => $local->modify('first day of next month')->format('Y-m-01'),
        ]);

        return ['used' => $used, 'limit' => $limit];
    }

    /**
     * Read-only estimate for the club button. A null result means no applicable cap.
     * The award still checks the current allowance under lock.
     */
    public function remainingForCustomer(string $customerId, string $salesChannelId): ?int
    {
        $preOrderCap = $this->config->capPreFirstOrderPoints($salesChannelId);
        $monthlyCustomerCap = $this->config->capMonthlyCustomerPoints($salesChannelId);
        $monthlyClubCap = $this->config->capMonthlyClubPoints($salesChannelId);
        if ($preOrderCap === 0 && $monthlyCustomerCap === 0 && $monthlyClubCap === 0) {
            return null;
        }

        $customer = ['c' => Uuid::fromHexToBytes($customerId), 's' => Uuid::fromHexToBytes($salesChannelId)];
        $local = ($this->now)()->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $month = [
            's' => $customer['s'],
            'start' => $local->format('Y-m-01'),
            'end' => $local->modify('first day of next month')->format('Y-m-01'),
        ];
        $preOrderUsed = null;
        if ($preOrderCap > 0 && !$this->hasPaidOrder($customerId, $salesChannelId)) {
            $preOrderUsed = (int) $this->connection->fetchOne(
                'SELECT COALESCE(SUM(`points`), 0) FROM `engage_points_day`
                 WHERE `customer_id` = :c AND `sales_channel_id` = :s',
                $customer,
            );
        }
        $usedMonth = null;
        if ($monthlyCustomerCap > 0) {
            $usedMonth = $this->readCustomerMonth($customer['c'], $month);
        }
        $clubUsed = null;
        if ($monthlyClubCap > 0) {
            $clubUsed = (int) $this->connection->fetchOne(
                'SELECT COALESCE(SUM(`points`), 0) FROM `engage_points_day`
                 WHERE `sales_channel_id` = :s AND `day_date` >= :start AND `day_date` < :end',
                $month,
            );
        }

        $allowed = self::remaining($preOrderCap, $preOrderUsed, $monthlyCustomerCap, $usedMonth, $monthlyClubCap, $clubUsed);

        return $allowed === PHP_INT_MAX ? null : $allowed;
    }

    /** A live-version order of the customer in the channel whose transaction sits
     * in the paid state, read over the standard core tables only. */
    public function hasPaidOrder(string $customerId, string $salesChannelId): bool
    {
        return $this->connection->fetchOne(
            'SELECT `o`.`id` FROM `order` `o`
             INNER JOIN `order_customer` `oc` ON `oc`.`order_id` = `o`.`id` AND `oc`.`order_version_id` = `o`.`version_id` AND `oc`.`version_id` = `o`.`version_id`
             INNER JOIN `order_transaction` `ot` ON `ot`.`order_id` = `o`.`id` AND `ot`.`order_version_id` = `o`.`version_id` AND `ot`.`version_id` = `o`.`version_id`
             INNER JOIN `state_machine_state` `sms` ON `sms`.`id` = `ot`.`state_id`
             WHERE `o`.`version_id` = :liveVersion
               AND `o`.`sales_channel_id` = :s
               AND `oc`.`customer_id` = :c
               AND `sms`.`technical_name` = \'paid\'
             LIMIT 1',
            [
                'liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                's' => Uuid::fromHexToBytes($salesChannelId),
                'c' => Uuid::fromHexToBytes($customerId),
            ],
        ) !== false;
    }

    /**
     * The tightest remaining allowance for an award of requestedPoints over all
     * active caps of the channel, or null when no cap is configured (unlimited).
     * Must run inside the transaction that writes the award: the FOR UPDATE reads
     * below hold their rows until the award decision commits or rolls back.
     *
     * @return int|null
     */
    public function remainingForAward(string $customerId, string $salesChannelId, int $requestedPoints, ?\DateTimeImmutable $now = null): ?int
    {
        if (!$this->hasAnyCap($salesChannelId)) {
            return null;
        }
        $moment = $now ?? ($this->now)();
        $local = $moment->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $preOrderCap = $this->config->capPreFirstOrderPoints($salesChannelId);
        $monthlyCustomerCap = $this->config->capMonthlyCustomerPoints($salesChannelId);
        $monthlyClubCap = $this->config->capMonthlyClubPoints($salesChannelId);
        $customerBytes = Uuid::fromHexToBytes($customerId);
        $channelBytes = Uuid::fromHexToBytes($salesChannelId);
        $monthKey = $local->format('Y-m');
        $monthStart = $local->format('Y-m-01');
        $nextMonthStart = $local->modify('first day of next month')->format('Y-m-01');

        // Lock order: the customer row first, the channel counter second. Every
        // caller takes them in this order, so parallel awards queue up instead of
        // crossing locks. Single atomic INSERT ... ON DUPLICATE KEY UPDATE takes an
        // exclusive X-lock directly on both absent and existing PK rows: no prior
        // gap lock from SELECT ... FOR UPDATE on an absent row, and no S->X lock
        // upgrade from INSERT IGNORE on an existing row.
        if ($preOrderCap > 0 || $monthlyCustomerCap > 0) {
            $this->connection->executeStatement(
                'INSERT INTO `engage_profile` (`customer_id`, `sales_channel_id`, `joined_at`, `created_at`)
                 VALUES (:c, :s, :n, :n)
                 ON DUPLICATE KEY UPDATE `customer_id` = `customer_id`',
                ['c' => $customerBytes, 's' => $channelBytes, 'n' => self::stored($moment)],
            );
        }
        $clubUsed = null;
        if ($monthlyClubCap > 0) {
            $this->connection->executeStatement(
                'INSERT INTO `engage_budget_month` (`sales_channel_id`, `month_key`, `points`, `updated_at`)
                 VALUES (:s, :m, 0, :n)
                 ON DUPLICATE KEY UPDATE `points` = `points`',
                ['s' => $channelBytes, 'm' => $monthKey, 'n' => self::stored($moment)],
            );
            // The daily ledger is the single source of truth for the month: a
            // current read counts points already issued this month even when the
            // club cap was switched on only today, mid-month.
            $clubUsed = (int) $this->connection->fetchOne(
                'SELECT COALESCE(SUM(`points`), 0) FROM `engage_points_day`
                 WHERE `sales_channel_id` = :s AND `day_date` >= :start AND `day_date` < :end FOR UPDATE',
                ['s' => $channelBytes, 'start' => $monthStart, 'end' => $nextMonthStart],
            );
        }

        $preOrderUsed = null;
        if ($preOrderCap > 0 && !$this->hasPaidOrder($customerId, $salesChannelId)) {
            $preOrderUsed = (int) $this->connection->fetchOne(
                'SELECT COALESCE(SUM(`points`), 0) FROM `engage_points_day`
                 WHERE `customer_id` = :c AND `sales_channel_id` = :s FOR UPDATE',
                ['c' => $customerBytes, 's' => $channelBytes],
            );
        }
        $usedMonth = null;
        if ($monthlyCustomerCap > 0) {
            $usedMonth = (int) $this->connection->fetchOne(
                'SELECT COALESCE(SUM(`points`), 0) FROM `engage_points_day`
                 WHERE `customer_id` = :c AND `sales_channel_id` = :s
                   AND `day_date` >= :start AND `day_date` < :end FOR UPDATE',
                ['c' => $customerBytes, 's' => $channelBytes, 'start' => $monthStart, 'end' => $nextMonthStart],
            );
        }
        $allowed = self::remaining($preOrderCap, $preOrderUsed, $monthlyCustomerCap, $usedMonth, $monthlyClubCap, $clubUsed);

        return min(max(0, $requestedPoints), $allowed);
    }

    /**
     * Keeps the channel's monthly counter in step with the award just written.
     * Only when the club stop-cock is configured; the caller runs this inside the
     * same transaction as the award, so a rollback reverts the counter together
     * with the award. The counter is rewritten from the exact sum of the daily
     * ledger — its source of truth — so a cap turned on mid-month never leaves
     * the counter behind the points already issued that month.
     */
    public function recordClubAward(string $salesChannelId, int $points, ?\DateTimeImmutable $now = null): void
    {
        if ($points <= 0 || $this->config->capMonthlyClubPoints($salesChannelId) <= 0) {
            return;
        }
        $moment = $now ?? ($this->now)();
        $local = $moment->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $sum = (int) $this->connection->fetchOne(
            'SELECT COALESCE(SUM(`points`), 0) FROM `engage_points_day`
             WHERE `sales_channel_id` = :s AND `day_date` >= :start AND `day_date` < :end FOR UPDATE',
            [
                's' => Uuid::fromHexToBytes($salesChannelId),
                'start' => $local->format('Y-m-01'),
                'end' => $local->modify('first day of next month')->format('Y-m-01'),
            ],
        );
        $this->connection->executeStatement(
            'INSERT INTO `engage_budget_month` (`sales_channel_id`, `month_key`, `points`, `updated_at`)
             VALUES (:s, :m, :p, :n)
             ON DUPLICATE KEY UPDATE `points` = VALUES(`points`), `updated_at` = VALUES(`updated_at`)',
            ['s' => Uuid::fromHexToBytes($salesChannelId), 'm' => $local->format('Y-m'), 'p' => $sum, 'n' => self::stored($moment)],
        );
    }

    /** A null usage skips a cap that is switched off or no longer applies. */
    private static function remaining(int $preOrderCap, ?int $preOrderUsed, int $monthlyCustomerCap, ?int $usedMonth, int $monthlyClubCap, ?int $clubUsed): int
    {
        return min(
            $preOrderUsed === null ? PHP_INT_MAX : max(0, $preOrderCap - $preOrderUsed),
            $usedMonth === null ? PHP_INT_MAX : max(0, $monthlyCustomerCap - $usedMonth),
            $clubUsed === null ? PHP_INT_MAX : max(0, $monthlyClubCap - $clubUsed),
        );
    }

    /** @param array{s: string, start: string, end: string} $month */
    private function readCustomerMonth(string $customerBytes, array $month): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COALESCE(SUM(`points`), 0) FROM `engage_points_day`
             WHERE `customer_id` = :c AND `sales_channel_id` = :s
               AND `day_date` >= :start AND `day_date` < :end',
            ['c' => $customerBytes] + $month,
        );
    }

    private static function stored(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
