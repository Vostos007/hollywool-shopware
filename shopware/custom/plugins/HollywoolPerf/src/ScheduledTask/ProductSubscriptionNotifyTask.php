<?php declare(strict_types=1);

namespace Hollywool\Perf\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

class ProductSubscriptionNotifyTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'hollywool.product_subscription.notify_restocked';
    }

    public static function getDefaultInterval(): int
    {
        return 900;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
