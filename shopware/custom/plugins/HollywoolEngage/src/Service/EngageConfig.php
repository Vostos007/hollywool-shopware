<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Flags per sales channel, all off by default. Tasks, calendar, wheel and games only
 * exist inside the club. awarding() is the master switch of all issuing. Personal
 * promotion prizes additionally need the calendar and points-prize flags.
 */
class EngageConfig
{
    private const PREFIX = 'HollywoolEngage.config.';

    public function __construct(private readonly SystemConfigService $config)
    {
    }

    public function club(?string $salesChannelId): bool
    {
        return $this->config->getBool(self::PREFIX . 'club', $salesChannelId);
    }

    /** Master switch for issuing prizes, independent of feature flags. */
    public function awarding(?string $salesChannelId): bool
    {
        return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'awarding', $salesChannelId);
    }

    public function tasks(?string $salesChannelId): bool
    {
        return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'tasks', $salesChannelId);
    }

    private const TASK_POINT_FIELDS = [
        'order_paid' => 'tasksPointsOrderPaid',
        'review' => 'tasksPointsReview',
        'newsletter' => 'tasksPointsNewsletter',
        'birthday' => 'tasksPointsBirthday',
        'daily_visit' => 'tasksPointsDailyVisit',
        'codeword' => 'tasksPointsCodeWord',
    ];

    /** Points of one task type; an unknown field or a bad number answers 0. */
    public function tasksPoints(string $taskKey, ?string $salesChannelId): int
    {
        $field = self::TASK_POINT_FIELDS[$taskKey] ?? null;
        if ($field === null) {
            return 0;
        }

        return max(0, $this->config->getInt(self::PREFIX . $field, $salesChannelId));
    }

    /** The code word customers may answer, trimmed; empty switches the task off. */
    public function tasksCodeWord(?string $salesChannelId): string
    {
        return trim($this->config->getString(self::PREFIX . 'tasksCodeWord', $salesChannelId));
    }

    /** Answers allowed per day; 0 or a bad number allows none. */
    public function tasksCodeWordAttemptsPerDay(?string $salesChannelId): int
    {
        return max(0, $this->config->getInt(self::PREFIX . 'tasksCodeWordAttemptsPerDay', $salesChannelId));
    }

    /** The manual task lines; meaningful only together with the tasks flag. */
    public function tasksManual(?string $salesChannelId): string
    {
        if (!$this->tasks($salesChannelId)) {
            return '';
        }

        return $this->config->getString(self::PREFIX . 'tasksManual', $salesChannelId);
    }

    public function calendar(?string $salesChannelId): bool
    {
        return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'calendar', $salesChannelId);
    }

    public function streak(?string $salesChannelId): bool
    {
        return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'streak', $salesChannelId);
    }

    public function streakBonusEvery(?string $salesChannelId): int
    {
        return min(100, max(1, $this->config->getInt(self::PREFIX . 'streakBonusEvery', $salesChannelId)));
    }

    public function streakBonusPoints(?string $salesChannelId): int
    {
        return min(10000, max(0, $this->config->getInt(self::PREFIX . 'streakBonusPoints', $salesChannelId)));
    }

    public function challenges(?string $salesChannelId): bool
    {
        return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'challenges', $salesChannelId);
    }

    public function challengePoints(?string $salesChannelId): int
    {
        return min(1000, max(0, $this->config->getInt(self::PREFIX . 'challengePoints', $salesChannelId)));
    }

    /** Points prizes for calendar doors: on only together with the calendar flag. */
    public function calendarPrizes(?string $salesChannelId): bool
    {
        return $this->calendar($salesChannelId) && $this->config->getBool(self::PREFIX . 'calendarPrizes', $salesChannelId);
    }

    /** Personal promotion prizes for doors: money, on only together with the points prizes flag. */
    public function calendarPromotionPrizes(?string $salesChannelId): bool
    {
        return $this->calendarPrizes($salesChannelId) && $this->config->getBool(self::PREFIX . 'calendarPromotionPrizes', $salesChannelId);
    }

    /** Prize pool for promotion doors, one prize per line: id|type|value|days. */
    public function promotionPrizes(?string $salesChannelId): string
    {
        return $this->config->getString(self::PREFIX . 'promotionPrizes', $salesChannelId);
    }

    public function calendarDoors(?string $salesChannelId): string
    {
        return $this->config->getString(self::PREFIX . 'calendarDoors', $salesChannelId);
    }

    public function calendarStreakBonusEvery(?string $salesChannelId): int
    {
        return $this->config->getInt(self::PREFIX . 'calendarStreakBonusEvery', $salesChannelId);
    }

    public function calendarStreakBonusPoints(?string $salesChannelId): int
    {
        return $this->config->getInt(self::PREFIX . 'calendarStreakBonusPoints', $salesChannelId);
    }

    /** Shared by calendar, tasks and wheel; empty or unknown names fall back to UTC. */
    public function timeZone(?string $salesChannelId): string
    {
        $name = $this->config->getString(self::PREFIX . 'timeZone', $salesChannelId);
        if ($name === '') {
            return 'UTC';
        }
        try {
            new \DateTimeZone($name);
        } catch (\Exception) {
            return 'UTC';
        }

        return $name;
    }

    public function wheel(?string $salesChannelId): bool
    {
        return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'wheel', $salesChannelId);
    }

    /** Prize sectors for the wheel: on only together with the wheel flag. */
    public function wheelPrizes(?string $salesChannelId): bool
    {
        return $this->wheel($salesChannelId) && $this->config->getBool(self::PREFIX . 'wheelPrizes', $salesChannelId);
    }

    /** Sector plan for the wheel, one sector per line: key|weight|prize|titles. */
    public function wheelSectors(?string $salesChannelId): string
    {
        return $this->config->getString(self::PREFIX . 'wheelSectors', $salesChannelId);
    }

    /** The daily pick key, only the server knows it; it never reaches the page. */
    public function wheelPickKey(?string $salesChannelId): string
    {
        return $this->config->getString(self::PREFIX . 'wheelPickKey', $salesChannelId);
    }

    /** Staff address for physical wheel prizes; empty means no mail. */
    public function physicalPrizeNotifyEmail(?string $salesChannelId): string
    {
        return $this->config->getString(self::PREFIX . 'physicalPrizeNotifyEmail', $salesChannelId);
    }

    public function games(?string $salesChannelId): bool
    {
        return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'games', $salesChannelId);
    }

    public function energy(?string $salesChannelId): bool
    {
        return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'energy', $salesChannelId);
    }

    public function energyMax(?string $salesChannelId): int
    {
        return max(1, min(100, (int) ($this->config->get(self::PREFIX . 'energyMax', $salesChannelId) ?? 10)));
    }

    public function energyRegenMinutes(?string $salesChannelId): int
    {
        return max(0, min(1440, (int) ($this->config->get(self::PREFIX . 'energyRegenMinutes', $salesChannelId) ?? 15)));
    }

    public function gamesEnergyCost(?string $salesChannelId): int
    {
        return max(0, min(10, (int) ($this->config->get(self::PREFIX . 'gamesEnergyCost', $salesChannelId) ?? 1)));
    }

    public function gamesCoinsBest(?string $salesChannelId): int
    {
        return max(0, min(10000, $this->config->getInt(self::PREFIX . 'gamesCoinsBest', $salesChannelId)));
    }

    public function coinsPerEnergy(?string $salesChannelId): int
    {
        return max(0, min(100000, (int) ($this->config->get(self::PREFIX . 'coinsPerEnergy', $salesChannelId) ?? 20)));
    }

    /** One game number by type and key: the setting name is games plus the type
     * in StudlyCase plus the key with a capital first letter (pairs plus ShowMs
     * reads gamesPairsShowMs). The clamps belong to the game rules, not to here. */
    public function gameInt(string $type, string $key, ?string $salesChannelId): int
    {
        return $this->config->getInt(self::PREFIX . 'games' . ucfirst($type) . ucfirst($key), $salesChannelId);
    }

    /** Seconds a session stays playable; 0 or a bad number means 300. The engine
     * keeps the life above the minimum seconds of the game. */
    public function gamesSessionTtlSeconds(?string $salesChannelId): int
    {
        $seconds = $this->config->getInt(self::PREFIX . 'gamesSessionTtlSeconds', $salesChannelId);

        return $seconds <= 0 ? 300 : $seconds;
    }

    /** Sessions of one game type per customer and hour; 0 or less switches issuing off. */
    public function gamesSessionsPerHour(?string $salesChannelId): int
    {
        return $this->config->getInt(self::PREFIX . 'gamesSessionsPerHour', $salesChannelId);
    }

    /** Sessions of one game type per customer and calendar day; below 0 reads as 0,
     * and 0 means no day limit. */
    public function gamesSessionsPerDay(?string $salesChannelId): int
    {
        return max(0, $this->config->getInt(self::PREFIX . 'gamesSessionsPerDay', $salesChannelId));
    }

    /** Club point budget caps, all per sales channel; 0 means unlimited, values are
     * clamped to 0..10000000. Recommended live values: 500 (5 €) before the first
     * paid order, 1500 (15 €) per customer and month, 20000 (200 €) per channel
     * and month. */
    public function capPreFirstOrderPoints(?string $salesChannelId): int
    {
        return min(10000000, max(0, $this->config->getInt(self::PREFIX . 'capPreFirstOrderPoints', $salesChannelId)));
    }

    public function capMonthlyCustomerPoints(?string $salesChannelId): int
    {
        return min(10000000, max(0, $this->config->getInt(self::PREFIX . 'capMonthlyCustomerPoints', $salesChannelId)));
    }

    public function capMonthlyClubPoints(?string $salesChannelId): int
    {
        return min(10000000, max(0, $this->config->getInt(self::PREFIX . 'capMonthlyClubPoints', $salesChannelId)));
    }

    public function rating(?string $salesChannelId): bool
    {
        return $this->club($salesChannelId) && $this->config->getBool(self::PREFIX . 'rating', $salesChannelId);
    }

    /** Places shown in the club rating block: defaults to 10 when 0 or less,
     * otherwise clamped between 3 and 50. */
    public function ratingTop(?string $salesChannelId): int
    {
        $top = $this->config->getInt(self::PREFIX . 'ratingTop', $salesChannelId);

        return $top <= 0 ? 10 : min(50, max(3, $top));
    }
}
