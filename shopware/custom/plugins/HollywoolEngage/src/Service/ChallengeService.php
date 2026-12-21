<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Award\AwardCall;
use Hollywool\Engage\Award\AwardPort;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Uuid\Uuid;

final class ChallengeService
{
    private const KEYS = ['play_game', 'open_door', 'spin_wheel', 'complete_task'];

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly EngageConfig $config,
        private readonly AwardPort $awards,
        private readonly Connection $connection,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /** @return array{enabled: bool, day: string|null, points: int, awarding: bool, list: list<array{key: string, done: bool, claimed: bool}>} */
    public function state(string $customerId, string $salesChannelId, \DateTimeImmutable $now): array
    {
        if (!$this->config->challenges($salesChannelId)) {
            return ['enabled' => false, 'day' => null, 'points' => 0, 'awarding' => false, 'list' => []];
        }
        $local = $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $day = $local->format('Y-m-d');
        $customer = Uuid::fromHexToBytes($customerId);
        $channel = Uuid::fromHexToBytes($salesChannelId);
        $range = $this->dayRange($local);
        $list = [];
        foreach (self::KEYS as $key) {
            $list[] = [
                'key' => $key,
                'done' => $this->done($customer, $channel, $day, $range, $key),
                'claimed' => $this->connection->fetchOne(
                    'SELECT 1 FROM `engage_challenge_claim` WHERE `customer_id` = :c AND `day_date` = :d AND `challenge_key` = :k',
                    ['c' => $customer, 'd' => $day, 'k' => $key],
                ) !== false,
            ];
        }

        return [
            'enabled' => true,
            'day' => $day,
            'points' => $this->config->challengePoints($salesChannelId),
            'awarding' => $this->config->awarding($salesChannelId),
            'list' => $list,
        ];
    }

    /** @return array<string, mixed> */
    public function claim(string $customerId, string $salesChannelId, string $key, \DateTimeImmutable $now, ?Context $context = null): array
    {
        if (!$this->config->challenges($salesChannelId)) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        if (!\in_array($key, self::KEYS, true)) {
            return ['ok' => false, 'reason' => 'badRequest'];
        }
        $local = $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $day = $local->format('Y-m-d');
        $customer = Uuid::fromHexToBytes($customerId);
        $channel = Uuid::fromHexToBytes($salesChannelId);
        if (!$this->done($customer, $channel, $day, $this->dayRange($local), $key)) {
            return ['ok' => false, 'reason' => 'notDone'];
        }
        if ($this->connection->fetchOne(
            'SELECT 1 FROM `engage_challenge_claim` WHERE `customer_id` = :c AND `day_date` = :d AND `challenge_key` = :k',
            ['c' => $customer, 'd' => $day, 'k' => $key],
        ) !== false) {
            return ['ok' => false, 'reason' => 'alreadyClaimed'];
        }
        $points = $this->config->challengePoints($salesChannelId);
        if (!$this->config->awarding($salesChannelId) || $points === 0) {
            return ['ok' => false, 'reason' => 'awardingOff'];
        }

        try {
            return RetryableTransaction::retryable($this->connection, function () use ($customerId, $salesChannelId, $key, $day, $customer, $points, $local, $context): array {
                $inserted = $this->connection->executeStatement(
                    'INSERT IGNORE INTO `engage_challenge_claim` (`customer_id`, `day_date`, `challenge_key`, `points`, `claimed_at`)
                     VALUES (:c, :d, :k, :p, :n)',
                    [
                        'c' => $customer,
                        'd' => $day,
                        'k' => $key,
                        'p' => $points,
                        'n' => $local->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                    ],
                );
                if ($inserted !== 1) {
                    return ['ok' => false, 'reason' => 'alreadyClaimed'];
                }
                $issued = AwardCall::call(
                    fn (): bool => $this->awards->award(
                        $customerId,
                        'challenge',
                        'challenge:' . $day . ':' . $key,
                        $points,
                        $salesChannelId,
                        $context ?? Context::createDefaultContext(),
                    ),
                    'challenge',
                    $this->logger,
                );
                if (!$issued) {
                    throw new ChallengeRefused('challenge award refused');
                }

                return ['ok' => true, 'points' => $points, 'repeat' => false];
            });
        } catch (ChallengeRefused) {
            return ['ok' => false, 'reason' => 'awardingOff'];
        }
    }

    /** @param array{start: string, end: string} $range */
    private function done(string $customer, string $channel, string $day, array $range, string $key): bool
    {
        return match ($key) {
            'play_game' => $this->connection->fetchOne(
                'SELECT 1 FROM `engage_game_session` WHERE `customer_id` = :c AND `sales_channel_id` = :s AND `accepted_at` >= :start AND `accepted_at` < :end LIMIT 1',
                ['c' => $customer, 's' => $channel, 'start' => $range['start'], 'end' => $range['end']],
            ) !== false,
            'open_door' => $this->connection->fetchOne(
                'SELECT 1 FROM `engage_calendar_opening` WHERE `customer_id` = :c AND `day_date` = :d LIMIT 1',
                ['c' => $customer, 'd' => $day],
            ) !== false,
            'spin_wheel' => $this->connection->fetchOne(
                'SELECT 1 FROM `engage_wheel_spin` WHERE `customer_id` = :c AND `day_date` = :d LIMIT 1',
                ['c' => $customer, 'd' => $day],
            ) !== false,
            'complete_task' => $this->connection->fetchOne(
                'SELECT 1 FROM `engage_task_completion` WHERE `customer_id` = :c AND `completed_at` >= :start AND `completed_at` < :end LIMIT 1',
                ['c' => $customer, 'start' => $range['start'], 'end' => $range['end']],
            ) !== false,
        };
    }

    /** @return array{start: string, end: string} */
    private function dayRange(\DateTimeImmutable $local): array
    {
        $start = $local->setTime(0, 0);
        $end = $start->modify('+1 day');

        return [
            'start' => $start->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'end' => $end->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ];
    }
}
