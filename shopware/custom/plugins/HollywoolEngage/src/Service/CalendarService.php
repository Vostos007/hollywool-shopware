<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Award\AwardCall;
use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\PromotionPrizeIssuer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Calendar doors and streaks. The server knows the day itself: the door number comes
 * from the configured time zone, never from the request. One opening row per customer
 * and day (primary key, INSERT IGNORE first); the whole opening runs in a retryable
 * transaction, so a refused prize leaves no row behind. Retryable database
 * exceptions climb out to RetryableTransaction; any other award port error is
 * logged once at error level and handled as a refusal.
 *
 * Door days are the days 1 to 24 that carry a door in the current plan: the streak
 * walks the plan, days without a door answer noDoor and never break the run.
 * The retryable transaction may run the opening closure more than once, so the prize
 * issuers must be idempotent.

 */
class CalendarService
{
    private const TABLE = 'engage_calendar_opening';

    public function __construct(
        private readonly EngageConfig $config,
        private readonly AwardPort $awards,
        private readonly Connection $connection,
        private readonly PromotionPrizeIssuer $promotions,
        // The container autowires the shared logger; the default keeps a manual
        // construction (the skeleton self-test) working without one.
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Page state for the member: enabled, date (the Y-m-d day the grid was built for,
     * null when the calendar is off or the plan is not configured), today (door number
     * or null, null on a day without a door in the plan), 24 doors with their status
     * (future, today, opened, missed, none; opened doors carry prizeType and prizeValue,
     * none marks a day without a door in the plan) and the current streak. A plan that
     * is not configured (an empty field or an invalid string) answers the same shape as
     * a switched off calendar, so the page hides the calendar section.
     *
     * @return array{enabled: bool, canClaim: bool, claimPoints?: int|null, date: string|null, today: int|null, doors: list<array<string, mixed>>, streak: int}
     */
    public function state(string $customerId, string $salesChannelId, \DateTimeImmutable $now): array
    {
        $off = ['enabled' => false, 'canClaim' => false, 'date' => null, 'today' => null, 'doors' => [], 'streak' => 0];
        if (!$this->config->calendar($salesChannelId)) {
            return $off;
        }
        $plan = CalendarPlan::parse($this->config->calendarDoors($salesChannelId));
        if ($plan === null) {
            // The plan is not configured: the page hides the calendar section.
            return $off;
        }
        $local = $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $todayNumber = $this->doorNumber($local);
        $today = $todayNumber >= 1 && $todayNumber <= 24 && isset($plan[$todayNumber]) ? $todayNumber : null;
        $rows = $this->openedRows($customerId);
        $doors = [];
        $canClaim = false;
        $claimPoints = null;
        $year = (int) $local->format('Y');
        $month = (int) $local->format('n');
        foreach (range(1, 24) as $number) {
            $date = $local->setDate($year, $month, $number)->format('Y-m-d');
            $row = $rows[$date] ?? null;
            if ($number === $todayNumber && $row !== null && (string) $row['prize_type'] !== 'pending' && $this->needsBonusRetry($row, $salesChannelId)) {
                $canClaim = true;
                $claimPoints = $this->config->calendarStreakBonusPoints($salesChannelId);
                $doors[] = [
                    'day' => $number,
                    'status' => 'opened',
                    'prizeType' => (string) $row['prize_type'],
                    'prizeValue' => (int) $row['prize_value'],
                    'bonusPending' => true,
                ];
                continue;
            }
            if (!isset($plan[$number])) {
                // A day without a door in the plan: a passive cell, never a door.
                $doors[] = ['day' => $number, 'status' => 'none'];
                continue;
            }
            $door = ['day' => $number, 'status' => 'future'];
            // A pending row is an unfinished opening, never an opened door.
            if ($row !== null && (string) $row['prize_type'] !== 'pending') {
                $door['status'] = 'opened';
                $door['prizeType'] = (string) $row['prize_type'];
                $door['prizeValue'] = (int) $row['prize_value'];
                $door['bonusPending'] = false;
            } elseif ($today !== null && $number === $today) {
                $door['status'] = 'today';
                $plannedDoor = $plan[$number];
                $canClaim = $this->allowsDoorPrize($salesChannelId, $plannedDoor['type'])
                    && ($plannedDoor['type'] !== 'promotion' || $this->promotionPrize($salesChannelId, $plannedDoor['promotionId']) !== null);
                $claimPoints = $plannedDoor['type'] === 'points' ? $plannedDoor['value'] : 0;
            } elseif ($number < (int) $local->format('j')) {
                $door['status'] = 'missed';
            }
            $doors[] = $door;
        }

        return ['enabled' => true, 'canClaim' => $canClaim, 'claimPoints' => $claimPoints, 'date' => $local->format('Y-m-d'), 'today' => $today, 'doors' => $doors, 'streak' => $this->currentStreak($local, $rows, $plan)];
    }

    /**
     * Opens today's door. Success: ok, date, door, repeat, streak, prize (type, value,
     * issued; for a door without a prize issued stays true, there is nothing to issue;
     * a promotion door answers type promotion with its prize details) and bonus (points,
     * issued). Failure: reason noDoor (a day past the 24th or without a door in the
     * plan, both carry date; a day past the 24th answers noDoor even when the plan is not configured),
     * notConfigured (the calendar is switched off, or the plan is not usable on a day that could carry a door,
     * or a promotion door lacks its prize),
     * or awardingOff. A repeat answers the stored result, even when the door left the
     * plan; a vanished stored row answers awardingOff. A normal promotion issue error
     * rolls back and is logged; retryable database errors continue to the core retry.

     *
     * @return array<string, mixed>
     */
    public function open(string $customerId, string $salesChannelId, Context $context, \DateTimeImmutable $now): array
    {
        if (!$this->config->calendar($salesChannelId)) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        $local = $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $day = $this->doorNumber($local);
        if ($day < 1 || $day > 24) {
            return ['ok' => false, 'reason' => 'noDoor', 'date' => $local->format('Y-m-d')];
        }
        $date = $local->format('Y-m-d');
        // Short repeat path outside the transaction: a completed row answers from what
        // is stored, even when the door has left the plan or the plan is empty.
        $bytes = Uuid::fromHexToBytes($customerId);
        $stored = $this->fetchOpeningRow($bytes, $date);
        if ($stored !== false && (string) $stored['prize_type'] !== 'pending') {
            try {
                $this->retryMissingBonus($customerId, $bytes, $date, $salesChannelId, $context, $stored);

                return $this->repeatAnswer($bytes, $date, $day, $salesChannelId);
            } catch (CalendarOpeningRefused) {
                return ['ok' => false, 'reason' => 'awardingOff'];
            }
        }
        $plan = CalendarPlan::parse($this->config->calendarDoors($salesChannelId));
        if ($plan === null) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        $door = $plan[$day] ?? null;
        if ($door === null) {
            // The day has no door in the plan: like a day past the 24th, no row.
            return ['ok' => false, 'reason' => 'noDoor', 'date' => $date];
        }
        $prize = null;
        if ($door['type'] === 'promotion') {
            $prize = $this->promotionPrize($salesChannelId, $door['promotionId']);
            if ($prize === null) {
                return ['ok' => false, 'reason' => 'notConfigured'];
            }
        }

        try {
            return RetryableTransaction::retryable($this->connection, function () use ($customerId, $salesChannelId, $context, $local, $day, $date, $door, $prize, $plan): array {
                return $this->openInsideTransaction($customerId, $salesChannelId, $context, $local, $day, $date, $door, $prize, $plan);
            });
        } catch (CalendarOpeningRefused) {
            return ['ok' => false, 'reason' => 'awardingOff'];
        }
    }

    private function allowsDoorPrize(string $salesChannelId, string $type): bool
    {
        return match ($type) {
            'points' => $this->config->calendarPrizes($salesChannelId) && $this->config->awarding($salesChannelId),
            'promotion' => $this->config->calendarPromotionPrizes($salesChannelId) && $this->config->awarding($salesChannelId),
            default => true,
        };
    }

    /** @return array{type: string, value: float, days: int}|null */
    private function promotionPrize(string $salesChannelId, string $promotionId): ?array
    {
        $prizes = PromotionPrizePlan::parse($this->config->promotionPrizes($salesChannelId));

        return $prizes[$promotionId] ?? null;
    }

    /**
     * @param array{type: string, value: int, promotionId?: string} $door
     * @param array{type: string, value: float, days: int}|null $prize
     * @param array<int, array{type: string, value: int, promotionId?: string}> $plan
     *
     * @return array<string, mixed>
     */
    private function openInsideTransaction(string $customerId, string $salesChannelId, Context $context, \DateTimeImmutable $local, int $day, string $date, array $door, ?array $prize, array $plan): array
    {
        $bytes = Uuid::fromHexToBytes($customerId);
        $affected = $this->connection->executeStatement(
            'INSERT IGNORE INTO `' . self::TABLE . '`
                (`customer_id`, `day_date`, `streak_after`, `prize_type`, `prize_value`, `prize_key`, `created_at`)
             VALUES (:c, :d, 0, \'pending\', 0, NULL, :n)',
            ['c' => $bytes, 'd' => $date, 'n' => $this->timestamp()],
        );
        if ($affected === 0) {
            // Another request owns today's row: issue any missing bonus and answer from what is stored.
            $locked = $this->connection->fetchAssociative(
                'SELECT `streak_after`, `prize_type`, `bonus_issued_at`
                 FROM `' . self::TABLE . '` WHERE `customer_id` = :c AND `day_date` = :d FOR UPDATE',
                ['c' => $bytes, 'd' => $date],
            );
            if ($locked !== false && (string) $locked['prize_type'] !== 'pending' && $this->needsBonusRetry($locked, $salesChannelId)) {
                $this->issueAndSaveMissingBonus($customerId, $bytes, $date, $salesChannelId, $context, (int) $locked['streak_after']);
            }

            return $this->repeatAnswer($bytes, $date, $day, $salesChannelId);
        }

        $streak = $this->streakAfter($bytes, $local, $plan);
        $type = $door['type'];
        $value = $door['value'];
        $issued = true;
        $prizeKey = null;
        $prizePayload = null;
        $promotionAnswer = null;
        if ($type === 'points') {
            if (!$this->allowsDoorPrize($salesChannelId, $type)) {
                throw new CalendarOpeningRefused('calendar prize issuing is off');
            }
            $prizeKey = 'calendar:' . $date;
            $issued = AwardCall::call(
                fn (): bool => $this->awards->award($customerId, 'calendar_door', $prizeKey, $value, $salesChannelId, $context),
                'calendar_door',
                $this->logger,
            );
            if (!$issued) {
                throw new CalendarOpeningRefused('calendar prize refused');
            }
        }
        if ($type === 'promotion') {
            if (!$this->allowsDoorPrize($salesChannelId, $type)) {
                throw new CalendarOpeningRefused('calendar promotion prize issuing is off');
            }
            try {
                $promotion = $this->promotions->issuePersonal(
                    $customerId,
                    $salesChannelId,
                    $door['promotionId'],
                    'calendar:' . $date,
                    $local,
                    $context,
                    $prize,
                );
            } catch (\Throwable $issueError) {
                if (AwardCall::isRetryable($issueError)) {
                    // Only what the core RetryableTransaction repeats climbs back up:
                    // the retryable transaction repeats the whole opening.
                    throw $issueError;
                }
                $this->logger->error('calendar promotion prize issuing failed', [
                    'date' => $date,
                    'door' => $day,
                    'prize' => $door['promotionId'],
                    'exception' => $issueError::class,
                ]);
                throw new CalendarOpeningRefused('promotion prize issuing failed');
            }
            $prizeKey = 'promotion:' . $door['promotionId'] . ':' . $promotion['promotionId'];
            $promotionAnswer = [
                'type' => 'promotion',
                'id' => $door['promotionId'],
                'value' => $promotion['value'],
                'discountType' => $promotion['type'],
                'validUntil' => $promotion['validUntil'],
                'issued' => true,
            ];
            $prizePayload = json_encode([
                'id' => $door['promotionId'],
                'value' => $promotion['value'],
                'discountType' => $promotion['type'],
                'validUntil' => $promotion['validUntil'],
            ]);
        }

        $bonus = $this->streakBonus($customerId, $salesChannelId, $context, $streak, $date);
        $this->connection->executeStatement(
            'UPDATE `' . self::TABLE . '`
             SET `streak_after` = :streak, `prize_type` = :type, `prize_value` = :value,
                 `prize_key` = :prizeKey, `prize_payload` = :prizePayload, `issued_at` = :n,
                 `bonus_points` = :bonusPoints, `bonus_issued_at` = :bonusIssuedAt
             WHERE `customer_id` = :c AND `day_date` = :d',
            [
                'streak' => $streak,
                'type' => $type,
                'value' => $value,
                'prizeKey' => $prizeKey,
                'prizePayload' => $prizePayload,
                'n' => $this->timestamp(),
                'bonusPoints' => $bonus['points'],
                'bonusIssuedAt' => $bonus['issued'] ? $this->timestamp() : null,
                'c' => $bytes,
                'd' => $date,
            ],
        );

        return [
            'ok' => true,
            'date' => $date,
            'door' => $day,
            'repeat' => false,
            'streak' => $streak,
            'prize' => $promotionAnswer ?? ['type' => $type, 'value' => $value, 'issued' => $issued],
            'bonus' => $bonus,
            'bonusPending' => !$bonus['issued'] && $this->bonusDue($salesChannelId, $streak),
        ];
    }

    /**
     * Retries an unissued streak bonus on a repeat open when the opening succeeded
     * earlier without the bonus (e.g. after a transient award port failure).
     *
     * @param array<string, mixed> $stored
     */
    private function retryMissingBonus(string $customerId, string $bytes, string $date, string $salesChannelId, Context $context, array $stored): void
    {
        if (!$this->needsBonusRetry($stored, $salesChannelId)) {
            return;
        }
        RetryableTransaction::retryable($this->connection, function () use ($customerId, $bytes, $date, $salesChannelId, $context): void {
            $locked = $this->connection->fetchAssociative(
                'SELECT `streak_after`, `prize_type`, `bonus_issued_at`
                 FROM `' . self::TABLE . '` WHERE `customer_id` = :c AND `day_date` = :d FOR UPDATE',
                ['c' => $bytes, 'd' => $date],
            );
            if ($locked === false || (string) $locked['prize_type'] === 'pending' || !$this->needsBonusRetry($locked, $salesChannelId)) {
                return;
            }
            $this->issueAndSaveMissingBonus($customerId, $bytes, $date, $salesChannelId, $context, (int) $locked['streak_after']);
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    private function needsBonusRetry(array $row, string $salesChannelId): bool
    {
        if ($row['bonus_issued_at'] !== null) {
            return false;
        }

        return $this->bonusDue($salesChannelId, (int) $row['streak_after']);
    }

    private function bonusDue(string $salesChannelId, int $streak): bool
    {
        $every = $this->config->calendarStreakBonusEvery($salesChannelId);
        $configured = $this->config->calendarStreakBonusPoints($salesChannelId);

        return $this->config->awarding($salesChannelId) && $every > 0 && $configured > 0 && $streak > 0 && $streak % $every === 0;
    }

    private function issueAndSaveMissingBonus(string $customerId, string $bytes, string $date, string $salesChannelId, Context $context, int $streak): void
    {
        $bonus = $this->streakBonus($customerId, $salesChannelId, $context, $streak, $date);
        if (!$bonus['issued']) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE `' . self::TABLE . '`
             SET `bonus_points` = :bonusPoints, `bonus_issued_at` = :bonusIssuedAt
             WHERE `customer_id` = :c AND `day_date` = :d AND `bonus_issued_at` IS NULL',
            [
                'bonusPoints' => $bonus['points'],
                'bonusIssuedAt' => $this->timestamp(),
                'c' => $bytes,
                'd' => $date,
            ],
        );
    }

    /**
     * @return array{points: int, issued: bool}
     */
    private function streakBonus(string $customerId, string $salesChannelId, Context $context, int $streak, string $date): array
    {
        $every = $this->config->calendarStreakBonusEvery($salesChannelId);
        $configured = $this->config->calendarStreakBonusPoints($salesChannelId);
        // The awarding master switch gates the bonus: off answers points 0, issued false.
        if ($this->config->awarding($salesChannelId) && $every > 0 && $configured > 0 && $streak % $every === 0) {
            $issued = AwardCall::call(
                fn (): bool => (bool) $this->connection->transactional(
                    fn (): bool => $this->awards->award($customerId, 'calendar_streak', 'calendar-streak:' . $date, $configured, $salesChannelId, $context),
                ),
                'calendar_streak',
                $this->logger,
            );

            return ['points' => $issued ? $configured : 0, 'issued' => $issued];
        }

        return ['points' => 0, 'issued' => false];
    }

    /**
     * @return array<string, mixed>|false
     */
    private function fetchOpeningRow(string $bytes, string $date): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT `streak_after`, `prize_type`, `prize_value`, `prize_key`, `prize_payload`, `issued_at`,
                    `bonus_points`, `bonus_issued_at`
             FROM `' . self::TABLE . '` WHERE `customer_id` = :c AND `day_date` = :d',
            ['c' => $bytes, 'd' => $date],
        );
    }

    /**
     * The stored row answers, whatever the plan says now. A promotion door answers
     * the full prize (see promotionRepeatPrize); every other door answers type,
     * value and issued. Nothing is awarded on a repeat.
     *
     * @return array<string, mixed>
     */
    private function repeatAnswer(string $bytes, string $date, int $day, string $salesChannelId): array
    {
        $stored = $this->fetchOpeningRow($bytes, $date);
        if ($stored === false) {
            // The insert touched no row and nothing is stored (the customer row is
            // gone): a refusal, not a repeat.
            throw new CalendarOpeningRefused('no stored opening row to answer from');
        }
        if ((string) $stored['prize_type'] === 'pending') {
            // The stored row never completed: refuse, the transaction rolls it back.
            throw new CalendarOpeningRefused('the stored opening row never completed');
        }

        $prize = [
            'type' => (string) $stored['prize_type'],
            'value' => (int) $stored['prize_value'],
            'issued' => $stored['issued_at'] !== null,
        ];
        if ((string) $stored['prize_type'] === 'promotion') {
            $prize = $this->promotionRepeatPrize(
                (string) ($stored['prize_key'] ?? ''),
                $date,
                $salesChannelId,
                isset($stored['prize_payload']) ? (string) $stored['prize_payload'] : null,
            );
        }

        return [
            'ok' => true,
            'date' => $date,
            'door' => $day,
            'repeat' => true,
            'streak' => (int) $stored['streak_after'],
            'prize' => $prize,
            'bonus' => ['points' => (int) $stored['bonus_points'], 'issued' => $stored['bonus_issued_at'] !== null],
            'bonusPending' => $this->needsBonusRetry($stored, $salesChannelId),
        ];
    }

    /**
     * @return array{type: string, id: string, value: float|int, discountType: string|null, validUntil: string|null, issued: bool}
     */
    private function promotionRepeatPrize(string $prizeKey, string $date, string $salesChannelId, ?string $rawPayload = null): array
    {
        $prizeId = explode(':', $prizeKey, 3)[1] ?? '';
        $snapshot = $rawPayload !== null && $rawPayload !== '' ? json_decode($rawPayload, true) : null;
        if (\is_array($snapshot) && isset($snapshot['value'], $snapshot['discountType'], $snapshot['validUntil'])) {
            return [
                'type' => 'promotion',
                'id' => (string) ($snapshot['id'] ?? $prizeId),
                'value' => is_int($snapshot['value']) || is_float($snapshot['value']) ? (float) $snapshot['value'] : 0.0,
                'discountType' => (string) $snapshot['discountType'],
                'validUntil' => (string) $snapshot['validUntil'],
                'issued' => true,
            ];
        }
        $prizes = PromotionPrizePlan::parse($this->config->promotionPrizes($salesChannelId));
        $prize = $prizes[$prizeId] ?? null;
        if ($prize === null) {
            return ['type' => 'promotion', 'id' => $prizeId, 'value' => 0, 'discountType' => null, 'validUntil' => null, 'issued' => true];
        }

        return [
            'type' => 'promotion',
            'id' => $prizeId,
            'value' => $prize['value'],
            'discountType' => $prize['type'],
            'validUntil' => (new \DateTimeImmutable($date))->modify('+' . $prize['days'] . ' days')->format('Y-m-d'),
            'issued' => true,
        ];
    }

    /**
     * @param array<int, array{type: string, value: int, promotionId?: string}> $plan
     */
    private function streakAfter(string $bytes, \DateTimeImmutable $local, array $plan): int
    {
        $previousDay = $this->previousDoorDay($local, $plan);
        if ($previousDay === null) {
            return 1;
        }
        $previous = $this->connection->fetchAssociative(
            'SELECT `streak_after` FROM `' . self::TABLE . '` WHERE `customer_id` = :c AND `day_date` = :d',
            ['c' => $bytes, 'd' => $previousDay->format('Y-m-d')],
        );

        return $previous === false ? 1 : (int) $previous['streak_after'] + 1;
    }

    /**
     * The streak the member holds right now: the stored streak of an opening today,
     * otherwise the stored streak of the previous door day of the plan; a pending row
     * today counts as absent, a missed door day holds 0, days without a door in the
     * plan never break the run.
     *
     * @param array<string, array<string, mixed>> $rows
     * @param array<int, array{type: string, value: int}> $plan
     */
    private function currentStreak(\DateTimeImmutable $local, array $rows, array $plan): int
    {
        $todayDate = $local->format('Y-m-d');
        // A pending row is an unfinished opening: for the streak it counts as absent.
        if (isset($rows[$todayDate]) && (string) $rows[$todayDate]['prize_type'] !== 'pending') {
            return (int) $rows[$todayDate]['streak_after'];
        }
        $previousDay = $this->previousDoorDay($local, $plan);
        if ($previousDay === null) {
            return 0;
        }
        $previous = $rows[$previousDay->format('Y-m-d')] ?? null;

        return $previous === null ? 0 : (int) $previous['streak_after'];
    }

    /**
     * Door days are the days 1 to 24 that have a door in the current plan; days past
     * the 24th and days without a door in the plan never break the run. The search
     * walks back over the calendar, at most 62 days (two full doorless stretches),
     * nothing found answers null.
     *
     * @param array<int, array{type: string, value: int}> $plan
     */
    private function previousDoorDay(\DateTimeImmutable $local, array $plan): ?\DateTimeImmutable
    {
        $day = $local->modify('-1 day');
        for ($steps = 0; $steps < 62; ++$steps) {
            if ((int) $day->format('j') <= 24 && isset($plan[(int) $day->format('j')])) {
                return $day;
            }
            $day = $day->modify('-1 day');
        }

        return null;
    }

    private function doorNumber(\DateTimeImmutable $local): int
    {
        return (int) $local->format('j');
    }

    /**
     * Openings of one customer, keyed by the calendar date.
     *
     * @return array<string, array<string, mixed>>
     */
    private function openedRows(string $customerId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `day_date`, `streak_after`, `prize_type`, `prize_value`, `bonus_issued_at`
             FROM `' . self::TABLE . '` WHERE `customer_id` = :c',
            ['c' => Uuid::fromHexToBytes($customerId)],
        );
        $byDate = [];
        foreach ($rows as $row) {
            $byDate[(string) $row['day_date']] = $row;
        }

        return $byDate;
    }

    private function timestamp(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
