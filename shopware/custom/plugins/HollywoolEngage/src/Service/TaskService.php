<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Doctrine\DBAL\Connection;
use Hollywool\Engage\Award\AwardCall;
use Hollywool\Engage\Award\AwardPort;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Newsletter\SalesChannel\NewsletterSubscribeRoute;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Club tasks mechanism. The server writes every completion: one row per customer,
 * task and event reference (unique key, INSERT IGNORE, a repeated event writes
 * nothing). The customer only collects: claim() picks the oldest uncollected
 * completion inside a retryable transaction, marks it claimed with a single guarded
 * UPDATE and lets the award port issue the points; a refused port rolls the row
 * back to pending and answers awardingOff. The code word is compared on the
 * server only (case and edge spaces folded, hash_equals), its daily attempt counter
 * lives on the participation row. The service checks the tasks flag itself: with
 * the flag off record and recordDailyVisit answer false, claim answers awardingOff
 * and the code word answers off, all before any read or write.
 */
class TaskService
{
    private const TABLE = 'engage_task_completion';
    private const REFERENCE_PATTERN = '/^[a-z0-9._:-]{1,64}$/D';
    private const CODEWORD_TASK = 'codeword';
    private const CODEWORD_REFERENCE = 'once';
    private const BIRTHDAY_BATCH = 500;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly EngageConfig $config,
        private readonly TaskCatalog $catalog,
        private readonly ProfileStore $profiles,
        private readonly AwardPort $awards,
        private readonly Connection $connection,
        private readonly TranslatorInterface $translator,
        private readonly ?ManualTaskPlan $manualTasks = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Writes one completion. True when the row was created, false when the same
     * event already has one, the tasks block is off or the task is switched off
     * (0 points is a state, not an error). A key of neither the catalog types
     * nor the manual tasks of the channel, or a reference outside the pattern,
     * is a programmer error and throws before anything is written.
     */
    public function record(string $salesChannelId, string $customerId, string $taskKey, string $reference, \DateTimeImmutable $now): bool
    {
        if (!$this->config->tasks($salesChannelId)) {
            return false;
        }
        if (!\in_array($taskKey, TaskCatalog::KEYS, true)) {
            if (!$this->isManualTask($salesChannelId, $taskKey)) {
                throw new \InvalidArgumentException('unknown task: ' . $taskKey);
            }
        }
        if ($this->catalog->pointsOf($salesChannelId, $taskKey) <= 0) {
            return false;
        }
        if (!$this->config->awarding($salesChannelId)) {
            return false;
        }
        if (preg_match(self::REFERENCE_PATTERN, $reference) !== 1) {
            throw new \InvalidArgumentException('bad task reference: ' . $reference);
        }
        $affected = $this->connection->executeStatement(
            'INSERT IGNORE INTO `' . self::TABLE . '`
                (`id`, `customer_id`, `task_key`, `reference`, `reward_status`, `reward_key`, `completed_at`, `claimed_at`, `created_at`, `updated_at`)
             VALUES (:id, :c, :k, :r, \'pending\', NULL, :n, NULL, :n, NULL)',
            [
                'id' => random_bytes(16),
                'c' => Uuid::fromHexToBytes($customerId),
                'k' => $taskKey,
                'r' => $reference,
                'n' => $this->utc($now),
            ],
        );

        return $affected === 1;
    }

    /**
     * The club visit of a day, in the configured time zone. Written only while the
     * tasks block and the daily_visit task are switched on (record validates both:
     * the flag first, then the points).
     */
    public function recordDailyVisit(string $customerId, string $salesChannelId, \DateTimeImmutable $now): bool
    {
        return $this->record($salesChannelId, $customerId, 'daily_visit', $this->localDay($salesChannelId, $now), $now);
    }

    /**
     * The newsletter completion, read on the club page: the subscription event does
     * not know the customer, so the membership is looked up while the member opens
     * the tasks. An active subscription (opt-in or direct) of this member on this
     * channel records the completion; a missing or inactive subscription, a repeat
     * or the tasks block off answers false without a write. The tasks flag off
     * answers false before any read.
     */
    public function syncNewsletter(string $customerId, string $email, string $salesChannelId, \DateTimeImmutable $now): bool
    {
        if (!$this->config->tasks($salesChannelId)) {
            // Off before any read: no newsletter lookup happens at all.
            return false;
        }
        $subscribed = $this->connection->fetchOne(
            'SELECT 1 FROM `newsletter_recipient`
             WHERE `email` = :email AND `sales_channel_id` = :channel
               AND `status` IN (:optin, :direct)
             LIMIT 1',
            [
                'email' => $email,
                'channel' => Uuid::fromHexToBytes($salesChannelId),
                'optin' => NewsletterSubscribeRoute::STATUS_OPT_IN,
                'direct' => NewsletterSubscribeRoute::STATUS_DIRECT,
            ],
        );
        if ($subscribed === false) {
            return false;
        }

        return $this->record($salesChannelId, $customerId, 'newsletter', 'once', $now);
    }

    /**
     * Birthday completions of today: registered customers whose birthday month and
     * day equal today's in their bound sales channel's configured time zone (customers
     * without a channel live in the global time zone), grouped by time zone with one
     * batched query loop per zone in batches of 500 by ascending id. Each customer is
     * written on its own bound sales channel only: a missing channel, a switched off
     * tasks flag there or 0 birthday points skip the customer without an exception
     * and without a write. Each customer gets at most one completion per year (the
     * reference is the year). In a common year the 29th of February has no place, so
     * those birthdays count as the 1st of March. Answers the number of rows created.
     */
    public function recordBirthdays(Context $context, \DateTimeImmutable $now): int
    {
        $channelRows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT COALESCE(`bound_sales_channel_id`, `sales_channel_id`) AS `channel_id` FROM `customer`
             WHERE `guest` = 0 AND `birthday` IS NOT NULL',
        );
        if ($channelRows === []) {
            return 0;
        }
        $byZone = [];
        foreach ($channelRows as $channelRow) {
            $channel = $channelRow['channel_id'];
            $channelHex = $channel === null ? null : bin2hex((string) $channel);
            $zoneName = $this->config->timeZone($channelHex);
            $byZone[$zoneName][] = $channel;
        }
        $created = 0;
        foreach ($byZone as $zoneName => $zoneChannels) {
            $local = $now->setTimezone(new \DateTimeZone($zoneName));
            $month = (int) $local->format('n');
            $day = (int) $local->format('j');
            $year = $local->format('Y');
            $dayFilter = 'MONTH(`birthday`) = :m AND DAY(`birthday`) = :d';
            if ($month === 3 && $day === 1 && !checkdate(2, 29, (int) $year)) {
                // The 29th of February does not exist this year: those count as today.
                $dayFilter .= ' OR (MONTH(`birthday`) = 2 AND DAY(`birthday`) = 29)';
            }
            $channelParts = [];
            $channelParams = [];
            $channelIndex = 0;
            $hasNull = false;
            foreach ($zoneChannels as $zoneChannel) {
                if ($zoneChannel === null) {
                    $hasNull = true;
                    continue;
                }
                $paramName = 'ch' . $channelIndex++;
                $channelParts[] = ':' . $paramName;
                $channelParams[$paramName] = (string) $zoneChannel;
            }
            $channelClauses = [];
            if ($channelParts !== []) {
                $channelClauses[] = 'COALESCE(`bound_sales_channel_id`, `sales_channel_id`) IN (' . implode(', ', $channelParts) . ')';
            }
            if ($hasNull) {
                $channelClauses[] = 'COALESCE(`bound_sales_channel_id`, `sales_channel_id`) IS NULL';
            }
            $channelFilter = implode(' OR ', $channelClauses);
            $lastId = '';
            do {
                $rows = $this->connection->fetchAllAssociative(
                    'SELECT `id`, COALESCE(`bound_sales_channel_id`, `sales_channel_id`) AS `channel_id` FROM `customer`
                     WHERE `guest` = 0 AND `birthday` IS NOT NULL
                       AND (' . $channelFilter . ')
                       AND (`id` > :last)
                       AND (' . $dayFilter . ')
                     ORDER BY `id` ASC
                     LIMIT ' . self::BIRTHDAY_BATCH,
                    ['m' => $month, 'd' => $day, 'last' => $lastId] + $channelParams,
                );
                foreach ($rows as $row) {
                    $lastId = (string) $row['id'];
                    $channel = $row['channel_id'];
                    if ($channel === null) {
                        continue;
                    }
                    $channelHex = bin2hex((string) $channel);
                    if (!$this->config->tasks($channelHex) || $this->catalog->pointsOf($channelHex, 'birthday') <= 0) {
                        continue;
                    }
                    if ($this->record($channelHex, bin2hex((string) $row['id']), 'birthday', $year, $now)) {
                        $created++;
                    }
                }
            } while (\count($rows) === self::BIRTHDAY_BATCH);
        }

        return $created;
    }

    /**
     * Collects the oldest uncollected completion of one task type. ok with points on
     * success, ok with points 0 and repeat true when nothing is left to collect
     * (including a parallel request that was faster), ok false with reason nothing
     * when no completion exists, ok false with reason awardingOff when issuing is
     * switched off or the port refuses (the row stays pending).
     *
     * @return array<string, mixed>
     */
    public function claim(string $customerId, string $taskKey, string $salesChannelId, Context $context, \DateTimeImmutable $now): array
    {
        if (!$this->config->tasks($salesChannelId)) {
            return ['ok' => false, 'key' => $taskKey, 'reason' => 'awardingOff'];
        }
        if ($this->catalog->pointsOf($salesChannelId, $taskKey) <= 0) {
            return ['ok' => false, 'key' => $taskKey, 'reason' => 'nothing'];
        }

        try {
            return RetryableTransaction::retryable($this->connection, function () use ($customerId, $taskKey, $salesChannelId, $context, $now): array {
                return $this->claimInsideTransaction($customerId, $taskKey, $salesChannelId, $context, $now);
            });
        } catch (TaskClaimRefused) {
            return ['ok' => false, 'key' => $taskKey, 'reason' => 'awardingOff'];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function claimInsideTransaction(string $customerId, string $taskKey, string $salesChannelId, Context $context, \DateTimeImmutable $now): array
    {
        $bytes = Uuid::fromHexToBytes($customerId);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `id`, `reference`, `completed_at` FROM `' . self::TABLE . '`
             WHERE `customer_id` = :c AND `task_key` = :k AND `reward_status` = \'pending\'
             ORDER BY `completed_at` ASC, `id` ASC
             FOR UPDATE',
            ['c' => $bytes, 'k' => $taskKey],
        );
        if ($rows === []) {
            $collectedBefore = $this->connection->fetchOne(
                'SELECT 1 FROM `' . self::TABLE . '` WHERE `customer_id` = :c AND `task_key` = :k LIMIT 1',
                ['c' => $bytes, 'k' => $taskKey],
            );
            if ($collectedBefore === false) {
                return ['ok' => false, 'key' => $taskKey, 'reason' => 'nothing'];
            }

            return ['ok' => true, 'key' => $taskKey, 'points' => 0, 'repeat' => true, 'pending' => false];
        }
        if (!$this->config->awarding($salesChannelId)) {
            return ['ok' => false, 'key' => $taskKey, 'reason' => 'awardingOff'];
        }

        $oldest = $rows[0];
        $hasMorePending = \count($rows) > 1;
        $rewardKey = 'task:' . $taskKey . ':' . (string) $oldest['reference'];
        $affected = $this->connection->executeStatement(
            'UPDATE `' . self::TABLE . '`
             SET `reward_status` = \'claimed\', `reward_key` = :rk, `claimed_at` = :n, `updated_at` = :n
             WHERE `id` = :id AND `reward_status` = \'pending\'',
            [
                'rk' => $rewardKey,
                'n' => $this->utc($now),
                'id' => (string) $oldest['id'],
            ],
        );
        if ($affected === 0) {
            // A parallel request claimed the row between the read and the write:
            // nothing is left for this one, the port stays untouched.
            return ['ok' => true, 'key' => $taskKey, 'points' => 0, 'repeat' => true, 'pending' => $hasMorePending];
        }
        $issued = AwardCall::call(
            fn (): bool => $this->awards->award($customerId, 'task_complete', $rewardKey, $this->catalog->pointsOf($salesChannelId, $taskKey), $salesChannelId, $context),
            'task_complete',
            $this->logger,
        );
        if (!$issued) {
            // Rollback puts the row back to pending, the caller answers awardingOff.
            throw new TaskClaimRefused('task award refused for ' . $rewardKey);
        }

        return ['ok' => true, 'key' => $taskKey, 'points' => $this->catalog->pointsOf($salesChannelId, $taskKey), 'repeat' => false, 'pending' => $hasMorePending];
    }

    /**
     * The code word answer, checked on the server. ok true with recorded true when
     * this answer created the completion, recorded false when it already existed;
     * ok false with reason wrongWord, attemptsOver (daily limit reached, the answer
     * counts no attempt any more) or off (tasks flag off, no word configured or task
     * switched off).
     *
     * @return array<string, mixed>
     */
    public function codeword(string $customerId, string $salesChannelId, string $word, \DateTimeImmutable $now): array
    {
        $expected = $this->config->tasksCodeWord($salesChannelId);
        if (!$this->config->tasks($salesChannelId) || $expected === '' || $this->catalog->pointsOf($salesChannelId, self::CODEWORD_TASK) <= 0) {
            return ['ok' => false, 'reason' => 'off'];
        }
        if (!$this->config->awarding($salesChannelId)) {
            return ['ok' => false, 'reason' => 'awardingOff'];
        }

        return RetryableTransaction::retryable($this->connection, function () use ($customerId, $salesChannelId, $word, $expected, $now): array {
            return $this->codewordInsideTransaction($customerId, $salesChannelId, $word, $expected, $now);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function codewordInsideTransaction(string $customerId, string $salesChannelId, string $word, string $expected, \DateTimeImmutable $now): array
    {
        $this->profiles->ensureProfile($customerId, $salesChannelId);
        $bytes = Uuid::fromHexToBytes($customerId);
        $localDay = $this->localDay($salesChannelId, $now);
        $profile = $this->connection->fetchAssociative(
            'SELECT `code_attempts`, `code_attempts_on` FROM `engage_profile` WHERE `customer_id` = :c FOR UPDATE',
            ['c' => $bytes],
        );
        $answer = trim($word);
        $fold = static fn (string $value): string => mb_convert_case($value, \MB_CASE_FOLD, 'UTF-8');
        if ($this->hasPendingCodeword($bytes) && hash_equals($fold($expected), $fold($answer))) {
            return ['ok' => true, 'recorded' => false];
        }
        $used = $this->attemptsUsed($profile, $localDay);
        $limit = $this->config->tasksCodeWordAttemptsPerDay($salesChannelId);
        if ($used >= $limit) {
            return ['ok' => false, 'reason' => 'attemptsOver'];
        }
        $this->connection->executeStatement(
            'UPDATE `engage_profile`
             SET `code_attempts` = :a, `code_attempts_on` = :d, `updated_at` = :n
             WHERE `customer_id` = :c',
            [
                'a' => $used + 1,
                'd' => $localDay,
                'n' => $this->utc($now),
                'c' => $bytes,
            ],
        );

        if (!hash_equals($fold($expected), $fold($answer))) {
            return ['ok' => false, 'reason' => 'wrongWord'];
        }
        $recorded = $this->record($salesChannelId, $customerId, self::CODEWORD_TASK, self::CODEWORD_REFERENCE, $now);

        return ['ok' => true, 'recorded' => $recorded];
    }

    private function hasPendingCodeword(string $bytes): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM `' . self::TABLE . '`
             WHERE `customer_id` = :c AND `task_key` = :k AND `reference` = :r AND `reward_status` = \'pending\'
             LIMIT 1',
            ['c' => $bytes, 'k' => self::CODEWORD_TASK, 'r' => self::CODEWORD_REFERENCE],
        ) !== false;
    }

    /** True when the key names a manual task of the channel; such keys record like catalog types. */
    private function isManualTask(string $salesChannelId, string $taskKey): bool
    {
        foreach ($this->manualTasks?->tasks($salesChannelId) ?? [] as $task) {
            if ($task['key'] === $taskKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * The customer pressed a manual task button (link, window or copy): one
     * completion with the once reference, written only for a key from the manual
     * plan. ok with recorded true when the row was created, recorded false when it
     * already existed; ok false with reason nothing for an unknown or non-manual
     * key, and with the tasks flag off; ok false with reason awardingOff when
     * awarding is switched off for a task with positive points. Without an
     * injected plan there is nothing to mark done.
     *
     * @return array<string, mixed>
     */
    public function done(string $customerId, string $taskKey, string $salesChannelId, \DateTimeImmutable $now): array
    {
        if (!$this->config->tasks($salesChannelId)) {
            return ['ok' => false, 'reason' => 'nothing'];
        }
        $manual = null;
        foreach ($this->manualTasks?->tasks($salesChannelId) ?? [] as $task) {
            if ($task['key'] === $taskKey) {
                $manual = $task;
                break;
            }
        }
        if ($manual === null) {
            return ['ok' => false, 'reason' => 'nothing'];
        }
        if ($this->catalog->pointsOf($salesChannelId, $taskKey) > 0 && !$this->config->awarding($salesChannelId)) {
            return ['ok' => false, 'reason' => 'awardingOff'];
        }

        return ['ok' => true, 'recorded' => $this->record($salesChannelId, $customerId, $taskKey, 'once', $now)];
    }

    /**
     * Page state for the member: enabled, awarding and one card per catalog task
     * (key, points, title, text, pending and claimed counts, status todo, claimable
     * or done; the code word also carries attemptsLeft). A manual card carries
     * button, value and the title in the page language instead of text. A guest or
     * a switched off tasks block answers enabled false.
     *
     * @return array{enabled: bool, tasks: list<array<string, mixed>>, awarding: bool}
     */
    public function state(string $customerId, string $salesChannelId, \DateTimeImmutable $now, string $language = 'en'): array
    {
        if (!$this->config->tasks($salesChannelId)) {
            return ['enabled' => false, 'tasks' => [], 'awarding' => false];
        }
        $bytes = Uuid::fromHexToBytes($customerId);
        $counts = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT `task_key`, `reward_status`, COUNT(*) AS `total`
             FROM `' . self::TABLE . '` WHERE `customer_id` = :c
             GROUP BY `task_key`, `reward_status`',
            ['c' => $bytes],
        ) as $row) {
            $counts[(string) $row['task_key']][(string) $row['reward_status']] = (int) $row['total'];
        }
        $codeUsed = $this->codeAttemptsUsed($salesChannelId, $customerId, $now);
        $codeLimit = $this->config->tasksCodeWordAttemptsPerDay($salesChannelId);
        $manualTitles = [];
        foreach ($this->manualTasks?->tasks($salesChannelId) ?? [] as $task) {
            $manualTitles[$task['key']] = $task['titles'];
        }
        $cards = [];
        foreach ($this->catalog->all($salesChannelId) as $entry) {
            $pending = $counts[$entry['key']]['pending'] ?? 0;
            $claimed = $counts[$entry['key']]['claimed'] ?? 0;
            $card = [
                'key' => $entry['key'],
                'points' => $entry['points'],
                'pending' => $pending,
                'claimed' => $claimed,
                'status' => $pending > 0 ? 'claimable' : ($claimed > 0 ? 'done' : 'todo'),
            ];
            if (($entry['manual'] ?? false) === true) {
                $card['button'] = (string) $entry['button'];
                $card['value'] = (string) $entry['value'];
                $card['title'] = $this->manualTitle($manualTitles[$entry['key']] ?? [], $language);
            } else {
                $card['title'] = $this->translator->trans('hollywool.engage.tasks.' . $entry['key'] . '.title', [], 'storefront');
                $card['text'] = $this->translator->trans('hollywool.engage.tasks.' . $entry['key'] . '.text', [], 'storefront');
            }
            if ($entry['key'] === self::CODEWORD_TASK) {
                $card['attemptsLeft'] = max(0, $codeLimit - $codeUsed);
            }
            $cards[] = $card;
        }

        return ['enabled' => true, 'tasks' => $cards, 'awarding' => $this->config->awarding($salesChannelId)];
    }

    /** The manual title in the page language, the English one when it is empty. */
    private function manualTitle(array $titles, string $language): string
    {
        $code = strtolower(substr($language, 0, 2));
        $code = \in_array($code, ['de', 'en', 'fr', 'ru'], true) ? $code : 'en';
        $title = trim((string) ($titles[$code] ?? ''));
        if ($title === '') {
            $title = trim((string) ($titles['en'] ?? ''));
        }

        return $title;
    }

    private function codeAttemptsUsed(string $salesChannelId, string $customerId, \DateTimeImmutable $now): int
    {
        $profile = $this->connection->fetchAssociative(
            'SELECT `code_attempts`, `code_attempts_on` FROM `engage_profile` WHERE `customer_id` = :c',
            ['c' => Uuid::fromHexToBytes($customerId)],
        );
        if (!is_array($profile)) {
            return 0;
        }

        return $this->attemptsUsed($profile, $this->localDay($salesChannelId, $now));
    }

    /** The attempts of the stored profile row, 0 when the row is missing or stale. */
    private function attemptsUsed(array|false $profile, string $localDay): int
    {
        if (!is_array($profile) || (string) ($profile['code_attempts_on'] ?? '') !== $localDay) {
            return 0;
        }

        return (int) $profile['code_attempts'];
    }

    /** The calendar day of a moment in the configured time zone, as YYYY-MM-DD. */
    private function localDay(string $salesChannelId, \DateTimeImmutable $now): string
    {
        return $now->setTimezone(new \DateTimeZone($this->config->timeZone($salesChannelId)))->format('Y-m-d');
    }

    /** Storage timestamp in UTC so day-range queries match across channel zones. */
    private function utc(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
