<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Award\AwardCall;
use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\CodePrizeIssuer;
use Hollywool\Engage\Award\PromotionPrizeIssuer;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The prize wheel: one free spin per customer and day. The server decides
 * everything: the day comes from the configured time zone, the sector is picked by
 * an HMAC over the customer id and the day with the pick key that only the server
 * knows (it never reaches the page or an answer), and the request body is never
 * read. One spin row per customer and day (primary key, INSERT IGNORE first); the
 * whole spin runs in a retryable transaction, so a refused prize leaves no row
 * behind. A repeat answers the stored row, even when the sectors or weights have
 * changed since; a refused issuing never recomputes the day. The stored result
 * reads a code prize back for its owner only and keeps the issued promise in a
 * snapshot, so later plan edits cannot rewrite the prize shown on reload.
 */
class WheelService
{
    private const TABLE = 'engage_wheel_spin';

    public function __construct(
        private readonly EngageConfig $config,
        private readonly AwardPort $awards,
        private readonly Connection $connection,
        private readonly PromotionPrizeIssuer $promotions,
        private readonly CodePrizeIssuer $codes,
        private readonly PhysicalPrizeNotifier $notifier,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Page state for the member: enabled, configured, the sectors in plan order with
     * weight, the physical label and the title for the locale (English fallback),
     * whether today is spun already and the stored last result. The stored result
     * carries the code of a code prize (read back for its owner) and the value, the
     * discount type and the last day of a promotion prize from its issued snapshot.
     *
     * @return array{enabled: bool, configured: bool, canClaim: bool, sectors: list<array<string, mixed>>, spunToday: bool, awarding?: bool, lastResult: array<string, mixed>|null}
     */
    public function state(string $customerId, string $salesChannelId, string $locale, \DateTimeImmutable $now, int|false|null $remaining = null): array
    {
        $disabled = ['enabled' => false, 'configured' => false, 'canClaim' => false, 'sectors' => [], 'spunToday' => false, 'lastResult' => null];
        if (!$this->config->wheel($salesChannelId)) {
            return $disabled;
        }
        $sectors = WheelPlan::parse($this->config->wheelSectors($salesChannelId));
        $pickKey = $this->config->wheelPickKey($salesChannelId);
        $configured = WheelPlan::isConfigured(
            $pickKey,
            $sectors,
            PromotionPrizePlan::parse($this->config->promotionPrizes($salesChannelId)),
        );
        $local = $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $date = $local->format('Y-m-d');
        $stored = $this->fetchRow(Uuid::fromHexToBytes($customerId), $date);
        $spunToday = $stored !== false && (string) $stored['prize_type'] !== 'pending';
        $visible = [];
        foreach ($sectors ?? [] as $sector) {
            $visible[] = [
                'key' => $sector['key'],
                'weight' => $sector['weight'],
                'title' => $this->titleForLocale($sector, $locale),
                'label' => $sector['prize']['type'] === 'physical' ? $sector['prize']['label'] : null,
            ];
        }

        $canClaim = false;
        if ($configured && !$spunToday && $remaining !== false) {
            $prize = $this->pickSector($customerId, $date, $pickKey, $sectors)['prize'];
            $points = $prize['type'] === 'points' ? $prize['value'] : 0;
            $canClaim = $this->allowsSector($salesChannelId, $prize['type'])
                && ($remaining === null || $points <= $remaining);
        }

        // The stored code read runs with a CLI context: the page state has no
        // request context of its own.
        return [
            'enabled' => true,
            'configured' => $configured,
            'canClaim' => $canClaim,
            'sectors' => $visible,
            'spunToday' => $spunToday,
            'awarding' => $this->config->awarding($salesChannelId),
            'lastResult' => $spunToday
                ? $this->storedResult($customerId, $salesChannelId, Context::createCLIContext(), $date, $stored, $sectors, $locale)
                : null,
        ];
    }

    /**
     * Spins the wheel. Success: ok, date, repeat, sector, title, prize (type, value,
     * code, validUntil, and the discount type on a stored promotion result) and
     * issued. Failure: reason notConfigured (an empty pick key, no usable plan, a
     * promotion sector without its prize in the pool) or awardingOff (the prize
     * flag or the issuing master switch off, or a refused issuing; the spin row
     * could not be inserted or never completed; no row stays behind). The answer
     * shape is fixed by the order: the pick key never travels in it.
     *
     * @return array<string, mixed>
     */
    public function spin(string $customerId, string $salesChannelId, Context $context, \DateTimeImmutable $now): array
    {
        $local = $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)));
        $date = $local->format('Y-m-d');
        $bytes = Uuid::fromHexToBytes($customerId);
        // Short repeat path outside the transaction: a completed row answers from what
        // is stored, even when the sectors or the pick key have changed since.
        $stored = $this->fetchRow($bytes, $date);
        if ($stored !== false && (string) $stored['prize_type'] !== 'pending') {
            return $this->repeatAnswer($customerId, $salesChannelId, $context, $date);
        }
        $pickKey = $this->config->wheelPickKey($salesChannelId);
        $sectors = WheelPlan::parse($this->config->wheelSectors($salesChannelId));
        $prizes = PromotionPrizePlan::parse($this->config->promotionPrizes($salesChannelId));
        if (!WheelPlan::isConfigured($pickKey, $sectors, $prizes)) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        if (!$this->config->awarding($salesChannelId)) {
            return ['ok' => false, 'reason' => 'awardingOff'];
        }
        $sector = $this->pickSector($customerId, $date, $pickKey, $sectors);
        $prize = $sector['prize']['type'] === 'promotion' ? $prizes[$sector['prize']['promotionId']] : null;

        try {
            $answer = RetryableTransaction::retryable(
                $this->connection,
                fn (): array => $this->spinInsideTransaction($customerId, $salesChannelId, $context, $local, $date, $sector, $prize),
            );
        } catch (WheelPrizeRefused) {
            return ['ok' => false, 'reason' => 'awardingOff'];
        }
        $this->notifyPhysicalPrize($answer, $sector, $customerId, $salesChannelId, $date);

        return $answer;
    }

    private function allowsSector(string $salesChannelId, string $type): bool
    {
        return $this->config->awarding($salesChannelId)
            && ($type === 'none' || $this->config->wheelPrizes($salesChannelId));
    }

    /**
     * @param array<string, mixed> $sector
     * @param array{type: string, value: float, days: int}|null $prize
     *
     * @return array<string, mixed>
     */
    private function spinInsideTransaction(string $customerId, string $salesChannelId, Context $context, \DateTimeImmutable $local, string $date, array $sector, ?array $prize): array
    {
        $bytes = Uuid::fromHexToBytes($customerId);
        $affected = $this->connection->executeStatement(
            'INSERT IGNORE INTO `' . self::TABLE . '`
                (`customer_id`, `day_date`, `sector_key`, `prize_type`, `prize_value`, `prize_key`, `created_at`)
             VALUES (:c, :d, :s, \'pending\', 0, NULL, :n)',
            ['c' => $bytes, 'd' => $date, 's' => $sector['key'], 'n' => $this->timestamp()],
        );
        if ($affected === 0) {
            // Another request owns today's row: answer from what is stored, award nothing.
            return $this->repeatAnswer($customerId, $salesChannelId, $context, $date);
        }

        $type = $sector['prize']['type'];
        $reference = 'wheel:' . $date;
        $prizeKey = null;
        $columnValue = 0;
        $snapshot = ['title' => $sector['titles']['en'], 'titles' => $sector['titles']];
        $answer = ['type' => $type, 'value' => null, 'code' => null, 'validUntil' => null];
        if ($type === 'none') {
            // A sector without a prize opens whenever the wheel is on.
        } elseif ($type === 'points') {
            if (!$this->allowsSector($salesChannelId, $type)) {
                throw new WheelPrizeRefused('wheel points prize issuing is off');
            }
            $issued = AwardCall::call(
                fn (): bool => $this->awards->award($customerId, 'wheel_spin', $reference, $sector['prize']['value'], $salesChannelId, $context),
                'wheel_spin',
                $this->logger,
            );
            if (!$issued) {
                throw new WheelPrizeRefused('wheel points prize refused');
            }
            $prizeKey = $reference;
            $columnValue = $sector['prize']['value'];
            $answer['value'] = $sector['prize']['value'];
            $snapshot['value'] = $answer['value'];
        } elseif ($type === 'promotion') {
            if (!$this->allowsSector($salesChannelId, $type)) {
                throw new WheelPrizeRefused('wheel promotion prize issuing is off');
            }
            try {
                $issuedPrize = $this->promotions->issuePersonal(
                    $customerId,
                    $salesChannelId,
                    $sector['prize']['promotionId'],
                    $reference,
                    $local,
                    $context,
                    $prize,
                );
            } catch (\Throwable $issueError) {
                if (AwardCall::isRetryable($issueError)) {
                    throw $issueError;
                }
                $this->logger->error('wheel promotion prize issuing failed', [
                    'source' => 'wheel_promotion',
                    'exception' => $issueError::class,
                ]);
                throw new WheelPrizeRefused('wheel promotion prize issuing failed');
            }
            $prizeKey = 'promotion:' . $sector['prize']['promotionId'] . ':' . $issuedPrize['promotionId'];
            $answer['value'] = $issuedPrize['value'];
            $answer['validUntil'] = $issuedPrize['validUntil'];
            $answer['discountType'] = $issuedPrize['type'];
            $snapshot += ['value' => $answer['value'], 'discountType' => $answer['discountType'], 'validUntil' => $answer['validUntil']];
        } elseif ($type === 'code') {
            if (!$this->allowsSector($salesChannelId, $type)) {
                throw new WheelPrizeRefused('wheel code prize issuing is off');
            }
            try {
                $issuedCode = $this->codes->issue($customerId, $sector['prize']['promotionId'], $reference, $context);
            } catch (\Throwable $issueError) {
                if (AwardCall::isRetryable($issueError)) {
                    throw $issueError;
                }
                $this->logger->error('wheel code prize issuing failed', [
                    'source' => 'wheel_code',
                    'exception' => $issueError::class,
                ]);
                throw new WheelPrizeRefused('wheel code prize issuing failed');
            }
            $prizeKey = 'code:' . $sector['prize']['promotionId'] . ':' . $issuedCode['id'];
            $answer['code'] = $issuedCode['code'];
        } elseif ($type === 'physical') {
            if (!$this->allowsSector($salesChannelId, $type)) {
                throw new WheelPrizeRefused('wheel physical prize issuing is off');
            }
            // Nothing to issue right now: the staff processes the prize by hand.
            $prizeKey = 'physical:' . $sector['prize']['label'];
            $answer['label'] = $sector['prize']['label'];
            $snapshot['label'] = $answer['label'];
        }

        $this->connection->executeStatement(
            'UPDATE `' . self::TABLE . '`
             SET `prize_type` = :type, `prize_value` = :value, `prize_key` = :prizeKey,
                 `prize_payload` = :prizePayload, `issued_at` = :n
             WHERE `customer_id` = :c AND `day_date` = :d',
            [
                'type' => $type,
                'value' => $columnValue,
                'prizeKey' => $prizeKey,
                'prizePayload' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'n' => $this->timestamp(),
                'c' => $bytes,
                'd' => $date,
            ],
        );

        return [
            'ok' => true,
            'date' => $date,
            'repeat' => false,
            'sector' => $sector['key'],
            'title' => $sector['titles']['en'],
            'prize' => $answer,
            'issued' => true,
        ];
    }

    /**
     * The staff mail for a physical prize, after the transaction has committed. A
     * mail failure is logged and never cancels the prize; an empty staff address
     * means no mail.
     *
     * @param array<string, mixed> $answer
     * @param array<string, mixed> $sector
     */
    private function notifyPhysicalPrize(array $answer, array $sector, string $customerId, string $salesChannelId, string $date): void
    {
        if (($answer['repeat'] ?? true) !== false || ($sector['prize']['type'] ?? '') !== 'physical') {
            return;
        }
        $notifyAddress = $this->config->physicalPrizeNotifyEmail($salesChannelId);
        if ($notifyAddress === '') {
            return;
        }
        try {
            $this->notifier->notify($customerId, $sector['prize']['label'], $date, $notifyAddress, $salesChannelId);
        } catch (\Throwable $mailError) {
            $this->logger->error('wheel physical prize mail failed', ['exception' => $mailError::class]);
        }
    }

    /**
     * The deterministic sector for the customer and the day: an HMAC over the
     * customer id and the date with the pick key, the first four hash bytes read as
     * an unsigned number, scaled onto the summed weights, the sector chosen by
     * accumulated weights in plan order. The same customer and day always land on
     * the same sector.
     *
     * @param list<array<string, mixed>> $sectors
     *
     * @return array<string, mixed>
     */
    private function pickSector(string $customerId, string $date, string $pickKey, array $sectors): array
    {
        $hash = hash_hmac('sha256', $customerId . ':' . $date, $pickKey);
        $value = (int) (unpack('N', pack('H*', substr($hash, 0, 8)))[1] ?? 0);
        $target = $value / 2 ** 32 * array_sum(array_column($sectors, 'weight'));
        $accumulated = 0;
        foreach ($sectors as $sector) {
            $accumulated += $sector['weight'];
            if ($target < $accumulated) {
                return $sector;
            }
        }

        return $sectors[array_key_last($sectors)];
    }

    /**
     * @param array<string, mixed> $sector
     */
    private function titleForLocale(array $sector, string $locale): string
    {
        $language = strtolower(str_contains($locale, '-') ? substr($locale, 0, strpos($locale, '-')) : $locale);
        $titles = $sector['titles'];
        if (isset($titles[$language]) && $titles[$language] !== '') {
            return (string) $titles[$language];
        }

        return (string) $titles['en'];
    }

    /**
     * The stored result uses the issued snapshot. Legacy rows without one fall
     * back to the current plan and pool; points still read the stored value.
     * A code prize is read back through codeOf and only for its owner: a foreign
     * or deleted code row answers null, so the code shows again only to the
     * customer it belongs to.
     *
     * @param array<string, mixed> $stored
     * @param list<array<string, mixed>>|null $sectors
     *
     * @return array<string, mixed>
     */
    private function storedResult(string $customerId, string $salesChannelId, Context $context, string $date, array $stored, ?array $sectors, string $locale): array
    {
        $key = (string) $stored['sector_key'];
        $snapshot = json_decode((string) ($stored['prize_payload'] ?? ''), true);
        if ($snapshot === null && $sectors === null) {
            $sectors = WheelPlan::parse($this->config->wheelSectors($salesChannelId));
        }
        $sector = null;
        foreach ($sectors ?? [] as $candidate) {
            if ($candidate['key'] === $key) {
                $sector = $candidate;
                break;
            }
        }
        $type = (string) $stored['prize_type'];
        $prizeKey = (string) ($stored['prize_key'] ?? '');
        $value = null;
        $code = null;
        $discountType = null;
        $validUntil = null;
        if ($type === 'points') {
            $value = (int) $stored['prize_value'];
        } elseif ($type === 'promotion' && $snapshot === null) {
            $prizeId = explode(':', $prizeKey)[1] ?? '';
            $prizes = PromotionPrizePlan::parse($this->config->promotionPrizes($salesChannelId));
            $prize = $prizes !== null && isset($prizes[$prizeId]) ? $prizes[$prizeId] : null;
            if ($prize !== null) {
                $value = $prize['value'];
                $discountType = $prize['type'];
                $validUntil = (new \DateTimeImmutable($date))->modify('+' . $prize['days'] . ' days')->format('Y-m-d');
            } else {
                $value = 0;
            }
        } elseif ($type === 'code') {
            $code = $this->codes->codeOf($prizeKey, $customerId, $context);
        }

        return [
            'sector' => $key,
            'title' => isset($snapshot['titles']) ? $this->titleForLocale($snapshot, $locale)
                : ($snapshot['title'] ?? ($sector === null ? '' : $this->titleForLocale($sector, $locale))),
            'prize' => [
                'type' => $type,
                'value' => $snapshot['value'] ?? $value,
                'code' => $code,
                'discountType' => $snapshot['discountType'] ?? $discountType,
                'validUntil' => $snapshot['validUntil'] ?? $validUntil,
                'label' => $snapshot['label'] ?? ($type === 'physical' ? (explode(':', $prizeKey)[1] ?? '') : null),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function repeatAnswer(string $customerId, string $salesChannelId, Context $context, string $date): array
    {
        $bytes = Uuid::fromHexToBytes($customerId);
        $stored = $this->fetchRow($bytes, $date);
        if ($stored === false || (string) $stored['prize_type'] === 'pending') {
            // The insert touched no row and nothing usable is stored (the customer row
            // is gone, or the stored row never completed): a refusal, not a repeat.
            throw new WheelPrizeRefused('no stored spin row to answer from');
        }
        $result = $this->storedResult($customerId, $salesChannelId, $context, $date, $stored, null, 'en');

        return [
            'ok' => true,
            'date' => $date,
            'repeat' => true,
            'sector' => $result['sector'],
            'title' => $result['title'],
            'prize' => $result['prize'],
            'issued' => $stored['issued_at'] !== null,
        ];
    }

    /**
     * @return array<string, mixed>|false
     */
    private function fetchRow(string $bytes, string $date): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT `sector_key`, `prize_type`, `prize_value`, `prize_key`, `prize_payload`, `issued_at`
             FROM `' . self::TABLE . '` WHERE `customer_id` = :c AND `day_date` = :d',
            ['c' => $bytes, 'd' => $date],
        );
    }

    private function timestamp(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
