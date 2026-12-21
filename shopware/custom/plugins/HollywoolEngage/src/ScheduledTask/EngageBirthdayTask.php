<?php declare(strict_types=1);

namespace Hollywool\Engage\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

final class EngageBirthdayTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'hollywool.engage.birthday';
    }

    public static function getDefaultInterval(): int
    {
        // Every 6 hours: the write is idempotent by the unique key, so extra runs
        // are harmless and a day is not lost across a daylight saving jump.
        return 21_600;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
