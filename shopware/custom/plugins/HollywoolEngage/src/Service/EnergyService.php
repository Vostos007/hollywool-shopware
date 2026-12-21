<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Uuid\Uuid;

/** The profile row serializes energy spends and exchanges, including game starts. */
class EnergyService
{
    public function __construct(
        private readonly EngageConfig $config,
        private readonly ProfileStore $profiles,
        private readonly CoinService $coins,
        private readonly Connection $connection,
    ) {
    }

    public function state(string $customerId, string $salesChannelId, \DateTimeImmutable $now): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `energy`, `energy_updated_at`, `energy_regen_minutes` FROM `engage_profile` WHERE `customer_id` = :c',
            ['c' => Uuid::fromHexToBytes($customerId)],
        );
        [$energy, $updated, $minutesToNext, $anchor] = $this->regenerated($row, $salesChannelId, $now);
        $max = $this->config->energyMax($salesChannelId);
        $interval = $this->config->energyRegenMinutes($salesChannelId);
        $updatedStr = $updated->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $needsMaxWrite = $row !== false
            && $energy >= $max
            && ((int) $row['energy'] !== $energy
                || $row['energy_updated_at'] !== $updatedStr
                || (int) ($row['energy_regen_minutes'] ?? 0) !== $interval);
        if ($row !== false && ($anchor || $needsMaxWrite)) {
            $this->connection->executeStatement(
                'UPDATE `engage_profile` SET `energy` = :e, `energy_updated_at` = :n, `energy_regen_minutes` = :r
                 WHERE `customer_id` = :c AND `energy` = :seenEnergy AND `energy_updated_at` <=> :seen AND `energy_regen_minutes` <=> :seenInterval',
                [
                    'e' => $energy,
                    'n' => $updatedStr,
                    'r' => $interval,
                    'c' => Uuid::fromHexToBytes($customerId),
                    'seenEnergy' => (int) $row['energy'],
                    'seen' => $row['energy_updated_at'],
                    'seenInterval' => $row['energy_regen_minutes'],
                ],
            );
        }

        return [
            'energy' => $energy,
            'max' => $max,
            'regenMinutes' => $interval,
            'minutesToNext' => $minutesToNext,
        ];
    }

    public function spend(string $customerId, int $cost, string $salesChannelId, \DateTimeImmutable $now): bool
    {
        if ($cost < 0) {
            throw new \InvalidArgumentException('energy cost cannot be negative');
        }
        if ($cost === 0) {
            return true;
        }
        if ($cost > $this->config->energyMax($salesChannelId)) {
            return false;
        }

        return RetryableTransaction::retryable($this->connection, function () use ($customerId, $cost, $salesChannelId, $now): bool {
            $this->profiles->ensureProfile($customerId, $salesChannelId);
            $row = $this->locked($customerId);
            [$energy, $updated] = $this->regenerated($row, $salesChannelId, $now);
            if ($energy < $cost) {
                return false;
            }
            $this->write($customerId, $energy - $cost, $updated, $this->config->energyRegenMinutes($salesChannelId));

            return true;
        });
    }

    public function buy(string $customerId, string $salesChannelId, \DateTimeImmutable $now): array
    {
        if (!$this->config->energy($salesChannelId) || $this->config->coinsPerEnergy($salesChannelId) === 0) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }

        return RetryableTransaction::retryable($this->connection, function () use ($customerId, $salesChannelId, $now): array {
            $row = $this->locked($customerId);
            $price = $this->config->coinsPerEnergy($salesChannelId);
            $balance = $this->coins->balance($customerId);
            if ($balance < $price) {
                return ['ok' => false, 'reason' => 'notEnoughCoins'];
            }
            [$energy, $updated] = $this->regenerated($row, $salesChannelId, $now);
            $max = $this->config->energyMax($salesChannelId);
            if ($energy >= $max) {
                return ['ok' => false, 'reason' => 'energyFull'];
            }
            if (!$this->coins->earn($customerId, -$price, 'energy', 'buy:' . bin2hex(random_bytes(16)), $now)) {
                throw new \RuntimeException('energy debit was not written');
            }
            if ($energy + 1 >= $max && $now > $updated) {
                $updated = $now;
            }
            $interval = $this->config->energyRegenMinutes($salesChannelId);
            $this->write($customerId, $energy + 1, $updated, $interval);

            return ['ok' => true, 'energy' => $energy + 1, 'max' => $max, 'coins' => $balance - $price];
        });
    }

    private function locked(string $customerId): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT `energy`, `energy_updated_at`, `energy_regen_minutes` FROM `engage_profile` WHERE `customer_id` = :c FOR UPDATE',
            ['c' => Uuid::fromHexToBytes($customerId)],
        );
    }

    /** Returns the balance, its advanced clock, whole minutes until the next unit and whether a turned-on clock needs one anchor write. */
    private function regenerated(array|false $row, string $salesChannelId, \DateTimeImmutable $now): array
    {
        $max = $this->config->energyMax($salesChannelId);
        $interval = $this->config->energyRegenMinutes($salesChannelId);
        if ($row === false || $row['energy_updated_at'] === null) {
            return [$max, $now, 0, false];
        }
        $updated = new \DateTimeImmutable((string) $row['energy_updated_at'], new \DateTimeZone('UTC'));
        $storedInterval = (int) ($row['energy_regen_minutes'] ?? 0);
        $diff = (int) $now->format('Uv') - (int) $updated->format('Uv');
        if ($storedInterval === 0 && $interval > 0) {
            $energy = min($max, max(0, (int) $row['energy']));
            if ($energy >= $max) {
                return [$energy, $diff > 0 ? $now : $updated, 0, true];
            }
            $anchor = $diff < 0 ? $updated : $now;
            $minutesToNext = $diff < 0 ? intdiv($interval * 60000 - $diff + 59999, 60000) : $interval;

            return [$energy, $anchor, $minutesToNext, true];
        }
        $elapsed = max(0, $diff);
        $units = $interval === 0 ? 0 : intdiv($elapsed, $interval * 60000);
        $energy = min($max, max(0, (int) $row['energy']) + $units);
        if ($energy >= $max) {
            $updated = $diff > 0 ? $now : $updated;
        } elseif ($diff > 0 && $interval === 0) {
            $updated = $now;
        } elseif ($diff > 0) {
            $updated = $updated->modify('+' . ($units * $interval) . ' minutes');
        }
        $minutesToNext = $energy >= $max || $interval === 0
            ? 0
            : ($diff <= 0
                ? intdiv($interval * 60000 - $diff + 59999, 60000)
                : intdiv($interval * 60000 - ($elapsed % ($interval * 60000)) + 59999, 60000));

        return [$energy, $updated, $minutesToNext, false];
    }

    private function write(string $customerId, int $energy, \DateTimeImmutable $updated, int $regenMinutes): void
    {
        $this->connection->executeStatement(
            'UPDATE `engage_profile` SET `energy` = :e, `energy_updated_at` = :n, `energy_regen_minutes` = :r WHERE `customer_id` = :c',
            [
                'e' => $energy,
                'n' => $updated->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'r' => $regenMinutes,
                'c' => Uuid::fromHexToBytes($customerId),
            ],
        );
    }
}
