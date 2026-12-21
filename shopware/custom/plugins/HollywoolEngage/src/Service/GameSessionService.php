<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Award\AwardCall;
use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Service\Game\DealFilter;
use Hollywool\Engage\Service\Game\PairsGame;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Game sessions served by the server: the deal is made and scored here, the client
 * only sends its move journal back. One row per issued session; the token is shown
 * once and only its sha256 is stored, the acceptance looks the row up by that hash
 * alone. The acceptance runs in a retryable transaction: the first statement locks
 * the session row FOR UPDATE, every refusal before the points write leaves the row
 * open, and the result lands with a single UPDATE guarded by accepted_at IS NULL.
 *
 * A client program that knows the deal can submit a perfect journal, so the server
 * cannot prove honest play. The protection is economic: at most pointsBest points
 * of the game numbers per session, at most gamesSessionsPerHour sessions per
 * customer per hour, at most gamesSessionsPerDay sessions per customer and
 * calendar day in the setting zone (0 means no day limit), and no session accepted
 * faster than the minimum seconds of the game numbers; a session life at or below
 * the minimum is raised to the minimum plus one second. Unaccepted sessions
 * expired more than 7 days ago are removed on every start. A repeated acceptance
 * answers alreadyAccepted and carries the saved result: points, moves and seconds,
 * so a client that lost its first answer still shows it. Session times are stored
 * and read in UTC, so a change of the server clock zone never bends a duration.
 *
 * The engine is shared by every registered game: the rules of the game type come
 * from the registry, the deal of any game is stored as one JSON field and the
 * points of the judged party are clamped here, so no game can hand out more than
 * its pointsBest.
 */
class GameSessionService
{
    private const TABLE = 'engage_game_session';

    private readonly GameRulesRegistry $rules;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly EngageConfig $config,
        private readonly ProfileStore $profiles,
        private readonly AwardPort $awards,
        private readonly Connection $connection,
        ?GameRulesRegistry $rules = null,
        ?LoggerInterface $logger = null,
        private readonly ?EnergyService $energy = null,
        private readonly ?CoinService $coins = null,
    ) {
        $this->rules = $rules ?? new GameRulesRegistry([new PairsGame()]);
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Deals a new session. Failure: reason notConfigured (games flag off or no
     * sessions per hour configured) or limit (too many sessions of this game type
     * in the last hour or on the current calendar day). An unknown game type throws
     * before anything is written. Success carries the token once: only its sha256
     * goes into the row, the full deal goes into the row, and the client receives
     * publicDeal() when the rule implements DealFilter or the full deal otherwise.
     *
     * @return array<string, mixed>
     */
    public function start(string $customerId, string $salesChannelId, string $gameType, \DateTimeImmutable $now, ?string $locale = null): array
    {
        if (!$this->config->games($salesChannelId)) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        $rules = $this->rules->get($gameType);
        if (!$this->rules->isReady($rules, self::resolvedLocale($locale))) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        if ($this->config->gamesSessionsPerHour($salesChannelId) <= 0) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        $numbers = $rules->numbers($this->config, $salesChannelId);
        $numbers['locale'] = self::resolvedLocale($locale);
        $deal = $rules->deal($numbers, static fn (int $min, int $max): int => random_int($min, $max));
        $numbers['coinsBest'] = $this->config->gamesCoinsBest($salesChannelId);
        $deal['numbers'] = $numbers;
        $publicDeal = $rules instanceof DealFilter ? $rules->publicDeal($deal) : $deal;
        unset($publicDeal['numbers']);
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        return RetryableTransaction::retryable($this->connection, function () use ($customerId, $salesChannelId, $gameType, $now, $numbers, $deal, $publicDeal, $token, $tokenHash): array {
            return $this->startInsideTransaction($customerId, $salesChannelId, $gameType, $now, $numbers, $deal, $publicDeal, $token, $tokenHash);
        });
    }

    /**
     * Accepts a finished session over its move journal. ok with points, moves,
     * seconds, stats and repeat false on success; ok false with reason
     * badRequest (checked by the controller), badJournal, unknownSession,
     * alreadyAccepted, expired, tooFast, awardingOff or notConfigured otherwise.
     * alreadyAccepted carries the saved result (points, moves, seconds) of the
     * first acceptance. Every refusal before the points write leaves the session
     * open: the client may send its journal again later. Retryable database
     * exceptions climb out to RetryableTransaction; any other award port error is
     * logged once at error level and answers awardingOff while keeping the session open.
     * The engine checks the move times over the last element of every move; the
     * judged points are clamped to the pointsBest of the game numbers, and a deal
     * that cannot be parsed counts as a broken journal.
     *
     * @return array<string, mixed>
     */
    public function finish(string $customerId, string $gameType, string $token, string $journal, string $salesChannelId, Context $context, \DateTimeImmutable $now, ?string $locale = null): array
    {
        if (!$this->config->games($salesChannelId)) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        try {
            return RetryableTransaction::retryable($this->connection, function () use ($customerId, $gameType, $token, $journal, $salesChannelId, $context, $now, $locale): array {
                return $this->finishInsideTransaction($customerId, $gameType, $token, $journal, $salesChannelId, $context, $now, $locale);
            });
        } catch (GameSessionRefused) {
            return ['ok' => false, 'reason' => 'awardingOff'];
        }
    }

    /**
     * @param array<string, int|string> $numbers
     * @param array<string, mixed> $deal
     * @param array<string, mixed> $publicDeal
     *
     * @return array<string, mixed>
     */
    private function startInsideTransaction(string $customerId, string $salesChannelId, string $gameType, \DateTimeImmutable $now, array $numbers, array $deal, array $publicDeal, string $token, string $tokenHash): array
    {
        $this->profiles->ensureProfile($customerId, $salesChannelId);
        $bytes = Uuid::fromHexToBytes($customerId);
        $this->connection->fetchAssociative(
            'SELECT `customer_id` FROM `engage_profile` WHERE `customer_id` = :c FOR UPDATE',
            ['c' => $bytes],
        );
        // Housekeeping: unaccepted sessions expired more than 7 days ago leave by the
        // customer index, never by a full table walk.
        $this->connection->executeStatement(
            'DELETE FROM `' . self::TABLE . '`
             WHERE `customer_id` = :c AND `accepted_at` IS NULL AND `expires_at` < :stale',
            ['c' => $bytes, 'stale' => self::stored($now->modify('-7 days'))],
        );
        $limit = $this->config->gamesSessionsPerHour($salesChannelId);
        $since = self::stored($now->modify('-1 hour'));
        $recent = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM `' . self::TABLE . '`
             WHERE `customer_id` = :c AND `game_type` = :g AND `started_at` >= :since',
            ['c' => $bytes, 'g' => $gameType, 'since' => $since],
        );
        if ($recent >= $limit) {
            return ['ok' => false, 'reason' => 'limit'];
        }
        $perDay = $this->config->gamesSessionsPerDay($salesChannelId);
        if ($perDay > 0) {
            $zone = new \DateTimeZone($this->config->timeZone($salesChannelId));
            $dayStart = $now->setTimezone($zone)->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'));
            $today = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM `' . self::TABLE . '`
                 WHERE `customer_id` = :c AND `game_type` = :g AND `started_at` >= :since',
                ['c' => $bytes, 'g' => $gameType, 'since' => self::stored($dayStart)],
            );
            if ($today >= $perDay) {
                return ['ok' => false, 'reason' => 'limit'];
            }
        }
        $cost = $this->config->gamesEnergyCost($salesChannelId);
        if ($this->config->energy($salesChannelId) && $cost > 0) {
            $energy = $this->energy ?? new EnergyService($this->config, $this->profiles, $this->coins ?? new CoinService($this->connection), $this->connection);
            if (!$energy->spend($customerId, $cost, $salesChannelId, $now)) {
                return ['ok' => false, 'reason' => 'noEnergy'];
            }
        }
        $startedAt = self::stored($now);
        $ttl = $this->config->gamesSessionTtlSeconds($salesChannelId);
        $ttl = max($ttl, $numbers['minSeconds'] + 1);
        $durationMs = $deal['durationMs'] ?? null;
        $showMs = $deal['showMs'] ?? null;
        $playMs = (\is_int($durationMs) && $durationMs > 0 ? $durationMs : 0)
            + (\is_int($showMs) && $showMs > 0 ? $showMs : 0);
        if ($playMs > 0) {
            $ttl = max($ttl, intdiv($playMs + 999, 1000) + $numbers['minSeconds'] + 1);
        }
        $expiresAt = self::stored($now->modify('+' . $ttl . ' seconds'));
        $this->connection->executeStatement(
            'INSERT INTO `' . self::TABLE . '`
                (`id`, `customer_id`, `sales_channel_id`, `game_type`, `token_hash`, `deal`,
                 `started_at`, `expires_at`, `accepted_at`, `result_points`, `result_moves`, `created_at`)
             VALUES (:id, :c, :s, :g, :h, :deal, :started, :expires, NULL, 0, 0, :started)',
            [
                'id' => random_bytes(16),
                'c' => $bytes,
                's' => Uuid::fromHexToBytes($salesChannelId),
                'g' => $gameType,
                'h' => $tokenHash,
                'deal' => json_encode($deal),
                'started' => $startedAt,
                'expires' => $expiresAt,
            ],
        );

        return [
            'ok' => true,
            'token' => $token,
            'game' => $gameType,
            'deal' => $publicDeal,
            'minSeconds' => $numbers['minSeconds'],
            'expiresInSeconds' => $ttl,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function finishInsideTransaction(string $customerId, string $gameType, string $token, string $journal, string $salesChannelId, Context $context, \DateTimeImmutable $now, ?string $locale = null): array
    {
        $bytes = Uuid::fromHexToBytes($customerId);
        $row = $this->connection->fetchAssociative(
            'SELECT `id`, `customer_id`, `game_type`, `sales_channel_id`, `deal`,
                    `started_at`, `expires_at`, `accepted_at`, `result_points`, `result_moves`, `coins`
             FROM `' . self::TABLE . '` WHERE `token_hash` = :h AND `customer_id` = :c FOR UPDATE',
            ['h' => hash('sha256', $token), 'c' => $bytes],
        );
        if ($row === false
            || (string) $row['game_type'] !== $gameType
            || (string) $row['sales_channel_id'] !== Uuid::fromHexToBytes($salesChannelId)) {
            return ['ok' => false, 'reason' => 'unknownSession'];
        }
        if ($row['accepted_at'] !== null) {
            return self::acceptedAnswer($row) + ['coins' => (int) $row['coins']];
        }
        $nowMs = self::msOf($now);
        if ($nowMs > self::msOf(self::momentOf((string) $row['expires_at']))) {
            return ['ok' => false, 'reason' => 'expired'];
        }
        $elapsedMs = $nowMs - self::msOf(self::momentOf((string) $row['started_at']));
        $deal = json_decode((string) $row['deal'], true);
        if (!\is_array($deal)) {
            return ['ok' => false, 'reason' => 'badJournal'];
        }
        $rules = $this->rules->get($gameType);
        if (\is_array($deal['numbers'] ?? null)) {
            $numbers = $deal['numbers'];
        } else {
            $numbers = $rules->numbers($this->config, $salesChannelId);
            $numbers['locale'] = self::resolvedLocale($locale);
        }
        $minSeconds = (int) ($numbers['minSeconds'] ?? 0);
        if ($elapsedMs < $minSeconds * 1000) {
            return ['ok' => false, 'reason' => 'tooFast'];
        }
        $decoded = json_decode($journal);
        if (!\is_array($decoded)) {
            return ['ok' => false, 'reason' => 'badJournal'];
        }
        $result = $rules->judge($deal, $decoded, $elapsedMs, $numbers);
        if ($result === null) {
            return ['ok' => false, 'reason' => 'badJournal'];
        }
        $previousMs = 0;
        foreach ($decoded as $move) {
            if (!\is_array($move) || $move === []) {
                return ['ok' => false, 'reason' => 'badJournal'];
            }
            $moveMs = (int) $move[\count($move) - 1];
            if ($moveMs < 0 || $moveMs < $previousMs || $moveMs > $elapsedMs) {
                return ['ok' => false, 'reason' => 'badJournal'];
            }
            $previousMs = $moveMs;
        }
        $moves = $result->moves;
        $points = min(max(0, $result->points), max(0, $numbers['pointsBest']));
        $seconds = intdiv($elapsedMs, 1000);
        if (!$this->config->awarding($salesChannelId)) {
            return ['ok' => false, 'reason' => 'awardingOff'];
        }
        $coinsBest = isset($numbers['coinsBest'])
            ? max(0, (int) $numbers['coinsBest'])
            : $this->config->gamesCoinsBest($salesChannelId);
        $coins = $coinsBest > 0 && $numbers['pointsBest'] > 0
            ? (int) round($coinsBest * $points / $numbers['pointsBest']) : 0;
        $affected = $this->connection->executeStatement(
            'UPDATE `' . self::TABLE . '`
             SET `accepted_at` = :n, `result_points` = :p, `result_moves` = :m, `coins` = :coins, `updated_at` = :n
             WHERE `id` = :id AND `accepted_at` IS NULL',
            [
                'n' => self::stored($now),
                'p' => $points,
                'coins' => $coins,
                'm' => $moves,
                'id' => (string) $row['id'],
            ],
        );
        if ($affected === 0) {
            // The FOR UPDATE lock makes this unreachable; a lost parallel acceptance
            // answers the saved result instead of an exception.
            return self::acceptedAnswer($row) + ['coins' => (int) $row['coins']];
        }
        if ($points > 0) {
            $actionKey = 'game_' . $gameType;
            $issued = AwardCall::call(
                fn (): bool => $this->awards->award(
                    $customerId,
                    $actionKey,
                    'game:' . bin2hex((string) $row['id']),
                    $points,
                    $salesChannelId,
                    $context,
                    ['moves' => $moves, 'seconds' => $seconds] + $result->stats,
                ),
                $actionKey,
                $this->logger,
            );
            if (!$issued) {
                throw new GameSessionRefused('the award port refused the game session');
            }
        }

        if ($coins > 0) {
            ($this->coins ?? new CoinService($this->connection))->earn($customerId, $coins, 'game', 'game:' . bin2hex($row['id']), $now);
        }

        return ['ok' => true, 'game' => $gameType, 'coins' => $coins, 'points' => $points, 'moves' => $moves, 'seconds' => $seconds, 'stats' => $result->stats, 'repeat' => false];
    }

    /** Session times are stored in UTC, so the zone of the server clock never
     * bends a stored duration. */
    private static function stored(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    /** Reads a stored session time back in the zone it was written in. */
    private static function momentOf(string $stored): \DateTimeImmutable
    {
        return new \DateTimeImmutable($stored, new \DateTimeZone('UTC'));
    }

    /** The saved result of an accepted session: the client that lost its first
     * answer shows these numbers. */
    private static function acceptedAnswer(array $row): array
    {
        $seconds = intdiv(
            self::msOf(self::momentOf((string) $row['accepted_at'])) - self::msOf(self::momentOf((string) $row['started_at'])),
            1000,
        );

        return [
            'ok' => false,
            'reason' => 'alreadyAccepted',
            'points' => (int) $row['result_points'],
            'moves' => (int) $row['result_moves'],
            'seconds' => $seconds,
        ];
    }

    private static function msOf(\DateTimeInterface $moment): int
    {
        return (int) $moment->format('Uv');
    }

    private static function resolvedLocale(?string $locale): string
    {
        return $locale !== null && trim($locale) !== '' ? $locale : 'en-GB';
    }
}
