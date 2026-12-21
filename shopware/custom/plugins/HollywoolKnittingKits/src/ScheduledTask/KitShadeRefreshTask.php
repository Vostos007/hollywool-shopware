<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * Periodically appends newly published yarn shades to kit recipes (KitShadeRefresher).
 * Every 6 hours: a new shade becomes pickable on the kit page and in the cart the same
 * day it goes live, without waiting for a manual sync of published recipes.
 */
final class KitShadeRefreshTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'hollywool.kit.shade_refresh';
    }

    public static function getDefaultInterval(): int
    {
        return 21_600;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
