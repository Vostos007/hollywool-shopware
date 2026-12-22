<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Award\AwardCall;
use Hollywool\Engage\Award\AwardPort;
use Hollywool\Engage\Award\TimedAwardPort;
use Hollywool\Engage\Service\Game\QuizRules;
use Hollywool\Engage\Service\Game\DealHints;
use Hollywool\Engage\Service\Game\DealReveal;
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
        private readonly ?StreakService $streak = null,
        private readonly ?BudgetCapService $budgetCap = null,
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
     * The optional options map carries client choices the rule folds into the
     * numbers before the deal: match3 v2 reads ['level' => 1..25] there, a level
     * outside the table clamps to the nearest level inside the rule.
     *
     * @param array<string, int> $options
     *
     * @return array<string, mixed>
     */
    public function start(string $customerId, string $salesChannelId, string $gameType, \DateTimeImmutable $now, ?string $locale = null, array $options = []): array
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
        $deal = $rules->deal(self::applyStartOptions($numbers, $options), static fn (int $min, int $max): int => random_int($min, $max));
        $numbers = self::applyStartOptions($numbers, $options);
        if ($gameType === 'pairs' && ($deal['rulesVersion'] ?? null) === 2) {
            $numbers['cards'] = $deal['cards'];
        }
        $numbers['coinsBest'] = $this->config->gamesCoinsBest($salesChannelId);
        $deal['numbers'] = $numbers;
        if ($rules instanceof QuizRules) {
            $deal['questionClock'] = true;
            // Each question can spend two attempts opening and revealing, plus feedback.
            $deal['showMs'] = \count($deal['questions']) * 12000;
        }
        $publicDeal = $rules instanceof DealFilter ? $rules->publicDeal($deal) : $deal;
        unset($publicDeal['numbers']);
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        return RetryableTransaction::retryable($this->connection, function () use ($customerId, $salesChannelId, $gameType, $now, $numbers, $deal, $publicDeal, $token, $tokenHash): array {
            return $this->startInsideTransaction($customerId, $salesChannelId, $gameType, $now, $numbers, $deal, $publicDeal, $token, $tokenHash);
        });
    }

    /**
     * Accepts a finished session over its move journal. ok with points, coins,
     * moves, seconds, stats and repeat false on success; ok false with reason
     * badRequest (checked by the controller), badJournal, unknownSession,
     * alreadyAccepted, expired, tooFast, awardingOff or notConfigured otherwise.
     * alreadyAccepted carries the saved result (points, coins, moves, seconds) of
     * the first acceptance. Every refusal before the points write leaves the
     * session open: the client may send its journal again later. Retryable database
     * exceptions climb out to RetryableTransaction; any other award port error is
     * logged once at error level and answers awardingOff while keeping the session open.
     * The engine checks the move times over the last element of every move; the
     * judged points are clamped to the pointsBest of the game numbers, and a deal
     * that cannot be parsed counts as a broken journal.
     *
     * Games run even while the awarding master switch is off or the game carries
     * no points: the session is accepted, the coins of the party are credited and
     * the day streak is recorded, only the points stay at 0 and no award port is
     * called. With the caps service present, positive points are additionally
     * clamped to the atomic club budget caps inside the transaction (capped true
     * in the answer).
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
        $row = $this->lockedSession($customerId, $gameType, $token, $salesChannelId);
        if ($row === null) {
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
        $seconds = intdiv($elapsedMs, 1000);
        $scoredPoints = min(max(0, $result->points), max(0, (int) ($numbers['pointsBest'] ?? 0)));
        $coins = $this->coinsOf($scoredPoints, $result, $numbers, $salesChannelId);
        $capped = false;
        if (!$this->config->awarding($salesChannelId)) {
            // Games stay playable without issuing: the party still earns its coins
            // and its day streak, only the points stay out.
            $points = 0;
        } else {
            $points = $scoredPoints;
            if ($points > 0 && $this->budgetCap !== null) {
                $remaining = $this->budgetCap->remainingForAward($customerId, $salesChannelId, $points, $now);
                if ($remaining !== null && $remaining < $points) {
                    $points = max(0, $remaining);
                    $capped = true;
                }
            }
        }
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
            $reference = 'game:' . bin2hex((string) $row['id']);
            $payload = ['moves' => $moves, 'seconds' => $seconds] + $result->stats;
            $issued = AwardCall::call(
                // The session's own clock governs the whole chain: cap check, ledger
                // day, budget month and streak day all use this one moment, so a
                // midnight boundary cannot split a check from its write.
                fn (): bool => $this->awards instanceof TimedAwardPort
                    ? $this->awards->awardAt($customerId, $actionKey, $reference, $points, $salesChannelId, $context, $now, $payload)
                    : $this->awards->award($customerId, $actionKey, $reference, $points, $salesChannelId, $context, $payload),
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

        // The day streak is recorded after the award: when the award port recorded
        // the day and issued its bonus, this idempotent record is a clean no-op.
        ($this->streak ?? new StreakService($this->config, $this->connection))->recordDay($customerId, $salesChannelId, $now);

        return ['ok' => true, 'game' => $gameType, 'coins' => $coins, 'points' => $points, 'capped' => $capped, 'moves' => $moves, 'seconds' => $seconds, 'stats' => $result->stats, 'repeat' => false];
    }

    /**
     * Serves the 50/50 hint of a running session over the stored deal: the rule
     * alone decides which two wrong options vanish, because only it can read the
     * answer key. The coin debit goes through the coin service with a reference
     * unique per session and question, so the insert is atomic and a repeated
     * request (or a reply lost after the write) never charges twice: the stored
     * hint is replayed for free. A question already revealed cannot be hinted
     * anymore. Refusals: notConfigured, unknownSession, alreadyAccepted,
     * expired, badRequest (out of range question or already answered) and
     * notEnoughCoins; every refusal leaves the session untouched.
     *
     * @return array<string, mixed>
     */
    public function hint(string $customerId, string $gameType, string $token, int $questionIndex, string $salesChannelId, \DateTimeImmutable $now): array
    {
        if (!$this->config->games($salesChannelId)) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }

        return RetryableTransaction::retryable($this->connection, function () use ($customerId, $gameType, $token, $questionIndex, $salesChannelId, $now): array {
            return $this->hintInsideTransaction($customerId, $gameType, $token, $questionIndex, $salesChannelId, $now);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function hintInsideTransaction(string $customerId, string $gameType, string $token, int $questionIndex, string $salesChannelId, \DateTimeImmutable $now): array
    {
        $rules = $this->rules->get($gameType);
        if (!$rules instanceof DealHints) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        $row = $this->lockedSession($customerId, $gameType, $token, $salesChannelId);
        if ($row === null) {
            return ['ok' => false, 'reason' => 'unknownSession'];
        }
        if ($row['accepted_at'] !== null) {
            return ['ok' => false, 'reason' => 'alreadyAccepted'];
        }
        if ($this->isExpired($row, $now)) {
            return ['ok' => false, 'reason' => 'expired'];
        }
        $deal = $this->decodeDeal($row);
        if ($deal === null) {
            return ['ok' => false, 'reason' => 'badJournal'];
        }
        $revealed = self::questionIndexesOf($deal['reveals'] ?? null);
        if ($revealed === null
            || ($revealed !== [] && $questionIndex <= max($revealed))
            || (($deal['questionClock'] ?? false) && ($deal['openedQuestion'][0] ?? null) !== $questionIndex)) {
            return ['ok' => false, 'reason' => 'badRequest'];
        }
        $hints = $deal['hints'] ?? [];
        if (!\is_array($hints) || !array_is_list($hints)) {
            return ['ok' => false, 'reason' => 'badJournal'];
        }
        foreach ($hints as $pair) {
            if (\is_array($pair) && ($pair[0] ?? null) === $questionIndex && \is_array($pair[1] ?? null)) {
                return ['ok' => true, 'removed' => array_values($pair[1]), 'charged' => false];
            }
        }
        $removed = $rules->hint($deal, $questionIndex, static fn (int $min, int $max): int => random_int($min, $max));
        if ($removed === null || \count($removed) !== 2) {
            return ['ok' => false, 'reason' => 'badRequest'];
        }
        $removed = array_values($removed);
        $cost = $deal['numbers']['hintCoins'] ?? 0;
        if (!\is_int($cost) || $cost <= 0) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        // Take the wallet lock before reading its balance, including when a
        // different session or an energy purchase is using the same wallet.
        $profile = $this->connection->fetchAssociative(
            'SELECT `customer_id` FROM `engage_profile` WHERE `customer_id` = :c FOR UPDATE',
            ['c' => Uuid::fromHexToBytes($customerId)],
        );
        if ($profile === false) {
            throw new \RuntimeException('quiz coin debit requires a profile');
        }
        $coins = $this->coins ?? new CoinService($this->connection);
        if ($coins->balance($customerId) < $cost) {
            return ['ok' => false, 'reason' => 'notEnoughCoins'];
        }
        // The coin journal also enforces one entry per session and question.
        if (!$coins->earn(
            $customerId,
            -$cost,
            'hint',
            'quizhint:' . bin2hex((string) $row['id']) . ':' . $questionIndex,
            $now,
        )) {
            throw new \RuntimeException('quiz coin debit was not written');
        }
        $hints[] = [$questionIndex, $removed];
        $deal['hints'] = $hints;
        if ($this->storeDeal($row, $deal, $now) !== 1) {
            throw new \RuntimeException('quiz hint could not be stored');
        }

        return ['ok' => true, 'removed' => $removed, 'charged' => true];
    }

    /**
     * Opens a timed question or records its answer before returning the key.
     * Moving forward closes any skipped questions. Exact retries replay without
     * moving the clock or replacing the answer.
     *
     * @return array<string, mixed>
     */
    public function reveal(string $customerId, string $gameType, string $token, int $questionIndex, int $answerIndex, string $salesChannelId, \DateTimeImmutable $now, ?int $answerMs = null, bool $open = false): array
    {
        if (!$this->config->games($salesChannelId)) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }

        return RetryableTransaction::retryable($this->connection, function () use ($customerId, $gameType, $token, $questionIndex, $answerIndex, $salesChannelId, $now, $answerMs, $open): array {
            return $this->revealInsideTransaction($customerId, $gameType, $token, $questionIndex, $answerIndex, $salesChannelId, $now, $answerMs, $open);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function revealInsideTransaction(string $customerId, string $gameType, string $token, int $questionIndex, int $answerIndex, string $salesChannelId, \DateTimeImmutable $now, ?int $answerMs = null, bool $open = false): array
    {
        $rules = $this->rules->get($gameType);
        if (!$rules instanceof DealReveal) {
            return ['ok' => false, 'reason' => 'notConfigured'];
        }
        if ($answerIndex < -1 || $answerIndex > 3 || $questionIndex < 0) {
            return ['ok' => false, 'reason' => 'badRequest'];
        }
        $row = $this->lockedSession($customerId, $gameType, $token, $salesChannelId);
        if ($row === null) {
            return ['ok' => false, 'reason' => 'unknownSession'];
        }
        if ($row['accepted_at'] !== null) {
            return ['ok' => false, 'reason' => 'alreadyAccepted'];
        }
        if ($this->isExpired($row, $now)) {
            return ['ok' => false, 'reason' => 'expired'];
        }
        $deal = $this->decodeDeal($row);
        if ($deal === null) {
            return ['ok' => false, 'reason' => 'badJournal'];
        }
        $reveals = $deal['reveals'] ?? [];
        if (!\is_array($reveals) || !array_is_list($reveals)) {
            return ['ok' => false, 'reason' => 'badJournal'];
        }
        $timed = ($deal['questionClock'] ?? false) === true;
        $last = $reveals[array_key_last($reveals)][0] ?? -1;
        if ($open) {
            $question = $deal['questions'][$questionIndex] ?? null;
            $opened = $deal['openedQuestion'][0] ?? -1;
            if (!$timed || !\is_array($question) || $questionIndex < $opened || $questionIndex <= $last) {
                return ['ok' => false, 'reason' => 'badRequest'];
            }
            $nowMs = self::msOf($now);
            if ($questionIndex > $opened) {
                $deal['openedQuestion'] = [$questionIndex, $nowMs];
                if ($this->storeDeal($row, $deal, $now) !== 1) {
                    throw new \RuntimeException('quiz question could not be opened');
                }
            }

            return [
                'ok' => true,
                'question' => QuizRules::publicQuestion($question),
                'elapsedMs' => max(0, $nowMs - $deal['openedQuestion'][1]),
            ];
        }

        $answer = $rules->reveal($deal, $questionIndex);
        if ($answer === null) {
            return ['ok' => false, 'reason' => 'badRequest'];
        }
        $response = ['ok' => true, 'correct' => $answerIndex === $answer['correct'], 'correctIndex' => $answer['correct'], 'tip' => $answer['tip']];
        foreach ($reveals as $reveal) {
            if (($reveal[0] ?? null) === $questionIndex && ($reveal[1] ?? null) === $answerIndex
                && (!$timed || ($reveal[4] ?? null) === $answerMs)) {
                return $timed
                    ? $response + ['effectiveAnswerMs' => QuizRules::effectiveAnswerMs($reveal[4], $reveal[2], $reveal[3])]
                    : $response + ['repeat' => true];
            }
        }
        if ($questionIndex <= $last) {
            return ['ok' => false, 'reason' => 'badRequest'];
        }
        $record = [$questionIndex, $answerIndex];
        if ($timed) {
            if (($deal['openedQuestion'][0] ?? null) !== $questionIndex || $answerMs === null || $answerMs < 0
                || ($answerIndex !== -1 && $answerMs > $deal['questionMs'])) {
                return ['ok' => false, 'reason' => 'badRequest'];
            }
            $record = [$questionIndex, $answerIndex, $deal['openedQuestion'][1], self::msOf($now), $answerMs];
        }
        $reveals[] = $record;
        $deal['reveals'] = $reveals;
        if ($this->storeDeal($row, $deal, $now) !== 1) {
            throw new \RuntimeException('quiz answer could not be stored');
        }

        return $timed
            ? $response + ['effectiveAnswerMs' => QuizRules::effectiveAnswerMs($record[4], $record[2], $record[3])]
            : $response + ['repeat' => false];
    }

    /**
     * The locked session row of a customer, or null when the token, the game or
     * the channel does not match. The FOR UPDATE lock serializes hint, reveal
     * and finish over the same session.
     *
     * @return array<string, mixed>|null
     */
    private function lockedSession(string $customerId, string $gameType, string $token, string $salesChannelId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `id`, `customer_id`, `game_type`, `sales_channel_id`, `deal`,
                    `started_at`, `expires_at`, `accepted_at`, `result_points`, `result_moves`, `coins`
             FROM `' . self::TABLE . '` WHERE `token_hash` = :h AND `customer_id` = :c FOR UPDATE',
            ['h' => hash('sha256', $token), 'c' => Uuid::fromHexToBytes($customerId)],
        );
        if ($row === false
            || (string) $row['game_type'] !== $gameType
            || (string) $row['sales_channel_id'] !== Uuid::fromHexToBytes($salesChannelId)) {
            return null;
        }

        return $row;
    }

    private function isExpired(array $row, \DateTimeImmutable $now): bool
    {
        return self::msOf($now) > self::msOf(self::momentOf((string) $row['expires_at']));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    private function decodeDeal(array $row): ?array
    {
        $deal = json_decode((string) $row['deal'], true);

        return \is_array($deal) ? $deal : null;
    }

    private function storeDeal(array $row, array $deal, \DateTimeImmutable $now): int
    {
        return $this->connection->executeStatement(
            'UPDATE `' . self::TABLE . '`
             SET `deal` = :deal, `updated_at` = :n
             WHERE `id` = :id AND `accepted_at` IS NULL',
            [
                'deal' => json_encode($deal, JSON_THROW_ON_ERROR),
                'n' => self::stored($now),
                'id' => (string) $row['id'],
            ],
        );
    }

    /**
     * The question indexes a stored reveal list carries, or null when the
     * structure is broken. Timed entries append clock data after the answer.
     *
     * @return list<int>|null
     */
    private static function questionIndexesOf(mixed $raw): ?array
    {
        if ($raw === null) {
            return [];
        }
        if (!\is_array($raw) || !array_is_list($raw)) {
            return null;
        }
        $indexes = [];
        foreach ($raw as $pair) {
            if (!\is_array($pair) || !array_is_list($pair) || !\in_array(\count($pair), [2, 5], true) || !\is_int($pair[0]) || !\is_int($pair[1])) {
                return null;
            }
            $indexes[] = $pair[0];
        }

        return $indexes;
    }

    /**
     * Coins of the party, independent of the awarding switch and of the point
     * numbers: the deal-time coinsBest decides, a party over a game with point
     * numbers earns its share of the score, and a game without points earns over
     * its own progress numbers — units against the target for the collection
     * games, a completed pairs party over the shared linear scale.
     *
     * @param array<string, int|string> $numbers
     */
    private function coinsOf(int $scoredPoints, GameResult $result, array $numbers, string $salesChannelId): int
    {
        $coinsBest = isset($numbers['coinsBest'])
            ? max(0, (int) $numbers['coinsBest'])
            : $this->config->gamesCoinsBest($salesChannelId);
        if ($coinsBest <= 0) {
            return 0;
        }
        if (($numbers['pointsBest'] ?? 0) > 0) {
            return (int) round($coinsBest * $scoredPoints / (int) $numbers['pointsBest']);
        }
        if (isset($result->stats['units']) && isset($numbers['targetUnits']) && (int) $numbers['targetUnits'] > 0) {
            if (isset($numbers['minUnits']) && (int) $result->stats['units'] < (int) $numbers['minUnits']) {
                return 0;
            }
            if (isset($numbers['minCleared']) && (int) ($result->stats['cleared'] ?? 0) < (int) $numbers['minCleared']) {
                return 0;
            }
            $ratio = min(1.0, max(0.0, (int) $result->stats['units'] / (int) $numbers['targetUnits']));

            return (int) round($coinsBest * $ratio);
        }
        if (isset($result->stats['matched']) && isset($numbers['cards']) && (int) $numbers['cards'] > 0) {
            $pairs = intdiv((int) $numbers['cards'], 2);
            if ($pairs <= 0 || (int) $result->stats['matched'] !== $pairs) {
                return 0;
            }

            // A completed party earns over the shared pairs scale: best at pairs
            // moves or fewer, down to a third of the coins at double pairs or more.
            return PairsRules::score($result->moves, $pairs, $coinsBest, max(1, intdiv($coinsBest, 3)));
        }

        return 0;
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

    /**
     * @param array<string, mixed> $numbers
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function applyStartOptions(array $numbers, array $options): array
    {
        if (isset($options['level']) && \is_int($options['level'])) {
            $numbers['levelId'] = $options['level'];
        }

        return $numbers;
    }
}
