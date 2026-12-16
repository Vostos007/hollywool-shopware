<?php declare(strict_types=1);

namespace Hollywool\Perf\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

class RavelrySyncTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'hollywool.ravelry_sync';
    }

    public static function getDefaultInterval(): int
    {
        return 86400; // Daily sync
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
