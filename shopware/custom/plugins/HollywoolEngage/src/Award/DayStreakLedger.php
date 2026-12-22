<?php declare(strict_types=1);

namespace Hollywool\Engage\Award;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\StreakService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;

final class DayStreakLedger implements TimedAwardPort
{
    private readonly \Closure $now;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly AwardPort $inner,
        private readonly Connection $connection,
        private readonly EngageConfig $config,
        ?\Closure $now = null,
        ?LoggerInterface $logger = null,
        private readonly ?StreakService $streaks = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
        $this->logger = $logger ?? new NullLogger();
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
        if (!$awarded || $points <= 0 || !$this->config->streak($salesChannelId)) {
            return $awarded;
        }

        // The day row and the GameSessionService record share one idempotent
        // write, so a game that already recorded the day never double-counts.
        $streaks = $this->streaks ?? new StreakService($this->config, $this->connection);
        $streak = $streaks->recordDay($customerId, $salesChannelId, $moment);
        if ($streak === null) {
            // The day row already exists — an earlier award (even a 0-point game)
            // recorded it. Its updated_at is still the unclaimed bonus slot.
            $state = $streaks->dayState($customerId, $salesChannelId, $moment);
            if ($state === null || $state['bonusAwarded']) {
                return $awarded;
            }
            $streak = $state['streak'];
        }

        $every = $this->config->streakBonusEvery($salesChannelId);
        $bonus = $this->config->streakBonusPoints($salesChannelId);
        if ($every > 0 && $streak % $every === 0 && $bonus > 0 && $this->config->awarding($salesChannelId)) {
            $day = $moment->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)))->format('Y-m-d');
            $stamp = $moment->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
            $customerBytes = Uuid::fromHexToBytes($customerId);
            AwardCall::call(
                fn (): bool => (bool) $this->connection->transactional(
                    function () use ($customerId, $customerBytes, $day, $stamp, $bonus, $salesChannelId, $context, $moment): bool {
                        // updated_at is the atomic claim of today's bonus slot: the
                        // first award that flips NULL to a stamp owns the milestone.
                        $claimed = $this->connection->executeStatement(
                            'UPDATE `engage_day_streak` SET `updated_at` = :n WHERE `customer_id` = :c AND `day_date` = :d AND `updated_at` IS NULL',
                            ['n' => $stamp, 'c' => $customerBytes, 'd' => $day],
                        );
                        if ($claimed !== 1) {
                            return false;
                        }
                        $issued = $this->inner instanceof TimedAwardPort
                            ? $this->inner->awardAt($customerId, 'streak_bonus', 'streak:' . $day, $bonus, $salesChannelId, $context, $moment, [])
                            : $this->inner->award($customerId, 'streak_bonus', 'streak:' . $day, $bonus, $salesChannelId, $context, []);
                        if (!$issued) {
                            // A refusal (cap hit) frees the slot again without an
                            // error: a later award may retry the bonus. An exception
                            // rolls the claim back with the transaction.
                            $this->connection->executeStatement(
                                'UPDATE `engage_day_streak` SET `updated_at` = NULL WHERE `customer_id` = :c AND `day_date` = :d',
                                ['c' => $customerBytes, 'd' => $day],
                            );

                            return false;
                        }

                        return true;
                    },
                ),
                'streak_bonus',
                $this->logger,
            );
        }

        return $awarded;
    }
}
